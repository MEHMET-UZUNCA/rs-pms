<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Otelin Fidelio'daki ödeme dövizleri ayrı satır: EUP "Pay Euro", USP "Pay US Dollar" (2 hane; EUR / USD'ye çevrilmez, kendi kurları
 * olabilir). Dış çıktılar için bankadaki karşılığı kur kuralında (source_currency_code EUR / USD; kural yoksa elle kurlu, otomatik
 * değil) durur. Yeniden çalıştırılabilir; var olan satıra ve kurala dokunulmaz. Geri alma yalnız kullanılmayanı siler.
 */
return new class extends Migration
{
    public const CURRENCIES = [['EUP', 'Pay Euro', '€', 14, 'EUR'], ['USP', 'Pay US Dollar', '$', 15, 'USD']];

    public function up(): void
    {
        if (! Schema::hasTable('pms_currencies')) {
            return;
        }
        foreach (self::CURRENCIES as [$code, $name, $symbol, $sort, $iso]) {
            if (! DB::table('pms_currencies')->where('code', $code)->exists()) {
                DB::table('pms_currencies')->insert(['code' => $code, 'short_code' => $code, 'name' => $name, 'symbol' => $symbol, 'decimals' => 2,
                    'is_active' => true, 'sort' => $sort, 'legacy_id' => null, 'created_at' => now(), 'updated_at' => now()]);
            }
            foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
                $rule = ['property_id' => $propertyId, 'currency_code' => $code];
                if (! DB::table('pms_exchange_rate_rules')->where($rule)->exists()) {
                    DB::table('pms_exchange_rate_rules')->insert($rule + ['source_currency_code' => $iso, 'is_auto' => false, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::CURRENCIES as [$code]) {
            $used = collect(['pms_exchange_rates', 'pms_postings', 'pms_reservations'])->contains(fn ($t) => Schema::hasTable($t)
                && collect(Schema::getColumnListing($t))->intersect(['currency_code', 'foreign_currency'])->contains(fn ($c) => DB::table($t)->where($c, $code)->exists()));
            if (! $used) {
                DB::table('pms_exchange_rate_rules')->where('currency_code', $code)->delete();
                DB::table('pms_currencies')->where('code', $code)->delete();
            }
        }
    }
};
