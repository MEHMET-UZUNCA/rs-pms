<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Services\RebateService;
use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Rezervasyon kartı → Fixed Charges sekmesi → İndirim kodları (Suite8 Rebate): kod bağla / kaldır. */
class RebateController extends Controller
{
    public function __construct(private readonly RebateService $rebates) {}

    public function store(Request $request, Reservation $reservation): RedirectResponse
    {
        $p = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $p->id, 404);
        $data = $request->validate([
            'rebate_code_id' => ['required', 'integer', Rule::exists('pms_rebate_codes', 'id')->where('property_id', $p->id)->where('is_active', true)->whereNull('deleted_at')],
            'apply_from' => ['required', Rule::in(RebateService::APPLY_FROM)],
        ], [], ['rebate_code_id' => __('pms.rbt.code'), 'apply_from' => __('pms.rbt.apply_from')]);
        if (in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true)) {
            return back()->with('error', __('pms.rbt.err_status'))->with('tab', 'fixed_charges');
        }
        try {
            $count = $this->rebates->attach($reservation, (int) $data['rebate_code_id'], $data['apply_from'], $request->user()?->id);
        } catch (PostingException $e) {
            return back()->with('error', $e->getMessage())->with('tab', 'fixed_charges');
        }

        $message = __('pms.rbt.attached', ['count' => $count]);
        if ($this->rebates->skipped) {   // HATA-86: zaten indirimli harcamalar, indirimi gerçekten yazan kodla
            $codes = \Illuminate\Support\Facades\DB::table('pms_rebate_codes')->whereIn('id', array_unique($this->rebates->skipped))->orderBy('code')->pluck('code')->implode(', ');
            $message .= ' '.__('pms.rbt.skipped', ['count' => count($this->rebates->skipped), 'codes' => $codes]);
        }

        return back()->with('status', $message)->with('tab', 'fixed_charges');
    }

    public function destroy(Request $request, Reservation $reservation, int $link): RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        $this->rebates->detach($reservation, $link, $request->user()?->id);

        return back()->with('status', __('pms.rbt.detached'))->with('tab', 'fixed_charges');
    }
}
