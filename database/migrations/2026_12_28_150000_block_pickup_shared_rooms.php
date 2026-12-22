<?php

use App\Domain\Reservations\Services\BlockService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Odayı paylaşan blok üyeleri tek oda sayılır: paylaşımlı üyesi olan blokların "alınan" sayısı yenilenir (yalnız azalır; müsaitliği gece kapanışı yeniler). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('pms_reservations')->whereNotNull('block_id')->whereNotNull('share_group_id')->distinct()->pluck('block_id') as $blockId) {
            BlockService::recount((int) $blockId);
        }
    }

    public function down(): void {}
};
