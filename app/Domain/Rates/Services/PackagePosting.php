<?php

namespace App\Domain\Rates\Services;

use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Rates\Models\Package;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Support\ReservationLock;
use App\Support\Audit\DeletedRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * HATA-115: Suite8 paket yazma ritmi ve ek (add-on) paketler.
 *  - Ritim: every_night (her gece), arrival (yalnız geliş gecesi), departure (yalnız son gece), once (paket döneminin ilk gecesi, bir kez).
 *  - Fiyata dahil paket oda ücretinden düşülür; dahil olmayan paket ritim gecesinde ayrıca ücretlendirilir.
 *  - Ek paketler (pms_reservation_packages) rezervasyon kartından eklenir: tarih aralığında, adet × eleman tutarı (ya da adet × elle tutar).
 *  - Allowance (harcama hakkı) elemanı normal paket satırı olarak yazılır; gece kapanışı ona bir hak açar, Simphony harcaması haktan düşer (AllowanceService).
 */
class PackagePosting
{
    public const RHYTHMS = ['every_night', 'arrival', 'departure', 'once'];

    /** Paketin bu gece yazılıp yazılmayacağı; $from / $to ek paketin dönemi (yoksa konaklama). */
    public static function applies(Package $package, Reservation $reservation, string $date, ?string $from = null, ?string $to = null, ?int $nightId = null): bool
    {
        $arrival = $reservation->arrival_date->toDateString();
        $last = $reservation->is_day_use ? $arrival : CarbonImmutable::parse($reservation->departure_date)->subDay()->toDateString();
        $first = max($from ?? $arrival, $arrival);
        $end = min($to ?? $last, $last);
        if ($date < $first || $date > $end) {
            return false;
        }

        return match ($package->posting_rhythm) {
            'arrival' => $date === $arrival,
            'departure' => $date === $last,
            // Bir kez: dönemin ilk gecesi; o paket bu rezervasyona daha önce (iptal edilmemiş) yazıldıysa yeniden yazılmaz (geliş tarihi kaydırılsa da; nights:all — kısaltmada iptal edilen gecenin kaydı da sayılır)
            'once' => $date === $first && ! DB::table('pms_postings as p')->join('pms_reservation_nights as n', 'n.id', '=', 'p.reservation_night_id')
                ->where('n.reservation_id', $reservation->id)->where('p.package_id', $package->id)->whereNull('p.reversed_by_id')->where('p.amount', '>', 0)
                ->when($nightId, fn ($q) => $q->where('n.id', '<>', $nightId))->exists(),
            default => true,
        };
    }

    public static function elementAmount(object $element, int $adults, int $children): float
    {
        return round(match ($element->calc) {
            'per_room' => (float) $element->amount_adult,
            'per_adult' => $adults * (float) $element->amount_adult,
            'per_child' => $children * (float) $element->amount_child,
            default => $adults * (float) $element->amount_adult + $children * (float) $element->amount_child,
        }, 2);
    }

    /**
     * Gecenin paket satırları. included: oda ücretinden düşülen; extra: ayrıca ücretlendirilen.
     * Satır: [element, tutar, anahtar eki, paket id].
     *
     * @return array{included: array<string, array>, extra: array<string, array>}
     */
    public static function lines(ReservationNight $night, Reservation $reservation, ?Package $board): array
    {
        $out = ['included' => [], 'extra' => []];
        $date = $night->stay_date->toDateString();
        $adults = (int) $night->adults;
        $children = (int) $night->children;
        if ($board && self::applies($board, $reservation, $date, null, null, $night->id)) {
            foreach ($board->elements as $element) {
                $amount = self::elementAmount($element, $adults, $children);
                if ($amount > 0) {
                    // Anahtar eki önceki sürümle aynı (pkg:<eleman>) — yeniden çalıştırmada çift kayıt olmaz
                    $out[$board->is_included_in_rate ? 'included' : 'extra'][$element->id] = [$element, $amount, 'pkg:'.$element->id, $board->id];
                }
            }
        }
        $addons = DB::table('pms_reservation_packages')->where('reservation_id', $reservation->id)
            ->where('date_from', '<=', $date)->where('date_to', '>=', $date)->orderBy('id')->get();
        foreach ($addons as $row) {
            $package = Package::query()->with('elements')->find($row->package_id);
            if (! $package || ! self::applies($package, $reservation, $date, substr((string) $row->date_from, 0, 10), substr((string) $row->date_to, 0, 10), $night->id)) {
                continue;
            }
            $quantity = max(1, (int) $row->quantity);
            $side = $package->is_included_in_rate ? 'included' : 'extra';
            if ($row->amount_override !== null) {
                // Elle tutar: paketin ilk elemanının departman koduna tek satır
                $element = $package->elements->first();
                if ($element && (float) $row->amount_override > 0) {
                    $out[$side]['a'.$row->id] = [$element, round($quantity * (float) $row->amount_override, 2), 'addon:'.$row->id, $package->id];
                }

                continue;
            }
            foreach ($package->elements as $element) {
                $amount = round($quantity * self::elementAmount($element, $adults, $children), 2);
                if ($amount > 0) {
                    $out[$side]['a'.$row->id.':'.$element->id] = [$element, $amount, 'addon:'.$row->id.':'.$element->id, $package->id];
                }
            }
        }

        return $out;
    }

