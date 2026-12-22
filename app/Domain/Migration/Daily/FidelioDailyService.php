<?php

namespace App\Domain\Migration\Daily;

use App\Domain\Migration\FidelioImporter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Fidelio günlük toplamları (docs/06 §6.9): V8LIVE özet view'ları 31 günlük dilimlerle okunur, satırlar ham haliyle
 * pms_fidelio_daily_totals'ta durur; yeniden okuma aynı satırı günceller. Sıra: bir ay öncesinden 365 gün ileriye, sonra geçmişe doğru
 * (oda sayısı olmayan ilk dilime kadar). Konum pms_settings'te; süre dolarsa ya da bir view hata verirse sonraki çalışma oradan sürer.
 * Aynı turda para birimi / oda tipi tanımları eşlenir ve kurlar yazılır. Okuma her zaman yazma işleminin dışındadır.
 */
class FidelioDailyService
{
    public const KEY = 'fidelio.daily';

    public const SLICE_DAYS = 31;

    public const AHEAD_DAYS = 365;

    /** Bu süreden sonra yeni dilime başlanmaz (sn): aktarım kilidi uzun tutulmaz, canlı eşitleme aksamaz */
    public const BUDGET_SECONDS = 180;

    /** Tek istekte elle seçilen en uzun aralık (gün) */
    public const MAX_RANGE_DAYS = 93;

    /** View → [tarih kolonu, satır kimliği kolonu, satır kodu kolonu, ayrı sütunlar (sütun => Fidelio kolonu)] */
    public const SOURCES = [
        'PRO_YEARVIEW_NEW' => ['WDAT_DATE', null, null, ['rooms' => 'NUMBEROFROOMS', 'beds' => 'NUMBEROFBEDS', 'ooo_rooms' => 'OUTOFORDERROOMS', 'oos_rooms' => 'OUTOFSERVICEROOMS',
            'sold_definite' => 'DEFNOOFROOMS', 'sold_tentative' => 'TENTNOOFROOMS', 'block_definite' => 'DEFBLOCKSUBSTRACT', 'block_tentative' => 'TENTBLOCKSUBSTRACT',
            'arrivals' => 'DEFEXPROOM', 'departures' => 'DEFDEPROOM', 'adults' => 'DEFADULTNO', 'children' => 'DEFCHILDREN']],
        'PRO_DAILYROOMRATETOTAL' => ['YDET_DATE', null, null, ['pension_gross' => 'PENSION_GROSS', 'pension_net' => 'PENSION_NET']],
        'PRO_YRMS_BEDS_COUNT_BY_YCAT' => ['WDAT_DATE', 'YRMS_YCAT_ID', 'YCAT_SHORTDESC', ['rooms' => 'NUMBEROFROOMS', 'sold_definite' => 'OCCDEF', 'sold_tentative' => 'OCCTENT',
            'block_definite' => 'DEFBLOCKS', 'block_tentative' => 'TENTBLOCKS']],
        'PRO_OOOROOMBEDS_YCAT' => ['WDAT_DATE', 'YRMS_YCAT_ID', null, ['ooo_rooms' => 'OOOROOMS', 'oos_rooms' => 'OOSROOMS']],
        'PRO_DAILY_NOF_ROOM_BED_YCAT' => ['WDAT_DATE', 'YRMS_YCAT_ID', null, ['rooms' => 'NOOFROOMS', 'beds' => 'NOOFBEDS']],
        'PRO_EXCHANGERATES' => ['WDAT_DATE', 'ZCUR_ID', 'ZCUR_SHORTDESC', []],
    ];

    private const COLUMNS = ['rooms', 'beds', 'ooo_rooms', 'oos_rooms', 'sold_definite', 'sold_tentative', 'block_definite', 'block_tentative', 'arrivals', 'departures', 'adults', 'children', 'pension_gross', 'pension_net'];

    public function __construct(private readonly FidelioRateImport $rates, private readonly FidelioRoomTypeImport $types) {}

