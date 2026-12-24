<?php

namespace App\Domain\Reports;

use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Cashiering\Services\CreditLimitService;
use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Services\RoomDiscrepancyService;
use App\Domain\Migration\Center\ReconciliationService;
use App\Domain\NightAudit\Services\LedgerBalanceService;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\RateCalculator;
use App\Domain\Receivables\ArService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\CancellationPenaltyService;
use App\Domain\Reservations\Services\QueueService;
use App\Domain\Reservations\Support\ChildCategories;
use App\Domain\Reservations\Support\ShareRoom;
use App\Http\Controllers\Reservations\WaitlistController;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * Raporların verisi. Her yöntem ['columns' => [[kolon, tür]], 'rows' => list<array>, 'totals' => ?array] döner.
 * Tür: text, int, money, pct, date. Tutarlar tesisin ana para birimindedir (dövizli gece fiyatı fiyat kodu dövizinde, kolonda belirtilir).
 */
class ReportBuilder
{
    /**
     * Gece satırı odayı sayıyor mu: paylaşımlı odada (share) grubun yalnız en küçük numaralı rezervasyonu sayılır; diğerleri 0.
     * Kişi ve gelir bütün satırlardan toplanır.
     */
    private static function primary(): string
    {
        return ShareRoom::primaryFlag('n');   // HATA-139: gece kapanışı istatistiğiyle aynı kural
    }

    /** Müsaitlikten düşen (kesin) rezervasyon durumları. */
    private const SOLD = ['confirmed', 'in_house', 'checked_out'];

    private Property $property;

    /** @var array{from: CarbonImmutable, to: CarbonImmutable, room_type: ?int, user: ?int, unassigned: bool, clean: bool, mode: ?string} */
    private array $f;

