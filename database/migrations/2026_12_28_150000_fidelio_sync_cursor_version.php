<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * İmleç sürümü (docs/06): en yeniden başlatma, başlangıç kimliği / tarihi, strateji gibi konum değişiklikleri sürümü artırır. Parti
 * bitince imleci yalnız okuduğu sürüm duruyorsa yazar; parti sürerken yapılan değişiklik kazanır.
 */
return new class extends Migration
{
    public function up(): void
    {
        MigrationSteps::addColumns('pms_fidelio_sync_cursors', ['version' => fn (Blueprint $t) => $t->unsignedInteger('version')->default(0)]);
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_fidelio_sync_cursors', ['version']);
    }
};
