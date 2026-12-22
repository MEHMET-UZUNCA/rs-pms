<?php

namespace App\Domain\Migration\Center;

use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Geçiş Merkezi ayarları — tesis başına tek kaynak (docs/18-gecis-merkezi.md). Kip, kaynak sistemler ve modül anahtarları burada;
 * paralel dönem denetimleri (arayüz sessizliği, e-posta, gece kapanışı, canlı eşitleme) yalnız buradan okunur:
 *
 *   MigrationSettings::for($propertyId)->silenced('pbx')
 *
 * Kaynağın kendi ayarları (Fidelio bağlantısı, dilim aktarımının otomatik çalışması) ve POS kaynağı (Simphony arayüzü: IFC8 log / doğrudan,
 * folyoya yazma) kendi kayıtlarında kalır;
 * merkez onları kaynak bağdaştırıcısı üzerinden gösterir ve değiştirir (çift ayar yok).
 */
class MigrationSettings
{
    public const KEY = 'migration.center';

    public const STATE_KEY = 'migration.state';

    /** off: geçiş yok · sync: yalnız veri aktarımı · parallel: gölge çalışma · done: geçiş tamamlandı */
    public const MODES = ['off', 'sync', 'parallel', 'done'];

    /** Eski PMS'in canlı olduğu kipler: eşitleme çalışır, RS PMS dışarıya bir şey göndermez. */
    public const SHADOW_MODES = ['sync', 'parallel'];

    /** Sessiz tutulabilen kanallar: santral, TV, kapı kilidi, misafire e-posta */
    public const CHANNELS = ['pbx', 'tv', 'lock', 'email'];

    /** RS PMS'te henüz arayüzü olmayan kanallar (kapı kilidi): ekranda "arayüz yok" yazar, anahtar gösterilmez. */
    public const NO_INTERFACE = ['lock'];

    /** Merkezde saklanan modüller ve varsayılanları (aktarım, IFC8 ve folyoya yazma kaynağın kendi kaydında). */
    public const MODULES = [
        'live_sync' => ['enabled' => true, 'every_minutes' => 10, 'days_ahead' => 3],
        // Fidelio günlük toplamları ve kurları: gece bir kez (docs/06 §6.9)
        'fidelio_daily' => ['enabled' => true],
        'silence_pbx' => ['enabled' => true],
        'silence_tv' => ['enabled' => true],
        'silence_lock' => ['enabled' => true],
        'silence_email' => ['enabled' => true],
        // Varsayılan kapalı (docs/28 §28.3): eski PMS asıl sistemken RS PMS'te yapılan kapanış oda ücretlerini RS folyolarına da yazar ve
        // geçişteki iş günü hizalamasını (pms:set-business-date) kalıcı olarak engeller. İş günü geçiş gecesi o komutla eşitlenir.
        'night_audit' => ['enabled' => false],
        'recon_email' => ['enabled' => false, 'recipients' => '', 'run_time' => '07:30'],
    ];

    /** @param array<string, mixed> $data */
    private function __construct(public readonly int $propertyId, private array $data) {}

    public static function for(int $propertyId): self
    {
        $key = 'migration.settings.'.$propertyId;
        if (app()->bound($key)) {
            return app($key);
        }
        $row = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value');
        $data = is_string($row) ? (array) json_decode($row, true) : [];
        if (! isset($data['mode'])) {
            // İlk açılış: Fidelio aktarımı kurulmuş tesiste paralel dönem açık başlar, diğerlerinde kapalı
            $data['mode'] = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', 'fidelio.sync')->exists() ? 'parallel' : 'off';
        }
        $data += ['pms_source' => SourceRegistry::DEFAULT_PMS, 'modules' => []];
        foreach (self::MODULES as $module => $defaults) {
            $data['modules'][$module] = array_replace($defaults, array_intersect_key((array) ($data['modules'][$module] ?? []), $defaults));
        }
        $settings = new self($propertyId, $data);
        app()->instance($key, $settings);

        return $settings;
    }

    public static function forget(int $propertyId): void
    {
        app()->forgetInstance('migration.settings.'.$propertyId);
    }

    public function mode(): string
    {
        return in_array($this->data['mode'], self::MODES, true) ? $this->data['mode'] : 'off';
    }

    public function shadow(): bool
    {
        return in_array($this->mode(), self::SHADOW_MODES, true);
    }

    public function pmsSource(): string
    {
        return (string) $this->data['pms_source'];
    }

