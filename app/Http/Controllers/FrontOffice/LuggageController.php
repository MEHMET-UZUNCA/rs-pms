<?php

namespace App\Http\Controllers\FrontOffice;

use App\Domain\Core\Models\Property;
use App\Support\Like;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Front Desk → Luggage (Fidelio Luggage / Luggage Labels): emanet bagaj. Etiket numarası, parça sayısı, yer; misafir oda numarasıyla
 * (içeride, bugün gelecek ya da bugün çıkmış rezervasyon) ya da adıyla. Teslimde kime verildiği ve teslim eden yazılır.
 */
class LuggageController extends Controller
{
    public function index(Request $request): View
    {
        $p = app(Property::class);
        $text = trim((string) $request->query('q'));
        $rows = DB::table('pms_luggage as l')->leftJoin('pms_reservations as r', 'r.id', '=', 'l.reservation_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->leftJoin('pms_profiles as g', 'g.id', '=', 'r.profile_id')
            ->leftJoin('pms_users as su', 'su.id', '=', 'l.stored_by')->leftJoin('pms_users as ru', 'ru.id', '=', 'l.released_by')
            ->where('l.property_id', $p->id)
            ->when(! $request->boolean('all'), fn ($q) => $q->whereNull('l.released_at'))
            ->when($text !== '', fn ($q) => $q->where(fn ($w) => Like::contains(Like::contains(Like::contains($w->where('l.tag_number', $text), 'l.guest_name', $text, 'or'),
                'g.display_name', $text, 'or')->orWhere('rm.number', $text), 'l.location', $text, 'or')))
            ->orderByRaw('l.released_at IS NULL DESC')->orderByDesc('l.stored_at')->limit(500)
            ->get(['l.*', 'rm.number as room', 'g.display_name', 'r.confirmation_number', 'r.departure_date', 'r.status as reservation_status',
                'su.username as stored_user', 'ru.username as released_user']);

        return view('front-office.luggage', ['rows' => $rows, 'filters' => $request->query(), 'nextTag' => $this->nextTag($p->id),
            'open' => DB::table('pms_luggage')->where('property_id', $p->id)->whereNull('released_at')->selectRaw('COUNT(*) as n, COALESCE(SUM(pieces), 0) as pieces')->first()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate(['tag_number' => ['required', 'string', 'max:20'], 'pieces' => ['required', 'integer', 'between:1,99'],
            'location' => ['nullable', 'string', 'max:100'], 'room' => ['nullable', 'required_without:guest_name', 'string', 'max:10'],
            'guest_name' => ['nullable', 'string', 'max:150'], 'note' => ['nullable', 'string', 'max:500']],
            [], ['tag_number' => __('pms.luggage.tag'), 'pieces' => __('pms.luggage.pieces'), 'location' => __('pms.luggage.location'), 'room' => __('pms.luggage.room'),
                'guest_name' => __('pms.luggage.guest'), 'note' => __('pms.luggage.note')]);
        if (DB::table('pms_luggage')->where('property_id', $p->id)->where('tag_number', $data['tag_number'])->whereNull('released_at')->exists()) {
            return back()->withInput()->withErrors(['tag_number' => __('pms.luggage.err_tag', ['tag' => $data['tag_number']])]);
        }
        $reservation = null;
        if (! empty($data['room'])) {
            $bd = $p->current_business_date->toDateString();
            $reservation = DB::table('pms_reservations as r')->join('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->where('r.property_id', $p->id)
                ->where('rm.number', trim($data['room']))
                ->where(fn ($w) => $w->where('r.status', 'in_house')->orWhere(fn ($x) => $x->whereIn('r.status', ['confirmed', 'tentative'])->where('r.arrival_date', $bd))
                    ->orWhere(fn ($x) => $x->where('r.status', 'checked_out')->where('r.departure_date', $bd)))
                ->orderByRaw("CASE r.status WHEN 'in_house' THEN 0 WHEN 'checked_out' THEN 1 ELSE 2 END")->first(['r.id', 'r.profile_id']);
            if (! $reservation) {
                return back()->withInput()->withErrors(['room' => __('pms.luggage.err_room', ['room' => $data['room']])]);
            }
        }
        DB::table('pms_luggage')->insert(['property_id' => $p->id, 'reservation_id' => $reservation?->id, 'profile_id' => $reservation?->profile_id,
            'guest_name' => $data['guest_name'] ?? null, 'tag_number' => $data['tag_number'], 'pieces' => $data['pieces'], 'location' => $data['location'] ?? null,
            'note' => $data['note'] ?? null, 'stored_at' => now(), 'stored_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return redirect()->route('luggage.index')->with('status', __('pms.luggage.saved', ['tag' => $data['tag_number']]));
    }

    public function release(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate(['release_note' => ['nullable', 'string', 'max:200']]);
        $row = DB::table('pms_luggage')->where('property_id', $p->id)->where('id', $id)->whereNull('released_at')->first() ?? abort(404);
        DB::table('pms_luggage')->where('id', $row->id)->update(['released_at' => now(), 'released_by' => $request->user()->id,
            'release_note' => $data['release_note'] ?? null, 'updated_at' => now()]);

        return back()->with('status', __('pms.luggage.released', ['tag' => $row->tag_number]));
    }

    /** Sıradaki etiket: son sayısal etiketten bir fazlası. */
    private function nextTag(int $propertyId): string
    {
        $last = DB::table('pms_luggage')->where('property_id', $propertyId)->orderByDesc('id')->limit(200)->pluck('tag_number')
            ->filter(fn ($t) => ctype_digit((string) $t))->map(fn ($t) => (int) $t)->max();

        return (string) (($last ?? 0) + 1);
    }
}