    /** @return array{forward: ?string, forward_done: ?string, back: ?string, history_done: bool, read_at: ?string, rates: list<array<string, mixed>>, room_types: list<array<string, mixed>>} */
    public static function state(int $propertyId): array
    {
        $s = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value'), true);

        return $s + ['forward' => null, 'forward_done' => null, 'back' => null, 'history_done' => false, 'read_at' => null, 'rates' => [], 'room_types' => []];
    }

    /** @param array<string, mixed> $values */
    private function remember(int $propertyId, array $values): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($values + self::state($propertyId), JSON_UNESCAPED_UNICODE), 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Aralık metni (istek kaydında durur): "20261101-20261130", iki uç dahil */
    public static function range(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $from->format('Ymd').'-'.$to->format('Ymd');
    }

    /** @return array<string, mixed> istek sonucu */
    public function run(int $propertyId, ?string $range = null): array
    {
        $started = time();
        $source = V8LiveSource::for($propertyId);
        $currencies = $this->read($source, 'PRO_ISV_ZCUR');
        $classes = $this->read($source, 'YCAD');
        $types = $this->read($source, 'YCAT');
        DB::transaction(function () use ($propertyId, $classes, $types) {
            $this->remember($propertyId, ['room_types' => $this->types->import($propertyId, $classes, $types)]);
        });

        $out = ['slices' => 0, 'rows' => 0, 'remaining' => false];
        try {
            $range === null ? $this->walk($propertyId, $source, $started, $out) : $this->span($propertyId, $source, $range, $out);
        } finally {   // okunmuş dilimlerin kurları, sonraki dilim hata verse de yazılır
            $rates = $this->rates->apply($propertyId, $currencies);
            $this->remember($propertyId, ['rates' => $rates, 'read_at' => now()->toDateTimeString()]);
        }

        return $out + ['history_done' => self::state($propertyId)['history_done'], 'rates' => array_sum(array_column($rates, 'written'))];
    }

    /** @param array<string, mixed> $out */
    private function span(int $propertyId, V8LiveSource $source, string $range, array &$out): void
    {
        if (! preg_match('/^(\d{8})-(\d{8})$/', $range, $m)) {
            throw new RuntimeException('Geçersiz aralık: '.$range);
        }
        $to = CarbonImmutable::createFromFormat('!Ymd', $m[2])->addDay();
        for ($from = CarbonImmutable::createFromFormat('!Ymd', $m[1]); $from->lt($to); $from = $next) {
            $next = $from->addDays(self::SLICE_DAYS)->min($to);
            $this->slice($propertyId, $source, $from, $next, $out);
        }
    }

    /** @param array<string, mixed> $out */
    private function walk(int $propertyId, V8LiveSource $source, int $started, array &$out): void
    {
        $today = CarbonImmutable::now((string) DB::table('pms_properties')->where('id', $propertyId)->value('timezone') ?: config('app.timezone'))->startOfDay();
        $today = CarbonImmutable::parse($today->toDateString());
        $state = self::state($propertyId);
        $recent = $today->subDays(self::SLICE_DAYS);
        // Son ileri okumadan beri geçen günler de yenilenir: o günler tahminken okunmuştu
        $from = $state['forward'] ? CarbonImmutable::parse($state['forward']) : ($state['forward_done'] ? CarbonImmutable::parse($state['forward_done'])->subDays(self::SLICE_DAYS)->min($recent) : $recent);
        $end = $today->addDays(self::AHEAD_DAYS + 1);
        while ($from->lt($end)) {
            if (time() - $started >= self::BUDGET_SECONDS) {
                $out['remaining'] = true;

                return;
            }
            $next = $from->addDays(self::SLICE_DAYS)->min($end);
            $this->slice($propertyId, $source, $from, $next, $out);
            $this->remember($propertyId, ['forward' => $next->toDateString()]);
            $from = $next;
        }
        $this->remember($propertyId, ['forward' => null, 'forward_done' => $today->toDateString()]);

        $back = $state['back'] ? CarbonImmutable::parse($state['back']) : $recent;
        while (! self::state($propertyId)['history_done']) {
            if (time() - $started >= self::BUDGET_SECONDS) {
                $out['remaining'] = true;

                return;
            }
            $prev = $back->subDays(self::SLICE_DAYS);
            $rooms = $this->slice($propertyId, $source, $prev, $back, $out);
            $back = $prev;
            $this->remember($propertyId, ['back' => $back->toDateString(), 'history_done' => $rooms === 0]);
        }
    }

