<?php

namespace App\Support\Audit;

/**
 * Değişiklik kaydının ekrandaki metni (partials/audit-changes): tablo ve bilinen alan adları ekran dilinde, bilinmeyen ad olduğu gibi;
 * değerlerde JSON ve sınıf adı görünmez. Kayıttaki değer değişmez, kesilmez.
 */
class AuditText
{
    /** Alan ya da tablo adı ("pms_profile_addresses", "city", "pms_x.profile_id"). */
    public static function label(string $name): string
    {
        if (str_contains($name, '.') && str_starts_with($name, 'pms_')) {
            return implode(' · ', array_map(self::label(...), explode('.', $name, 2)));
        }
        foreach (['pms.audit_log.tables.'.$name, 'pms.audit_log.fields.'.$name, 'validation.attributes.'.$name] as $key) {
            if (! str_contains($name, '.') && is_string($text = __($key)) && $text !== $key) {
                return $text;
            }
        }

        return $name;
    }

    /** Kaydı yapan: kullanıcı adı; kullanıcısız kayıtta kaynağı (ör. Fidelio aktarımı, QA ay), bilinmiyorsa "sistem". */
    public static function who(object $log): string
    {
        if (($log->username ?? null) !== null) {
            return (string) $log->username;
        }
        $key = 'pms.audit_log.sources.'.($log->source ?? '');

        return is_string($text = __($key)) && $text !== $key ? $text : __('pms.audit_log.system');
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
                $parts[] = array_is_list($value) ? self::value($v) : self::label((string) $k).': '.self::value($v, (string) $k);
            }

            return $parts ? implode(array_is_list($value) ? ', ' : '; ', $parts) : '—';
        }
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_bool($value) || (preg_match('/^(is|closed|includes|uses)_|_allowed$/', $field) && in_array((string) $value, ['0', '1'], true))) {
            return __($value ? 'pms.common.yes' : 'pms.common.no');
        }
        if (is_string($value) && str_starts_with($value, 'App\\')) {   // App\Domain\Reservations\Models\Reservation → Rezervasyon
            $key = 'pms.audit_log.types.'.Audit::typeOf($value);

            return __($key) === $key ? class_basename($value) : __($key);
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
