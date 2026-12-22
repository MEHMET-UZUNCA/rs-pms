<?php

use App\Support\Database\MigrationSteps;
use App\Support\Database\ProisvViews;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio gece promosyonları (PRO_ISV_PROMOTIONS, docs/06 §6.10; inceleme Dev3): promosyon ve kural kodu kesilmez (3 → 20; ayrı
 * promosyonlar aynı kısaltmada birleşmez), gecede aynı promosyonun her kuralı ayrı satırdır (kural gece satırında: hiçbir tutar kaybolmaz).
 * Yeniden çalıştırılabilir: genişletme aynı tanımı yineler, sütun varsa eklenmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        // PROISV view'ları bu tabloları okur: SQLite tabloyu yeniden kurarken view'lı tabloyu yeniden adlandıramaz
        (new ProisvViews)->drop();
        Schema::table('pms_promotions', function (Blueprint $t) {
            $t->string('code', 20)->change();                 // F: PROM_SHORTDESC
            $t->string('rule_code', 20)->nullable()->change(); // F: RULE_SHORTDESC
        });
        MigrationSteps::addColumns('pms_reservation_night_promotions', [
            'rule_code' => fn (Blueprint $t) => $t->string('rule_code', 20)->nullable(),   // F: RULE_SHORTDESC (Fidelio satırı; RS PMS'te null)
            'rule_name' => fn (Blueprint $t) => $t->string('rule_name', 100)->nullable(),  // F: RULE_LONGDESC
            'rule_type' => fn (Blueprint $t) => $t->string('rule_type', 20)->nullable(),   // F: RULE_TYPE (aynen; eşleme doğrulanacak)
        ]);
        (new ProisvViews)->create();
    }

    public function down(): void
    {
        (new ProisvViews)->drop();
        MigrationSteps::dropColumns('pms_reservation_night_promotions', ['rule_code', 'rule_name', 'rule_type']);
        (new ProisvViews)->create();
        // Kod daraltılmaz: 3'ten uzun Fidelio kodları kesilirdi
    }
};
