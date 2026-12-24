<?php

namespace App\Support\Audit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Değişiklik kaydının ekrandaki metni (partials/audit-changes): tablo ve bilinen alan adları ekran dilinde, bilinmeyen ad olduğu gibi;
 * değerlerde JSON ve sınıf adı görünmez. Kayıttaki değer değişmez, kesilmez.
 */
class AuditText
{
    /** Adında is_, _allowed gibi bir ek olmayan evet / hayır alanları (0/1 olarak saklanır). */
    private const FLAGS = [
        'can_start', 'open_for_pickup', 'include_in_meal_plan', 'deducts_inventory', 'free_of_charge', 'terms_missing', 'no_post', 'credit_limit_unlimited', 'unlimited',
        'for_lost', 'for_found', 'for_both', 'show_on_check_in', 'marketing_consent', 'no_mailing', 'no_emailing', 'store_private_data',
        'share_rate_together', 'calculate_share_price_together', 'wants_turndown', 'refresh_exchange_at_checkin', 'print_rate', 'requires_note', 'requires_deposit', 'uses_block_rate', 'passed',
        'not_sold_alone', 'print_separately', 'post_zero', 'direct_debit', 'non_hotel_revenue', 'open_cash_drawer', 'post_tax_only',
        'ask_currency_change',
        'must_change_password', 'auto_linked', 'fx_refresh_at_check_in',
    ];

    /** Kullanıcı no tutan, adı _by ile bitmeyen alanlar. */
    private const USERS = ['user_id', 'sales_user_id'];

    /**
     * Alan ya da tablo adı ("pms_profile_addresses", "city", "pms_x.profile_id", "live_sync.enabled", "2026-12-01 rooms_sold"). Ayar ve
     * kod tablosu alanlarının adı kendi ekranlarındakiyle aynıdır.
     */
    public static function label(string $name): string
    {
        if (preg_match('/^(\d{4})-(\d\d)-(\d\d)(?: (.+))?$/', $name, $m)) {   // gece / gün anahtarı
            return $m[3].'.'.$m[2].'.'.$m[1].(isset($m[4]) ? ' · '.self::label($m[4]) : '');
        }
        if (str_contains($name, '.')) {
            [$group, $field] = explode('.', $name, 2);
            $labels = $group === 'checklist' ? [__('pms.migration.checklist'), self::text('pms.migration.steps.'.$field) ?? $field]
                : [str_starts_with($group, 'pms_') ? self::label($group) : self::text('pms.migration.mod.'.$group), self::label($field)];

            return $labels[0] === null ? $name : implode(' · ', $labels);
        }
        foreach (['pms.audit_log.tables.', 'pms.audit_log.fields.', 'pms.codes.fields.', 'pms.global.f.', 'validation.attributes.'] as $prefix) {
            if (($text = self::text($prefix.$name)) !== null) {
                return $text;
            }
        }
        if (str_starts_with($name, 'pms_')) {   // kaydın kendi tablosu: kod tablosu ekranının adı ya da kayıt türü
            return self::text('pms.codes.tables.'.substr($name, 4)) ?? self::text('pms.audit_log.types.'.Str::singular(substr($name, 4))) ?? $name;
        }

        return $name;
    }

    /** Kaydı yapan: kullanıcı adı; kullanıcısız kayıtta kaynağı (ör. Fidelio aktarımı, QA ay), bilinmiyorsa "sistem". */
    public static function who(object $log): string
    {
        if (($log->username ?? null) !== null) {
            return (string) $log->username;
        }

        return self::text('pms.audit_log.sources.'.($log->source ?? '')) ?? __('pms.audit_log.system');
    }

    /** Kayıt türünün adı ("reservation", "code:vip_levels"); bilinmeyen tür olduğu gibi. */
    public static function type(string $type): string
    {
        return self::text(str_starts_with($type, 'code:') ? 'pms.codes.tables.'.substr($type, 5) : 'pms.audit_log.types.'.$type) ?? $type;
    }

