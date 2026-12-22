<?php

namespace App\Http\Controllers;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\LegacyRawRecordView;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileHistory;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Profil / rezervasyon kartı → "Fidelio kaydı" (salt okunur): Fidelio'dan okunan bütün view'lar ve kolonları, değer, RS PMS karşılığı, "kullanılmıyor".
 * Yetki kartınki (rotalar kart grubunda). Anonim profilde / misafiri anonim rezervasyonda ve ham kaydı olmayan kayıtta 404.
 */
class LegacyRecordController extends Controller
{
    public function reservation(Reservation $reservation): View
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        $records = LegacyRawRecordView::forReservation($reservation);
        abort_if($records === null, 404);

        return view('legacy-record', ['records' => $records, 'back' => route('reservations.edit', $reservation),
            'label' => $reservation->confirmation_number.' — '.DB::table('pms_profiles')->where('id', $reservation->profile_id)->value('display_name')]);
    }

    public function profile(Profile $profile): View
    {
        abort_unless((int) $profile->property_id === (int) app(Property::class)->id, 404);
        $records = LegacyRawRecordView::forProfile($profile);
        abort_if($records === null, 404);

        return view('legacy-record', ['records' => $records, 'back' => route('profiles.edit', $profile), 'label' => $profile->display_name]);
    }

    /** Profil kartı → Geçmiş konaklamalar → Fidelio satırı: RS PMS'e alınmamış rezervasyonun ham kaydı (yalnız bu profilin listesindeyse) */
    public function stay(Profile $profile, string $legacy): View
    {
        abort_unless((int) $profile->property_id === (int) app(Property::class)->id && $profile->anonymized_at === null, 404);
        abort_unless(ProfileHistory::owns($profile, $legacy), 404);
        $records = LegacyRawRecordView::sections((int) $profile->property_id, 'reservations', $legacy);
        abort_if($records === null, 404);

        return view('legacy-record', ['records' => $records, 'back' => route('profiles.edit', $profile), 'label' => $legacy.' — '.$profile->display_name]);
    }
}
