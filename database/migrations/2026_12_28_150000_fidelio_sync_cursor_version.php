<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * İmleç sürümü (docs/06): en yeniden başlatma, başlangıç kimliği / tarihi, strateji gibi konum değişiklikleri sürümü artırır. Parti
 * bitince imleci yalnız okuduğu sürüm duruyorsa yazar; parti sürerken yapılan değişiklik kazanır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->dropColumn('version');
        });
    }
};
