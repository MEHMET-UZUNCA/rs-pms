<?php

namespace App\Domain\Reports;

use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Manuel istatistikler (Suite8 Manual Statistics; docs/10 §10.6). Otelin tanımladığı sayaçlar (Ayarlar → Kod tabloları → Manuel
 * istatistik kodları; pms_reason_codes kategori manual_statistic) iş gününe girilir: F&B kuver, spa misafiri … Değer pms_manual_statistics'e
 * kod ve adıyla yazılır (kod sonradan değişse de geçmiş satır adını korur). Manager raporunda gün / ay / yıl toplamlarıyla görünür.
 */
class ManualStatistics
{
    public const CATEGORY = 'manual_statistic';

    /** @return Collection<int, object{code: string, name: string}> */
    public function codes(int $propertyId): Collection
    {
        return DB::table('pms_reason_codes')->where('property_id', $propertyId)->where('category', self::CATEGORY)->where('is_active', true)
            ->orderBy('code')->get(['code', 'name']);
    }

    /** @return Collection<string, object> kod => satır */
    public function values(int $propertyId, string $date): Collection
    {
        return DB::table('pms_manual_statistics')->where('property_id', $propertyId)->where('business_date', $date)->get()->keyBy('code');
    }

    /**
     * Dönem toplamları; hiç değer girilmemiş kod listelenmez.
     *
     * @param  array<string, array{0: CarbonImmutable, 1: CarbonImmutable}>  $periods
     * @return list<array{code: string, name: string, sums: array<string, float>}>
     */
    public function periodSums(int $propertyId, array $periods): array
    {
        $min = min(array_map(fn ($p) => $p[0]->toDateString(), $periods));
        $max = max(array_map(fn ($p) => $p[1]->toDateString(), $periods));
        $rows = DB::table('pms_manual_statistics')->where('property_id', $propertyId)->whereBetween('business_date', [$min, $max])
            ->orderBy('business_date')->get(['business_date', 'code', 'name', 'value']);
        if ($rows->isEmpty()) {
            return [];
        }
        $names = $this->codes($propertyId)->pluck('name', 'code');
        $out = [];
        foreach ($rows->groupBy('code')->sortKeys() as $code => $list) {
            $sums = [];
            foreach ($periods as $key => [$from, $to]) {
                [$f, $t] = [$from->toDateString(), $to->toDateString()];
                $sums[$key] = round((float) $list->filter(fn ($r) => ($d = substr((string) $r->business_date, 0, 10)) >= $f && $d <= $t)->sum('value'), 2);
            }
            $out[] = ['code' => (string) $code, 'name' => (string) ($names[$code] ?? $list->last()->name), 'sums' => $sums];
        }

        return $out;
    }

    /**
     * Günün değerlerini yazar: boş değer satırı siler. Her değişiklik değişiklik kaydına yazılır.
     *
     * @param  array<string, float|null>  $values  kod => değer
     */
    public function save(int $propertyId, string $date, array $values, ?int $userId): int
    {
        $names = DB::table('pms_reason_codes')->where('property_id', $propertyId)->where('category', self::CATEGORY)->pluck('name', 'code');
        $changed = 0;
        DB::transaction(function () use ($propertyId, $date, $values, $userId, $names, &$changed) {
            $current = $this->values($propertyId, $date);
            foreach ($values as $code => $value) {
                $row = $current[$code] ?? null;
                if (! $row && ! isset($names[$code])) {
                    continue;   // bilinmeyen kod
                }
                $before = $row ? round((float) $row->value, 2) : null;
                $after = $value === null ? null : round((float) $value, 2);
                if ($before === $after || ($before !== null && $after !== null && abs($before - $after) < 0.005)) {
                    continue;
                }
                if ($after === null) {
                    DB::table('pms_manual_statistics')->where('id', $row->id)->delete();
                    $id = (int) $row->id;
                } elseif ($row) {
                    DB::table('pms_manual_statistics')->where('id', $row->id)->update(['value' => $after, 'created_by' => $userId, 'updated_at' => now()]);
                    $id = (int) $row->id;
                } else {
                    $id = (int) DB::table('pms_manual_statistics')->insertGetId(['property_id' => $propertyId, 'business_date' => $date, 'code' => $code,
                        'name' => mb_substr((string) $names[$code], 0, 100), 'value' => $after, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
                }
                Audit::record('manual_statistic', $id, $after === null ? 'deleted' : ($row ? 'updated' : 'created'),
                    ['business_date' => $date, 'code' => $code, 'value' => $before], ['business_date' => $date, 'code' => $code, 'value' => $after], null, $propertyId);
                $changed++;
            }
        });

        return $changed;
    }
}
