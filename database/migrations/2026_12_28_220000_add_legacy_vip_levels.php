<?php

use App\Support\Defaults\VipLevels;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fidelio'da pasif, eski profil ve rezervasyonlarda kullanılan VIP kodları 11 ("VIP 11") ve 13 ("VIP 13") pasif satır olarak eklenir:
 * aktarımda kod bulunur (eksik kod olmaz), yeni seçimde çıkmaz. Yeniden çalıştırılabilir; geri alma yalnız kullanılmayanı siler.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            VipLevels::seedLegacy((int) $propertyId);
        }
    }

    public function down(): void
    {
        foreach (DB::table('pms_vip_levels')->whereIn('code', array_column(VipLevels::LEGACY, 0))->where('is_active', false)->pluck('id') as $id) {
            $used = DB::table('pms_profiles')->where('vip_level_id', $id)->exists() || DB::table('pms_reservations')->where('vip_level_id', $id)->exists();
            if (! $used) {
                DB::table('pms_vip_levels')->where('id', $id)->delete();
            }
        }
    }
};
