<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Denetim 10: MariaDB DDL'i geri almaz; güncelleme bir DDL göçünün ortasında durursa göç yeniden çalıştırılabilmeli (var olan adım atlanır,
 * eksik adım yapılır). Göç DDL içerdiği için test kendi şemasını kurar (RefreshDatabase kullanılmaz).
 */
class RerunnableMigrationsTest extends TestCase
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

    private function migration(string $file): object
    {
        return require database_path('migrations/'.$file);
    }

    public function test_single_open_shift_migration_resumes_after_stopping_halfway(): void
    {
        // Sütun eklendi, dizin eklenmeden durdu
        DB::statement(DB::getDriverName() === 'sqlite' ? 'DROP INDEX pms_cashier_shifts_open_cashier_unique'
            : 'DROP INDEX pms_cashier_shifts_open_cashier_unique ON pms_cashier_shifts');
        $this->migration('2026_12_16_130000_single_open_cashier_shift.php')->up();
        $this->assertTrue(Schema::hasIndex('pms_cashier_shifts', 'pms_cashier_shifts_open_cashier_unique'));

        $this->migration('2026_12_16_130000_single_open_cashier_shift.php')->up();   // tamamlanmış göç ikinci kez: hata yok
        $this->assertTrue(Schema::hasColumn('pms_cashier_shifts', 'open_cashier_id'));
    }

    public function test_room_service_flag_migration_resumes_after_stopping_halfway(): void
    {
        // Oda sütunları eklendi; günlük tablosu, uyuşmazlık dizini ve API kapsamı eklenmeden durdu
        Schema::drop('pms_room_service_flag_logs');
        Schema::table('pms_room_discrepancies', fn (Blueprint $t) => $t->dropIndex('pms_room_discrepancies_day'));
        Schema::table('pms_api_clients', fn (Blueprint $t) => $t->dropColumn('scopes'));

        $this->migration('2026_12_18_200000_room_service_flags_and_hk_reports.php')->up();

        $this->assertTrue(Schema::hasTable('pms_room_service_flag_logs'));
        $this->assertTrue(Schema::hasIndex('pms_room_discrepancies', 'pms_room_discrepancies_day'));
        $this->assertTrue(Schema::hasColumn('pms_api_clients', 'scopes'));
        $this->assertTrue(Schema::hasIndex('pms_rooms', 'pms_rooms_service_flag'));

        $this->migration('2026_12_18_200000_room_service_flags_and_hk_reports.php')->up();   // ikinci kez: hata yok
        $this->assertTrue(Schema::hasColumn('pms_rooms', 'hk_reported_by'));
    }
}
