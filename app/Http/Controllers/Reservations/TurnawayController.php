<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Audit\DeletedRows;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Reservation → Turnaways (Fidelio Turnaway): karşılanamayan rezervasyon talebi (yer yok, fiyat, oda tipi …) kaydedilir;
 * dönem için nedene ve oda tipine göre talep ve oda-gece toplamı. Müsaitlik ekranından tarih / oda tipi dolu açılır.
 */
class TurnawayController extends Controller
{
    public function index(Request $request): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $from = BusinessDateInput::parse((string) $request->query('from', ''), $bd) ?? $bd->subDays(30);
        $to = BusinessDateInput::parse((string) $request->query('to', ''), $bd) ?? $bd;
        $by = $request->query('date') === 'arrival' ? 't.arrival_date' : 't.business_date';
        $rows = DB::table('pms_turnaways as t')->leftJoin('pms_room_types as rt', 'rt.id', '=', 't.room_type_id')
            ->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 't.rate_code_id')->leftJoin('pms_reason_codes as rs', 'rs.id', '=', 't.reason_code_id')
            ->leftJoin('pms_source_codes as sc', 'sc.id', '=', 't.source_code_id')->leftJoin('pms_users as u', 'u.id', '=', 't.created_by')
            ->where('t.property_id', $p->id)->whereBetween($by, [$from->toDateString(), $to->toDateString()])
            ->when($request->query('reason'), fn ($q, $r) => $q->where('t.reason_code_id', $r))
            ->orderByDesc('t.business_date')->orderByDesc('t.id')->limit(1000)
            ->get(['t.*', 'rt.code as room_type', 'rc.code as rate_code', 'rs.code as reason_code', 'rs.name as reason_name', 'sc.code as source', 'u.username']);
        $sum = fn (string $key) => $rows->groupBy($key)->map(fn ($g) => ['count' => $g->count(), 'nights' => $g->sum('nights'), 'persons' => $g->sum('persons')])->sortByDesc('count');

        return view('reservations.turnaways', $this->lookups($p->id) + [
            'rows' => $rows, 'from' => $from, 'to' => $to, 'filters' => $request->query(),
            'byReason' => $sum('reason_name'), 'byType' => $sum('room_type'),
            'prefill' => ['arrival' => $request->query('arrival'), 'room_type_id' => $request->query('room_type')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $own = fn (string $table) => Rule::exists($table, 'id')->where('property_id', $p->id);
        $arrival = BusinessDateInput::parse((string) $request->input('arrival'), $p->current_business_date->toImmutable());
        $request->merge(['arrival' => $arrival?->toDateString() ?? ($request->input('arrival') ? 'x' : null)]);
        $data = $request->validate([
            'arrival' => ['required', 'date'], 'nights' => ['required', 'integer', 'between:1,365'], 'persons' => ['required', 'integer', 'between:1,99'],
            'room_type_id' => ['nullable', 'integer', $own('pms_room_types')], 'rate_code_id' => ['nullable', 'integer', $own('pms_rate_codes')],
            'reason_code_id' => ['required', 'integer', Rule::exists('pms_reason_codes', 'id')->where('property_id', $p->id)->where('category', 'turnaway')],
            'source_code_id' => ['nullable', 'integer', $own('pms_source_codes')],
            'guest_name' => ['nullable', 'string', 'max:150'], 'note' => ['nullable', 'string', 'max:500'],
        ], [], ['arrival' => __('pms.turnaway.arrival'), 'nights' => __('pms.turnaway.nights'), 'reason_code_id' => __('pms.turnaway.reason')]);
        DB::table('pms_turnaways')->insert(['property_id' => $p->id, 'business_date' => $p->current_business_date->toDateString(), 'arrival_date' => $data['arrival'],
            'nights' => $data['nights'], 'persons' => $data['persons'], 'room_type_id' => $data['room_type_id'] ?? null, 'rate_code_id' => $data['rate_code_id'] ?? null,
            'reason_code_id' => $data['reason_code_id'], 'source_code_id' => $data['source_code_id'] ?? null, 'guest_name' => $data['guest_name'] ?? null,
            'note' => $data['note'] ?? null, 'created_by' => $request->user()->id, 'created_at' => now()]);

        return redirect()->route('turnaways.index')->with('status', __('pms.turnaway.saved'));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = app(Property::class);
        abort_unless(DeletedRows::record('turnaway', $id, $p->id, DB::table('pms_turnaways')->where('property_id', $p->id)->where('id', $id)) > 0, 404);

        return back()->with('status', __('pms.turnaway.deleted'));
    }

    /** @return array<string, mixed> */
    private function lookups(int $propertyId): array
    {
        $list = fn (string $table) => DB::table($table)->where('property_id', $propertyId)->when(Schema::hasColumn($table, 'is_active'),
            fn ($q) => $q->where('is_active', true))->orderBy('code')->get(['id', 'code', 'name']);

        return ['roomTypes' => $list('pms_room_types'), 'rateCodes' => $list('pms_rate_codes'), 'sources' => $list('pms_source_codes'),
            'reasons' => DB::table('pms_reason_codes')->where('property_id', $propertyId)->where('category', 'turnaway')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])];
    }
}
