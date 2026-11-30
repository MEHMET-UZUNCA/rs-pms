<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Oda durumu (OOO / OOS) sebepleri Fidelio "Room Status Reason" listesine döner (seeder ekler). Önceki başlangıç listesi
 * (TEC, AC, PLB, ELC, REN, CLN, PST, OTH): kullanılmamışsa silinir, kullanılmışsa pasif olur.
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [];
        foreach (Schema::getTableListing() as $table) {
            $table = preg_replace('/^[^.]+\./', '', $table);
            if (str_starts_with($table, 'pms_') && $table !== 'pms_reason_codes') {
                foreach (Schema::getColumnListing($table) as $column) {
                    if (preg_match('/reason(_code)?_id$/', $column)) {
                        $columns[] = [$table, $column];
                    }
                }
            }
        }
        $old = DB::table('pms_reason_codes')->where('category', 'room_status')->whereIn('code', ['TEC', 'AC', 'PLB', 'ELC', 'REN', 'CLN', 'PST', 'OTH'])->pluck('id');
        foreach ($old as $id) {
            $used = collect($columns)->contains(fn ($c) => DB::table($c[0])->where($c[1], $id)->exists());
            $used ? DB::table('pms_reason_codes')->where('id', $id)->update(['is_active' => false, 'updated_at' => now()])
                : DB::table('pms_reason_codes')->where('id', $id)->delete();
        }
    }

    public function down(): void {}
};
