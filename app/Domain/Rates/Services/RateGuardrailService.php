<?php

namespace App\Domain\Rates\Services;

use App\Domain\Reservations\Exceptions\RateGuardrailException;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Fiyat sınırı (Kamra rate_guardrail, SORU-19/3d): elle girilen gece fiyatı için alt / üst sınır. Yalnız elle fiyatta (kartta "elle fiyat",
 * gece bazlı fiyat değişikliği) denetlenir; fiyat kodundan hesaplanan fiyat, içe aktarma ve senkron denetlenmez.
 *
 * Satır seçimi: etkin, hafta günü tutan satırlardan en belirgini — fiyat kodu + oda tipi > fiyat kodu > oda tipi > genel; eşitlikte son eklenen.
 * Fiyat kodlu satırın tutarları o fiyat kodunun para birimindedir; fiyat kodu boş satır yalnız para birimi otel ana para birimi olan
 * fiyat kodlarında uygulanır. Sınırın dışındaki fiyat reddedilir; reservations.guardrail_override yetkisiyle nedenle onaylanır (denetim kaydı).
 */
class RateGuardrailService
{
    /** @return object{id:int, floor_price:?string, ceiling_price:?string}|null */
    public function rule(int $propertyId, ?int $roomTypeId, ?int $rateCodeId, CarbonImmutable $date): ?object
    {
        $bit = 1 << ($date->dayOfWeekIso - 1);
        $rate = $rateCodeId ? DB::table('pms_rate_codes')->where('id', $rateCodeId)->first(['currency_code']) : null;
        $base = DB::table('pms_properties')->where('id', $propertyId)->value('base_currency');
        $generalApplies = ! $rate || $rate->currency_code === $base;

        return DB::table('pms_rate_guardrails')->where('property_id', $propertyId)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('room_type_id')->when($roomTypeId, fn ($q) => $q->orWhere('room_type_id', $roomTypeId)))
            ->where(fn ($q) => $q->when($generalApplies, fn ($q) => $q->whereNull('rate_code_id'), fn ($q) => $q->whereRaw('1 = 0'))
                ->when($rateCodeId, fn ($q) => $q->orWhere('rate_code_id', $rateCodeId)))
            ->get()
            ->filter(fn ($r) => ((int) $r->weekdays & $bit) !== 0)
            ->sortBy([fn ($a, $b) => ($b->rate_code_id ? 2 : 0) + ($b->room_type_id ? 1 : 0) <=> ($a->rate_code_id ? 2 : 0) + ($a->room_type_id ? 1 : 0), fn ($a, $b) => $b->id <=> $a->id])
            ->first();
    }

    /**
     * @param  array<string, float>  $prices  tarih (Y-m-d) => gece tutarı
     * @return array<string, array{amount: float, floor: ?float, ceiling: ?float, rule_id: int}> sınır dışı geceler
     */
    public function violations(int $propertyId, ?int $roomTypeId, ?int $rateCodeId, array $prices): array
    {
        $out = [];
        foreach ($prices as $date => $amount) {
            $rule = $this->rule($propertyId, $roomTypeId, $rateCodeId, CarbonImmutable::parse($date));
            if (! $rule) {
                continue;
            }
            [$floor, $ceiling] = [$rule->floor_price !== null ? (float) $rule->floor_price : null, $rule->ceiling_price !== null ? (float) $rule->ceiling_price : null];
            if (($floor !== null && $amount < $floor) || ($ceiling !== null && $amount > $ceiling)) {
                $out[$date] = ['amount' => round((float) $amount, 2), 'floor' => $floor, 'ceiling' => $ceiling, 'rule_id' => (int) $rule->id];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Sınır dışı gece varsa onay nedeni yoksa reddeder; onaylıysa rezervasyona denetim kaydı yazar.
     *
     * @param  array<string, float>  $prices
     */
    public function assert(int $propertyId, ?int $roomTypeId, ?int $rateCodeId, array $prices, ?int $reservationId, ?string $overrideReason = null, ?int $userId = null): void
    {
        $bad = $this->violations($propertyId, $roomTypeId, $rateCodeId, $prices);
        if ($bad === []) {
            return;
        }
        if (trim((string) $overrideReason) === '') {
            $date = array_key_first($bad);
            $first = $bad[$date];
            throw new RateGuardrailException(__('pms.guardrail.violated', [
                'date' => CarbonImmutable::parse($date)->format('d.m.Y'), 'amount' => self::money($first['amount']),
                'floor' => $first['floor'] !== null ? self::money($first['floor']) : '—', 'ceiling' => $first['ceiling'] !== null ? self::money($first['ceiling']) : '—',
                'count' => count($bad),
            ]));
        }
        if ($reservationId) {
            Audit::record('reservation', $reservationId, 'rate_guardrail_override', null, ['nights' => $bad, 'user_id' => $userId], trim((string) $overrideReason), $propertyId);
        }
    }

    /** Ekrandan gelen amir onayı: "guardrail_override" işaretli ve yetki varsa neden zorunlu; yetkisizin işareti yok sayılır. */
    public static function overrideReason(Request $request): ?string
    {
        if (! $request->boolean('guardrail_override') || ! Gate::allows('permission', 'reservations.guardrail_override')) {
            return null;
        }
        $reason = trim((string) $request->input('guardrail_reason'));
        if ($reason === '') {
            throw ValidationException::withMessages(['guardrail_reason' => __('pms.guardrail.err_reason')]);
        }

        return mb_substr($reason, 0, 200);
    }

    private static function money(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }
}