    /** İşlemin adı; bilinmeyen işlem olduğu gibi. */
    public static function action(string $action): string
    {
        return self::text('pms.audit_log.actions.'.$action) ?? $action;
    }

    /** Evet / hayır alanı mı (veritabanında 0/1 durur). */
    public static function isFlag(string $field): bool
    {
        return preg_match('/^(is|closed_to|includes|disabled|applies)_|_allowed$|_enabled$/', $field) === 1 || in_array($field, self::FLAGS, true);
    }

    /** Kullanıcı no tutan alan mı; Fidelio'nun kullanıcısı (legacy_…) metindir. */
    public static function isUser(string $field): bool
    {
        return in_array($field, self::USERS, true) || (str_ends_with($field, '_by') && $field !== 'group_by' && ! str_starts_with($field, 'legacy_'));
    }

    private static function text(string $key): ?string
    {
        return is_string($text = __($key)) && $text !== $key && $text !== '' ? $text : null;
    }

    /** @return array<int, string> kullanıcı no => kullanıcı adı (istek boyunca bir kez okunur) */
    private static function users(): array
    {
        return once(fn () => DB::table('pms_users')->pluck('username', 'id')->all());
    }

    /** Satır listesi mi ({"tablo": [satır, …]}): ekranda satır satır açılır. */
    public static function isRows(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value) && count(array_filter($value, 'is_array')) === count($value);
    }

    /** Değerin tam metni: listede virgül, iç içe alanda "Alan: değer; …"; boş değer "—". */
    public static function value(mixed $value, string $field = ''): string
    {
        if (is_string($value) && preg_match('/^\s*[\[{]/', $value) && is_array($decoded = json_decode($value, true))) {
            $value = $decoded;   // JSON kolonu metin olarak saklanmış
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = array_is_list($value) ? self::value($v, $field) : self::label((string) $k).': '.self::value($v, (string) $k);
            }

            return $parts ? implode(array_is_list($value) ? ', ' : '; ', $parts) : '—';
        }
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_bool($value) || (self::isFlag($field) && in_array((string) $value, ['0', '1'], true))) {
            return __($value ? 'pms.common.yes' : 'pms.common.no');
        }
        if ($field === 'share_role' && ($text = self::text('pms.share.roles.'.$value)) !== null) {
            return $text;
        }
        if ($field === 'share_rate_mode' && ($text = self::text('pms.share.prices.'.$value)) !== null) {   // SORU-49
            return $text;
        }
        if (self::isUser($field) && ctype_digit((string) $value)) {
            return self::users()[(int) $value] ?? '#'.$value;
        }
        if (is_string($value) && str_starts_with($value, 'App\\')) {   // App\Domain\Reservations\Models\Reservation → Rezervasyon
            return self::text('pms.audit_log.types.'.Audit::typeOf($value)) ?? class_basename($value);
        }

        return (string) $value;
    }

    /**
     * Silinen satırın dolu alanları.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, string> alan adı => tam değer
     */
    public static function row(array $row): array
    {
        $out = [];
        foreach ($row as $field => $value) {
            if ($value !== null && $value !== '') {
                $label = self::label((string) $field);
                $out[isset($out[$label]) ? $label.' ('.$field.')' : $label] = self::value($value, (string) $field);
            }
        }

        return $out;
    }

    /** Kapalı satırdaki özet: kimlik ve zaman alanları dışındaki değerler. */
    public static function summary(array $rows): string
    {
        $hide = array_flip(['property_id', 'created_at', 'updated_at', 'created_by', 'updated_by', 'value_normalized', 'document_number_hash', 'legacy_id']);
        $show = fn (array $r) => implode(', ', array_filter(array_map(fn ($f, $v) => isset($hide[$f]) || $f === 'id' || str_ends_with((string) $f, '_id') || $v === null || $v === '' ? null
            : self::value($v, (string) $f), array_keys($r), $r), fn ($v) => $v !== null));

        return implode(' | ', array_filter(array_map($show, $rows)));
    }
}
