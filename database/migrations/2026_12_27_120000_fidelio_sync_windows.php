<?php

use App\Support\Database\MigrationSteps;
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
    private const TABLE = 'pms_fidelio_sync_cursors';

    public function up(): void
    {
        $columns = [
            'strategy' => fn (Blueprint $t) => $t->string('strategy', 4)->default('id')->after('direction'),
            'start_id' => fn (Blueprint $t) => $t->string('start_id', 30)->nullable()->after('strategy'),      // en büyük kimlik (bir kez okunur ya da elle)
            'floor_id' => fn (Blueprint $t) => $t->string('floor_id', 30)->nullable()->after('start_id'),      // "yenileri al" geçişinde alt sınır
            'start_date' => fn (Blueprint $t) => $t->date('start_date')->nullable()->after('floor_id'),        // tarih stratejisinde ilk pencerenin üst sınırı
            'span' => fn (Blueprint $t) => $t->unsignedInteger('span')->default(200)->after('start_date'),     // kimlik penceresi genişliği
            'window_days' => fn (Blueprint $t) => $t->unsignedSmallInteger('window_days')->default(7)->after('span'),
            'window_to' => fn (Blueprint $t) => $t->date('window_to')->nullable()->after('window_days'),       // tarih penceresinin (hariç) üst sınırı
            'last_window_ms' => fn (Blueprint $t) => $t->unsignedInteger('last_window_ms')->nullable()->after('last_duration_ms'),
            'window_ms_total' => fn (Blueprint $t) => $t->unsignedBigInteger('window_ms_total')->default(0)->after('last_window_ms'),
            'windows' => fn (Blueprint $t) => $t->unsignedInteger('windows')->default(0)->after('window_ms_total'),
        ];
        // İmleç sıfırlaması son eksik sütundan önce: göç herhangi bir adımda durduysa yeniden çalıştırma sıfırlamayı da yapar;
        // bütün sütunlar varsa göç bitmiştir, ilerleme silinmez
        $last = array_key_last(array_filter($columns, fn (string $name) => ! Schema::hasColumn(self::TABLE, $name), ARRAY_FILTER_USE_KEY));
        MigrationSteps::addColumns(self::TABLE, array_diff_key($columns, [$last => true]));
        if ($last !== null) {
            DB::table(self::TABLE)->where('entity', 'profiles')->update(['phase' => 'id', 'last_key' => null, 'last_id' => null]);
            DB::table(self::TABLE)->where('entity', '<>', 'profiles')->where('phase', '<>', 'in_house')->update(['phase' => 'id', 'last_key' => null, 'last_id' => null]);
            MigrationSteps::addColumns(self::TABLE, [$last => $columns[$last]]);
        }
    }

    public function down(): void
    {
        MigrationSteps::dropColumns(self::TABLE, ['strategy', 'start_id', 'floor_id', 'start_date', 'span', 'window_days', 'window_to', 'last_window_ms', 'window_ms_total', 'windows']);
    }
};
