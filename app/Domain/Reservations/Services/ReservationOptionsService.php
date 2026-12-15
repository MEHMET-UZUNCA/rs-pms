<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rezervasyon seçenekleri (Suite8 Reservation → Options, kartta Alt+O "Seçenekler" sekmesi; docs/03):
 *  - Uyarılar (alerts): rezervasyon açılınca, girişte ya da çıkışta gösterilen ileti.
 *  - Notlar: kategorili; dahili / misafire açık; "girişte göster".
 *  - Özel istekler (specials): kod listesinden; profil tercihleri rezervasyona alınabilir.
 *  - İkramlar (amenities): teslim günü, tekrar (bir kez / her gün), adet; teslim edildi / iptal.
 *  - Transferler: geliş / dönüş, araç tipi, saat, yer, uçuş, kişi; onaylandı / yapıldı / iptal.
 *  - Ödeme provizyonu (billing authorization, kart ön provizyonu): istenen tutar, onay kodu, son geçerlilik; çıkışta kendiliğinden bırakılır.
 *  - Güvence depozitosu (security deposit): istenen, alınan, iade, kesinti — yalnız takip (kasa / folyo kaydı yapılmaz).
 */
class ReservationOptionsService
{
    public const ALERT_AREAS = ['reservation', 'check_in', 'check_out'];

    public const AMENITY_CYCLES = ['once', 'daily'];

    public const TRANSPORT_DIRECTIONS = ['arrival', 'departure'];

    public const AUTH_STATUSES = ['requested', 'approved', 'declined', 'released'];

    public const DEPOSIT_METHODS = ['cash', 'card_preauth', 'transfer'];

    /* ---------- uyarılar ---------- */

