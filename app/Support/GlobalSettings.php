<?php

namespace App\Support;

use App\Support\Audit\Audit;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio Global Settings karşılığı (Generic, Billing 1–4, Accounts Receivable, Night Audit, Profile). Varsayılanlar Rocks Hotel'in
 * Fidelio ekranlarından (01.12.2026). Her grup pms_settings'te "global.{grup}" anahtarında; otel adı / adres / vergi bilgileri pms_properties'te.
 * Otelin kullanmadığı ya da RS PMS'te karşılığı olmayan seçenekler alınmadı;
 * ekranda işlevsiz alan yoktur (GlobalSettingsEffectTest). Kaldırılan alanın kayıtlı değeri silinmez (save), nedenleri docs/29 §2.
 *
 * Alan türü: bool, int, money, text:N, select:a|b|c, code:tablo (o tablonun kodları), country, lang, locale (arayüz dili).
 */
class GlobalSettings
{
    /** Otel bilgileri (pms_properties sütunları) — Generic sekmesinde. */
    public const PROPERTY_FIELDS = ['name' => 'text:150', 'address' => 'text:500', 'city' => 'text:100', 'country_code' => 'country', 'phone' => 'text:30',
        'email' => 'text:190', 'website' => 'text:190', 'tax_office' => 'text:100', 'tax_number' => 'text:30'];

