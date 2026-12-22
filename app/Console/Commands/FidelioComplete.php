<?php

namespace App\Console\Commands;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Sync\FidelioCompletion;
use App\Domain\Migration\Sync\FidelioRequests;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Tamamlama imleci (Ayarlar → Fidelio aktarımı → Tamamlama): aktarılmış profillere kimlik bildirimi, bağ ve kart view'larını ekler.
 * Zamanlayıcı her dakika çağırır; imleç çalışıyorsa bir parti (ayrı süreçte, aktarımla aynı kilit). --start / --pause / --resume /
 * --restart durumu değiştirir. docs/06-fidelio-gecis.md §6.10.
 */
class FidelioComplete extends Command
{
    protected $signature = 'pms:fidelio-complete {--property= : Tesis kodu} {--start} {--pause} {--resume} {--restart}
        {--batch= : Parti büyüklüğü (profil)}';

    protected $description = 'Aktarılmış Fidelio profillerine kimlik bildirimi, bağ ve kart bilgilerini parti parti ekler';

    public function handle(FidelioCompletion $completion, FidelioRequests $requests): int
    {
        $action = collect(FidelioCompletion::ACTIONS)->first(fn ($a) => $this->option($a));
        $batch = $this->option('batch') !== null ? (int) $this->option('batch') : null;
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id');
        foreach ($properties as $propertyId) {
            $propertyId = (int) $propertyId;
            if ($action === null && $batch !== null) {
                $this->error('--batch yalnız --start, --resume ya da --restart ile verilir.');

                return self::FAILURE;
            }
            if ($action !== null) {
                $s = $completion->control($propertyId, $action, null, $batch);
                $this->line(__('pms.fidelio_completion.states.'.$s['status']).' — '.$s['batch']);
                if ($action === 'pause') {
                    continue;
                }
            }
            if ($completion->state($propertyId)['status'] !== 'running') {
                continue;
            }
            $req = $requests->runNow($propertyId, 'complete');
            $r = (array) json_decode((string) $req->result, true);
            $s = $completion->state($propertyId);
            $this->line(now()->format('Y-m-d H:i:s').' '.__('pms.fidelio_completion.states.'.$s['status']).": partide {$s['last_rows']}, toplam {$s['processed']},"
                ." doldurulan {$s['filled']}, TC {$s['tc_added']}, bağ {$s['links_added']}, kart {$s['cards_added']}"
                .($req->status === 'failed' ? ' — '.MigrationNote::render((string) $req->error) : ($r === [] ? ' ('.__('pms.fidelio_sync.request_states.'.$req->status).')' : '')));
            if ($req->status === 'failed') {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
