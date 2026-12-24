<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * HATA-159: paket elemanının para birimi (Suite8 Packages → Currency) ve ek paketin elle tutarının para birimi. Var olan kayıtlar boş kalır:
 * anlamları değişmez (tutar gecenin / fiyat kodunun dövizinde); Ayarlar → Paketler bunları listeler, otel para birimini seçer. Boş geçilebilir,
 * dizinsiz sütunlar: MariaDB tabloyu yeniden kurmadan ekler, süren aktarımı bekletmez. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pms_package_elements', 'pms_reservation_packages'] as $table) {
            MigrationSteps::addColumns($table, ['currency_code' => fn (Blueprint $t) => $t->string('currency_code', 3)->nullable()]);
        }
    }

    public function down(): void
    {
        foreach (['pms_package_elements', 'pms_reservation_packages'] as $table) {
            MigrationSteps::dropColumns($table, ['currency_code']);
        }
    }
};
