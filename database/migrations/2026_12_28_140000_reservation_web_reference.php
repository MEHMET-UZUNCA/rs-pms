<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Web sitesinin rezervasyon numarası tesiste tekildir: aynı anda gelen iki tekrar istek iki rezervasyon açamaz. external_reference tekil
 * yapılamaz (eski PMS'ten gelen CRS numaraları yinelenebilir); web'inki ayrı sütunda durur. Eski yinelenenlerden yalnız biri (önce kapanmamış
 * olan, sonra ilk açılan) numarayı alır, diğerleri olduğu gibi kalır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->string('web_reference', 100)->nullable()->after('external_reference'));
        DB::table('pms_reservations')->where('external_reference', 'like', 'WEB:%')
            ->orderByRaw("CASE WHEN status IN ('cancelled', 'no_show') THEN 1 ELSE 0 END")->orderBy('id')->get(['id', 'property_id', 'external_reference'])
            // MariaDB'de tekil anahtar büyük / küçük harfe duyarsızdır
            ->unique(fn ($r) => $r->property_id.'|'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii(rtrim((string) $r->external_reference))))
            ->each(fn ($r) => DB::table('pms_reservations')->where('id', $r->id)->update(['web_reference' => $r->external_reference]));
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->unique(['property_id', 'web_reference'], 'pms_reservations_web_reference_unique'));
    }

    public function down(): void
    {
        // property_id yabancı anahtarı bu dizini kullanıyor olabilir (1553): önce yerine geçecek dizin bırakılır
        $other = collect(Schema::getIndexes('pms_reservations'))->contains(fn ($i) => $i['columns'][0] === 'property_id' && $i['name'] !== 'pms_reservations_web_reference_unique');
        if (! $other) {
            Schema::table('pms_reservations', fn (Blueprint $t) => $t->index('property_id', 'pms_reservations_property_id_index'));
        }
        Schema::table('pms_reservations', function (Blueprint $t) {
            $t->dropUnique('pms_reservations_web_reference_unique');
        });
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->dropColumn('web_reference'));
    }
};
