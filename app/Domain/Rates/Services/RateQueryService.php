<?php

namespace App\Domain\Rates\Services;

use App\Domain\Inventory\Models\RoomType;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Reservations\Services\BookingRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fiyat sorgulama (Suite8 Rate Query): geliş, gece ve kişi sayısı için fiyat kodu × oda tipi tablosu. Her hücrede konaklama toplamı
 * (gece ortalamasıyla), konaklama boyunca en az boş oda ve fiyat kısıtlamaları (satış dönemi, en az / en çok gece, günlük kapalı /
 * CTA / CTD …) vardır. Fiyatı hiçbir oda tipinde bulunmayan kodlar listelenmez (Suite8 gibi).
 */
class RateQueryService
{
    public function __construct(private RateCalculator $rates, private AvailabilityService $availability, private BookingRules $rules) {}

    /**
     * @param  array<int, int>  $childBands  çocuk dağılımı (ChildCategories)
     * @return array{types: Collection<int, object>, available: array<int, int|null>, rates: Collection<int, object>}
     */
    public function grid(int $propertyId, CarbonImmutable $today, CarbonImmutable $arrival, int $nights, int $adults, array $childBands, ?int $categoryId = null): array
    {
        $children = (int) array_sum($childBands);
        $departure = $arrival->addDays($nights);
        $this->availability->rebuild($propertyId, $arrival, $departure->subDay());   // ileri tarihte tablo boş olabilir

        $types = DB::table('pms_room_types')->where('property_id', $propertyId)->where('is_active', true)->where('is_pseudo', false)->whereNull('deleted_at')
            ->orderBy('sort')->orderBy('code')->get(['id', 'code', 'name', 'max_adults', 'max_children', 'max_occupancy']);
        $avail = DB::table('pms_inventory_daily')->where('property_id', $propertyId)->where('date', '>=', $arrival->toDateString())->where('date', '<', $departure->toDateString())
            ->groupBy('room_type_id')->selectRaw('room_type_id, MIN(available) AS a, COUNT(*) AS days')->get()->keyBy('room_type_id');
        $available = $types->mapWithKeys(fn ($t) => [$t->id => isset($avail[$t->id]) && (int) $avail[$t->id]->days === $nights ? (int) $avail[$t->id]->a : null])->all();

        $codes = RateCode::query()->where('property_id', $propertyId)->where('is_active', true)
            ->when($categoryId, fn ($q) => $q->where('rate_category_id', $categoryId))->orderBy('code')->get();

        $rows = $codes->map(function (RateCode $rate) use ($types, $available, $today, $arrival, $nights, $adults, $children, $childBands) {
            $cells = [];
            foreach ($types as $t) {
                $total = 0.0;
                $occupancy = false;   // doluluğa göre fiyat kuralı uygulanan gece var mı
                for ($i = 0; $i < $nights; $i++) {
                    $quote = $this->rates->quote($rate, (int) $t->id, $arrival->addDays($i), $adults, $childBands);
                    if (! $quote->found()) {
                        $total = null;
                        break;
                    }
                    $total += $quote->amount;
                    $occupancy = $occupancy || $quote->occupancyRuleId !== null;
                }
                if ($total === null) {
                    continue;
                }
                $issues = $this->rules->rateIssues($rate, $today, $arrival, $nights, (int) $t->id);
                $fits = RoomType::exceeded($t, $adults, $children) === null;   // SORU-36: tek kural
                $cells[$t->id] = (object) ['total' => round($total, 2), 'average' => round($total / $nights, 2), 'issues' => $issues, 'fits' => $fits, 'occupancy' => $occupancy,
                    'ok' => $issues === [] && $fits && ($available[$t->id] ?? 0) > 0];
            }

            return (object) ['id' => $rate->id, 'code' => $rate->code, 'name' => $rate->name, 'currency' => $rate->currency_code, 'cells' => $cells];
        })->filter(fn ($r) => $r->cells !== [])->values();

        return ['types' => $types, 'available' => $available, 'rates' => $rows];
    }
}
