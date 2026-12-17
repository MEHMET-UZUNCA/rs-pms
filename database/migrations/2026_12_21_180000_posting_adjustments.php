<?php

use App\Support\Database\FinancialRecordGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Suite8 Adjust (kısmi düzeltme): düzeltme kaydı düzelttiği kayda adjustment_of_id ile bağlanır (bilgi amaçlı, yabancı anahtar yok;
 * korumalı tablo yeniden kurulmasın). Sütun eklendikten sonra koruma tetikleyicileri yeniden kurulur (yeni sütun da kilitli olsun).
 * Var olan tesislere düzeltme neden kodları (category correction) açılır; yeni tesiste ModuleDefaultsSeeder açar.
 */
return new class extends Migration
{
    public const REASONS = [['PRICE', 'Fiyat hatası / Price error'], ['POST', 'Hatalı kayıt / Posting error'], ['COMP', 'Şikâyet telafisi / Complaint'],
        ['GOOD', 'Jest / Goodwill'], ['OTHER', 'Diğer / Other']];

    public function up(): void
    {
        if (! Schema::hasColumn('pms_postings', 'adjustment_of_id')) {
            Schema::table('pms_postings', function (Blueprint $table) {
                $table->unsignedBigInteger('adjustment_of_id')->nullable()->index();
            });
        }
        FinancialRecordGuard::protect('pms_postings', ['reversed_by_id', 'invoice_id']);
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            foreach (self::REASONS as [$code, $name]) {
                DB::table('pms_reason_codes')->insertOrIgnore(['property_id' => $propertyId, 'category' => 'correction', 'code' => $code, 'name' => $name,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        FinancialRecordGuard::drop('pms_postings');
        Schema::table('pms_postings', function (Blueprint $table) {
            $table->dropIndex(['adjustment_of_id']);
            $table->dropColumn('adjustment_of_id');
        });
        FinancialRecordGuard::protect('pms_postings', ['reversed_by_id', 'invoice_id']);
        // Neden kodları kayıtlarda kullanılmış olabilir: geri alınmaz
    }
};
