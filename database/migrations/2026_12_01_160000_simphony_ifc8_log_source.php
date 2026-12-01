<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simphony verisinin kaynağı: doğrudan (Simphony RS PMS'e bağlanır) ya da IFC8'in log klasörü (Fidelio canlıyken; IFC8'in yazdığı
 * M87POS_SPH_IFC1_*.RTF dosyalarındaki PostRequest / PostAnswer / GuestCheckdetail okunur). docs/04-simphony.md §4.7.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('pms_pos_interfaces', 'source')) {
            return;   // MySQL'de DDL geri alınmaz: yarım kalmış çalıştırmadan sonra tekrar denenebilsin
        }
        Schema::table('pms_pos_interfaces', function (Blueprint $table) {
            $table->string('source', 10)->default('direct')->after('protocol');     // direct / ifc8_log
            $table->string('log_path', 500)->nullable()->after('source');            // IFC8 log klasörü (sunucuda bağlı paylaşım)
            $table->string('log_pattern', 100)->default('M87POS_SPH_IFC*.RTF')->after('log_path');
            $table->boolean('log_post_to_folio')->default(false)->after('log_pattern');   // paralel dönemde kapalı: Fidelio da yazıyor
            $table->timestamp('log_last_read_at')->nullable()->after('log_post_to_folio');
            $table->string('log_error', 255)->nullable()->after('log_last_read_at');
        });
    }

    public function down(): void
    {
        Schema::table('pms_pos_interfaces', fn (Blueprint $table) => $table->dropColumn(['source', 'log_path', 'log_pattern', 'log_post_to_folio', 'log_last_read_at', 'log_error']));
    }
};