    /**
     * Gecenin bütün ücret satırları (gece kapanışı, ön fatura ve proforma aynı hesabı kullanır): dahil paketler, oda (gece fiyatı − dahil
     * paketler) ve ayrıca ücretlendirilenler; gecenin dövizinde. HATA-93: gece fiyatı pansiyon payının altındaysa misafirin borcu gece
     * fiyatını geçmez — oda 0, pansiyon satırları gece fiyatına sığacak oranda küçültülür (kuruş farkı son satıra), ayrıntı `clamped`'da.
     *
     * @return array{included: array<string, array>, extra: array<string, array>, room: float, clamped: ?array{night_amount: float, package_amount: float, ratio: float}}
     */
    public static function nightCharges(ReservationNight $night, Reservation $reservation, ?Package $board): array
    {
        ['included' => $lines, 'extra' => $extra] = self::lines($night, $reservation, $board);
        $packagePart = round(array_sum(array_column($lines, 1)), 2);
        $nightAmount = round((float) $night->amount, 2);
        $room = round($nightAmount - $packagePart, 2);
        $clamped = null;
        if ($room < 0) {
            $ratio = $packagePart > 0 ? $nightAmount / $packagePart : 0.0;
            $done = 0.0;
            $last = array_key_last($lines);
            foreach ($lines as $id => [, $amount]) {
                $lines[$id][1] = $id === $last ? round($nightAmount - $done, 2) : round($amount * $ratio, 2);
                $done = round($done + $lines[$id][1], 2);
            }
            $clamped = ['night_amount' => $nightAmount, 'package_amount' => $packagePart, 'ratio' => round($ratio, 6)];
            $room = 0.0;
        }

        return ['included' => $lines, 'extra' => $extra, 'room' => $room, 'clamped' => $clamped];
    }

    /**
     * Rezervasyon kartı → Packages: ek paket ekler (Suite8 reservation packages). Tarihler konaklama geceleri içinde.
     *
     * @param  array{package_id: int, quantity?: int, date_from: string, date_to: string, amount_override?: float|string|null}  $data
     */
    public static function attach(Reservation $reservation, array $data): int
    {
        if (in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true)) {
            throw new ReservationException(__('pms.err.addon_closed'));
        }
        $arrival = $reservation->arrival_date->toDateString();
        $last = $reservation->is_day_use ? $arrival : CarbonImmutable::parse($reservation->departure_date)->subDay()->toDateString();
        $from = CarbonImmutable::parse($data['date_from'])->toDateString();
        $to = CarbonImmutable::parse($data['date_to'])->toDateString();
        if ($from < $arrival || $to > $last || $to < $from) {
            throw new ReservationException(__('pms.err.addon_dates', ['from' => CarbonImmutable::parse($arrival)->format('d.m.Y'), 'to' => CarbonImmutable::parse($last)->format('d.m.Y')]));
        }
        $override = $data['amount_override'] ?? null;

        return DB::transaction(function () use ($reservation, $data, $from, $to, $override) {
            ReservationLock::rows([$reservation->id]);   // tek kilit sırası: rezervasyon otel satırından önce
            if ($reservation->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id, $from, $to);   // FD-3
            }

            return DB::table('pms_reservation_packages')->insertGetId([
                'reservation_id' => $reservation->id, 'package_id' => (int) $data['package_id'], 'quantity' => max(1, (int) ($data['quantity'] ?? 1)),
                'date_from' => $from, 'date_to' => $to, 'amount_override' => $override === null || $override === '' ? null : round((float) $override, 2),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /** Ek paketi kaldırır; yazılmış geceler folyoda kalır (düzeltme folyodan). */
    public static function detach(Reservation $reservation, int $id): void
    {
        DB::transaction(function () use ($reservation, $id) {
            ReservationLock::rows([$reservation->id]);   // tek kilit sırası: rezervasyon otel satırından önce
            $row = DB::table('pms_reservation_packages')->where('reservation_id', $reservation->id)->where('id', $id)->first();
            if ($row && $reservation->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id, (string) $row->date_from, (string) $row->date_to);   // FD-3
            }
            DeletedRows::of('reservation', $reservation->id, (int) $reservation->property_id, DB::table('pms_reservation_packages')->where('reservation_id', $reservation->id)->where('id', $id));
        });
    }
}
