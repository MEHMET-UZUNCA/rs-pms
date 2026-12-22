<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationExtrasService;
use App\Domain\Reservations\Support\ReservationLock;
use App\Http\Controllers\Controller;
use App\Support\Audit\DeletedRows;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Rezervasyon kartı → Inventory (Ctrl+2): sayılı kalem ekle / sil; stok tarih aralığında denetlenir. */
class ReservationItemController extends Controller
{
    public function store(Request $request, Reservation $reservation, ReservationExtrasService $extras): RedirectResponse
    {
        $p = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $p->id, 404);
        $bd = $p->current_business_date->toImmutable();
        foreach (['date_from', 'date_to'] as $f) {
            $request->merge([$f => BusinessDateInput::parse((string) $request->input($f), $bd)?->toDateString() ?? 'x']);
        }
        $data = $request->validate([
            'item_id' => ['required', 'integer', Rule::exists('pms_items', 'id')->where('property_id', $p->id)],
            'quantity' => ['required', 'integer', 'between:1,20'], 'date_from' => ['required', 'date'], 'date_to' => ['required', 'date', 'after:date_from'],
        ]);
        if ($data['date_from'] < $reservation->arrival_date->toDateString() || $data['date_to'] > $reservation->departure_date->toDateString()) {
            return back()->with('error', __('pms.items.outside_stay'));
        }
        $free = $extras->itemAvailable((int) $data['item_id'], $data['date_from'], $data['date_to']);
        if ($free < (int) $data['quantity']) {
            return back()->with('error', __('pms.items.not_enough', ['free' => $free]));
        }
        try {
            $this->guarded($reservation, $data['date_from'], $data['date_to'],
                fn () => DB::table('pms_reservation_items')->insert($data + ['reservation_id' => $reservation->id, 'created_at' => now(), 'updated_at' => now()]));
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.items.added'));
    }

    public function destroy(Reservation $reservation, int $item): RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        $query = DB::table('pms_reservation_items')->where('reservation_id', $reservation->id)->where('id', $item);
        $row = (clone $query)->first();
        try {
            if ($row) {
                $this->guarded($reservation, (string) $row->date_from, (string) $row->date_to, fn () => DeletedRows::of('reservation', $reservation->id, (int) $reservation->property_id, $query));
            }
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.items.deleted'));
    }

    /** FD-3: kalem ücreti gece kapanışında yazılır; içeridekinin kapanmakta olan gecesine düşen kalem kapanış bitince değişir. */
    private function guarded(Reservation $reservation, string $from, string $to, \Closure $change): void
    {
        DB::transaction(function () use ($reservation, $from, $to, $change) {
            ReservationLock::rows([$reservation->id]);   // tek kilit sırası: rezervasyon otel satırından önce
            if ($reservation->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id, $from, $to);
            }
            $change();
        });
    }
}
