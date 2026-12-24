<?php

use App\Support\Audit\Audit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Otelin Fidelio ayarı (Setup → Global Settings → Policies 6, ekran görüntüsü 24.12.2026): depozito Automatic ("Disable deposit for
 * existing reservations" kapalı), iptal Ask ("Cancellation Amount"), no-show Do nothing ("No Show amount"). Ayar canlıda daha önce
 * kaydedildiyse varsayılanın değişmesi etkisiz kalır: değer burada otelinkine getirilir, değişen her ayar denetim kaydına yazılır.
 * Eski "gece kapanışı no-show cezası" ayarı (billing.night_audit_no_show_penalty) kalkar: tek ayar policies.no_show_action.
 * Yeniden çalışırsa değişen bir şey olmadığından kayıt yazılmaz.
 */
return new class extends Migration
{
    private const HOTEL = ['deposit_action' => 'automatic', 'deposit_disable_existing' => false, 'cancellation_action' => 'ask',
        'cancellation_text' => 'Cancellation Amount', 'no_show_action' => 'none', 'no_show_text' => 'No Show amount'];

    public function up(): void
    {
        foreach (DB::table('pms_properties')->pluck('id') as $pid) {
            $pid = (int) $pid;
            $row = DB::table('pms_settings')->where('property_id', $pid)->where('key', 'global.policies')->first(['id', 'value']);
            $stored = $row ? (array) json_decode((string) $row->value, true) : [];
            $changed = array_filter(self::HOTEL, fn ($v, $k) => ! array_key_exists($k, $stored) || $stored[$k] !== $v, ARRAY_FILTER_USE_BOTH);
            if ($changed) {
                $value = json_encode(array_replace($stored, self::HOTEL));
                $row ? DB::table('pms_settings')->where('id', $row->id)->update(['value' => $value, 'updated_at' => now()])
                    : DB::table('pms_settings')->insert(['property_id' => $pid, 'key' => 'global.policies', 'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
                Audit::record('settings', $pid, 'updated', array_intersect_key($stored, $changed) ?: null, $changed,
                    'global.policies (Fidelio Policies 6, 24.12.2026)', $pid, 'migration');
            }
            $billing = DB::table('pms_settings')->where('property_id', $pid)->where('key', 'global.billing')->first(['id', 'value']);
            $value = $billing ? (array) json_decode((string) $billing->value, true) : [];
            if (array_key_exists('night_audit_no_show_penalty', $value)) {
                $old = $value['night_audit_no_show_penalty'];
                unset($value['night_audit_no_show_penalty']);
                DB::table('pms_settings')->where('id', $billing->id)->update(['value' => json_encode($value), 'updated_at' => now()]);
                Audit::record('settings', $pid, 'updated', ['night_audit_no_show_penalty' => $old], null,
                    'global.billing: policies.no_show_action ile değişti', $pid, 'migration');
            }
        }
    }

    public function down(): void
    {
        // Geri alınacak bir şey yok: önceki değerler denetim kaydında.
    }
};
