<?php

namespace App\Domain\Migration\Center;

/**
 * Geçiş kayıtlarındaki notlar (pms_migration_changes.note, pms_legacy_import_errors.error) zamanlayıcıda /
 * komut satırında yazılır: dil o anki CLI dilidir. Bu yüzden metin değil anahtar + parametre saklanır
 * ("@{"k":"pms.migration.room_occupied","p":{…}}") ve gösterirken ekranın dilinde çevrilir (HATA-36).
 * Eski serbest metin kayıtlar olduğu gibi gösterilir.
 */
final class MigrationNote
{
    private const PATTERN = '/@(\{"k":"pms\.[A-Za-z0-9_.]+","p":(?:\{[^{}]*\}|\[\])\})/u';

    /** @param array<string, scalar|null> $params */
    public static function make(string $key, array $params = []): string
    {
        return '@'.json_encode(['k' => $key, 'p' => (object) $params], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Metindeki bütün kodlu notları o anki dile çevirir (gömülü olanlar dahil: "123: @{…}"). */
    public static function render(?string $note): ?string
    {
        if ($note === null || ! str_contains($note, '@{"k":')) {
            return $note;
        }

        return preg_replace_callback(self::PATTERN, function (array $m) {
            $d = json_decode($m[1], true);

            return is_array($d) ? (string) __($d['k'], array_map(fn ($v) => (string) $v, (array) ($d['p'] ?? []))) : $m[0];
        }, $note) ?? $note;
    }
}
