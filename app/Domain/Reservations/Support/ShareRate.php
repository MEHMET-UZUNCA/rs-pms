<?php

namespace App\Domain\Reservations\Support;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Rates\Services\RateCalculator;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ContractExchangeRate;
use Illuminate\Support\Facades\DB;

/**
 * SORU-49 — Varsayılan (Suite8): paylaşımlı odada gece fiyatı (Reservation Manual 8.9, Display Shares).
 *  - Seçim yok (null): her kayıt kendi fiyatını öder; kılavuzun varsayılanı ("the default is the rate amount entered on the original reservation").
 *  - split (Spread Price): kaydın kendi hesaplanan fiyatı ÷ o gece odayı paylaşan kayıt sayısı.
 *  - full (Full Price): bu kayıt tam fiyatını öder, diğerleri (zero) 0.
 * Pay geceye göre hesaplanır: yalnız odanın gerçekten paylaşıldığı gecelerde uygulanır, odada tek kalan kayıt kendi tam fiyatını öder.
 * SORU-50 — Varsayılan (Suite8, "Calculate Share Price Together", s. 110–112; kapalı): açıkken (share_rate_together) odanın fiyatı odadaki
 * toplam kişinin fiyatıdır; split bunu kişi başına böler, kayıt kendi kişi sayısı kadarını öder (2 + 1 kişi, 3 kişi 200: 133,33 + 66,67), full'de
 * ödeyen kayıt tamamını öder. Her kayıt kendi fiyat kodu, oda tipi ve döviziyle hesaplanır.
 * 0 yetişkinli kayıt (Suite8 s. 233: çift fiyatı bölmek için 2 + 0 yetişkin): kendi fiyatı 0'dır; payını odayı ödeyenlerin fiyatından alır, odanın
 * toplamı kaybolmaz (ReservationService::shareBase). Tam fiyat ona seçilirse odanın fiyatını öder.
 * Elle fiyatlı geceye uygulanmaz. Hesap ReservationService::buildNights içindedir; promosyon paydan sonra düşülür.
 */
final class ShareRate
{
    public const SPLIT = 'split';

    public const FULL = 'full';

    public const ZERO = 'zero';

    /** Paylaşanın hesaplanan fiyatı için gereken rezervasyon alanları (0 yetişkinli kaydın payı, ReservationService::sharerPrice). */
    private const PRICING = ['rate_code_id', 'charge_room_type_id', 'room_type_id', 'room_id', 'block_id', 'uses_block_rate', 'currency_code'];

    /** Ekrandaki seçimler; "own" seçimi kaldırır. */
    public const CHOICES = ['own', self::SPLIT, self::FULL];

    /**
     * Fiyat seçimine katılan diğer paylaşanların iptal olmayan geceleri: tarih => [rezervasyon id => seçim ve o gecenin kişileri]. Bekleme listesi ve kapanmış
     * (iptal, no-show) kayıt odayı tutmaz, sayılmaz.
     *
     * @return array<string, array<int, array<string, mixed>>> mode, adults, bands, extra_beds ve fiyat alanları (rate_code_id …)
     */
    public static function others(Reservation $reservation): array
    {
        if (! $reservation->share_group_id || ! $reservation->share_rate_mode) {
            return [];
        }
        $out = [];
        foreach (DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.property_id', $reservation->property_id)->where('r.share_group_id', $reservation->share_group_id)->where('r.id', '<>', $reservation->id)
            ->whereNotNull('r.share_rate_mode')->whereIn('r.status', ['confirmed', 'tentative', 'in_house', 'checked_out'])
            ->where('n.status', '<>', 'cancelled')->get(['n.stay_date', 'r.id', 'r.share_rate_mode', 'r.extra_beds', 'n.adults', ...array_map(fn ($c) => 'r.'.$c, self::PRICING), ...array_map(fn ($c) => 'n.'.$c, array_values(ChildCategories::FIELDS))]) as $row) {
            $out[substr((string) $row->stay_date, 0, 10)][(int) $row->id] = ['id' => (int) $row->id, 'mode' => $row->share_rate_mode, 'adults' => (int) $row->adults,
                'bands' => array_map(fn ($c) => (int) $row->{$c}, ChildCategories::FIELDS), 'extra_beds' => (int) $row->extra_beds]
                + array_intersect_key((array) $row, array_flip(self::PRICING));
        }

        return $out;
    }

