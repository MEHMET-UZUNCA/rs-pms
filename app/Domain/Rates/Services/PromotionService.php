<?php

namespace App\Domain\Rates\Services;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * SORU-19 / 3b — promosyonlar (Suite8 Promotions; Rates → Calculate Rate Promotions açık, posting "No posting": indirim gece fiyatından
 * düşülür, kalan yazılır; ayrı indirim kaydı yok):
 *  - Tür: percent (gece fiyatının yüzdesi), amount (gece başına tutar), free_nights (konaklamanın son N gecesi ücretsiz).
 *  - Konaklama aralığı (stay_from / stay_to) dışındaki gecelere uygulanmaz; satış aralığı (booking_from / booking_to) bağlarken iş gününe
 *    göre denetlenir; en az gece (min_nights) sağlanmazsa hiçbir geceye uygulanmaz; en çok kullanım (max_uses) bağlarken denetlenir.
 *  - Yalnız fiyat kodundan gelen gecelere uygulanır (elle / gece fiyatı değiştirilmiş geceye uygulanmaz). İndirim gecenin fiyata dahil
 *    pansiyon payının altına indirmez (oda payı en az 0; HATA-93).
 *  - Kullanım sayısı (times_used) promosyon rezervasyona bağlanınca artar, kaldırılınca azalır (iptal kullanım sayısını değiştirmez).
 */
class PromotionService
{
    public const TYPES = ['percent', 'amount', 'free_nights'];

    /** Rezervasyonun promosyonu (etkin, silinmemiş) ya da null. */
    public function forReservation(Reservation $reservation): ?object
    {
        if (! $reservation->promotion_id) {
            return null;
        }

        return DB::table('pms_promotions')->where('id', $reservation->promotion_id)->whereNull('deleted_at')->where('is_active', true)->first();
    }

    /**
     * Konaklamanın hangi gecelerine ve ne kadar uygulanacağı için hazırlık: ücretsiz gecelerin tarihleri (free_nights).
     *
     * @param  list<string>  $fixedDates  elle fiyatlı (promosyon uygulanmayan) geceler
     * @return array{promo: object, free: list<string>}|null
     */
    public function plan(Reservation $reservation, array $fixedDates = []): ?array
    {
        // Suite8 Rates → Calculate Rate Promotions: kapalıyken promosyon hesaplanmaz (bağlı promosyon da gece fiyatına uygulanmaz)
        if (! ReservationOptions::get((int) $reservation->property_id)['calculate_rate_promotions']) {
            return null;
        }
        $promo = $this->forReservation($reservation);
        if (! $promo || ! $this->rateAllowed($promo, (int) $reservation->rate_code_id)) {
            return null;
        }
        $from = CarbonImmutable::parse($reservation->arrival_date);
        $last = $reservation->is_day_use ? $from : CarbonImmutable::parse($reservation->departure_date)->subDay();
        $nights = $reservation->is_day_use ? 1 : $from->diffInDays(CarbonImmutable::parse($reservation->departure_date));
        if ($promo->min_nights && $nights < (int) $promo->min_nights) {
            return null;
        }
        $free = [];
        if ($promo->rule_type === 'free_nights') {
            $eligible = [];
            for ($d = $from; $d->lte($last); $d = $d->addDay()) {
                if ($this->inStay($promo, $d->toDateString()) && ! in_array($d->toDateString(), $fixedDates, true)) {
                    $eligible[] = $d->toDateString();
                }
            }
            $free = array_slice($eligible, -max(0, (int) $promo->value)) ?: [];
            if ((int) $promo->value <= 0) {
                $free = [];
            }
        }

        return ['promo' => $promo, 'free' => $free];
    }

    /** Gecenin indirimi (artı tutar): fiyat kodundan gelen tutar ve fiyata dahil pansiyon payı verilir. */
    public function discount(array $plan, string $date, float $amount, float $included): float
    {
        $promo = $plan['promo'];
        if (! $this->inStay($promo, $date) || $amount <= 0) {
            return 0.0;
        }
        $discount = match ($promo->rule_type) {
            'percent' => round($amount * min(100, (float) $promo->value) / 100, 2),
            'amount' => (float) $promo->value,
            'free_nights' => in_array($date, $plan['free'], true) ? $amount : 0.0,
            default => 0.0,
        };

        return round(max(0.0, min($discount, $amount - $included)), 2);
    }

    /**
     * Rezervasyona promosyon bağlanması / değişmesi: yeni promosyon denetlenir (etkin, satış aralığı, fiyat kodu, en az gece, kullanım
     * sınırı) ve kullanım sayısı artar; eski promosyonun kullanımı azalır. Denetim kaydı `promotion_changed`.
     */
    public function change(Reservation $reservation, ?int $old, ?int $new, ?int $userId = null): void
    {
        if ((int) $old === (int) $new) {
            return;
        }
        if ($new && ! ReservationOptions::get((int) $reservation->property_id)['calculate_rate_promotions']) {
            throw new ReservationException(__('pms.promo.err_disabled'));
        }
        if ($new) {
            $promo = DB::table('pms_promotions')->where('id', $new)->where('property_id', $reservation->property_id)->whereNull('deleted_at')->lockForUpdate()->first();
            if (! $promo || ! $promo->is_active) {
                throw new ReservationException(__('pms.promo.err_inactive'));
            }
            $today = Property::query()->whereKey($reservation->property_id)->value('current_business_date');
            $today = CarbonImmutable::parse($today)->toDateString();
            if (($promo->booking_from && $today < $promo->booking_from) || ($promo->booking_to && $today > $promo->booking_to)) {
                throw new ReservationException(__('pms.promo.err_booking', ['code' => $promo->code]));
            }
            if (! $this->rateAllowed($promo, (int) $reservation->rate_code_id)) {
                throw new ReservationException(__('pms.promo.err_rate', ['code' => $promo->code]));
            }
            $nights = $reservation->is_day_use ? 1 : CarbonImmutable::parse($reservation->arrival_date)->diffInDays(CarbonImmutable::parse($reservation->departure_date));
            if ($promo->min_nights && $nights < (int) $promo->min_nights) {
                throw new ReservationException(__('pms.promo.err_min_nights', ['code' => $promo->code, 'n' => $promo->min_nights]));
            }
            if ($promo->max_uses !== null && (int) $promo->times_used >= (int) $promo->max_uses) {
                throw new ReservationException(__('pms.promo.err_used_up', ['code' => $promo->code]));
            }
            DB::table('pms_promotions')->where('id', $new)->increment('times_used');
        }
        if ($old) {
            DB::table('pms_promotions')->where('id', $old)->where('times_used', '>', 0)->decrement('times_used');
        }
        Audit::record('reservation', $reservation->id, 'promotion_changed', ['promotion_id' => $old], ['promotion_id' => $new], null, $reservation->property_id);
    }

    public function rateAllowed(object $promo, int $rateCodeId): bool
    {
        $codes = DB::table('pms_promotion_rate_codes')->where('promotion_id', $promo->id)->pluck('rate_code_id')->map(fn ($id) => (int) $id);

        return $codes->isEmpty() || $codes->contains($rateCodeId);
    }

    private function inStay(object $promo, string $date): bool
    {
        return (! $promo->stay_from || $date >= substr((string) $promo->stay_from, 0, 10)) && (! $promo->stay_to || $date <= substr((string) $promo->stay_to, 0, 10));
    }
}