    /** Modülün anahtarı (kipten bağımsız). */
    public function enabled(string $module): bool
    {
        return (bool) ($this->data['modules'][$module]['enabled'] ?? false);
    }

    /** Modül hem açık hem kip onu çalıştırıyor. */
    public function active(string $module): bool
    {
        return $this->shadow() && $this->enabled($module);
    }

    public function get(string $module, string $key): mixed
    {
        return $this->data['modules'][$module][$key] ?? self::MODULES[$module][$key] ?? null;
    }

    /** Kanal sessiz mi: eski PMS canlıyken (aktarım / paralel dönem) ve kanalın sessizlik anahtarı açıkken RS PMS göndermez. */
    public function silenced(string $channel): bool
    {
        return $this->active('silence_'.$channel);
    }

    /**
     * RS PMS'te gece kapanışı yapılabilir mi: eski PMS canlıyken (aktarım / paralel dönem) yalnız anahtar açıkça açılmışsa (varsayılan kapalı).
     * Ekran ve servis (NightAuditService::blockedReason) bu denetimden geçer.
     */
    public function nightAuditAllowed(): bool
    {
        return ! $this->shadow() || $this->enabled('night_audit');
    }

    /**
     * Arayüz ücretleri (Simphony IFC8 log "folyoya yaz", santral ve TV ücretleri) RS PMS folyosuna yazılmıyor mu: eski PMS canlıyken asıl
     * folyo oradadır, bakiye oradan aktarılır; yazılırsa çift olur. Anahtar yok: geçiş tamamlanınca kendiliğinden yazılır. Simphony doğrudan
     * bağlantısı bundan etkilenmez (paralel denemede ayrı arayüz ve ayrı test ödeme tipiyle çalışır, docs/04 §4.1).
     */
    public function holdsInterfaceCharges(): bool
    {
        return $this->shadow();
    }

    /** @return array<string, array<string, mixed>> */
    public function modules(): array
    {
        return $this->data['modules'];
    }

    /**
     * Değişiklikleri kaydeder; her değişen değer denetim kaydına (eski → yeni) yazılır.
     *
     * @param  array{mode?: string, pms_source?: string, modules?: array<string, array<string, mixed>>}  $changes
     * @return list<string> değişen alanlar
     */
    public function update(array $changes, ?int $userId): array
    {
        $old = $this->flat();
        $data = $this->data;
        foreach (['mode', 'pms_source'] as $k) {
            if (array_key_exists($k, $changes)) {
                $data[$k] = (string) $changes[$k];
            }
        }
        foreach ((array) ($changes['modules'] ?? []) as $module => $values) {
            if (! isset(self::MODULES[$module])) {
                continue;
            }
            foreach (array_intersect_key((array) $values, self::MODULES[$module]) as $k => $v) {
                $default = self::MODULES[$module][$k];
                $data['modules'][$module][$k] = is_bool($default) ? (bool) $v : (is_int($default) ? (int) $v : trim((string) $v));
            }
        }
        $this->data = $data;
        $new = $this->flat();
        $changed = array_keys(array_filter($new, fn ($v, $k) => ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        if (! $changed) {
            return [];
        }
        DB::table('pms_settings')->updateOrInsert(['property_id' => $this->propertyId, 'key' => self::KEY],
            ['value' => json_encode($data), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
        Audit::record('settings', $this->propertyId, 'updated', array_intersect_key($old, array_flip($changed)), array_intersect_key($new, array_flip($changed)),
            self::KEY, $this->propertyId);

        return $changed;
    }

    /** @return array<string, mixed> "modules.live_sync.enabled" biçiminde düz liste (denetim kaydı için) */
    private function flat(): array
    {
        $out = ['mode' => $this->data['mode'], 'pms_source' => $this->data['pms_source']];
        foreach ($this->data['modules'] as $module => $values) {
            foreach ($values as $k => $v) {
                $out[$module.'.'.$k] = $v;
            }
        }

        return $out;
    }

    // ---- çalışma durumu (denetim kaydına girmez) ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public static function state(int $propertyId, string $module): array
    {
        $all = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::STATE_KEY)->value('value'), true);

        return (array) ($all[$module] ?? []);
    }

    /** @param array<string, mixed> $values */
    public static function remember(int $propertyId, string $module, array $values): void
    {
        $all = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::STATE_KEY)->value('value'), true);
        $all[$module] = array_replace((array) ($all[$module] ?? []), $values);
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::STATE_KEY], ['value' => json_encode($all), 'updated_at' => now(), 'created_at' => now()]);
    }
}
