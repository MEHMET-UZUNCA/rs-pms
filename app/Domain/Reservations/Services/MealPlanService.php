<?php

namespace App\Domain\Reservations\Services;

use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Support\ReservationOptions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Multiboard / Meal Plan: rezervasyonun gece gece pansiyonu ve mutfak için gün gün öğün sayıları.
 *
 * Öğün kuralı (Fidelio Meal Plan defaults, Ayarlar → Rezervasyon seçenekleri):
 *  - Giriş günü: yalnız "giriş günü" işaretli öğünler (Rocks: akşam yemeği), o gecenin pansiyonu içeriyorsa.
 *  - Ara günler: kahvaltı bir önceki gecenin pansiyonundan, öğle ve akşam o gecenin pansiyonundan (kalış ortasında değişiklik doğru sayılır).
 *  - Çıkış günü: yalnız "çıkış günü" işaretli öğünler (Rocks: kahvaltı, öğle), son gecenin pansiyonu içeriyorsa.
 *  - Günübirlik: "günübirlik" işaretli öğünler.
 */
class MealPlanService
{
    public const MEALS = ['breakfast', 'lunch', 'dinner'];

    /**
     * Seçili gecelerin pansiyonunu değiştirir (Fidelio Meal Plan / Multiboard). $adjustRate ise henüz kaydı atılmamış gecelerin fiyatına
     * eski ve yeni pansiyon değeri arasındaki fark eklenir (pansiyon elemanları gecenin kişi sayısıyla hesaplanır); gece elle fiyatlı olur,
     * böylece sonraki yeniden fiyatlama farkı silmez. Kaydı atılmış gece yalnız pansiyon değiştirir.
     *
     * @return array{count: int, difference: float}
     */
    public function changeBoard(Reservation $reservation, string $from, string $to, ?int $packageId, bool $adjustRate = false): array
    {
        if (in_array($reservation->status, ['cancelled', 'checked_out', 'no_show'], true)) {
            throw new RuntimeException(__('pms.meal.err_status'));
        }
        if ($packageId && ! DB::table('pms_packages')->where('id', $packageId)->where('property_id', $reservation->property_id)->where('type', 'board')->exists()) {
            throw new RuntimeException(__('pms.meal.err_board'));
        }

        return DB::transaction(function () use ($reservation, $from, $to, $packageId, $adjustRate) {
            app(ReservationService::class)->lockForWrite($reservation);   // rezervasyon gecelerden önce
            if ($reservation->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id, $from, $to);   // FD-3
            }
            $nights = $reservation->nightRows()->where('status', '!=', 'cancelled')->whereBetween('stay_date', [$from, $to])->get();
            $elements = DB::table('pms_package_elements')->whereIn('package_id', $nights->pluck('package_id')->push($packageId)->filter()->unique()->all() ?: [0])
                ->get()->groupBy('package_id');
            $value = fn (?int $id, ReservationNight $n) => $id ? PackagePosting::value($elements[$id] ?? [], (int) $n->adults, (int) $n->children, $n->currency_code,
                (int) $reservation->property_id, $n->stay_date->toDateString()) ?? 0.0 : 0.0;

            // HATA-100: fiyat ayarlanmadan pansiyon değişince elle fiyatlı gecenin fiyata dahil pansiyon payı gece fiyatını aşamaz
            if (! $adjustRate && ! SyncContext::syncing()) {
                $included = $packageId && DB::table('pms_packages')->where('id', $packageId)->value('is_included_in_rate');
                $over = $nights->filter(fn ($n) => $n->status === 'expected' && $n->is_overridden && $included
                    && $value($packageId, $n) > (float) $n->amount + 0.005
                    && $value($packageId, $n) > (float) $n->package_included_amount + 0.005);
                if ($over->isNotEmpty()) {
                    throw new RuntimeException(__('pms.nprice.err_package_over', ['list' => $over->map(fn ($n) => __('pms.nprice.below_package_item', [
                        'date' => $n->stay_date->format('d.m.Y'), 'amount' => number_format((float) $n->amount, 2, ',', '.'),
                        'package' => number_format($value($packageId, $n), 2, ',', '.')]))->implode('; ')]));
                }
            }
            $difference = 0.0;
            $includedIn = fn (?int $id) => $id && DB::table('pms_packages')->where('id', $id)->value('is_included_in_rate');
            foreach ($nights as $night) {
                $values = ['package_id' => $packageId];
                // HATA-103: yazılmamış gecenin pansiyon payı yeni pansiyonla yeniden hesaplanır (HATA-93 / HATA-100 kuralları yeni payla işler)
                if ($night->status === 'expected' && (int) $night->package_id !== (int) $packageId) {
                    $share = $value($packageId, $night);
                    $values += ['package_amount' => $share, 'package_included_amount' => $includedIn($packageId) ? $share : 0];
                }
                if ($adjustRate && $night->status === 'expected' && (int) $night->package_id !== (int) $packageId) {
                    $old = $value($night->package_id ? (int) $night->package_id : null, $night);
                    $new = $value($packageId, $night);
                    $diff = round($new - $old, 2);
                    if ($diff != 0.0) {
                        $amount = round((float) $night->amount + $diff, 2);
                        $values += ['amount' => $amount, 'manual_amount' => $amount, 'is_overridden' => true, 'override_source' => $night->is_overridden ? $night->override_source : 'board', 'package_amount' => $new,
                            'net_amount' => round((float) $night->net_amount * ((float) $night->amount != 0.0 ? $amount / (float) $night->amount : 1), 2)];
                        $difference += $diff;
                    }
                }
                // SORU-49: bölünen / sıfır fiyatlı gecede dahil pansiyon payı gece fiyatını aşmaz (ReservationService::buildNights ile aynı)
                $amount = (float) ($values['amount'] ?? $night->amount);
                if ($reservation->share_rate_mode && ($values['package_included_amount'] ?? 0) > $amount) {
                    $values['package_amount'] = $values['package_included_amount'] = $amount;
                }
                $night->update($values);
            }
            if ($difference != 0.0) {
                $active = $reservation->nightRows()->where('status', '<>', 'cancelled');
                $reservation->update(['is_rate_overridden' => true, 'total_room_amount' => (float) (clone $active)->sum('amount'), 'total_package_amount' => (float) (clone $active)->sum('package_amount')]);
            }

            return ['count' => $nights->count(), 'difference' => round($difference, 2)];
        });
    }

    /**
     * Bir rezervasyonun o gün aldığı öğünler ve kişi sayısının alındığı gece: giriş / çıkış / günübirlik günlerinde Meal Plan defaults,
     * aradaki günlerde kahvaltı önceki gecenin, öğle ve akşam o gecenin pansiyonundan.
     *
     * @return array{0: array<string, bool>, 1: ?object}
     */
    private static function mealsOn(object $r, Collection $byDate, CarbonImmutable $d, array $options, \Closure $meals): array
    {
        $arrival = CarbonImmutable::parse($r->arrival_date);
        $departure = CarbonImmutable::parse($r->departure_date);
        $tonight = $byDate[$d->toDateString()] ?? null;
        $lastNight = $byDate[$d->subDay()->toDateString()] ?? null;
        if ($r->is_day_use) {
            return [array_intersect_key($meals($tonight?->package_id), array_filter($options['meals_day_use'])), $tonight];
        }
        if ($d->equalTo($arrival)) {
            return [array_intersect_key($meals($tonight?->package_id), array_filter($options['meals_first_day'])), $tonight];
        }
        if ($d->equalTo($departure)) {
            return [array_intersect_key($meals($lastNight?->package_id), array_filter($options['meals_departure_day'])), $lastNight];
        }

        return [['breakfast' => $meals($lastNight?->package_id)['breakfast'], 'lunch' => $meals($tonight?->package_id)['lunch'], 'dinner' => $meals($tonight?->package_id)['dinner']],
            $tonight ?? $lastNight];
    }

    /**
     * Suite8 "Display guests on mealplan forecast screen": günün öğün alan rezervasyonları — oda, ana misafir, kişi, pansiyon, öğünler; ayar
     * açıkken ek misafirlerin adları da (sayılar forecast() ile aynı kuraldan).
     *
     * @return list<array{reservation_id: int, room: ?string, guest: string, companions: list<string>, adults: int, children: int, board: ?string, meals: list<string>}>
     */
    public function guestsOn(int $propertyId, CarbonImmutable $day): array
    {
        $options = ReservationOptions::get($propertyId);
        $boards = DB::table('pms_packages')->where('property_id', $propertyId)->where('type', 'board')->get()->keyBy('id');
        $meals = fn (?int $packageId) => $packageId && isset($boards[$packageId])
            ? ['breakfast' => (bool) $boards[$packageId]->includes_breakfast, 'lunch' => (bool) $boards[$packageId]->includes_lunch, 'dinner' => (bool) $boards[$packageId]->includes_dinner]
            : ['breakfast' => false, 'lunch' => false, 'dinner' => false];
        $key = $day->toDateString();
        $reservations = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->where('r.property_id', $propertyId)->whereIn('r.status', ['confirmed', 'tentative', 'in_house', 'checked_out'])
            ->where('r.arrival_date', '<=', $key)->where('r.departure_date', '>=', $key)
            ->orderBy('rm.number')->orderBy('p.display_name')
            ->get(['r.id', 'r.profile_id', 'r.arrival_date', 'r.departure_date', 'r.is_day_use', 'rm.number AS room', 'p.display_name AS guest']);
        $nights = DB::table('pms_reservation_nights')->whereIn('reservation_id', $reservations->pluck('id'))->where('status', '!=', 'cancelled')
            ->whereIn('stay_date', [$key, $day->subDay()->toDateString()])
            ->get(['reservation_id', 'stay_date', 'package_id', 'adults', 'children'])->groupBy('reservation_id');
        $companions = $options['meal_forecast_guests']
            ? DB::table('pms_reservation_guests as g')->join('pms_profiles as p', 'p.id', '=', 'g.profile_id')->whereIn('g.reservation_id', $reservations->pluck('id'))
                ->orderBy('g.id')->get(['g.reservation_id', 'g.profile_id', 'p.display_name'])->groupBy('reservation_id')
            : collect();
        $out = [];
        foreach ($reservations as $r) {
            $byDate = ($nights[$r->id] ?? collect())->keyBy(fn ($n) => (string) substr((string) $n->stay_date, 0, 10));
            if ($r->is_day_use && $key !== substr((string) $r->arrival_date, 0, 10)) {
                continue;
            }
            [$take, $pax] = self::mealsOn($r, $byDate, $day, $options, $meals);
            $take = array_keys(array_filter($take));
            if (! $pax || ! $take) {
                continue;
            }
            $out[] = ['reservation_id' => (int) $r->id, 'room' => $r->room, 'guest' => (string) $r->guest,
                'companions' => ($companions[$r->id] ?? collect())->where('profile_id', '!=', $r->profile_id)->pluck('display_name')->values()->all(),
                'adults' => (int) $pax->adults, 'children' => (int) $pax->children, 'board' => isset($boards[$pax->package_id]) ? $boards[$pax->package_id]->code : null, 'meals' => $take];
        }

        return $out;
    }

    /**
     * Gün gün öğün sayıları (rezervasyonlar + öğün planına eklenen bloklar): [tarih => [meal => [adults, children]]], ayrıca pansiyon bazında gece sayısı.
     *
     * @return array<string, array<string, array{adults: int, children: int}>>
     */
    public function forecast(int $propertyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $options = ReservationOptions::get($propertyId);
        $boards = DB::table('pms_packages')->where('property_id', $propertyId)->where('type', 'board')->get()->keyBy('id');
        $meals = fn (?int $packageId) => $packageId && isset($boards[$packageId])
            ? ['breakfast' => (bool) $boards[$packageId]->includes_breakfast, 'lunch' => (bool) $boards[$packageId]->includes_lunch, 'dinner' => (bool) $boards[$packageId]->includes_dinner]
            : ['breakfast' => false, 'lunch' => false, 'dinner' => false];

        $days = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $days[$d->toDateString()] = array_fill_keys(self::MEALS, ['adults' => 0, 'children' => 0]);
        }

        $reservations = DB::table('pms_reservations')->where('property_id', $propertyId)
            ->whereIn('status', ['confirmed', 'tentative', 'in_house', 'checked_out'])
            ->where('arrival_date', '<=', $to->toDateString())->where('departure_date', '>=', $from->toDateString())
            ->get(['id', 'arrival_date', 'departure_date', 'is_day_use']);
        $nights = DB::table('pms_reservation_nights')->whereIn('reservation_id', $reservations->pluck('id'))->where('status', '!=', 'cancelled')
            ->get(['reservation_id', 'stay_date', 'package_id', 'adults', 'children'])->groupBy('reservation_id');

        foreach ($reservations as $r) {
            $byDate = ($nights[$r->id] ?? collect())->keyBy(fn ($n) => (string) substr((string) $n->stay_date, 0, 10));
            if ($byDate->isEmpty()) {
                continue;
            }
            $arrival = CarbonImmutable::parse($r->arrival_date);
            $departure = CarbonImmutable::parse($r->departure_date);
            $last = $r->is_day_use ? $arrival : $departure;
            for ($d = $arrival; $d->lte($last); $d = $d->addDay()) {
                $key = $d->toDateString();
                if (! isset($days[$key])) {
                    continue;
                }
                [$take, $pax] = self::mealsOn($r, $byDate, $d, $options, $meals);
                if (! $pax) {
                    continue;
                }
                foreach (array_keys(array_filter($take)) as $meal) {
                    $days[$key][$meal]['adults'] += (int) $pax->adults;
                    $days[$key][$meal]['children'] += (int) $pax->children;
                }
            }
        }

        if ($options['blocks_in_meal_plan']) {
            foreach ($this->blocks($propertyId, $from, $to) as $block) {
                foreach ($block['meals'] as $date => $meals) {
                    foreach ($meals as $meal => $adults) {
                        $days[$date][$meal]['adults'] += $adults;
                    }
                }
            }
        }

        return $days;
    }

    /**
     * Öğün planına eklenen bloklar (Suite8 Blocks in meal plan forecast; blokta "Add to mealplan"): yalnız alınmamış ve bırakılmamış odalar
     * (kota − alınan − bırakılan). Alınan oda kendi rezervasyonuyla sayılır, burada sayılmaz; geçmiş gecenin boş odası gelmemiştir, sayılmaz.
     * Oda başına kişi blokta tutulmaz: "bloktan al" ekranının varsayılanı (2 yetişkin). Pansiyon bloğun fiyat kodunun pansiyonudur. Gece başı oda
     * sayısı bir öncekinden azsa fark çıkış günü, çoksa fark giriş günü öğünleriyle sayılır.
     *
     * @return list<array{id: int, code: string, name: string, board: ?string, room_nights: int, adults: int, meals: array<string, array<string, int>>}>
     */
    public function blocks(int $propertyId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $options = ReservationOptions::get($propertyId);
        if (! $options['blocks_in_meal_plan']) {
            return [];
        }
        $bd = substr((string) DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date'), 0, 10);
        $blocks = DB::table('pms_blocks as b')->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'b.rate_code_id')
            ->leftJoin('pms_packages as pk', fn ($j) => $j->on('pk.id', '=', 'rc.package_id')->where('pk.type', 'board'))
            ->where('b.property_id', $propertyId)->whereNull('b.deleted_at')->where('b.status', '<>', 'cancelled')->where('b.include_in_meal_plan', true)
            ->where('b.start_date', '<=', $to->toDateString())->where('b.end_date', '>=', $from->toDateString())->orderBy('b.start_date')->orderBy('b.code')
            ->get(['b.id', 'b.code', 'b.name', 'pk.code as board', 'pk.includes_breakfast as breakfast', 'pk.includes_lunch as lunch', 'pk.includes_dinner as dinner']);
        $rooms = DB::table('pms_block_inventory')->whereIn('block_id', $blocks->pluck('id'))->where('date', '>=', max($bd, $from->subDay()->toDateString()))
            ->where('date', '<=', $to->toDateString())->whereRaw('allotted > picked_up + released')
            ->get(['block_id', 'room_type_id', 'date', DB::raw('allotted - picked_up - released AS rooms')])->groupBy('block_id');
        $out = [];
        foreach ($blocks as $b) {
            $row = ['id' => (int) $b->id, 'code' => $b->code, 'name' => $b->name, 'board' => $b->board, 'room_nights' => 0, 'adults' => 0, 'meals' => []];
            foreach (($rooms[$b->id] ?? collect())->groupBy('room_type_id') as $nights) {
                $left = $nights->mapWithKeys(fn ($n) => [substr((string) $n->date, 0, 10) => (int) $n->rooms]);
                for ($d = $from; $d->lte($to); $d = $d->addDay()) {
                    $key = $d->toDateString();
                    [$last, $tonight] = [$left[$d->subDay()->toDateString()] ?? 0, $left[$key] ?? 0];
                    $row['room_nights'] += $tonight;
                    $stay = min($last, $tonight);
                    foreach (self::MEALS as $meal) {
                        $count = $b->{$meal} ? $stay + ($options['meals_first_day'][$meal] ? $tonight - $stay : 0) + ($options['meals_departure_day'][$meal] ? $last - $stay : 0) : 0;
                        if ($count > 0) {
                            $row['meals'][$key][$meal] = ($row['meals'][$key][$meal] ?? 0) + $count * BlockService::DEFAULT_ADULTS;
                        }
                    }
                }
            }
            $row['adults'] = $row['room_nights'] * BlockService::DEFAULT_ADULTS;
            if ($row['room_nights'] > 0 || $row['meals']) {
                $out[] = $row;
            }
        }

        return $out;
    }
}
