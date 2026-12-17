<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\RegistrationCardService;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * EKSIK-68: kayıt kartı yazdırma (Suite8 Registration Card). Tek rezervasyon (kart → Kayıt kartı) ya da bir günün bütün gelişleri
 * (Ön büro → Kayıt kartları). Her basım pms_documents'a yazılır (type = registration_card, channel = print).
 */
class RegistrationCardController extends Controller
{
    public function __construct(private readonly RegistrationCardService $cards) {}

    public function show(Request $request, Reservation $reservation): View
    {
        $p = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $p->id, 404);
        $lang = $this->lang($request);
        $this->log([$reservation->id], $request);

        return view('reservations.registration-card', [
            'cards' => [$this->cards->card($reservation, $lang)], 'date' => null, 'lang' => $lang,
            'back' => route('reservations.edit', $reservation),
        ]);
    }

    public function batch(Request $request): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $date = BusinessDateInput::parse((string) $request->query('date'), $bd) ?? $bd;
        $lang = $this->lang($request);
        $rows = Reservation::query()->where('pms_reservations.property_id', $p->id)->where('pms_reservations.status', 'confirmed')->whereDate('pms_reservations.arrival_date', $date->toDateString())
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'pms_reservations.room_id')->leftJoin('pms_profiles as pr', 'pr.id', '=', 'pms_reservations.profile_id')
            ->orderByRaw('CASE WHEN rm.number IS NULL THEN 1 ELSE 0 END')->orderBy('rm.number')->orderBy('pr.display_name')
            ->select('pms_reservations.*')->limit(500)->get();
        $this->log($rows->pluck('id')->all(), $request);

        return view('reservations.registration-card', [
            'cards' => $rows->map(fn ($r) => $this->cards->card($r, $lang))->all(), 'date' => $date, 'lang' => $lang,
            'back' => route('reservations.navigator', ['f' => 'upcoming']),
        ]);
    }

    /** ?lang= verilirse bütün kartlar o dilde; verilmezse her kart misafirin dilinde. */
    private function lang(Request $request): ?string
    {
        $lang = (string) $request->query('lang');

        return in_array($lang, array_keys(config('app.locales')), true) ? $lang : null;
    }

    /** @param  list<int>  $ids */
    private function log(array $ids, Request $request): void
    {
        $now = now();
        $p = app(Property::class)->id;
        foreach (array_chunk($ids, 200) as $chunk) {
            DB::table('pms_documents')->insert(array_map(fn ($id) => ['property_id' => $p, 'documentable_type' => 'reservation', 'documentable_id' => $id,
                'type' => RegistrationCardService::TYPE, 'channel' => 'print', 'created_by' => $request->user()?->id, 'created_at' => $now], $chunk));
        }
    }
}
