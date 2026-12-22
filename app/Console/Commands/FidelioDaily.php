<?php

namespace App\Console\Commands;

use App\Domain\Migration\Daily\FidelioDailyService;
use App\Domain\Migration\Sync\FidelioRequests;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * Fidelio günlük toplamları ve kurları (docs/06 §6.9). Seçeneksiz: ileri bir yıl, sonra geçmiş; geçmiş bitene kadar turlar, aralarda bir
 * dakikadan uzun bekler (zamanlayıcının canlı eşitlemesi kilidi alabilsin). Her tur ayrı süreçte, istek kaydıyla (ekrandaki düğmeyle aynı yol).
 */
class FidelioDaily extends Command
{
    protected $signature = 'pms:fidelio-daily {--from= : İlk gün (YYYY-AA-GG)} {--to= : Son gün, en çok 93 gün} {--property= : Tesis kodu}
        {--scheduled : Zamanlayıcı: gece okuması (son 31 gün + 365 gün ileri), gerekiyorsa tek tur}';

    protected $description = 'Fidelio günlük toplamlarını ve kurlarını okur (yalnız karşılaştırma ve kur arşivi)';

    public function handle(FidelioRequests $requests): int
    {
        if ($this->option('scheduled')) {
            return $this->nightly($requests);
        }
        $range = null;
        if ($this->option('from') || $this->option('to')) {
            $dates = array_map(fn ($o) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->option($o)) && strtotime((string) $this->option($o)) ? CarbonImmutable::parse($this->option($o)) : null, ['from', 'to']);
            if (! $dates[0] || ! $dates[1] || $dates[1]->lt($dates[0]) || $dates[0]->diffInDays($dates[1]) >= FidelioDailyService::MAX_RANGE_DAYS) {
                $this->error('--from ve --to birlikte, YYYY-AA-GG biçiminde ve en çok '.FidelioDailyService::MAX_RANGE_DAYS.' gün olmalı.');

                return self::FAILURE;
            }
            $range = FidelioDailyService::range(...$dates);
        }
        foreach (DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id') as $propertyId) {
            do {
                $r = $requests->runNow((int) $propertyId, 'daily', $range);
                $result = (array) json_decode((string) $r->result, true);
                if ($r->status === 'queued') {
                    $this->line('Başka bir Fidelio işlemi sürüyor; istek sırada, zamanlayıcı çalıştıracak.');
                    break;
                }
                if ($r->status !== 'done') {
                    $this->error('Günlük toplamlar: '.($r->error ?? $r->status));

                    return self::FAILURE;
                }
                $this->line("Günlük toplamlar: {$result['slices']} dilim, {$result['rows']} satır, {$result['rates']} kur".($result['remaining'] ? '; sürüyor' : ''));
                foreach ($result['definition_errors'] ?? [] as $error) {
                    $this->warn('Tanım okunamadı: '.$error);
                }
                if ($result['remaining'] && isset($result['from'], $dates)) {   // kalan aralık yeni istektir
                    $range = FidelioDailyService::range(CarbonImmutable::parse($result['from']), $dates[1]);
                }
                if ($result['remaining']) {
                    Sleep::for(65)->seconds();
                }
            } while ($result['remaining']);
        }

        return self::SUCCESS;
    }

    /** Tek tur; süre yetmezse zamanlayıcının sonraki çağrısı sürdürür (arada kilit boştur). */
    private function nightly(FidelioRequests $requests): int
    {
        $code = self::SUCCESS;
        foreach (DB::table('pms_properties')->where('is_active', true)->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->pluck('id') as $propertyId) {
            if (! FidelioDailyService::nightlyDue((int) $propertyId)) {
                continue;
            }
            $r = $requests->runNow((int) $propertyId, 'daily', FidelioDailyService::NIGHTLY);
            if ($r->status === 'failed') {
                app(FidelioDailyService::class)->nightlyFailed((int) $propertyId);
                $this->error('Günlük toplamlar: '.$r->error);
                $code = self::FAILURE;
            }
        }

        return $code;
    }
}
