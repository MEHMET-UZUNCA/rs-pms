<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio aktarımı: pencereli sayfalama (docs/06 §6.6). PROISV view'ının tamamını sıralayan sorgu canlıda 1 satır için ~20 sn sürdü;
 * artık önce küçük bir pencere süzülür, sıralama yalnız pencerenin içinde yapılır.
 *  - id: kimlik aralığı (PROFILE_ID < üst AND >= üst − genişlik), en büyük kimlikten aşağı. Varsayılan.
 *  - date: tarih penceresi (ör. 7 gün), geriye doğru; tarihi boş kayıtlar sonda kimlik aralığıyla.
 * last_id kimlik stratejisinde bir sonraki pencerenin (hariç) üst sınırıdır.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->string('strategy', 4)->default('id')->after('direction');
            $table->string('start_id', 30)->nullable()->after('strategy');      // en büyük kimlik (bir kez okunur ya da elle)
            $table->string('floor_id', 30)->nullable()->after('start_id');      // "yenileri al" geçişinde alt sınır (önceki başlangıç)
            $table->date('start_date')->nullable()->after('floor_id');          // tarih stratejisinde ilk pencerenin üst sınırı (elle)
            $table->unsignedInteger('span')->default(200)->after('start_date'); // kimlik penceresi genişliği
            $table->unsignedSmallInteger('window_days')->default(7)->after('span');
            $table->date('window_to')->nullable()->after('window_days');        // tarih penceresinin (hariç) üst sınırı
            $table->unsignedInteger('last_window_ms')->nullable()->after('last_duration_ms');
            $table->unsignedBigInteger('window_ms_total')->default(0)->after('last_window_ms');
            $table->unsignedInteger('windows')->default(0)->after('window_ms_total');
        });
        // Eski (bütün view'ı sıralayan) imleç kimlik penceresiyle sürdürülemez: en büyük kimlikten yeniden (yeniden aktarım çift kayıt üretmez)
        DB::table('pms_fidelio_sync_cursors')->where('entity', 'profiles')->update(['phase' => 'id', 'last_key' => null, 'last_id' => null]);
        DB::table('pms_fidelio_sync_cursors')->where('entity', '<>', 'profiles')->where('phase', '<>', 'in_house')->update(['phase' => 'id', 'last_key' => null, 'last_id' => null]);
    }

    public function down(): void
    {
        Schema::table('pms_fidelio_sync_cursors', function (Blueprint $table) {
            $table->dropColumn(['strategy', 'start_id', 'floor_id', 'start_date', 'span', 'window_days', 'window_to', 'last_window_ms', 'window_ms_total', 'windows']);
        });
    }
};
