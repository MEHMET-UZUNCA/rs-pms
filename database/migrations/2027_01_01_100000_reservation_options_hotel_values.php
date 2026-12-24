<?php

use App\Support\Audit\Audit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rezervasyon seçenekleri, otelin Fidelio Global Settings → Reservation değerleri (kullanıcı talimatı 24.12.2026):
 *  - Oda durumu: girişten sonra Dirty, gece kapanışında dolu oda Dirty, çıkıştan sonra Dirty, no-show sonrası değişmez. Eski "otel teyidi:
 *    yalnız çıkışta" kaydı kalktı. Ayarı kaydedilmiş tesiste değerler bir kez yazılır (kaydı olmayan tesis yeni varsayılanları zaten okur).
 *  - Gün tipi fiyatı (Calculate day type rates) varsayılan kapalı. Fiyatı gerçekten etkileyen tanım varsa (silinmemiş fiyat kodunda gün tipli
 *    fiyat satırı VE o gün tipi takvimde kullanılmış) ayar açık yazılır, fiyat değişmez; yalnız takvim ya da yalnız fiyat satırı varsa fiyat
 *    zaten değişmediğinden kapalı kalır.
 * Her değişiklik denetim kaydına yazılır. Yeniden çalıştırılabilir: değer zaten aynıysa dokunmaz.
 */
return new class extends Migration
{
    private const KEY = 'reservation.options';

    private const STATUSES = ['status_after_check_in' => 'dirty', 'status_after_audit_occupied' => 'dirty', 'status_after_check_out' => 'dirty', 'status_after_no_show' => 'none'];

    public function up(): void
    {
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            $row = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->first();
            $stored = $row && is_string($row->value) ? (array) json_decode($row->value, true) : [];
            $new = $row ? self::STATUSES : [];
            if (! array_key_exists('day_type_rates', $stored) && $this->dayTypesPriced((int) $propertyId)) {
                $new['day_type_rates'] = true;
            }
            $changed = array_filter($new, fn ($v, $k) => ($stored[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
            if (! $changed) {
                continue;
            }
            DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
                ['value' => json_encode(array_replace($stored, $changed)), 'updated_at' => now()] + ($row ? [] : ['created_at' => now()]));
            Audit::record('settings', (int) $propertyId, 'updated', array_intersect_key($stored, $changed) ?: null, $changed,
                self::KEY.': otelin Fidelio Reservation ayarları (oda durumu; gün tipi fiyatı)', (int) $propertyId, 'migration');
        }
    }

    public function down(): void
    {
        // Ayar değeri geri alınmaz: önceki değer denetim kaydında
    }

    /** Silinmemiş fiyat kodunda gün tipli fiyat satırı var ve o gün tipi tesisin takviminde kullanılmış mı. */
    private function dayTypesPriced(int $propertyId): bool
    {
        return DB::table('pms_rate_amounts as a')->join('pms_rate_codes as rc', 'rc.id', '=', 'a.rate_code_id')
            ->where('rc.property_id', $propertyId)->whereNull('rc.deleted_at')->whereNotNull('a.day_type_id')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('pms_day_type_calendar as c')->where('c.property_id', $propertyId)->whereColumn('c.day_type_id', 'a.day_type_id'))
            ->exists();
    }
};