    public function addAlert(Reservation $r, string $area, string $message, ?int $userId): int
    {
        return (int) DB::table('pms_alerts')->insertGetId(['property_id' => $r->property_id, 'alertable_type' => Reservation::class, 'alertable_id' => $r->id,
            'area' => $area, 'message' => $message, 'is_active' => true, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function closeAlert(Reservation $r, int $id): void
    {
        DB::table('pms_alerts')->where('alertable_type', Reservation::class)->where('alertable_id', $r->id)->where('id', $id)
            ->update(['is_active' => false, 'updated_at' => now()]) ?: throw new ReservationException(__('pms.opt.not_found'));
    }

    /**
     * Gösterilecek iletiler: etkin uyarılar (alan) + girişte "girişte göster" işaretli notlar.
     *
     * @return list<string>
     */
    public function messagesFor(Reservation $r, string $area): array
    {
        $out = DB::table('pms_alerts')->where('alertable_type', Reservation::class)->where('alertable_id', $r->id)->where('is_active', true)
            ->where('area', $area)->orderBy('id')->pluck('message')->all();
        if ($area === 'check_in') {
            array_push($out, ...DB::table('pms_notes')->where('notable_type', Reservation::class)->where('notable_id', $r->id)->where('show_on_check_in', true)
                ->orderBy('id')->pluck('note')->all());
        }

        return array_values(array_map('strval', $out));
    }

    /* ---------- notlar ---------- */

    public function addNote(Reservation $r, ?int $categoryId, string $note, bool $internal, bool $showOnCheckIn, ?int $userId): int
    {
        return (int) DB::table('pms_notes')->insertGetId(['property_id' => $r->property_id, 'notable_type' => Reservation::class, 'notable_id' => $r->id,
            'note_category_id' => $categoryId, 'note' => $note, 'is_internal' => $internal, 'show_on_check_in' => $showOnCheckIn,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function deleteNote(Reservation $r, int $id): void
    {
        DB::table('pms_notes')->where('notable_type', Reservation::class)->where('notable_id', $r->id)->where('id', $id)->delete()
            ?: throw new ReservationException(__('pms.opt.not_found'));
    }

    /* ---------- özel istekler ---------- */

    public function addSpecial(Reservation $r, int $specialId, ?string $note, ?int $userId): void
    {
        DB::table('pms_reservation_special_requests')->updateOrInsert(['reservation_id' => $r->id, 'special_request_id' => $specialId],
            ['note' => $note, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function removeSpecial(Reservation $r, int $id): void
    {
        DB::table('pms_reservation_special_requests')->where('reservation_id', $r->id)->where('id', $id)->delete()
            ?: throw new ReservationException(__('pms.opt.not_found'));
    }

    /** Suite8: misafir profilindeki tercihler (preferences) rezervasyonun özel isteklerine alınır. Eklenen sayı. */
    public function copyProfilePreferences(Reservation $r, ?int $userId): int
    {
        $n = 0;
        $prefs = DB::table('pms_profile_preferences as pp')->join('pms_special_requests as s', 's.id', '=', 'pp.special_request_id')
            ->where('pp.profile_id', $r->profile_id)->where('s.is_active', true)->whereNull('s.deleted_at')->get(['pp.special_request_id', 'pp.note']);
        foreach ($prefs as $p) {
            if (! DB::table('pms_reservation_special_requests')->where('reservation_id', $r->id)->where('special_request_id', $p->special_request_id)->exists()) {
                $this->addSpecial($r, (int) $p->special_request_id, $p->note, $userId);
                $n++;
            }
        }

        return $n;
    }

    /* ---------- ikramlar ---------- */

    public function addAmenity(Reservation $r, int $amenityId, string $date, string $cycle, int $quantity, ?string $note, ?int $userId): int
    {
        $this->assertInStay($r, $date);

        return (int) DB::table('pms_reservation_amenities')->insertGetId(['reservation_id' => $r->id, 'amenity_id' => $amenityId, 'deliver_date' => $date,
            'cycle' => $cycle, 'quantity' => $quantity, 'status' => 'pending', 'note' => $note, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function setAmenityStatus(Reservation $r, int $id, string $status, ?int $userId): void
    {
        $row = DB::table('pms_reservation_amenities')->where('reservation_id', $r->id)->where('id', $id)->first() ?? throw new ReservationException(__('pms.opt.not_found'));
        if ($row->status !== 'pending' && $status !== 'pending') {
            throw new ReservationException(__('pms.opt.err_closed'));
        }
        DB::table('pms_reservation_amenities')->where('id', $row->id)->update(['status' => $status,
            'delivered_by' => $status === 'delivered' ? $userId : null, 'delivered_at' => $status === 'delivered' ? now() : null, 'updated_at' => now()]);
    }

    /**
     * Günün teslim listesi (kat hizmetleri / F&B): bir kezlik o gün, her gün tekrarlananlar konaklama boyunca.
     *
     * @return Collection<int, object>
     */
    public function amenitiesDue(int $propertyId, string $date): Collection
    {
        return DB::table('pms_reservation_amenities as ra')->join('pms_reservations as r', 'r.id', '=', 'ra.reservation_id')
            ->join('pms_amenities as a', 'a.id', '=', 'ra.amenity_id')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->where('r.property_id', $propertyId)->whereIn('r.status', ['confirmed', 'tentative', 'in_house'])->where('ra.status', '<>', 'cancelled')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('ra.cycle', 'once')->where('ra.deliver_date', $date))
                ->orWhere(fn ($w) => $w->where('ra.cycle', 'daily')->where('ra.deliver_date', '<=', $date)->where('r.departure_date', '>', $date)))
            ->orderBy('rm.number')->get(['ra.id', 'ra.status', 'ra.quantity', 'ra.cycle', 'a.code', 'a.name', 'a.department', 'rm.number as room', 'r.id as reservation_id']);
    }

    /* ---------- transferler ---------- */

    /** @param array{direction: string, transport_type_id: int, pickup_at: ?string, location: ?string, flight_no: ?string, persons: int, note: ?string} $data */
    public function addTransport(Reservation $r, array $data, ?int $userId): int
    {
        if ($data['pickup_at']) {
            $day = substr($data['pickup_at'], 0, 10);
            $expected = $data['direction'] === 'arrival' ? $r->arrival_date->toDateString() : $r->departure_date->toDateString();
            if (abs(CarbonImmutable::parse($day)->diffInDays(CarbonImmutable::parse($expected), false)) > 1) {
                throw new ReservationException(__('pms.opt.err_transport_day', ['date' => CarbonImmutable::parse($expected)->format('d.m.Y')]));
            }
        }

        return (int) DB::table('pms_reservation_transports')->insertGetId($data + ['reservation_id' => $r->id, 'status' => 'requested', 'created_by' => $userId,
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function setTransportStatus(Reservation $r, int $id, string $status): void
    {
        $row = DB::table('pms_reservation_transports')->where('reservation_id', $r->id)->where('id', $id)->first() ?? throw new ReservationException(__('pms.opt.not_found'));
        if (in_array($row->status, ['done', 'cancelled'], true)) {
            throw new ReservationException(__('pms.opt.err_closed'));
        }
        DB::table('pms_reservation_transports')->where('id', $row->id)->update(['status' => $status, 'updated_at' => now()]);
    }

    /* ---------- ödeme provizyonu ---------- */

    /** Önerilen provizyon tutarı (Suite8: konaklama tutarı + sabit ücretler). */
    public function suggestedAuthorization(Reservation $r): float
    {
        $fixed = (float) DB::table('pms_fixed_charges')->where('reservation_id', $r->id)->sum('amount');

        return round((float) $r->total_room_amount + max(0, $fixed), 2);
    }

    public function requestAuthorization(Reservation $r, float $amount, string $currency, ?string $note, ?int $userId): int
    {
        if (! $r->payment_token_id) {
            throw new ReservationException(__('pms.opt.err_no_card'));
        }

        return (int) DB::table('pms_billing_authorizations')->insertGetId(['reservation_id' => $r->id, 'type' => 'card_preauth', 'payment_token_id' => $r->payment_token_id,
            'amount' => $amount, 'currency_code' => $currency, 'status' => 'requested', 'note' => $note, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** requested → approved (onay kodu zorunlu) / declined · approved → released. */
    public function setAuthorizationStatus(Reservation $r, int $id, string $status, ?string $approvalCode, ?string $expiresAt, ?int $userId): void
    {
        $row = DB::table('pms_billing_authorizations')->where('reservation_id', $r->id)->where('id', $id)->first() ?? throw new ReservationException(__('pms.opt.not_found'));
        $allowed = ['requested' => ['approved', 'declined'], 'approved' => ['released']][$row->status] ?? [];
        if (! in_array($status, $allowed, true)) {
            throw new ReservationException(__('pms.opt.err_auth_step', ['from' => __('pms.opt.auth_statuses.'.$row->status), 'to' => __('pms.opt.auth_statuses.'.$status)]));
        }
        if ($status === 'approved' && trim((string) $approvalCode) === '') {
            throw new ReservationException(__('pms.opt.err_approval_code'));
        }
        DB::table('pms_billing_authorizations')->where('id', $row->id)->update(array_filter([
            'approval_code' => $status === 'approved' ? trim((string) $approvalCode) : null,
            'approved_by' => $status === 'approved' ? $userId : null, 'approved_at' => $status === 'approved' ? now() : null,
            'expires_at' => $status === 'approved' ? ($expiresAt ?: now()->addDays(7)) : null,
            'released_at' => $status === 'released' ? now() : null,
        ], fn ($v) => $v !== null) + ['status' => $status, 'updated_at' => now()]);
    }

    /** Çıkışta onaylı provizyonlar bırakılır (karttaki blokaj kalkar; sanal POS bağlanınca iptal mesajı da gider). */
    public function releaseAuthorizations(Reservation $r): int
    {
        return DB::table('pms_billing_authorizations')->where('reservation_id', $r->id)->whereIn('status', ['approved', 'requested'])
            ->update(['status' => 'released', 'released_at' => now(), 'updated_at' => now()]);
    }

    /* ---------- güvence depozitosu ---------- */

    public function requireDeposit(Reservation $r, string $method, float $amount, string $currency, ?int $userId): int
    {
        return (int) DB::table('pms_security_deposits')->insertGetId(['property_id' => $r->property_id, 'reservation_id' => $r->id, 'profile_id' => $r->profile_id,
            'method' => $method, 'required_amount' => $amount, 'currency_code' => $currency, 'status' => 'required', 'created_by' => $userId,
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** collect: alındı · refund: iade (referans) · withhold: kesinti (gerekçe zorunlu). Kalan = alınan − iade − kesinti. */
    public function moveDeposit(Reservation $r, int $id, string $action, float $amount, ?string $text): void
    {
        DB::transaction(function () use ($r, $id, $action, $amount, $text) {
            $d = DB::table('pms_security_deposits')->where('reservation_id', $r->id)->where('id', $id)->lockForUpdate()->first()
                ?? throw new ReservationException(__('pms.opt.not_found'));
            $held = round((float) $d->collected_amount - (float) $d->refunded_amount - (float) $d->withheld_amount, 2);
            if ($action !== 'collect' && $amount > $held + 0.004) {
                throw new ReservationException(__('pms.opt.err_deposit_more', ['held' => number_format($held, 2, ',', '.')]));
            }
            if ($action === 'withhold' && trim((string) $text) === '') {
                throw new ReservationException(__('pms.opt.err_withhold_reason'));
            }
            $values = match ($action) {
                'collect' => ['collected_amount' => (float) $d->collected_amount + $amount] + ($text ? ['card_reference' => $text] : []),
                'refund' => ['refunded_amount' => (float) $d->refunded_amount + $amount] + ($text ? ['refund_reference' => $text] : []),
                'withhold' => ['withheld_amount' => (float) $d->withheld_amount + $amount, 'reason' => trim(($d->reason ? $d->reason.' · ' : '').$text)],
            };
            $after = array_merge((array) $d, $values);
            $left = round((float) $after['collected_amount'] - (float) $after['refunded_amount'] - (float) $after['withheld_amount'], 2);
            $values['status'] = match (true) {
                (float) $after['collected_amount'] <= 0 => 'required',
                $left > 0 && (float) $after['refunded_amount'] + (float) $after['withheld_amount'] > 0 => 'partially_refunded',
                $left > 0 => 'collected',
                (float) $after['withheld_amount'] > 0 => 'withheld',
                default => 'refunded',
            };
            DB::table('pms_security_deposits')->where('id', $d->id)->update($values + ['updated_at' => now()]);
        });
    }

    /** Elde tutulan güvence (çıkışta uyarı için). */
    public function depositHeld(Reservation $r): float
    {
        return round((float) DB::table('pms_security_deposits')->where('reservation_id', $r->id)
            ->selectRaw('COALESCE(SUM(collected_amount - refunded_amount - withheld_amount), 0) AS h')->value('h'), 2);
    }

    private function assertInStay(Reservation $r, string $date): void
    {
        if ($date < $r->arrival_date->toDateString() || $date > $r->departure_date->toDateString()) {
            throw new ReservationException(__('pms.opt.err_stay', ['from' => $r->arrival_date->format('d.m.Y'), 'to' => $r->departure_date->format('d.m.Y')]));
        }
    }
}
