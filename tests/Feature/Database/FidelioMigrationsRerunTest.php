<?php

namespace Tests\Feature\Database;

use App\Domain\Migration\Sync\FidelioSyncService;
use Database\Seeders\RocksHotelReferenceSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Fidelio aktarımı göçleri (2026_12_27_110000 ve sonrası) yarıda kalınca kaldığı yerden sürer: MariaDB DDL'i geri almaz. Her ara adımdan
 * (sütun, tablo, yabancı anahtar, dizin, doldurma) yeniden çalıştırma tamamlar, tamamlanmış göçü bir kez daha çalıştırmak zararsızdır;
 * down() da yarımdan çalışır. Göç DDL içerdiği için test kendi şemasını kurar (RerunnableMigrationsTest deseni; ayrı sınıf).
 */
class FidelioMigrationsRerunTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Artisan::call('migrate:fresh', ['--force' => true]);
        }
        parent::tearDown();
    }

    private function property(): int
    {
        $this->seed(RocksHotelReferenceSeeder::class);

        return (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');
    }

    private function migration(string $file): object
    {
        return require database_path('migrations/'.$file);
    }

    /** Sütun göçleri: ilk k sütun eklenmiş, kalanı eklenmeden durmuş (her k için); sonra yarımdan geri alma. */
    public function test_column_migrations_resume_from_every_step_and_roll_back_from_half(): void
    {
        $cursors = 'pms_fidelio_sync_cursors';
        foreach ([
            '2026_12_28_190000_fidelio_sync_request_open_key.php' => ['pms_fidelio_sync_requests', ['open_key']],
            '2026_12_29_150000_fidelio_sync_first_done.php' => [$cursors, ['first_done_at']],
            '2026_12_28_180000_fidelio_sync_cursor_pending.php' => [$cursors, ['pending']],
            '2026_12_28_150000_fidelio_sync_cursor_version.php' => [$cursors, ['version']],
            '2026_12_28_120000_fidelio_sync_stats_cutoff.php' => [$cursors, ['stats_cutoff']],
            '2026_12_28_110000_profile_anonymized_at.php' => ['pms_profiles', ['anonymized_at']],
            '2026_12_27_130000_fidelio_sync_in_house.php' => [$cursors, ['in_house_days', 'in_house_ids']],
            '2026_12_27_120000_fidelio_sync_windows.php' => [$cursors, ['strategy', 'start_id', 'floor_id', 'start_date', 'span', 'window_days', 'window_to', 'last_window_ms', 'window_ms_total', 'windows']],
            '2026_12_27_110000_fidelio_sync_adaptive.php' => [$cursors, ['adaptive', 'start_batch', 'step', 'min_batch', 'max_batch', 'target_seconds', 'min_every_minutes', 'fast_streak', 'trend']],
        ] as $file => [$table, $columns]) {
            $m = $this->migration($file);
            $m->down();   // tamamı geri alınmış hâlden başlar
            $this->assertSame([], array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c))), $file.' down');
            foreach (range(0, count($columns)) as $k) {
                if ($k > 0) {   // ilk k sütun var: göçün kendisiyle üretilir (tamamla, sonra son sütunları düşür)
                    $m->up();
                    $this->dropColumns($table, array_slice($columns, $k), $file);
                }
                foreach ([1, 2] as $_) {
                    $m->up();
                    $this->assertSame($columns, array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c))), $file.' adım '.$k);
                }
            }
            // Yarımdan geri alma: yarısı eklenmişken down()
            $this->dropColumns($table, array_slice($columns, intdiv(count($columns), 2)), $file);
            $m->down();
            $this->assertSame([], array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c))), $file.' yarımdan down');
            $m->up();
        }
        $this->assertTrue(Schema::hasIndex('pms_fidelio_sync_requests', 'pms_fidelio_sync_requests_open_key_unique'));
    }

    /** @param list<string> $columns */
    private function dropColumns(string $table, array $columns, string $file): void
    {
        if (in_array('open_key', $columns, true) && Schema::hasIndex($table, 'pms_fidelio_sync_requests_open_key_unique')) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex('pms_fidelio_sync_requests_open_key_unique'));
        }
        foreach ($columns as $c) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($c));
        }
    }

    /** Tablo göçleri: tablo yok · çıplak tablo · her yabancı anahtar / dizin adımı; yarımdan geri alma. */
    public function test_table_migrations_resume_from_every_step_and_roll_back_from_half(): void
    {
        foreach ([
            '2026_12_28_170000_create_fidelio_sync_requests.php' => ['pms_fidelio_sync_requests' => [['idx', 'pms_fidelio_sync_requests_property_id_status_index'], ['fk', ['property_id']], ['fk', ['user_id']]]],
            '2026_12_28_160000_create_legacy_late_stays.php' => ['pms_legacy_late_stays' => [['idx', 'pms_legacy_late_stays_property_id_reservation_legacy_id_unique'],
                ['idx', 'pms_legacy_late_stays_profile_id_index'], ['fk', ['property_id']], ['fk', ['profile_id']]]],
            '2026_12_28_130000_create_legacy_profile_stats.php' => ['pms_legacy_profile_stats' => [['idx', 'pms_legacy_profile_stats_profile_id_unique'], ['fk', ['profile_id']]]],
            '2026_12_28_100000_create_legacy_child_marks.php' => ['pms_legacy_child_marks' => [['idx', 'pms_legacy_child_marks_profile_id_kind_unique'], ['fk', ['profile_id']]]],
            '2026_12_27_140000_create_legacy_field_gaps.php' => ['pms_legacy_field_gaps' => [['idx', 'pms_legacy_field_gaps_unique'], ['fk', ['property_id']]],
                'pms_legacy_extras' => [['idx', 'pms_legacy_extras_property_id_entity_legacy_id_unique'], ['fk', ['property_id']]]],
        ] as $file => $tables) {
            if ($file === '2026_12_28_170000_create_fidelio_sync_requests.php') {
                $this->migration('2026_12_28_190000_fidelio_sync_request_open_key.php')->down();   // sonraki göç bu tabloya sütun ekler
            }
            $m = $this->migration($file);
            $complete = function (string $label) use ($tables) {
                foreach ($tables as $table => $steps) {
                    $this->assertTrue(Schema::hasTable($table), $label);
                    foreach ($steps as [$kind, $what]) {
                        $kind === 'idx'
                            ? $this->assertTrue(Schema::hasIndex($table, $what), $label.' '.$what)
                            : $this->assertContains($what, array_column(Schema::getForeignKeys($table), 'columns'), $label.' '.implode(',', $what));
                    }
                }
            };
            foreach ($tables as $table => $steps) {
                foreach (range(-1, count($steps)) as $k) {   // -1: tablo yok; 0: çıplak tablo; k: ilk k adım yapılmış
                    $m->up();
                    $k === -1 ? Schema::dropIfExists($table) : $this->undo($table, array_slice($steps, max(0, $k)));
                    foreach ([1, 2] as $_) {
                        $m->up();
                        $complete($file.' '.$table.' adım '.$k);
                    }
                }
                $this->undo($table, array_slice($steps, intdiv(count($steps), 2)));
                $m->down();   // yarımdan geri alma
                $this->assertFalse(Schema::hasTable($table), $file.' yarımdan down');
                $m->up();
            }
            if ($file === '2026_12_28_170000_create_fidelio_sync_requests.php') {
                $this->migration('2026_12_28_190000_fidelio_sync_request_open_key.php')->up();
            }
        }
    }

    /** Adımları sondan geri alır (yabancı anahtar önce: dizini kullanıyor olabilir). @param list<array{0: string, 1: mixed}> $steps */
    private function undo(string $table, array $steps): void
    {
        foreach (array_reverse($steps) as [$kind, $what]) {
            $kind === 'fk'
                ? Schema::table($table, fn (Blueprint $t) => $t->dropForeign($what))
                : Schema::table($table, fn (Blueprint $t) => $t->dropIndex($what));
        }
    }

    /** Açık istek anahtarı: sütun eklendi, doldurma / dizin olmadan durdu; yinelenen açık istek "süresi doldu" olur, ikinci koşu bozmaz. */
    public function test_open_key_backfill_resumes_and_leaves_one_open_request_per_kind(): void
    {
        $file = '2026_12_28_190000_fidelio_sync_request_open_key.php';
        $p = $this->property();
        $m = $this->migration($file);
        $m->down();
        $ids = array_map(fn ($kind) => DB::table('pms_fidelio_sync_requests')->insertGetId(['property_id' => $p, 'kind' => $kind, 'status' => 'queued', 'created_at' => now()]),
            ['trial', 'trial', 'test', 'trial']);
        Schema::table('pms_fidelio_sync_requests', fn (Blueprint $t) => $t->string('open_key', 80)->nullable());   // sütun eklendi, durdu
        DB::table('pms_fidelio_sync_requests')->where('id', $ids[0])->update(['open_key' => $p.':trial:-']);      // doldurma yarıda kaldı
        foreach ([1, 2] as $_) {
            $m->up();
            $this->assertSame(['queued', 'expired', 'queued', 'expired'], DB::table('pms_fidelio_sync_requests')->whereIn('id', $ids)->orderBy('id')->pluck('status')->all());
            $this->assertSame([$p.':trial:-', null, $p.':test:-', null], DB::table('pms_fidelio_sync_requests')->whereIn('id', $ids)->orderBy('id')->pluck('open_key')->all());
            $this->assertTrue(Schema::hasIndex('pms_fidelio_sync_requests', 'pms_fidelio_sync_requests_open_key_unique'));
        }
    }

    /** Eski PMS profil tekilliği: ayırma yapıldı, dizin eklenmeden durdu; yeniden çalıştırma dizini ekler, raporu ikilemez. */
    public function test_profile_legacy_unique_resumes_without_doubling_the_report(): void
    {
        $file = '2026_12_28_140000_profile_legacy_unique.php';
        $m = $this->migration($file);
        $m->down();
        $p = $this->property();
        $profile = fn () => DB::table('pms_profiles')->insertGetId(['property_id' => $p, 'type' => 'individual', 'last_name' => 'A', 'display_name' => 'A',
            'legacy_system' => 'fidelio', 'legacy_id' => '77', 'created_at' => now(), 'updated_at' => now()]);
        [$a, $b] = [$profile(), $profile()];
        $m->up();
        Schema::table('pms_profiles', fn (Blueprint $t) => $t->dropIndex('pms_profiles_legacy_unique'));   // dizin eklenmeden durdu
        foreach ([1, 2] as $_) {
            $m->up();
            $this->assertTrue(Schema::hasIndex('pms_profiles', 'pms_profiles_legacy_unique'));
            $report = json_decode((string) DB::table('pms_settings')->whereNull('property_id')->where('key', 'legacy_duplicate_profiles')->value('value'), true);
            $this->assertCount(1, $report['duplicates']);
            $this->assertSame([$a => '77', $b => '77#'.$b], DB::table('pms_profiles')->whereIn('id', [$a, $b])->pluck('legacy_id', 'id')->all());
        }
        Schema::table('pms_profiles', fn (Blueprint $t) => $t->dropIndex('pms_profiles_legacy_unique'));
        $m->down();   // yarımdan (dizinsiz) geri alma
        $this->assertSame([$a => '77', $b => '77'], DB::table('pms_profiles')->whereIn('id', [$a, $b])->pluck('legacy_id', 'id')->all());
    }

    /** Pencereli sayfalama göçü hangi sütunda durursa dursun yeniden çalıştırma imleci sıfırlar; bitmiş göç ilerlemeyi silmez. */
    public function test_windows_migration_resets_the_cursor_after_any_partial_run(): void
    {
        $p = $this->property();
        $m = $this->migration('2026_12_27_120000_fidelio_sync_windows.php');
        app(FidelioSyncService::class)->cursors($p);
        $columns = ['strategy' => 'string', 'start_id' => 'string', 'floor_id' => 'string', 'start_date' => 'date', 'span' => 'integer', 'window_days' => 'integer',
            'window_to' => 'date', 'last_window_ms' => 'integer', 'window_ms_total' => 'integer'];
        $q = fn (string $entity) => DB::table('pms_fidelio_sync_cursors')->where('property_id', $p)->where('entity', $entity);
        for ($k = 0; $k <= count($columns); $k++) {
            $m->down();
            foreach (array_slice($columns, 0, $k) as $name => $type) {   // ilk k sütun eklendi, göç durdu
                Schema::table('pms_fidelio_sync_cursors', fn (Blueprint $t) => $t->{$type}($name)->nullable());
            }
            $q('profiles')->update(['phase' => 'dated', 'last_key' => '2025-01-01', 'last_id' => '555']);
            $q('reservations')->update(['phase' => 'in_house', 'last_id' => '777']);
            $m->up();
            $c = $q('profiles')->first();
            $this->assertSame(['id', null, null], [$c->phase, $c->last_key, $c->last_id], "ilk $k sütun");
            $this->assertSame(['in_house', '777'], [$q('reservations')->value('phase'), $q('reservations')->value('last_id')]);
            $q('profiles')->update(['last_id' => '900']);
            $m->up();
            $this->assertSame('900', $q('profiles')->value('last_id'), 'bitmiş göç ilerlemeyi silmez');
        }
    }

    /** Yarım parti izi: text açılmış kurulumda da mediumText olur, var olan değer kalır; yeniden çalıştırma ve yeni kurulum zararsız. */
    public function test_pending_is_widened_on_installed_systems(): void
    {
        $p = $this->property();
        app(FidelioSyncService::class)->cursors($p);
        $mysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $type = fn () => Schema::getColumnType('pms_fidelio_sync_cursors', 'pending');
        if ($mysql) {
            $this->assertSame('mediumtext', $type(), 'yeni kurulum');
            Schema::table('pms_fidelio_sync_cursors', fn (Blueprint $t) => $t->text('pending')->nullable()->change());   // eski kurulum
            $this->assertSame('text', $type());
        }
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $p)->update(['pending' => '{"ids":["1"]}']);
        $m = $this->migration('2026_12_28_250000_widen_fidelio_sync_cursor_pending.php');
        foreach ([1, 2] as $_) {
            $m->up();
            $mysql && $this->assertSame('mediumtext', $type());
            $this->assertSame('{"ids":["1"]}', DB::table('pms_fidelio_sync_cursors')->where('property_id', $p)->value('pending'));
        }
        $long = json_encode(['ids' => $ids = array_map('strval', range(1000001, 1005000)), 'before' => $ids, 'carry' => $ids]);   // en büyük parti
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $p)->update(['pending' => $long]);
        $this->assertSame($long, DB::table('pms_fidelio_sync_cursors')->where('property_id', $p)->value('pending'));
        $m->down();
        $this->assertSame($long, DB::table('pms_fidelio_sync_cursors')->where('property_id', $p)->value('pending'), 'geri alma izi kesmez');
    }
}
