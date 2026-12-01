<?php

namespace App\Console\Commands;

use App\Support\GlobalSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Genel ayarlardaki günlük bakım (Fidelio): eski kayıt günlüklerini sil ("Delete LOG entries after … days") ve uzun süredir gelmeyen misafiri
 * pasif yap ("Set Guest to Inactive after … days"; geleceği / içeride rezervasyonu olan hariç). Zamanlayıcı her gece çalıştırır.
 */
class DailyHousekeeping extends Command
{
    protected $signature = 'pms:daily-housekeeping';

    protected $description = 'Eski günlükleri siler, uzun süredir gelmeyen misafir profillerini pasif yapar (Genel ayarlar)';

    public function handle(): int
    {
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            $days = (int) GlobalSettings::value((int) $propertyId, 'night_audit', 'delete_logs_after_days');
            $logs = 0;
            if ($days > 0) {
                $before = now()->subDays($days);
                $logs += DB::table('pms_audit_logs')->where('property_id', $propertyId)->where('created_at', '<', $before)->delete();
                $logs += DB::table('pms_pbx_messages')->whereIn('pbx_interface_id', DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->pluck('id'))
                    ->where('created_at', '<', $before)->delete();
            }
            $inactive = 0;
            $after = (int) GlobalSettings::value((int) $propertyId, 'profile', 'inactive_after_days');
            if ($after > 0) {
                $cut = now()->subDays($after)->toDateString();
                $ids = DB::table('pms_profiles as p')->where('p.property_id', $propertyId)->where('p.type', 'individual')->where('p.status', 'active')
                    ->whereNull('p.merged_into_id')->where('p.created_at', '<', $cut)
                    ->whereNotExists(fn ($q) => $q->from('pms_reservations as r')->whereColumn('r.profile_id', 'p.id')
                        ->where(fn ($w) => $w->whereIn('r.status', ['in_house', 'confirmed', 'tentative'])->orWhere('r.departure_date', '>=', $cut)))
                    ->pluck('p.id');
                foreach ($ids->chunk(500) as $chunk) {
                    $inactive += DB::table('pms_profiles')->whereIn('id', $chunk)->update(['status' => 'inactive', 'updated_at' => now()]);
                }
            }
            $this->info("Tesis {$propertyId}: {$logs} günlük kaydı silindi, {$inactive} profil pasif.");
        }

        return self::SUCCESS;
    }
}
