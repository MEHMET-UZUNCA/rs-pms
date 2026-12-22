<?php

namespace App\Http\Controllers\FrontOffice;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Audit\DeletedRows;
use App\Support\BusinessDateInput;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Front Desk → Logbook (Fidelio Log Book): vardiyalar ve bölümler arası devir notları. Not iş gününe ve bölüme yazılır;
 * "önemli" notlar okunana kadar ana sayfada uyarı olarak görünür. Okuyan kullanıcılar nota işlenir.
 */
class LogbookController extends Controller
{
    public const DEPARTMENTS = ['front_office', 'reservations', 'housekeeping', 'accounting', 'technical', 'fnb', 'security', 'management', 'night_audit'];

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $day = BusinessDateInput::parse((string) $request->query('date', ''), $bd) ?? $bd;
        $days = max(1, min(31, (int) $request->query('days', 1)));
        $dept = $request->query('department');
        $uid = (int) $request->user()->id;
        $rows = DB::table('pms_logbook_entries as l')->leftJoin('pms_users as u', 'u.id', '=', 'l.created_by')
            ->where('l.property_id', $p->id)
            ->whereBetween('l.business_date', [$day->subDays($days - 1)->toDateString(), $day->toDateString()])
            ->when(in_array($dept, self::DEPARTMENTS, true), fn ($q) => $q->where('l.department', $dept))
            ->when($request->boolean('important'), fn ($q) => $q->where('l.is_important', true))
            ->when(($text = trim((string) $request->query('q'))) !== '', fn ($q) => Like::contains($q, 'l.entry', $text))
            ->orderByDesc('l.business_date')->orderByDesc('l.id')->limit(500)
            ->get(['l.*', 'u.username', 'u.name as user_name']);
        $rows->each(function ($r) use ($uid) {
            $r->readers = array_map('intval', json_decode((string) $r->read_by, true) ?: []);
            $r->is_read = in_array($uid, $r->readers, true) || (int) $r->created_by === $uid;
        });
        if ($request->boolean('unread')) {
            $rows = $rows->reject(fn ($r) => $r->is_read)->values();
        }

        return view('front-office.logbook', ['day' => $day, 'days' => $days, 'rows' => $rows, 'filters' => $request->query(),
            'readers' => $this->readerNames($rows), 'departments' => self::DEPARTMENTS]);
    }

    public function store(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate(['department' => ['required', Rule::in(self::DEPARTMENTS)], 'category' => ['nullable', 'string', 'max:30'],
            'entry' => ['required', 'string', 'max:4000']], [], ['department' => __('pms.logbook.department'), 'entry' => __('pms.logbook.entry')]);
        DB::table('pms_logbook_entries')->insert(['property_id' => $p->id, 'business_date' => $p->current_business_date->toDateString(),
            'department' => $data['department'], 'category' => $data['category'] ?? null, 'entry' => $data['entry'],
            'is_important' => $request->boolean('is_important'), 'read_by' => json_encode([]), 'created_by' => $request->user()->id, 'created_at' => now()]);

        return redirect()->route('logbook.index', ['department' => $request->input('keep_filter') ? $data['department'] : null])->with('status', __('pms.logbook.saved'));
    }

    /** Okudum: kullanıcı nota (ya da bütün okunmamışlara) işlenir. */
    public function read(Request $request, ?int $id = null): RedirectResponse
    {
        $p = app(Property::class);
        $uid = (int) $request->user()->id;
        $q = DB::table('pms_logbook_entries')->where('property_id', $p->id)->where(fn ($w) => $w->whereNull('created_by')->orWhere('created_by', '!=', $uid));
        $id ? $q->where('id', $id) : $q->where('business_date', '>=', $p->current_business_date->subDays(7)->toDateString());
        foreach ($q->get(['id', 'read_by']) as $row) {
            $readers = array_map('intval', json_decode((string) $row->read_by, true) ?: []);
            if (! in_array($uid, $readers, true)) {
                $readers[] = $uid;
                DB::table('pms_logbook_entries')->where('id', $row->id)->update(['read_by' => json_encode($readers)]);
            }
        }

        return back()->with('status', __('pms.logbook.marked_read'));
    }

    /** Yalnız yazan, aynı iş günü içinde siler. */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $row = DB::table('pms_logbook_entries')->where('property_id', $p->id)->where('id', $id)->first() ?? abort(404);
        if ((int) $row->created_by !== (int) $request->user()->id || $row->business_date !== $p->current_business_date->toDateString()) {
            return back()->with('error', __('pms.logbook.err_delete'));
        }
        DeletedRows::record('logbook_entry', $id, $p->id, DB::table('pms_logbook_entries')->where('id', $id));

        return back()->with('status', __('pms.logbook.deleted'));
    }

    /** Ana sayfa uyarısı: kullanıcının okumadığı son 7 günün önemli notları. */
    public static function unreadImportant(int $propertyId, int $userId, string $businessDate): int
    {
        return DB::table('pms_logbook_entries')->where('property_id', $propertyId)->where('is_important', true)
            ->where('business_date', '>=', date('Y-m-d', strtotime($businessDate.' -7 days')))
            ->where(fn ($w) => $w->whereNull('created_by')->orWhere('created_by', '!=', $userId))
            ->get(['read_by'])->filter(fn ($r) => ! in_array($userId, array_map('intval', json_decode((string) $r->read_by, true) ?: []), true))->count();
    }

    /** @return array<int, string> */
    private function readerNames(Collection $rows): array
    {
        $ids = $rows->flatMap(fn ($r) => $r->readers)->unique()->values()->all();

        return $ids ? DB::table('pms_users')->whereIn('id', $ids)->pluck('username', 'id')->all() : [];
    }
}
