<?php

namespace App\Domain\Rates\Services;

use App\Domain\Rates\Models\RateCode;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doluluğa göre fiyat (Suite8 occupancy based rates, parti 6; tablo pms_occupancy_rate_rules, ekran Ayarlar → Doluluğa göre fiyat).
 *
 * Kural bir fiyat koduna bağlıdır: gecenin otel (house) ya da oda tipi doluluğu eşiğe (occupancy_from_pct) ulaşınca fiyat koddan
 * hesaplanan gece fiyatına sabit tutar (amount) ya da yüzde (percent) eklenir veya başka bir fiyat kodunun (fiyat seviyesi) fiyatı alınır
 * (rate_code). Birden çok kural tutarsa en yüksek eşik, sonra oda tipine özel olan, sonra son eklenen geçerlidir.
 *
 * Doluluk = (kesin satılan + kesin blok kalanı) / (fiziksel oda − arızalı oda) × 100, müsaitlik tablosundan (pms_inventory_daily).
 * Fiyat sınırı (guardrail) gözetilir: kural fiyatı sınırın dışına taşıyamaz (zaten dışındaysa daha da uzaklaştıramaz).
 *
 * Ayar (Genel ayarlar → Fiyat, occupancy_rate_mode): Varsayılan (Suite8) "booking" — kural fiyat hesaplanırken (rezervasyon, fiyat
 * sorgulama, hızlı rezervasyon) uygulanır ve rezervasyonun gecelerinde sabit kalır; fiyat yeniden hesaplanmadıkça doluluk değişse de
 * değişmez. "off": kurallar uygulanmaz.
 */
class OccupancyRateService
{
    public const BASES = ['house', 'room_type'];

    public const ACTIONS = ['amount', 'percent', 'rate_code'];

    /** @var array<int, Collection<int, object>> otel => etkin kurallar */
    private array $rules = [];

    /** @var array<string, float> "otel|tarih|oda tipi" => doluluk yüzdesi */
    private array $occupancy = [];

    /** @var array<int, bool> */
    private array $enabled = [];

    public function __construct(private RateGuardrailService $guardrails) {}

    public function enabled(int $propertyId): bool
    {
        return $this->enabled[$propertyId] ??= GlobalSettings::value($propertyId, 'rates', 'occupancy_rate_mode') !== 'off';
    }

    /**
     * Fiyat kodundan hesaplanan gece fiyatına doluluk kuralını uygular.
     *
     * @param  callable(RateCode): ?float  $targetQuote  hedef fiyat kodunun aynı gece fiyatı (rate_code eylemi)
     * @return array{0: float, 1: ?int} [tutar, uygulanan kural]
     */
    public function apply(RateCode $rateCode, int $roomTypeId, CarbonInterface $date, float $amount, callable $targetQuote): array
    {
        $propertyId = (int) $rateCode->property_id;
        if (! $this->enabled($propertyId)) {
            return [$amount, null];
        }
        $rule = $this->rule($propertyId, (int) $rateCode->id, $roomTypeId, $date);
        if (! $rule) {
            return [$amount, null];
        }
        $value = (float) $rule->value;
        $adjusted = match ($rule->action) {
            'amount' => $amount + $value,
            'percent' => $amount * (1 + $value / 100),
            'rate_code' => ($target = RateCode::query()->find($rule->target_rate_code_id)) ? $targetQuote($target) : null,
            default => null,
        };
        if ($adjusted === null) {
            return [$amount, null];
        }
        $adjusted = round(max(0.0, $adjusted), 2);

        return [$this->clamp($propertyId, $roomTypeId, (int) $rateCode->id, $date, $amount, $adjusted), (int) $rule->id];
    }

    /** Gecenin tutan kuralı (yoksa null). */
    public function rule(int $propertyId, int $rateCodeId, int $roomTypeId, CarbonInterface $date): ?object
    {
        $rules = $this->rules[$propertyId] ??= DB::table('pms_occupancy_rate_rules')->where('property_id', $propertyId)->where('is_active', true)
            ->whereNotNull('rate_code_id')->get();
        $candidates = $rules->filter(fn ($r) => (int) $r->rate_code_id === $rateCodeId && ($r->room_type_id === null || (int) $r->room_type_id === $roomTypeId));
        if ($candidates->isEmpty()) {
            return null;
        }

        return $candidates
            ->filter(fn ($r) => $this->occupancy($propertyId, $date, $r->basis === 'room_type' ? $roomTypeId : null) >= (float) $r->occupancy_from_pct)
            ->sortBy([
                fn ($a, $b) => (float) $b->occupancy_from_pct <=> (float) $a->occupancy_from_pct,
                fn ($a, $b) => ($b->room_type_id ? 1 : 0) <=> ($a->room_type_id ? 1 : 0),
                fn ($a, $b) => $b->id <=> $a->id,
            ])
            ->first();
    }

    /** Gecenin doluluğu (%): oda tipi verilirse o tipin, yoksa otelin. */
    public function occupancy(int $propertyId, CarbonInterface $date, ?int $roomTypeId = null): float
    {
        $day = $date->toDateString();

        return $this->occupancy[$propertyId.'|'.$day.'|'.($roomTypeId ?? '*')] ??= (function () use ($propertyId, $day, $roomTypeId) {
            $row = DB::table('pms_inventory_daily')->where('property_id', $propertyId)->where('date', $day)
                ->when($roomTypeId, fn ($q) => $q->where('room_type_id', $roomTypeId))
                ->selectRaw('COALESCE(SUM(physical_rooms - out_of_order), 0) AS rooms, COALESCE(SUM(sold_definite + block_remaining_definite), 0) AS sold')->first();
            $rooms = (int) ($row->rooms ?? 0);

            return $rooms > 0 ? round((int) $row->sold / $rooms * 100, 2) : 0.0;
        })();
    }

    /** Fiyat sınırı: kural fiyatı sınırın dışına taşıyamaz; temel fiyat zaten dışındaysa ondan öteye götüremez. */
    private function clamp(int $propertyId, int $roomTypeId, int $rateCodeId, CarbonInterface $date, float $base, float $adjusted): float
    {
        $g = $this->guardrails->rule($propertyId, $roomTypeId, $rateCodeId, CarbonImmutable::parse($date->toDateString()));
        if (! $g) {
            return $adjusted;
        }
        if ($adjusted > $base && $g->ceiling_price !== null) {
            return min($adjusted, max($base, (float) $g->ceiling_price));
        }
        if ($adjusted < $base && $g->floor_price !== null) {
            return max($adjusted, min($base, (float) $g->floor_price));
        }

        return $adjusted;
    }
}
