<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sistem rolünün kodu: rol ekranı kaydederken "admin"i "ADMIN" yapıyordu; kod tam harfiyle arandığından (izin yükleme, sınırsız yetki) rol
 * bozuluyordu. Kod geri yazılır; asıl kod zaten varsa dokunulmaz. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        $codes = DB::table('pms_roles')->pluck('code', 'id');
        foreach (['admin', 'SUP'] as $system) {
            if ($codes->contains(fn ($c) => $c === $system)) {
                continue;
            }
            $id = $codes->search(fn ($c) => mb_strtolower((string) $c) === mb_strtolower($system));
            if ($id !== false) {
                DB::table('pms_roles')->where('id', $id)->update(['code' => $system]);
            }
        }
    }

    public function down(): void {}
};
