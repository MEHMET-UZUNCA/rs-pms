<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * KKTC ülke satırı: Fidelio uyruk / ülke kodu KK (ISO'da yok; Kıbrıs CY değildir). code KK, fidelio_code KK, iso3 boş.
 * Yeniden çalıştırılabilir: satır varsa yalnız boş fidelio_code doldurulur. Geri alma yalnız kullanılmayan satırı siler.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pms_countries')) {
            return;
        }
        if (! DB::table('pms_countries')->where('code', 'KK')->exists()) {
            DB::table('pms_countries')->insert(['code' => 'KK', 'iso3' => null, 'fidelio_code' => 'KK', 'name_tr' => 'Kuzey Kıbrıs Türk Cumhuriyeti',
                'name_en' => 'Turkish Republic of Northern Cyprus', 'nationality_tr' => 'KKTC', 'phone_prefix' => '+90', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('pms_countries')->where('code', 'KK')->whereNull('fidelio_code')->update(['fidelio_code' => 'KK']);
    }

    public function down(): void
    {
        $used = DB::table('pms_profiles')->where('nationality_code', 'KK')->exists()
            || DB::table('pms_profile_addresses')->where('country_code', 'KK')->exists()
            || DB::table('pms_properties')->where('country_code', 'KK')->exists();
        if (! $used) {
            DB::table('pms_countries')->where('code', 'KK')->delete();
        }
    }
};
