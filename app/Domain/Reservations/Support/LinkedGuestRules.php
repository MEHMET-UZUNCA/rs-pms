<?php

namespace App\Domain\Reservations\Support;

use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Suite8 Global Settings → Reservation 2 → Multi guest link (Setup.txt 17374–17440): kişi sayısı bağlı misafirleri tutmalı, eksik belge ve
 * yaş için kaydederken uyarı, girişte engel. Alt seçenekler kılavuzdaki gibi yalnız üst seçenek açıkken geçerlidir (belge ve çocuk:
 * adults_match_linked_guests; yaş: show_guest_age). Kişi sayısı yalnız tek odalı kayıtta denetlenir (bizde her kayıt tek odadır).
 */
class LinkedGuestRules
{
    /** @return list<string> kaydederken gösterilecek uyarılar */
    public static function warnings(Reservation $r): array
    {
        $o = ReservationOptions::get((int) $r->property_id);

        return array_values(array_filter([
            $o['adults_match_linked_guests'] && $o['guest_documents_warn'] ? self::documentMessage($r) : null,
            $o['show_guest_age'] && $o['guest_age_warn'] ? self::ageMessage($r) : null,
        ]));
    }

    /** @return list<string> girişi engelleyen eksikler */
    public static function checkInErrors(Reservation $r): array
    {
        $o = ReservationOptions::get((int) $r->property_id);

        return array_values(array_filter([
            $o['adults_match_linked_guests'] ? self::countMessage($r, (bool) $o['match_children_number']) : null,
            $o['adults_match_linked_guests'] && $o['guest_documents_deny_check_in'] ? self::documentMessage($r) : null,
            $o['show_guest_age'] && $o['guest_age_deny_check_in'] ? self::ageMessage($r) : null,
        ]));
    }

    /**
     * Kılavuzun paylaşım yolu (Reservations s. 233: 2 yetişkin + 0 yetişkin) kişiyi bir kayda, profilini öbürüne yazar. Varsayılan: 0 yetişkinli
     * paylaşan yalnız kendi ana misafiriyle girer; profili, odayı ödeyen kaydın eksik misafiri yerine sayılır.
     */
    private static function countMessage(Reservation $r, bool $children): ?string
    {
        $companions = self::companions($r);
        $linked = 1 + ($children ? $companions : $companions->where('role', '!=', 'child'))->count();
        $persons = (int) $r->adults + ($children ? (int) $r->children : 0);   // Match children number: yetişkin + çocuk = bütün bağlı misafirler
        $ok = $r->share_group_id && (int) $r->adults === 0 ? $linked === 1 + ($children ? (int) $r->children : 0)
            : $persons >= $linked && $persons <= $linked + self::zeroAdultSharers($r, $companions);

        return $ok ? null : ($children ? __('pms.companion.err_persons_match', ['persons' => $persons, 'linked' => $linked])
            : __('pms.companion.err_adults_match', ['adults' => $persons, 'linked' => $linked]));
    }

    /** Aynı odayı aynı tarihlerde 0 yetişkinle paylaşan, bu kayda zaten bağlı olmayan ana misafirler. */
    private static function zeroAdultSharers(Reservation $r, Collection $companions): int
    {
        if (! $r->share_group_id) {
            return 0;
        }

        return Reservation::query()->where('share_group_id', $r->share_group_id)->where('id', '<>', $r->id)->where('adults', 0)
            ->whereIn('status', ['confirmed', 'tentative', 'in_house'])->where('arrival_date', '<', $r->departure_date)->where('departure_date', '>', $r->arrival_date)
            ->pluck('profile_id')->map(fn ($id) => (int) $id)->unique()->diff($companions->pluck('profile_id')->map(fn ($id) => (int) $id)->push((int) $r->profile_id))->count();
    }

    /** Doğum tarihi, doğum yeri ya da uyruğu eksik misafirler (ana misafir dahil). */
    private static function documentMessage(Reservation $r): ?string
    {
        $main = DB::table('pms_profiles')->where('id', (int) $r->profile_id)->get(['display_name', 'birth_date', 'birth_place', 'nationality_code']);
        $names = $main->concat(self::companions($r))->filter(fn ($g) => blank($g->birth_date) || blank($g->birth_place) || blank($g->nationality_code))->pluck('display_name');

        return $names->isEmpty() ? null : __('pms.companion.missing_documents', ['names' => $names->implode(' · ')]);
    }

    private static function ageMessage(Reservation $r): ?string
    {
        $names = self::companions($r)->whereNull('age')->pluck('display_name');

        return $names->isEmpty() ? null : __('pms.companion.missing_age', ['names' => $names->implode(' · ')]);
    }

    /** @return Collection<int, object> */
    private static function companions(Reservation $r): Collection
    {
        return DB::table('pms_reservation_guests as g')->join('pms_profiles as p', 'p.id', '=', 'g.profile_id')->where('g.reservation_id', $r->id)
            ->where('g.profile_id', '!=', (int) $r->profile_id)->orderBy('g.id')
            ->get(['g.profile_id', 'g.role', 'g.age', 'p.display_name', 'p.birth_date', 'p.birth_place', 'p.nationality_code']);
    }
}
