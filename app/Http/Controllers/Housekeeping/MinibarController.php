<?php

namespace App\Http\Controllers\Housekeeping;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Services\MinibarService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use RuntimeException;

/** B4: kat hizmetlerinde oda oda minibar girişi (masaüstü ve telefon). Yetki housekeeping.minibar. Kurallar MinibarService'te. */
class MinibarController extends Controller
{
    public function __construct(private readonly MinibarService $minibar) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $room = $request->filled('room')
            ? DB::table('pms_rooms')->where('property_id', $p->id)->where('number', (string) $request->query('room'))->whereNull('deleted_at')->first(['id', 'number'])
            : null;
        $bd = $p->current_business_date->toDateString();

        return view('housekeeping.minibar', [
            'room' => $room, 'mobile' => $request->query('from') === 'mobile', 'businessDate' => $p->current_business_date,
            'target' => $room ? $this->minibar->target($p->id, (int) $room->id, $bd) : null,
            'articles' => $this->minibar->articles($p->id), 'token' => old('token', (string) Str::uuid()),
            'duplicates' => session('minibar_duplicates', []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate([
            'room_id' => ['required', 'integer'], 'qty' => ['required', 'array'], 'qty.*' => ['nullable', 'integer', 'between:0,99'],
            'token' => ['required', 'uuid'], 'confirm_pbx' => ['nullable', 'boolean'],
        ]);
        $room = DB::table('pms_rooms')->where('property_id', $p->id)->where('id', $data['room_id'])->first(['id', 'number']);
        abort_unless($room, 404);
        $back = ['room' => $room->number] + ($request->input('from') === 'mobile' ? ['from' => 'mobile'] : []);
        $quantities = array_filter(array_map('intval', $data['qty']), fn ($q) => $q > 0);

        // Santralden aynı gün aynı ürün geldiyse onay olmadan yazılmaz
        $duplicates = $this->minibar->pbxDuplicates($p->id, $room->number, $p->current_business_date->toDateString(), array_map('intval', array_keys($quantities)));
        if ($duplicates->isNotEmpty() && ! $request->boolean('confirm_pbx')) {
            return redirect()->route('housekeeping.minibar', $back)->withInput()
                ->with('minibar_duplicates', $duplicates->map(fn ($d) => (array) $d)->all())->with('error', __('pms.minibar.pbx_warning'));
        }
        try {
            $result = $this->minibar->post($p->id, (int) $room->id, $quantities, $data['token'], $request->user()->id);
        } catch (RuntimeException $e) {
            return redirect()->route('housekeeping.minibar', $back)->withInput()->with('error', $e->getMessage());
        }
        $message = $result['postings'] === 0 ? __('pms.minibar.already') : __($result['mode'] === 'late' ? 'pms.minibar.posted_late' : 'pms.minibar.posted', [
            'count' => $result['postings'], 'amount' => number_format($result['amount'], 2, ',', '.'), 'room' => $room->number, 'folio' => $result['folio']->folio_number]);

        return redirect()->route('housekeeping.minibar', $back)->with('status', $message);
    }
}
