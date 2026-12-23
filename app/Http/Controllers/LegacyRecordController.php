<?php

namespace App\Http\Controllers;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\LegacyFolio;
use App\Domain\Migration\LegacyRawRecordView;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileHistory;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Profil / rezervasyon kartı → "Fidelio kaydı" (salt okunur): Fidelio'dan okunan bütün view'lar ve kolonları, değer, RS PMS karşılığı, "kullanılmıyor".
 * Yetki kartınki (rotalar kart grubunda); folyo arşivi sayfaları görme + folyo görme yetkisiyle (SORU-44). Anonim profilde / misafiri anonim rezervasyonda ve ham kaydı olmayan kayıtta 404.
 */
class LegacyRecordController extends Controller
{
    public function reservation(Reservation $reservation): View
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        $records = LegacyRawRecordView::forReservation($reservation);
        abort_if($records === null, 404);

        $legacy = LegacyRawRecordView::baseId($reservation);
        $folio = auth()->user()?->can('permission', 'cashiering.billing') && LegacyFolio::has((int) $reservation->property_id, $legacy)
            ? route('reservations.fidelio-folio', $reservation) : null;

        return view('legacy-record', ['records' => $records, 'back' => route('reservations.edit', $reservation), 'folio' => $folio,
            'label' => $reservation->confirmation_number.' — '.DB::table('pms_profiles')->where('id', $reservation->profile_id)->value('display_name')]);
    }

    /**
     * RS PMS'e alınmış Fidelio rezervasyonunun folyo arşivi (SORU-45): Fidelio kaydı ekranındaki "Folyo hareketleri". Salt okunur; yetki
     * rezervasyonu görme + folyo görme (düzenleme gerekmez, SORU-44). Misafiri anonim rezervasyonda ya da arşivde satırı yoksa 404.
     */
    public function reservationFolio(Reservation $reservation): View
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        abort_if($reservation->legacy_system !== LegacyRawRecordView::SYSTEM || $reservation->legacy_id === null, 404);
        abort_if($reservation->profile_id && DB::table('pms_profiles')->where('id', $reservation->profile_id)->whereNotNull('anonymized_at')->exists(), 404);
        $back = auth()->user()?->can('permission', 'reservations.edit') ? route('reservations.fidelio', $reservation) : route('reservations.navigator');

        return $this->folio((int) $reservation->property_id, LegacyRawRecordView::baseId($reservation), $back,
            $reservation->confirmation_number.' — '.DB::table('pms_profiles')->where('id', $reservation->profile_id)->value('display_name'));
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

    /**
     * Geçmiş konaklamanın Fidelio folyo hareketleri ve gece geliri (folyo arşivi, docs/06 §6.11): salt okunur liste. Satır profile ait olmalı
     * (ProfileHistory::owns); RS PMS folyosuyla hiçbir bağ yok.
     */
    public function stayFolio(Profile $profile, string $legacy): View
    {
        abort_unless((int) $profile->property_id === (int) app(Property::class)->id && $profile->anonymized_at === null, 404);
        abort_unless(ProfileHistory::owns($profile, $legacy), 404);
        // Yetki: profili görme + folyo görme (SORU-44); düzenleme yetkisi yoksa geri bağlantısı profil listesine
        $back = auth()->user()?->can('permission', 'profiles.edit') ? route('profiles.edit', $profile) : route('profiles.index');

        return $this->folio((int) $profile->property_id, $legacy, $back, $legacy.' — '.$profile->display_name);
    }

    private function folio(int $propertyId, string $legacy, string $back, string $label): View
    {
        $postings = LegacyFolio::postingsOf($propertyId, $legacy);
        $revenue = LegacyFolio::revenueOf($propertyId, $legacy);
        abort_if($postings->isEmpty() && $revenue->isEmpty(), 404);
        // Fidelio'dan sonradan kalkan satırlar silinmez: ayrı listede, toplamlara girmez
        [$removedPostings, $postings] = $postings->partition(fn ($p) => $p->removed_at !== null);
        [$removedRevenue, $revenue] = $revenue->partition(fn ($r) => $r->removed_at !== null);

        return view('legacy-folio', ['postings' => $postings->values(), 'revenue' => $revenue->values(), 'removedPostings' => $removedPostings->values(),
            'removedRevenue' => $removedRevenue->values(), 'back' => $back, 'label' => $label]);
    }
}
