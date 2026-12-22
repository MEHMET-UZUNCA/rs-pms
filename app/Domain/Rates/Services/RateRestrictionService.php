<?php

namespace App\Domain\Rates\Services;

use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Parti 6: günlük fiyat kısıtlamaları (Suite8 Rate Restrictions) — pms_rate_restrictions.
 *  - Satır kapsamı: fiyat kodu (boş = bütün kodlar) × oda tipi (boş = bütün tipler) × gün. Bir güne uyan bütün satırlar birleşir,
 *    en sıkı olan geçerli olur (kapalı / CTA / CTD herhangi birinde; en az gece ve erken rezervasyonun büyüğü; en çok değerlerin küçüğü).
 *  - Closed: konaklamanın herhangi bir gecesi kapalıysa satılmaz. Closed to Arrival: geliş günü; Closed to Departure: ayrılış günü.
 *  - En az / en çok gece ve en az / en çok gün önceden rezervasyon geliş gününün satırından okunur (Suite8 gibi).
 * Denetim BookingRules::rateIssues içinde: kart (yetkiliye "yine de kaydet"), web API (reddedilir), hızlı rezervasyon (uyarı).
 */
class RateRestrictionService
{
    public const FLAGS = ['is_closed', 'closed_to_arrival', 'closed_to_departure'];

    public const NUMBERS = ['min_los', 'max_los', 'min_advance_days', 'max_advance_days'];

    /**
     * Kısıtlama ihlalleri (boşsa satılabilir).
     *
     * @return list<string>
     */
    public function issues(int $propertyId, ?int $rateCodeId, ?int $roomTypeId, CarbonImmutable $today, CarbonImmutable $arrival, CarbonImmutable $departure): array
    {
        if ($departure->lte($arrival)) {
            return [];
        }
        $days = $this->merged($propertyId, $rateCodeId, $roomTypeId, $arrival, $departure);
        if ($days->isEmpty()) {
            return [];
        }
        $d = fn (string $date) => CarbonImmutable::parse($date)->format('d.m.Y');
        $issues = [];
        $closed = $days->filter(fn ($r, $date) => $r['is_closed'] && $date < $departure->toDateString())->keys();
        if ($closed->isNotEmpty()) {
            $issues[] = __('pms.rr.err_closed', ['dates' => $closed->map($d)->implode(', ')]);
        }
        $first = $days[$arrival->toDateString()] ?? null;
        $last = $days[$departure->toDateString()] ?? null;
        if ($first && $first['closed_to_arrival']) {
            $issues[] = __('pms.rr.err_cta', ['date' => $d($arrival->toDateString())]);
        }
        if ($last && $last['closed_to_departure']) {
            $issues[] = __('pms.rr.err_ctd', ['date' => $d($departure->toDateString())]);
        }
        if ($first) {
            $nights = (int) $arrival->diffInDays($departure);
            $lead = (int) $today->diffInDays($arrival, false);
            foreach ([['min_los', $nights, fn ($v, $n) => $n < $v], ['max_los', $nights, fn ($v, $n) => $n > $v],
                ['min_advance_days', $lead, fn ($v, $n) => $n < $v], ['max_advance_days', $lead, fn ($v, $n) => $n > $v]] as [$field, $actual, $broken]) {
                if ($first[$field] !== null && $broken($first[$field], $actual)) {
                    $issues[] = __('pms.rr.err_'.$field, ['n' => $first[$field], 'date' => $d($arrival->toDateString())]);
                }
            }
        }

        return $issues;
    }

