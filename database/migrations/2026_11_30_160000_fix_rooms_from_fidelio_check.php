<?php

use App\Domain\Rates\Services\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fidelio oda listesiyle karşılaştırma düzeltmeleri: 1308 YMT → YMF (Fidelio'da YMF; YMT 20, YMF 35 oda olur);
 * 2404 / 2405 açıklamaları yer değiştirmişti — 2404 French, 2405 Twin (yatak özellikleri buna göre). Müsaitlik bir yıl yeniden hesaplanır.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('pms_properties')->get(['id', 'current_business_date']) as $p) {
            $type = fn (string $code) => DB::table('pms_room_types')->where('property_id', $p->id)->where('code', $code)->value('id');
            $room = fn (string $no) => DB::table('pms_rooms')->where('property_id', $p->id)->where('number', $no)->first();
            $feature = fn (string $code) => DB::table('pms_room_features')->where('property_id', $p->id)->where('code', $code)->value('id');
            [$ymt, $ymf] = [$type('YMT'), $type('YMF')];
            $r1308 = $room('1308');
            if (! $r1308 || ! $ymt || ! $ymf) {
                continue;
            }
            if ((int) $r1308->room_type_id === (int) $ymt) {
                DB::table('pms_rooms')->where('id', $r1308->id)->update(['room_type_id' => $ymf, 'updated_at' => now()]);
            }
            foreach (['2404' => ['Superior,Deniz,Frc,NonSmk,30m²', 'FB', 'TB'], '2405' => ['Superior,Deniz,Twin,Nosmk,30m²', 'TB', 'FB']] as $no => [$desc, $add, $remove]) {
                $r = $room($no);
                if (! $r) {
                    continue;
                }
                DB::table('pms_rooms')->where('id', $r->id)->update(['description' => $desc, 'updated_at' => now()]);
                if ($id = $feature($remove)) {
                    DB::table('pms_room_feature_room')->where('room_id', $r->id)->where('room_feature_id', $id)->delete();
                }
                if ($id = $feature($add)) {
                    DB::table('pms_room_feature_room')->insertOrIgnore(['room_id' => $r->id, 'room_feature_id' => $id]);
                }
            }
            $from = CarbonImmutable::parse($p->current_business_date ?? now());
            foreach ([$ymt, $ymf] as $typeId) {
                app(AvailabilityService::class)->rebuild((int) $p->id, $from, $from->addDays(365), (int) $typeId);
            }
        }
    }

    public function down(): void {}
};