    /** @var array<string, array<string, array{0: string, 1: mixed}>> grup => alan => [tür, varsayılan] */
    public const GROUPS = [
        'generic' => [
            'zip' => ['text:20', '9000'], 'mobile' => ['text:30', null], 'fax' => ['text:30', '+90 392 650 0404'],
            'bank_name' => ['text:100', null], 'bank_account' => ['text:50', null], 'bank_clearing' => ['text:30', null], 'bank_iban' => ['text:40', null], 'bank_bic' => ['text:20', null],
            'startup_language' => ['locale', null], 'first_day_of_week' => ['select:1|7', '1'],
            'login_lockout_attempts' => ['int', 5],   // art arda hatalı şifrede kilit (0 = kapalı), EKSIK-43
        ],
        'billing' => [
            'posting_warning_limit' => ['money', 1000.00], 'checkout_without_closing_folio' => ['bool', true], 'auto_fa_on_checkout' => ['bool', true],
            'notify_messages_before_checkout' => ['bool', true], 'payment_receipts' => ['bool', true], 'foreign_currency_cards' => ['bool', true],
            'show_zero_postings' => ['bool', false], 'telephone_details_on_invoice' => ['bool', true], 'petty_cash_receipt' => ['bool', true],
            'fa_default_market' => ['code:pms_market_segments', 'COG'], 'fa_default_source' => ['code:pms_source_codes', null],
            'fa_market_mandatory' => ['bool', false], 'fa_source_mandatory' => ['bool', false], 'proforma_invoice' => ['bool', true],
            'tax_exemption_handling' => ['bool', false],   // SORU-13
            'default_credit_limit' => ['money', 0.0],   // kredi limiti: folyo / rezervasyonda limit yoksa (0 = yok), CreditLimitService
            'penalty_transaction_code' => ['code:pms_transaction_codes', '105'],   // SORU-19: iptal / no-show cezası kodu (CancellationPenaltyService)
            'pos_reject_over_limit' => ['bool', true],   // SORU-20 / HATA-90: Simphony oda hesabı kredi limitini aşarsa çek reddedilir (MessageHandler)
            'blind_cashier_closing' => ['bool', false],   // Geliştirici 1: kör sayım — kapanışta sistem tutarı gösterilmez (CashierController), Varsayılan (Suite8): kapalı
            'no_show_penalty_non_guaranteed' => ['bool', false],   // SORU-22: Varsayılan (Suite8): yalnız garantili rezervasyona no-show cezası
            'deposit_request_same_currency_only' => ['bool', false],   // SORU-26: Varsayılan (Suite8) kapalı — başka dövizle depozito da isteğe sayılır
            'refund_cap_credit_balance' => ['bool', true],   // SORU-35: Varsayılan (Suite8) açık — iade alacak bakiyesini aşamaz (cashiering.refund_override + neden)
            'negative_post_requires_permission' => ['bool', true],   // SORU-33: Varsayılan (Suite8) açık — eksi harcama kaydı cashiering.post_negative ister
        ],
        'ar' => [
            'account_number_mandatory' => ['bool', false], 'account_auto_creation' => ['bool', true],
            'default_account_type' => ['code:pms_ar_account_types', 'CMP'],
            'internal_payment_department' => ['code:pms_transaction_codes', '993'], 'check_credit_limit_on_checkout' => ['bool', false],
            'create_new_invoice' => ['bool', true], 'print_payment_receipt' => ['bool', true],
            'closed_transactions_days' => ['int', 90], 'print_zero_balance' => ['bool', false],
        ],
        'night_audit' => [
            'country_mandatory' => ['bool', true], 'nationality_mandatory' => ['bool', false], 'post_zero_room_charges' => ['bool', false],
            'delete_logs_after_days' => ['int', 999], 'availability_forecast_days' => ['int', 365],
            // Suite8 "Check Imbalance Accounts". Eski etkisiz alan (check_imbalance) otelde açık kayıtlı: kapanışı kendiliğinden durdurmasın diye
            // yeni anahtar, kapalı gelir (docs/29 §2)
            'check_imbalance_accounts' => ['bool', false],
            'stale_minutes' => ['int', 10],   // HATA-112: sinyali bu kadar dakika gelmeyen "running" kapanış takılı sayılır
            // Arayüzlere FIAS NS / NE (gece kapanışı başı / sonu). Varsayılan (Suite8): yalnız LR'de NS / NE bildiren arayüze (PbxService::nightAudit)
            'interface_signal' => ['select:declared|always|off', 'declared'],
            // SORU-28: takılı kapanışta folyo kaydı. Varsayılan (Suite8): hayır — iş günü kapanış bitene kadar kilitli (NightAuditGate)
            'stale_allows_postings' => ['bool', false],
            'cancel_expired_waitlist' => ['bool', true],   // HATA-123: gelişi geçen bekleme listesi iptal edilir (sebep WLX). Varsayılan (Suite8): açık
            // pms:health: iş günü bu saate (otel saati) kadar kapanmadıysa "gece kapanışı yapılmadı". Varsayılan: 6 (Suite8'de gece kapanışı sabaha bitmiş olur)
            'health_due_hour' => ['int', 6],
            // SORU-31: çıkışı yapılmamış misafir (günübirlik dahil) kapanışta. Varsayılan (Suite8): kapalı — kapanış durur, amir onayı bir gece
            // uzatır ve geceyi yazar; açıkken kapanış kendiliğinden uzatır
            'auto_extend_due_outs' => ['bool', false],
        ],
        // Suite8 Reservation 2 → Exchange rates (default values): dövizli fiyat kodu / paket / sabit ücretin kuru (ContractExchangeRate).
        // Sıra: rezervasyon > fiyat kodu > bu ayar. Otelin Fidelio ayarı (24.12.2026): girişte yenile açık, yöntem Not automatic.
        'exchange' => [
            'refresh_at_check_in' => ['bool', true],
            'refresh_method' => ['select:not_automatic|monthly|day_of_month|day_of_week|x_days_after_arrival|no_contracted_rate', 'not_automatic'],
            'refresh_value' => ['int', 0],   // day_of_month: ayın günü (1–31), x_days_after_arrival: gün sayısı; 0 = boş
            'refresh_day' => ['select:1|2|3|4|5|6|7', '1'],   // day_of_week: ISO gün (1 = pazartesi)
        ],
        // Suite8 Policies 6 (Setup → Global Settings): politika kurallarının uygulanışı (PolicyActions). Otelin Fidelio ayarı (24.12.2026):
        // depozito Automatic, iptal Ask, no-show Do nothing. Ceza departman kodu billing.penalty_transaction_code (105). Kayıt metni boşsa
        // RS PMS'in varsayılan metni.
        'policies' => [
            'deposit_action' => ['select:none|automatic', 'automatic'],
            'deposit_disable_existing' => ['bool', false],
            'cancellation_action' => ['select:none|ask|automatic', 'ask'],
            'cancellation_text' => ['text:60', 'Cancellation Amount'],
            'no_show_action' => ['select:none|automatic', 'none'],
            'no_show_text' => ['text:60', 'No Show amount'],
        ],
        // Suite8 Policies 6 → Early Arrival / Late Departure (EarlyLateFeeService). Otelin Fidelio ayarı: ikisi de Do nothing, tampon 0.
        // Departman kodunun varsayılanı yok (otelin kodu bilinmiyor); kodsuz Ask / Automatic kaydedilmez. Metin boşsa RS PMS'in metni.
        'early_late' => [
            'early_arrival_action' => ['select:none|ask|automatic', 'none'],
            'early_arrival_buffer' => ['int', 0],
            'early_arrival_code' => ['code:pms_transaction_codes', null],
            'early_arrival_text' => ['text:60', null],
            'late_departure_action' => ['select:none|ask|automatic', 'none'],
            'late_departure_buffer' => ['int', 0],
            'late_departure_code' => ['code:pms_transaction_codes', null],
            'late_departure_text' => ['text:60', null],
        ],
        // SORU-23: gece kapanışı MUR / DND işaretlerini silsin mi — Varsayılan (Suite8): hayır, işaretler kalır
        'housekeeping' => [
            'night_audit_reset_dnd_mur' => ['bool', false],
            'turndown_enabled' => ['bool', false],   // Varsayılan: kapalı; otel açar (Suite8 Turndown)
        ],
        // Logo aktarımı (docs/05) — otel kararı bekleyenler Varsayılan: gece kapanışından sonra parti üret (açık), eksik eşleme gece kapanışını
        // durdurmaz (kapalı; eşlemeler girilip canlıya geçince açılır), yöntem XML dosyası (REST / LObjects otel Logo bilgilerini verince).
        // Firma / dönem / fiş tipi / iş yeri / bölüm Logo'da doğrulanacak. Kimlik bilgisi burada tutulmaz.
        'logo' => [
            'auto_generate_after_audit' => ['bool', true], 'block_audit_on_missing_mapping' => ['bool', false],
            'transport' => ['select:xml|rest|lobjects', 'xml'], 'firm_no' => ['text:10', null], 'period_no' => ['text:10', null],
            'slip_type' => ['int', 4], 'division' => ['text:10', null], 'department' => ['text:10', null],
        ],
        'profile' => [
            'default_language' => ['lang', 'tr'], 'default_country' => ['country', 'TR'],
            'zip_upper_case' => ['bool', true], 'duplicate_search' => ['bool', true], 'check_duplicates_after_edit' => ['bool', true], 'duplicate_search_name_only' => ['bool', true], 'phone_country_code' => ['text:5', '90'],
            'show_more_fields' => ['bool', true], 'no_mailing_on_new_profile' => ['bool', false],
        ],
        // SORU-30: basılı kayıt kartı / polis formunda belge numarası. Varsayılan (Suite8): tam numara (ana misafir ve refakatçiler);
        // açılırsa yalnız son 4 hane. Ekrandaki rezervasyon kartında numara her zaman maskeli.
        'registration_card' => [
            'mask_document_no' => ['bool', false],
        ],
        // Doluluğa göre fiyat (OccupancyRateService). Varsayılan (Suite8): kural fiyat hesaplanırken uygulanır, rezervasyonda sabit kalır
        // (fiyat yeniden hesaplanmadıkça); "off" kuralları kapatır.
        'rates' => [
            'occupancy_rate_mode' => ['select:booking|off', 'booking'],
        ],
    ];

