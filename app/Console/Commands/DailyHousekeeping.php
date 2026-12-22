<?php

namespace App\Console\Commands;

use App\Support\Audit\DeletedRows;
use App\Support\GlobalSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Genel ayarlardaki günlük bakım (Fidelio): eski kayıt günlüklerini siler ("Delete LOG entries after … days"). Otel kararı: misafir profili
 * hiçbir zaman kendiliğinden pasife alınmaz, silinmez. Silinen satırın verisini taşıyan kayıtlar (DeletedRows::except) süresiz kalır. Zamanlayıcı her gece çalıştırır.
 */
class DailyHousekeeping extends Command
{
    protected $signature = 'pms:daily-housekeeping';

    protected $description = 'Eski kayıt günlüklerini siler (Genel ayarlar)';

    public function handle(): int
    {
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            $days = (int) GlobalSettings::value((int) $propertyId, 'night_audit', 'delete_logs_after_days');
            $logs = 0;
            if ($days > 0) {
                $before = now()->subDays($days);
                $logs += DeletedRows::except(DB::table('pms_audit_logs')->where('property_id', $propertyId)->where('created_at', '<', $before))->delete();
                $logs += DB::table('pms_pbx_messages')->whereIn('pbx_interface_id', DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->pluck('id'))
                    ->where('created_at', '<', $before)->delete();
            }
            $this->info("Tesis {$propertyId}: {$logs} günlük kaydı silindi.");
        }

        return self::SUCCESS;
    }
}
