<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Güvenlik G-3: tarama kutusunun okuduğu MRZ (belge no, ad, doğum tarihi) düz JSON duruyordu; şifreli metne çevrilir (APP_KEY ile).
 * Sütun JSON'dan metne geçer (şifreli değer JSON değildir; MariaDB JSON sütununda json_valid denetimi vardır).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_scan_inbox', fn (Blueprint $table) => $table->text('mrz')->nullable()->change());
        DB::table('pms_scan_inbox')->whereNotNull('mrz')->orderBy('id')->select(['id', 'mrz'])->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                if (str_starts_with((string) $row->mrz, '{')) {
                    DB::table('pms_scan_inbox')->where('id', $row->id)->update(['mrz' => Crypt::encryptString((string) $row->mrz)]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('pms_scan_inbox')->whereNotNull('mrz')->orderBy('id')->select(['id', 'mrz'])->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                if (! str_starts_with((string) $row->mrz, '{')) {
                    DB::table('pms_scan_inbox')->where('id', $row->id)->update(['mrz' => rescue(fn () => Crypt::decryptString((string) $row->mrz), null, false)]);
                }
            }
        });
        Schema::table('pms_scan_inbox', fn (Blueprint $table) => $table->json('mrz')->nullable()->change());
    }
};
