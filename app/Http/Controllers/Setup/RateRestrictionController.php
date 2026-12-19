<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Rates\Services\RateRestrictionService;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Ayarlar → Fiyat Kısıtlamaları (Suite8 Rate Restrictions, parti 6): oda tipi × gün takvimi (seçilen fiyat kodu ya da bütün kodlar
 * kapsamında) ve tarih aralığı + haftanın günleriyle toplu giriş / temizleme.
 */
class RateRestrictionController extends Controller
{
    public const SPANS = [14, 31, 62];

    public const MAX_DAYS = 400;

    public function __construct(private readonly RateRestrictionService $restrictions) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $start = BusinessDateInput::parse((string) $request->query('date'), $bd) ?? $bd;
        $span = in_array((int) $request->query('days'), self::SPANS, true) ? (int) $request->query('days') : 31;
        $end = $start->addDays($span - 1);
        $rateCodes = DB::table('pms_rate_codes')->where('property_id', $p->id)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']);
        $rateCodeId = $rateCodes->firstWhere('id', (int) $request->query('rate_code'))?->id;
        $types = DB::table('pms_room_types')->where('property_id', $p->id)->where('is_pseudo', false)->whereNull('deleted_at')->orderBy('sort')->orderBy('code')->get(['id', 'code', 'name']);
        $rows = DB::table('pms_rate_restrictions')->where('property_id', $p->id)->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->when($rateCodeId, fn ($q) => $q->where('rate_code_id', $rateCodeId), fn ($q) => $q->whereNull('rate_code_id'))
            ->get()->groupBy(fn ($r) => (int) $r->room_type_id)->map(fn ($g) => $g->keyBy(fn ($r) => substr((string) $r->date, 0, 10)));
        $days = [];
        for ($d = $start; $d->lte($end); $d = $d->addDay()) {
            $days[] = $d;
        }

        return view('setup.rate-restrictions', ['rateCodes' => $rateCodes, 'rateCodeId' => $rateCodeId, 'types' => $types, 'rows' => $rows, 'days' => $days,
            'start' => $start, 'span' => $span, 'bd' => $bd]);
    }

    public function apply(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        foreach (['from', 'to'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : (BusinessDateInput::parse($raw, $bd)?->toDateString() ?? 'x')]);   // Düşük r
        }
        $data = $request->validate([
            'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'],
            'weekdays' => ['required', 'array', 'min:1'], 'weekdays.*' => ['integer', 'between:1,7'],
            'rate_code_id' => ['nullable', 'integer', Rule::exists('pms_rate_codes', 'id')->where('property_id', $p->id)->whereNull('deleted_at')],
            'room_type_id' => ['nullable', 'integer', Rule::exists('pms_room_types', 'id')->where('property_id', $p->id)->whereNull('deleted_at')],
            'min_los' => ['nullable', 'integer', 'between:0,365'], 'max_los' => ['nullable', 'integer', 'between:0,365'],
            'min_advance_days' => ['nullable', 'integer', 'between:0,999'], 'max_advance_days' => ['nullable', 'integer', 'between:0,999'],
            'action' => ['required', Rule::in(['apply', 'clear'])],
        ], [], [
            'from' => __('pms.rr.from'), 'to' => __('pms.rr.to'), 'weekdays' => __('pms.rr.weekdays'), 'min_los' => __('pms.rr.min_los'), 'max_los' => __('pms.rr.max_los'),
            'min_advance_days' => __('pms.rr.min_advance_days'), 'max_advance_days' => __('pms.rr.max_advance_days'),
        ]);
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        if ($from->lt($bd)) {
            throw ValidationException::withMessages(['from' => __('pms.rr.err_past')]);
        }
        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => __('pms.rr.err_range', ['n' => self::MAX_DAYS])]);
        }
        foreach ([['min_los', 'max_los'], ['min_advance_days', 'max_advance_days']] as [$min, $max]) {
            if (($data[$min] ?? null) && ($data[$max] ?? null) && (int) $data[$min] > (int) $data[$max]) {
                throw ValidationException::withMessages([$max => __('pms.rr.err_min_max')]);
            }
        }
        $values = $data['action'] === 'clear' ? [] : array_merge(array_intersect_key($data, array_flip(RateRestrictionService::NUMBERS)),
            collect(RateRestrictionService::FLAGS)->mapWithKeys(fn ($f) => [$f => $request->boolean($f)])->all());
        $count = $this->restrictions->apply($p->id, $data['rate_code_id'] ?? null, $data['room_type_id'] ?? null, $from, $to,
            array_values(array_unique(array_map('intval', $data['weekdays']))), $values, $request->user()->id);

        return redirect()->route('setup.rate-restrictions.index', array_filter(['date' => $from->format('d.m.Y'), 'rate_code' => $data['rate_code_id'] ?? null]))
            ->with('status', __($data['action'] === 'clear' ? 'pms.rr.cleared' : 'pms.rr.applied', ['count' => $count]));
    }
}
