<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * HATA-92 izi: tarih değişikliğinde tek gecenin elle fiyatı diğer gecelere yayılmış olabilir. Henüz yazılmamış (expected), elle fiyatlı
 * (is_overridden), kaynağı "legacy" (HATA-95 öncesi nedensiz kayıt ya da eski PMS), nedeni boş ve gece fiyatı değişikliği denetim kaydında yer almayan geceleri listeler. Bütün gecesi elle
 * fiyatlı ve hiçbir gecesi neden kodlu olmayan (SORU-2 sabit fiyat: kart elle fiyatı / eski PMS eşitlemesi) rezervasyonlar olağandır,
 * listelenmez; sabit fiyatlı olup sonradan tek gecesi değiştirilen rezervasyon listede çıkabilir (gözle kontrol edilir). Yalnız rapor verir;
 * hiçbir kaydı değiştirmez (düzeltme resepsiyonda gece fiyatı ekranından yapılır).
 */
class CheckNightOverrides extends Command
{
    protected $signature = 'pms:check-night-overrides {--dry-run : Yalnız rapor (komut zaten hiçbir kaydı değiştirmez)} {--property= : Tesis kimliği}';

    protected $description = 'Nedensiz ve denetim kaydı olmayan elle fiyatlı gelmemiş geceleri listeler (HATA-92, yalnız rapor)';

    public function handle(): int
    {
        $rows = DB::table('pms_reservation_nights as n')
            ->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('n.status', 'expected')->where('n.is_overridden', true)->where('n.override_source', 'legacy')->whereNull('n.override_reason_code_id')
            ->whereNotIn('r.status', ['cancelled', 'no_show', 'checked_out'])
            ->when($this->option('property'), fn ($q, $p) => $q->where('n.property_id', (int) $p))
            // sabit fiyatlı konaklama (bütün geceler kart / eski PMS fiyatlı) olağan: en az bir gecesi elle fiyatsız ya da gece / pansiyon
            // değişikliği olan rezervasyonlar — HATA-92'de tek gecenin fiyatı bütün gecelere nedensiz yayılmıştı
            ->whereExists(fn ($q) => $q->from('pms_reservation_nights as o')->whereColumn('o.reservation_id', 'n.reservation_id')
                ->where('o.status', '<>', 'cancelled')->where(fn ($w) => $w->where('o.is_overridden', false)->orWhereIn('o.override_source', ['night', 'board'])))
            ->orderBy('r.confirmation_number')->orderBy('n.stay_date')
            ->get(['r.id', 'r.confirmation_number', 'r.property_id', 'n.stay_date', 'n.amount', 'n.manual_amount']);
        // gece fiyatı değişikliği denetim kaydında (yeni değerler: tarih => tutar) yer alan gece elle değiştirilmiştir, şüpheli değildir
        $audited = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('action', 'night_price_changed')
            ->whereIn('auditable_id', $rows->pluck('id')->unique()->all() ?: [0])->get(['auditable_id', 'new_values'])
            ->flatMap(fn ($a) => array_map(fn ($d) => $a->auditable_id.'|'.$d, array_keys((array) json_decode((string) $a->new_values, true))))
            ->flip();
        $rows = $rows->reject(fn ($r) => $audited->has($r->id.'|'.substr((string) $r->stay_date, 0, 10)))->values();

        if ($rows->isNotEmpty()) {
            $this->table(['Rez. ID', 'Onay no', 'Tesis', 'Gece', 'Tutar', 'Elle fiyat'], $rows->map(fn ($r) => [
                $r->id, $r->confirmation_number, $r->property_id, substr((string) $r->stay_date, 0, 10),
                number_format((float) $r->amount, 2, ',', '.'), number_format((float) $r->manual_amount, 2, ',', '.'),
            ])->all());
        }
        $this->info('Şüpheli gece: '.$rows->count().' ('.$rows->pluck('id')->unique()->count().' rezervasyon). Kayıtlar değiştirilmedi.');

        return self::SUCCESS;
    }
}
