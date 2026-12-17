<?php

namespace App\Support\Http;

/**
 * Eski Türkçe sorgu parametreleri (?tur=, ?bas=, ?f=iceride …) İngilizce adlarına çevrilir. Adresler İngilizceye geçti; yer imleri ve
 * eski bağlantılar bir süre daha çalışsın diye hem her GET isteğinde (TranslateLegacyQuery) hem eski yoldan yönlendirmede
 * (LegacyRedirectController) kullanılır. Yeni ad zaten varsa eski ad yok sayılır.
 */
final class LegacyQuery
{
    /** Genel ad eşlemesi (eski → yeni). */
    public const KEYS = [
        'tur' => 'type', 'ad' => 'name', 'sehir' => 'city', 'iletisim' => 'contact', 'ara' => 'q', 'bolum' => 'department',
        'departman' => 'department', 'tarih' => 'date', 'bas' => 'from', 'bit' => 'to', 'gun' => 'days', 'sure' => 'days',
        'pencere' => 'window', 'duzeltmeler' => 'corrections', 'sekme' => 'tab', 'kat' => 'floor', 'blok' => 'block',
        'tip' => 'room_type', 'grup' => 'group', 'oda' => 'room', 'kullanici' => 'user', 'atanmamis' => 'unassigned',
        'temiz' => 'clean', 'goster' => 'show', 'arsiv' => 'archive', 'cocuk' => 'children', 'gunubirlik' => 'day_use',
        'durum' => 'status', 'firma' => 'company', 'gelis' => 'arrival', 'cikis' => 'departure', 'secili' => 'selected',
        'pasif' => 'inactive', 'kopya' => 'copy', 'hepsi' => 'all', 'sonuc' => 'result', 'fiyat' => 'rate', 'yetiskin' => 'adults',
        'gece' => 'nights', 'profil' => 'profile', 'paket' => 'package', 'onemli' => 'important', 'okunmamis' => 'unread',
        'neden' => 'reason', 'kayit' => 'record', 'kapali' => 'closed', 'fark' => 'diff', 'bakiyeli' => 'with_balance',
        'l_secili' => 'lost', 'f_secili' => 'found', 'dil' => 'lang', 'detay' => 'detail', 'acenta' => 'agent',
    ];

    /** Ekrana göre farklı anlam taşıyan adlar (rota adı → eski → yeni). */
    public const ROUTE_KEYS = [
        'wake-up.index' => ['gun' => 'date'],
        'logbook.index' => ['gun' => 'date'],
        'ar.index' => ['tip' => 'type'],
        'migration.reconciliation' => ['bolum' => 'section'],
    ];

    /** Değer çevirisi, yeni ad üzerinden (rota adı → parametre → eski değer → yeni değer). */
    public const VALUES = [
        'reservations.navigator' => ['f' => [
            'iceride' => 'in-house', 'gelecek' => 'upcoming', 'gidecek' => 'departing', 'cikmis' => 'departed', 'ileri' => 'future',
            'bekleyen' => 'tentative', 'iptal' => 'cancelled', 'noshow' => 'no-show', 'depozito' => 'deposit',
            'fa-acilacak' => 'fa-opening', 'fa-kapanacak' => 'fa-closing', 'fa-kapali' => 'fa-closed', 'fa-ileri' => 'fa-future',
        ]],
        'housekeeping.mobile' => ['f' => ['kirli' => 'dirty', 'istek' => 'requests', 'hepsi' => 'all']],
        'reservations.profiles' => ['type' => ['firma' => 'company']],
        'turnaways.index' => ['date' => ['gelis' => 'arrival']],
        'setup.packages.index' => ['package' => ['yeni' => 'new']],
    ];

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public static function translate(array $query, ?string $route): array
    {
        $keys = (self::ROUTE_KEYS[$route] ?? []) + self::KEYS;
        $out = [];
        foreach ($query as $key => $value) {
            $new = $keys[$key] ?? null;
            if ($new === null) {
                $out[$key] = $value;
            } elseif (! array_key_exists($new, $query) && ! array_key_exists($new, $out)) {
                $out[$new] = $value;
            }
        }
        foreach (self::VALUES[$route] ?? [] as $key => $map) {
            if (is_string($out[$key] ?? null) && isset($map[$out[$key]])) {
                $out[$key] = $map[$out[$key]];
            }
        }

        return $out;
    }
}
