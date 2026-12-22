<?php

namespace App\Console\Commands;

use App\Domain\Migration\Center\LiveSyncService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Sync\FidelioRequests;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Paralel dönem canlı eşitlemesi (Geçiş Merkezi → Canlı durum eşitlemesi). Zamanlayıcı her dakika çağırır; modül açıksa ve aralık
 * dolduysa eski PMS'teki misafir hareketlerini RS PMS'e işler. --now: aralığı beklemeden (kip ve modül kuralı yine geçerli). docs/18-gecis-merkezi.md §3.
 */
class MigrationLiveSync extends Command
{
    protected $signature = 'pms:migration-live {--now : Aralığı beklemeden şimdi eşitle} {--property= : Tesis kodu}';

    protected $description = 'Eski PMS\'teki giriş, çıkış, oda değişimi ve iptalleri RS PMS\'e işler (paralel dönem)';

    public function handle(LiveSyncService $live): int
    {
        $failed = false;
        foreach (DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id') as $propertyId) {
            // --now yalnız aralığı atlar: kip (veri aktarımı / paralel) ve modül açık olmalı; geçiş bittiyse ya da kapalıysa çalışmaz (HATA-32)
            // Ayrı süreçte, kesin süre sınırı ve aktarım kilidi altında (ekrandaki "Şimdi eşitle" ile aynı yol, docs/06 §6.6)
            $r = null;
            if ($this->option('now') ? MigrationSettings::for((int) $propertyId)->active('live_sync') : $live->due((int) $propertyId)) {
                $req = app(FidelioRequests::class)->runNow((int) $propertyId, 'live');
                $r = (array) json_decode((string) $req->result, true) + ['read' => 0, 'applied' => 0, 'imported' => 0, 'kept_manual' => 0, 'failed' => 0];
                if ($req->status === 'queued') {
                    $r['busy'] = 1;
                } elseif ($req->status === 'failed' && ! isset($r['error'])) {
                    $r['error'] = (string) $req->error;
                }
            }
            if ($r === null) {
                if ($this->option('now')) {   // elle istenip çalışmadıysa sessiz geçmesin
                    $this->line(now()->format('Y-m-d H:i:s').' eşitleme yapılmadı: kip/modül kapalı');
                } elseif ($this->output->isVerbose()) {
                    $this->line('Eşitleme kapalı ya da aralık dolmadı.');
                }

                continue;
            }
            $this->line(now()->format('Y-m-d H:i:s')." okunan {$r['read']}, işlenen {$r['applied']}, yeni {$r['imported']}, elle korunan {$r['kept_manual']}, elle sonrası işlenen ".($r['applied_after_manual'] ?? 0).', işaretlenen '.($r['flagged'] ?? 0).", hatalı {$r['failed']}, oda bekleyen ".($r['waiting'] ?? 0)
                .(isset($r['error']) ? ' — '.$r['error'] : '').(isset($r['busy']) ? ' — Fidelio aktarım partisi sürüyor, sonraki tura kaldı' : ''));
            $failed = $failed || isset($r['error']);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
