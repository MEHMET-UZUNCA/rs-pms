<?php

namespace App\Domain\Housekeeping\Services;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Support\Audit\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Suite8 "Discrepant Rooms" (EKSIK-20): ön büronun bildiği doluluk (içerideki rezervasyon) ile kat hizmetinin odada gördüğü
 * (HK Status: dolu / boş, isteğe bağlı kişi sayısı) karşılaştırılır. Suite8 / Opera tanımları:
 *  - skip:   ön büroda dolu, kat hizmeti boş gördü (misafir ödemeden gitmiş olabilir; çıkışı unutulmuş oda);
 *  - sleep:  ön büroda boş, kat hizmeti dolu gördü (odada kalan / girişi yapılmamış misafir);
 *  - person: ikisi de dolu, kat hizmetinin saydığı kişi sayısı rezervasyondakinden farklı.
 * Kat hizmeti bildirimi iş gününe bağlıdır (dünkü bildirim bugün uyuşmazlık üretmez). Kontrol notu pms_room_discrepancies'e yazılır (son not);
 * her not ayrıca değişiklik kaydına (pms_audit_logs, tip room_discrepancy) düşer, ekranda geçmiş olarak görünür (QA g).
 */
class RoomDiscrepancyService
{
    public const TYPES = ['skip', 'sleep', 'person'];

    public const REPORTED = ['occupied', 'vacant'];

    /**
     * Kat hizmeti bildirimi. $entries: oda id → ['status' => occupied|vacant|'' (sil), 'persons' => ?int]. Değişen oda sayısı.
     *
     * @param  array<int, array{status?: ?string, persons?: int|string|null}>  $entries
     */
    public function report(int $propertyId, array $entries, ?int $userId): int
    {
        $bd = $this->businessDate($propertyId);

        return DB::transaction(function () use ($propertyId, $entries, $userId, $bd) {
            $count = 0;
            $rooms = DB::table('pms_rooms')->where('property_id', $propertyId)->where('is_pseudo', false)->whereIn('id', array_keys($entries))->lockForUpdate()->get()->keyBy('id');
            foreach ($entries as $roomId => $entry) {
                $room = $rooms[$roomId] ?? throw new HousekeepingException(__('pms.err.room_not_found'));
                $status = (string) ($entry['status'] ?? '');
                $persons = ($entry['persons'] ?? '') === '' || $entry['persons'] === null ? null : (int) $entry['persons'];
                if ($status !== '' && ! in_array($status, self::REPORTED, true)) {
                    throw new HousekeepingException(__('pms.hk2.err_reported'));
                }
                if ($persons !== null && ($persons < 0 || $persons > 20)) {
                    throw new HousekeepingException(__('pms.hk2.err_persons', ['room' => $room->number]));
                }
                if ($status !== 'occupied') {
                    $persons = null;   // boş odada kişi sayısı tutulmaz
                }
                $today = $room->hk_reported_date !== null && substr((string) $room->hk_reported_date, 0, 10) === $bd;
                $old = $today ? $room->hk_reported_status : null;
                $oldPersons = $today && $room->hk_reported_persons !== null ? (int) $room->hk_reported_persons : null;
                if ($old === ($status ?: null) && $oldPersons === $persons) {
                    continue;
                }
                DB::table('pms_rooms')->where('id', $room->id)->update($status === ''
                    ? ['hk_reported_status' => null, 'hk_reported_persons' => null, 'hk_reported_date' => null, 'hk_reported_at' => null, 'hk_reported_by' => null]
                    : ['hk_reported_status' => $status, 'hk_reported_persons' => $persons, 'hk_reported_date' => $bd, 'hk_reported_at' => now(), 'hk_reported_by' => $userId]);
                DB::table('pms_room_status_logs')->insert(['property_id' => $propertyId, 'room_id' => $room->id, 'field' => 'hk_reported',
                    'from_value' => $old ? $old.($oldPersons !== null ? ':'.$oldPersons : '') : null, 'to_value' => $status === '' ? '' : $status.($persons !== null ? ':'.$persons : ''),
                    'source' => 'manual', 'user_id' => $userId, 'created_at' => now()]);
                $count++;
            }

            return $count;
        });
    }

