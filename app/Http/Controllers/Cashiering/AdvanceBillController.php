<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** SORU-19 / 4 — Advance Bill: kasa ekranında içerideki misafirin kalan gecelerini şimdi yazar; fatura ekrandan kesilir. */
class AdvanceBillController extends Controller
{
    public function store(Request $request, Reservation $reservation, AdvanceBillService $service): RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        try {
            $r = $service->post($reservation, $request->user()->id);
        } catch (ReservationException|PostingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.adv.posted', ['n' => $r['nights'], 'amount' => number_format($r['amount'], 2, ',', '.')]));
    }
}
