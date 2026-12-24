<?php

namespace App\Domain\Housekeeping\Services;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Inventory\Support\RoomLock;
use App\Domain\Rates\Services\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Kat hizmetleri: oda temizlik durumu (Fidelio kodlarıyla), işaretler (DND, Sleep Out …), arızalı (OOO) / hizmet dışı (OOS) dönemler.
 * Her değişiklik pms_room_status_logs'a yazılır. OOO, o dönemde odası atanmış rezervasyon ya da içerideki misafir varken girilemez.
 */
class HousekeepingService
{
    public function __construct(private readonly AvailabilityService $availability, private readonly RoomServiceFlagService $serviceFlags) {}

    /**
     * Kat durumu ya da işaret. Fidelio işaret kodu DND, oda servis işaretine (MUR / DND, RoomServiceFlagService) yazılır.
     * Clean / Inspected verilince MUR kapanır (oda zaten temiz görünse de: kat görevlisi odayı yaptı).
     *
     * @param  array<int>  $roomIds
     * @param  bool  $checklistDone  B5: kontrol listesinden geçerek (InspectionService)
     * @param  string  $source  oda durumu günlüğündeki kaynak
     */
    public function setStatus(int $propertyId, array $roomIds, string $code, ?int $userId, bool $checklistDone = false, string $source = 'manual'): int
    {
        $status = DB::table('pms_hk_status_codes')->where('property_id', $propertyId)->where('code', $code)->where('is_active', true)->first()
            ?? throw new HousekeepingException(__('pms.err.hk_code', ['code' => $code]));
        if ($status->kind === 'flag' && strtoupper($status->code) === 'DND') {
            return DB::transaction(fn () => collect($roomIds)->filter(fn ($id) => $this->serviceFlags->set($propertyId, (int) $id, 'dnd', true, ['user_id' => $userId]))->count());
        }

        return DB::transaction(function () use ($propertyId, $roomIds, $status, $userId, $checklistDone, $source) {
            $count = 0;
            $rooms = DB::table('pms_rooms')->where('property_id', $propertyId)->whereIn('id', $roomIds)->orderBy('id')->lockForUpdate()->get();
            if ($status->kind !== 'flag' && $status->maps_to === 'inspected' && ! $checklistDone) {
                // B5: kontrol listesi zorunluysa Inspected yalnız geçen kontrolle (Kat Hizmetleri → Kontrol)
                $missing = InspectionService::missing($propertyId, $rooms->where('hk_status', '!=', 'inspected'));
                if ($missing) {
                    throw new HousekeepingException(__('pms.insp.required', ['rooms' => implode(', ', $missing)]));
                }
            }
            foreach ($rooms as $room) {
                [$field, $value] = $status->kind === 'flag' ? ['hk_flag', $status->code] : ['hk_status', $status->maps_to];
                if ($field === 'hk_status' && in_array($value, ['clean', 'inspected'], true)) {
                    $cleared = $this->serviceFlags->clear($propertyId, (int) $room->id, $value, $userId, 'mur');
                    $count += $room->{$field} === $value ? $cleared : 0;   // durum aynı kaldıysa da MUR kapandı: değişiklik sayılır
                }
                if ($room->{$field} === $value) {
                    continue;
                }
                DB::table('pms_rooms')->where('id', $room->id)->update([$field => $value, 'hk_status_changed_at' => now(), 'updated_at' => now()]);
                $this->log($propertyId, $room->id, $field, $room->{$field}, $value, $userId, $source);
                $count++;
            }

            return $count;
        });
    }

    /**
     * İşaretleri kaldır: kat işareti ve ($withService) oda servis işareti (MUR / DND).
     *
     * @param  array<int>  $roomIds
     */
    public function clearFlag(int $propertyId, array $roomIds, ?int $userId, bool $withService = false): int
    {
        $count = 0;
        if ($withService) {
            foreach (DB::table('pms_rooms')->where('property_id', $propertyId)->whereIn('id', $roomIds)->whereNotNull('service_flag')->get(['id', 'service_flag']) as $room) {
                $count += (int) $this->serviceFlags->set($propertyId, (int) $room->id, $room->service_flag, false, ['user_id' => $userId]);
            }
        }
        foreach (DB::table('pms_rooms')->where('property_id', $propertyId)->whereIn('id', $roomIds)->whereNotNull('hk_flag')->get() as $room) {
            DB::table('pms_rooms')->where('id', $room->id)->update(['hk_flag' => null, 'updated_at' => now()]);
            $this->log($propertyId, $room->id, 'hk_flag', $room->hk_flag, '', $userId);
            $count++;
        }

        return $count;
    }

