<?php

namespace App\Domain\Reports;

use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bütçe (Suite8 Budget; docs/10 §10.5). pms_budgets'ta günlük satırlar (dimension 'total'): girilen göstergeler satılan oda, oda geliri,
 * yiyecek-içecek geliri ve diğer gelir. Doluluk, ADR, RevPAR ve toplam gelir bunlardan hesaplanır (Varsayılan (Suite8): doluluk ve
 * RevPAR bütçesi fiziksel oda sayısına göre, arızalı oda düşülmez). Aylık giriş günlere eşit dağıtılır; günler tek tek değiştirilebilir.
 */
class Budget
{
    /** Girilen göstergeler. */
    public const METRICS = ['rooms_sold', 'room_revenue', 'fnb_revenue', 'other_revenue'];

    /** Bütçe / gerçekleşen karşılaştırmasındaki göstergeler. */
    public const COMPARED = ['rooms_available', 'rooms_sold', 'occupancy', 'adr', 'revpar', 'room_revenue', 'fnb_revenue', 'other_revenue', 'total_revenue'];

    public function exists(int $propertyId, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return DB::table('pms_budgets')->where('property_id', $propertyId)->where('dimension', 'total')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->exists();
    }

    /** Satılabilir fiziksel oda (etkin, sözde oda değil). */
    public function rooms(int $propertyId): int
    {
        return (int) DB::table('pms_rooms')->where('property_id', $propertyId)->where('is_active', true)->where('is_pseudo', false)->whereNull('deleted_at')->count();
    }

    /**
     * Dönemin bütçe göstergeleri; dönemde bütçe yoksa null.
     *
     * @return array<string, int|float|null>|null
     */
    public function figures(int $propertyId, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $sums = DB::table('pms_budgets')->where('property_id', $propertyId)->where('dimension', 'total')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->whereIn('metric', self::METRICS)
            ->groupBy('metric')->selectRaw('metric, SUM(value) AS v')->pluck('v', 'metric');
        if ($sums->isEmpty()) {
            return null;
        }

        return $this->derive($sums->map(fn ($v) => (float) $v)->all(), $this->rooms($propertyId) * ((int) $from->diffInDays($to) + 1));
    }

    /**
     * @param  array<string, float|int|null>  $v  girilen göstergeler
     * @return array<string, int|float|null>
     */
    public function derive(array $v, int $available): array
    {
        $sold = (int) round((float) ($v['rooms_sold'] ?? 0));
        $room = round((float) ($v['room_revenue'] ?? 0), 2);
        $fnb = round((float) ($v['fnb_revenue'] ?? 0), 2);
        $other = round((float) ($v['other_revenue'] ?? 0), 2);

        return ['rooms_available' => $available, 'rooms_sold' => $sold, 'occupancy' => $available ? round($sold * 100 / $available, 1) : 0.0,
            'adr' => $sold ? round($room / $sold, 2) : 0.0, 'revpar' => $available ? round($room / $available, 2) : 0.0,
            'room_revenue' => $room, 'fnb_revenue' => $fnb, 'other_revenue' => $other, 'total_revenue' => round($room + $fnb + $other, 2)];
    }

    /**
     * Aralıktaki günlük bütçe: tarih => gösterge => değer.
     *
     * @return Collection<string, array<string, float>>
     */
    public function days(int $propertyId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return DB::table('pms_budgets')->where('property_id', $propertyId)->where('dimension', 'total')
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->whereIn('metric', self::METRICS)
            ->get(['date', 'metric', 'value'])->groupBy(fn ($r) => substr((string) $r->date, 0, 10))
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->metric => (float) $r->value])->all());
    }

    /**
     * Günlük değerleri yazar: boş (null) değer o günün göstergesini siler. Değişiklik değişiklik kaydına yazılır.
     *
     * @param  array<string, array<string, float|int|null>>  $days  tarih (Y-m-d) => gösterge => değer
     */
    public function saveDays(int $propertyId, array $days, string $label): int
    {
        $changed = 0;
        $old = [];
        $new = [];
        DB::transaction(function () use ($propertyId, $days, &$changed, &$old, &$new) {
            $current = $days ? $this->days($propertyId, CarbonImmutable::parse(min(array_keys($days))), CarbonImmutable::parse(max(array_keys($days)))) : collect();
            foreach ($days as $date => $values) {
                foreach (self::METRICS as $m) {
                    if (! array_key_exists($m, $values)) {
                        continue;
                    }
                    $before = $current[$date][$m] ?? null;
                    $after = $values[$m] === null ? null : round((float) $values[$m], 2);
                    if ($before === $after || ($before !== null && $after !== null && abs($before - $after) < 0.005)) {
                        continue;
                    }
                    $key = ['property_id' => $propertyId, 'date' => $date, 'metric' => $m, 'dimension' => 'total', 'dimension_key' => ''];
                    if ($after === null) {
                        DB::table('pms_budgets')->where($key)->delete();
                    } elseif ($before === null) {
                        DB::table('pms_budgets')->insert($key + ['value' => $after, 'created_at' => now(), 'updated_at' => now()]);
                    } else {
                        DB::table('pms_budgets')->where($key)->update(['value' => $after, 'updated_at' => now()]);
                    }
                    $old[$date.' '.$m] = $before;
                    $new[$date.' '.$m] = $after;
                    $changed++;
                }
            }
        });
        if ($changed) {
            Audit::record('budget', (int) str_replace('-', '', substr($label, 0, 7)), 'updated', $old, $new, $label, $propertyId);
        }

        return $changed;
    }

    /**
     * Aylık toplamı ayın günlerine eşit dağıtır (Varsayılan (Suite8)): oda sayısında kalan ilk günlere birer birer, tutarda kuruş farkı
     * son güne. Boş (null) gösterge ayın o göstergesini siler.
     *
     * @param  array<string, float|int|null>  $totals
     * @return array<string, array<string, float|int|null>>
     */
    public function distribute(CarbonImmutable $month, array $totals): array
    {
        $first = $month->startOfMonth();
        $n = $first->daysInMonth;
        $days = [];
        for ($i = 0; $i < $n; $i++) {
            $days[$first->addDays($i)->toDateString()] = [];
        }
        $dates = array_keys($days);
        foreach (self::METRICS as $m) {
            if (! array_key_exists($m, $totals)) {
                continue;
            }
            $total = $totals[$m];
            if ($total === null) {
                foreach ($dates as $d) {
                    $days[$d][$m] = null;
                }

                continue;
            }
            if ($m === 'rooms_sold') {
                $total = (int) round((float) $total);
                $base = intdiv($total, $n);
                $rest = $total - $base * $n;
                foreach ($dates as $i => $d) {
                    $days[$d][$m] = $base + ($i < $rest ? 1 : 0);
                }

                continue;
            }
            $cents = (int) round((float) $total * 100);
            $share = intdiv($cents, $n);
            foreach ($dates as $i => $d) {
                $days[$d][$m] = ($i === $n - 1 ? $cents - $share * ($n - 1) : $share) / 100;
            }
        }

        return $days;
    }
}
