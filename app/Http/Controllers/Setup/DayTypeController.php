<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Gün tipleri ve takvimi (Suite8 Day Types / Day Types Calendar, SORU-19/3a). Gün tipi: kod, ad, renk. Takvimde bir tarihe
 * en çok bir gün tipi düşer (UQ property_id, date). Fiyat kodu detay satırı bir gün tipine bağlanabilir; o tarihte gün tipli satır
 * gün tipsiz satırdan önce gelir (RateCalculator::findRow). Takvim değişikliği mevcut rezervasyonları yeniden fiyatlamaz.
 */
class DayTypeController extends Controller
{
    /** Tek seferde takvime yazılabilecek en uzun aralık (gün). */
    private const MAX_DAYS = 731;

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $year = (int) $request->query('year', (string) $p->current_business_date->year);
        $year = max(2000, min(2100, $year));
        $types = DB::table('pms_day_types')->where('property_id', $p->id)->orderBy('code')->get();

        return view('setup.day-types', [
            'year' => $year, 'types' => $types->push(null), 'byId' => $types->filter()->keyBy('id'),
            'calendar' => DB::table('pms_day_type_calendar')->where('property_id', $p->id)->whereBetween('date', ["$year-01-01", "$year-12-31"])
                ->pluck('day_type_id', 'date')->mapWithKeys(fn ($id, $d) => [substr((string) $d, 0, 10) => (int) $id]),
            'days' => DB::table('pms_day_type_calendar')->where('property_id', $p->id)->groupBy('day_type_id')->selectRaw('day_type_id, COUNT(*) AS n')->pluck('n', 'day_type_id'),
            'rates' => DB::table('pms_rate_amounts')->whereNotNull('day_type_id')->groupBy('day_type_id')->selectRaw('day_type_id, COUNT(*) AS n')->pluck('n', 'day_type_id'),
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = app(Property::class)->id;
        $id && abort_unless(DB::table('pms_day_types')->where('id', $id)->where('property_id', $p)->exists(), 404);
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique('pms_day_types', 'code')->where('property_id', $p)->ignore($id)],
            'name' => ['required', 'string', 'max:100'], 'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], [], ['code' => __('pms.common.code'), 'name' => __('pms.common.name')]);
        $id ? DB::table('pms_day_types')->where('id', $id)->update($data + ['updated_at' => now()])
            : DB::table('pms_day_types')->insert($data + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('status', __('pms.common.saved', ['name' => $data['code']]));
    }

    /** Fiyat satırında kullanılan gün tipi silinmez; takvimdeki günleri birlikte silinir. */
    public function destroy(int $id): RedirectResponse
    {
        $p = app(Property::class)->id;
        $row = DB::table('pms_day_types')->where('id', $id)->where('property_id', $p)->first();
        abort_unless($row, 404);
        if (DB::table('pms_rate_amounts')->where('day_type_id', $id)->exists()) {
            return back()->with('error', __('pms.daytype.in_use', ['code' => $row->code]));
        }
        DB::transaction(function () use ($id, $p, $row) {
            $calendar = DB::table('pms_day_type_calendar')->where('property_id', $p)->where('day_type_id', $id);
            $type = DB::table('pms_day_types')->where('id', $id);
            $rows = DeletedRows::snapshot($calendar, $type);
            Audit::recordOrFail('property', $p, 'day_type_deleted', ['code' => $row->code, 'name' => $row->name,
                'days' => count($rows['pms_day_type_calendar'] ?? [])] + $rows, null, null, $p);   // sayı yalnız bu tesisin günleri
            $calendar->delete();
            $type->delete();
        });

        return back()->with('status', __('pms.catalog.deleted', ['code' => $row->code]));
    }

    /** Takvim: aralıktaki seçili hafta günlerine gün tipi yazılır (eskisinin üzerine); gün tipi boşsa o günler temizlenir. */
    public function calendar(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        foreach (['date_from', 'date_to'] as $f) {
            $raw = trim((string) $request->input($f));
            $request->merge([$f => $raw === '' ? null : (BusinessDateInput::parse($raw, $p->current_business_date->toImmutable())?->toDateString() ?? 'x')]);
        }
        $data = $request->validate([
            'date_from' => ['required', 'date'], 'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'days' => ['required', 'array', 'min:1'], 'days.*' => ['integer', 'between:0,6'],
            'day_type_id' => ['nullable', 'integer', Rule::exists('pms_day_types', 'id')->where('property_id', $p->id)],
        ], ['days.required' => __('pms.rates.err_days')], ['date_from' => __('pms.ooo.from'), 'date_to' => __('pms.ooo.to')]);
        [$from, $to] = [CarbonImmutable::parse($data['date_from']), CarbonImmutable::parse($data['date_to'])];
        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            return back()->withInput()->with('error', __('pms.daytype.err_range', ['days' => self::MAX_DAYS]));
        }
        $weekdays = array_map('intval', array_unique($data['days']));   // 0 = Pzt … 6 = Paz
        $dates = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            if (in_array($d->dayOfWeekIso - 1, $weekdays, true)) {
                $dates[] = $d->toDateString();
            }
        }
        $typeId = $data['day_type_id'] ?? null;
        DB::transaction(function () use ($p, $dates, $typeId, $data, $weekdays) {
            $calendar = DB::table('pms_day_type_calendar')->where('property_id', $p->id)->whereIn('date', $dates);
            $old = DeletedRows::snapshot($calendar);
            $calendar->delete();
            if ($typeId) {
                foreach (array_chunk($dates, 200) as $chunk) {
                    DB::table('pms_day_type_calendar')->insert(array_map(fn ($d) => ['property_id' => $p->id, 'date' => $d, 'day_type_id' => $typeId], $chunk));
                }
            }
            Audit::recordOrFail('property', $p->id, 'day_type_calendar', $old, ['from' => $data['date_from'], 'to' => $data['date_to'],
                'weekdays' => array_values($weekdays), 'day_type_id' => $typeId, 'days' => count($dates)], null, $p->id);
        });

        return redirect()->route('setup.day-types.index', ['year' => $from->year])
            ->with('status', __($typeId ? 'pms.daytype.calendar_set' : 'pms.daytype.calendar_cleared', ['count' => count($dates)]));
    }
}