    /**
     * Güne göre birleşmiş kısıtlama: [Y-m-d => [is_closed, closed_to_arrival, closed_to_departure, min_los, max_los, min_advance_days, max_advance_days]].
     *
     * @return Collection<string, array<string, mixed>>
     */
    public function merged(int $propertyId, ?int $rateCodeId, ?int $roomTypeId, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $chain = $this->chain($rateCodeId);

        return DB::table('pms_rate_restrictions')->where('property_id', $propertyId)
            ->where('date', '>=', $from->toDateString())->where('date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('rate_code_id')->when($chain, fn ($w) => $w->orWhereIn('rate_code_id', $chain)))
            ->where(fn ($q) => $q->whereNull('room_type_id')->when($roomTypeId, fn ($w) => $w->orWhere('room_type_id', $roomTypeId)))
            ->get()->groupBy(fn ($r) => substr((string) $r->date, 0, 10))
            ->map(fn (Collection $rows) => $this->nearest($rows, $chain))
            ->map(fn (Collection $rows) => [
                'is_closed' => $rows->contains(fn ($r) => (bool) $r->is_closed),
                'closed_to_arrival' => $rows->contains(fn ($r) => (bool) $r->closed_to_arrival),
                'closed_to_departure' => $rows->contains(fn ($r) => (bool) $r->closed_to_departure),
                'min_los' => $rows->pluck('min_los')->filter()->max(), 'max_los' => $rows->pluck('max_los')->filter()->min(),
                'min_advance_days' => $rows->pluck('min_advance_days')->filter()->max(), 'max_advance_days' => $rows->pluck('max_advance_days')->filter()->min(),
            ]);
    }

    /**
     * Türetilmiş fiyat kodu (Suite8 derived rate): günlük kısıtlamalar üst koddan miras alınır; kodun o gün kendi satırı varsa
     * (oda tipi kapsamı ne olursa olsun) üst kodunki yok sayılır (override). Zincir: [kod, üst kod, onun üstü …] (en çok 5 kademe).
     *
     * @return list<int>
     */
    private function chain(?int $rateCodeId): array
    {
        $chain = [];
        for ($id = $rateCodeId; $id && count($chain) < 6 && ! in_array($id, $chain, true); $id = (int) DB::table('pms_rate_codes')->where('id', $id)->value('parent_rate_code_id')) {
            $chain[] = $id;
        }

        return $chain;
    }

    /** Günün satırları: bütün kodlara konanlar + zincirde satırı olan en yakın kodunkiler. */
    private function nearest(Collection $rows, array $chain): Collection
    {
        foreach ($chain as $id) {
            $own = $rows->filter(fn ($r) => (int) $r->rate_code_id === $id);
            if ($own->isNotEmpty()) {
                return $rows->filter(fn ($r) => $r->rate_code_id === null)->merge($own);
            }
        }

        return $rows;
    }

    /**
     * Toplu giriş: [from, to] arasında seçilen haftanın günlerine (ISO 1 = Pazartesi … 7 = Pazar) kısıtlamayı yazar. Değerler o kapsamın
     * satırını tamamen değiştirir; hepsi boşsa satır silinir. Yazılan gün sayısını, silmede silinen satır sayısını döner.
     *
     * @param  list<int>  $weekdays
     * @param  array<string, mixed>  $values  FLAGS (bool) + NUMBERS (int|null)
     */
    public function apply(int $propertyId, ?int $rateCodeId, ?int $roomTypeId, CarbonImmutable $from, CarbonImmutable $to, array $weekdays, array $values, ?int $userId): int
    {
        $row = [];
        foreach (self::FLAGS as $f) {
            $row[$f] = (bool) ($values[$f] ?? false);
        }
        foreach (self::NUMBERS as $f) {
            $row[$f] = isset($values[$f]) && $values[$f] !== '' && $values[$f] !== null && (int) $values[$f] > 0 ? (int) $values[$f] : null;
        }
        $empty = ! array_filter($row, fn ($v) => $v);

        return DB::transaction(function () use ($propertyId, $rateCodeId, $roomTypeId, $from, $to, $weekdays, $row, $empty, $userId) {
            $count = 0;
            $old = [];   // ezilen ve silinen satırlar
            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                if (! in_array($day->isoWeekday(), $weekdays, true)) {
                    continue;
                }
                $scope = DB::table('pms_rate_restrictions')->where('property_id', $propertyId)->where('date', $day->toDateString())
                    ->when($rateCodeId, fn ($q) => $q->where('rate_code_id', $rateCodeId), fn ($q) => $q->whereNull('rate_code_id'))
                    ->when($roomTypeId, fn ($q) => $q->where('room_type_id', $roomTypeId), fn ($q) => $q->whereNull('room_type_id'));
                $rows = DeletedRows::snapshot((clone $scope)->orderBy('id'))['pms_rate_restrictions'] ?? [];
                array_push($old, ...$rows);
                $existing = collect($rows)->pluck('id');
                if ($empty) {
                    $count += (clone $scope)->delete();   // silmede sayı silinen satır (kısıtlaması olmayan gün sayılmaz)

                    continue;
                } elseif ($existing->isNotEmpty()) {
                    DB::table('pms_rate_restrictions')->where('id', $existing->first())->update($row + ['updated_by' => $userId, 'updated_at' => now()]);
                    DB::table('pms_rate_restrictions')->whereIn('id', $existing->slice(1)->all())->delete();   // boş kapsamlı (NULL) yinelenen satır kalmaz
                } else {
                    DB::table('pms_rate_restrictions')->insert($row + ['property_id' => $propertyId, 'rate_code_id' => $rateCodeId, 'room_type_id' => $roomTypeId,
                        'date' => $day->toDateString(), 'updated_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
                }
                $count++;
            }
            Audit::recordOrFail('rate_restriction', $rateCodeId ?? 0, $empty ? 'deleted' : 'updated', $old ? ['pms_rate_restrictions' => $old] : null, $row + [
                'room_type_id' => $roomTypeId, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'weekdays' => implode(',', $weekdays), 'days' => $count,
            ], null, $propertyId);

            return $count;
        });
    }
}
