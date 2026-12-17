<?php

namespace App\Domain\Housekeeping\Services;

use App\Domain\Housekeeping\Exceptions\HousekeepingException;
use App\Domain\Reservations\Support\ReservationOptions;
use Illuminate\Support\Facades\DB;

/**
 * B5 — Inspected kontrol listesi. Odanın tipine özel etkin şablon, yoksa genel şablon kullanılır. Bütün zorunlu adımlar işaretlenince
 * kontrol geçer ve oda Inspected olur; geçmezse oda olduğu gibi kalır, kontrol kaydı yine yazılır.
 * Rezervasyon seçeneği inspection_checklist = required ise şablonu olan oda, son kat durumu değişikliğinden sonra geçen bir kontrol
 * olmadan toplu "INS" ile Inspected yapılamaz. Varsayılan (Suite8): isteğe bağlı (Suite8 Inspected'ı doğrudan verir).
 */
class InspectionService
{
    /** pms_checklist_templates.key: oda kontrolü (Inspected) listeleri. */
    public const KEY = 'inspection';

    public function __construct(private readonly HousekeepingService $hk) {}

    /** Odanın kontrol şablonu (tipe özel → genel), adımlarıyla; yoksa null. */
    public static function template(int $propertyId, ?int $roomTypeId): ?object
    {
        $template = DB::table('pms_checklist_templates')->where('property_id', $propertyId)->where('key', self::KEY)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('room_type_id')->when($roomTypeId, fn ($q) => $q->orWhere('room_type_id', $roomTypeId)))
            ->orderByRaw('CASE WHEN room_type_id IS NULL THEN 1 ELSE 0 END')->orderBy('sort')->orderBy('id')->first();
        if ($template) {
            $template->steps = DB::table('pms_checklist_steps')->where('checklist_template_id', $template->id)->orderBy('sequence')->orderBy('id')->get();
        }

        return $template;
    }

    /**
     * Kontrolü kaydeder; geçerse oda Inspected olur.
     *
     * @param  list<int>  $checkedStepIds
     * @return array{id: int, passed: bool, missing: list<string>}
     */
    public function record(int $propertyId, int $roomId, array $checkedStepIds, ?string $note, ?int $userId): array
    {
        $room = DB::table('pms_rooms')->where('property_id', $propertyId)->where('id', $roomId)->first() ?? throw new HousekeepingException(__('pms.insp.err_room'));
        $template = self::template($propertyId, $room->room_type_id ? (int) $room->room_type_id : null);
        $checked = array_flip(array_map('intval', $checkedStepIds));
        $results = $template ? $template->steps->map(fn ($s) => ['text' => $s->title, 'required' => (bool) $s->is_blocking, 'ok' => isset($checked[$s->id])])->values()->all() : [];
        $missing = array_values(array_map(fn ($r) => $r['text'], array_filter($results, fn ($r) => $r['required'] && ! $r['ok'])));
        $passed = $missing === [];

        return DB::transaction(function () use ($propertyId, $room, $template, $results, $missing, $passed, $note, $userId) {
            $id = (int) DB::table('pms_room_inspections')->insertGetId([
                'property_id' => $propertyId, 'room_id' => $room->id, 'template_id' => $template?->id,
                'business_date' => substr((string) DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date'), 0, 10),
                'results' => json_encode($results, JSON_UNESCAPED_UNICODE), 'passed' => $passed, 'note' => $note ? mb_substr(trim($note), 0, 500) : null,
                'inspected_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($passed) {
                $code = DB::table('pms_hk_status_codes')->where('property_id', $propertyId)->where('kind', 'status')->where('maps_to', 'inspected')
                    ->where('is_active', true)->orderBy('sort')->value('code') ?? throw new HousekeepingException(__('pms.err.hk_code', ['code' => 'INS']));
                $this->hk->setStatus($propertyId, [(int) $room->id], $code, $userId, true);
            }

            return ['id' => $id, 'passed' => $passed, 'missing' => $missing];
        });
    }

    /** Kontrol listesi zorunluysa: şablonu olup son durum değişikliğinden sonra geçen kontrolü olmayan odaların numaraları. */
    public static function missing(int $propertyId, iterable $rooms): array
    {
        if ((ReservationOptions::get($propertyId)['inspection_checklist'] ?? 'optional') !== 'required') {
            return [];
        }
        $missing = [];
        foreach ($rooms as $room) {
            if (! self::template($propertyId, $room->room_type_id ? (int) $room->room_type_id : null)) {
                continue;
            }
            $passed = DB::table('pms_room_inspections')->where('room_id', $room->id)->where('passed', true)
                ->when($room->hk_status_changed_at, fn ($q, $at) => $q->where('created_at', '>=', $at))->exists();
            if (! $passed) {
                $missing[] = $room->number;
            }
        }

        return $missing;
    }
}
