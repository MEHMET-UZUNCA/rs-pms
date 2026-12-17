<?php

namespace App\Domain\Housekeeping\Services;

use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Oda servis işareti — Suite8 / oda otomasyonu "Make Up Room" (MUR) ve "Do Not Disturb" (DND). Kat durumundan (Clean / Dirty /
 * Inspected, OOO / OOS) bağımsızdır; odada en çok bir işaret olur: DND açılınca MUR kapanır, MUR açılınca DND kapanır (oda otomasyon
 * panellerindeki gibi son basılan geçerli). Aynı isteğin tekrarı bir şey değiştirmez (idempotent; API ve KNX tekrar gönderebilir).
 *
 * Kendiliğinden kapanır: kat hizmeti odayı Clean / Inspected yapınca MUR; check-out ve oda değişiminde (eski oda) ikisi de.
 * Her açma / kapama pms_room_service_flag_logs'a (kaynak: user / api / interface / system, istemci adı) ve değişiklik kaydına yazılır.
 */
class RoomServiceFlagService
{
    public const FLAGS = ['mur', 'dnd'];

    public const SOURCES = ['user', 'api', 'interface', 'system'];

    /**
     * İşareti aç / kapat. Değişiklik olduysa true.
     *
     * @param  array{user_id?: ?int, source?: string, source_name?: ?string, api_client_id?: ?int}  $by
     */
    public function set(int $propertyId, int $roomId, string $flag, bool $on, array $by = []): bool
    {
        $flag = strtolower($flag);
        if (! in_array($flag, self::FLAGS, true)) {
            throw new HousekeepingException(__('pms.hk2.err_flag'));
        }
        $by += ['user_id' => null, 'source' => 'user', 'source_name' => null, 'api_client_id' => null];

        return DB::transaction(function () use ($propertyId, $roomId, $flag, $on, $by) {
            $room = DB::table('pms_rooms')->where('property_id', $propertyId)->where('id', $roomId)->where('is_pseudo', false)->whereNull('deleted_at')
                ->lockForUpdate()->first() ?? throw new HousekeepingException(__('pms.err.room_not_found'));
            $current = $room->service_flag;
            if ($on ? $current === $flag : $current !== $flag) {
                return false;   // zaten böyle
            }
            if ($on) {
                if ($current) {   // MUR ↔ DND birbirini dışlar
                    $this->log($room, $current, 'off', 'replaced', $by);
                }
                $this->write($room, $flag, $by);
                $this->log($room, $flag, 'on', 'manual', $by);
            } else {
                $this->write($room, null, $by);
                $this->log($room, $flag, 'off', 'manual', $by);
            }
            $this->audit($room, $current, $on ? $flag : null, $by);

            return true;
        });
    }

    /**
     * Kendiliğinden kapatma (temizlendi / kontrol edildi, check-out, oda değişimi). $only verilirse yalnız o işaret kapanır.
     * Kapanan işaret sayısı (0 / 1).
     */
    public function clear(int $propertyId, int $roomId, string $reason, ?int $userId = null, ?string $only = null): int
    {
        $room = DB::table('pms_rooms')->where('property_id', $propertyId)->where('id', $roomId)->first();
        if (! $room || ! $room->service_flag || ($only && $room->service_flag !== $only)) {
            return 0;
        }
        $by = ['user_id' => $userId, 'source' => 'system', 'source_name' => null, 'api_client_id' => null];
        $changed = DB::table('pms_rooms')->where('id', $room->id)->where('service_flag', $room->service_flag)
            ->update(['service_flag' => null, 'service_flag_at' => now(), 'service_flag_by' => $userId, 'service_flag_source' => 'system', 'service_flag_source_name' => null]);
        if ($changed) {
            $this->log($room, $room->service_flag, 'off', $reason, $by);
            $this->audit($room, $room->service_flag, null, $by, $reason);
        }

        return $changed;
    }

    /** @param array<string, mixed> $by */
    private function write(object $room, ?string $flag, array $by): void
    {
        DB::table('pms_rooms')->where('id', $room->id)->update([
            'service_flag' => $flag, 'service_flag_at' => now(), 'service_flag_by' => $by['user_id'],
            'service_flag_source' => $by['source'], 'service_flag_source_name' => $by['source_name'] ? mb_substr((string) $by['source_name'], 0, 100) : null,
        ]);
    }

    /** @param array<string, mixed> $by */
    private function log(object $room, string $flag, string $state, string $reason, array $by): void
    {
        DB::table('pms_room_service_flag_logs')->insert([
            'property_id' => $room->property_id, 'room_id' => $room->id, 'flag' => $flag, 'state' => $state, 'reason' => $reason,
            'source' => $by['source'], 'source_name' => $by['source_name'] ? mb_substr((string) $by['source_name'], 0, 100) : null,
            'user_id' => $by['user_id'], 'api_client_id' => $by['api_client_id'],
            'business_date' => DB::table('pms_properties')->where('id', $room->property_id)->value('current_business_date'), 'created_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $by */
    private function audit(object $room, ?string $old, ?string $new, array $by, ?string $reason = null): void
    {
        $note = 'room '.$room->number.($by['source_name'] ? ' · '.$by['source_name'] : '').($reason ? ' · '.$reason : '');
        Audit::record('room', (int) $room->id, 'service_flag', ['service_flag' => $old], ['service_flag' => $new], $note, (int) $room->property_id,
            $by['source'] === 'user' ? null : $by['source']);
    }
}
