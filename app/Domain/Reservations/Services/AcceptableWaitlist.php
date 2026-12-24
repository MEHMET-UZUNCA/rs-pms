<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Reservations\WaitlistController;

/**
 * Suite8 Reservation 1 → "Display acceptable reservations automatically": rezervasyon iptal edilince, iptal edilen gecelere rastlayan ve kalış
 * boyunca oda tipinde boş oda bulunan (bekleme listesi ekranındaki "boş oda" ile aynı hesap) bekleme listesi kayıtları. Geliş ve çıkışı iptal
 * edilenle birebir aynı olanlar liste olarak (öncelik, sonra kayıt sırası), yalnız diğerleri varsa sayı olarak gösterilir. Yalnız okur;
 * kesinleştirme bekleme listesindeki işlemle ve onun müsaitlik denetimiyle yapılır.
 */
class AcceptableWaitlist
{
    /** Kesinleşmeden önce oda tutmayan rezervasyonun iptali yer açmaz. */
    private const NO_ROOM = ['waitlist', 'inquiry'];

    /** @return array{exact: list<array<string, mixed>>, others: int, from: ?string, to: ?string}|null  gösterilecek bir şey yoksa null */
    public function after(Reservation $cancelled, string $previousStatus): ?array
    {
        $p = (int) $cancelled->property_id;
        if (in_array($previousStatus, self::NO_ROOM, true) || ! ReservationOptions::get($p)['show_acceptable_waitlist']) {
            return null;
        }
        $bd = Property::query()->findOrFail($p)->current_business_date->toDateString();
        [$from, $to] = [$cancelled->arrival_date->toDateString(), $cancelled->departure_date->toDateString()];
        // Günübirlik (çıkış = giriş) o günü kaplar
        $rows = Reservation::query()->where('property_id', $p)->where('status', 'waitlist')->where('arrival_date', '>=', $bd)
            ->where(fn ($q) => $q->where('arrival_date', '<', $to)->orWhere('arrival_date', $from))
            ->where(fn ($q) => $q->where('departure_date', '>', $from)->orWhere('arrival_date', $from))
            ->with(['profile:id,display_name', 'roomType:id,code'])
            ->orderByRaw('CASE WHEN waitlist_priority IS NULL THEN 1 ELSE 0 END')->orderBy('waitlist_priority')->orderBy('id')->limit(500)->get();
        WaitlistController::available($rows, $p, $bd);
        $rows = $rows->filter(fn ($r) => $r->free !== null && $r->free > 0);
        if ($rows->isEmpty()) {
            return null;
        }
        $exact = $rows->filter(fn ($r) => $r->arrival_date->toDateString() === $from && $r->departure_date->toDateString() === $to);

        return [
            'exact' => $exact->map(fn ($r) => ['id' => $r->id, 'no' => $r->confirmation_number, 'name' => $r->profile?->display_name, 'room_type' => $r->roomType?->code,
                'arrival' => $r->arrival_date->format('d.m.Y'), 'departure' => $r->departure_date->format('d.m.Y'), 'priority' => $r->waitlist_priority, 'free' => $r->free])->values()->all(),
            'others' => $rows->count() - $exact->count(),
            'from' => $rows->min('arrival_date')->format('d.m.Y'), 'to' => $rows->max('arrival_date')->format('d.m.Y'),
        ];
    }
}
