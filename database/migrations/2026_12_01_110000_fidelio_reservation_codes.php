<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio Reservations ayarları: Block Status (INI, OPT, OFF, TEN, DEF, CXL — rezervasyon durumu, başlangıç olabilir mi, pickup açık mı),
 * Child Age Categories (kod, ad, yaş, ücretsiz), Trace Types (hazır trace metni ve bölümü), iptal sebepleri Fidelio listesine döner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_block_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('code', 10);
            $table->string('name', 100);
            $table->string('reservation_status', 10)->default('none');   // none (müsaitliği etkilemez) / tentative / definite / cancelled
            $table->boolean('can_start')->default(false);                // yeni blok bu durumla açılabilir
            $table->boolean('open_for_pickup')->default(false);          // bloktan rezervasyon alınabilir
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['property_id', 'code']);
        });
        Schema::table('pms_blocks', function (Blueprint $table) {
            $table->string('block_status', 10)->nullable()->after('status');
        });
        DB::table('pms_blocks')->update(['block_status' => DB::raw("CASE status WHEN 'definite' THEN 'DEF' WHEN 'cancelled' THEN 'CXL' ELSE 'TEN' END")]);

        Schema::table('pms_child_age_bands', function (Blueprint $table) {
            $table->string('code', 10)->nullable()->after('band');
            $table->boolean('free_of_charge')->default(false)->after('age_to');
            $table->boolean('is_active')->default(true);
        });
        foreach (DB::table('pms_child_age_bands')->get(['id', 'band']) as $row) {   // MySQL ve SQLite'ta aynı çalışsın diye tek tek
            DB::table('pms_child_age_bands')->where('id', $row->id)->update(['code' => 'CA'.$row->band]);
        }

        Schema::create('pms_trace_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('code', 10);
            $table->string('name', 200);
            $table->string('department', 20);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['property_id', 'code', 'name']);   // Fidelio'da kod tekrar edebilir (HSK, ACC)
        });

        // İptal sebepleri: önceki başlangıç listesi kullanılmamışsa silinir, kullanılmışsa pasif (seeder Fidelio listesini ekler)
        foreach (DB::table('pms_reason_codes')->where('category', 'cancellation')->whereIn('code', ['GUEST', 'AGENT', 'DATE', 'PRICE', 'DUP', 'HOTEL', 'OTHER'])->get(['id']) as $row) {
            DB::table('pms_reservations')->where('cancel_reason_code_id', $row->id)->exists()
                ? DB::table('pms_reason_codes')->where('id', $row->id)->update(['is_active' => false])
                : DB::table('pms_reason_codes')->where('id', $row->id)->delete();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_trace_types');
        Schema::table('pms_child_age_bands', fn (Blueprint $table) => $table->dropColumn(['code', 'free_of_charge', 'is_active']));
        Schema::table('pms_blocks', fn (Blueprint $table) => $table->dropColumn('block_status'));
        Schema::dropIfExists('pms_block_statuses');
    }
};
