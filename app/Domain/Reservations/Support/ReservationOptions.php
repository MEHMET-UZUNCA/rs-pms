<?php

namespace App\Domain\Reservations\Support;

use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fidelio Global Settings → Reservation (5 Rates → Reservation 1) karşılığı. Varsayılanlar Rocks Hotel'in Fidelio ayarlarından
 * (26.11.2026). pms_settings "reservation.options" anahtarında saklanır; Ayarlar → Rezervasyon seçenekleri ekranından değişir.
 * Ekran sekmeli (TABS); otelde kapalı olup RS PMS'te karşılığı olmayan seçenekler (turnaway, party, room owner, hourly rates …) alınmadı,
 * listesi docs/07-arayuz.md "Rezervasyon seçenekleri".
 */
class ReservationOptions
{
    public const KEY = 'reservation.options';

    /** Oda durumu seçenekleri: "none" = No Action. */
    public const ROOM_STATUSES = ['none', 'dirty', 'clean', 'inspected'];

    /** Kirli (Dirty / Pick Up) odaya giriş: izin ver / uyar / engelle. */
    public const DIRTY_CHECK_IN = ['allow', 'warn', 'block'];

    /** B5: kontrol listesi isteğe bağlı (Varsayılan (Suite8)) / zorunlu. */
    public const INSPECTION_CHECKLIST = ['optional', 'required'];

    /** Blok kodu biçimi harfleri (Suite8 Reservation 3 → Block code format): D gün, M ay, Y yıl, C firma, N blok adı, B rezervasyonu yapan. */
    public const BLOCK_CODE_LETTERS = 'DMYCNB';

    public const DEFAULTS = [
        'check_in_time' => '14:00', 'check_out_time' => '12:00',
        'day_use_check_in_time' => '14:00', 'day_use_check_out_time' => '18:00',
        'day_use_same_day_arrival' => true,          // HATA-117, Varsayılan (Suite8): günübirliğin günü aynı odaya geceleyecek misafir gelebilir (uyarıyla)
        // Rocks (otelin Fidelio Global Settings → Reservation 1 ekranı, kullanıcı talimatı 24.12.2026): girişte, gece kapanışında dolu odada ve
        // çıkışta oda Dirty olur; no-show'da değişmez. Paylaşımdaki ikinci girişte ve içeride misafiri olan odada kirli oda sorulmaz.
        'status_after_check_in' => 'dirty',          // Room Status after Check In
        'status_after_check_out' => 'dirty',         // Room Status after Check Out
        'status_after_audit_occupied' => 'dirty',    // Room Status after N/A if occupied
        'status_after_no_show' => 'none',            // Room Status after No Show
        'dirty_room_check_in' => 'warn',             // kirli odaya giriş (Elektraweb parametresi): allow / warn / block
        'inspection_checklist' => 'optional',        // B5: Inspected için kontrol listesi: optional (Varsayılan (Suite8)) / required
        // Web sitesinden gelen rezervasyonlar (Web API POST /reservations): kodlar boşsa web rezervasyonu kapalıdır
        'web_reservation_type' => null, 'web_market' => null, 'web_source' => null, 'web_status' => 'confirmed',
        'market_code_mandatory' => true,
        'deposit_applied_code' => '905',             // HATA-55: güvence depozitosu kesintisinde folyoya yazılan "depozitodan mahsup" ödeme kodu
        'calculate_share_price_together' => false,   // SORU-50, Varsayılan (Suite8): Reservation 3 → Calculate Share Price Together (ShareRate)
        // Otelin Fidelio Reservation 1 ekranı (açık olanlar)
        'deposit_include_fixed_charges' => true,     // Add fixed charges to total amount for deposits (DepositPolicyService, yüzde kuralı)
        'show_acceptable_waitlist' => true,          // Display acceptable reservations automatically (AcceptableWaitlist)
        'show_original_rate' => true,                // Show original rate amount (StayAmounts)
        'show_extra_charges' => true,                // Show sum of extra charges (StayAmounts)
        'group_nationality' => true,                 // Groups Nationality Handling: blokta uyruk alanı
        'blocks_in_meal_plan' => true,               // Blocks in meal plan forecast (MealPlanService)
        'block_meal_plan_default' => false,          // Include by default: yeni blokta işaretli gelsin mi
        'queue_rooms' => true,                       // Queue Rooms Handling
        'meal_plan' => true,                         // Meal plan functionality
        // Meal Plan defaults: ilk gün / çıkış günü / günübirlik rezervasyonda hangi öğünler sayılır
        'meals_first_day' => ['breakfast' => false, 'lunch' => false, 'dinner' => true],
        'meals_departure_day' => ['breakfast' => true, 'lunch' => true, 'dinner' => false],
        'meals_day_use' => ['breakfast' => false, 'lunch' => true, 'dinner' => false],
        // Reservation 2 (otelin değerleri, 24.12.2026)
        'multiple_guest_profile' => true,            // Multiple guest profile functionality: kartta ek misafirler
        'adults_match_linked_guests' => false,       // Number of adults must match linked guests: açıkken kişi sayısı tutmayan tek odalı kayıt girişte reddedilir
        'show_guest_age' => false,                   // Show age column for accompanying guests
        'meal_forecast_guests' => true,              // Display guests on mealplan forecast screen: öğün sayılarında günün misafir listesi, ek misafirlerle
        'copy_guests_to_add_on' => true,             // "Do not copy multi guests to add on reservation" kapalı: kopyalanan rezervasyona ek misafirler de geçer
        'ask_currency_change' => false,              // Ask if new rate code has different currency (kılavuz varsayılan yazmaz: kapalı)
        // Reservation 3 / 4
        'block_code_format' => 'CCCMMYY',            // Block code format: yeni blokta kod bu biçimle dolar (değiştirilebilir)
        // Rates 5
        'calculate_rate_promotions' => true,         // Calculate Rate Promotions (posting: No posting — indirim gece fiyatından düşülür)
        'day_type_rates' => false,                   // Calculate day type rates: kapalıyken gün tipi takvimi fiyata uygulanmaz
    ];

