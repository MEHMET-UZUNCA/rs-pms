<?php

namespace App\Domain\Migration\Center;

/**
 * İşlemin kaynağı: personel ekrandan yaptıysa "manual", eski PMS'ten canlı eşitleme yaptıysa "fidelio_sync" (kaynak sistemin anahtarıyla).
 * Rezervasyon servisi durum kaydına, oda değişimine ve folyo kapanışına bunu yazar; eşitleme "elle yapılanı" bu işaretten tanır.
 */
final class SyncContext
{
    private static ?string $source = null;

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public static function run(string $source, \Closure $callback): mixed
    {
        $previous = self::$source;
        self::$source = $source;
        try {
            return $callback();
        } finally {
            self::$source = $previous;
        }
    }

    public static function source(): string
    {
        return self::$source ?? 'manual';
    }

    /** Eşitleme içinde mi (kuralları gevşetir: ödeme istemeden çıkış, iş günü dışı giriş). */
    public static function syncing(): bool
    {
        return self::$source !== null && self::$source !== 'manual';
    }
}