    /** Bütün odalar: ön büro durumu ve kişi sayısı, bugünkü kat hizmeti bildirimi, uyuşmazlık tipi (yoksa null). */
    public function rooms(int $propertyId): Collection
    {
        $bd = $this->businessDate($propertyId);
        $inHouse = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->where('r.property_id', $propertyId)->where('r.status', 'in_house')->whereNotNull('r.room_id')
            ->orderBy('r.id')->get(['r.room_id', 'r.adults', 'r.children', 'p.display_name'])->groupBy('room_id');
        $notes = DB::table('pms_room_discrepancies as d')->leftJoin('pms_users as u', 'u.id', '=', 'd.resolved_by')
            ->where('d.property_id', $propertyId)->where('d.business_date', $bd)->orderBy('d.id')->get(['d.room_id', 'd.type', 'd.note', 'd.resolved_at', 'u.username'])
            ->keyBy(fn ($n) => $n->room_id.':'.$n->type);
        $history = DB::table('pms_audit_logs as a')->leftJoin('pms_users as u', 'u.id', '=', 'a.user_id')
            ->where('a.property_id', $propertyId)->where('a.auditable_type', 'room_discrepancy')->where('a.business_date', $bd)
            ->orderByDesc('a.id')->get(['a.auditable_id', 'a.new_values', 'a.note', 'a.created_at', 'u.username'])
            ->map(function ($h) {
                $h->type = json_decode((string) $h->new_values, true)['type'] ?? null;

                return $h;
            })->groupBy(fn ($h) => $h->auditable_id.':'.$h->type);

        return DB::table('pms_rooms as rm')->join('pms_room_types as rt', 'rt.id', '=', 'rm.room_type_id')->leftJoin('pms_floors as fl', 'fl.id', '=', 'rm.floor_id')
            ->leftJoin('pms_users as u', 'u.id', '=', 'rm.hk_reported_by')
            ->where('rm.property_id', $propertyId)->where('rm.is_active', true)->where('rm.is_pseudo', false)->whereNull('rm.deleted_at')
            ->orderBy('fl.sort')->orderBy('rm.sort')->orderBy('rm.number')
            ->get(['rm.id', 'rm.number', 'rt.code as room_type', 'fl.name as floor', 'fl.id as floor_id', 'rm.fo_status', 'rm.hk_status',
                'rm.hk_reported_status', 'rm.hk_reported_persons', 'rm.hk_reported_date', 'rm.hk_reported_at', 'u.username as reported_by'])
            ->map(function ($r) use ($inHouse, $bd, $notes, $history) {
                $guests = $inHouse[$r->id] ?? collect();
                $r->fo_occupied = $guests->isNotEmpty() || $r->fo_status === 'occupied';
                $r->fo_persons = $guests->isNotEmpty() ? (int) $guests->sum(fn ($g) => (int) $g->adults + (int) $g->children) : null;
                $r->guest = $guests->pluck('display_name')->implode(', ');
                $today = $r->hk_reported_date !== null && substr((string) $r->hk_reported_date, 0, 10) === $bd;
                $r->hk_reported = $today ? $r->hk_reported_status : null;
                $r->hk_persons = $today && $r->hk_reported_persons !== null ? (int) $r->hk_reported_persons : null;
                $r->type = match (true) {
                    $r->hk_reported === null => null,
                    $r->fo_occupied && $r->hk_reported === 'vacant' => 'skip',
                    ! $r->fo_occupied && $r->hk_reported === 'occupied' => 'sleep',
                    $r->fo_occupied && $r->hk_persons !== null && $r->fo_persons !== null && $r->hk_persons !== $r->fo_persons => 'person',
                    default => null,
                };
                $note = $r->type ? ($notes[$r->id.':'.$r->type] ?? null) : null;
                $r->note = $note?->note;
                $r->checked_by = $note?->username;
                $r->checked_at = $note?->resolved_at;
                $r->note_history = $r->type ? ($history[$r->id.':'.$r->type] ?? collect())->values() : collect();

                return $r;
            });
    }

    /** Yalnız uyuşmazlıklar ($type verilirse o tip). */
    public function discrepancies(int $propertyId, ?string $type = null): Collection
    {
        return $this->rooms($propertyId)->filter(fn ($r) => $r->type && (! $type || $r->type === $type))->values();
    }

    /** Uyuşmazlığa kontrol notu (Suite8'de uyuşmazlık incelenir; kim baktı, ne buldu). */
    public function note(int $propertyId, int $roomId, string $note, ?int $userId): void
    {
        $row = $this->rooms($propertyId)->firstWhere('id', $roomId);
        if (! $row || ! $row->type) {
            throw new HousekeepingException(__('pms.hk2.err_no_discrepancy'));
        }
        $bd = $this->businessDate($propertyId);
        $note = mb_substr($note, 0, 500);
        $previous = DB::table('pms_room_discrepancies')->where(['property_id' => $propertyId, 'business_date' => $bd, 'room_id' => $roomId, 'type' => $row->type])->value('note');
        Audit::record('room_discrepancy', $roomId, 'note', $previous !== null ? ['note' => $previous] : null,
            ['type' => $row->type, 'room' => $row->number, 'note' => $note], $note, $propertyId);
        DB::table('pms_room_discrepancies')->updateOrInsert(
            ['property_id' => $propertyId, 'business_date' => $bd, 'room_id' => $roomId, 'type' => $row->type],
            ['fo_status' => $row->fo_occupied ? 'occupied' : 'vacant', 'hk_reported_status' => $row->hk_reported, 'fo_persons' => $row->fo_persons,
                'hk_persons' => $row->hk_persons, 'note' => $note, 'resolved_by' => $userId, 'resolved_at' => now(), 'updated_at' => now(), 'created_at' => now()]);
    }

    private function businessDate(int $propertyId): string
    {
        return Property::query()->findOrFail($propertyId)->current_business_date->toDateString();
    }
}
