<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Anonimleştirme kaldırıldı (kullanıcı kararı: misafir verisi silinmez). 1. yayında açılan profiles.anonymize yetkisi kurulu sunucuda
 * rol ekranında boşa görünür: yetki satırı ve rol bağları kalkar. Misafir verisine dokunmaz. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('pms_permissions')->where('code', 'profiles.anonymize')->pluck('id')->all();
        DB::table('pms_role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('pms_permissions')->whereIn('id', $ids)->delete();
    }

    /** Geri açılmaz: yetkiyi kullanan ekran, adres ve komut yok. */
    public function down(): void {}
};