    public const LANGUAGES = ['tr' => 'Türkçe', 'en' => 'English', 'de' => 'Deutsch', 'ru' => 'Русский', 'he' => 'עברית', 'ar' => 'العربية'];

    /**
     * Departman kodu alanlarının seçilebilir kod türü (tek kural: ekrandaki liste, sunucu doğrulaması ve kodu kullanan servis). Ceza kodu
     * gelir kodudur (ödeme / depozito kodu değil, CancellationPenaltyService::code); iç ödeme departmanı ödeme ya da iç (internal) kodudur, depozitodan mahsup kodu ödeme / depozito kodudur.
     *
     * @var array<string, array{0: 'in'|'not', 1: list<string>}>
     */
    public const TRANSACTION_CODE_TYPES = [
        'penalty_transaction_code' => ['not', ['payment', 'deposit']],
        'early_arrival_code' => ['not', ['payment', 'deposit', 'paid_out', 'ar_transfer', 'internal']],   // gelir kodu (EarlyLateFeeService::code)
        'late_departure_code' => ['not', ['payment', 'deposit', 'paid_out', 'ar_transfer', 'internal']],
        'internal_payment_department' => ['in', ['payment', 'internal']],   // otelin kodu 993 "internal" türünde (eski liste yalnız ödeme gösterip onu düşürüyordu)
        'deposit_applied_code' => ['in', ['payment', 'deposit']],   // Rezervasyon seçeneği (ReservationOptionsService::depositAppliedCode)
    ];

