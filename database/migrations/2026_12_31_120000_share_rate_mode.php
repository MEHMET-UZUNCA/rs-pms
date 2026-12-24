<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * SORU-49 (Suite8 Shares → Spread Price / Full Price): paylaşımlı rezervasyonun fiyat seçimi. Boş = kendi fiyatı (kılavuzun varsayılanı);
 * var olan ve Fidelio'dan aktarılan paylaşımlar boş kalır, hiçbir gece yeniden hesaplanmaz. Sütun boş geçilebilir, dizinsiz ve yabancı
 * anahtarsızdır: MariaDB tabloyu yeniden kurmadan ekler, süren aktarımı bekletmez. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_reservations', ['share_rate_mode' => fn (Blueprint $t) => $t->string('share_rate_mode', 10)->nullable()]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_reservations', ['share_rate_mode']);
    }
};
