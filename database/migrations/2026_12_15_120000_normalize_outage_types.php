<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Arıza tipi tek biçim: ooo / oos (önce ekrandan OOO / OOS yazılıyordu; SQLite'ta müsaitlik ve raporlar saymıyordu — HATA-17). Tekrar çalışınca değişmez. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pms_room_outages')->whereIn('type', ['OOO', 'Ooo'])->update(['type' => 'ooo']);
        DB::table('pms_room_outages')->whereIn('type', ['OOS', 'Oos'])->update(['type' => 'oos']);
    }

    public function down(): void {}
};
