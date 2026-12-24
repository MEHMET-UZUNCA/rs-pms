<?php

namespace App\Domain\Reservations\Support;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * SORU-49 — Varsayılan (Suite8): paylaşımlı odada gece fiyatı (Reservation Manual 8.9, Display Shares).
 *  - Seçim yok (null): her kayıt kendi fiyatını öder; kılavuzun varsayılanı ("the default is the rate amount entered on the original reservation").
 *  - split (Spread Price): kaydın kendi hesaplanan fiyatı ÷ o gece odayı paylaşan kayıt sayısı.
 *  - full (Full Price): bu kayıt tam fiyatını öder, diğerleri (zero) 0.
 * Pay geceye göre hesaplanır: yalnız odanın gerçekten paylaşıldığı gecelerde uygulanır, odada tek kalan kayıt kendi tam fiyatını öder.
 * Elle fiyatlı geceye uygulanmaz. Hesap ReservationService::buildNights içindedir; promosyon paydan sonra düşülür.
 */
final class ShareRate
{
    public const SPLIT = 'split';

    public const FULL = 'full';

    public const ZERO = 'zero';

    /** Ekrandaki seçimler; "own" seçimi kaldırır. */
    public const CHOICES = ['own', self::SPLIT, self::FULL];

    /**
     * Fiyat seçimine katılan diğer paylaşanların iptal olmayan geceleri: tarih => [rezervasyon id => seçim]. Bekleme listesi ve kapanmış
     * (iptal, no-show) kayıt odayı tutmaz, sayılmaz.
     *
     * @return array<string, array<int, string>>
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
            ->where('n.status', '<>', 'cancelled')->get(['n.stay_date', 'r.id', 'r.share_rate_mode']) as $row) {
            $out[substr((string) $row->stay_date, 0, 10)][(int) $row->id] = $row->share_rate_mode;
        }

        return $out;
    }

    /**
     * Gecenin bu kayda düşen tutarı. Bölüşmede kuruş kaybolmaz: artan kuruşlar en küçük numaralı kayıtlara yazılır (eşit fiyatta payların
     * toplamı tam fiyattır). Tam fiyatı ödeyen kayıt o gece odada değilse kalanların en küçük numaralısı öder.
     *
     * @param  array<int, string>  $others  o gecenin diğer paylaşanları (id => seçim)
     */
    public static function portion(string $mode, int $id, array $others, float $amount): float
    {
        if (! $others) {
            return $amount;
        }
        $members = [...array_keys($others), $id];
        sort($members);
        if ($mode === self::SPLIT) {
            $cents = (int) round($amount * 100);

            return (intdiv($cents, count($members)) + (array_search($id, $members, true) < $cents % count($members) ? 1 : 0)) / 100;
        }
        $payer = $mode === self::FULL ? $id : (array_search(self::FULL, $others, true) ?: $members[0]);

        return $payer === $id ? $amount : 0.0;
    }

    /**
     * Seçim yapılmamış paylaşımda birden çok kaydın fiyat ödediği geceler (oda için iki kez tahsilat uyarısı): gece sayısı ve toplam.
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
            ->groupBy('n.stay_date')->havingRaw('COUNT(*) > 1')->selectRaw('n.stay_date, SUM(n.amount) AS total')->get();

        return ['nights' => $dates->count(), 'total' => round((float) $dates->sum('total'), 2)];
    }

    /** Paylaşım Fidelio'dan mı geldi: gece tutarları Fidelio'daki gibi kalır, fiyat seçimi sunulmaz. */
    public static function imported(int $propertyId, ?int $groupId): bool
    {
        return $groupId !== null && DB::table(FidelioImporter::SHARE_TABLE)->where('property_id', $propertyId)->where('share_group_id', $groupId)->exists();
    }
}
