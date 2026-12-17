<?php

namespace App\Console\Commands;

use App\Domain\Core\Services\AttachmentService;
use App\Domain\Reservations\Support\ReservationOptions;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** KVKK (SORU-19/5): saklama süresi dolan kimlik / pasaport eklerini diskten siler (önce --dry-run ile sayıya bakın). Ayar varsayılan kapalı. */
class PurgeAttachments extends Command
{
    protected $signature = 'pms:purge-attachments {--days= : Saklama süresi (gün); boşsa Rezervasyon seçeneklerindeki değer} {--dry-run : Yalnız say, silme}';

    protected $description = 'Saklama süresi dolan kimlik / pasaport eklerini fiziksel olarak siler (KVKK)';

    public function handle(AttachmentService $attachments): int
    {
        $total = 0;
        foreach (DB::table('pms_properties')->get(['id', 'current_business_date']) as $p) {
            $days = (int) ($this->option('days') ?: (ReservationOptions::get((int) $p->id)['identity_attachment_retention_days'] ?? 0));
            if ($days < 1) {
                $this->line("Tesis {$p->id}: kimlik eki saklama süresi ayarlanmamış, atlandı.");

                continue;
            }
            $rows = $attachments->retentionCandidates((int) $p->id, $days, CarbonImmutable::parse($p->current_business_date));
            $this->info('Tesis '.$p->id.': '.count($rows)." kimlik eki ({$days} günden eski).");
            if ($this->option('dry-run')) {
                continue;
            }
            foreach ($rows as $row) {
                $attachments->purge($row, "KVKK saklama süresi {$days} gün");
                $total++;
            }
        }
        $this->info("Silinen: {$total}");

        return self::SUCCESS;
    }
}
