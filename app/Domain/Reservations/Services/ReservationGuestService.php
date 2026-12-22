<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use App\Support\PlainData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Beraberindeki misafirler (Suite8 Accompanying Guests): rezervasyona ana misafir dışında kişi eklenir (var olan profil ya da ad, uyruk,
 * doğum tarihi ve kimlikle yeni profil). Sicil kartında, içerideki misafirler raporunda ve Simphony ad sorgusunda görünür. İçerideki
 * rezervasyona eklenen kişi girişli sayılır; giriş / çıkış ve geri alınmaları kişilerin zamanlarını da günceller (ReservationService).
 */
class ReservationGuestService
{
    public const ROLES = ['accompanying', 'child'];

    public function __construct(private ProfileService $profiles) {}

    /**
     * @return Collection<int, object>
     */
    public function list(Reservation $reservation): Collection
    {
        $rows = DB::table('pms_reservation_guests as g')->join('pms_profiles as p', 'p.id', '=', 'g.profile_id')
            ->where('g.reservation_id', $reservation->id)->where('g.profile_id', '!=', (int) $reservation->profile_id)->orderBy('g.id')
            ->get(['g.id', 'g.profile_id', 'g.role', 'g.age', 'g.checked_in_at', 'g.checked_out_at', 'p.display_name', 'p.nationality_code', 'p.birth_date']);
        $docs = DB::table('pms_profile_identities')->whereIn('profile_id', $rows->pluck('profile_id'))->orderBy('id')->get(['profile_id', 'document_type', 'document_number'])
            ->groupBy('profile_id');

        return $rows->each(function ($g) use ($docs) {
            $d = $docs[$g->profile_id][0] ?? null;
            $number = $d ? PlainData::read($d->document_number) : '';
            $g->document_type = $d?->document_type;
            $g->document = $number !== '' ? self::mask($number) : ($d && PlainData::unreadable($d->document_number) ? __('pms.prof.doc_unreadable') : null);
        });
    }

    /**
     * @param  array{profile_id?: int|null, role?: string|null, age?: int|null, last_name?: string|null, first_name?: string|null,
     *     nationality_code?: string|null, birth_date?: string|null, document_type?: string|null, document_number?: string|null}  $data
     */
    public function add(Reservation $reservation, array $data, ?int $userId): int
    {
        if (in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true)) {
            throw new ReservationException(__('pms.companion.err_closed'));
        }

        return DB::transaction(function () use ($reservation, $data, $userId) {
            $profileId = (int) ($data['profile_id'] ?? 0);
            if ($profileId) {
                $profile = Profile::query()->where('property_id', $reservation->property_id)->whereIn('type', ProfileService::PERSON_TYPES)->find($profileId)
                    ?? throw new ReservationException(__('pms.companion.err_profile'));
            } else {
                $profile = $this->profiles->save((int) $reservation->property_id, [
                    'type' => 'individual', 'last_name' => trim((string) $data['last_name']), 'first_name' => trim((string) ($data['first_name'] ?? '')) ?: null,
                    'nationality_code' => $data['nationality_code'] ?? null, 'birth_date' => $data['birth_date'] ?? null,
                    'documents' => filled($data['document_number'] ?? null) ? [['type' => $data['document_type'] ?? 'passport', 'number' => $data['document_number']]] : [],
                ], null, $userId);
            }
            if ((int) $profile->id === (int) $reservation->profile_id) {
                throw new ReservationException(__('pms.companion.err_primary'));
            }
            if (DB::table('pms_reservation_guests')->where('reservation_id', $reservation->id)->where('profile_id', $profile->id)->exists()) {
                throw new ReservationException(__('pms.companion.err_duplicate', ['name' => $profile->display_name]));
            }
            $role = in_array($data['role'] ?? null, self::ROLES, true) ? $data['role'] : 'accompanying';
            $id = DB::table('pms_reservation_guests')->insertGetId(['reservation_id' => $reservation->id, 'profile_id' => $profile->id, 'role' => $role,
                'age' => $data['age'] ?? null, 'checked_in_at' => $reservation->status === 'in_house' ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('reservation', $reservation->id, 'companion_added', null, ['profile_id' => $profile->id, 'name' => $profile->display_name, 'role' => $role],
                null, $reservation->property_id);

            return $id;
        });
    }

    public function remove(Reservation $reservation, int $guestId): void
    {
        $row = DB::table('pms_reservation_guests as g')->join('pms_profiles as p', 'p.id', '=', 'g.profile_id')->where('g.reservation_id', $reservation->id)
            ->where('g.id', $guestId)->where('g.role', '!=', 'primary')->first(['g.id', 'g.profile_id', 'p.display_name']);
        if (! $row) {
            return;
        }
        if (DB::table('pms_guest_registrations')->where('reservation_guest_id', $row->id)->exists()) {
            throw new ReservationException(__('pms.companion.err_registered'));
        }
        DB::table('pms_reservation_guests')->where('id', $row->id)->delete();
        Audit::record('reservation', $reservation->id, 'companion_removed', ['profile_id' => $row->profile_id, 'name' => $row->display_name], null, null, $reservation->property_id);
    }

    /** Giriş / çıkış ve geri alınmaları: beraberindeki kişilerin zamanları (çıkmış kişi yeniden girişli sayılmaz). */
    public static function stamp(int $reservationId, string $event): void
    {
        $q = DB::table('pms_reservation_guests')->where('reservation_id', $reservationId)->where('role', '!=', 'primary');
        match ($event) {
            'check_in' => $q->whereNull('checked_in_at')->update(['checked_in_at' => now(), 'updated_at' => now()]),
            'undo_check_in' => $q->update(['checked_in_at' => null, 'checked_out_at' => null, 'updated_at' => now()]),
            'check_out' => $q->whereNotNull('checked_in_at')->whereNull('checked_out_at')->update(['checked_out_at' => now(), 'updated_at' => now()]),
            'undo_check_out' => $q->update(['checked_out_at' => null, 'updated_at' => now()]),
        };
    }

    /** Kimlik numarası ekranda son dört hane dışında gizlenir. */
    public static function mask(string $number): string
    {
        $len = mb_strlen($number);

        return $len <= 4 ? $number : str_repeat('•', $len - 4).mb_substr($number, -4);
    }
}
