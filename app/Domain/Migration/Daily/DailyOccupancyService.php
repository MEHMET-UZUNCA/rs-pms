<?php

namespace App\Domain\Migration\Daily;

use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Reservations\Support\ShareRoom;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Mutabakat → Günlük doluluk (docs/18 §5): gün gün Fidelio toplamı (pms_fidelio_daily_totals, V8LIVE) ile RS PMS. Yalnız okur.
 * RS PMS tarafı Doluluk raporuyla (ReportBuilder::forecast) ve müsaitlikle aynı kurallar: kesin = confirmed / in_house / checked_out, opsiyon
 * ayrı, günübirlik hariç, paylaşımlı oda tek oda, arıza = OOO, blok = kalan kota, gelir = gecenin tutarı otel para biriminde.
 *
 * Fidelio kolonlarının kapsamı canlıda doğrulanmadı. "doubt": o gün sıfırdan farklıysa kolonun kapsamı belirsizdir (comp / ev kullanımı,
 * bloktan alınan ya da ücretsiz çocuk dahil mi); true: kolonun anlamı baştan belirsiz. Böyle bir gün farklıysa "fark" değil "doğrulanmadı".
 */
class DailyOccupancyService
{
    public const MAX_DAYS = 93;

    /** Ölçü → [view, Fidelio kolonu, şüphe] */
    public const METRICS = [
        'definite' => ['PRO_YEARVIEW_NEW', 'DEFNOOFROOMS', ['DEFCOMPNOOFROOMS', 'DEFHUSENOOFROOMS', 'DEFNOOFROOMSYBLDPICKEDUP']],
        'tentative' => ['PRO_YEARVIEW_NEW', 'TENTNOOFROOMS', ['TENTCOMPNOOFROOMS', 'TENTHUSENOOFROOMS', 'TENNOOFROOMSYBLDPICKEDUP', 'TENTBLOCKDEFRESROOM']],
        'comp' => ['PRO_YEARVIEW_NEW', 'DEFCOMPNOOFROOMS', []],
        'house' => ['PRO_YEARVIEW_NEW', 'DEFHUSENOOFROOMS', []],
        'arrivals' => ['PRO_YEARVIEW_NEW', 'DEFEXPROOM', true],
        'departures' => ['PRO_YEARVIEW_NEW', 'DEFDEPROOM', ['DEFDEPCOMPROOM', 'DEFDEPHUSEROOM']],
        'adults' => ['PRO_YEARVIEW_NEW', 'DEFADULTNO', ['DEFCOMPADULTNO', 'DEFHUSEADULTNO']],
        'children' => ['PRO_YEARVIEW_NEW', 'DEFCHILDREN', ['DEFFREECHILD', 'DEFCOMPCHILDREN', 'DEFHUSECHILDREN', 'DEFCOMPFREECHILD', 'DEFHUSEFREECHILD']],
        'ooo' => ['PRO_YEARVIEW_NEW', 'OUTOFORDERROOMS', []],
        'block_definite' => ['PRO_YEARVIEW_NEW', 'DEFBLOCKSUBSTRACT', true],
        'block_tentative' => ['PRO_YEARVIEW_NEW', 'TENTBLOCKSUBSTRACT', true],
        'revenue' => ['PRO_DAILYROOMRATETOTAL', 'PENSION_GROSS', true],
    ];

    private const SOLD = "'confirmed', 'in_house', 'checked_out'";

    /**
     * @return array{days: array<string, array{cells: array<string, array{fidelio: int|float|null, rs: int|float, state: string}>, diffs: int, read_at: ?string}>, diffs: int, missing: int}
     */
    public function run(int $propertyId, string $from, string $to): array
    {
        $fidelio = [];
        $readAt = [];
        foreach (DB::table('pms_fidelio_daily_totals')->where('property_id', $propertyId)->whereIn('source_view', array_unique(array_column(self::METRICS, 0)))
            ->where('item_legacy_id', '')->whereBetween('business_date', [$from, $to])->get(['source_view', 'business_date', 'data', 'read_at']) as $r) {
            $d = substr((string) $r->business_date, 0, 10);
            $fidelio[$d][$r->source_view] = (array) json_decode((string) $r->data, true);
            $readAt[$d] = max($readAt[$d] ?? '', (string) $r->read_at);
        }
        $rs = $this->rs($propertyId, $from, $to);
        $out = ['days' => [], 'diffs' => 0, 'missing' => 0];
        foreach (CarbonPeriod::create($from, $to) as $day) {
            $d = $day->toDateString();
            $cells = [];
            foreach (self::METRICS as $metric => [$view, $column, $doubt]) {
                $money = $metric === 'revenue';
                $data = $fidelio[$d][$view] ?? null;
                $f = $data === null ? null : FidelioImporter::number((string) ($data[$column] ?? ''));
                $f = $f === null ? null : ($money ? round($f, 2) : (int) round($f));
                $own = $money ? round((float) ($rs[$metric][$d] ?? 0), 2) : (int) ($rs[$metric][$d] ?? 0);
                $uncertain = $doubt === true || collect($doubt)->contains(fn ($c) => (FidelioImporter::number((string) ($data[$c] ?? '')) ?? 0.0) != 0.0);
                $cells[$metric] = ['fidelio' => $f, 'rs' => $own,
                    'state' => $f === null ? 'none' : (abs($f - $own) < 0.005 ? 'ok' : ($uncertain ? 'unverified' : 'diff'))];
            }
            $diffs = count(array_filter($cells, fn ($c) => $c['state'] === 'diff'));
            $out['days'][$d] = ['cells' => $cells, 'diffs' => $diffs, 'read_at' => $readAt[$d] ?? null];
            $out['diffs'] += $diffs;
            $out['missing'] += isset($fidelio[$d]) ? 0 : 1;
        }

        return $out;
    }

