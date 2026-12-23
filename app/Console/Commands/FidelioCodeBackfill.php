<?php

namespace App\Console\Commands;

use App\Domain\Migration\LegacyCodeBackfill;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Eksik kod sonradan açılınca / tanımlanınca önceden aktarılmış kayıtların boş VIP / kanal alanını ham kayıttan tamamlar (LegacyCodeBackfill;
 * Fidelio'ya gitmez). Zamanlayıcı her dakika çağırır; iş yoksa bir şey yapmaz. --restart: çözülmüş bütün kodlarla baştan tarar.
 * docs/06-fidelio-gecis.md §6.6 (Eksik kodlar).
 */
class FidelioCodeBackfill extends Command
{
    protected $signature = 'pms:fidelio-code-backfill {--property= : Tesis kodu} {--restart : Çözülmüş bütün kodlarla baştan tara}';

    protected $description = 'Sonradan açılan Fidelio kodlarını (VIP, kanal) önceden aktarılmış profil ve rezervasyonlara ham kayıttan yazar';

    public function handle(LegacyCodeBackfill $backfill): int
    {
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id');
        foreach ($properties as $propertyId) {
            $propertyId = (int) $propertyId;
            $s = LegacyCodeBackfill::check($propertyId, (bool) $this->option('restart'));
            if ($s['status'] !== 'running') {
                continue;
            }
            if (! $this->option('restart') && ! $this->option('property') && LegacyCodeBackfill::$startDelaySeconds > 0) {
                sleep(LegacyCodeBackfill::$startDelaySeconds);   // zamanlayıcı: aynı dakikadaki aktarım partisi / eşitleme önce
            }
            $s = $backfill->run($propertyId);
            $this->line(now()->format('Y-m-d H:i:s').' '.($s === null ? __('pms.migration.missing.backfill.busy')
                : __('pms.migration.missing.backfill.cli', ['status' => __('pms.migration.missing.backfill.states.'.$s['status']),
                    'profiles' => $s['filled']['profiles'], 'reservations' => $s['filled']['reservations'], 'kept' => $s['kept']['profiles'] + $s['kept']['reservations']])
                .($s['last_error'] ? ' — '.$s['last_error'] : '')));
        }

        return self::SUCCESS;
    }
}
