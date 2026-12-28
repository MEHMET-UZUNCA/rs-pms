<?php

namespace App\Domain\Migration\Sync\Connection;

use App\Domain\Migration\Center\MigrationNote;
use App\Support\NotedError;
use App\Support\SafeError;
use RuntimeException;

/**
 * Köprünün (ya da kurulumun) hatası: ORA kodu ayrı alanda, ileti değer taşımaz. getMessage() personelin okuyacağı açıklamadır (EN / TR,
 * pms.fidelio_sync.bridge.*): bilinen ORA kodları (12514, 12505, 01017, 28000, 00942, 12541), ağ hatası, zaman aşımı, eksik kurulum.
 */
class BridgeException extends RuntimeException implements NotedError
{
    /** Açıklaması olan ORA kodları */
    public const KNOWN = [12514, 12505, 1017, 28000, 28001, 942, 12541, 12170, 1013];

    /**
     * @param  string  $kind  connect / query / timeout / denied / protocol / no_java / no_driver / no_bridge / no_host / died
     */
    public function __construct(public readonly string $kind, public readonly ?int $ora = null, public readonly ?int $driverCode = null,
        public readonly string $detail = '')
    {
        parent::__construct(self::explain($kind, $ora, $driverCode, $detail));
    }

    /** @param array<string, mixed> $r köprünün hata satırı */
    public static function fromBridge(array $r): self
    {
        return new self((string) ($r['kind'] ?? 'query'), isset($r['ora']) && is_numeric($r['ora']) ? (int) $r['ora'] : null,
            isset($r['code']) && is_numeric($r['code']) ? (int) $r['code'] : null, SafeError::text((string) ($r['error'] ?? '')));
    }

    /** Hata anahtarı: ekranda ve testte (ora_12514, network, timeout, no_java, …) */
    public function key(): string
    {
        return self::keyFor($this->kind, $this->ora, $this->driverCode, $this->detail);
    }

    public static function keyFor(string $kind, ?int $ora, ?int $code, string $detail): string
    {
        if ($kind === 'timeout' || $ora === 1013) {
            return 'timeout';
        }
        if ($ora !== null && in_array($ora, self::KNOWN, true)) {
            return in_array($ora, [12541, 12170], true) ? 'network' : 'ora_'.$ora;
        }
        // ojdbc: sunucuya ulaşılamadı (dinleyici yok, port kapalı, güvenlik duvarı) ORA kodu olmadan 17002 "IO Error: The Network Adapter …"
        if ($kind === 'connect' && ($code === 17002 || str_contains($detail, 'Network Adapter') || str_contains($detail, 'Connection refused'))) {
            return 'network';
        }

        // Java yeni iş parçacığı açamadı: hesabın işlem sınırı (ulimit -u / CloudLinux LVE) ya da bellek dolu
        if (in_array($kind, ['died', 'protocol'], true) && preg_match('/pthread_create|native thread|os,thread/', $detail)) {
            return 'no_threads';
        }

        return in_array($kind, ['no_java', 'no_driver', 'no_bridge', 'no_host', 'died', 'denied', 'protocol'], true) ? $kind : 'other';
    }

    private static function explain(string $kind, ?int $ora, ?int $code, string $detail): string
    {
        $key = self::keyFor($kind, $ora, $code, $detail);
        $prefix = $ora !== null ? sprintf('ORA-%05d: ', $ora) : '';

        return $prefix.__('pms.fidelio_sync.bridge.'.$key, self::params($detail, $code));
    }

    /** Saklanan metin (HATA-146): ORA kodu ve anahtar + parametre; ekran kendi dilinde çevirir. "@pms.…" ayrıntı da çevrilir. */
    public function note(): string
    {
        $prefix = $this->ora !== null ? sprintf('ORA-%05d: ', $this->ora) : '';

        return $prefix.MigrationNote::make('pms.fidelio_sync.bridge.'.$this->key(), self::params($this->detail, $this->driverCode, false));
    }

    /** @return array{detail: string, code: string} */
    private static function params(string $detail, ?int $code, bool $translate = true): array
    {
        $detail = $detail !== '' ? mb_substr($detail, 0, 300) : '—';
        if ($translate && preg_match('/^@pms\.[A-Za-z0-9_.]+$/', $detail)) {
            $detail = (string) __(substr($detail, 1));
        }

        return ['detail' => $detail, 'code' => (string) ($code ?? '—')];
    }
}
