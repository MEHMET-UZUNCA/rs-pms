<?php

namespace App\Console\Commands;

use App\Domain\NightAudit\Services\DailyStatistics;
use App\Domain\NightAudit\Services\DimensionStatistics;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Geçmiş günlerin istatistik boyutlarını (market, kaynak, fiyat kodu, uyruk, acenta, şirket) ve oda tipi satırlarını pms_daily_statistics'e
 * yazar (docs/03). Yalnız verisi olan günler (yazılmış gece ya da gelir kaydı). Oda tipi satırları gece kapanışıyla aynı kodla
 * (DailyStatistics, HATA-131: toplanınca toplam satırını verir); toplam satırına dokunmaz. Satırı olan gün --overwrite ile yeniden yazılır.
 *   php artisan pms:statistics-backfill                                  eksik günleri doldurur (ilk yazılmış geceden iş gününün bir öncesine)
 *   php artisan pms:statistics-backfill --from=2026-12-01 --overwrite    aralığı yeniden hesaplar
 *   php artisan pms:statistics-backfill --overwrite --totals             toplam satırını ve günlük geliri (pms_daily_revenue) de kayıtlardan
 *                                                                        yeniden yazar (Varsayılan: dokunmaz); yalnız gece kapanışı tamamlanmış günler
 */
class StatisticsBackfill extends Command
{
    protected $signature = 'pms:statistics-backfill
        {--property= : Tesis kodu (boşsa bütün tesisler)}
        {--from= : Başlangıç günü (boşsa ilk yazılmış gece / kayıt günü)}
        {--to= : Bitiş günü (en çok iş gününün bir öncesi)}
        {--overwrite : Boyut satırı olan günleri de yeniden hesapla}
        {--totals : --overwrite ile: toplam satırını ve günlük geliri de gelir kayıtlarından / gecelerden yeniden yaz (varsayılan: dokunulmaz)}';

    protected $description = 'Geçmiş günlerin oda tipi, market / kaynak / fiyat kodu / uyruk / acenta / şirket istatistiklerini yazar';

    public function handle(DimensionStatistics $statistics, DailyStatistics $daily): int
    {
        // Düşük f: toplam satırı (geçmiş) yalnız açıkça istenince, --overwrite ile yeniden yazılır
        $totals = (bool) $this->option('totals');
        if ($totals && ! $this->option('overwrite')) {
            $this->error('--totals yalnız --overwrite ile kullanılır (toplam satırı geçmişte sessizce değişmesin).');

            return self::FAILURE;
        }
        $properties = DB::table('pms_properties')->when($this->option('property'), fn ($q, $c) => $q->where('code', $c))->get(['id', 'code', 'current_business_date']);
        foreach ($properties as $property) {
            $last = CarbonImmutable::parse($property->current_business_date)->subDay();
            $first = collect([DB::table('pms_reservation_nights')->where('property_id', $property->id)->where('status', 'posted')->min('stay_date'),
                DB::table('pms_postings')->where('property_id', $property->id)->whereNotNull('reservation_id')->min('business_date')])->filter()->min();
            $from = $this->option('from') ? CarbonImmutable::parse($this->option('from')) : ($first ? CarbonImmutable::parse($first) : null);
            $to = $this->option('to') ? CarbonImmutable::parse($this->option('to'))->min($last) : $last;
            if (! $from || $from->gt($to)) {
                $this->line("{$property->code}: yazılacak gün yok.");

                continue;
            }
            [$written, $skipped] = [0, 0];
            $noAudit = [];
            // Düşük i: toplam satırı / günlük gelir yalnız gece kapanışı tamamlanmış günde (ilk kapanıştan önceki gün yaratılmaz; Fidelio günleri ayrı yoldan)
            $closed = $totals ? DB::table('pms_night_audit_runs')->where('property_id', $property->id)->where('status', 'completed')
                ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])->pluck('business_date')
                ->map(fn ($d) => substr((string) $d, 0, 10))->flip() : collect();
            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                $date = $day->toDateString();
                $have = fn (array $dimensions) => DB::table('pms_daily_statistics')->where('property_id', $property->id)->where('business_date', $date)
                    ->whereIn('dimension', $dimensions)->exists();
                $dimensions = $this->option('overwrite') || ! $have(DimensionStatistics::DIMENSIONS);
                $roomTypes = $this->option('overwrite') || ! $have(['room_type']);
                if (! ($dimensions || $roomTypes) || ! $statistics->hasData((int) $property->id, $date)) {
                    $skipped++;

                    continue;
                }
                $dayTotals = $totals && $closed->has($date);
                if ($totals && ! $dayTotals) {
                    $noAudit[] = $day->format('d.m.Y');
                }
                DB::transaction(function () use ($statistics, $daily, $property, $date, $dimensions, $roomTypes, $dayTotals) {
                    if ($dayTotals) {
                        // Manager raporu ile Daily Revenue aynı kayıt kümesinden (Suite8)
                        $daily->writeRevenue((int) $property->id, $date);
                    }
                    if ($roomTypes) {
                        // HATA-131: toplam satırına yalnız --totals ile dokunulur (aynı kod: oda tipleri toplanınca toplamı verir)
                        $daily->write((int) $property->id, $date, withTotal: $dayTotals);
                    }
                    if ($dimensions) {
                        $statistics->write((int) $property->id, $date);
                    }
                });
                if (++$written % 100 === 0) {
                    Log::info("pms:statistics-backfill {$property->code}: {$written} gün, son {$date}");
                }
            }
            if ($noAudit) {
                $this->warn("{$property->code}: gece kapanışı tamamlanmamış günlerde toplam satırı ve günlük gelir yazılmadı: ".implode(', ', $noAudit));
            }
            $this->info($msg = "{$property->code}: {$written} gün yazıldı, {$skipped} gün atlandı ({$from->toDateString()} – {$to->toDateString()}).");
            Log::info('pms:statistics-backfill '.$msg);
        }

        return self::SUCCESS;
    }
}
