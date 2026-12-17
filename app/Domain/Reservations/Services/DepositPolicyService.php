<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Depozito politikası (Suite8 Deposit Rules, SORU-19/1): fiyat kodunun depozito politikasındaki her kural rezervasyona bir depozito talebi
 * açar. Son tarih: "rezervasyonda" = iş günü, "gelişten N gün önce" = geliş − N (geçmişe düşerse iş günü). Tutar: konaklama tutarının yüzdesi,
 * ilk N gecenin tutarı ya da sabit tutar (otel para biriminde).
 *
 * sync() kayıtta, tarih ve fiyat kodu değişince çağrılır ve yalnız politikadan gelen bekleyen talepleri düzeltir: ödenmiş talebe dokunmaz
 * (kuralın gereken tutarından ödenmiş kısım düşülür, kalan için talep açılır), elle açılmış talebe (kuralı boş) dokunmaz. Eski PMS aktarımı
 * ve eşitlemede (BookingRules::exempted) çalışmaz.
 */
class DepositPolicyService
{
    public const DUE_TYPES = ['on_booking', 'days_before_arrival'];

    public const AMOUNT_TYPES = ['percent', 'nights', 'amount'];

    private const ACTIVE = ['inquiry', 'tentative', 'confirmed', 'waitlist'];

    /**
     * Politikanın bu rezervasyon için istediği talepler (ödenmiş kısım düşülmeden).
     *
     * @return list<array{rule_id:int, due_date:string, amount:float}>
     */
    public function required(Reservation $reservation): array
    {
        $policyId = DB::table('pms_rate_codes')->where('id', $reservation->rate_code_id)->value('deposit_policy_id');
        if (! $policyId) {
            return [];
        }
        $today = CarbonImmutable::parse(Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString());
        $arrival = CarbonImmutable::parse($reservation->arrival_date->toDateString());
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $reservation->id)->where('status', '!=', 'cancelled')
            ->orderBy('stay_date')->pluck('amount')->map(fn ($a) => (float) $a);
        $out = [];
        foreach (DB::table('pms_deposit_policy_rules')->where('policy_id', $policyId)->orderBy('id')->get() as $rule) {
            $due = $rule->due_type === 'days_before_arrival' ? $arrival->subDays((int) $rule->due_days) : $today;
            $amount = match ($rule->amount_type) {
                'percent' => $nights->sum() * (float) $rule->amount_value / 100,
                'nights' => $nights->take(max(0, (int) round((float) $rule->amount_value)))->sum(),
                default => (float) $rule->amount_value,
            };
            if (round($amount, 2) > 0) {
                $out[] = ['rule_id' => (int) $rule->id, 'due_date' => $due->max($today)->toDateString(), 'amount' => round($amount, 2)];
            }
        }

        return $out;
    }

    /** Politikadan gelen bekleyen talepleri gerekene getirir. Döndürür: değişti mi. */
    public function sync(Reservation $reservation, ?int $userId = null): bool
    {
        if (BookingRules::exempted() || ! in_array($reservation->status, self::ACTIVE, true)) {
            return false;
        }
        $currency = Property::query()->findOrFail($reservation->property_id)->base_currency;
        $existing = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->whereNotNull('deposit_rule_id')->get();
        $pending = $existing->where('status', 'pending')->keyBy('deposit_rule_id');
        $changes = [];
        $keep = [];
        foreach ($this->required($reservation) as $need) {
            $paid = round((float) $existing->where('deposit_rule_id', $need['rule_id'])->where('status', 'paid')->sum('amount'), 2);
            $open = round($need['amount'] - $paid, 2);
            $row = $pending->get($need['rule_id']);
            if ($open <= 0) {
                continue;
            }
            $keep[] = $need['rule_id'];
            if ($row && $row->due_date === $need['due_date'] && round((float) $row->amount, 2) === $open && $row->currency_code === $currency) {
                continue;
            }
            $values = ['due_date' => $need['due_date'], 'amount' => $open, 'currency_code' => $currency, 'updated_at' => now()];
            if ($row) {
                DB::table('pms_deposit_requests')->where('id', $row->id)->update($values);
            } else {
                DB::table('pms_deposit_requests')->insert($values + ['reservation_id' => $reservation->id, 'deposit_rule_id' => $need['rule_id'],
                    'status' => 'pending', 'created_at' => now()]);
            }
            $changes[] = ['rule' => $need['rule_id'], 'due' => $need['due_date'], 'amount' => $open];
        }
        $stale = $pending->reject(fn ($r) => in_array((int) $r->deposit_rule_id, $keep, true));
        if ($stale->isNotEmpty()) {
            DB::table('pms_deposit_requests')->whereIn('id', $stale->pluck('id'))->delete();
            $changes[] = ['removed' => $stale->pluck('id')->all()];
        }
        if ($changes === []) {
            return false;
        }
        app(DepositService::class)->refresh($reservation);
        Audit::record('reservation', $reservation->id, 'deposit_policy_applied', null, $changes, null, $reservation->property_id);

        return true;
    }

    /** İptalde politikadan gelen bekleyen talepler iptal olur (ödenmiş ve elle açılmış talep kalır). */
    public function cancelPending(Reservation $reservation): void
    {
        $n = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->whereNotNull('deposit_rule_id')->where('status', 'pending')
            ->update(['status' => 'cancelled', 'updated_at' => now()]);
        if ($n) {
            app(DepositService::class)->refresh($reservation);
        }
    }
}
