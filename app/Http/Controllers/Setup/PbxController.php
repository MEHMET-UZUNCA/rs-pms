<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Pbx\PbxService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Arayüzler (Fidelio Interface Rights → LG ERICSSON, Playroom IPTV): her arayüz bir sekme — bağlantı, check-in / check-out
 * yetkisi, ücret kodları, durum, son mesajlar ve ücretler; elle yeniden eşitleme ve odaya yetki / mesaj lambası / rahatsız etmeyin.
 * Yetki listeleri Kod tabloları → Arayüz yetkileri'nde. Her arayüz ayrı servis (pms:interface-listen --kind=…) olarak çalışır.
 */
class PbxController extends Controller
{
    public const MODES = ['server', 'client'];

    /** Arayüz türü → check-in / check-out yetkisinin türü ve odaya gönderilebilecek türler */
    public const RIGHT_KIND = ['pbx' => 'cos', 'tv' => 'tv'];

    public const ROOM_KINDS = ['pbx' => ['cos', 'dnd', 'ml'], 'tv' => ['tv', 'ml']];

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $all = DB::table('pms_pbx_interfaces')->where('property_id', $p->id)->orderBy('id')->get();
        $i = $all->firstWhere('id', (int) $request->query('i')) ?? $all->first();

        return view('setup.pbx', [
            'all' => $all, 'i' => $i,
            'rights' => DB::table('pms_pbx_rights')->where('property_id', $p->id)->where('is_active', true)->orderBy('kind')->orderBy('sort')->get()->groupBy('kind'),
            'codes' => DB::table('pms_transaction_codes')->where('property_id', $p->id)->where('type', 'revenue')->where('is_active', true)->whereNull('deleted_at')
                ->orderByRaw('CAST(code AS UNSIGNED)')->get(['id', 'code', 'name']),
            'pending' => $i ? DB::table('pms_pbx_messages')->where('pbx_interface_id', $i->id)->where('direction', 'out')->where('status', 'pending')->count() : 0,
            'messages' => $i ? DB::table('pms_pbx_messages')->where('pbx_interface_id', $i->id)->orderByDesc('id')->limit(30)->get() : collect(),
            'calls' => $i ? DB::table('pms_pbx_calls')->where('pbx_interface_id', $i->id)->orderByDesc('id')->limit(30)->get() : collect(),
        ]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $interface = DB::table('pms_pbx_interfaces')->where('property_id', $p->id)->where('id', $id)->first() ?? abort(404);
        $right = fn () => Rule::exists('pms_pbx_rights', 'code')->where('property_id', $p->id)->where('kind', self::RIGHT_KIND[$interface->kind] ?? 'cos');
        $code = fn () => Rule::exists('pms_transaction_codes', 'id')->where('property_id', $p->id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'mode' => ['required', Rule::in(self::MODES)],
            'host' => ['required', 'string', 'max:100'], 'port' => ['required', 'integer', 'between:1,65535'],
            'allowed_ips' => ['nullable', 'string', 'max:500'],
            'transaction_code_id' => ['nullable', 'integer', $code()], 'minibar_transaction_code_id' => ['nullable', 'integer', $code()],
            'checkin_right' => ['nullable', $right()], 'checkout_right' => ['nullable', $right()],
        ], [], ['host' => __('pms.pbx.host'), 'port' => __('pms.pbx.port')]);
        $ips = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($data['allowed_ips'] ?? '')))));
        DB::table('pms_pbx_interfaces')->where('id', $id)->update(array_merge($data, [
            'allowed_ips' => $ips ? json_encode($ips) : null, 'send_names' => $request->boolean('send_names'),
            'room_status_from_phone' => $request->boolean('room_status_from_phone'), 'is_active' => $request->boolean('is_active'), 'updated_at' => now(),
        ]));

        return redirect()->route('setup.pbx', ['i' => $id])->with('status', __('pms.pbx.saved'));
    }

    /** Bütün dolu odaları arayüze yeniden gönderir (ad, dil, yetki). */
    public function resync(PbxService $pbx, int $id): RedirectResponse
    {
        $interface = DB::table('pms_pbx_interfaces')->where('property_id', app(Property::class)->id)->where('id', $id)->where('is_active', true)->first() ?? abort(404);
        $pbx->resync($interface);

        return redirect()->route('setup.pbx', ['i' => $id])->with('status', __('pms.pbx.resync_queued'));
    }

    /** Odaya elle yetki / mesaj lambası / rahatsız etmeyin / TV yetkisi. */
    public function room(Request $request, PbxService $pbx, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $interface = DB::table('pms_pbx_interfaces')->where('property_id', $p->id)->where('id', $id)->where('is_active', true)->first() ?? abort(404);
        $data = $request->validate([
            'room' => ['required', 'string', Rule::exists('pms_rooms', 'number')->where('property_id', $p->id)],
            'kind' => ['required', Rule::in(self::ROOM_KINDS[$interface->kind] ?? [])],
            'code' => ['required', 'string', Rule::exists('pms_pbx_rights', 'code')->where('property_id', $p->id)->where('kind', $request->input('kind'))],
        ], [], ['room' => __('pms.pbx.room'), 'code' => __('pms.pbx.right')]);
        $pbx->setRight($p->id, $data['room'], $data['kind'], $data['code']);

        return redirect()->route('setup.pbx', ['i' => $id])->with('status', __('pms.pbx.room_queued', ['room' => $data['room']]));
    }
}
