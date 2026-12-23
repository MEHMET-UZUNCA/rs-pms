<?php

namespace App\Console\Commands;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Center\ReconciliationService;
use App\Domain\Migration\Sync\FidelioBalancesGate;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fidelio veritabanından (ODBC) parti parti, yeniden eskiye aktarım — Ayarlar → Fidelio aktarımı. Zamanlayıcı her dakika çağırır;
 * otomatik açık, varlık etkin, aralığı dolmuş ve sessiz penceresi açıksa tek parti aktarır (aynı anda tek parti, kilitli).
 * --next: ayarları beklemeden şimdi bir parti (--entity ile varlık). docs/06-fidelio-gecis.md §6.6.
 */
class FidelioSync extends Command
{
    protected $signature = 'pms:fidelio-sync {--next : Aralığı ve otomatik ayarı beklemeden şimdi bir parti aktar} {--entity= : profiles / reservations}
        {--property= : Tesis kodu} {--balances : Geçiş gecesi: içerideki misafirlerin açık bakiyelerini aktar}';

    protected $description = 'Fidelio profillerini ve rezervasyonlarını veritabanından küçük partilerle, yeniden eskiye aktarır';

    public function handle(FidelioSyncService $sync): int
    {
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id');
        foreach ($properties as $propertyId) {
            $propertyId = (int) $propertyId;
            if ($this->option('balances')) {   // ayrı süreçte, kesin sınır ve kilit altında (ekrandaki düğmeyle aynı yol)
                if ($why = app(FidelioBalancesGate::class)->message($propertyId)) {   // yalnız geçiş gecesi (docs/28 §28.8)
                    $this->error('Bakiye: '.$why);

                    return self::FAILURE;
                }
                $req = app(FidelioRequests::class)->runNow($propertyId, 'balances');
                $r = (array) json_decode((string) $req->result, true);
                if ($req->status !== 'done') {
                    $this->error('Bakiye: '.($req->error !== null ? MigrationNote::render((string) $req->error) : __('pms.fidelio_sync.request_states.'.$req->status)));   // kodlu not ekranın dilinde

                    return self::FAILURE;
                }
                $this->line("Bakiye: {$r['windows']} pencere, {$r['posted']} devir kaydı, Fidelio {$r['fidelio_balance']}, aktarılan {$r['imported_balance']}, hatalı {$r['failed']}");
                if (($r['skipped_reservations'] ?? 0) > 0) {   // atlanan devir ayrı (eşitlik bunu içermez)
                    $this->warn(__('pms.fidelio_sync.balances_skipped', ['n' => $r['skipped_reservations'], 'base' => $r['base'] ?? 'TRY',
                        'amounts' => ReconciliationService::amounts((array) ($r['fidelio_balance_skipped'] ?? []))])
                        .(($r['skipped_posted_before'] ?? 0) > 0 ? ' '.__('pms.fidelio_sync.balances_skipped_posted', ['n' => $r['skipped_posted_before']]) : ''));
                }

                continue;
            }
            if ($this->option('next')) {
                $entity = $this->option('entity') ?: $sync->cursors($propertyId)->first(fn ($c) => $c->status !== 'done')?->entity;
                if ($entity && $sync->blockedBy($propertyId, (string) $entity) !== null) {
                    $this->error(__('pms.fidelio_sync.order_'.$entity));

                    return self::FAILURE;
                }
                $c = $entity ? $sync->runIsolated($propertyId, (string) $entity) : null;
                if (! $entity) {
                    $this->line('Aktarılacak varlık kalmadı.');
                } elseif (! $c) {
                    $this->line('Başka bir parti sürüyor.');
                }
            } else {
                $sync->beat($propertyId);   // zamanlayıcı nabzı: ekran yoksa uyarır
                $done = app(FidelioRequests::class)->process($propertyId);   // ekranın bıraktığı istekler (ayrı süreç, kesin sınır)
                $c = $done ? null : $sync->runDue($propertyId);
            }
            if ($c) {
                $this->line(now()->format('Y-m-d H:i:s')." {$c->entity} ({$c->phase}): {$c->status}, partide {$c->last_rows}, toplam {$c->processed}, yeni {$c->created},"
                    ." güncellenen {$c->updated}, hatalı {$c->failed}, ".round(((int) $c->last_duration_ms) / 1000, 1).' sn'.($c->last_error ? ' — '.$c->last_error : ''));
                if ($c->last_error && $c->failures_in_row > 0) {
                    return self::FAILURE;
                }
            }
        }

        return self::SUCCESS;
    }
}