    /**
     * Bir dilim: bütün view'lar okunur, sonra tek işlemde yazılır.
     *
     * @param  array<string, mixed>  $out
     * @return int dilimdeki toplam oda sayısı (0: Fidelio'da o dönem yok)
     */
    private function slice(int $propertyId, V8LiveSource $source, CarbonImmutable $from, CarbonImmutable $to, array &$out): int
    {
        $now = now()->startOfSecond();
        $rows = [];
        foreach (self::SOURCES as $view => [$dateColumn, $idColumn, $codeColumn, $map]) {
            foreach ($this->read($source, $view, $dateColumn, $from->toDateString(), $to->toDateString()) as $r) {
                $date = substr((string) ($r[$dateColumn] ?? ''), 0, 10);
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    throw new RuntimeException("{$view}: tarih okunamadı (".$date.')');
                }
                $item = $idColumn === null ? '' : (trim((string) ($r[$idColumn] ?? '')) ?: '-');
                for ($n = 2, $base = $item; isset($rows["{$view}|{$date}|{$item}"]); $n++) {   // view aynı gün ve kimlikle ikinci satır verirse kaybolmaz
                    $item = $base.'#'.$n;
                }
                $row = ['property_id' => $propertyId, 'source_view' => $view, 'business_date' => $date, 'item_legacy_id' => $item,
                    'item_code' => $codeColumn ? mb_substr(trim((string) ($r[$codeColumn] ?? '')), 0, 10) : null] + array_fill_keys(self::COLUMNS, null);
                foreach ($map as $column => $f) {
                    $v = FidelioImporter::number((string) ($r[$f] ?? ''));
                    $row[$column] = $v === null ? null : (str_starts_with($column, 'pension') ? round($v, 2) : (int) round($v));
                }
                $rows["{$view}|{$date}|{$item}"] = $row + ['data' => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'read_at' => $now];
            }
        }
        $year = array_filter($rows, fn ($r) => $r['source_view'] === 'PRO_YEARVIEW_NEW');
        $sum = (int) array_sum(array_column($year, 'rooms'));
        DB::transaction(function () use ($propertyId, $rows, $year, $now) {
            foreach (array_chunk(array_values($rows), 200) as $chunk) {
                DB::table('pms_fidelio_daily_totals')->upsert($chunk, ['property_id', 'source_view', 'business_date', 'item_legacy_id'],
                    array_merge(['item_code', 'data', 'read_at'], self::COLUMNS));
            }
            // Kaynakta artık olmayan satır (ör. arızası kapanan oda tipi): yalnız Fidelio'nun o günü verdiği okumada kalkar, arşiv boş okumayla silinmez
            foreach (array_chunk(array_values(array_unique(array_column($year, 'business_date'))), 100) as $dates) {
                DB::table('pms_fidelio_daily_totals')->where('property_id', $propertyId)->whereIn('business_date', $dates)->where('read_at', '<', $now)->delete();
            }
        });
        $out['slices']++;
        $out['rows'] += count($rows);

        return $sum;
    }

    /** Okuma hatası hangi view'dan geldiğini söyler. @return list<array<string, mixed>> */
    private function read(V8LiveSource $source, string $view, ?string $dateColumn = null, string $from = '', string $to = ''): array
    {
        try {
            return $dateColumn === null ? $source->definitions($view) : $source->daily($view, $dateColumn, $from, $to);
        } catch (Throwable $e) {
            throw new RuntimeException(V8LiveSource::SCHEMA.'.'.$view.($from ? " ({$from})" : '').': '.$e->getMessage(), 0, $e);
        }
    }
}