    /** @var array<string, bool> tablo => deleted_at sütunu var mı */
    private static array $softDeletes = [];

    /** Kod alanında seçilebilir kodlar (code:tablo): otelin, silinmemiş; departman kodunda etkin ve alanın türünde (TRANSACTION_CODE_TYPES). */
    public static function codeQuery(int $propertyId, string $field, string $table): Builder
    {
        return self::codeRule(DB::table($table)->where('property_id', $propertyId), $field, $table);
    }

    /**
     * @template T of Builder|EloquentBuilder
     *
     * @param  T  $query
     * @return T
     */
    public static function codeRule(Builder|EloquentBuilder $query, string $field, string $table = 'pms_transaction_codes'): Builder|EloquentBuilder
    {
        if (self::$softDeletes[$table] ??= Schema::hasColumn($table, 'deleted_at')) {
            $query->whereNull($table.'.deleted_at');
        }
        if ($table === 'pms_transaction_codes') {
            $query->where($table.'.is_active', true);
            if ([$op, $types] = self::TRANSACTION_CODE_TYPES[$field] ?? null) {
                $op === 'in' ? $query->whereIn($table.'.type', $types) : $query->whereNotIn($table.'.type', $types);
            }
        }

        return $query;
    }

    /** @var array<string, array<string, mixed>>|null kapsam içinde okunan gruplar (remember) */
    private static ?array $memo = null;

    /**
     * Performans: $fn süresince her grup bir kez okunur (gece kapanışı yüzlerce oda / kayıt için aynı ayarı sorar). Kapsam içinde save()
     * belleği tazeler; kapsam dışında her okuma veritabanından.
     */
    public static function remember(callable $fn): mixed
    {
        if (self::$memo !== null) {
            return $fn();
        }
        self::$memo = [];
        try {
            return $fn();
        } finally {
            self::$memo = null;
        }
    }

    /** @return array<string, mixed> */
    public static function get(int $propertyId, string $group): array
    {
        if (self::$memo !== null) {
            return self::$memo[$propertyId.'.'.$group] ??= self::read($propertyId, $group);
        }

        return self::read($propertyId, $group);
    }

    /** @return array<string, mixed> */
    private static function read(int $propertyId, string $group): array
    {
        $stored = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', 'global.'.$group)->value('value');
        $stored = is_string($stored) ? (array) json_decode($stored, true) : [];
        $defaults = array_map(fn ($f) => $f[1], self::GROUPS[$group]);

        return array_replace($defaults, array_intersect_key($stored, $defaults));
    }

    public static function value(int $propertyId, string $group, string $field): mixed
    {
        return self::get($propertyId, $group)[$field] ?? null;
    }

    /** @param array<string, mixed> $values */
    public static function save(int $propertyId, string $group, array $values, ?int $userId): void
    {
        $old = self::get($propertyId, $group);
        $new = array_replace($old, array_intersect_key($values, $old));
        $stored = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', 'global.'.$group)->value('value');
        $stored = is_string($stored) ? (array) json_decode($stored, true) : [];   // ekrandan kaldırılmış alanların kayıtlı değeri korunur
        $changed = array_filter($new, fn ($v, $k) => ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            Audit::record('settings', $propertyId, 'updated', array_intersect_key($old, $changed), $changed, 'global.'.$group, $propertyId);
        }
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => 'global.'.$group],
            ['value' => json_encode($new + $stored), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
        if (self::$memo !== null) {
            unset(self::$memo[$propertyId.'.'.$group]);
        }
    }
}
