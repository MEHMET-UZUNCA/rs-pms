<?php

namespace App\Domain\Profiles\Services;

use App\Domain\Core\Models\Property;
use App\Domain\FrontOffice\Services\GuestRequestService;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doğum günü hatırlatması (Fidelio Automatic Traces → Profiles: BIR "Birthday in one week").
 * Ana ekranda önümüzdeki günlerin doğum günleri; içerideki ya da gelecek misafir için doğum günü gününe resepsiyon isteği (trace) otomatik açılır.
 */
class BirthdayService
{
    public const DAYS = 7;

    public const TRACE_PREFIX = 'BIR';

    public function __construct(private readonly GuestRequestService $requests) {}

    /**
     * Önümüzdeki DAYS gün (bugün dahil) doğum günü olan etkin bireysel profiller; içerideyse oda, gelecekse geliş tarihi ile.
     *
     * @return Collection<int, object>
     */
    public function upcoming(int $propertyId, int $limit = 30): Collection
    {
        $today = $this->today($propertyId);
        $days = collect(range(0, self::DAYS))->mapWithKeys(fn ($i) => [$today->addDays($i)->format('m-d') => $today->addDays($i)]);
        $monthDay = DB::connection()->getDriverName() === 'sqlite' ? "strftime('%m-%d', p.birth_date)" : "DATE_FORMAT(p.birth_date, '%m-%d')";
        $rows = DB::table('pms_profiles as p')->where('p.property_id', $propertyId)->where('p.type', 'individual')->where('p.status', 'active')
            ->whereNull('p.merged_into_id')->whereNull('p.deleted_at')->whereNotNull('p.birth_date')
            ->whereIn(DB::raw($monthDay), $days->keys()->all())
            ->get(['p.id', 'p.display_name', 'p.birth_date', 'p.vip_level_id']);
        if ($rows->isEmpty()) {
            return collect();
        }
        $stays = DB::table('pms_reservations as r')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->where('r.property_id', $propertyId)
            ->whereIn('r.profile_id', $rows->pluck('id'))->where(fn ($q) => $q->where('r.status', 'in_house')
            ->orWhere(fn ($w) => $w->whereIn('r.status', ['confirmed', 'tentative'])->whereBetween('r.arrival_date', [$today->toDateString(), $today->addDays(self::DAYS)->toDateString()])))
            ->orderByRaw("CASE r.status WHEN 'in_house' THEN 0 ELSE 1 END")->orderBy('r.arrival_date')
            ->get(['r.id', 'r.profile_id', 'r.status', 'r.arrival_date', 'r.departure_date', 'rm.number as room'])->groupBy('profile_id');

        return $rows->map(function ($p) use ($days, $stays) {
            $born = CarbonImmutable::parse($p->birth_date);
            $date = $days[$born->format('m-d')];
            $stay = $stays[$p->id][0] ?? null;

            return (object) ['profile_id' => $p->id, 'name' => $p->display_name, 'date' => $date, 'age' => $born->diffInYears($date),
                'reservation_id' => $stay?->id, 'in_house' => $stay?->status === 'in_house', 'room' => $stay?->room,
                'arrival' => $stay && $stay->status !== 'in_house' ? CarbonImmutable::parse($stay->arrival_date) : null];
        })->sortBy([fn ($a, $b) => $a->date <=> $b->date, fn ($a, $b) => (int) ! $a->reservation_id <=> (int) ! $b->reservation_id])->values()->take($limit);
    }

    /** Konaklaması sırasında doğum günü olanlar için doğum günü gününe resepsiyon isteği (bir kez). Açılan istek sayısı. */
    public function createTraces(int $propertyId): int
    {
        $count = 0;
        foreach ($this->upcoming($propertyId, 500) as $b) {
            if (! $b->reservation_id) {
                continue;
            }
            $r = Reservation::query()->find($b->reservation_id);
            if (! $r || $b->date->lt($r->arrival_date) || $b->date->gte($r->departure_date)) {
                continue;   // doğum günü konaklama dışında
            }
            $exists = DB::table('pms_traces')->where('traceable_type', Reservation::class)->where('traceable_id', $r->id)
                ->where('message', 'like', self::TRACE_PREFIX.' %')->where('trace_date', $b->date->toDateString())->exists();
            if ($exists) {
                continue;
            }
            $this->requests->create($propertyId, ['reservation_id' => $r->id, 'department' => 'front_office', 'kind' => 'request', 'priority' => 'normal',
                'due_at' => $b->date->setTime(9, 0)->toDateTimeString(),
                'message' => self::TRACE_PREFIX.' '.__('pms.birthday.trace', ['name' => $b->name, 'age' => $b->age, 'date' => $b->date->format('d.m.Y')])], null);
            $count++;
        }

        return $count;
    }

    private function today(int $propertyId): CarbonImmutable
    {
        return CarbonImmutable::parse(Property::query()->whereKey($propertyId)->value('current_business_date'));
    }
}