    /**
     * Ekran: sekme => alanlar. "global:grup" o Genel ayarlar grubunun bütün alanları, "global:grup.alan" tek alan (GlobalSettings; grup bu
     * dalda yoksa sekmede görünmez). Her sekme ayrı kaydedilir; kaydedilen sekmenin dışındaki değerler değişmez.
     */
    /**
     * Yalnız başka alanın belli değerinde anlamlı alanlar (ekranda gizlenir; doğrulama alanın sahibinde): kur yenileme (Dev1, global.exchange)
     * değeri yalnız ayın günü / gelişten X gün sonra, gün yalnız haftanın günü yönteminde.
     */
    public const SHOW_WHEN = [
        'refresh_value' => ['refresh_method', ['day_of_month', 'x_days_after_arrival']],
        'refresh_day' => ['refresh_method', ['day_of_week']],
    ];

    public const TABS = [
        'general' => ['check_out_time', 'check_in_time', 'day_use_check_out_time', 'day_use_check_in_time', 'day_use_same_day_arrival', 'queue_rooms', 'show_acceptable_waitlist'],
        'room_status' => ['status_after_check_in', 'status_after_check_out', 'status_after_audit_occupied', 'status_after_no_show', 'dirty_room_check_in', 'inspection_checklist'],
        'meal_plan' => ['meal_plan', 'meal_forecast_guests', 'blocks_in_meal_plan', 'block_meal_plan_default', 'meals'],
        'exchange' => ['global:exchange', 'ask_currency_change'],
        'guests' => ['multiple_guest_profile', 'adults_match_linked_guests', 'show_guest_age', 'copy_guests_to_add_on', 'calculate_share_price_together'],
        'rates' => ['show_original_rate', 'show_extra_charges', 'calculate_rate_promotions', 'day_type_rates'],
        'block' => ['block_code_format', 'group_nationality'],
        'policies' => ['global:policies', 'global:billing.penalty_transaction_code', 'deposit_include_fixed_charges', 'deposit_applied_code'],
        'web' => ['web_reservation_type', 'web_market', 'web_source', 'web_status'],
    ];