    /** @var array{note?: string} rapora eklenen not (noRateNote) */
    private array $extra = [];

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, room_type?: ?int, user?: ?int, unassigned?: bool, clean?: bool}  $filters
     * @return array{columns: list<array{0: string, 1: string}>, rows: list<array<string, mixed>>, totals: ?array<string, mixed>}
     */
    public function run(string $key, Property $property, array $filters): array
    {
        $this->property = $property;
        $this->extra = [];
        $this->f = $filters + ['room_type' => null, 'user' => null, 'unassigned' => false, 'clean' => false];
        $this->f['mode'] = ReportCatalog::mode(ReportCatalog::REPORTS[$key], $this->f['mode'] ?? null);   // yoksa varsayılan kip (gece kapanışı paketi)

        return $this->{ReportCatalog::REPORTS[$key]['method']}();
    }

    /** FD-11: gece fiyatının otel para birimindeki tutarı (yazılmış gecede kaydın kuru, diğerinde gecenin tarihindeki fiyat kodu kuru; kuru yoksa 0). */
    private function nightRevenue(): string
    {
        return 'COALESCE(ROUND(n.amount * ('.$this->nightRateSql().'), 2), 0)';
    }

    private function nightRateSql(): string
    {
        return ExchangeRateService::rateCodeRateSql($this->property->id, 'n.currency_code', 'n.stay_date', "CASE WHEN n.status = 'posted' THEN NULLIF(n.exchange_rate, 0) END");
    }

    /** Rezervasyonun oda toplamı otel para biriminde: geliş tarihindeki fiyat kodu kuruyla. */
    private function stayRevenue(): string
    {
        return '(CASE WHEN r.currency_code IS NULL OR r.currency_code = '.DB::getPdo()->quote($this->property->base_currency).' THEN r.total_room_amount
            ELSE COALESCE(ROUND(r.total_room_amount * ('.ExchangeRateService::rateCodeRateSql($this->property->id, 'r.currency_code', 'r.arrival_date').'), 2), 0) END)';
    }

    /** Kuru girilmemiş döviz varsa raporun altına not (o tutarlar toplama girmez; 1:1 sayılmaz). $rows: gece (n) ya da rezervasyon (r) sorgusu. */
    private function noteMissingRates(Builder $rows, bool $stays = false): void
    {
        [$currency, $rate] = $stays ? ['r.currency_code', ExchangeRateService::rateCodeRateSql($this->property->id, 'r.currency_code', 'r.arrival_date')]
            : ['n.currency_code', $this->nightRateSql()];
        $missing = $rows->whereRaw("({$rate}) IS NULL")->distinct()->pluck($currency)->filter()->sort()->values();
        if ($missing->isNotEmpty()) {
            $this->extra = ['note' => __('pms.reports.no_rate', ['currency' => $missing->implode(', ')])];
        }
    }

    // ------------------------------------------------------------ Ön büro

    private function arrivals(): array
    {
        $date = $this->f['from']->toDateString();
        $rows = $this->reservations()->where('r.arrival_date', $date)->whereIn('r.status', ['confirmed', 'tentative', 'in_house', 'waitlist'])
            ->when($this->f['unassigned'], fn ($q) => $q->whereNull('r.room_id'))
            ->orderBy('rm.number')->orderBy('p.display_name')
            ->get(['r.confirmation_number', 'rm.number as room', 'p.display_name as guest', 'r.nights', 'rt.code as room_type', 'r.adults', 'r.children',
                'rc.code as rate_code', 'r.currency_code', 'r.eta', 'r.status', 'r.guest_comments', 'ag.display_name as agent', 'co.display_name as company', 'r.id']);
        $first = DB::table('pms_reservation_nights')->whereIn('reservation_id', $rows->pluck('id'))->where('stay_date', $date)->where('status', '<>', 'cancelled')->pluck('amount', 'reservation_id');

        return $this->result([['room', 'text'], ['guest', 'text'], ['confirmation', 'text'], ['eta', 'text'], ['nights', 'int'], ['room_type', 'text'], ['persons', 'text'],
            ['rate_code', 'text'], ['rate', 'money'], ['currency', 'text'], ['agent_company', 'text'], ['status', 'text'], ['comment', 'text']],
            $rows->map(fn ($r) => ['room' => $r->room, 'guest' => $r->guest, 'confirmation' => $r->confirmation_number, 'eta' => $r->eta ? substr($r->eta, 0, 5) : '',
                'nights' => (int) $r->nights, 'room_type' => $r->room_type, 'persons' => $r->adults.($r->children ? '+'.$r->children : ''), 'rate_code' => $r->rate_code,
                'rate' => (float) ($first[$r->id] ?? 0), 'currency' => $r->currency_code, 'agent_company' => $r->agent ?? $r->company,
                'status' => __('pms.res.statuses.'.$r->status), 'comment' => $r->guest_comments]),
            ['room' => __('pms.reports.total'), 'guest' => $rows->count(), 'nights' => $rows->sum('nights'), 'persons' => $rows->sum('adults').'+'.$rows->sum('children')]);
    }

    private function departures(): array
    {
        $date = $this->f['from']->toDateString();
        $rows = $this->reservations()->where('r.departure_date', $date)->whereIn('r.status', ['in_house', 'checked_out'])
            ->orderBy('rm.number')->get(['r.id', 'rm.number as room', 'p.display_name as guest', 'r.arrival_date', 'r.status', 'r.checked_out_at', 'r.adults', 'r.children']);
        $balances = $this->balances($rows->pluck('id'));

        return $this->result([['room', 'text'], ['guest', 'text'], ['arrival', 'date'], ['persons', 'text'], ['status', 'text'], ['checked_out', 'text'], ['balance', 'money']],
            $rows->map(fn ($r) => ['room' => $r->room, 'guest' => $r->guest, 'arrival' => $r->arrival_date, 'persons' => $r->adults.($r->children ? '+'.$r->children : ''),
                'status' => __('pms.res.statuses.'.$r->status), 'checked_out' => $r->checked_out_at ? substr((string) $r->checked_out_at, 11, 5) : '', 'balance' => $balances[$r->id] ?? 0.0]),
            ['room' => __('pms.reports.total'), 'guest' => $rows->count(), 'balance' => round($balances->sum(), 2)]);
    }

    /**
     * İçerideki misafirler. Girilen tarih iş gününden önceyse (HATA-71) o gecenin durumu: o gece konaklayan (içeride ya da çıkmış)
     * rezervasyonlar, oda / kişi / fiyat kodu / tutar gecenin kaydından. Bugün ve sonrası: şu an içeridekiler.
     */
    private function inHouse(): array
    {
        $date = $this->f['from']->toDateString();
        $historical = $date < $this->property->current_business_date->toDateString();
        // HATA-157: iş gününden sonraki tarih: o gece konaklaması beklenenler (gece satırlarından; iptal / no-show yok, opsiyon dahil ve
        // durumuyla, günübirlik yok — doluluk tahminiyle aynı kural). Başlıkta "beklenen".
        $expected = $date > $this->property->current_business_date->toDateString();
        if ($expected) {
            $this->extra['subtitle'] = __('pms.reports.expected_subtitle');
        }
        $query = $historical || $expected
            ? DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
                ->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->join('pms_room_types as rt', 'rt.id', '=', 'n.room_type_id')
                ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'n.room_id')->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'n.rate_code_id')
                ->leftJoin('pms_profiles as ag', 'ag.id', '=', 'r.agent_profile_id')->leftJoin('pms_profiles as co', 'co.id', '=', 'r.company_profile_id')
                ->where('r.property_id', $this->property->id)->where('n.stay_date', $date)->where('n.status', '<>', 'cancelled')
                ->whereIn('r.status', $expected ? array_merge(self::SOLD, ['tentative']) : ['in_house', 'checked_out'])
                ->when($expected, fn ($q) => $q->where('r.is_day_use', false))->when($this->f['room_type'], fn ($q, $t) => $q->where('n.room_type_id', $t))
            : $this->reservations()->where('r.status', 'in_house');
        $rows = $query->orderBy('rm.number')->leftJoin('pms_countries as c', 'c.code', '=', 'p.nationality_code')
            ->get(array_merge(['r.id', 'rm.number as room', 'rt.code as room_type', 'p.display_name as guest', 'p.nationality_code', 'r.arrival_date',
                'r.departure_date', 'rc.code as rate_code', 'r.currency_code', 'ag.display_name as agent', 'co.display_name as company'],
                $historical || $expected ? ['n.adults', 'n.children', 'n.amount', 'r.status'] : ['r.adults', 'r.children']));
        $today = $historical || $expected ? $rows->pluck('amount', 'id')
            : DB::table('pms_reservation_nights')->whereIn('reservation_id', $rows->pluck('id'))->where('stay_date', $this->property->current_business_date->toDateString())->where('status', '<>', 'cancelled')->pluck('amount', 'reservation_id');
        $balances = $this->balances($rows->pluck('id'));
        // Beraberindeki misafirler ana misafirin yanında (Suite8 Accompanying Guests)
        $companions = DB::table('pms_reservation_guests as g')->join('pms_profiles as gp', 'gp.id', '=', 'g.profile_id')->join('pms_reservations as gr', 'gr.id', '=', 'g.reservation_id')
            ->whereIn('g.reservation_id', $rows->pluck('id'))->where('g.role', '!=', 'primary')->whereColumn('g.profile_id', '!=', 'gr.profile_id')->orderBy('g.id')
            ->get(['g.reservation_id', 'gp.display_name', 'gp.nationality_code'])->groupBy('reservation_id');
        $guest = fn ($r) => isset($companions[$r->id]) ? $r->guest.' + '.$companions[$r->id]->map(fn ($c) => $c->display_name.($c->nationality_code ? ' ('.$c->nationality_code.')' : ''))->implode(', ') : $r->guest;

        return $this->result([['room', 'text'], ['room_type', 'text'], ['guest', 'text'], ['nationality', 'text'], ['persons', 'text'], ['arrival', 'date'], ['departure', 'date'],
            ['rate_code', 'text'], ['rate', 'money'], ['currency', 'text'], ['agent_company', 'text'], ['balance', 'money']],
            $rows->map(fn ($r) => ['room' => $r->room, 'room_type' => $r->room_type, 'guest' => $guest($r).($expected && $r->status === 'tentative' ? ' · '.__('pms.res.statuses.tentative') : ''), 'nationality' => $r->nationality_code, 'persons' => $r->adults.($r->children ? '+'.$r->children : ''),
                'arrival' => $r->arrival_date, 'departure' => $r->departure_date, 'rate_code' => $r->rate_code, 'rate' => (float) ($today[$r->id] ?? 0), 'currency' => $r->currency_code,
                'agent_company' => $r->agent ?? $r->company, 'balance' => $balances[$r->id] ?? 0.0]),
            ['room' => __('pms.reports.total'), 'guest' => $rows->count(), 'persons' => $rows->sum('adults').'+'.$rows->sum('children'), 'balance' => round($balances->sum(), 2)]);
    }

    private function cancellations(): array
    {
        [$from, $to] = [$this->f['from']->toDateString(), $this->f['to']->toDateString()];
        $rows = $this->reservations()->leftJoin('pms_reason_codes as rs', 'rs.id', '=', 'r.cancel_reason_code_id')->leftJoin('pms_users as u', 'u.id', '=', 'r.cancelled_by')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('r.status', 'cancelled')->whereBetween('r.cancelled_at', [$from.' 00:00:00', $to.' 23:59:59']))
                ->orWhere(fn ($q) => $q->where('r.status', 'no_show')->whereBetween('r.arrival_date', [$from, $to])))
            ->orderBy('r.arrival_date')->get(['r.id', 'r.status', 'r.confirmation_number', 'p.display_name as guest', 'r.arrival_date', 'r.nights', 'rt.code as room_type', 'r.cancelled_at',
                'r.cancellation_number', 'rs.name as reason', 'u.username', 'ag.display_name as agent', DB::raw($this->stayRevenue().' AS total_room_amount')]);

        $this->noteMissingRates(DB::table('pms_reservations as r')->whereIntegerInRaw('r.id', $rows->pluck('id')), true);

        return $this->result([['status', 'text'], ['confirmation', 'text'], ['guest', 'text'], ['arrival', 'date'], ['nights', 'int'], ['room_type', 'text'], ['agent_company', 'text'],
            ['cancelled_at', 'text'], ['reason', 'text'], ['user', 'text'], ['revenue', 'money']],
            $rows->map(fn ($r) => ['status' => __('pms.res.statuses.'.$r->status), 'confirmation' => $r->confirmation_number.($r->cancellation_number ? ' / '.$r->cancellation_number : ''),
                'guest' => $r->guest, 'arrival' => $r->arrival_date, 'nights' => (int) $r->nights, 'room_type' => $r->room_type, 'agent_company' => $r->agent,
                'cancelled_at' => $r->cancelled_at ? CarbonImmutable::parse($r->cancelled_at)->format('d.m.Y H:i') : '', 'reason' => $r->reason, 'user' => $r->username,
                'revenue' => (float) $r->total_room_amount]),
            ['status' => __('pms.reports.total'), 'guest' => $rows->count(), 'nights' => $rows->sum('nights'), 'revenue' => round($rows->sum('total_room_amount'), 2)]);
    }

    /**
     * A3 — Room & Rate Check (Suite8 gece kapanışı kontrol raporu): o gece konaklayan (içeride / çıkmış) rezervasyonların gece satırlarından
     * dikkat isteyenler: fiyatı 0 (ücretsiz / HU değilken), fiyat kodu yok, elle girilmiş fiyat, ücretsiz (comp) ve otel kullanımı (HU).
     * Ücretsiz / HU SORU-5 bayraklarıyla: gece işareti ya da fiyat kodunun Complimentary tipi.
     */
    private function roomRateCheck(): array
    {
        $date = $this->f['from']->toDateString();
        $rows = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'n.rate_code_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'n.room_id')->leftJoin('pms_room_types as rt', 'rt.id', '=', 'r.room_type_id')
            ->where('r.property_id', $this->property->id)->where('n.stay_date', $date)->where('n.status', '<>', 'cancelled')
            ->whereIn('r.status', ['in_house', 'checked_out'])->when($this->f['room_type'], fn ($q, $t) => $q->where('r.room_type_id', $t))
            ->orderBy('rm.number')
            ->get(['rm.number as room', 'p.display_name as guest', 'r.confirmation_number', 'rt.code as room_type', 'rc.code as rate_code', 'rc.complimentary_type',
                'n.rate_code_id', 'n.amount', 'n.currency_code', 'n.is_overridden', 'n.is_complimentary', 'n.is_house_use', 'n.adults', 'n.children'])
            ->map(function ($r) {
                $comp = $r->is_complimentary || $r->complimentary_type === 'comp';
                $hu = $r->is_house_use || $r->complimentary_type === 'house_use';
                $r->issues = array_keys(array_filter([
                    'zero' => (float) $r->amount == 0.0 && ! $comp && ! $hu, 'no_rate_code' => ! $r->rate_code_id, 'manual' => (bool) $r->is_overridden,
                    'comp' => $comp, 'house_use' => $hu,
                ]));

                return $r;
            })->filter(fn ($r) => $r->issues)->values();

        return $this->result([['room', 'text'], ['guest', 'text'], ['confirmation', 'text'], ['room_type', 'text'], ['persons', 'text'], ['rate_code', 'text'],
            ['rate', 'money'], ['currency', 'text'], ['check', 'text']],
            $rows->map(fn ($r) => ['room' => $r->room, 'guest' => $r->guest, 'confirmation' => $r->confirmation_number, 'room_type' => $r->room_type,
                'persons' => $r->adults.($r->children ? '+'.$r->children : ''), 'rate_code' => $r->rate_code, 'rate' => round((float) $r->amount, 2),
                'currency' => $r->currency_code, 'check' => implode(', ', array_map(fn ($i) => __('pms.reports.rate_check.'.$i), $r->issues))]),
            ['room' => __('pms.reports.total'), 'guest' => $rows->count()]);
    }

    /**
     * A2 — Kalan geliş / çıkış (gece kapanışı kontrol listesi): o gün gelmesi beklenip gelmemiş (kesin / opsiyon) ve çıkması gerekip hâlâ
     * içeride olan (günübirlik hariç) rezervasyonlar. Kapanışta kontroller geçtiği anki haliyle pakete girer (no-show adımından önce).
     */
    private function pendingMovements(): array
    {
        $date = $this->f['from']->toDateString();
        $cols = ['r.id', 'r.status', 'rm.number as room', 'p.display_name as guest', 'r.arrival_date', 'r.departure_date', 'rt.code as room_type',
            'rc.code as rate_code', 'r.adults', 'r.children', 'ag.display_name as agent', 'co.display_name as company'];
        $arrivals = $this->reservations()->whereIn('r.status', ['confirmed', 'tentative'])->where('r.arrival_date', $date)->orderBy('p.display_name')->get($cols)
            ->each(fn ($r) => $r->kind = 'arrival');
        // HATA-157: iş gününden sonraki tarih "beklenen": yalnız o günün gelişleri ve o gün çıkması beklenenler (içeride ya da daha gelmemiş);
        // bugünün geciken çıkışları gelecek tarihe yazılmaz. İş günü ve öncesi eskisi gibi.
        $expected = $date > $this->property->current_business_date->toDateString();
        $departures = ($expected
            ? $this->reservations()->whereIn('r.status', ['in_house', 'confirmed', 'tentative'])->where('r.departure_date', $date)
            : $this->reservations()->where('r.status', 'in_house')->where('r.departure_date', '<=', $date))   // day use dahil (gece kapanışı kontrolüyle aynı)
            ->orderBy('rm.number')->get($cols)->each(fn ($r) => $r->kind = 'departure');
        if ($expected) {
            $this->extra['subtitle'] = __('pms.reports.expected_subtitle');
        }
        $rows = $arrivals->concat($departures);
        $balances = $this->balances($rows->pluck('id'));

        return $this->result([['kind', 'text'], ['room', 'text'], ['guest', 'text'], ['arrival', 'date'], ['departure', 'date'], ['room_type', 'text'],
            ['persons', 'text'], ['rate_code', 'text'], ['agent_company', 'text'], ['status', 'text'], ['balance', 'money']],
            $rows->map(fn ($r) => ['kind' => __('pms.reports.pending_kind.'.$r->kind), 'room' => $r->room, 'guest' => $r->guest, 'arrival' => $r->arrival_date,
                'departure' => $r->departure_date, 'room_type' => $r->room_type, 'persons' => $r->adults.($r->children ? '+'.$r->children : ''), 'rate_code' => $r->rate_code,
                'agent_company' => $r->agent ?? $r->company, 'status' => __('pms.res.statuses.'.$r->status), 'balance' => $balances[$r->id] ?? 0.0]),
            ['kind' => __('pms.reports.total'), 'guest' => $rows->count(), 'room' => __('pms.reports.pending_count', ['arr' => $arrivals->count(), 'dep' => $departures->count()]),
                'balance' => round($balances->sum(), 2)]);
    }

    /**
     * A1 — No-show listesi (Suite8 "No Show Report"): seçili gelişi tarihinde no-show olan rezervasyonlar. Gece kapanışı no_shows adımı
     * gelmeyen kesin / opsiyon rezervasyonları no-show yapar; liste kapanış paketinde de saklanır. Bakiye: folyolardaki tutar (depozito
     * alındıysa eksi, ceza yazıldıysa artı).
     */
    private function noShows(): array
    {
        $date = $this->f['from']->toDateString();
        $rows = $this->reservations()->leftJoin('pms_reservation_types as ty', 'ty.id', '=', 'r.reservation_type_id')
            ->where('r.status', 'no_show')->where('r.arrival_date', $date)
            ->orderBy('p.display_name')->get(['r.id', 'r.confirmation_number', 'p.display_name as guest', 'r.arrival_date', 'r.departure_date', 'r.nights',
                'rt.code as room_type', 'rc.code as rate_code', 'ty.code as res_type', 'ag.display_name as agent', 'co.display_name as company', 'r.adults', 'r.children',
                DB::raw($this->stayRevenue().' AS total_room_amount')]);
        $balances = $this->balances($rows->pluck('id'));
        $this->noteMissingRates(DB::table('pms_reservations as r')->whereIntegerInRaw('r.id', $rows->pluck('id')), true);
        // Gece kapanışının yazdığı no-show cezası (NoShowPenalty; çevrilmemiş kayıtlar)
        $penalties = DB::table('pms_postings as po')->join('pms_folios as f', 'f.id', '=', 'po.folio_id')->whereIn('f.reservation_id', $rows->pluck('id'))
            ->where('po.source', CancellationPenaltyService::SOURCES['no_show'])->whereNull('po.reversal_of_id')->whereNull('po.reversed_by_id')
            ->groupBy('f.reservation_id')->selectRaw('f.reservation_id, SUM(po.amount) AS amount')->pluck('amount', 'reservation_id');

        return $this->result([['confirmation', 'text'], ['guest', 'text'], ['arrival', 'date'], ['departure', 'date'], ['nights', 'int'], ['room_type', 'text'],
            ['persons', 'text'], ['rate_code', 'text'], ['res_type', 'text'], ['agent_company', 'text'], ['penalty', 'money'], ['balance', 'money'], ['revenue', 'money']],
            $rows->map(fn ($r) => ['confirmation' => $r->confirmation_number, 'guest' => $r->guest, 'arrival' => $r->arrival_date, 'departure' => $r->departure_date,
                'nights' => (int) $r->nights, 'room_type' => $r->room_type, 'persons' => $r->adults.($r->children ? '+'.$r->children : ''), 'rate_code' => $r->rate_code,
                'res_type' => $r->res_type, 'agent_company' => $r->agent ?? $r->company, 'penalty' => round((float) ($penalties[$r->id] ?? 0), 2),
                'balance' => $balances[$r->id] ?? 0.0, 'revenue' => (float) $r->total_room_amount]),
            ['confirmation' => __('pms.reports.total'), 'guest' => $rows->count(), 'nights' => (int) $rows->sum('nights'), 'penalty' => round((float) $penalties->sum(), 2),
                'balance' => round($balances->sum(), 2),
                'revenue' => round((float) $rows->sum('total_room_amount'), 2)]);
    }

    private function nationality(): array
    {
        $rows = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->leftJoin('pms_countries as c', 'c.code', '=', 'p.nationality_code')
            ->where('r.property_id', $this->property->id)->where('r.status', 'in_house')
            ->groupBy('p.nationality_code', 'c.name_en', 'c.name_tr')
            ->selectRaw('p.nationality_code, c.name_en, c.name_tr, COUNT(*) AS rooms, SUM(r.adults) AS adults, SUM(r.children) AS children')
            ->orderByDesc('rooms')->get();
        $total = max(1, (int) $rows->sum('adults') + (int) $rows->sum('children'));

        return $this->result([['nationality', 'text'], ['country', 'text'], ['rooms', 'int'], ['adults', 'int'], ['children', 'int'], ['share', 'pct']],
            $rows->map(fn ($r) => ['nationality' => $r->nationality_code ?? '—', 'country' => app()->getLocale() === 'tr' ? $r->name_tr : $r->name_en, 'rooms' => (int) $r->rooms,
                'adults' => (int) $r->adults, 'children' => (int) $r->children, 'share' => round(((int) $r->adults + (int) $r->children) * 100 / $total, 1)]),
            ['nationality' => __('pms.reports.total'), 'rooms' => (int) $rows->sum('rooms'), 'adults' => (int) $rows->sum('adults'), 'children' => (int) $rows->sum('children'), 'share' => 100.0]);
    }

    // ------------------------------------------------------------ Odalar ve kat hizmetleri

    private function freeRooms(): array
    {
        [$from, $to] = [$this->f['from']->toDateString(), $this->f['to']->toDateString()];
        $busy = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->whereBetween('n.stay_date', [$from, $to])->whereNotNull('n.room_id')->where('n.status', '<>', 'cancelled')
            ->whereIn('r.status', ['confirmed', 'tentative', 'in_house'])->select('n.room_id');
        $closed = DB::table('pms_room_outages')->where('date_from', '<=', $to)->where('date_to', '>=', $from)->whereNull('released_at')->select('room_id');
        $rows = $this->rooms()->whereNotIn('rm.id', $busy)->whereNotIn('rm.id', $closed)
            ->when($this->f['clean'], fn ($q) => $q->whereIn('rm.hk_status', ['clean', 'inspected']))
            ->get(['rm.id', 'rm.number', 'rt.code as room_type', 'fl.name as floor', 'rm.hk_status', 'rm.fo_status']);
        $features = DB::table('pms_room_feature_room as a')->join('pms_room_features as f', 'f.id', '=', 'a.room_feature_id')->whereIn('a.room_id', $rows->pluck('id'))
            ->get(['a.room_id', 'f.code'])->groupBy('room_id');

        return $this->result([['room', 'text'], ['room_type', 'text'], ['floor', 'text'], ['hk_status', 'text'], ['fo_status', 'text'], ['features', 'text']],
            $rows->map(fn ($r) => ['room' => $r->number, 'room_type' => $r->room_type, 'floor' => $r->floor, 'hk_status' => __('pms.ooo.hk.'.$r->hk_status),
                'fo_status' => __('pms.history.fo.'.$r->fo_status), 'features' => ($features[$r->id] ?? collect())->pluck('code')->implode(', ')]),
            ['room' => __('pms.reports.total'), 'room_type' => $rows->count()]);
    }

    private function roomStatus(): array
    {
        $date = $this->property->current_business_date->toDateString();
        $rows = $this->rooms()->leftJoin('pms_reservations as r', 'r.id', '=', 'rm.current_reservation_id')->leftJoin('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->get(['rm.id', 'rm.number', 'rt.code as room_type', 'fl.name as floor', 'rm.fo_status', 'rm.hk_status', 'p.display_name as guest', 'r.adults', 'r.children', 'r.departure_date']);
        $arrivals = DB::table('pms_reservations')->where('property_id', $this->property->id)->where('arrival_date', $date)->whereIn('status', ['confirmed', 'tentative'])
            ->whereNotNull('room_id')->pluck('room_id')->flip();
        $outages = DB::table('pms_room_outages')->where('date_from', '<=', $date)->where('date_to', '>', $date)->whereNull('released_at')->pluck('type', 'room_id');
        $queued = app(QueueService::class)->byRoom($this->property->id);   // HATA-143: misafiri resepsiyonda bekleyen oda

        return $this->result([['floor', 'text'], ['room', 'text'], ['room_type', 'text'], ['fo_status', 'text'], ['hk_status', 'text'], ['outage', 'text'], ['guest', 'text'],
            ['persons', 'text'], ['movement', 'text']],
            $rows->map(fn ($r) => ['floor' => $r->floor, 'room' => $r->number, 'room_type' => $r->room_type, 'fo_status' => __('pms.history.fo.'.$r->fo_status),
                'hk_status' => __('pms.ooo.hk.'.$r->hk_status), 'outage' => isset($outages[$r->id]) ? strtoupper($outages[$r->id]) : '', 'guest' => $r->guest,
                'persons' => $r->guest ? $r->adults.($r->children ? '+'.$r->children : '') : '',
                'movement' => implode(' ', array_filter([$r->departure_date === $date ? __('pms.reports.due_out') : '', isset($arrivals[$r->id]) ? __('pms.reports.arrival_today') : '',
                    isset($queued[$r->id]) ? __('pms.hkscreen.queue').' '.CarbonImmutable::parse($queued[$r->id]->queued_at)->format('H:i') : '']))]),
            ['floor' => __('pms.reports.total'), 'room' => $rows->count(), 'guest' => $rows->whereNotNull('guest')->count()]);
    }

    private function outOfOrder(): array
    {
        $date = $this->f['from']->toDateString();
        $rows = DB::table('pms_room_outages as o')->join('pms_rooms as rm', 'rm.id', '=', 'o.room_id')->leftJoin('pms_reason_codes as rs', 'rs.id', '=', 'o.reason_code_id')
            ->leftJoin('pms_users as u', 'u.id', '=', 'o.created_by')->where('o.property_id', $this->property->id)->where('o.date_to', '>=', $date)->whereNull('o.released_at')
            ->orderBy('o.date_from')->orderBy('rm.number')->get(['rm.number', 'o.type', 'o.date_from', 'o.date_to', 'rs.name as reason', 'o.note', 'u.username']);

        return $this->result([['room', 'text'], ['type', 'text'], ['from', 'date'], ['to', 'date'], ['nights', 'int'], ['reason', 'text'], ['note', 'text'], ['user', 'text']],
            $rows->map(fn ($r) => ['room' => $r->number, 'type' => strtoupper($r->type), 'from' => $r->date_from, 'to' => $r->date_to,
                'nights' => CarbonImmutable::parse($r->date_from)->diffInDays(CarbonImmutable::parse($r->date_to)) + 1, 'reason' => $r->reason, 'note' => $r->note, 'user' => $r->username]),
            ['room' => __('pms.reports.total'), 'type' => $rows->count()]);
    }

    /** Discrepant Rooms (EKSIK-20): iş günündeki skip / sleep / kişi sayısı uyuşmazlıkları (RoomDiscrepancyService). */
    private function discrepantRooms(): array
    {
        $rows = app(RoomDiscrepancyService::class)->discrepancies($this->property->id);

        return $this->result([['room', 'text'], ['room_type', 'text'], ['floor', 'text'], ['discrepancy', 'text'], ['fo_status', 'text'], ['hk_reported', 'text'],
            ['fo_persons', 'int'], ['hk_persons', 'int'], ['guest', 'text'], ['user', 'text'], ['note', 'text']],
            $rows->map(fn ($r) => ['room' => $r->number, 'room_type' => $r->room_type, 'floor' => $r->floor, 'discrepancy' => __('pms.hk.discrepancy.'.$r->type),
                'fo_status' => __('pms.hk.fo_status.'.($r->fo_occupied ? 'occupied' : 'vacant')), 'hk_reported' => __('pms.hk.fo_status.'.$r->hk_reported),
                'fo_persons' => $r->fo_persons, 'hk_persons' => $r->hk_persons, 'guest' => $r->guest, 'user' => $r->reported_by, 'note' => $r->note]),
            ['room' => __('pms.reports.total'), 'room_type' => $rows->count()]);
    }

    // ------------------------------------------------------------ Doluluk

    private function forecast(): array
    {
        [$from, $to] = [$this->f['from']->toDateString(), $this->f['to']->toDateString()];
        $rooms = (int) DB::table('pms_rooms')->where('property_id', $this->property->id)->where('is_active', true)->where('is_pseudo', false)->whereNull('deleted_at')->count();
        $nights = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.property_id', $this->property->id)->whereBetween('n.stay_date', [$from, $to])->where('n.status', '<>', 'cancelled')->where('r.is_day_use', false)
            ->whereIn('r.status', array_merge(self::SOLD, ['tentative']))->groupBy('n.stay_date')
            ->selectRaw("n.stay_date, SUM(CASE WHEN r.status = 'tentative' THEN 0 ELSE ".self::primary()." END) AS sold, SUM(CASE WHEN r.status = 'tentative' THEN ".self::primary()." ELSE 0 END) AS tentative,
                SUM(CASE WHEN r.status = 'tentative' THEN 0 ELSE n.adults + n.children END) AS persons, SUM(CASE WHEN r.status = 'tentative' THEN 0 ELSE ".$this->nightRevenue()." END) AS revenue")
            ->get()->keyBy(fn ($r) => substr((string) $r->stay_date, 0, 10));
        $this->noteMissingRates($this->nights()->where('r.is_day_use', false)->whereIn('r.status', self::SOLD));
        $moves = fn (string $column) => DB::table('pms_reservations')->where('property_id', $this->property->id)->whereBetween($column, [$from, $to])
            ->whereIn('status', array_merge(self::SOLD, ['tentative']))->groupBy($column)->selectRaw("{$column} AS d, COUNT(*) AS c")->pluck('c', 'd')
            ->mapWithKeys(fn ($c, $d) => [substr((string) $d, 0, 10) => (int) $c]);
        $arrivals = $moves('arrival_date');
        $departures = $moves('departure_date');
        $outages = DB::table('pms_room_outages')->where('property_id', $this->property->id)->where('type', 'ooo')->where('date_from', '<=', $to)->where('date_to', '>', $from)
            ->whereNull('released_at')->get(['date_from', 'date_to']);

        $rows = collect(CarbonPeriod::create($from, $to))->map(function ($day) use ($rooms, $nights, $arrivals, $departures, $outages) {
            $d = $day->toDateString();
            $n = $nights[$d] ?? null;
            $ooo = $outages->filter(fn ($o) => substr((string) $o->date_from, 0, 10) <= $d && substr((string) $o->date_to, 0, 10) > $d)->count();
            $sold = (int) ($n->sold ?? 0);
            $sellable = max(0, $rooms - $ooo);

            return ['date' => $d, 'rooms' => $rooms, 'ooo' => $ooo, 'sold' => $sold, 'tentative' => (int) ($n->tentative ?? 0), 'free' => $sellable - $sold,
                'occupancy' => $sellable ? round($sold * 100 / $sellable, 1) : 0.0, 'arrivals' => $arrivals[$d] ?? 0, 'departures' => $departures[$d] ?? 0,
                'persons' => (int) ($n->persons ?? 0), 'revenue' => round((float) ($n->revenue ?? 0), 2), 'adr' => $sold ? round((float) $n->revenue / $sold, 2) : 0.0];
        });
        $sold = $rows->sum('sold');
        $sellable = $rows->sum(fn ($r) => $r['rooms'] - $r['ooo']);

        return $this->result([['date', 'date'], ['rooms', 'int'], ['ooo', 'int'], ['sold', 'int'], ['tentative', 'int'], ['free', 'int'], ['occupancy', 'pct'],
            ['arrivals', 'int'], ['departures', 'int'], ['persons', 'int'], ['revenue', 'money'], ['adr', 'money']], $rows,
            ['date' => __('pms.reports.total'), 'rooms' => $rows->sum('rooms'), 'ooo' => $rows->sum('ooo'), 'sold' => $sold, 'tentative' => $rows->sum('tentative'), 'free' => $rows->sum('free'),
                'occupancy' => $sellable ? round($sold * 100 / $sellable, 1) : 0.0, 'arrivals' => $rows->sum('arrivals'), 'departures' => $rows->sum('departures'),
                'persons' => $rows->sum('persons'), 'revenue' => round($rows->sum('revenue'), 2), 'adr' => $sold ? round($rows->sum('revenue') / $sold, 2) : 0.0]);
    }

    /**
     * Yönetim raporu: gün, ay başından, yıl başından; geçen yılın aynı dönemiyle. Gelir folyo kayıtlarından (net), satılan oda gece
     * satırlarından. EKSIK-48: altı dönem tek seferde okunur (gece ve gelir için günlük gruplu birer sorgu, bu yıl + geçen yıl aralığı);
     * dönem toplamları PHP'de. Gelir sorgusu pms_postings kapsayan dizininden karşılanır.
     */
    private function manager(): array
    {
        $d = $this->f['from'];
        $periods = [];
        foreach (['day' => [$d, $d], 'mtd' => [$d->startOfMonth(), $d], 'ytd' => [$d->startOfYear(), $d]] as $key => [$a, $b]) {
            $periods[$key] = [$a, $b];
            $periods[$key.'_ly'] = [$a->subYear(), $b->subYear()];
        }
        $stats = $this->periodStats($this->property, $periods);
        // Bütçe (pms_budgets; docs/10 §10.5): yıl içinde bütçe girilmişse gün / ay / yıl bütçe kolonları (Suite8 Manager Report)
        $budget = app(Budget::class);
        $withBudget = $budget->exists((int) $this->property->id, $d->startOfYear(), $d->endOfYear());
        $budgets = $withBudget ? collect(['day', 'mtd', 'ytd'])->mapWithKeys(fn ($k) => [$k.'_budget' => $budget->figures((int) $this->property->id, ...$periods[$k])])->all() : [];
        $order = $withBudget ? ['day', 'day_budget', 'day_ly', 'mtd', 'mtd_budget', 'mtd_ly', 'ytd', 'ytd_budget', 'ytd_ly'] : ['day', 'day_ly', 'mtd', 'mtd_ly', 'ytd', 'ytd_ly'];
        $value = fn (string $k, string $m) => str_ends_with($k, '_budget') ? ($budgets[$k][$m] ?? null) : $stats[$k][$m];
        $rows = collect(self::MANAGER_METRICS)
            ->map(fn ($m) => ['metric' => __('pms.reports.metric.'.$m)] + collect($order)->mapWithKeys(fn ($k) => [$k => $value($k, $m)])->all() + ['type' => in_array($m, ['occupancy'], true) ? 'pct' : (in_array($m, ['rooms_available', 'rooms_sold', 'comp_rooms', 'day_use_rooms', 'persons'], true) ? 'int' : 'money')]);
        // Manuel istatistikler (pms_manual_statistics; Suite8 Manual Statistics): girilen sayaçlar aynı dönemlerle
        $manual = app(ManualStatistics::class)->periodSums((int) $this->property->id, array_intersect_key($periods, array_flip(['day', 'day_ly', 'mtd', 'mtd_ly', 'ytd', 'ytd_ly'])));
        if ($manual !== []) {
            $rows->push(['metric' => __('pms.reports.metric.manual_statistics'), 'type' => 'text']);
            foreach ($manual as $code) {
                $whole = collect($code['sums'])->every(fn ($v) => floor($v) == $v);
                $rows->push(['metric' => $code['code'].' — '.$code['name']] + $code['sums'] + ['type' => $whole ? 'int' : 'money']);
            }
        }

        return ['columns' => array_merge([['metric', 'text']], array_map(fn ($k) => [$k, 'row'], $order)), 'rows' => $rows->all(), 'totals' => null];
    }

    /** Manager raporunun gösterge satırları (sırasıyla). */
    public const MANAGER_METRICS = ['rooms_available', 'rooms_sold', 'comp_rooms', 'day_use_rooms', 'occupancy', 'persons', 'adr', 'adr_incl_comp', 'revpar', 'room_revenue', 'day_use_revenue', 'fnb_revenue', 'other_revenue', 'total_revenue'];

    /**
     * Bütçe / Gerçekleşen (docs/10 §10.5): aralığın gerçekleşeni (Manager raporuyla aynı hesap), bütçesi, farkı ve geçen yıl.
     */
    private function budgetActual(): array
    {
        [$from, $to] = [$this->f['from'], $this->f['to']];
        $stats = $this->periodStats($this->property, ['actual' => [$from, $to], 'ly' => [$from->subYear(), $to->subYear()]]);
        $budget = app(Budget::class)->figures((int) $this->property->id, $from, $to);
        $rows = [];
        foreach (Budget::COMPARED as $m) {
            $actual = $stats['actual'][$m];
            $b = $budget[$m] ?? null;
            $ly = $stats['ly'][$m];
            $type = $m === 'occupancy' ? 'pct' : (in_array($m, ['rooms_available', 'rooms_sold'], true) ? 'int' : 'money');
            $pct = fn ($base) => $base !== null && (float) $base != 0.0 && $m !== 'occupancy' ? round(($actual - $base) * 100 / $base, 1) : null;
            $rows[] = ['metric' => __('pms.reports.metric.'.$m), 'actual_value' => $actual, 'budget_value' => $b, 'variance' => $b === null ? null : ($type === 'int' ? (int) ($actual - $b) : round($actual - $b, $type === 'pct' ? 1 : 2)),
                'variance_pct' => $pct($b), 'last_year' => $ly, 'ly_variance_pct' => $pct($ly), 'type' => $type];
        }

        return $this->result([['metric', 'text'], ['actual_value', 'row'], ['budget_value', 'row'], ['variance', 'row'], ['variance_pct', 'pct'], ['last_year', 'row'], ['ly_variance_pct', 'pct']], $rows, null);
    }

    /**
     * Dönem başına oda / doluluk / gelir göstergeleri (Manager raporu, Bütçe / Gerçekleşen, bütçe ekranı aynı hesabı kullanır).
     * Dönemler birleştirilerek (çakışan / bitişik aralıklar tek aralık) birkaç sorguyla okunur.
     *
     * @param  array<string, array{0: CarbonImmutable, 1: CarbonImmutable}>  $periods
     * @return array<string, array<string, int|float>>
     */
    public function periodStats(Property $property, array $periods): array
    {
        $this->property = $property;
        $spans = collect($periods)->map(fn ($p) => [$p[0]->toDateString(), $p[1]->toDateString()])->sortBy(fn ($r) => $r[0])->values();
        $ranges = [];
        foreach ($spans as [$a, $b]) {
            $last = count($ranges) - 1;
            if ($last >= 0 && $a <= CarbonImmutable::parse($ranges[$last][1])->addDay()->toDateString()) {
                $ranges[$last][1] = max($ranges[$last][1], $b);
            } else {
                $ranges[] = [$a, $b];
            }
        }
        $inRanges = function ($q, string $column) use ($ranges) {
            $q->where(function ($w) use ($ranges, $column) {
                foreach ($ranges as $r) {
                    $w->orWhereBetween($column, $r);
                }
            });
        };
        $min = $ranges[0][0];
        $max = max(array_column($ranges, 1));
        $day = fn ($v) => substr((string) $v, 0, 10);

        $rooms = (int) DB::table('pms_rooms')->where('property_id', $this->property->id)->where('is_active', true)->where('is_pseudo', false)->whereNull('deleted_at')->count();
        $outages = DB::table('pms_room_outages')->where('property_id', $this->property->id)->where('type', 'ooo')
            ->where('date_from', '<=', $max)->where('date_to', '>', $min)->get(['date_from', 'date_to']);
        // SORU-5: ücretsiz (comp) / otel kullanımı (HU) odalar — gece işareti ya da fiyat kodunun Complimentary tipi; dolulukta sayılır, ADR'de değil
        $compHu = "(n.is_complimentary = 1 OR n.is_house_use = 1 OR rc.complimentary_type IN ('comp', 'house_use'))";
        $nights = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'n.rate_code_id')
            ->where('n.property_id', $this->property->id)->tap(fn ($q) => $inRanges($q, 'n.stay_date'))
            ->where('n.status', '<>', 'cancelled')->where('r.is_day_use', false)->whereIn('r.status', self::SOLD)
            ->groupBy('n.stay_date')->selectRaw('n.stay_date AS d, SUM('.self::primary().') AS c, SUM(n.adults + n.children) AS p, SUM(CASE WHEN '.$compHu.' THEN '.self::primary().' ELSE 0 END) AS comp')->get()
            ->keyBy(fn ($r) => $day($r->d));
        // Low e: günübirlik (day use) odalar ayrı satır; Suite8 gibi ADR'nin oda sayısına da gelirine de girmez (geliri oda gelirinde ve RevPAR'da kalır)
        $dayUse = DB::table('pms_reservations')->where('property_id', $this->property->id)->where('is_day_use', true)->whereIn('status', self::SOLD)
            ->tap(fn ($q) => $inRanges($q, 'arrival_date'))->groupBy('arrival_date')->selectRaw('arrival_date AS d, COUNT(*) AS c')->get()
            ->keyBy(fn ($r) => $day($r->d));
        // performans: günlük gelir kapsayan dizinden (folyo / rezervasyon birleşimi yok); günübirlik oda geliri ayrı, yalnız günübirlik
        // rezervasyonların folyolarından
        $revenue = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $this->property->id)->tap(fn ($q) => $inRanges($q, 'p.business_date'))->where('t.type', 'revenue')
            ->groupBy('p.business_date')
            ->selectRaw("p.business_date AS d, SUM(CASE WHEN t.revenue_bucket = 'room' THEN p.net_amount ELSE 0 END) AS room,
                SUM(CASE WHEN t.revenue_bucket IN ('food', 'beverage', 'breakfast', 'lunch', 'dinner', 'minibar') THEN p.net_amount ELSE 0 END) AS fnb,
                SUM(p.net_amount) AS total")->get()
            ->keyBy(fn ($r) => $day($r->d));
        $dayUseRevenue = DB::table('pms_reservations as dr')->join('pms_folios as df', 'df.reservation_id', '=', 'dr.id')
            ->join('pms_postings as p', 'p.folio_id', '=', 'df.id')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('dr.property_id', $this->property->id)->where('dr.is_day_use', true)->tap(fn ($q) => $inRanges($q, 'p.business_date'))
            ->where('t.type', 'revenue')->where('t.revenue_bucket', 'room')
            ->groupBy('p.business_date')->selectRaw('p.business_date AS d, SUM(p.net_amount) AS day_use')->pluck('day_use', 'd')
            ->mapWithKeys(fn ($v, $d) => [$day($d) => (float) $v]);
        foreach ($revenue as $d => $r) {
            $r->day_use = $dayUseRevenue[$d] ?? 0.0;
        }

        $stats = [];
        foreach ($periods as $key => [$from, $to]) {
            [$f, $t] = [$from->toDateString(), $to->toDateString()];
            $within = fn ($rows) => $rows->filter(fn ($r, $date) => $date >= $f && $date <= $t);
            $sold = $within($nights);
            $rev = $within($revenue);
            // Arıza [başlangıç, bitiş): bitiş günü oda satılabilir (HATA-16)
            $end = $to->addDay()->toDateString();
            $ooo = (int) $outages->filter(fn ($o) => $day($o->date_from) <= $t && $day($o->date_to) > $f)
                ->sum(fn ($o) => max(0, (int) CarbonImmutable::parse(max($day($o->date_from), $f))->diffInDays(CarbonImmutable::parse(min($day($o->date_to), $end)))));
            $available = max(0, $rooms * ((int) $from->diffInDays($to) + 1) - $ooo);
            $soldCount = (int) $sold->sum(fn ($r) => (int) $r->c);
            $paid = $soldCount - (int) $sold->sum(fn ($r) => (int) $r->comp);
            $room = round((float) $rev->sum(fn ($r) => (float) $r->room), 2);
            $dayUseRevenue = round((float) $rev->sum(fn ($r) => (float) $r->day_use), 2);
            $adrRevenue = $room - $dayUseRevenue;
            $total = round((float) $rev->sum(fn ($r) => (float) $r->total), 2);
            $fnb = round((float) $rev->sum(fn ($r) => (float) $r->fnb), 2);
            $stats[$key] = ['rooms_available' => $available, 'rooms_sold' => $soldCount, 'occupancy' => $available ? round($soldCount * 100 / $available, 1) : 0.0,
                'comp_rooms' => $soldCount - $paid, 'day_use_rooms' => (int) $within($dayUse)->sum(fn ($r) => (int) $r->c), 'persons' => (int) $sold->sum(fn ($r) => (int) $r->p),
                'adr' => $paid > 0 ? round($adrRevenue / $paid, 2) : 0.0, 'adr_incl_comp' => $soldCount ? round($adrRevenue / $soldCount, 2) : 0.0, 'revpar' => $available ? round($room / $available, 2) : 0.0,
                'room_revenue' => $room, 'day_use_revenue' => $dayUseRevenue, 'fnb_revenue' => $fnb, 'other_revenue' => round($total - $room - $fnb, 2), 'total_revenue' => $total];
        }

        return $stats;
    }

    // ------------------------------------------------------------ Finans

    private function departmentTotals(): array
    {
        // Suite8 departman toplamları gibi türe göre gruplu (gelir, ödeme, paid-out …), grup içinde kod sırası
        $types = array_keys(__('pms.dc.types'));
        $rows = $this->postings()->groupBy('t.code', 't.name', 't.type')
            ->selectRaw('t.code, t.name, t.type, COUNT(*) AS cnt, SUM(p.quantity) AS qty, SUM(p.net_amount) AS net, SUM(p.tax_amount) AS tax, SUM(p.amount) AS gross')->get()
            ->sortBy(fn ($r) => sprintf('%02d%012d%s', (int) array_search($r->type, $types, true), (int) $r->code, $r->code))->values();
        $revenue = $rows->where('type', 'revenue');

        return $this->result([['code', 'text'], ['name', 'text'], ['type', 'text'], ['count', 'int'], ['quantity', 'int'], ['net', 'money'], ['tax_amount', 'money'], ['gross', 'money']],
            $rows->map(fn ($r) => ['_group' => $r->type, 'code' => $r->code, 'name' => $r->name, 'type' => __('pms.dc.types.'.$r->type), 'count' => (int) $r->cnt, 'quantity' => (int) round((float) $r->qty),
                'net' => round((float) $r->net, 2), 'tax_amount' => round((float) $r->tax, 2), 'gross' => round((float) $r->gross, 2)]),
            ['code' => __('pms.reports.revenue_total'), 'count' => (int) $revenue->sum('cnt'), 'net' => round($revenue->sum('net'), 2), 'tax_amount' => round($revenue->sum('tax'), 2), 'gross' => round($revenue->sum('gross'), 2)],
            ['by' => 'type', 'sum' => ['count', 'quantity', 'net', 'tax_amount', 'gross']]);
    }

    private function dailyRevenue(): array
    {
        $buckets = ['room', 'food', 'beverage', 'other'];
        $data = $this->postings()->where('t.type', 'revenue')->groupBy('p.business_date', 't.revenue_bucket')
            ->selectRaw('p.business_date, t.revenue_bucket, SUM(p.net_amount) AS net')->get()
            ->groupBy(fn ($r) => substr((string) $r->business_date, 0, 10));
        $bucket = fn (?string $b) => match ($b) {
            'room' => 'room', 'food', 'breakfast', 'lunch', 'dinner' => 'food', 'beverage', 'minibar' => 'beverage', default => 'other'
        };
        $rows = collect(CarbonPeriod::create($this->f['from'], $this->f['to']))->map(function ($day) use ($data, $bucket, $buckets) {
            $row = ['date' => $day->toDateString()] + array_fill_keys($buckets, 0.0);
            foreach ($data[$day->toDateString()] ?? [] as $r) {
                $row[$bucket($r->revenue_bucket)] = round($row[$bucket($r->revenue_bucket)] + (float) $r->net, 2);
            }

            return $row + ['total' => round(array_sum(array_intersect_key($row, array_flip($buckets))), 2)];
        });

        return $this->result(array_merge([['date', 'date']], array_map(fn ($b) => ['rev_'.$b, 'money'], $buckets), [['total', 'money']]),
            $rows->map(fn ($r) => ['date' => $r['date'], 'total' => $r['total']] + collect($buckets)->mapWithKeys(fn ($b) => ['rev_'.$b => $r[$b]])->all()),
            ['date' => __('pms.reports.total'), 'total' => round($rows->sum('total'), 2)] + collect($buckets)->mapWithKeys(fn ($b) => ['rev_'.$b => round($rows->sum($b), 2)])->all());
    }

    /** Low f: kaydın kaynağı dil dosyasından (pms.reports.posting_sources); tanımsız anahtar olduğu gibi. */
    public static function postingSource(?string $source): string
    {
        $source = (string) $source;

        return $source !== '' && Lang::has('pms.reports.posting_sources.'.$source) ? __('pms.reports.posting_sources.'.$source) : $source;
    }

    private function journal(): array
    {
        $date = $this->f['from']->toDateString();
        $rows = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'p.room_id')->leftJoin('pms_users as u', 'u.id', '=', 'p.posted_by')
            ->where('p.property_id', $this->property->id)->where('p.business_date', $date)->when($this->f['user'], fn ($q, $u) => $q->where('p.posted_by', $u))
            ->orderBy('p.id')->get(['p.created_at', 'rm.number as room', 'f.folio_number', 'f.name as account', 't.code', 'p.description', 'p.quantity', 'p.amount', 'p.source',
                'p.reversal_of_id', 'u.username', 'p.foreign_currency', 'p.foreign_amount']);

        return $this->result([['time', 'text'], ['room', 'text'], ['folio', 'text'], ['code', 'text'], ['description', 'text'], ['quantity', 'int'], ['amount', 'money'],
            ['foreign', 'text'], ['source', 'text'], ['user', 'text']],
            $rows->map(fn ($r) => ['time' => substr((string) $r->created_at, 11, 5), 'room' => $r->room ?? $r->account, 'folio' => $r->folio_number, 'code' => $r->code,
                'description' => ($r->reversal_of_id ? '↺ ' : '').$r->description, 'quantity' => (int) round((float) $r->quantity), 'amount' => round((float) $r->amount, 2),
                'foreign' => $r->foreign_currency ? number_format((float) $r->foreign_amount, 2, ',', '.').' '.$r->foreign_currency : '', 'source' => self::postingSource($r->source), 'user' => $r->username]),
            ['time' => __('pms.reports.total'), 'description' => $rows->count(), 'amount' => round($rows->sum('amount'), 2)]);
    }

    private function cashier(): array
    {
        $rows = $this->postings()->whereIn('t.type', ['payment', 'deposit', 'paid_out'])->leftJoin('pms_users as u', 'u.id', '=', 'p.posted_by')
            ->when($this->f['user'], fn ($q, $u) => $q->where('p.posted_by', $u))
            ->groupBy('u.id', 'u.username', 't.code', 't.name', 'p.foreign_currency')->orderBy('u.username')->orderByRaw('CAST(t.code AS UNSIGNED)')
            ->selectRaw('u.id AS user_id, u.username, t.code, t.name, p.foreign_currency, COUNT(*) AS cnt, SUM(-p.amount) AS base, SUM(-COALESCE(p.foreign_amount, p.amount)) AS fx')->get();
        // Cari hesap (A/R) tahsilatları
        $ar = DB::table('pms_ar_payments as a')->join('pms_transaction_codes as t', 't.id', '=', 'a.transaction_code_id')->leftJoin('pms_users as u', 'u.id', '=', 'a.posted_by')
            ->where('a.property_id', $this->property->id)->whereBetween('a.business_date', [$this->f['from']->toDateString(), $this->f['to']->toDateString()])
            ->when($this->f['user'], fn ($q, $u) => $q->where('a.posted_by', $u))
            ->groupBy('u.id', 'u.username', 't.code', 't.name')
            ->selectRaw('u.id AS user_id, u.username, t.code, t.name, NULL AS foreign_currency, COUNT(*) AS cnt, SUM(a.amount) AS base, SUM(a.amount) AS fx')->get()
            ->each(fn ($r) => $r->name .= ' (A/R)');
        $rows = $rows->concat($ar)->sortBy(fn ($r) => ($r->username ?? '').sprintf('%010d', (int) $r->code))->values();

        return $this->result([['user', 'text'], ['code', 'text'], ['name', 'text'], ['currency', 'text'], ['count', 'int'], ['amount_fx', 'money'], ['amount_base', 'money']],
            $rows->map(fn ($r) => ['_group' => $r->user_id ? 'u'.$r->user_id : 'system', 'user' => $r->username ?? __('pms.audit_log.system'), 'code' => $r->code, 'name' => $r->name, 'currency' => $r->foreign_currency ?: $this->property->base_currency,
                'count' => (int) $r->cnt, 'amount_fx' => round((float) $r->fx, 2), 'amount_base' => round((float) $r->base, 2)]),
            ['user' => __('pms.reports.total'), 'count' => (int) $rows->sum('cnt'), 'amount_base' => round($rows->sum('base'), 2)],
            ['by' => 'user', 'sum' => ['count', 'amount_base']]);   // Suite8 kasiyer raporu: kasiyer başına grup ve toplam (döviz tutarı karışık para biriminde toplanmaz)
    }

    /**
     * A4 Credit Limit Report (Suite8 gece denetimi paketi): kredi limitini aşan açık hesaplar, en çok aşan önce. Limit ve bakiye kapsamı
     * CreditLimitService'ten (folyo → rezervasyon → Genel Ayarlar varsayılanı); gece kapanışında oda ücretleri yazıldıktan sonraki haliyle saklanır.
     */
    private function creditLimit(): array
    {
        $rows = app(CreditLimitService::class)->overLimit($this->property->id);

        return $this->result([['room', 'text'], ['guest', 'text'], ['confirmation', 'text'], ['folio', 'text'], ['source', 'text'],
            ['credit_limit', 'money'], ['balance', 'money'], ['over_limit', 'money']],
            $rows->map(fn ($r) => ['room' => $r->room, 'guest' => $r->guest, 'confirmation' => $r->confirmation_number, 'folio' => $r->folio_number,
                'source' => __('pms.credit.sources.'.$r->source), 'credit_limit' => $r->limit, 'balance' => $r->balance, 'over_limit' => $r->over]),
            ['room' => __('pms.reports.total'), 'guest' => $rows->count(), 'balance' => round($rows->sum('balance'), 2), 'over_limit' => round($rows->sum('over'), 2)]);
    }

    private function openBalances(): array
    {
        $rows = DB::table('pms_folios as f')->leftJoin('pms_reservations as r', 'r.id', '=', 'f.reservation_id')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->leftJoin('pms_profiles as p', 'p.id', '=', 'f.payee_profile_id')->where('f.property_id', $this->property->id)->where('f.status', 'open')
            ->whereRaw('ABS(f.balance) >= 0.01')->orderBy('f.type')->orderBy('rm.number')->orderBy('f.folio_number')
            ->get(['f.folio_number', 'f.type', 'f.window', 'f.name', 'rm.number as room', 'p.display_name', 'r.status', 'r.departure_date', 'f.balance']);

        return $this->result([['folio', 'text'], ['type', 'text'], ['room', 'text'], ['guest', 'text'], ['status', 'text'], ['departure', 'date'], ['balance', 'money']],
            $rows->map(fn ($r) => ['folio' => $r->folio_number.($r->window ? ' / '.$r->window : ''), 'type' => __('pms.reports.folio_types.'.$r->type), 'room' => $r->room,
                'guest' => $r->name ?: $r->display_name, 'status' => $r->status ? __('pms.res.statuses.'.$r->status) : '', 'departure' => $r->departure_date, 'balance' => round((float) $r->balance, 2)]),
            ['folio' => __('pms.reports.total'), 'guest' => $rows->count(), 'balance' => round($rows->sum('balance'), 2)]);
    }

    /**
     * Cari yaşlandırma, hesaplar alfabetik (Suite8 4610 A/R Aging Report - 30, accounts in alphabetical order): hesap başına açık bakiye
     * 30 günlük dönemlere göre; tarih = yaşlandırma günü. Bakiyesi 0 ve silinmiş hesap listelenmez (Suite8'deki iki parametre bizde sabit).
     */
    private function arAging(bool $byType = false): array
    {
        $ar = app(ArService::class);
        $asOf = CarbonImmutable::parse($this->f['from']->toDateString());
        $rows = DB::table('pms_ar_accounts as a')->leftJoin('pms_ar_account_types as t', 't.id', '=', 'a.ar_account_type_id')
            ->where('a.property_id', $this->property->id)->whereNull('a.deleted_at')
            ->when($byType, fn ($q) => $q->orderByRaw('CASE WHEN t.code IS NULL THEN 1 ELSE 0 END')->orderBy('t.code'))->orderBy('a.name')
            ->get(['a.id', 'a.account_number', 'a.name', 'a.credit_limit', 't.id as type_id', 't.code as type_code', 't.name as type_name'])
            ->map(fn ($a) => ['_group' => (string) $a->type_id, 'account' => $a->account_number, 'name' => $a->name, 'account_type' => $a->type_code ? $a->type_code.' '.$a->type_name : '']
                + $ar->aging((int) $a->id, $asOf) + ['credit_limit' => $a->credit_limit !== null ? (float) $a->credit_limit : null])
            ->filter(fn ($r) => abs($r['total']) >= 0.005)->values();
        $sum = fn (string $k) => round($rows->sum($k), 2);
        $money = ['current', 'd30', 'd60', 'd90', 'over90', 'unallocated', 'total'];

        return $this->result(array_merge([['account', 'text'], ['name', 'text']], $byType ? [['account_type', 'text']] : [],
            array_map(fn ($k) => [$k, 'money'], $money), [['credit_limit', 'money']]),
            $rows->map(fn ($r) => array_intersect_key($r, array_flip(array_merge($byType ? ['_group', 'account_type'] : [], ['account', 'name', 'credit_limit'], $money)))),
            ['account' => __('pms.reports.total'), 'name' => $rows->count()] + array_combine($money, array_map($sum, $money)),
            $byType ? ['by' => 'account_type', 'sum' => $money] : null);
    }

    /**
     * Suite8 4589 Simple Commission (Miscellaneous Manual s.105): acentaya göre gruplu, rezervasyon başına onay no, misafir, giriş, çıkış, gece,
     * oda, komisyon %, komisyon; acenta başına esas tutar, komisyon ve oda gecesi toplamı. Kaynak acenta komisyonları (pms_commissions;
     * çıkışta hesaplanır), çıkış tarihi aralıkta, iptal edilen satır hariç. Suite8'deki şirket / kaynak türü bizde yok (komisyon yalnız acentada).
     */
    private function commission(): array
    {
        $rows = DB::table('pms_commissions as c')->join('pms_reservations as r', 'r.id', '=', 'c.reservation_id')->join('pms_profiles as ag', 'ag.id', '=', 'c.agent_profile_id')
            ->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->where('c.property_id', $this->property->id)->where('c.status', '!=', 'cancelled')
            ->whereBetween('r.departure_date', [$this->f['from']->toDateString(), $this->f['to']->toDateString()])
            ->orderBy('ag.display_name')->orderBy('ag.id')->orderBy('r.departure_date')->orderBy('r.confirmation_number')
            ->get(['c.agent_profile_id', 'ag.display_name as agent', 'r.confirmation_number', 'p.display_name as guest', 'r.arrival_date', 'r.departure_date', 'c.nights', 'r.nights as res_nights',
                'rm.number as room', 'c.percent', 'c.amount_per_night', 'c.base_amount', 'c.commission_amount', 'c.status']);

        return $this->result([['agent', 'text'], ['confirmation', 'text'], ['guest', 'text'], ['arrival', 'date'], ['departure', 'date'], ['nights', 'int'], ['room', 'text'],
            ['commission_pct', 'pct'], ['commission_base', 'money'], ['commission', 'money'], ['status', 'text']],
            $rows->map(fn ($r) => ['_group' => $r->agent_profile_id, '_group_hint' => __('pms.reports.profile_no', ['id' => $r->agent_profile_id]), 'agent' => $r->agent, 'confirmation' => $r->confirmation_number, 'guest' => $r->guest, 'arrival' => $r->arrival_date,
                'departure' => $r->departure_date, 'nights' => (int) ($r->nights ?: $r->res_nights), 'room' => $r->room,
                'commission_pct' => $r->percent !== null ? (float) $r->percent : null, 'commission_base' => round((float) $r->base_amount, 2),
                'commission' => round((float) $r->commission_amount, 2), 'status' => __('pms.comm.statuses.'.$r->status)]),
            ['confirmation' => __('pms.reports.total'), 'guest' => $rows->count(), 'nights' => (int) $rows->sum(fn ($r) => $r->nights ?: $r->res_nights),
                'commission_base' => round($rows->sum('base_amount'), 2), 'commission' => round($rows->sum('commission_amount'), 2)],
            ['by' => 'agent', 'sum' => ['nights', 'commission_base', 'commission']]);
    }

    /** Suite8 4609 A/R Aging Report - 30 (accounts grouped by type): aynı yaşlandırma, hesap türüne göre gruplu, tür başına toplam. */
    private function arAgingByType(): array
    {
        return $this->arAging(true);
    }

    /**
     * Suite8 Trial Balance: günün defter hareketleri — misafir defteri (açılış + borç − alacak = kapanış, kalemleriyle), depozito defteri,
     * cari (A/R) defteri. Açılış o güne kadarki bütün kayıtların toplamıdır (gece kapanışı defter tablosundan bağımsız, geçmiş gün de alınır).
     * İş günü ya da sonrası seçilirse misafir + depozito kapanışı açık folyo bakiyeleriyle karşılaştırılır (kontrol satırı).
     */
    private function trialBalance(): array
    {
        $day = $this->f['from']->toDateString();
        $p = $this->property->id;
        $rows = collect();
        $line = function (string $ledger, string $key, float $amount, bool $strong = false) use (&$rows) {
            $rows->push(['ledger' => __('pms.reports.tb.ledgers.'.$ledger), 'line' => ($strong ? '' : '  ').__('pms.reports.tb.lines.'.$key), 'amount' => round($amount, 2)]);
        };
        // Gece kapanışında yazılmış gün bakiyesi varsa açılış / kapanış ondan (pms_ledger_balances); hareket satırları kayıtlardan
        $ledgers = app(LedgerBalanceService::class);
        $close = function (string $ledger, float $opening, float $moves) use ($ledgers, $p, $day, $line, &$rows) {
            $stored = $ledgers->stored($p, $day, $ledger);
            if ($stored && abs((float) $stored->closing - ((float) $stored->opening + $moves)) >= 0.005) {
                $rows->push(['ledger' => __('pms.reports.tb.ledgers.'.$ledger), 'line' => '  '.__('pms.reports.tb_snapshot_difference'),
                    'amount' => round((float) $stored->closing - ((float) $stored->opening + $moves), 2)]);
            }
            $line($ledger, 'closing', $stored ? (float) $stored->closing : $opening + $moves, true);
        };
        foreach (['guest', 'deposit'] as $ledger) {
            $opening = (float) ($ledgers->stored($p, $day, $ledger)->opening
                ?? DB::table('pms_postings')->where('property_id', $p)->where('ledger', $ledger)->where('business_date', '<', $day)->sum('amount'));
            $moves = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.property_id', $p)
                ->where('p.ledger', $ledger)->where('p.business_date', $day)->get(['p.amount', 'p.kind', 't.type', 't.payment_kind'])
                ->groupBy(fn ($r) => match (true) {
                    $r->kind === 'deposit_transfer' => 'deposit_transfer',
                    $r->type === 'revenue' => 'revenue',
                    $r->type === 'paid_out' => 'paid_out',
                    $r->type === 'deposit' => 'deposits',
                    $r->type === 'payment' && $r->payment_kind === 'city_ledger' => 'city_ledger',
                    $r->type === 'payment' => 'payments',
                    default => 'other',
                })->map(fn ($g) => (float) $g->sum('amount'));
            $line($ledger, 'opening', $opening, true);
            foreach (['revenue', 'paid_out', 'other', 'deposits', 'deposit_transfer', 'payments', 'city_ledger'] as $key) {
                if (isset($moves[$key])) {
                    $line($ledger, $key, $moves[$key]);
                }
            }
            $close($ledger, $opening, (float) $moves->sum());
        }
        $ar = fn (string $op) => (float) DB::table('pms_ar_invoices')->where('property_id', $p)->where('business_date', $op, $day)->sum('amount')
            - (float) DB::table('pms_ar_payments')->where('property_id', $p)->where('business_date', $op, $day)->sum('amount');
        $arOpening = (float) ($ledgers->stored($p, $day, 'ar')->opening ?? $ar('<'));
        $line('ar', 'opening', $arOpening, true);
        $line('ar', 'ar_invoices', (float) DB::table('pms_ar_invoices')->where('property_id', $p)->where('business_date', $day)->where('kind', '!=', 'write_off')->sum('amount'));
        $writeOffs = (float) DB::table('pms_ar_invoices')->where('property_id', $p)->where('business_date', $day)->where('kind', 'write_off')->sum('amount');
        if (abs($writeOffs) >= 0.005) {   // Suite8 A/R write-off
            $rows->push(['ledger' => __('pms.reports.tb.ledgers.ar'), 'line' => '  '.__('pms.reports.tb_ar_write_offs'), 'amount' => round($writeOffs, 2)]);
        }
        $line('ar', 'ar_payments', -(float) DB::table('pms_ar_payments')->where('property_id', $p)->where('business_date', $day)->sum('amount'));
        $close('ar', $arOpening, $ar('='));
        if ($day >= $this->property->current_business_date->toDateString()) {
            $closing = (float) DB::table('pms_postings')->where('property_id', $p)->whereIn('ledger', ['guest', 'deposit'])->where('business_date', '<=', $day)->sum('amount');
            $folios = (float) DB::table('pms_folios')->where('property_id', $p)->sum('balance');
            $line('control', 'folio_balances', $folios, true);
            $line('control', 'difference', $folios - $closing, true);
        }

        return $this->result([['ledger', 'text'], ['line', 'text'], ['amount', 'money']], $rows, null);
    }

    private function tax(): array
    {
        $rows = DB::table('pms_posting_taxes as pt')->join('pms_postings as p', 'p.id', '=', 'pt.posting_id')->join('pms_taxes as x', 'x.id', '=', 'pt.tax_id')
            ->where('p.property_id', $this->property->id)->whereBetween('p.business_date', [$this->f['from']->toDateString(), $this->f['to']->toDateString()])
            ->groupBy('x.code', 'x.name', 'pt.rate')->orderBy('pt.rate')
            ->selectRaw('x.code, x.name, pt.rate, COUNT(*) AS cnt, SUM(pt.base_amount) AS base, SUM(pt.tax_amount) AS tax')->get();

        return $this->result([['code', 'text'], ['name', 'text'], ['rate', 'pct'], ['count', 'int'], ['base', 'money'], ['tax_amount', 'money'], ['gross', 'money']],
            $rows->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'rate' => round((float) $r->rate, 2), 'count' => (int) $r->cnt, 'base' => round((float) $r->base, 2),
                'tax_amount' => round((float) $r->tax, 2), 'gross' => round((float) $r->base + (float) $r->tax, 2)]),
            ['code' => __('pms.reports.total'), 'count' => (int) $rows->sum('cnt'), 'base' => round($rows->sum('base'), 2), 'tax_amount' => round($rows->sum('tax'), 2),
                'gross' => round($rows->sum('base') + $rows->sum('tax'), 2)]);
    }

    // ------------------------------------------------------------ Fiyat

    /**
     * Suite8 Statistics by Market / Source: satılan gece satırları rezervasyonun pazar segmenti ve kaynak koduna göre — rezervasyon, oda gecesi,
     * kişi, gelir (gece fiyatı, rezervasyon dövizinde), ortalama fiyat ve oda gecesi payı. Kapsam fiyat koduna göre raporla aynı (iptal geceler yok, opsiyonlar dahil).
     */
    private function segmentStatistics(): array
    {
        $rows = collect();
        foreach (['segment' => ['pms_market_segments', 'market_segment_id'], 'source' => ['pms_source_codes', 'source_code_id']] as $kind => [$table, $column]) {
            $data = $this->nights()->leftJoin($table.' as x', 'x.id', '=', 'r.'.$column)->groupBy('x.code', 'x.name', 'n.currency_code')->orderBy('x.code')
                ->selectRaw('x.code, x.name, n.currency_code, COUNT(DISTINCT n.reservation_id) AS res, COUNT(*) AS nights, SUM(n.adults + n.children) AS persons, SUM(n.amount) AS revenue')->get();
            $total = max(1, (int) $data->sum('nights'));
            foreach ($data as $r) {
                $rows->push(['kind' => __('pms.reports.seg.'.$kind), 'code' => (string) $r->code, 'name' => (string) $r->name, 'currency' => $r->currency_code,
                    'reservations' => (int) $r->res, 'room_nights' => (int) $r->nights, 'share' => round((int) $r->nights / $total * 100, 2), 'persons' => (int) $r->persons,
                    'revenue' => round((float) $r->revenue, 2), 'adr' => $r->nights ? round((float) $r->revenue / $r->nights, 2) : 0.0]);
            }
        }

        return $this->result([['kind', 'text'], ['code', 'text'], ['name', 'text'], ['currency', 'text'], ['reservations', 'int'], ['room_nights', 'int'], ['share', 'pct'],
            ['persons', 'int'], ['revenue', 'money'], ['adr', 'money']], $rows, null);
    }

    private function byRateCode(): array
    {
        $rows = $this->nights()->join('pms_rate_codes as rc', 'rc.id', '=', 'n.rate_code_id')->groupBy('rc.code', 'rc.name', 'n.currency_code')->orderBy('n.currency_code')->orderBy('rc.code')
            ->selectRaw('rc.code, rc.name, n.currency_code, COUNT(DISTINCT n.reservation_id) AS res, COUNT(*) AS nights, SUM(n.adults + n.children) AS persons, SUM(n.amount) AS revenue')->get();

        return $this->result([['rate_code', 'text'], ['name', 'text'], ['currency', 'text'], ['reservations', 'int'], ['room_nights', 'int'], ['persons', 'int'], ['revenue', 'money'], ['adr', 'money']],
            $rows->map(fn ($r) => ['rate_code' => $r->code, 'name' => $r->name, 'currency' => $r->currency_code, 'reservations' => (int) $r->res, 'room_nights' => (int) $r->nights,
                'persons' => (int) $r->persons, 'revenue' => round((float) $r->revenue, 2), 'adr' => $r->nights ? round((float) $r->revenue / $r->nights, 2) : 0.0]),
            ['rate_code' => __('pms.reports.total'), 'room_nights' => (int) $rows->sum('nights'), 'persons' => (int) $rows->sum('persons')],
            ['by' => 'currency', 'sum' => ['room_nights', 'persons', 'revenue']]);   // gelir para birimi içinde toplanır (genel toplamda toplanmaz)
    }

    /**
     * P4324 / P4329 kipleri: elle fiyatlı gecelerin kapsamı. period: gecesi tarih aralığında (varsayılan, eski davranış); in_house: şu an
     * içerideki rezervasyonlar (P4324 "In House today": yalnız iş günü gecesi, P4329: konaklamanın bütün geceleri); created: oluşturma tarihi
     * aralıkta; arrival / departure: gelişi / çıkışı aralıkta. Durum kuralı nights() ile aynı (iptal gece yok, opsiyonlar dahil).
     */
    private function overrideNights(bool $todayOnly): Builder
    {
        [$from, $to] = [$this->f['from']->toDateString(), $this->f['to']->toDateString()];
        $q = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('r.property_id', $this->property->id)
            ->where('n.status', '<>', 'cancelled')->whereIn('r.status', array_merge(self::SOLD, ['tentative']))->where('n.is_overridden', true);

        return match ($this->f['mode']) {
            'in_house' => $q->where('r.status', 'in_house')->when($todayOnly, fn ($w) => $w->where('n.stay_date', $this->property->current_business_date->toDateString())),
            'created' => $q->whereBetween('r.created_at', [$this->f['from']->startOfDay()->toDateTimeString(), $this->f['to']->endOfDay()->toDateTimeString()]),
            'arrival' => $q->whereBetween('r.arrival_date', [$from, $to]),
            'departure' => $q->whereBetween('r.departure_date', [$from, $to]),
            default => $q->whereBetween('n.stay_date', [$from, $to]),
        };
    }

    private function rateDiscrepancy(): array
    {
        $rows = $this->overrideNights(true)->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->join('pms_rate_codes as rc', 'rc.id', '=', 'n.rate_code_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'n.room_id')->leftJoin('pms_reason_codes as rs', 'rs.id', '=', 'n.override_reason_code_id')
            ->orderBy('n.stay_date')->orderBy('rm.number')
            ->get(['n.stay_date', 'rm.number as room', 'p.display_name as guest', 'r.confirmation_number', 'rc.code as rate_code', 'n.amount', 'n.currency_code', 'rs.name as reason', 'r.status']);

        return $this->result([['date', 'date'], ['room', 'text'], ['guest', 'text'], ['confirmation', 'text'], ['rate_code', 'text'], ['rate', 'money'], ['currency', 'text'], ['reason', 'text'], ['status', 'text']],
            $rows->map(fn ($r) => ['date' => substr((string) $r->stay_date, 0, 10), 'room' => $r->room, 'guest' => $r->guest, 'confirmation' => $r->confirmation_number, 'rate_code' => $r->rate_code,
                'rate' => round((float) $r->amount, 2), 'currency' => $r->currency_code, 'reason' => $r->reason, 'status' => __('pms.res.statuses.'.$r->status)]),
            ['date' => __('pms.reports.total'), 'guest' => $rows->count()]);
    }

    /**
     * P4329 Rate Discrepancy Detailed: elle fiyatlı geceler rezervasyon rezervasyon (grup başlığı oda · misafir · onay no), gece gece fiyat
     * kodunun o gece verdiği fiyat (RateCalculator: fiyat oda tipi, kişi, çocuk kategorileri) ile yazılan fiyat ve farkı; rezervasyon başına
     * ara toplam (aynı para biriminde). Fiyat kodu o gece fiyat vermiyorsa kod fiyatı ve fark boş.
     */
    private function rateDiscrepancyDetailed(): array
    {
        $rows = $this->overrideNights(false)->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->join('pms_rate_codes as rc', 'rc.id', '=', 'n.rate_code_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'n.room_id')->leftJoin('pms_reason_codes as rs', 'rs.id', '=', 'n.override_reason_code_id')
            ->orderBy('rm.number')->orderBy('p.display_name')->orderBy('r.id')->orderBy('n.stay_date')
            ->get(array_merge(['r.id', 'n.stay_date', 'rm.number as room', 'p.display_name as guest', 'r.confirmation_number', 'n.rate_code_id', 'rc.code as rate_code',
                'n.charge_room_type_id', 'n.adults', 'n.amount', 'n.currency_code', 'n.override_source', 'rs.name as reason', 'r.share_group_id'], array_map(fn ($c) => 'n.'.$c, ChildCategories::FIELDS)));
        $codes = RateCode::query()->whereIn('id', $rows->pluck('rate_code_id')->unique())->get()->keyBy('id');
        $calc = app(RateCalculator::class);
        $data = $rows->map(function ($r) use ($codes, $calc) {
            $bands = array_map(fn ($c) => (int) $r->{$c}, ChildCategories::FIELDS);
            $quote = $calc->quote($codes[$r->rate_code_id], (int) $r->charge_room_type_id, CarbonImmutable::parse($r->stay_date), (int) $r->adults, $bands, sharedRoom: $r->share_group_id !== null);
            $code = $quote->amount !== null ? round((float) $quote->amount, 2) : null;
            $amount = round((float) $r->amount, 2);

            return ['_group' => $r->id, 'reservation' => trim(($r->room ? $r->room.' · ' : '').$r->guest.' · '.$r->confirmation_number), 'date' => substr((string) $r->stay_date, 0, 10),
                'rate_code' => $r->rate_code, 'rate_code_amount' => $code, 'rate' => $amount, 'difference' => $code !== null ? round($amount - $code, 2) : null,
                'currency' => $r->currency_code, 'source' => $r->override_source ? __('pms.reports.override_sources.'.$r->override_source) : '', 'reason' => $r->reason];
        });
        // Üç toplam (kod fiyatı, fiyat, fark) aynı gecelerden: kod fiyatı olmayan gece toplama girmez, Fiyat − Kod fiyatı = Fark kalır
        $coded = $data->filter(fn ($r) => $r['rate_code_amount'] !== null)->values();
        $uncoded = $data->count() - $coded->count();

        $totals = ['date' => __('pms.reports.total'), 'rate_code' => $data->count()] + $this->currencyTotals($coded, ['rate_code_amount', 'rate', 'difference']);
        if ($uncoded > 0) {
            $this->extra['note'] = trim(($this->extra['note'] ?? '').' '.__('pms.reports.uncoded_nights', ['n' => $uncoded]));
        }

        return $this->result([['reservation', 'text'], ['date', 'date'], ['rate_code', 'text'], ['rate_code_amount', 'money'], ['rate', 'money'], ['difference', 'money'],
            ['currency', 'text'], ['source', 'text'], ['reason', 'text']],
            $data, $totals,
            // ara toplam tek para biriminde ve yalnız kod fiyatı olan gecelerden (only)
            ['by' => 'reservation', 'sum' => ['rate_code_amount', 'rate', 'difference'], 'currency' => 'currency', 'only' => 'rate_code_amount']);
    }

    // ------------------------------------------------------------ Ek raporlar (docs/10 OC2, FI3, RT2, RT3, RT6–RT9)

    /** Geçmiş ve tahmin: iş gününden önceki günler gerçekleşen (folyo kayıtlarından oda geliri), sonrakiler rezervasyondan. */
    private function historyForecast(): array
    {
        [$from, $to] = [$this->f['from']->toDateString(), $this->f['to']->toDateString()];
        $bd = $this->property->current_business_date->toDateString();
        $rooms = (int) DB::table('pms_rooms')->where('property_id', $this->property->id)->where('is_active', true)->where('is_pseudo', false)->whereNull('deleted_at')->count();
        $sold = $this->nights()->where('r.is_day_use', false)->whereIn('r.status', self::SOLD)->groupBy('n.stay_date')
            ->selectRaw('n.stay_date AS d, SUM('.self::primary().') AS c, SUM(n.adults + n.children) AS p, SUM('.$this->nightRevenue().') AS amt')->get()->keyBy(fn ($r) => substr((string) $r->d, 0, 10));
        $this->noteMissingRates($this->nights()->where('r.is_day_use', false)->whereIn('r.status', self::SOLD)->where('n.stay_date', '>=', $bd));
        $posted = $this->postings()->where('t.type', 'revenue')->where('t.revenue_bucket', 'room')->groupBy('p.business_date')
            ->selectRaw('p.business_date AS d, SUM(p.net_amount) AS net')->pluck('net', 'd')->mapWithKeys(fn ($v, $d) => [substr((string) $d, 0, 10) => (float) $v]);
        $rows = collect(CarbonPeriod::create($from, $to))->map(function ($day) use ($rooms, $sold, $posted, $bd) {
            $d = $day->toDateString();
            $s = $sold[$d] ?? null;
            $count = (int) ($s->c ?? 0);
            $actual = $d < $bd;
            $revenue = round($actual ? ($posted[$d] ?? 0.0) : (float) ($s->amt ?? 0), 2);

            return ['date' => $d, 'kind' => __($actual ? 'pms.reports.actual' : 'pms.reports.forecast_kind'), 'rooms' => $rooms, 'sold' => $count,
                'occupancy' => $rooms ? round($count * 100 / $rooms, 1) : 0.0, 'persons' => (int) ($s->p ?? 0), 'revenue' => $revenue,
                'adr' => $count ? round($revenue / $count, 2) : 0.0, 'revpar' => $rooms ? round($revenue / $rooms, 2) : 0.0];
        });
        $sum = $rows->sum('sold');
        $cap = $rows->sum('rooms');

        return $this->result([['date', 'date'], ['kind', 'text'], ['rooms', 'int'], ['sold', 'int'], ['occupancy', 'pct'], ['persons', 'int'], ['revenue', 'money'], ['adr', 'money'], ['revpar', 'money']],
            $rows, ['date' => __('pms.reports.total'), 'rooms' => $cap, 'sold' => $sum, 'occupancy' => $cap ? round($sum * 100 / $cap, 1) : 0.0, 'persons' => $rows->sum('persons'),
                'revenue' => round($rows->sum('revenue'), 2), 'adr' => $sum ? round($rows->sum('revenue') / $sum, 2) : 0.0, 'revpar' => $cap ? round($rows->sum('revenue') / $cap, 2) : 0.0]);
    }

    /** Oda bazında gelir: oda geliri (oda kovası) ve diğer gelir, net; satılan gece sayısı. */
    private function revenueByRoom(): array
    {
        $rev = $this->postings()->where('t.type', 'revenue')->whereNotNull('p.room_id')->groupBy('p.room_id')
            ->selectRaw("p.room_id, SUM(CASE WHEN t.revenue_bucket = 'room' THEN p.net_amount ELSE 0 END) AS room, SUM(CASE WHEN t.revenue_bucket = 'room' THEN 0 ELSE p.net_amount END) AS other")
            ->get()->keyBy('room_id');
        $nights = $this->nights()->whereIn('r.status', self::SOLD)->whereNotNull('n.room_id')->groupBy('n.room_id')->selectRaw('n.room_id, COUNT(*) AS c')->pluck('c', 'room_id');
        $rows = $this->rooms()->get(['rm.id', 'rm.number', 'rt.code as room_type'])->map(function ($r) use ($rev, $nights) {
            $x = $rev[$r->id] ?? null;
            $room = round((float) ($x->room ?? 0), 2);
            $other = round((float) ($x->other ?? 0), 2);

            return ['room' => $r->number, 'room_type' => $r->room_type, 'room_nights' => (int) ($nights[$r->id] ?? 0), 'rev_room' => $room, 'rev_other' => $other,
                'total' => round($room + $other, 2), 'adr' => ($nights[$r->id] ?? 0) ? round($room / $nights[$r->id], 2) : 0.0];
        });

        return $this->result([['room', 'text'], ['room_type', 'text'], ['room_nights', 'int'], ['rev_room', 'money'], ['rev_other', 'money'], ['total', 'money'], ['adr', 'money']],
            $rows, ['room' => __('pms.reports.total'), 'room_nights' => $rows->sum('room_nights'), 'rev_room' => round($rows->sum('rev_room'), 2),
                'rev_other' => round($rows->sum('rev_other'), 2), 'total' => round($rows->sum('total'), 2)]);
    }

    /** Doluluk ve ortalama fiyat tahmini, bireysel / grup (blok) ayrımıyla (Fidelio P4473). */
    private function forecastSegment(): array
    {
        $this->noteMissingRates($this->nights()->where('r.is_day_use', false)->whereIn('r.status', self::SOLD));
        $data = $this->nights()->where('r.is_day_use', false)->whereIn('r.status', self::SOLD)->groupBy('n.stay_date')
            ->selectRaw('n.stay_date AS d, SUM(CASE WHEN r.block_id IS NULL THEN '.self::primary().' ELSE 0 END) AS ind, SUM(CASE WHEN r.block_id IS NULL THEN '.$this->nightRevenue().' ELSE 0 END) AS ind_amt,
                SUM(CASE WHEN r.block_id IS NULL THEN 0 ELSE '.self::primary().' END) AS grp, SUM(CASE WHEN r.block_id IS NULL THEN 0 ELSE '.$this->nightRevenue().' END) AS grp_amt')
            ->get()->keyBy(fn ($r) => substr((string) $r->d, 0, 10));
        $rows = collect(CarbonPeriod::create($this->f['from'], $this->f['to']))->map(function ($day) use ($data) {
            $x = $data[$day->toDateString()] ?? null;
            $ind = (int) ($x->ind ?? 0);
            $grp = (int) ($x->grp ?? 0);

            return ['date' => $day->toDateString(), 'ind_rooms' => $ind, 'ind_adr' => $ind ? round((float) $x->ind_amt / $ind, 2) : 0.0,
                'grp_rooms' => $grp, 'grp_adr' => $grp ? round((float) $x->grp_amt / $grp, 2) : 0.0, 'sold' => $ind + $grp,
                'revenue' => round((float) ($x->ind_amt ?? 0) + (float) ($x->grp_amt ?? 0), 2)];
        });

        return $this->result([['date', 'date'], ['ind_rooms', 'int'], ['ind_adr', 'money'], ['grp_rooms', 'int'], ['grp_adr', 'money'], ['sold', 'int'], ['revenue', 'money']],
            $rows, ['date' => __('pms.reports.total'), 'ind_rooms' => $rows->sum('ind_rooms'), 'grp_rooms' => $rows->sum('grp_rooms'), 'sold' => $rows->sum('sold'), 'revenue' => round($rows->sum('revenue'), 2)]);
    }

    /** Acente / şirket / grup bazında, gelişi (kip: çıkışı) tarih aralığında olan rezervasyonların özeti (Fidelio P4333 by Arrival / by Departure). */
    private function acgSummary(): array
    {
        $date = $this->f['mode'] === 'departure' ? 'r.departure_date' : 'r.arrival_date';
        $stays = fn () => DB::table('pms_reservations as r')->where('r.property_id', $this->property->id)
            ->whereBetween($date, [$this->f['from']->toDateString(), $this->f['to']->toDateString()])->whereIn('r.status', array_merge(self::SOLD, ['tentative']));
        $this->noteMissingRates($stays(), true);
        $rows = $stays()->leftJoin('pms_profiles as a', 'a.id', '=', DB::raw('COALESCE(r.agent_profile_id, r.company_profile_id, r.group_profile_id)'))
            ->groupBy('a.id', 'a.display_name', 'a.type')
            ->selectRaw('a.id AS pid, a.display_name, a.type, COUNT(*) AS res, SUM(r.nights) AS nights, SUM(r.adults + r.children) AS persons, SUM('.$this->stayRevenue().') AS revenue')
            ->orderByDesc('revenue')->get();
        $rows = self::profileLabels($rows);

        return $this->result([['agent_company', 'text'], ['type', 'text'], ['reservations', 'int'], ['room_nights', 'int'], ['persons', 'int'], ['revenue', 'money'], ['adr', 'money']],
            $rows->map(fn ($r) => ['agent_company' => $r->display_name ?? __('pms.res.group_none'), 'type' => $r->type ? ProfileService::typeName($r->type) : '',
                'reservations' => (int) $r->res, 'room_nights' => (int) $r->nights, 'persons' => (int) $r->persons, 'revenue' => round((float) $r->revenue, 2),
                'adr' => $r->nights ? round((float) $r->revenue / $r->nights, 2) : 0.0]),
            ['agent_company' => __('pms.reports.total'), 'reservations' => (int) $rows->sum('res'), 'room_nights' => (int) $rows->sum('nights'), 'revenue' => round($rows->sum('revenue'), 2)]);
    }

    /**
     * İçerideki misafirlerin fiyat dağılımı, fiyat koduna göre (Fidelio P4039 Guest in House (date period) Rate Distribution). Tarih aralığının
     * her gecesi: iş gününden önceki gece o gece konaklayanlar (içeride / çıkmış), iş günü şu an içeridekiler, sonraki geceler beklenenler
     * (kesin, içeride, opsiyon — HATA-157 ile aynı kural). Varsayılan tek gün: iş günü (eski davranış). Birden çok gecede "oda" oda gecesidir.
     */
    private function rateDistribution(): array
    {
        $bd = $this->property->current_business_date->toDateString();
        [$from, $to] = [$this->f['from']->toDateString(), $this->f['to']->toDateString()];
        $rows = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->join('pms_rate_codes as rc', 'rc.id', '=', 'n.rate_code_id')
            ->where('r.property_id', $this->property->id)->whereBetween('n.stay_date', [$from, $to])->where('n.status', '<>', 'cancelled')
            ->where(fn ($w) => $w->where(fn ($q) => $q->where('n.stay_date', '<', $bd)->whereIn('r.status', ['in_house', 'checked_out']))
                ->orWhere(fn ($q) => $q->where('n.stay_date', $bd)->where('r.status', 'in_house'))
                ->orWhere(fn ($q) => $q->where('n.stay_date', '>', $bd)->whereIn('r.status', ['confirmed', 'in_house', 'tentative'])->where('r.is_day_use', false)))
            ->groupBy('rc.code', 'rc.name', 'n.currency_code')
            ->selectRaw('rc.code, rc.name, n.currency_code, COUNT(*) AS rooms, SUM(n.adults + n.children) AS persons, MIN(n.amount) AS mn, MAX(n.amount) AS mx, AVG(n.amount) AS av, SUM(n.amount) AS total')
            ->orderBy('rc.code')->get();
        if ($to > $bd) {
            $this->extra['subtitle'] = __($from > $bd ? 'pms.reports.expected_subtitle' : 'pms.reports.expected_part');
        }
        $rooms = $from === $to ? 'rooms' : 'room_nights';

        return $this->result([['rate_code', 'text'], ['name', 'text'], ['currency', 'text'], [$rooms, 'int'], ['persons', 'int'], ['min_rate', 'money'], ['max_rate', 'money'], ['adr', 'money'], ['revenue', 'money']],
            $rows->map(fn ($r) => ['rate_code' => $r->code, 'name' => $r->name, 'currency' => $r->currency_code, $rooms => (int) $r->rooms, 'persons' => (int) $r->persons,
                'min_rate' => round((float) $r->mn, 2), 'max_rate' => round((float) $r->mx, 2), 'adr' => round((float) $r->av, 2), 'revenue' => round((float) $r->total, 2)]),
            ['rate_code' => __('pms.reports.total'), $rooms => (int) $rows->sum('rooms'), 'persons' => (int) $rows->sum('persons')]);
    }

    /** İndirim raporu: indirim departman kodlarına yapılan kayıtlar, rezervasyonun acente / şirket / kaynağına göre (Fidelio P4326). */
    private function discounts(): array
    {
        $rows = $this->postings()->where('t.is_discount', true)->leftJoin('pms_reservations as r', 'r.id', '=', 'p.reservation_id')
            ->leftJoin('pms_profiles as a', 'a.id', '=', DB::raw('COALESCE(r.agent_profile_id, r.company_profile_id, r.source_profile_id)'))
            ->groupBy('a.id', 'a.display_name', 't.code', 't.name')   // HATA-156: kayda göre (aynı adlı iki acenta birleşmez)
            ->selectRaw('a.id AS pid, a.display_name, t.code, t.name, COUNT(*) AS cnt, SUM(p.net_amount) AS net, SUM(p.amount) AS gross')->orderBy('a.display_name')->orderBy('a.id')->orderBy('t.code')->get();
        $rows = self::profileLabels($rows);

        return $this->result([['agent_company', 'text'], ['code', 'text'], ['name', 'text'], ['count', 'int'], ['net', 'money'], ['gross', 'money']],
            $rows->map(fn ($r) => ['agent_company' => $r->display_name ?? __('pms.res.group_none'), 'code' => $r->code, 'name' => $r->name, 'count' => (int) $r->cnt,
                'net' => round((float) $r->net, 2), 'gross' => round((float) $r->gross, 2)]),
            ['agent_company' => __('pms.reports.total'), 'count' => (int) $rows->sum('cnt'), 'net' => round($rows->sum('net'), 2), 'gross' => round($rows->sum('gross'), 2)]);
    }

    /** Bloklar oda tipine göre: kota, alınan, bırakılan, kalan oda gecesi (Fidelio P4375). */
    private function blocksByType(): array
    {
        $rows = DB::table('pms_block_inventory as bi')->join('pms_blocks as b', 'b.id', '=', 'bi.block_id')->join('pms_room_types as t', 't.id', '=', 'bi.room_type_id')
            ->where('b.property_id', $this->property->id)->whereNull('b.deleted_at')->where('b.status', '<>', 'cancelled')
            ->whereBetween('bi.date', [$this->f['from']->toDateString(), $this->f['to']->toDateString()])
            ->groupBy('b.code', 'b.name', 'b.status', 'b.cutoff_date', 't.code')
            ->selectRaw('b.code AS block, b.name, b.status, b.cutoff_date, t.code AS room_type, SUM(bi.allotted) AS a, SUM(bi.picked_up) AS p, SUM(bi.released) AS rl')
            ->orderBy('b.code')->orderBy('t.code')->get();

        return $this->result([['block', 'text'], ['name', 'text'], ['status', 'text'], ['cutoff', 'date'], ['room_type', 'text'], ['allotted', 'int'], ['picked_up', 'int'], ['released', 'int'], ['remaining', 'int']],
            $rows->map(fn ($r) => ['block' => $r->block, 'name' => $r->name, 'status' => __('pms.block.statuses.'.$r->status), 'cutoff' => $r->cutoff_date, 'room_type' => $r->room_type, 'allotted' => (int) $r->a,
                'picked_up' => (int) $r->p, 'released' => (int) $r->rl, 'remaining' => max(0, (int) $r->a - (int) $r->p - (int) $r->rl)]),
            ['block' => __('pms.reports.total'), 'allotted' => (int) $rows->sum('a'), 'picked_up' => (int) $rows->sum('p'), 'released' => (int) $rows->sum('rl')]);
    }

    /** Rezervasyon fiyat değişiklikleri (Fidelio P4341): değişiklik kaydından fiyat kodu, elle fiyat ve toplam tutar değişiklikleri. */
    private function rateChanges(): array
    {
        $keys = ['rate_code_id', 'is_rate_overridden', 'total_room_amount', 'currency_code'];
        $logs = DB::table('pms_audit_logs as l')->leftJoin('pms_users as u', 'u.id', '=', 'l.user_id')->join('pms_reservations as r', 'r.id', '=', 'l.auditable_id')
            ->leftJoin('pms_profiles as g', 'g.id', '=', 'r.profile_id')
            ->where('l.auditable_type', 'reservation')->where('l.action', 'updated')->where('r.property_id', $this->property->id)
            ->whereBetween('l.created_at', [$this->f['from']->startOfDay(), $this->f['to']->endOfDay()])->when($this->f['user'], fn ($q, $u) => $q->where('l.user_id', $u))
            ->orderBy('l.id')->get(['l.created_at', 'l.old_values', 'l.new_values', 'u.username', 'r.confirmation_number', 'g.display_name']);
        $codes = DB::table('pms_rate_codes')->where('property_id', $this->property->id)->pluck('code', 'id');
        $fmt = fn ($k, $v) => match ($k) {
            'rate_code_id' => $codes[$v] ?? $v, 'total_room_amount' => number_format((float) $v, 2, ',', '.'), 'is_rate_overridden' => $v ? '✓' : '—', default => (string) $v
        };
        $rows = [];
        foreach ($logs as $l) {
            $old = (array) json_decode((string) $l->old_values, true);
            $new = (array) json_decode((string) $l->new_values, true);
            foreach (array_intersect($keys, array_keys($new)) as $k) {
                $rows[] = ['time' => CarbonImmutable::parse($l->created_at)->format('d.m.Y H:i'), 'confirmation' => $l->confirmation_number, 'guest' => $l->display_name,
                    'field' => __('pms.reports.rate_fields.'.$k), 'old' => array_key_exists($k, $old) ? $fmt($k, $old[$k]) : '', 'new' => $fmt($k, $new[$k]), 'user' => $l->username];
            }
        }

        return $this->result([['time', 'text'], ['confirmation', 'text'], ['guest', 'text'], ['field', 'text'], ['old', 'text'], ['new', 'text'], ['user', 'text']],
            $rows, ['time' => __('pms.reports.total'), 'guest' => count($rows)]);
    }

    // ------------------------------------------------------------ Rezervasyon listeleri (kaynaksız; numarasız)

    /** İptal / no-show: konaklama tutarı (kayıttaki rezervasyon tutarı) gelire girmez; raporlarda ayrı "iptal / no-show tutarı" sütununda. */
    private const LOST = ['cancelled', 'no_show'];

    /**
     * Oluşturma tarihine göre rezervasyonlar (günün aldığı rezervasyonlar): kaydın oluşturulma zamanı (takvim günü) aralıkta; durumu ne olursa
     * olsun (sonradan iptal edilen de durumuyla). Gelir konaklamanın oda toplamı (iptal geceler hariç), otel para biriminde (geliş günü kuru);
     * iptal / no-show kaydın tutarı gelire ve gece toplamına girmez, ayrı "iptal / no-show tutarı" sütununda yazar.
     */
    private function reservationsCreated(): array
    {
        $rows = fn () => $this->reservations()->whereBetween('r.created_at', [$this->f['from']->startOfDay()->toDateTimeString(), $this->f['to']->endOfDay()->toDateTimeString()]);
        $this->noteMissingRates($rows(), true);
        $data = $rows()->leftJoin('pms_users as u', 'u.id', '=', 'r.created_by')->orderBy('r.created_at')->orderBy('r.id')
            ->selectRaw('r.created_at, r.confirmation_number, p.display_name AS guest, r.arrival_date, r.departure_date, r.nights, rt.code AS room_type, rc.code AS rate_code,
                r.status, COALESCE(ag.display_name, co.display_name) AS firm, COALESCE(NULLIF(r.legacy_created_by, \'\'), u.username) AS username, '.$this->stayRevenue().' AS revenue')->get();

        return $this->result([['created', 'text'], ['confirmation', 'text'], ['guest', 'text'], ['arrival', 'date'], ['departure', 'date'], ['nights', 'int'],
            ['room_type', 'text'], ['rate_code', 'text'], ['status', 'text'], ['agent_company', 'text'], ['user', 'text'], ['revenue', 'money'], ['cancelled_value', 'money']],
            $data->map(fn ($r) => ['created' => CarbonImmutable::parse($r->created_at)->format('d.m.Y H:i'), 'confirmation' => $r->confirmation_number, 'guest' => $r->guest,
                'arrival' => $r->arrival_date, 'departure' => $r->departure_date, 'nights' => (int) $r->nights, 'room_type' => $r->room_type, 'rate_code' => $r->rate_code,
                'status' => __('pms.res.statuses.'.$r->status), 'agent_company' => $r->firm, 'user' => $r->username]
                + (in_array($r->status, self::LOST, true) ? ['revenue' => null, 'cancelled_value' => round((float) $r->revenue, 2)] : ['revenue' => round((float) $r->revenue, 2), 'cancelled_value' => null])),
            ['created' => __('pms.reports.total'), 'confirmation' => $data->count(), 'nights' => (int) $data->whereNotIn('status', self::LOST)->sum('nights'),
                'revenue' => round((float) $data->whereNotIn('status', self::LOST)->sum('revenue'), 2), 'cancelled_value' => round((float) $data->whereIn('status', self::LOST)->sum('revenue'), 2)]);
    }

    /**
     * Bekleme listesi: Reservation → Waitlist ekranıyla aynı liste ve sıra (geliş, öncelik — boş en sonda —, kayıt sırası) ve aynı boş oda
     * hesabı (WaitlistController::available: kalıştaki en az boş oda, müsaitlik tablosundan). Gelişi aralıkta olanlar.
     */
    private function waitlist(): array
    {
        $rows = Reservation::query()->where('property_id', $this->property->id)->where('status', 'waitlist')
            ->with(['profile:id,display_name', 'roomType:id,code', 'rateCode:id,code'])
            ->whereBetween('arrival_date', [$this->f['from']->toDateString(), $this->f['to']->toDateString()])
            ->when($this->f['room_type'], fn ($q, $t) => $q->where('room_type_id', $t))
            ->orderBy('arrival_date')->orderByRaw('CASE WHEN waitlist_priority IS NULL THEN 1 ELSE 0 END')->orderBy('waitlist_priority')->orderBy('id')->get();
        WaitlistController::available($rows, $this->property->id, $this->property->current_business_date->toDateString());
        $reasons = DB::table('pms_reason_codes')->whereIn('id', $rows->pluck('waitlist_reason_code_id')->filter()->unique())->get(['id', 'code', 'name'])->keyBy('id');
        $firms = DB::table('pms_profiles')->whereIn('id', $rows->pluck('agent_profile_id')->merge($rows->pluck('company_profile_id'))->filter()->unique())->pluck('display_name', 'id');

        return $this->result([['arrival', 'date'], ['departure', 'date'], ['nights', 'int'], ['guest', 'text'], ['confirmation', 'text'], ['agent_company', 'text'],
            ['room_type', 'text'], ['persons', 'text'], ['rate_code', 'text'], ['priority', 'int'], ['reason', 'text'], ['free', 'int']],
            $rows->map(fn ($r) => ['arrival' => $r->arrival_date->toDateString(), 'departure' => $r->departure_date->toDateString(), 'nights' => (int) $r->nights,
                'guest' => $r->profile?->display_name, 'confirmation' => $r->confirmation_number, 'agent_company' => $firms[$r->agent_profile_id] ?? $firms[$r->company_profile_id] ?? '',
                'room_type' => $r->roomType?->code, 'persons' => $r->adults.($r->children ? '+'.$r->children : ''), 'rate_code' => $r->rateCode?->code,
                'priority' => $r->waitlist_priority === null ? null : (int) $r->waitlist_priority,
                'reason' => ($x = $reasons[$r->waitlist_reason_code_id] ?? null) ? $x->code.' '.$x->name : '', 'free' => $r->free]),
            ['arrival' => __('pms.reports.total'), 'nights' => (int) $rows->sum('nights'), 'guest' => $rows->count(), 'persons' => $rows->sum('adults').'+'.$rows->sum('children')]);
    }

    /**
     * Vadesi gelen depozitolar: vadesi tarihte ya da önce olan, tam ödenmemiş (bekleyen) depozito istekleri — açık rezervasyonlarınki. İstenen,
     * ödenen ve kalan tutar isteğin para biriminde; ara toplam para birimine göre, genel toplam tek para biriminde (karışıkta para birimi başına not).
     */
    private function depositsDue(): array
    {
        $day = $this->f['from']->toDateString();
        $rows = DB::table('pms_deposit_requests as d')->join('pms_reservations as r', 'r.id', '=', 'd.reservation_id')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->leftJoin('pms_profiles as ag', 'ag.id', '=', 'r.agent_profile_id')->leftJoin('pms_profiles as co', 'co.id', '=', 'r.company_profile_id')
            ->where('r.property_id', $this->property->id)->whereIn('r.status', ['confirmed', 'tentative', 'waitlist', 'in_house'])
            ->where('d.status', 'pending')->where('d.due_date', '<=', $day)->whereColumn('d.paid_amount', '<', 'd.amount')
            ->orderBy('d.currency_code')->orderBy('d.due_date')->orderBy('r.arrival_date')
            ->get(['d.due_date', 'd.amount', 'd.paid_amount', 'd.currency_code', 'r.confirmation_number', 'p.display_name AS guest', 'r.arrival_date', 'r.status',
                DB::raw('COALESCE(ag.display_name, co.display_name) AS firm')]);
        $data = $rows->map(fn ($r) => ['currency' => $r->currency_code, 'due_date' => substr((string) $r->due_date, 0, 10), 'overdue' => (int) CarbonImmutable::parse($r->due_date)->diffInDays($this->f['from']),
            'confirmation' => $r->confirmation_number, 'guest' => $r->guest, 'agent_company' => $r->firm, 'arrival' => $r->arrival_date, 'status' => __('pms.res.statuses.'.$r->status),
            'requested' => round((float) $r->amount, 2), 'paid' => round((float) $r->paid_amount, 2), 'open' => round((float) $r->amount - (float) $r->paid_amount, 2)]);

        return $this->result([['currency', 'text'], ['due_date', 'date'], ['overdue', 'int'], ['confirmation', 'text'], ['guest', 'text'], ['agent_company', 'text'], ['arrival', 'date'],
            ['status', 'text'], ['requested', 'money'], ['paid', 'money'], ['open', 'money']],
            $data, ['currency' => __('pms.reports.total'), 'confirmation' => $data->count()] + $this->currencyTotals($data, ['requested', 'paid', 'open']),
            ['by' => 'currency', 'sum' => ['requested', 'paid', 'open']]);
    }

    /**
     * P4556 Department code totals by not yet printed invoices (daily) with tax group: günün gelir kayıtları departman koduna göre, kodun vergi
     * grubunda (Ayarlar → Departman kodlarındaki vergiler; ör. "VAT 5 %") gruplu, grup ara toplamı. Kip "faturası basılmamış" (varsayılan):
     * henüz faturaya girmemiş kayıtlar (iptal edilen faturanın kayıtları yeniden açıktır); "tümü": bütün kayıtlar.
     */
    private function departmentTotalsByTax(): array
    {
        $rows = $this->postings()->where('t.type', 'revenue')->when($this->f['mode'] !== 'all', fn ($q) => $q->whereNull('p.invoice_id'))
            ->groupBy('t.id', 't.code', 't.name')
            ->selectRaw('t.id, t.code, t.name, COUNT(*) AS cnt, SUM(p.quantity) AS qty, SUM(p.net_amount) AS net, SUM(p.tax_amount) AS tax, SUM(p.amount) AS gross')->get();
        $taxes = DB::table('pms_transaction_code_taxes as ct')->join('pms_taxes as x', 'x.id', '=', 'ct.tax_id')->whereIn('ct.transaction_code_id', $rows->pluck('id'))
            ->orderBy('x.code')->get(['ct.transaction_code_id', 'x.code', 'x.name'])->groupBy('transaction_code_id');
        $none = __('pms.reports.no_tax_group');
        $data = $rows->map(function ($r) use ($taxes, $none) {
            $group = ($taxes[$r->id] ?? collect())->map(fn ($x) => $x->name)->implode(' + ') ?: $none;

            return ['_group' => $group, 'tax_group' => $group, 'code' => $r->code, 'name' => $r->name, 'count' => (int) $r->cnt, 'quantity' => (int) round((float) $r->qty),
                'net' => round((float) $r->net, 2), 'tax_amount' => round((float) $r->tax, 2), 'gross' => round((float) $r->gross, 2)];
        })->sortBy(fn ($r) => [$r['tax_group'] === $none ? 1 : 0, $r['tax_group'], sprintf('%012d', (int) $r['code']), $r['code']])->values();

        return $this->result([['tax_group', 'text'], ['code', 'text'], ['name', 'text'], ['count', 'int'], ['quantity', 'int'], ['net', 'money'], ['tax_amount', 'money'], ['gross', 'money']],
            $data, ['tax_group' => __('pms.reports.revenue_total'), 'count' => (int) $data->sum('count'), 'quantity' => (int) $data->sum('quantity'), 'net' => round($data->sum('net'), 2),
                'tax_amount' => round($data->sum('tax_amount'), 2), 'gross' => round($data->sum('gross'), 2)],
            ['by' => 'tax_group', 'sum' => ['count', 'quantity', 'net', 'tax_amount', 'gross']]);
    }

    // ------------------------------------------------------------ yardımcılar

    private function reservations(): Builder
    {
        return DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->join('pms_room_types as rt', 'rt.id', '=', 'r.room_type_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'r.rate_code_id')
            ->leftJoin('pms_profiles as ag', 'ag.id', '=', 'r.agent_profile_id')->leftJoin('pms_profiles as co', 'co.id', '=', 'r.company_profile_id')
            ->where('r.property_id', $this->property->id)->when($this->f['room_type'], fn ($q, $t) => $q->where('r.room_type_id', $t));
    }

    private function rooms(): Builder
    {
        return DB::table('pms_rooms as rm')->join('pms_room_types as rt', 'rt.id', '=', 'rm.room_type_id')->leftJoin('pms_floors as fl', 'fl.id', '=', 'rm.floor_id')
            ->where('rm.property_id', $this->property->id)->where('rm.is_active', true)->where('rm.is_pseudo', false)->whereNull('rm.deleted_at')
            ->when($this->f['room_type'], fn ($q, $t) => $q->where('rm.room_type_id', $t))
            ->orderBy('fl.sort')->orderBy('rm.sort')->orderBy('rm.number');
    }

    private function postings(): Builder
    {
        return DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.property_id', $this->property->id)
            ->whereBetween('p.business_date', [$this->f['from']->toDateString(), $this->f['to']->toDateString()]);
    }

    private function nights(): Builder
    {
        return DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')->where('r.property_id', $this->property->id)
            ->whereBetween('n.stay_date', [$this->f['from']->toDateString(), $this->f['to']->toDateString()])->where('n.status', '<>', 'cancelled')
            ->whereIn('r.status', array_merge(self::SOLD, ['tentative']));
    }

    /** @return Collection<int, float> rezervasyon id => açık folyoların bakiye toplamı */
    private function balances(Collection $ids): Collection
    {
        return DB::table('pms_folios')->whereIn('reservation_id', $ids->all() ?: [0])->groupBy('reservation_id')->selectRaw('reservation_id, SUM(balance) AS b')
            ->pluck('b', 'reservation_id')->map(fn ($b) => round((float) $b, 2));
    }

    /** Geçiş mutabakatı (Geçiş Merkezi): eski PMS ↔ RS PMS farkları; gün = süzgeç tarihi. */
    private function migrationReconciliation(): array
    {
        $r = app(ReconciliationService::class)->run($this->property->id, $this->f['from']->toDateString());
        $rows = collect($r['lines'])->map(fn ($l) => ['recon_section' => __('pms.recon.sections.'.$l['section']), 'recon_mark' => ['diff' => '✗', 'ok' => '✓', 'info' => 'i'][$l['kind']],
            'recon_ref' => $l['ref'], 'recon_detail' => $l['detail']]);
        if ($r['notice'] ?? null) {
            $rows->prepend(['recon_section' => __('pms.recon.title'), 'recon_mark' => 'i', 'recon_ref' => '', 'recon_detail' => $r['notice']]);
        }
        if ($r['error']) {
            $rows->prepend(['recon_section' => __('pms.recon.source_error'), 'recon_mark' => '✗', 'recon_ref' => '', 'recon_detail' => $r['error']]);
        }

        return $this->result([['recon_section', 'text'], ['recon_mark', 'text'], ['recon_ref', 'text'], ['recon_detail', 'text']], $rows,
            ['recon_section' => __('pms.reports.total'), 'recon_detail' => collect($r['summary'])->sum('diff').' '.__('pms.recon.differences')]);
    }

    /**
     * Suite8 Adjustment Report: aralıktaki düzeltmeler — kısmi düzeltme (Adjust) ve ters kayıt (Correction), düzeltilen kaydın tutarı,
     * neden kodu, not ve kullanıcıyla. Aktarımla taşınan düzeltme kopyası sayılmaz.
     */
    private function adjustments(): array
    {
        [$from, $to] = [$this->f['from']->toDateString(), $this->f['to']->toDateString()];
        $rows = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')
            ->leftJoin('pms_postings as o', 'o.id', '=', DB::raw('COALESCE(p.adjustment_of_id, p.reversal_of_id)'))
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'p.room_id')->leftJoin('pms_users as u', 'u.id', '=', 'p.posted_by')
            ->leftJoin('pms_reason_codes as rs', 'rs.id', '=', 'p.reason_code_id')
            ->where('p.property_id', $this->property->id)->where('p.kind', 'adjustment')->whereNull('p.transfer_from_id')
            ->whereBetween('p.business_date', [$from, $to])->when($this->f['user'], fn ($q, $u) => $q->where('p.posted_by', $u))
            ->orderBy('p.business_date')->orderBy('p.id')
            ->get(['p.business_date', 'rm.number as room', 'f.folio_number', 'f.name as account', 't.code', 'p.description', 'o.amount as original', 'p.amount',
                'p.adjustment_of_id', 'rs.code as reason_code', 'rs.name as reason', 'p.note', 'u.username']);

        return $this->result([['date', 'date'], ['room', 'text'], ['folio', 'text'], ['code', 'text'], ['description', 'text'], ['kind', 'text'], ['original', 'money'],
            ['amount', 'money'], ['reason', 'text'], ['note', 'text'], ['user', 'text']],
            $rows->map(fn ($r) => ['date' => $r->business_date, 'room' => $r->room ?? $r->account, 'folio' => $r->folio_number, 'code' => $r->code,
                'description' => $r->description, 'kind' => __($r->adjustment_of_id ? 'pms.adjust.kind_partial' : 'pms.adjust.kind_reversal'),
                'original' => $r->original !== null ? round((float) $r->original, 2) : null, 'amount' => round((float) $r->amount, 2),
                'reason' => $r->reason_code ? $r->reason_code.' · '.$r->reason : '', 'note' => $r->note, 'user' => $r->username]),
            ['date' => __('pms.reports.total'), 'room' => $rows->count(), 'amount' => round((float) $rows->sum('amount'), 2)]);
    }

    /**
     * Suite8 Deposit Ledger: seçilen gün sonunda depozito defterinde bakiyesi olan ya da o gün hareketi olan hesaplar — alınan
     * depozito, girişte misafir defterine aktarılan, bakiye (gün sonu), günün hareketi. Toplam bakiye Trial Balance depozito kapanışıyla aynı.
     */
    private function depositLedger(): array
    {
        $day = $this->f['from']->toDateString();
        $rows = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->leftJoin('pms_reservations as r', 'r.id', '=', 'f.reservation_id')
            ->leftJoin('pms_profiles as pr', 'pr.id', '=', 'r.profile_id')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->where('p.property_id', $this->property->id)->where('p.ledger', 'deposit')->where('p.business_date', '<=', $day)
            ->groupBy('f.id', 'f.folio_number', 'f.name', 'r.confirmation_number', 'r.status', 'r.arrival_date', 'pr.display_name', 'rm.number')
            ->orderBy('r.arrival_date')->orderBy('f.id')
            ->selectRaw("f.folio_number, f.name AS account, r.confirmation_number, r.status, r.arrival_date, pr.display_name AS guest, rm.number AS room,
                -SUM(CASE WHEN p.kind <> 'deposit_transfer' THEN p.amount ELSE 0 END) AS received,
                SUM(CASE WHEN p.kind = 'deposit_transfer' THEN p.amount ELSE 0 END) AS transferred,
                -SUM(p.amount) AS balance, -SUM(CASE WHEN p.business_date = ? THEN p.amount ELSE 0 END) AS today", [$day])
            ->get()->filter(fn ($r) => abs((float) $r->balance) >= 0.005 || abs((float) $r->today) >= 0.005)->values();

        return $this->result([['confirmation', 'text'], ['guest', 'text'], ['room', 'text'], ['arrival', 'date'], ['status', 'text'], ['folio', 'text'],
            ['received', 'money'], ['transferred', 'money'], ['today', 'money'], ['balance', 'money']],
            $rows->map(fn ($r) => ['confirmation' => $r->confirmation_number, 'guest' => $r->guest ?? $r->account, 'room' => $r->room, 'arrival' => $r->arrival_date,
                'status' => $r->status ? __('pms.res.statuses.'.$r->status) : '', 'folio' => $r->folio_number, 'received' => round((float) $r->received, 2),
                'transferred' => round((float) $r->transferred, 2), 'today' => round((float) $r->today, 2), 'balance' => round((float) $r->balance, 2)]),
            ['confirmation' => __('pms.reports.total'), 'guest' => $rows->count(), 'received' => round((float) $rows->sum('received'), 2),
                'transferred' => round((float) $rows->sum('transferred'), 2), 'today' => round((float) $rows->sum('today'), 2), 'balance' => round((float) $rows->sum('balance'), 2)]);
    }

    /**
     * Suite8 Invoice Journal: aralıkta kesilen faturalar ve iade faturaları (credit note) — numara, tür, durum, oda / hesap, faturalanan,
     * net, vergi, toplam, para birimi, kesen. İade faturası eksi tutarla; iptal edilen fatura "iptal" durumuyla listelenir.
     */
    private function invoiceJournal(): array
    {
        [$from, $to] = [$this->f['from']->toDateString(), $this->f['to']->toDateString()];
        $rows = DB::table('pms_invoices as i')->join('pms_folios as f', 'f.id', '=', 'i.folio_id')->leftJoin('pms_reservations as r', 'r.id', '=', 'i.reservation_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->leftJoin('pms_users as u', 'u.id', '=', 'i.issued_by')
            ->leftJoin('pms_invoices as o', 'o.id', '=', 'i.credit_note_for_id')
            ->where('i.property_id', $this->property->id)->where('i.type', '!=', 'proforma')->whereBetween('i.business_date', [$from, $to])
            ->when($this->f['user'], fn ($q, $u) => $q->where('i.issued_by', $u))
            ->orderBy('i.business_date')->orderBy('i.id')
            ->get(['i.business_date', 'i.invoice_number', 'i.type', 'i.status', 'rm.number as room', 'f.folio_number', 'f.name as account', 'i.bill_to_name',
                'i.total_net', 'i.total_tax', 'i.total_gross', 'i.currency_code', 'u.username', 'o.invoice_number as original']);
        $sum = fn (string $col) => round((float) $rows->sum($col), 2);

        return $this->result([['date', 'date'], ['invoice_no', 'text'], ['type', 'text'], ['status', 'text'], ['room', 'text'], ['folio', 'text'], ['bill_to', 'text'],
            ['net', 'money'], ['tax_amount', 'money'], ['gross', 'money'], ['currency', 'text'], ['user', 'text']],
            $rows->map(fn ($r) => ['date' => $r->business_date, 'invoice_no' => $r->invoice_number.($r->original ? ' ← '.$r->original : ''),
                'type' => __('pms.reports.inv.types.'.$r->type), 'status' => __('pms.reports.inv.statuses.'.$r->status), 'room' => $r->room ?? $r->account,
                'folio' => $r->folio_number, 'bill_to' => $r->bill_to_name, 'net' => round((float) $r->total_net, 2), 'tax_amount' => round((float) $r->total_tax, 2),
                'gross' => round((float) $r->total_gross, 2), 'currency' => $r->currency_code, 'user' => $r->username]),
            ['date' => __('pms.reports.total'), 'invoice_no' => $rows->count(), 'net' => $sum('total_net'), 'tax_amount' => $sum('total_tax'), 'gross' => $sum('total_gross')]);
    }

    /**
     * Para birimi kolonlu satırların genel toplamı: tek para biriminde kolonların toplamı (ve para birimi); karışıksa toplam boş kalır,
     * para birimi başına toplamlar raporun altına not olarak yazılır (farklı para birimleri toplanmaz). Değeri hiç olmayan kolon boş.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function currencyTotals(Collection $rows, array $keys): array
    {
        $sum = fn (Collection $g) => collect($keys)->filter(fn ($k) => $g->contains(fn ($r) => $r[$k] !== null))
            ->mapWithKeys(fn ($k) => [$k => round($g->sum(fn ($r) => (float) $r[$k]), 2)])->all();
        $byCurrency = $rows->groupBy('currency');
        if ($byCurrency->count() === 1) {
            return $sum($rows) + ['currency' => $byCurrency->keys()->first()];
        }
        if ($byCurrency->count() > 1) {
            $this->extra['note'] = $byCurrency->map(fn ($g, $cur) => $cur.': '.collect($sum($g))
                ->map(fn ($v, $k) => __('pms.reports.col.'.$k).' '.number_format($v, 2, ',', '.'))->implode(' · '))->implode('; ');
        }

        return [];
    }

    /**
     * HATA-156: profile göre toplanan satırlarda aynı adlı ayrı profiller (pid) birleşmez; adı tekrar eden profilin adına "Profil no" eklenir.
     *
     * @param  Collection<int, object>  $rows  display_name ve pid alanlı satırlar
     */
    private static function profileLabels(Collection $rows): Collection
    {
        $ids = $rows->filter(fn ($r) => $r->pid !== null)->groupBy('display_name')->map(fn ($g) => $g->pluck('pid')->unique()->count());

        return $rows->each(function ($r) use ($ids) {
            if ($r->pid !== null && ($ids[$r->display_name] ?? 0) > 1) {
                $r->display_name .= ' · '.__('pms.reports.profile_no', ['id' => $r->pid]);
            }
        });
    }

    /**
     * @param  array{by: string, sum: list<string>, currency?: string}|null  $group  gruplu düzen (reports/_table): satırlar bu kolona göre sıralı gelir; grup başlığı,
     *                                                                               sum kolonlarının ara toplamı, en altta $totals; currency: ara toplam yalnız tek para biriminde
     */
    private function result(array $columns, iterable $rows, ?array $totals, ?array $group = null): array
    {
        return ['columns' => $columns, 'rows' => collect($rows)->values()->all(), 'totals' => $totals] + ($group ? ['group' => $group] : []) + $this->extra;
    }
}
