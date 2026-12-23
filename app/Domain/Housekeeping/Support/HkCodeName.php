<?php

namespace App\Domain\Housekeeping\Support;

/**
 * Kat hizmetleri durum kodunun ekrandaki adı: kodun adı kurulumdaki İngilizce Fidelio adıysa (INS Inspected, CL Clean, DI Dirty, TU Touch Up)
 * İngilizce dışındaki arayüz dilinde durumun çevirisi (TR "Kontrol edildi", "Temiz" …; işaretler NL, SO, NS, DBL, DND de); otel adı Ayarlar → Kod tablolarından değiştirdiyse onun adı.
 */
final class HkCodeName
{
    /** Kurulumun (RocksHotelReferenceSeeder) ve eski kurulumun verdiği adlar */
    private const DEFAULTS = ['inspected' => ['Inspected'], 'clean' => ['Clean'], 'dirty' => ['Dirty'], 'pickup' => ['Touch Up', 'T.U']];

    /** İşaret kodlarının kurulum adları (kod => ad); çevirisi pms.hk.flag_names.<kod> */
    private const FLAG_DEFAULTS = ['DND' => 'DND', 'NL' => 'No Luggage', 'SO' => 'Sleep Out', 'NS' => 'No Service', 'DBL' => 'Double Lock'];

    public static function label(object $code): string
    {
        $mapsTo = (string) ($code->maps_to ?? '');
        // İngilizce arayüzde Fidelio'nun kendi adı kalır (Touch Up); başka dilde durumun çevirisi
        if (($code->kind ?? null) === 'status' && app()->getLocale() !== 'en' && in_array((string) $code->name, self::DEFAULTS[$mapsTo] ?? [], true)) {
            return __('pms.hk.hk_status.'.$mapsTo);
        }
        // İşaretler de aynı kural: kurulum adı duruyorsa arayüz dilinde (TR "Bagaj yok" …)
        if (($code->kind ?? null) === 'flag' && app()->getLocale() !== 'en' && (self::FLAG_DEFAULTS[(string) $code->code] ?? null) === (string) $code->name) {
            return __('pms.hk.flag_names.'.$code->code);
        }

        return (string) $code->name;
    }
}
