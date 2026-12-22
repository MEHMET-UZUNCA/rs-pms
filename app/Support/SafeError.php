<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * Kişisel veri taşımayan hata metni (inceleme A4): aktarım hata kayıtlarına, isteklerin sonucuna, imlece ve günlüğe yazılır.
 *  - Sorgu istisnası: SQLSTATE, sürücü kodu, tablo ve kolon / anahtar adı; SQL ve bağlı değerler yazılmaz.
 *  - Diğerleri: ileti, tırnak içindeki değerler, e-posta ve uzun sayılar (TC, telefon, kart) "…" ile.
 */
final class SafeError
{
    public static function of(Throwable $e): string
    {
        $q = $e instanceof QueryException ? $e : ($e->getPrevious() instanceof QueryException ? $e->getPrevious() : null);
        if ($q === null) {
            return self::text($e->getMessage());
        }
        $info = $q->errorInfo ?? [];
        $state = (string) ($info[0] ?? $q->getCode());
        $driver = $info[1] ?? null;
        $table = preg_match('/^\s*(?:insert\s+(?:or\s+\w+\s+)?into|update|delete\s+from|replace\s+into|select\s.*?\sfrom)\s+[`"\[]?([\w.]+)/is', $q->getSql(), $m) ? $m[1] : null;
        $detail = (string) ($info[2] ?? $q->getPrevious()?->getMessage() ?? '');
        $column = preg_match("/(?:column|key|for key)\\s+['`\"]?([\\w.]+)['`\"]?/i", $detail, $c) ? $c[1] : null;

        return trim('SQLSTATE['.$state.']'.($driver !== null ? ' '.$driver : '').($table ? ' tablo '.$table : '').($column ? ' kolon '.$column : '')
            .' — '.self::text($detail));
    }

    /** Var olan (eski) metin: SQL bölümü atılır, değerler gizlenir. */
    public static function text(string $message): string
    {
        // Çevrilebilir not (MigrationNote: @{"k":"pms.…","p":{…}}) olduğu gibi kalır: anahtar ve parametreleri kod / numara taşır
        $notes = [];
        $message = preg_replace_callback('/@\{"k":"pms\.[A-Za-z0-9_.]+","p":(?:\{[^{}]*\}|\[\])\}/u', function ($m) use (&$notes) {
            $notes[] = $m[0];

            return "\u{E000}".(count($notes) - 1)."\u{E000}";
        }, $message) ?? '';
        $message = preg_replace('/\s*\((?:Connection:|SQL:).*$/s', '', $message) ?? '';
        $message = preg_replace('/\bSQL:\s.*$/s', '', $message) ?? '';
        $message = preg_replace([
            "/'(?:[^'\\\\]|\\\\.)*'/u", '/"(?:[^"\\\\]|\\\\.)*"/u', '/“[^”]*”/u',
            '/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '/\b\d{9,}\b/', '/\+\d[\d ]{8,}\d/',
        ], ["'…'", '"…"', '“…”', '…@…', '…', '…'], $message) ?? '';

        return trim(preg_replace_callback('/\x{E000}(\d+)\x{E000}/u', fn ($m) => $notes[(int) $m[1]] ?? '', $message) ?? '');
    }
}
