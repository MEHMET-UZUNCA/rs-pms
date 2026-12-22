<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * EUP / USP kur kuralı 1. yayında elle ve yuvarlamasız açıldı (2026_12_28_240000 ve seeder). Fidelio'daki gibi otomatik olur: bankanın
 * EUR / USD döviz satış kuru, 2 ondalık, üç oran 0. Yalnız personelin dokunmadığı kural değişir: kaydeden yok, açıldıktan sonra hiç
 * değişmemiş ve değerleri açıldığı gibi. Yeniden çalıştırılabilir (değişen kural bir daha bulunmaz).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['EUP' => 'EUR', 'USP' => 'USD'] as $code => $bank) {
            $rules = DB::table('pms_exchange_rate_rules')->where('currency_code', $code)->where('source_currency_code', $bank)->where('is_auto', false)
                ->whereNull('updated_by')->whereNull('round_decimals')
                ->where('rate_margin_pct', 0)->where('cash_margin_pct', 0)->where('ratecode_margin_pct', 0)
                ->get(['id', 'created_at', 'updated_at'])
                // Kaydeden kullanıcı silinince updated_by boşalır: değişiklik zamanı da aranır (açılıştaki iki now() saniye sınırına denk gelebilir)
                ->filter(fn ($r) => abs(strtotime((string) $r->updated_at) - strtotime((string) $r->created_at)) <= 2);
            DB::table('pms_exchange_rate_rules')->whereIn('id', $rules->pluck('id')->all())
                ->update(['is_auto' => true, 'base' => 'forex_sell', 'round_decimals' => 2, 'updated_at' => now()]);
        }
    }

    /** Kural geri çevrilmez: otomatik kurlar bu kurala göre yazılmış olabilir; ekrandan elleye alınır. */
    public function down(): void {}
};
