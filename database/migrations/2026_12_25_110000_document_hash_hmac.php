<?php

use App\Domain\Profiles\Services\ProfileService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Güvenlik G-4: belge numarası arama özeti düz SHA-256'dan APP_KEY'e bağlı HMAC'e geçer; var olan özetler yeniden hesaplanır. */
return new class extends Migration
{
    public function up(): void
    {
        ProfileService::rehashDocuments();
    }

    public function down(): void
    {
        DB::table('pms_profile_identities')->orderBy('id')->select(['id', 'document_number'])->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $number = rescue(fn () => Crypt::decryptString((string) $row->document_number), null, false);
                if ($number !== null) {
                    DB::table('pms_profile_identities')->where('id', $row->id)->update(['document_number_hash' => hash('sha256', mb_strtoupper(preg_replace('/\s+/', '', $number)))]);
                }
            }
        });
    }
};
