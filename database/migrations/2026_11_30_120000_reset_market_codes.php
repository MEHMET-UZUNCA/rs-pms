<?php

use App\Support\Defaults\MarketCodes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Pazar grupları ve kodları otelin Fidelio listesine döner (bir kez); listede olmayanlar pasif olur, silinmez. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            MarketCodes::reset((int) $propertyId);
        }
    }

    public function down(): void {}
};
