<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio Cashiering → Arrangement Codes (departman kodlarının sınıfı: ACC konaklama, EXT ekstra, CAS nakit …) ve
 * Billing Instruction Codes'un departman kodları (ör. HB = 130, 110, 100; A = hepsi).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pms_arrangement_codes')) {
            Schema::create('pms_arrangement_codes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('property_id')->constrained('pms_properties');
                $table->string('code', 10);
                $table->string('name', 100);
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
                $table->unique(['property_id', 'code']);
            });
        }
        if (! Schema::hasColumn('pms_billing_instruction_codes', 'department_codes')) {
            Schema::table('pms_billing_instruction_codes', function (Blueprint $table) {
                $table->string('department_codes', 500)->nullable()->after('name');   // virgülle; * = bütün departman kodları
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_arrangement_codes');
        if (Schema::hasColumn('pms_billing_instruction_codes', 'department_codes')) {
            Schema::table('pms_billing_instruction_codes', fn (Blueprint $table) => $table->dropColumn('department_codes'));
        }
    }
};