    /** @return array<string, array<string, int|float>> ölçü → gün → değer */
    private function rs(int $propertyId, string $from, string $to): array
    {
        $room = ShareRoom::primaryFlag('n');
        $sold = 'r.status IN ('.self::SOLD.')';
        $rate = ExchangeRateService::rateCodeRateSql($propertyId, 'n.currency_code', 'n.stay_date', "CASE WHEN n.status = 'posted' THEN NULLIF(n.exchange_rate, 0) END");
        $out = [];
        $nights = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.property_id', $propertyId)->whereBetween('n.stay_date', [$from, $to])->where('n.status', '<>', 'cancelled')->where('r.is_day_use', false)
            ->whereRaw('r.status IN ('.self::SOLD.", 'tentative')")->groupBy('n.stay_date')
            ->selectRaw("n.stay_date AS d, SUM(CASE WHEN {$sold} THEN {$room} ELSE 0 END) AS definite, SUM(CASE WHEN {$sold} THEN 0 ELSE {$room} END) AS tentative,
                SUM(CASE WHEN {$sold} AND n.is_complimentary = 1 THEN {$room} ELSE 0 END) AS comp, SUM(CASE WHEN {$sold} AND n.is_house_use = 1 THEN {$room} ELSE 0 END) AS house,
                SUM(CASE WHEN {$sold} THEN n.adults ELSE 0 END) AS adults, SUM(CASE WHEN {$sold} THEN n.children ELSE 0 END) AS children,
                SUM(CASE WHEN {$sold} THEN COALESCE(ROUND(n.amount * ({$rate}), 2), 0) ELSE 0 END) AS revenue")->get();
        foreach ($nights as $r) {
            foreach (['definite', 'tentative', 'comp', 'house', 'adults', 'children', 'revenue'] as $m) {
                $out[$m][substr((string) $r->d, 0, 10)] = $m === 'revenue' ? (float) $r->$m : (int) $r->$m;
            }
        }
        foreach (['arrivals' => 'arrival_date', 'departures' => 'departure_date'] as $m => $column) {   // paylaşımlı oda tek oda (House Status ile aynı)
            foreach (DB::table('pms_reservations')->where('property_id', $propertyId)->whereBetween($column, [$from, $to])->where('is_day_use', false)
                ->whereRaw('status IN ('.self::SOLD.')')->groupBy($column)
                ->selectRaw("{$column} AS d, COUNT(DISTINCT CASE WHEN share_group_id IS NULL THEN -id ELSE share_group_id END) AS c")->get() as $r) {
                $out[$m][substr((string) $r->d, 0, 10)] = (int) $r->c;
            }
        }
        $outages = DB::table('pms_room_outages as o')->join('pms_rooms as r', 'r.id', '=', 'o.room_id')->where('r.property_id', $propertyId)
            ->where('r.is_active', true)->where('r.is_pseudo', false)->whereNull('r.deleted_at')->where('o.type', 'ooo')->whereNull('o.released_at')
            ->where('o.date_from', '<=', $to)->where('o.date_to', '>', $from)->get(['o.room_id', 'o.date_from', 'o.date_to']);
        foreach ($outages->isEmpty() ? [] : CarbonPeriod::create($from, $to) as $day) {
            $d = $day->toDateString();
            $out['ooo'][$d] = $outages->filter(fn ($o) => substr((string) $o->date_from, 0, 10) <= $d && substr((string) $o->date_to, 0, 10) > $d)->unique('room_id')->count();
        }
        $left = 'CASE WHEN bi.allotted > bi.picked_up + bi.released THEN bi.allotted - bi.picked_up - bi.released ELSE 0 END';
        $firm = "b.status = 'definite' AND b.deducts_inventory = 1";
        foreach (DB::table('pms_block_inventory as bi')->join('pms_blocks as b', 'b.id', '=', 'bi.block_id')->where('b.property_id', $propertyId)
            ->whereBetween('bi.date', [$from, $to])->whereNull('b.deleted_at')->where('b.status', '<>', 'cancelled')->groupBy('bi.date')
            ->selectRaw("bi.date AS d, SUM(CASE WHEN {$firm} THEN {$left} ELSE 0 END) AS def, SUM(CASE WHEN {$firm} THEN 0 ELSE {$left} END) AS tent")->get() as $r) {
            $out['block_definite'][substr((string) $r->d, 0, 10)] = (int) $r->def;
            $out['block_tentative'][substr((string) $r->d, 0, 10)] = (int) $r->tent;
        }

        return $out;
    }
}
