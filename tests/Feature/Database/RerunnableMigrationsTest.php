<?php

namespace Tests\Feature\Database;

use Database\Seeders\DemoDataSeeder;
use Database\Seeders\RocksHotelReferenceSeeder;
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

    private function drop(string $table, string $column, ?string $unique = null): void
    {
        if ($unique && Schema::hasIndex($table, $unique)) {
            Schema::table($table, fn (Blueprint $t) => $t->dropUnique($unique));
        }
        if (Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
        }
    }

    /** Göç yarıda durdu, yeniden çalıştırıldı; tamamlanınca bir kez daha çalıştırmak da zararsız. */
    private function resume(string $file, callable $check): void
    {
        foreach ([1, 2] as $_) {
            $this->migration($file)->up();
            $check();
        }
    }

    /** @return array{0: int, 1: int} otel, demo rezervasyonu */
    private function demo(): array
    {
        $this->seed(RocksHotelReferenceSeeder::class);
        $this->seed(DemoDataSeeder::class);

        return [(int) DB::table('pms_properties')->value('id'), (int) DB::table('pms_reservations')->orderBy('id')->value('id')];
    }

    public function test_city_ledger_link_migration_resumes_from_every_step(): void
    {
        $file = '2026_12_28_100000_ar_city_ledger_link.php';
        [$p, $res] = $this->demo();
        $folio = (int) DB::table('pms_folios')->value('id');
        $code = (int) DB::table('pms_transaction_codes')->where('property_id', $p)->where('payment_kind', 'city_ledger')->value('id');
        $account = DB::table('pms_ar_accounts')->insertGetId(['property_id' => $p, 'profile_id' => DB::table('pms_profiles')->value('id'), 'account_number' => 'T1', 'name' => 'T1', 'currency_code' => 'TRY', 'created_at' => now(), 'updated_at' => now()]);
        $posting = fn () => DB::table('pms_postings')->insertGetId(['property_id' => $p, 'business_date' => '2026-12-01', 'folio_id' => $folio, 'transaction_code_id' => $code, 'ledger' => 'guest', 'kind' => 'payment',
            'description' => 'CL', 'quantity' => 1, 'unit_price' => -100, 'net_amount' => -100, 'tax_amount' => 0, 'amount' => -100]);
        $invoice = fn () => DB::table('pms_ar_invoices')->insertGetId(['property_id' => $p, 'ar_account_id' => $account, 'folio_id' => $folio, 'kind' => 'invoice', 'business_date' => '2026-12-01',
            'document_date' => '2026-12-01', 'due_date' => '2026-12-31', 'amount' => 100, 'open_amount' => 100, 'currency_code' => 'TRY', 'created_at' => now(), 'updated_at' => now()]);
        [$p1, $p2, $i1, $i2] = [$posting(), $posting(), $invoice(), $invoice()];   // aynı folyo, gün ve tutar: sırayla eşlenir
        $pay = fn (float $amount) => DB::table('pms_ar_payments')->insertGetId(['property_id' => $p, 'ar_account_id' => $account, 'business_date' => '2026-12-01', 'amount' => $amount,
            'payment_date' => '2026-12-01', 'transaction_code_id' => $code, 'currency_code' => 'TRY', 'unallocated_amount' => 0]);
        [$orig, $rev1, $rev2] = [$pay(50), $pay(-50), $pay(-50)];
        $reset = function () use ($orig, $rev1, $rev2) {
            $this->drop('pms_ar_invoices', 'posting_id', 'pms_ar_invoices_posting_unique');
            if (Schema::hasIndex('pms_ar_payments', 'pms_ar_payments_reversal_unique')) {
                if (DB::getDriverName() !== 'sqlite') {
                    Schema::table('pms_ar_payments', fn (Blueprint $t) => $t->dropForeign(['reversal_of_id']));
                }
                Schema::table('pms_ar_payments', fn (Blueprint $t) => $t->dropUnique('pms_ar_payments_reversal_unique'));
                if (DB::getDriverName() !== 'sqlite') {
                    Schema::table('pms_ar_payments', fn (Blueprint $t) => $t->foreign('reversal_of_id')->references('id')->on('pms_ar_payments'));
                }
            }
            DB::table('pms_ar_payments')->whereIn('id', [$rev1, $rev2])->update(['reversal_of_id' => $orig, 'unallocated_amount' => 0, 'reference' => null]);
        };
        $column = fn () => Schema::table('pms_ar_invoices', fn (Blueprint $t) => $t->unsignedBigInteger('posting_id')->nullable());
        $unique = fn () => Schema::table('pms_ar_invoices', fn (Blueprint $t) => $t->unique('posting_id', 'pms_ar_invoices_posting_unique'));
        $link = fn (int $i, int $to) => DB::table('pms_ar_invoices')->where('id', $i)->update(['posting_id' => $to]);
        $detach = fn () => DB::table('pms_ar_payments')->where('id', $rev2)->update(['reversal_of_id' => null, 'unallocated_amount' => -50, 'reference' => 'Çift iptal / Duplicate reversal #'.$orig]);
        foreach ([[], [$column], [$column, $unique], [$column, $unique, fn () => $link($i1, $p1)], [$column, $unique, fn () => $link($i1, $p1), fn () => $link($i2, $p2)],
            [$column, $unique, fn () => $link($i1, $p1), fn () => $link($i2, $p2), $detach]] as $n => $steps) {
            $reset();
            array_map(fn ($step) => $step(), $steps);
            $this->resume($file, function () use ($n, $i1, $i2, $p1, $p2, $orig, $rev1, $rev2) {
                $this->assertEquals([$p1, $p2], DB::table('pms_ar_invoices')->whereIn('id', [$i1, $i2])->orderBy('id')->pluck('posting_id')->all(), 'adım '.$n);
                $this->assertEquals([$orig, null], DB::table('pms_ar_payments')->whereIn('id', [$rev1, $rev2])->orderBy('id')->pluck('reversal_of_id')->all(), 'adım '.$n);
                $this->assertEquals([0, -50], DB::table('pms_ar_payments')->whereIn('id', [$rev1, $rev2])->orderBy('id')->pluck('unallocated_amount')->all(), 'adım '.$n);
                $this->assertTrue(Schema::hasIndex('pms_ar_invoices', 'pms_ar_invoices_posting_unique') && Schema::hasIndex('pms_ar_payments', 'pms_ar_payments_reversal_unique'));
            });
        }
    }

    public function test_reservation_column_migrations_resume_from_every_step(): void
    {
        $this->resume('2026_12_28_100000_reservation_planned_departure.php', fn () => $this->assertTrue(Schema::hasColumn('pms_reservations', 'planned_departure_date')));

        $this->resume('2026_12_28_160000_reservation_manual_no_show.php', fn () => $this->assertTrue(Schema::hasColumn('pms_reservations', 'no_show_fee_method')));

        $this->resume('2026_12_31_110000_waitlist_reasons.php', fn () => $this->assertTrue(Schema::hasColumn('pms_reservations', 'waitlist_reason_code_id')));

        $file = '2026_12_28_140000_reservation_web_reference.php';
        $this->demo();
        [$a, $b, $c] = DB::table('pms_reservations')->orderBy('id')->limit(3)->pluck('id')->all();
        DB::table('pms_reservations')->whereIn('id', [$a, $b])->update(['external_reference' => 'WEB:X-1', 'status' => 'confirmed']);   // yinelenen
        DB::table('pms_reservations')->where('id', $c)->update(['external_reference' => 'WEB:X-2']);
        $column = fn () => Schema::table('pms_reservations', fn (Blueprint $t) => $t->string('web_reference', 100)->nullable());
        $set = fn (int $id, string $v) => DB::table('pms_reservations')->where('id', $id)->update(['web_reference' => $v]);
        foreach ([[[], $a], [[$column], $a], [[$column, fn () => $set($a, 'WEB:X-1')], $a], [[$column, fn () => $set($a, 'WEB:X-1'), fn () => $set($c, 'WEB:X-2')], $a],
            // numarayı almış kayıt sonradan kapanmış olsa da numara onda kalır, ikinci kayda verilmez
            [[$column, fn () => $set($a, 'WEB:X-1'), fn () => DB::table('pms_reservations')->where('id', $a)->update(['status' => 'cancelled'])], $a]] as $n => [$steps, $holder]) {
            $this->drop('pms_reservations', 'web_reference', 'pms_reservations_web_reference_unique');
            array_map(fn ($step) => $step(), $steps);
            $this->resume($file, function () use ($n, $holder, $c) {
                $this->assertEquals([$holder => 'WEB:X-1', $c => 'WEB:X-2'], DB::table('pms_reservations')->whereNotNull('web_reference')->pluck('web_reference', 'id')->all(), 'adım '.$n);
                $this->assertTrue(Schema::hasIndex('pms_reservations', 'pms_reservations_web_reference_unique'));
            });
        }
    }

    public function test_amenity_delivery_migration_resumes_from_every_step(): void
    {
        $file = '2026_12_28_130000_reservation_amenity_deliveries.php';
        [$p, $res] = $this->demo();
        $amenity = DB::table('pms_reservation_amenities')->insertGetId(['reservation_id' => $res, 'amenity_id' => DB::table('pms_amenities')->where('property_id', $p)->value('id')
            ?? DB::table('pms_amenities')->insertGetId(['property_id' => $p, 'code' => 'T', 'name' => 'T']), 'quantity' => 1,
            'cycle' => 'daily', 'deliver_date' => '2026-12-01', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $table = 'pms_reservation_amenity_deliveries';
        $bare = fn () => Schema::create($table, function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('reservation_amenity_id');
            $t->date('service_date');
            $t->unsignedBigInteger('delivered_by')->nullable();
            $t->timestamp('delivered_at')->nullable();
        });
        $fk1 = fn () => Schema::table($table, fn (Blueprint $t) => $t->foreign('reservation_amenity_id', 'pms_res_amenity_deliv_fk')->references('id')->on('pms_reservation_amenities')->cascadeOnDelete());
        $fk2 = fn () => Schema::table($table, fn (Blueprint $t) => $t->foreign('delivered_by', 'pms_res_amenity_deliv_user_fk')->references('id')->on('pms_users')->nullOnDelete());
        $unique = fn () => Schema::table($table, fn (Blueprint $t) => $t->unique(['reservation_amenity_id', 'service_date'], 'pms_res_amenity_deliv_unique'));
        $row = fn () => DB::table($table)->insert(['reservation_amenity_id' => $amenity, 'service_date' => '2026-12-02', 'delivered_at' => '2026-12-02 10:00:00']);
        foreach ([[], [$bare], [$bare, $fk1], [$bare, $fk1, $fk2], [$bare, $fk1, $fk2, $unique], [$bare, $fk1, $fk2, $unique, $row]] as $n => $steps) {
            Schema::dropIfExists($table);
            DB::table('pms_reservation_amenities')->where('id', $amenity)->update(['status' => 'delivered', 'delivered_at' => '2026-12-02 10:00:00']);
            array_map(fn ($step) => $step(), $steps);
            $this->resume($file, function () use ($n, $table, $amenity) {
                $this->assertSame(['2026-12-02'], DB::table($table)->where('reservation_amenity_id', $amenity)->pluck('service_date')->map(fn ($d) => substr((string) $d, 0, 10))->all(), 'adım '.$n);
                $this->assertSame('pending', DB::table('pms_reservation_amenities')->where('id', $amenity)->value('status'));
                $this->assertTrue(Schema::hasIndex($table, 'pms_res_amenity_deliv_unique'));
                $this->assertEqualsCanonicalizing([['reservation_amenity_id'], ['delivered_by']], array_column(Schema::getForeignKeys($table), 'columns'), 'adım '.$n);
            });
        }
    }
}
