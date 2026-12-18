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
 */
class StatisticsBackfill extends Command
{
    protected $signature = 'pms:statistics-backfill
        {--property= : Tesis kodu (boşsa bütün tesisler)}
        {--from= : Başlangıç günü (boşsa ilk yazılmış gece / kayıt günü)}
        {--to= : Bitiş günü (en çok iş gününün bir öncesi)}
        {--overwrite : Boyut satırı olan günleri de yeniden hesapla}';

    protected $description = 'Geçmiş günlerin oda tipi, market / kaynak / fiyat kodu / uyruk / acenta / şirket istatistiklerini yazar';

    public function handle(DimensionStatistics $statistics, DailyStatistics $daily): int
    {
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
                DB::transaction(function () use ($statistics, $daily, $property, $date, $dimensions, $roomTypes) {
                    if ($roomTypes) {
                        $daily->write((int) $property->id, $date, withTotal: false);   // HATA-131: toplam satırına dokunmaz
                    }
                    if ($dimensions) {
                        $statistics->write((int) $property->id, $date);
                    }
                });
                if (++$written % 100 === 0) {
                    Log::info("pms:statistics-backfill {$property->code}: {$written} gün, son {$date}");
                }
            }
            $this->info($msg = "{$property->code}: {$written} gün yazıldı, {$skipped} gün atlandı ({$from->toDateString()} – {$to->toDateString()}).");
            Log::info('pms:statistics-backfill '.$msg);
        }

        return self::SUCCESS;
    }
}
