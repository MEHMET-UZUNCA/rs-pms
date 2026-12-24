<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Suite8 Master / Slave paylaşım: share_role boş = bağımsız (independent; var olan ve Fidelio'dan aktarılan bütün paylaşımlar), master ya da
 * slave. pms_routing_rules.is_share: slave'den master'a kendiliğinden kurulan, bütün harcamaları kapsayan fatura talimatı. Dizinsiz tek
 * sütunlar: MariaDB tabloyu yeniden kurmadan ekler, süren aktarımı bekletmez. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_reservations', ['share_role' => fn (Blueprint $t) => $t->string('share_role', 10)->nullable()]);
        MigrationSteps::addColumns('pms_routing_rules', ['is_share' => fn (Blueprint $t) => $t->boolean('is_share')->default(false)]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_routing_rules', ['is_share']);
        MigrationSteps::dropColumns('pms_reservations', ['share_role']);
    }
};
