<?php

namespace App\Domain\Migration\Center;

/**
 * Geçiş kayıtlarındaki notlar (pms_migration_changes.note, pms_legacy_import_errors.error) zamanlayıcıda /
 * komut satırında yazılır: dil o anki CLI dilidir. Bu yüzden metin değil anahtar + parametre saklanır
 * ("@{"k":"pms.migration.room_occupied","p":{…}}") ve gösterirken ekranın dilinde çevrilir (HATA-36).
 * Eski serbest metin kayıtlar olduğu gibi gösterilir.
 *
 * Parametre değeri "@pms.…" ise o da ekranın dilinde çevrilir (iç içe not: "form" => '@pms.fidelio_sync.forms.sid'); liste değerin her öğesi
 * böyle çevrilip virgülle birleştirilir ("steps" => ['@pms.migration.steps.last_audit', …], HATA-152). Metin parametrelerindeki
 * süslü parantezler yuvarlağa çevrilir: not tek düzeyli kalır, render onu bulur (HATA-146).
 */
final class MigrationNote
{
    private const PATTERN = '/@(\{"k":"pms\.[A-Za-z0-9_.]+","p":(?:\{[^{}]*\}|\[\])\})/u';

    /** @param array<string, scalar|list<scalar>|null> $params */
    public static function make(string $key, array $params = []): string
    {
        $safe = fn ($v) => is_string($v) ? strtr($v, '{}', '()') : $v;
        $params = array_map(fn ($v) => is_array($v) ? array_values(array_map($safe, $v)) : $safe($v), $params);

        return '@'.json_encode(['k' => $key, 'p' => (object) $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Metindeki bütün kodlu notları o anki dile (ya da verilen dile) çevirir (gömülü olanlar dahil: "123: @{…}"). */
    public static function render(?string $note, ?string $locale = null): ?string
    {
        if ($note === null || ! str_contains($note, '@{"k":')) {
            return $note;
        }

        return preg_replace_callback(self::PATTERN, function (array $m) use ($locale) {
            $d = json_decode($m[1], true);

            return is_array($d) ? (string) __($d['k'], array_map(fn ($v) => is_array($v) ? implode(', ', array_map(fn ($i) => self::param($i, $locale), $v))
                : self::param($v, $locale), (array) ($d['p'] ?? [])), $locale) : $m[0];
        }, $note) ?? $note;
    }

    private static function param(mixed $v, ?string $locale): string
    {
        return is_string($v) && preg_match('/^@pms\.[A-Za-z0-9_.]+$/', $v) ? (string) __(substr($v, 1), [], $locale) : (string) $v;
    }
}
