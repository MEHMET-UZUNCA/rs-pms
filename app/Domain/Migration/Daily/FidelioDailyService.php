<?php

namespace App\Domain\Migration\Daily;

use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\SourceRegistry;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\Sync\FidelioSyncService;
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

    /** Turun kesin sınırı (sn): ayrı süreç bu sürede sonlanır (pms:fidelio-request, SIGALRM); aktarım kilidi daha uzun tutulmaz */
    public const HARD_SECONDS = 180;

    /** Yeni dilime, son dilimin süresiyle birlikte bu sınırı aşacaksa başlanmaz (sn); testte değiştirilir */
    public static int $budget = 120;

    /** Zamanlanmış gece okuması: son 31 gün + 365 gün ileri, geçmiş yok (istek kaydının entity değeri) */
    public const NIGHTLY = 'nightly';

    /** Bir gecede en çok bu kadar hatalı deneme */
    public const NIGHTLY_TRIES = 3;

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

    /** @return array{forward: ?string, forward_on: ?string, forward_done: ?string, back: ?string, history_done: bool, slice_days: int, busy_days: ?int, nightly_failed: ?string, nightly_failures: int, definition_errors: list<string>, read_at: ?string, rates: list<array<string, mixed>>, room_types: list<array<string, mixed>>} */
    public static function state(int $propertyId): array
    {
        $s = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value'), true);

        return $s + ['forward' => null, 'forward_on' => null, 'forward_done' => null, 'back' => null, 'history_done' => false, 'slice_days' => self::SLICE_DAYS, 'busy_days' => null,
            'nightly_failed' => null, 'nightly_failures' => 0, 'definition_errors' => [], 'read_at' => null, 'rates' => [], 'room_types' => []];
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
        $busy = self::state($propertyId)['busy_days'];
        if ($busy) {   // önceki turun süreci dilimin ortasında sonlandı (kesin sınır): dilim küçülür
            $this->remember($propertyId, ['slice_days' => max(1, intdiv((int) $busy, 2)), 'busy_days' => null]);
        }
        // Tanımlar günlük toplamlardan bağımsızdır: okunamayan tablo raporda görünür, okuma sürer
        $definitions = ['PRO_ISV_ZCUR' => null, 'YCAD' => null, 'YCAT' => null];
        $errors = [];
        foreach (array_keys($definitions) as $table) {
            try {
                $definitions[$table] = $this->read($source, $table);
            } catch (Throwable $e) {
                $errors[] = mb_substr($e->getMessage(), 0, 300);
            }
        }
        $types = DB::transaction(fn () => $this->types->import($propertyId, $definitions['YCAD'] ?? [], $definitions['YCAT'] ?? []));
        $this->remember($propertyId, ['definition_errors' => $errors] + ($definitions['YCAT'] === null ? [] : ['room_types' => $types]));

        $out = ['slices' => 0, 'rows' => 0, 'remaining' => false];
        $rates = [];
        try {
            $range === null || $range === self::NIGHTLY ? $this->walk($propertyId, $source, $started, $out, $range === null) : $this->span($propertyId, $source, $range, $started, $out);
        } finally {   // okunmuş dilimlerin kurları, sonraki dilim hata verse de yazılır; para birimi tanımı yoksa ham durur, sonraki turda yazılır
            if ($definitions['PRO_ISV_ZCUR'] !== null) {
                $rates = $this->rates->apply($propertyId, $definitions['PRO_ISV_ZCUR']);
                $this->remember($propertyId, ['rates' => $rates]);
            }
            $this->remember($propertyId, ['read_at' => now()->toDateTimeString()]);
        }

        return $out + ['history_done' => self::state($propertyId)['history_done'], 'rates' => array_sum(array_column($rates, 'written')), 'definition_errors' => $errors];
    }

    /** @param array<string, mixed> $out */
    private function span(int $propertyId, V8LiveSource $source, string $range, int $started, array &$out): void
    {
        if (! preg_match('/^(\d{8})-(\d{8})$/', $range, $m)) {
            throw new RuntimeException('Geçersiz aralık: '.$range);
        }
        $to = CarbonImmutable::createFromFormat('!Ymd', $m[2])->addDay();
        for ($from = CarbonImmutable::createFromFormat('!Ymd', $m[1]); $from->lt($to); $from = $next) {
            if ($this->spent($started)) {   // aralığın konumu saklanmaz: kalan günler ekranda / komutta söylenir
                $out['remaining'] = true;
                $out['from'] = $from->toDateString();

                return;
            }
            $next = $from->addDays($this->days($propertyId))->min($to);
            $this->slice($propertyId, $source, $from, $next, $out);
        }
    }

    /** @param array<string, mixed> $out */
    private function walk(int $propertyId, V8LiveSource $source, int $started, array &$out, bool $history): void
    {
        $today = CarbonImmutable::parse(self::today($propertyId));
        $state = self::state($propertyId);
        $recent = $today->subDays(self::SLICE_DAYS);
        if ($state['forward_on'] !== $today->toDateString()) {   // dünden yarım kalan okuma baştan: son günler her gün yenilenir
            $state['forward'] = null;
            $this->remember($propertyId, ['forward' => null, 'forward_on' => $today->toDateString()]);
        }
        // Son ileri okumadan beri geçen günler de yenilenir: o günler tahminken okunmuştu
        $from = $state['forward'] ? CarbonImmutable::parse($state['forward']) : ($state['forward_done'] ? CarbonImmutable::parse($state['forward_done'])->subDays(self::SLICE_DAYS)->min($recent) : $recent);
        $end = $today->addDays(self::AHEAD_DAYS + 1);
        while ($from->lt($end)) {
            if ($this->spent($started)) {
                $out['remaining'] = true;

                return;
            }
            $next = $from->addDays($this->days($propertyId))->min($end);
            $this->slice($propertyId, $source, $from, $next, $out);
            $this->remember($propertyId, ['forward' => $next->toDateString()]);
            $from = $next;
        }
        $this->remember($propertyId, ['forward' => null, 'forward_done' => $today->toDateString()]);

        $back = $state['back'] ? CarbonImmutable::parse($state['back']) : $recent;
        while ($history && ! self::state($propertyId)['history_done']) {
            if ($this->spent($started)) {
                $out['remaining'] = true;

                return;
            }
            $prev = $back->subDays($this->days($propertyId));
            $rooms = $this->slice($propertyId, $source, $prev, $back, $out);
            $back = $prev;
            $this->remember($propertyId, ['back' => $back->toDateString(), 'history_done' => $rooms === 0]);
        }
    }

    private float $lastSlice = 0.0;

    private function spent(int $started): bool
    {
        return time() - $started + $this->lastSlice >= self::$budget;
    }

    private function days(int $propertyId): int
    {
        return max(1, min(self::SLICE_DAYS, (int) self::state($propertyId)['slice_days']));
    }

    /**
     * Zamanlanmış okuma şimdi yapılmalı mı: eski PMS canlı (veri aktarımı / paralel dönem), kaynak Fidelio ve bağlantısı girilmiş, Geçiş
     * Merkezi anahtarı açık, bugün bitmemiş ve bu gece üç kez hata vermemiş.
     */
    public static function nightlyDue(int $propertyId): bool
    {
        $s = MigrationSettings::for($propertyId);
        if (! $s->active('fidelio_daily') || $s->pmsSource() !== SourceRegistry::DEFAULT_PMS || ! self::connected(app(FidelioSyncService::class)->settings($propertyId))) {
            return false;
        }
        $today = self::today($propertyId);
        $state = self::state($propertyId);

        return $state['forward_done'] !== $today && ! ($state['nightly_failed'] === $today && $state['nightly_failures'] >= self::NIGHTLY_TRIES);
    }

    /** Bağlantı girilmiş mi: ODBC'de DSN, JDBC köprüsünde (ayarda "driver" varsa) sunucu adresi. @param array<string, mixed> $settings */
    public static function connected(array $settings): bool
    {
        return trim((string) ($settings[($settings['driver'] ?? 'odbc') === 'odbc' ? 'dsn' : 'host'] ?? '')) !== '';
    }

    public function nightlyFailed(int $propertyId): void
    {
        $state = self::state($propertyId);
        $today = self::today($propertyId);
        $this->remember($propertyId, ['nightly_failed' => $today, 'nightly_failures' => $state['nightly_failed'] === $today ? $state['nightly_failures'] + 1 : 1]);
    }

    private static function today(int $propertyId): string
    {
        return now((string) DB::table('pms_properties')->where('id', $propertyId)->value('timezone') ?: config('app.timezone'))->toDateString();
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
        $clock = microtime(true);
        $days = (int) $from->diffInDays($to);
        $this->remember($propertyId, ['busy_days' => $days]);   // süreç burada ölürse sonraki tur dilimi küçültür
        try {
            $rows = $this->rows($propertyId, $source, $from, $to, $now);
        } catch (Throwable $e) {   // Fidelio'nun hatası (süre değil): dilim küçülmez
            $this->remember($propertyId, ['busy_days' => null]);
            throw $e;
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
        $this->lastSlice = microtime(true) - $clock;
        $state = self::state($propertyId);   // hızlıysa küçülmüş dilim yeniden büyür
        $this->remember($propertyId, ['busy_days' => null] + ($this->lastSlice < 20 && $state['slice_days'] < self::SLICE_DAYS && $days >= $state['slice_days']
            ? ['slice_days' => min(self::SLICE_DAYS, $state['slice_days'] * 2)] : []));

        return $sum;
    }

    /** @return array<string, array<string, mixed>> dilimin satırları (okuma) */
    private function rows(int $propertyId, V8LiveSource $source, CarbonImmutable $from, CarbonImmutable $to, $now): array
    {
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

        return $rows;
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