    /**
     * Gecenin bu kayda düşen tutarı. Bölüşmede kuruş kaybolmaz: artan kuruşlar kesri en büyük, eşitse en küçük numaralı kayıtlara yazılır (eşit
     * fiyatta payların toplamı tam fiyattır). Tam fiyatı ödeyen kayıt o gece odada değilse kalanların en küçük numaralısı öder.
     *
     * @param  array<int, string>  $others  o gecenin diğer paylaşanları (id => seçim)
     * @param  array<int, int>  $weights  payın ağırlığı (id => kişi sayısı); boşsa kayıtlar eşit böler
     */
    public static function portion(string $mode, int $id, array $others, float $amount, array $weights = []): float
    {
        if (! $others) {
            return $amount;
        }
        $members = [...array_keys($others), $id];
        sort($members);
        if ($mode === self::SPLIT) {
            $cents = (int) round($amount * 100);
            $weights = array_sum($weights) > 0 ? $weights : array_fill_keys($members, 1);
            $total = array_sum($weights);
            $parts = $rest = [];
            foreach ($members as $m) {
                [$parts[$m], $rest[$m]] = [intdiv($cents * $weights[$m], $total), $cents * $weights[$m] % $total];
            }
            uksort($rest, fn ($a, $b) => [$rest[$b], $a] <=> [$rest[$a], $b]);
            foreach (array_slice(array_keys($rest), 0, $cents - array_sum($parts)) as $m) {
                $parts[$m]++;
            }

            return $parts[$id] / 100;
        }
        $payer = $mode === self::FULL ? $id : (array_search(self::FULL, $others, true) ?: $members[0]);

        return $payer === $id ? $amount : 0.0;
    }

    /**
     * SORU-50: o gece odadaki toplam kişi (kendisi + diğer paylaşanlar) ve payın kişi ağırlıkları. Ücretsiz çocuk kategorisi pay ödemez.
     *
     * @param  array<int, array{mode: string, adults: int, bands: array<int, int>, extra_beds: int}>  $others
     * @param  array<int, int>  $bands  kaydın kendi çocukları
     * @return array{adults: int, bands: array<int, int>, extra_beds: int, weights: array<int, int>}
     */
    public static function room(Reservation $reservation, array $bands, int $extraBeds, array $others): array
    {
        $all = [(int) $reservation->id => ['adults' => (int) $reservation->adults, 'bands' => ChildCategories::normalize($bands), 'extra_beds' => $extraBeds]] + $others;
        $free = array_flip(RateCalculator::freeBands((int) $reservation->property_id));
        $out = ['adults' => array_sum(array_column($all, 'adults')), 'bands' => [], 'extra_beds' => array_sum(array_column($all, 'extra_beds')),
            'weights' => array_map(fn ($m) => $m['adults'] + array_sum(array_diff_key($m['bands'], $free)), $all)];
        foreach (array_keys(ChildCategories::FIELDS) as $band) {
            $out['bands'][$band] = array_sum(array_map(fn ($m) => $m['bands'][$band] ?? 0, $all));
        }

        return $out;
    }

    /**
     * Seçim yapılmamış paylaşımda birden çok kaydın fiyat ödediği geceler (oda için iki kez tahsilat uyarısı): gece sayısı ve otel para
     * biriminde toplam (Reservation Manual 8.9, Display Shares: "totals are always shown in base currency regardless of the reservation currency").
     *
     * @return array{nights: int, total: float}
     */
    public static function doubled(Reservation $reservation): array
    {
        if (! $reservation->share_group_id || $reservation->share_rate_mode) {
            return ['nights' => 0, 'total' => 0.0];
        }
        $dates = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.property_id', $reservation->property_id)->where('r.share_group_id', $reservation->share_group_id)
            ->whereIn('r.status', ['confirmed', 'tentative', 'in_house'])->where('n.status', 'expected')->where('n.amount', '>', 0)
            ->groupBy('n.stay_date')->havingRaw('COUNT(*) > 1')->selectRaw('n.stay_date, SUM(n.amount * COALESCE('.ContractExchangeRate::nightSql((int) $reservation->property_id, 'n').', 0)) AS total')->get();

        return ['nights' => $dates->count(), 'total' => round((float) $dates->sum('total'), 2)];
    }

    /** Paylaşım Fidelio'dan mı geldi: gece tutarları Fidelio'daki gibi kalır, fiyat seçimi sunulmaz. */
    public static function imported(int $propertyId, ?int $groupId): bool
    {
        return $groupId !== null && DB::table(FidelioImporter::SHARE_TABLE)->where('property_id', $propertyId)->where('share_group_id', $groupId)->exists();
    }
}
