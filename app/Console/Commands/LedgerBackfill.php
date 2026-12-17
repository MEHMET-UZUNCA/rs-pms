<?php

namespace App\Console\Commands;

use App\Domain\NightAudit\Services\LedgerBalanceService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Geçmiş günlerin defter bakiyelerini (misafir, depozito, cari) pms_ledger_balances'e yazar (Suite8 Trial Balance).
 *   php artisan pms:ledger-backfill                     eksik günleri doldurur (ilk kayıt gününden iş gününün bir öncesine)
 *   php artisan pms:ledger-backfill --from=2026-12-01 --overwrite   aralığı yeniden hesaplar (eski satırların üzerine yazar)
 */
class LedgerBackfill extends Command
{
    protected $signature = 'pms:ledger-backfill
        {--property= : Tesis kodu (boşsa bütün tesisler)}
        {--from= : Başlangıç günü (boşsa ilk kayıt günü)}
        {--to= : Bitiş günü (en çok iş gününün bir öncesi)}
        {--overwrite : Var olan gün bakiyelerini yeniden hesapla}';

    protected $description = 'Geçmiş günlerin misafir / depozito / cari defter bakiyelerini yazar';

    public function handle(LedgerBalanceService $ledgers): int
    {
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->get(['id', 'code', 'current_business_date']);
        foreach ($properties as $property) {
            $last = CarbonImmutable::parse($property->current_business_date)->subDay();
            $first = collect([DB::table('pms_postings')->where('property_id', $property->id)->min('business_date'),
                DB::table('pms_ar_invoices')->where('property_id', $property->id)->min('business_date'),
                DB::table('pms_ar_payments')->where('property_id', $property->id)->min('business_date')])->filter()->min();
            $from = $this->option('from') ? CarbonImmutable::parse($this->option('from')) : ($first ? CarbonImmutable::parse($first) : null);
            $to = $this->option('to') ? CarbonImmutable::parse($this->option('to'))->min($last) : $last;
            if (! $from || $from->gt($to)) {
                $this->line("{$property->code}: yazılacak gün yok.");

                continue;
            }
            $written = 0;
            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                $date = $day->toDateString();
                $have = DB::table('pms_ledger_balances')->where('property_id', $property->id)->where('business_date', $date)->pluck('ledger')->all();
                if (! $this->option('overwrite') && ! array_diff(LedgerBalanceService::LEDGERS, $have)) {
                    continue;
                }
                foreach (LedgerBalanceService::LEDGERS as $ledger) {
                    if ($this->option('overwrite') || ! in_array($ledger, $have, true)) {
                        $row = $ledgers->compute((int) $property->id, $date, $ledger);
                        DB::table('pms_ledger_balances')->updateOrInsert(['property_id' => $property->id, 'business_date' => $date, 'ledger' => $ledger],
                            $row + ['created_at' => now(), 'updated_at' => now()]);
                    }
                }
                if (++$written % 100 === 0) {   // büyük veride ilerleme (migration'dan çağrılınca da görünsün)
                    Log::info("pms:ledger-backfill {$property->code}: {$written} gün, son {$date}");
                }
            }
            $this->info($msg = "{$property->code}: {$written} gün yazıldı ({$from->toDateString()} – {$to->toDateString()}).");
            Log::info('pms:ledger-backfill '.$msg);
        }

        return self::SUCCESS;
    }
}
