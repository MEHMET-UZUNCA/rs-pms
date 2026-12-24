<?php

use App\Support\Audit\Audit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Suite8 Reservation 2 → Exchange rates (ContractExchangeRate): rezervasyonun sözleşme kuru tarihi ve yenileme ayarı (rezervasyon > fiyat
 * kodu > genel ayar). Boş = üst düzeyden. Fiyat kodunun "girişte yenile"si var olan refresh_exchange_at_checkin sütunudur. Var olan rezervasyonlar (Varsayılan): RS PMS'te açılmış ve içerideki rezervasyonun sözleşme
 * tarihi girişinin iş günü (Not automatic: giriş günü kuru); gelmemiş olanınki boş (girişte yazılır, o güne dek günün kuru). Fidelio'dan
 * aktarılmış rezervasyonda boş kalır: gecelerin aktarılmış kuru (EXCHANGERATE) korunur. Otelin Fidelio ayarı (24.12.2026): girişte
 * yenile açık, yöntem Not automatic; canlıda kaydedilmiş değer buna getirilir (denetim kaydıyla). Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    private const OVERRIDES = ['fx_refresh_at_check_in', 'fx_refresh_method', 'fx_refresh_value', 'fx_refresh_day'];

    public function up(): void
    {
        foreach (['pms_reservations', 'pms_rate_codes'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if ($table === 'pms_reservations' && ! Schema::hasColumn($table, 'fx_contract_date')) {
                    $t->date('fx_contract_date')->nullable();
                }
                if ($table === 'pms_reservations' && ! Schema::hasColumn($table, 'fx_refresh_at_check_in')) {   // fiyat kodunda: refresh_exchange_at_checkin
                    $t->boolean('fx_refresh_at_check_in')->nullable();
                }
                if (! Schema::hasColumn($table, 'fx_refresh_method')) {
                    $t->string('fx_refresh_method', 30)->nullable();
                }
                if (! Schema::hasColumn($table, 'fx_refresh_value')) {
                    $t->unsignedSmallInteger('fx_refresh_value')->nullable();
                }
                if (! Schema::hasColumn($table, 'fx_refresh_day')) {
                    $t->unsignedTinyInteger('fx_refresh_day')->nullable();
                }
            });
        }
        DB::table('pms_reservations')->where('status', 'in_house')->whereNull('legacy_id')->whereNull('fx_contract_date')
            ->update(['fx_contract_date' => DB::raw('COALESCE(check_in_business_date, arrival_date)')]);

        $hotel = ['refresh_at_check_in' => true, 'refresh_method' => 'not_automatic'];
        foreach (DB::table('pms_properties')->pluck('id') as $pid) {
            $pid = (int) $pid;
            $row = DB::table('pms_settings')->where('property_id', $pid)->where('key', 'global.exchange')->first(['id', 'value']);
            $stored = $row ? (array) json_decode((string) $row->value, true) : [];
            $changed = array_filter($hotel, fn ($v, $k) => ! array_key_exists($k, $stored) || $stored[$k] !== $v, ARRAY_FILTER_USE_BOTH);
            if ($changed) {
                $value = json_encode(array_replace($stored, $hotel));
                $row ? DB::table('pms_settings')->where('id', $row->id)->update(['value' => $value, 'updated_at' => now()])
                    : DB::table('pms_settings')->insert(['property_id' => $pid, 'key' => 'global.exchange', 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
                Audit::record('settings', $pid, 'updated', array_intersect_key($stored, $changed) ?: null, $changed,
                    'global.exchange (Fidelio Reservation 2, 24.12.2026)', $pid, 'migration');
            }
        }
    }

    public function down(): void
    {
        Schema::table('pms_reservations', fn (Blueprint $t) => $t->dropColumn(['fx_contract_date', ...self::OVERRIDES]));
        Schema::table('pms_rate_codes', fn (Blueprint $t) => $t->dropColumn(['fx_refresh_method', 'fx_refresh_value', 'fx_refresh_day']));
    }
};
