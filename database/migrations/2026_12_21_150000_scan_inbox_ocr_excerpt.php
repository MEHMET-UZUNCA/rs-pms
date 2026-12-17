<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tarama kutusu: MRZ bulunamayan / kontrol hanesi tutmayan taramada ham OCR metninin ilk satırları (maskeli), tanı için. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_scan_inbox', function (Blueprint $table) {
            $table->string('ocr_excerpt', 400)->nullable()->after('ocr_error');
        });
    }

    public function down(): void
    {
        Schema::table('pms_scan_inbox', function (Blueprint $table) {
            $table->dropColumn('ocr_excerpt');
        });
    }
};
