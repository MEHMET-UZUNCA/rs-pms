<?php

namespace App\Console\Commands;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\Sync\FidelioFolioArchive;
use App\Domain\Migration\Sync\FidelioRequests;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Folyo arşivi imleci (Ayarlar → Fidelio aktarımı → Folyo arşivi): Fidelio'nun bütün folyo hareketlerini ve gece başına gelirini salt
 * okunur arşive yazar. Zamanlayıcı her dakika çağırır; imleç çalışıyorsa bir pencere (ayrı süreçte, aktarımla aynı kilit). --start /
 * --pause / --resume / --restart durumu değiştirir. docs/06-fidelio-gecis.md §6.11.
 */
class FidelioFolio extends Command
{
    protected $signature = 'pms:fidelio-folio {--property= : Tesis kodu} {--start} {--pause} {--resume} {--restart}
        {--batch= : Pencere başına en çok satır (hareket) / kimlik (gelir)}';

    protected $description = 'Fidelio folyo hareketlerini ve gece gelirini salt okunur arşive parti parti yazar';

    public function handle(FidelioFolioArchive $archive, FidelioRequests $requests): int
    {
        $action = collect(FidelioFolioArchive::ACTIONS)->first(fn ($a) => $this->option($a));
        $batch = $this->option('batch') !== null ? (int) $this->option('batch') : null;
        if ($action === null && $batch !== null) {
            $this->error('--batch yalnız --start, --resume ya da --restart ile verilir.');

            return self::FAILURE;
        }
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id');
        foreach ($properties as $propertyId) {
            $propertyId = (int) $propertyId;
            if ($action !== null) {
                try {
                    $s = $archive->control($propertyId, $action, null, $batch);
                } catch (\InvalidArgumentException $e) {
                    $this->error($e->getMessage());

                    return self::FAILURE;
                }
                $this->line(__('pms.fidelio_folio.states.'.$s['status']).' — '.$s['batch']);
                if ($action === 'pause') {
                    continue;
                }
            }
            if ($archive->state($propertyId)['status'] !== 'running') {
                continue;
            }
            if ($action === null && FidelioFolioArchive::$startDelaySeconds > 0) {   // zamanlayıcı: aynı dakikadaki aktarım / eşitleme önce
                sleep(FidelioFolioArchive::$startDelaySeconds);
            }
            $req = $requests->runNow($propertyId, 'folio');
            $res = (array) json_decode((string) $req->result, true);   // bu çalıştırmanın sonucu; saklı durumdaki sayı önceki turun olabilir (QA av)
            $s = $archive->state($propertyId);
            $p = $archive->progress($propertyId);   // arşivdeki gerçek sayı (tur sayacı değil, QA aq)
            $line = now()->format('Y-m-d H:i:s').' '.__('pms.fidelio_folio.states.'.$s['status']).' ('.__('pms.fidelio_folio.phases.'.$s['phase']).'): '
                .__('pms.fidelio_folio.cli', ['rows' => (int) ($res['rows'] ?? 0), 'postings' => $p['postings'], 'revenue' => $p['revenue']]);
            if ($req->status === 'queued') {   // kilit meşgul: iş çalışmadı, istek sırada
                $line = now()->format('Y-m-d H:i:s').' '.__('pms.fidelio_folio.cli_queued');
            } elseif ($s['status'] === 'paused' && ($blocker = $archive->blocker($propertyId)) !== null) {
                $line .= ' — '.__($blocker);
            } elseif ($req->status === 'failed') {
                $line .= ' — '.MigrationNote::render((string) $req->error);
            } elseif (! empty($res['yielded'])) {
                $line .= ' — '.__('pms.fidelio_folio.yielded');
            }
            $this->line($line);
            if ($req->status === 'failed') {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
