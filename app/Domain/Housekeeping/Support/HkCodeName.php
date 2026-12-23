<?php

namespace App\Domain\Housekeeping\Support;

/**
 * Kat hizmetleri durum kodunun ekrandaki adı: kodun adı kurulumdaki İngilizce Fidelio adıysa (INS Inspected, CL Clean, DI Dirty, TU Touch Up)
 * İngilizce dışındaki arayüz dilinde durumun çevirisi (TR "Kontrol edildi", "Temiz" …); otel adı Ayarlar → Kod tablolarından değiştirdiyse onun adı.
 */
final class HkCodeName
{
    /** Kurulumun (RocksHotelReferenceSeeder) ve eski kurulumun verdiği adlar */
    private const DEFAULTS = ['inspected' => ['Inspected'], 'clean' => ['Clean'], 'dirty' => ['Dirty'], 'pickup' => ['Touch Up', 'T.U']];

    public static function label(object $code): string
    {
        $mapsTo = (string) ($code->maps_to ?? '');
        // İngilizce arayüzde Fidelio'nun kendi adı kalır (Touch Up); başka dilde durumun çevirisi
        if (($code->kind ?? null) === 'status' && app()->getLocale() !== 'en' && in_array((string) $code->name, self::DEFAULTS[$mapsTo] ?? [], true)) {
            return __('pms.hk.hk_status.'.$mapsTo);
        }

        return (string) $code->name;
    }
}
