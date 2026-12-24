<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\PolicyActions;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Depozito politikası (Suite8 Deposit Rules, SORU-19/1): fiyat kodunun depozito politikasındaki her kural rezervasyona bir depozito talebi
 * açar. Son tarih: "rezervasyonda" = iş günü, "gelişten N gün önce" = geliş − N (geçmişe düşerse iş günü). Tutar: konaklama tutarının yüzdesi,
 * ilk N gecenin tutarı ya da sabit tutar (otel para biriminde). Yüzde, ayar açıksa (Suite8 Add fixed charges to total amount for deposits)
 * oda tutarı ile konaklamanın bütün sabit ücretleri üzerinden alınır (FixedChargeService::planned; sıklığına göre kaç kez yazılacaksa).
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
            ->orderBy('stay_date')->get(['amount', 'currency_code', 'stay_date', 'status', 'exchange_rate']);
        // FD-11: istek otel para birimindedir; dövizli gece rezervasyonun sözleşme kuruyla çevrilir (ContractExchangeRate; sözleşmesizde günün kuru)
        $rates = $nights->map(fn ($n) => ContractExchangeRate::rate($reservation, $n->currency_code, null, $n));
        $noRate = $rates->contains(null);
        $nights = $nights->map(fn ($n, $i) => round((float) $n->amount * (float) $rates[$i], 2));
        $fixed = null;
        $out = [];
        foreach (DB::table('pms_deposit_policy_rules')->where('policy_id', $policyId)->orderBy('id')->get() as $rule) {
            $fixed ??= $rule->amount_type === 'percent' ? $this->fixedCharges($reservation) : null;
            if (($noRate && in_array($rule->amount_type, ['percent', 'nights'], true)) || ($rule->amount_type === 'percent' && in_array(null, $fixed, true))) {   // kur girilmemiş: tutar hesaplanamaz, bekleyen istek olduğu gibi kalır
                $pending = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->where('deposit_rule_id', $rule->id)->where('status', 'pending')->first(['due_date', 'amount']);
                if ($pending) {
                    $out[] = ['rule_id' => (int) $rule->id, 'due_date' => substr((string) $pending->due_date, 0, 10), 'amount' => (float) $pending->amount];
                }

                continue;
            }
            $due = $rule->due_type === 'days_before_arrival' ? $arrival->subDays((int) $rule->due_days) : $today;
            $amount = match ($rule->amount_type) {
                'percent' => ($nights->sum() + array_sum($fixed)) * (float) $rule->amount_value / 100,
                'nights' => $nights->take(max(0, (int) round((float) $rule->amount_value)))->sum(),
                default => (float) $rule->amount_value,
            };
            if (round($amount, 2) > 0) {
                $out[] = ['rule_id' => (int) $rule->id, 'due_date' => $due->max($today)->toDateString(), 'amount' => round($amount, 2)];
            }
        }

        return $out;
    }

    /** @return array<string, ?float> gün => sabit ücretler (dövizli ücretin kuru yoksa null) */
    private function fixedCharges(Reservation $reservation): array
    {
        return ReservationOptions::get((int) $reservation->property_id)['deposit_include_fixed_charges']
            ? app(FixedChargeService::class)->planned($reservation) : [];
    }

    /**
     * Politikadan gelen bekleyen talepleri gerekene getirir. Döndürür: değişti mi. $created: yeni kayıt (ReservationService::create).
     * Suite8 Policies 6 (PolicyActions): depozito "Do nothing" ise talep açılmaz, değişmez; "Disable deposit for existing reservations"
     * açıksa politika yalnız yeni rezervasyonda uygulanır, var olan rezervasyonun değişikliğinde talepler olduğu gibi kalır.
     */
    public function sync(Reservation $reservation, ?int $userId = null, bool $created = false): bool
    {
        if (BookingRules::exempted() || ! in_array($reservation->status, self::ACTIVE, true)) {
            return false;
        }
        $pid = (int) $reservation->property_id;
        if (PolicyActions::deposit($pid) !== 'automatic' || (! $created && PolicyActions::depositOnlyNew($pid))) {
            return false;
        }
        $currency = Property::query()->findOrFail($reservation->property_id)->base_currency;
        $existing = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->whereNotNull('deposit_rule_id')->get();
        $pending = $existing->where('status', 'pending')->keyBy('deposit_rule_id');
        $changes = [];
        $keep = [];
        foreach ($this->required($reservation) as $need) {
            // HATA-87: ödenen = istenen kuralın bütün ödenmiş ve kısmi ödenmiş tutarı (paid_amount); bekleyen istek "ödenen kısmı + kalan" olur
            $paid = round((float) $existing->where('deposit_rule_id', $need['rule_id'])->whereIn('status', ['paid', 'pending'])->sum('paid_amount'), 2);
            $open = round($need['amount'] - $paid, 2);
            $row = $pending->get($need['rule_id']);
            if ($open <= 0) {
                if ($row && (float) $row->paid_amount > 0) {   // kısmi ödenmiş istek gereken düşünce ödenmiş olarak kapanır
                    DB::table('pms_deposit_requests')->where('id', $row->id)->update(['status' => 'paid', 'amount' => $row->paid_amount, 'updated_at' => now()]);
                    $keep[] = $need['rule_id'];
                    $changes[] = ['rule' => $need['rule_id'], 'closed' => (float) $row->paid_amount];
                }

                continue;
            }
            $keep[] = $need['rule_id'];
            $target = round($open + (float) ($row->paid_amount ?? 0), 2);
            if ($row && $row->due_date === $need['due_date'] && round((float) $row->amount, 2) === $target && $row->currency_code === $currency) {
                continue;
            }
            $values = ['due_date' => $need['due_date'], 'amount' => $target, 'currency_code' => $currency, 'updated_at' => now()];
            if ($row) {
                DB::table('pms_deposit_requests')->where('id', $row->id)->update($values);
            } else {
                DB::table('pms_deposit_requests')->insert($values + ['reservation_id' => $reservation->id, 'deposit_rule_id' => $need['rule_id'],
                    'status' => 'pending', 'created_at' => now()]);
            }
            $changes[] = ['rule' => $need['rule_id'], 'due' => $need['due_date'], 'amount' => $open];
        }
        $stale = $pending->reject(fn ($r) => in_array((int) $r->deposit_rule_id, $keep, true));
        foreach ($stale->filter(fn ($r) => (float) $r->paid_amount > 0) as $r) {   // ödemesi olan istek silinmez, ödenen kadarıyla kapanır
            DB::table('pms_deposit_requests')->where('id', $r->id)->update(['status' => 'paid', 'amount' => $r->paid_amount, 'updated_at' => now()]);
            $changes[] = ['rule' => (int) $r->deposit_rule_id, 'closed' => (float) $r->paid_amount];
        }
        $stale = $stale->reject(fn ($r) => (float) $r->paid_amount > 0);
        if ($stale->isNotEmpty()) {
            DB::table('pms_deposit_requests')->whereIn('id', $stale->pluck('id'))->delete();
            $changes[] = ['removed' => $stale->pluck('id')->all()];
        }
        if ($changes === []) {
            return false;
        }
        app(DepositService::class)->recompute($reservation);
        Audit::record('reservation', $reservation->id, 'deposit_policy_applied', null, $changes, null, $reservation->property_id);

        return true;
    }

    /** Rezervasyon kapanınca (iptal, no-show, çıkış) bekleyen bütün talepler, elle açılmış olanlar da, iptal olur (HATA-96); ödenmiş talep kalır, kısmi ödenmiş talep ödenen kadarıyla kapanır. */
    public function cancelPending(Reservation $reservation): void
    {
        $q = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->where('status', 'pending');
        $n = (clone $q)->where('paid_amount', '>', 0)->update(['status' => 'paid', 'amount' => DB::raw('paid_amount'), 'updated_at' => now()]);   // HATA-87: ödenen kısım kalır
        $n += (clone $q)->update(['status' => 'cancelled', 'updated_at' => now()]);
        if ($n || (float) $reservation->deposit_required != 0.0) {
            app(DepositService::class)->refresh($reservation);
        }
    }
}
