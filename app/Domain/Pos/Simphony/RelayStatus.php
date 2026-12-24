<?php

namespace App\Domain\Pos\Simphony;

use App\Domain\Pos\Simphony\Relay\RelayFiles;

/**
 * Aktarıcının ayarı ve durumu: ayar ekranı, Arka plan servisleri ve pms:health aynı değerlendirmeyi kullanır. Yalnız dosyalara bakar;
 * IFC8'e ya da aktarıcı portuna yoklama bağlantısı AÇILMAZ (IFC8 tek istemci tutar, canlı kasa bağlantısı düşerdi).
 */
class RelayStatus
{
    /** Durum dosyası 5 sn'de bir yazılır; bundan eskiyse aktarıcı (ya da yazıcısı) durmuş sayılır. */
    public const STALE_SECONDS = 60;

    /** @return array<string, mixed> */
    public static function read(): array
    {
        $files = RelayImporter::files();
        $s = $files->read(RelayFiles::STATUS) ?? [];
        $age = isset($s['written_at']) ? microtime(true) - (float) $s['written_at'] : null;

        return ['running' => $age !== null && $age < self::STALE_SECONDS && ($s['error'] ?? null) !== 'durduruldu', 'age' => $age === null ? null : (int) $age,
            'configured' => (bool) ($files->read(RelayFiles::CONFIG)['active'] ?? false)] + $s;
    }

    /** Kasa şu an aktarıcı üzerinden mi konuşuyor (kapatmak kasayı Fidelio'dan koparır). */
    public static function live(): bool
    {
        $s = self::read();

        return $s['configured'] && $s['running'] && ($s['connections'] ?? 0) > 0;
    }

    /** Crontab satırı (Supervisor / systemd yoksa) */
    public static function cron(): string
    {
        return '* * * * * cd '.base_path().' && php scripts/simphony-aktarici.php >> storage/logs/simphony-aktarici.log 2>&1';
    }

    /** Ayarı aktarıcıya bildirir. Aktarıcı kullanılmıyorsa ve hiç kullanılmadıysa dosya açılmaz. */
    public static function configure(object $interface): bool
    {
        $files = RelayImporter::files();
        $active = $interface->source === 'relay' && $interface->is_active;
        if (! $active && ! ($files->read(RelayFiles::CONFIG)['active'] ?? false)) {
            return true;
        }

        return $files->write(RelayFiles::CONFIG, ['active' => $active, 'listen_host' => $interface->listen_host, 'listen_port' => (int) $interface->listen_port,
            'relay_host' => $interface->relay_host, 'relay_port' => (int) $interface->relay_port,
            'allowed' => json_decode((string) $interface->allowed_ips, true) ?: [], 'timezone' => config('app.timezone')]);
    }

    /**
     * Sağlık: [durum, ayrıntı]; aktarıcı ne ayarda ne kaynakta kullanılıyorsa null.
     *
     * @return array{0: 'ok'|'warn'|'fail', 1: string}|null
     */
    public static function health(?object $interface): ?array
    {
        $wanted = $interface && $interface->source === 'relay' && $interface->is_active;
        $s = self::read();
        if (! $wanted && ! $s['configured']) {
            return null;
        }
        if ($wanted !== $s['configured']) {
            return ['fail', $wanted ? 'kaynak aktarıcı ama aktarıcının ayarı kapalı; Ayarlar → Simphony ekranını yeniden kaydedin'
                : 'aktarıcı çalışıyor ama kaynak aktarıcı değil (geri yükleme / sıfırlama?): kasa Fidelio\'ya bağlı kalır, kopya işlenmez; Ayarlar → Simphony'];
        }
        if (! $s['running']) {
            return ['fail', 'aktarıcı durmuş'.($s['age'] !== null ? " ({$s['age']} sn önce)" : '').': kasalar Fidelio\'ya ulaşamıyor olabilir; servisi başlatın,'
                .' başlamıyorsa EMC\'de eski IFC8 adresine dönün (docs/28 §28.9)'];
        }
        if (! empty($s['error']) || empty($s['listening'])) {
            return ['fail', 'port açılamadı: '.($s['error'] ?? 'bekliyor')];
        }
        if (! empty($s['upstream_error'])) {
            return ['fail', "IFC8 {$s['upstream']}: {$s['upstream_error']} (".date('d.m H:i:s', (int) $s['upstream_error_at']).')'];
        }
        $backlog = $interface ? RelayImporter::backlog((int) $interface->property_id) : 0;
        $state = RelayImporter::state((int) ($interface->property_id ?? 0));
        $detail = "{$s['listening']} → {$s['upstream']}; ".($s['connections'] ? "{$s['connections']} bağlantı" : 'Simphony bağlı değil')
            .', son ileti '.($s['last_in'] ? date('d.m H:i:s', (int) $s['last_in']) : 'yok');
        $problems = array_filter([
            ($s['version'] ?? null) === RelayFiles::version() ? null : 'yeni sürüm kurulu, aktarıcı eskisiyle çalışıyor: sakin saatte yeniden başlatın (docs/28 §28.9)',
            $s['connections'] ? null : 'Simphony bağlı değil',
            $s['dropped'] > 0 ? "{$s['dropped']} ileti kopyalanamadı (disk): log klasöründen tamamlayın (docs/04 §4.8)" : null,
            $state['failed'] > 0 ? "{$state['failed']} kopya satırı okunamadı (storage/logs)" : null,
            $backlog > 1024 * 1024 ? 'işlenmeyi bekleyen kopya '.round($backlog / 1048576, 1).' MB' : null,
        ]);

        return [$problems ? 'warn' : 'ok', $detail.($problems ? ' — '.implode('; ', $problems) : '')];
    }
}
