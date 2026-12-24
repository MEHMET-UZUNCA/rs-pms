<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Profiles\Services\ProfileDuplicateService;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationGuestService;
use App\Domain\Reservations\Support\LinkedGuestRules;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Controller;
use App\Rules\NotMergedProfile;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Rezervasyon kartı → Profiller (Alt+…): beraberindeki misafir ekle / çıkar (Suite8 Accompanying Guests). */
class ReservationGuestController extends Controller
{
    public function store(Request $request, Reservation $reservation, ReservationGuestService $guests): RedirectResponse
    {
        $p = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $p->id, 404);
        // Suite8 Reservation 2: Multiple guest profile functionality kapalıyken ek misafir eklenmez; yaş sütunu kapalıyken yaş alınmaz
        $options = ReservationOptions::get($p->id);
        if (! $options['multiple_guest_profile']) {
            return back()->with('error', __('pms.companion.err_disabled'));
        }
        if (! $options['show_guest_age']) {
            $request->request->remove('age');
        }
        $raw = trim((string) $request->input('birth_date'));
        $request->merge(['birth_date' => $raw === '' ? null : (BusinessDateInput::parse($raw, $p->current_business_date->toImmutable())?->toDateString() ?? 'x')]);
        $data = $request->validate([
            'profile_id' => ['nullable', 'integer', new NotMergedProfile],
            'last_name' => ['required_without:profile_id', 'nullable', 'string', 'max:100'], 'first_name' => ['nullable', 'string', 'max:100'],
            'nationality_code' => ['nullable', Rule::exists('pms_countries', 'code')], 'birth_date' => ['nullable', 'date', 'before:today'],
            'document_type' => ['nullable', Rule::in(ProfileService::DOCUMENT_TYPES)], 'document_number' => ['nullable', 'string', 'max:40'],
            'role' => ['nullable', Rule::in(ReservationGuestService::ROLES)], 'age' => ['nullable', 'integer', 'between:0,17'],
        ], [], ['last_name' => __('pms.card.last_name'), 'first_name' => __('pms.card.first_name'), 'birth_date' => __('pms.prof.birth_date'),
            'age' => __('pms.companion.age'), 'nationality_code' => __('pms.card.nationality'), 'document_type' => __('pms.prof.doc_type'),
            'document_number' => __('pms.prof.doc_number'), 'role' => __('pms.companion.role'), 'profile_id' => __('pms.companion.existing')]);   // Düşük (b): "nationality code" yerine ekrandaki ad
        // SORU-30, Varsayılan (Suite8): adla yeni refakatçi profilinde yeni profildeki kopya araması (SORU-29 ad eşleşmesi dahil);
        // adaylar kartta: "Var olanı kullan" o profili ekler, "Yine de kaydet" yeni profil açar
        $use = (int) $request->input('use_profile_id');
        if ($use && DB::table('pms_profiles')->where('property_id', $p->id)->where('id', $use)->whereNull('deleted_at')->exists()) {
            $data['profile_id'] = $use;
        }
        if (empty($data['profile_id']) && ! $request->boolean('duplicates_confirmed') && ProfileDuplicateService::enabled($p->id, false)) {
            $search = $data + ['documents' => [['number' => $data['document_number'] ?? null]]];
            $duplicates = app(ProfileDuplicateService::class)->find($p->id, 'individual', $search, null, ProfileDuplicateService::nameOnly($p->id));
            if ($duplicates->isNotEmpty()) {
                return back()->withInput($request->except(['use_profile_id', 'duplicates_confirmed']))
                    ->with('companion_duplicates', $duplicates->map(fn ($d) => (array) $d)->all());
            }
        }
        try {
            $guests->add($reservation, $data, $request->user()?->id);
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.companion.added'))->with('warning', LinkedGuestRules::warnings($reservation));
    }

    public function destroy(Request $request, Reservation $reservation, int $guest, ReservationGuestService $guests): RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        abort_unless(DB::table('pms_reservation_guests')->where('reservation_id', $reservation->id)->where('id', $guest)->where('role', '!=', 'primary')->exists(), 404);   // Düşük (b)
        try {
            $guests->remove($reservation, $guest);
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.companion.removed'));
    }
}