    public const RETURN_HK_STATUSES = ['dirty', 'clean', 'inspected', 'pickup'];

    /**
     * OOO / OOS: [from, to) dönemi. OOO müsaitlikten düşer; içerideki misafirli ya da o dönemde odası atanmış rezervasyonlu odaya girilmez.
     * $returnHkStatus: kayıt kaldırılınca odanın alacağı HK durumu (Suite8 "Return status"; Varsayılan (Suite8): Dirty, kayıtta değiştirilebilir).
     */
    public function putOutOfOrder(int $propertyId, int $roomId, string $type, string $from, string $to, int $reasonCodeId, ?string $note, ?int $userId, ?string $returnHkStatus = 'dirty'): int
    {
        if ($returnHkStatus !== null && ! in_array($returnHkStatus, self::RETURN_HK_STATUSES, true)) {
            throw new HousekeepingException(__('pms.err.outage_type'));
        }
        $type = strtolower($type);   // kayıtta tek biçim: ooo / oos (müsaitlik ve raporlar bunu arar — HATA-17)
        if (! in_array($type, ['ooo', 'oos'], true)) {
            throw new HousekeepingException(__('pms.err.outage_type'));
        }
        [$f, $t] = [CarbonImmutable::parse($from), CarbonImmutable::parse($to)];
        if ($t->lte($f)) {
            throw new HousekeepingException(__('pms.err.end_after_start'));
        }

        return DB::transaction(function () use ($propertyId, $roomId, $type, $f, $t, $reasonCodeId, $note, $userId, $returnHkStatus) {
            $room = DB::table('pms_rooms')->where('property_id', $propertyId)->where('id', $roomId)->lockForUpdate()->first()
                ?? throw new HousekeepingException(__('pms.err.room_not_found'));
            if ($type === 'ooo') {
                $today = Property::query()->findOrFail($propertyId)->current_business_date;
                $clash = DB::table('pms_reservations')->where('room_id', $roomId)->whereIn('status', ['confirmed', 'tentative', 'in_house'])
                    ->where('arrival_date', '<', $t->toDateString())
                    // Çıkış günü boştur; ama çıkışı yapılmamış misafir (çıkışı bugün / geçmiş) bugün, günübirlik misafir giriş günü odadadır
                    ->where(fn ($q) => $q->where('departure_date', '>', $f->toDateString())
                        ->orWhere(fn ($w) => $w->where('is_day_use', true)->where('arrival_date', '>=', $f->toDateString()))
                        ->when($f->lte($today) && $t->gt($today), fn ($w) => $w->orWhere('status', 'in_house')))
                    ->value('confirmation_number');
                if ($clash) {
                    throw new HousekeepingException(__('pms.err.outage_reserved', ['room' => $room->number, 'no' => $clash]));
                }
            }
            $overlap = DB::table('pms_room_outages')->where('room_id', $roomId)->whereNull('released_at')
                ->where('date_from', '<', $t->toDateString())->where('date_to', '>', $f->toDateString())->exists();
            if ($overlap) {
                throw new HousekeepingException(__('pms.err.outage_exists', ['room' => $room->number]));
            }
            $id = DB::table('pms_room_outages')->insertGetId([
                'property_id' => $propertyId, 'room_id' => $roomId, 'type' => $type, 'date_from' => $f->toDateString(), 'date_to' => $t->toDateString(),
                'reason_code_id' => $reasonCodeId, 'note' => $note, 'return_hk_status' => $returnHkStatus, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->syncServiceStatus($propertyId, $roomId, $userId);
            $this->availability->rebuild($propertyId, $f, $t->subDay(), (int) $room->room_type_id);

            return $id;
        });
    }

    public function release(int $propertyId, int $outageId, ?int $userId): void
    {
        DB::transaction(function () use ($propertyId, $outageId, $userId) {
            $outage = DB::table('pms_room_outages')->where('property_id', $propertyId)->where('id', $outageId)->whereNull('released_at')->first()
                ?? throw new HousekeepingException(__('pms.err.outage_not_found'));
            RoomLock::rooms([$outage->room_id]);   // kayıt açma ile aynı sıra: oda → arıza kaydı
            if (! DB::table('pms_room_outages')->where('id', $outageId)->whereNull('released_at')->update(['released_at' => now(), 'released_by' => $userId, 'updated_at' => now()])) {
                throw new HousekeepingException(__('pms.err.outage_not_found'));   // arada başkası kaldırdı
            }
            $room = DB::table('pms_rooms')->find($outage->room_id);
            // Dönüş durumu yalnız başlamış arızada: henüz başlamamış dönem kaldırılınca oda hiç kapanmamıştır, kat durumu değişmez
            $started = substr((string) $outage->date_from, 0, 10) <= Property::query()->findOrFail($propertyId)->current_business_date->toDateString();
            if ($started && $outage->return_hk_status && $room->hk_status !== $outage->return_hk_status) {
                DB::table('pms_rooms')->where('id', $room->id)->update(['hk_status' => $outage->return_hk_status, 'hk_status_changed_at' => now(), 'updated_at' => now()]);
                $this->log($propertyId, $room->id, 'hk_status', $room->hk_status, $outage->return_hk_status, $userId);
            }
            $this->syncServiceStatus($propertyId, (int) $outage->room_id, $userId);
            $this->availability->rebuild($propertyId, CarbonImmutable::parse($outage->date_from), CarbonImmutable::parse($outage->date_to)->subDay(), (int) $room->room_type_id);
        });
    }

    /**
     * HATA-104: süresi kendiliğinden biten OOO / OOS (bitiş = yeni iş günü ya da öncesi, kaldırılmamış): kayıt kapanır (released_at, kaldıran
     * boş = sistem) ve oda kayıttaki dönüş durumunu alır — elle kaldırmayla aynı. Gece kapanışı iş gününü ilerletince çağrılır; tekrarında
     * kapanmış kayıt yeniden işlenmez.
     *
     * @return int kapanan kayıt sayısı
     */
    public function expireOutages(int $propertyId, string $today, ?int $userId = null, string $source = 'manual'): int
    {
        $count = 0;
        foreach (DB::table('pms_room_outages')->where('property_id', $propertyId)->whereNull('released_at')->where('date_to', '<=', $today)->orderBy('date_to')->get() as $outage) {
            DB::transaction(function () use ($propertyId, $outage, $userId, $source, &$count) {
                RoomLock::rooms([$outage->room_id]);
                $done = DB::table('pms_room_outages')->where('id', $outage->id)->whereNull('released_at')->update(['released_at' => now(), 'updated_at' => now()]);
                if (! $done) {
                    return;
                }
                $count++;
                $room = DB::table('pms_rooms')->find($outage->room_id);
                if ($room && $outage->return_hk_status && $room->hk_status !== $outage->return_hk_status) {
                    DB::table('pms_rooms')->where('id', $room->id)->update(['hk_status' => $outage->return_hk_status, 'hk_status_changed_at' => now(), 'updated_at' => now()]);
                    $this->log($propertyId, $room->id, 'hk_status', $room->hk_status, $outage->return_hk_status, $userId, $source);
                }
            });
        }

        return $count;
    }

    /** Odanın bugünkü hizmet durumu açık OOO/OOS kaydına göre. */
    public function syncServiceStatus(int $propertyId, int $roomId, ?int $userId = null, string $source = 'manual'): void
    {
        $today = Property::query()->findOrFail($propertyId)->current_business_date->toDateString();
        $type = DB::table('pms_room_outages')->where('room_id', $roomId)->whereNull('released_at')
            ->where('date_from', '<=', $today)->where('date_to', '>', $today)->value('type');
        $status = match (strtolower((string) $type)) {
            'ooo' => 'out_of_order', 'oos' => 'out_of_service', default => 'in_service'
        };
        $room = DB::table('pms_rooms')->find($roomId);
        if ($room->service_status !== $status) {
            DB::table('pms_rooms')->where('id', $roomId)->update(['service_status' => $status, 'updated_at' => now()]);
            $this->log($propertyId, $roomId, 'service_status', $room->service_status, $status, $userId, $source);
        }
    }

    /** Düşük a: gece kapanışının değişiklikleri kaynak night_audit (manual değil), kullanıcı kapanışı çalıştıran (zamanlanmışta boş). */
    private function log(int $propertyId, int $roomId, string $field, ?string $from, string $to, ?int $userId, string $source = 'manual'): void
    {
        DB::table('pms_room_status_logs')->insert(['property_id' => $propertyId, 'room_id' => $roomId, 'field' => $field, 'from_value' => $from,
            'to_value' => $to, 'source' => $source, 'user_id' => $userId, 'created_at' => now()]);
    }
}
