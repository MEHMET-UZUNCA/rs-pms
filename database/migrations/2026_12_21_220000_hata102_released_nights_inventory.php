<?php

use App\Domain\Rates\Services\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * HATA-102: kısaltma / erken çıkışta geri alınan ön faturalı geceler (iptal edilmemiş rezervasyonun "cancelled" gecesi) satılmış sayılıyor
 * ve odayı bloke ediyordu. Bu gecelerin odası boşaltılır, etkilenen günlerin envanteri yeniden hesaplanır. Etkilenen satır yoksa iş yapmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('n.status', 'cancelled')->whereNotIn('r.status', ['cancelled', 'no_show'])
            ->groupBy('n.property_id')->selectRaw('n.property_id, MIN(n.stay_date) AS f, MAX(n.stay_date) AS t, COUNT(*) AS c')->get();
        foreach ($rows as $row) {
            DB::table('pms_reservation_nights')->where('property_id', $row->property_id)->where('status', 'cancelled')->whereNotNull('room_id')
                ->whereIn('reservation_id', DB::table('pms_reservations')->whereNotIn('status', ['cancelled', 'no_show'])->select('id'))
                ->update(['room_id' => null]);
            app(AvailabilityService::class)->rebuild((int) $row->property_id, CarbonImmutable::parse($row->f), CarbonImmutable::parse($row->t));
            Log::info('HATA-102: geri alınan gecelerin envanteri yeniden hesaplandı', ['property' => $row->property_id, 'nights' => $row->c, 'from' => $row->f, 'to' => $row->t]);
        }
    }

    public function down(): void {}
};
