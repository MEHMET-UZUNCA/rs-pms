<?php

use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Services\BlockService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * HATA-109: blok kesinleştiğinde (tentative → definite) önceden alınmış kesin olmayan üyeler kesin olmuyordu ve müsaitlikten kesin
 * olarak düşülmüyordu. Kesin blokların kesin olmayan üyeleri kesinleştirilir (durum geçmişine "migration" kaynağıyla), blok
 * aralığının envanteri yeniden hesaplanır. Etkilenen blok yoksa iş yapmaz. Geri alınmaz (down boş).
 */
return new class extends Migration
{
    public function up(): void
    {
        $blocks = Block::query()->where('status', 'definite')
            ->whereExists(fn ($q) => $q->from('pms_reservations as r')->whereColumn('r.block_id', 'pms_blocks.id')->where('r.status', 'tentative'))->get();
        foreach ($blocks as $block) {
            $n = BlockService::confirmMembers($block, null, 'migration');
            app(AvailabilityService::class)->rebuild((int) $block->property_id, CarbonImmutable::parse($block->start_date), CarbonImmutable::parse($block->end_date));
            Log::info('HATA-109: kesin bloğun üyeleri kesinleştirildi', ['block' => $block->code, 'members' => $n]);
        }
    }

    public function down(): void {}
};
