<?php

namespace App\Domain\Housekeeping\Services;

use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Support\Audit\DeletedRows;
use App\Support\GlobalSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turndown (Suite8 Housekeeping → Turndown): akşam yatak hazırlığı listesi. Bu gece otelde kalacak ("in house" ya da bugün gelecek,
 * oda atanmış) ve "turndown istiyor" işaretli rezervasyonların odaları; kat görevlisi her oda için "yapıldı" ya da "misafir istemedi"
 * işaretler. Kayıt iş gününe bağlıdır: ertesi akşam liste yeniden boş başlar.
 *
 * Varsayılan: kapalı (`housekeeping.turndown_enabled`); otel açar.
 */
class TurndownService
{
    public const STATUSES = ['done', 'refused'];

    public static function enabled(int $propertyId): bool
    {
        return (bool) GlobalSettings::value($propertyId, 'housekeeping', 'turndown_enabled');
    }

    /** Bu akşamın turndown listesi (oda sırasıyla); `status` boşsa henüz yapılmadı. */
    public function list(int $propertyId, string $businessDate, ?int $floorId = null): Collection
    {
        return DB::table('pms_reservations as r')->join('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->join('pms_room_types as t', 't.id', '=', 'rm.room_type_id')
            ->leftJoin('pms_floors as f', 'f.id', '=', 'rm.floor_id')
            ->leftJoin('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->leftJoin('pms_turndowns as td', fn ($j) => $j->on('td.reservation_id', '=', 'r.id')->where('td.business_date', $businessDate))
            ->leftJoin('pms_users as u', 'u.id', '=', 'td.user_id')
            ->where('r.property_id', $propertyId)->where('r.wants_turndown', true)
            ->tap(fn ($q) => $this->staying($q, $businessDate))
            ->when($floorId, fn ($q) => $q->where('rm.floor_id', $floorId))
            ->orderBy('rm.number')
            ->get(['r.id as reservation_id', 'r.status as reservation_status', 'r.departure_date', 'r.adults', 'r.children', 'rm.id as room_id', 'rm.number',
                'rm.hk_status', 'rm.service_flag', 't.code as type', 'f.name as floor', 'p.display_name as guest',
                'td.status', 'td.marked_at', 'u.username as marked_by']);
    }

    /** "done" / "refused" işaretler; "clear" işareti geri alır. */
    public function mark(int $propertyId, string $businessDate, int $reservationId, string $status, ?int $userId): void
    {
        $res = DB::table('pms_reservations as r')->where('r.property_id', $propertyId)->where('r.id', $reservationId)->where('r.wants_turndown', true)
            ->whereNotNull('r.room_id')->tap(fn ($q) => $this->staying($q, $businessDate))->first(['r.id', 'r.room_id']);
        if (! $res) {
            throw new HousekeepingException(__('pms.turndown.not_on_list'));
        }
        $key = ['reservation_id' => $res->id, 'business_date' => $businessDate];
        if ($status === 'clear') {
            DeletedRows::of('reservation', (int) $res->id, $propertyId, DB::table('pms_turndowns')->where($key));

            return;
        }
        if (! in_array($status, self::STATUSES, true)) {
            throw new HousekeepingException(__('pms.turndown.not_on_list'));
        }
        DB::table('pms_turndowns')->updateOrInsert($key, [
            'property_id' => $propertyId, 'room_id' => $res->room_id, 'status' => $status, 'user_id' => $userId,
            'marked_at' => now(), 'updated_at' => now(), 'created_at' => now(),
        ]);
    }

    /** Bu gece odada kalacak: konaklayan (çıkışı bugünden sonra) ya da bugün gelecek (oda atanmış); günübirlik hariç. */
    private function staying($q, string $businessDate): void
    {
        $q->where('r.is_day_use', false)->where('r.departure_date', '>', $businessDate)
            ->where(fn ($w) => $w->where('r.status', 'in_house')
                ->orWhere(fn ($a) => $a->whereIn('r.status', ['confirmed', 'tentative'])->where('r.arrival_date', $businessDate)));
    }
}
