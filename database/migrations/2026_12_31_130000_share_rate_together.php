<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * SORU-50 (Suite8 "Calculate Share Price Together"): paylaşım fiyatı odadaki toplam kişiye göre mi hesaplandı. Seçim yapıldığı andaki genel ayar
 * grupta saklanır; ayar sonradan değişince var olan paylaşım yeniden hesaplanmaz. Var olan kayıtlar 0 kalır. Dizinsiz tek sütun: MariaDB
 * tabloyu yeniden kurmadan ekler, süren aktarımı bekletmez. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_reservations', ['share_rate_together' => fn (Blueprint $t) => $t->boolean('share_rate_together')->default(false)]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_reservations', ['share_rate_together']);
    }
};
