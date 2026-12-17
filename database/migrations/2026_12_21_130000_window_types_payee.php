<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SORU-19 / 6: folyo pencere tipleri (Suite8 Billing Window Types). Tipin varsayılan pencere numarası ve ödeyeni (misafir, şirket, acente)
 * vardır; pencere açılınca tipi ve ödeyeni buradan gelir. Varsayılanlar (Suite8): 1 misafir, 2 şirket, 3 ekstra (misafir), 4 acente.
 */
return new class extends Migration
{
    public const DEFAULTS = [['GST', 'Misafir', 1, 'guest'], ['CMP', 'Şirket', 2, 'company'], ['EXT', 'Ekstra', 3, 'guest'], ['AGT', 'Acente', 4, 'travel_agent']];

    public function up(): void
    {
        Schema::table('pms_window_types', function (Blueprint $table) {
            $table->unsignedTinyInteger('window')->nullable()->after('name');   // varsayılan pencere numarası (1–8)
            $table->string('payee', 20)->default('guest')->after('window');     // guest / company / travel_agent
        });
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            foreach (self::DEFAULTS as [$code, $name, $window, $payee]) {
                if (! DB::table('pms_window_types')->where('property_id', $propertyId)->where(fn ($q) => $q->where('code', $code)->orWhere('window', $window))->exists()) {
                    DB::table('pms_window_types')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => $name, 'window' => $window, 'payee' => $payee,
                        'created_at' => now(), 'updated_at' => now()]);
                }
            }
            // Açık rezervasyon pencerelerine tipi bağlanır (ödeyene dokunulmaz)
            foreach (DB::table('pms_window_types')->where('property_id', $propertyId)->whereNotNull('window')->get(['id', 'window']) as $type) {
                DB::table('pms_folios')->where('property_id', $propertyId)->whereNotNull('reservation_id')->where('window', $type->window)
                    ->whereNull('window_type_id')->update(['window_type_id' => $type->id]);
            }
        }
    }

    public function down(): void
    {
        $codes = array_column(self::DEFAULTS, 0);
        $ids = DB::table('pms_window_types')->whereIn('code', $codes)->whereNotNull('window')->pluck('id');   // önceden var olan tiplerde pencere boştu
        DB::table('pms_folios')->whereIn('window_type_id', $ids)->update(['window_type_id' => null]);
        DB::table('pms_window_types')->whereIn('id', $ids)->delete();
        Schema::table('pms_window_types', function (Blueprint $table) {
            $table->dropColumn(['window', 'payee']);
        });
    }
};
