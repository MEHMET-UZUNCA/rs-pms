<?php

namespace App\Domain\Reservations\Services;

use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Core\Services\TaxCalculator;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\RateGuardrailService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Gece bazlı fiyat değişikliği (Suite8 Rate Info → Change rate per day, SORU-19 / 7). Yalnız henüz yazılmamış (expected) gecelerin
 * tutarı değişir; gece "elle fiyat" olur (is_overridden, manual_amount) ve nedeni (rate_override kategorisinde neden kodu, zorunlu)
 * gecede saklanır. Pansiyon payı değişmez (dahil pansiyonda gece kapanışı oda payını tutardan pansiyonu düşerek yazar). Gece kapanışı
 * o gecenin satırındaki tutarı yazdığı için değişiklik doğrudan o geceye yansır. Her değişiklik eski / yeni tutarla denetim kaydına yazılır.
 */
class NightPriceService
{
    public function __construct(private readonly TaxCalculator $taxes) {}

    /**
     * @param  array<string, float>  $prices  tarih (Y-m-d) => yeni brüt tutar
     * @return int değişen gece sayısı
     */
    public function change(Reservation $reservation, array $prices, int $reasonCodeId, ?int $userId = null, ?string $guardrailReason = null): int
    {
        return DB::transaction(function () use ($reservation, $prices, $reasonCodeId, $userId, $guardrailReason) {
            app(ReservationService::class)->lockForWrite($reservation);   // tek kilit sırası: rezervasyon gecelerden önce; durum kilit altında okunur
            if (! in_array($reservation->status, ['inquiry', 'tentative', 'confirmed', 'waitlist', 'in_house'], true)) {
                throw new ReservationException(__('pms.err.closed_reservation', ['status' => __('pms.res.statuses.'.$reservation->status)]));
            }
            if ($prices && $reservation->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id, min(array_keys($prices)), max(array_keys($prices)));   // FD-3
            }
            // nights:all — gece gece durum aşağıda denetlenir
            $nights = $reservation->nightRows()->lockForUpdate()->get()->keyBy(fn ($n) => $n->stay_date->toDateString());
            $rateCode = RateCode::query()->with('roomTransactionCode')->findOrFail($reservation->rate_code_id);
            $changes = [];
            foreach ($prices as $date => $amount) {
                $night = $nights->get($date);
                if (! $night) {
                    throw new ReservationException(__('pms.nprice.err_no_night', ['date' => CarbonImmutable::parse($date)->format('d.m.Y')]));
                }
                $amount = round((float) $amount, 2);
                if ($amount < 0) {
                    throw new ReservationException(__('pms.nprice.err_negative'));
                }
                if ($amount === round((float) $night->amount, 2)) {
                    continue;
                }
                if ($night->status !== 'expected') {
                    throw new ReservationException(__('pms.nprice.err_posted', ['date' => $night->stay_date->format('d.m.Y')]));
                }
                // HATA-93: fiyata dahil pansiyon payının altına inilemez (gece kapanışında oda payı eksi olurdu)
                if ($amount < ($included = PackagePosting::includedShare($night, $reservation)) - 0.005) {
                    throw new ReservationException(__('pms.nprice.err_below_package', ['date' => $night->stay_date->format('d.m.Y'),
                        'amount' => number_format($included, 2, ',', '.')]));
                }
                $old = round((float) $night->amount, 2);
                $code = $night->rate_code_id === $rateCode->id ? $rateCode : RateCode::query()->with('roomTransactionCode')->findOrFail($night->rate_code_id);
                $night->update([
                    'amount' => $amount, 'net_amount' => $this->taxes->split($code->roomTransactionCode, $amount, CarbonImmutable::parse($date))['net'],
                    'manual_amount' => $amount, 'is_overridden' => true, 'override_reason_code_id' => $reasonCodeId, 'override_source' => 'night',
                ] + ($reservation->share_rate_mode && $included > 0 ? ['package_amount' => $included, 'package_included_amount' => $included] : []));   // SORU-49: bölünen tutara kırpılmış pay elle fiyatla gerçek değerine döner
                $changes[$date] = ['old' => $old, 'new' => $amount];
            }
            if ($changes === []) {
                return 0;
            }
            // SORU-19/3d: fiyat sınırı (sınır dışı gece amir onayı olmadan reddedilir; işlem geri alınır)
            app(RateGuardrailService::class)->assert((int) $reservation->property_id, $reservation->room_type_id, $reservation->rate_code_id,
                array_map(fn ($c) => $c['new'], $changes), (int) $reservation->id, $guardrailReason, $userId);
            $active = $reservation->nightRows()->where('status', '<>', 'cancelled');
            $reservation->update(['total_room_amount' => (float) (clone $active)->sum('amount'), 'is_rate_overridden' => true, 'updated_by' => $userId]);
            ksort($changes);
            Audit::record('reservation', $reservation->id, 'night_price_changed', array_map(fn ($c) => $c['old'], $changes),
                array_map(fn ($c) => $c['new'], $changes) + ['reason_code_id' => $reasonCodeId], null, $reservation->property_id);
            app(DepositPolicyService::class)->sync($reservation->fresh(), $userId);

            return count($changes);
        });
    }
}
