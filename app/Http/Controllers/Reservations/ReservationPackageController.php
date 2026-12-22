<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** HATA-115: Rezervasyon kartı → Packages sekmesi (Alt+4): ek paket (add-on) ekle / kaldır. */
class ReservationPackageController extends Controller
{
    public function store(Request $request, Reservation $reservation): RedirectResponse
    {
        $p = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $p->id, 404);
        $bd = $p->current_business_date->toImmutable();
        foreach (['date_from', 'date_to'] as $field) {
            $raw = trim((string) $request->input($field));
            $request->merge([$field => $raw === '' ? null : (BusinessDateInput::parse($raw, $bd)?->toDateString() ?? 'x')]);
        }
        $override = trim((string) $request->input('amount_override'));
        $request->merge(['amount_override' => $override === '' ? null : str_replace(',', '.', $override), 'quantity' => $request->input('quantity') ?: '1']);
        $data = $request->validate([
            'package_id' => ['required', 'integer', Rule::exists('pms_packages', 'id')->where('property_id', $p->id)->whereNull('deleted_at')],
            'quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'date_from' => ['required', 'date'], 'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'amount_override' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ], [], [
            'package_id' => __('pms.card.addon_package'), 'date_from' => __('pms.fixed.from'), 'date_to' => __('pms.fixed.to'), 'amount_override' => __('pms.card.addon_amount'),
        ]);
        try {
            PackagePosting::attach($reservation, $data);
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage())->with('tab', 'packages');
        }

        return back()->with('status', __('pms.card.addon_added'))->with('tab', 'packages');
    }

    public function destroy(Reservation $reservation, int $package): RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        // Düşük (b): başka rezervasyonun kaydı 404 (boş "kaldırıldı" yerine)
        abort_unless(DB::table('pms_reservation_packages')->where('reservation_id', $reservation->id)->where('id', $package)->exists(), 404);
        try {
            PackagePosting::detach($reservation, $package);
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage())->with('tab', 'packages');
        }

        return back()->with('status', __('pms.card.addon_removed'))->with('tab', 'packages');
    }
}
