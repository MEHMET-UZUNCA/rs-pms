<?php

use App\Support\Defaults\MarketCodes;
use App\Support\Defaults\VipLevels;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio Cashiering → Petty Cash kodları ve Marketing Info → Micros Discounts (Oracle indirimleri) tabloları.
 * Pazar grupları Fidelio kodlarına döner (AGN→AGT, COR→CRP, FOR→FOO, HCP→HUC; "Other" yok), VIP kodları Fidelio'daki 1–6 olur.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['pms_petty_cash_codes', 'pms_pos_discounts'] as $name) {
            if (! Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table) {
                    $table->id();
                    $table->foreignId('property_id')->constrained('pms_properties');
                    $table->string('code', 10);
                    $table->string('name', 100);
                    $table->unsignedSmallInteger('sort')->default(0);
                    $table->boolean('is_active')->default(true);
                    $table->timestamps();
                    $table->unique(['property_id', 'code']);
                });
            }
        }

        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            foreach (['AGN' => 'AGT', 'COR' => 'CRP', 'FOR' => 'FOO', 'HCP' => 'HUC'] as $old => $new) {
                $exists = DB::table('pms_market_groups')->where('property_id', $propertyId)->where('code', $new)->exists();
                if (! $exists) {
                    DB::table('pms_market_groups')->where('property_id', $propertyId)->where('code', $old)->update(['code' => $new, 'updated_at' => now()]);
                }
            }
            MarketCodes::reset((int) $propertyId);
            VipLevels::reset((int) $propertyId);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_pos_discounts');
        Schema::dropIfExists('pms_petty_cash_codes');
    }
};
