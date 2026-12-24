<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Reservations\Models\Block;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Blok kartı → "Fidelio grubundan bağla": Fidelio aktarımı blok açmaz, üyeyi bağlamaz (docs/28 §28.2 4b). Bloğun tarihleri içindeki,
 * henüz bloğa bağlanmamış Fidelio rezervasyonları ham kayıttaki grup adına (GROUPNAME) göre listelenir; bağlamayı kullanıcı seçer
 * (otomatik bağlama yok). Yalnız RS PMS'te okunur, Fidelio'ya sorgu yok.
 */
final class FidelioGroupMembers
{
    /** @return Collection<int, object> bağlanabilecek rezervasyonlar, her biri `group_name` ile (grubu olmayan yok) */
    public static function unlinked(Block $block): Collection
    {
        $rows = DB::table('pms_reservations as r')->join('pms_profiles as g', 'g.id', '=', 'r.profile_id')->leftJoin('pms_room_types as t', 't.id', '=', 'r.room_type_id')
            ->where('r.property_id', $block->property_id)->where('r.legacy_system', FidelioImporter::SYSTEM)->whereNotNull('r.legacy_id')->whereNull('r.block_id')
            ->where('r.is_day_use', false)->whereIn('r.status', BlockService::ATTACHABLE)
            ->where('r.arrival_date', '>=', $block->start_date->toDateString())->where('r.departure_date', '<=', $block->end_date->toDateString())
            ->orderBy('r.arrival_date')->orderBy('r.id')
            ->get(['r.id', 'r.legacy_id', 'r.confirmation_number', 'r.status', 'r.arrival_date', 'r.departure_date', 'r.adults', 'r.children', 'g.display_name', 't.code as room_type']);
        $base = fn ($r) => (string) preg_replace('/-\d+$/', '', (string) $r->legacy_id);   // çok odalı: ham kayıt ana numarada
        $groups = [];
        foreach ($rows->map($base)->unique()->chunk(500) as $ids) {
            $groups += DB::table(LegacyRawRecords::TABLE)->where('property_id', $block->property_id)->where('legacy_system', FidelioImporter::SYSTEM)
                ->where('entity', 'reservations')->whereIn('legacy_id', $ids->values()->all())->whereNotNull('group_name')->pluck('group_name', 'legacy_id')->all();
        }

        return $rows->filter(fn ($r) => isset($groups[$base($r)]))->each(fn ($r) => $r->group_name = (string) $groups[$base($r)])->values();
    }
}
