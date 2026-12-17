<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Suite8 A/R: silme (write-off), hesaplar arası aktarım ve dağıtımı geri alma.
 *  - pms_ar_invoices.kind: invoice (fatura / borç) / write_off (silme, eksi) / transfer_out (aktarılan, eksi) / transfer_in (aktarımla gelen);
 *    adjusts_invoice_id silme / aktarımın ait olduğu fatura (gelen aktarımda kaynak fatura), reason_code_id + note silme nedeni.
 *  - pms_ar_allocations.allocated_on / reversed_on: dağıtım ve geri alma iş günü — geçmiş tarihli yaşlandırma tam olsun.
 *    Var olan dağıtımlar: tahsilatın iş günü; geri alınmışlar: ters tahsilatın iş günü, yoksa geri alma tarihi.
 * Var olan tesislere silme neden kodları (category ar_write_off); yeni tesiste ModuleDefaultsSeeder açar.
 */
return new class extends Migration
{
    public const REASONS = [['BAD', 'Tahsil edilemeyen / Bad debt'], ['SMALL', 'Küçük bakiye / Small balance'], ['DISC', 'İndirim / Discount'], ['OTHER', 'Diğer / Other']];

    public function up(): void
    {
        Schema::table('pms_ar_invoices', function (Blueprint $table) {
            $table->string('kind', 20)->default('invoice');
            $table->unsignedBigInteger('adjusts_invoice_id')->nullable()->index();
            $table->unsignedBigInteger('reason_code_id')->nullable();
            $table->string('note', 200)->nullable();
        });
        Schema::table('pms_ar_allocations', function (Blueprint $table) {
            $table->date('allocated_on')->nullable();
            $table->date('reversed_on')->nullable();
        });
        foreach (DB::table('pms_ar_allocations as a')->join('pms_ar_payments as p', 'p.id', '=', 'a.ar_payment_id')
            ->get(['a.id', 'a.ar_payment_id', 'a.reversed_at', 'p.business_date']) as $a) {
            $reversedOn = $a->reversed_at ? (DB::table('pms_ar_payments')->where('reversal_of_id', $a->ar_payment_id)->value('business_date') ?? substr((string) $a->reversed_at, 0, 10)) : null;
            DB::table('pms_ar_allocations')->where('id', $a->id)->update(['allocated_on' => $a->business_date, 'reversed_on' => $reversedOn]);
        }
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            foreach (self::REASONS as [$code, $name]) {
                DB::table('pms_reason_codes')->insertOrIgnore(['property_id' => $propertyId, 'category' => 'ar_write_off', 'code' => $code, 'name' => $name,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('pms_ar_allocations', fn (Blueprint $table) => $table->dropColumn(['allocated_on', 'reversed_on']));
        Schema::table('pms_ar_invoices', function (Blueprint $table) {
            $table->dropIndex(['adjusts_invoice_id']);
            $table->dropColumn(['kind', 'adjusts_invoice_id', 'reason_code_id', 'note']);
        });
    }
};