    /** Alan türü: time, bool, status, select:a|b, code:tablo, text:N, meals (üç öğün grubu), payment_code. */
    public const TYPES = [
        'check_in_time' => 'time', 'check_out_time' => 'time', 'day_use_check_in_time' => 'time', 'day_use_check_out_time' => 'time',
        'status_after_check_in' => 'status', 'status_after_check_out' => 'status', 'status_after_audit_occupied' => 'status', 'status_after_no_show' => 'status',
        'dirty_room_check_in' => 'select:allow|warn|block', 'inspection_checklist' => 'select:optional|required',
        'web_reservation_type' => 'code:pms_reservation_types', 'web_market' => 'code:pms_market_segments', 'web_source' => 'code:pms_source_codes',
        'web_status' => 'select:confirmed|tentative', 'deposit_applied_code' => 'payment_code', 'block_code_format' => 'block_format', 'meals' => 'meals',
    ];

    /** @return list<string> sekmenin bu ayardaki (reservation.options) alanları; "meals" üç öğün grubudur */
    public static function tabOptions(string $tab): array
    {
        $out = [];
        foreach (self::TABS[$tab] ?? [] as $f) {
            if ($f === 'meals') {
                array_push($out, 'meals_first_day', 'meals_departure_day', 'meals_day_use');
            } elseif (! str_starts_with($f, 'global:')) {
                $out[] = $f;
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> sekmenin Genel ayarlar alanları: grup => alanlar (grup bu dalda tanımlı değilse yok) */
    public static function tabGlobals(string $tab): array
    {
        $out = [];
        foreach (self::TABS[$tab] ?? [] as $f) {
            if (! str_starts_with($f, 'global:')) {
                continue;
            }
            [$group, $field] = array_pad(explode('.', substr($f, 7), 2), 2, null);
            $fields = GlobalSettings::GROUPS[$group] ?? null;
            if ($fields === null || ($field !== null && ! isset($fields[$field]))) {
                continue;
            }
            $out[$group] = array_values(array_unique(array_merge($out[$group] ?? [], $field ? [$field] : array_keys($fields))));
        }

        return $out;
    }

    public static function type(string $field): string
    {
        return self::TYPES[$field] ?? match (true) {
            is_bool(self::DEFAULTS[$field] ?? null) => 'bool', is_array(self::DEFAULTS[$field] ?? null) => 'meals', default => 'text:20'
        };
    }

    /**
     * Blok kodu önerisi (Suite8 Block code format, ör. CCCDDMMYY → BBC170709): harf sayısı kadar parça; C firma, N blok adı, B rezervasyonu
     * yapan (harf / rakam, büyük harf), D / M / Y başlangıç günü / ayı / yılı (YY iki, YYYY dört hane). Biçim dışı karakter olduğu gibi kalır.
     */
    public static function blockCode(string $format, ?string $company, ?string $name, ?string $booker, ?\DateTimeInterface $start): string
    {
        $text = fn (?string $v) => preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(Str::ascii((string) $v)));
        $out = '';
        foreach (preg_split('/(?<=(.))(?!\1)/', mb_strtoupper($format), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $run) {
            $n = strlen($run);
            $out .= match ($run[0]) {
                'C' => substr($text($company), 0, $n), 'N' => substr($text($name), 0, $n), 'B' => substr($text($booker), 0, $n),
                'D' => $start ? substr($start->format('d'), -$n) : '', 'M' => $start ? substr($start->format('m'), -$n) : '',
                'Y' => $start ? ($n >= 4 ? $start->format('Y') : substr($start->format('y'), -$n)) : '',
                default => preg_replace('/[^A-Z0-9._\-]/', '', $run),
            };
        }

        return substr($out, 0, 20);
    }

    /** @return array<string, mixed> */
    public static function get(int $propertyId): array
    {
        $stored = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value');
        $stored = is_string($stored) ? (array) json_decode($stored, true) : [];

        return array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }

    /** @param array<string, mixed> $options */
    public static function save(int $propertyId, array $options, ?int $userId): void
    {
        $old = self::get($propertyId);
        $value = array_replace($old, array_intersect_key($options, self::DEFAULTS));
        $changed = array_filter($value, fn ($v, $k) => ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            Audit::record('settings', $propertyId, 'updated', array_intersect_key($old, $changed), $changed, self::KEY, $propertyId);
        }
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($value), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Ayardaki oda durumu; "none" ise null (dokunulmaz). */
    public static function roomStatus(int $propertyId, string $option): ?string
    {
        $status = self::get($propertyId)[$option] ?? 'none';

        return $status === 'none' ? null : $status;
    }
}
