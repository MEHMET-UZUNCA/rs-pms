<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kasa devri iadesi (HATA-22): gönderenin vardiyası kapandıktan sonra iptal edilen devir "returned" olur ve gönderenin o an açık
 * (yoksa sonra açacağı) vardiyasına girer. Teslim alınmamış eski devirler için ayrıca düzeltme gerekmez: alıcı artık herhangi bir açık
 * vardiyasına teslim alabilir, gönderen ya da amir iade edebilir. Tekrar çalışınca değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_cash_transfers', 'return_shift_id')) {
            Schema::table('pms_cash_transfers', function (Blueprint $table) {
                $table->foreignId('return_shift_id')->nullable()->after('to_shift_id')->constrained('pms_cashier_shifts');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pms_cash_transfers', 'return_shift_id')) {
            Schema::table('pms_cash_transfers', function (Blueprint $table) {
                $table->dropConstrainedForeignId('return_shift_id');
            });
        }
    }
};
