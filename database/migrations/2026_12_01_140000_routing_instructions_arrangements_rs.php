<?php

use App\Support\Defaults\ArrangementCodes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Yönlendirme (Routing) kuralına fatura talimatı (Fidelio Billing Instruction: HB = 130, 110, 100 …); departman kodlarının boş arrangement
 * kodları Fidelio mantığıyla doldurulur; santralden gelen oda durumu kodları (FIAS RS) arayüz yetkilerinde düzenlenebilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_routing_rules', function (Blueprint $table) {
            $table->foreignId('billing_instruction_code_id')->nullable()->after('transaction_code_group_id')->constrained('pms_billing_instruction_codes');
        });
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            ArrangementCodes::infer((int) $propertyId);
        }
    }

    public function down(): void
    {
        Schema::table('pms_routing_rules', fn (Blueprint $table) => $table->dropConstrainedForeignId('billing_instruction_code_id'));
    }
};
