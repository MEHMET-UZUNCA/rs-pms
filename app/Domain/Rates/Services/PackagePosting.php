<?php

namespace App\Domain\Rates\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Rates\Models\Package;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Services\ContractExchangeRate;
use App\Domain\Reservations\Support\ReservationLock;
use App\Support\Audit\DeletedRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * HATA-115: Suite8 paket yazma ritmi ve ek (add-on) paketler.
 *  - Ritim: every_night (her gece), arrival (yalnız geliş gecesi), departure (yalnız son gece), once (paket döneminin ilk gecesi, bir kez).
 *  - Fiyata dahil paket oda ücretinden düşülür; dahil olmayan paket ritim gecesinde ayrıca ücretlendirilir.
 *  - Ek paketler (pms_reservation_packages) rezervasyon kartından eklenir: tarih aralığında, adet × eleman tutarı (ya da adet × elle tutar).
 *  - Para birimi (Suite8 Packages → Currency, HATA-159): eleman kendi dövizindeyse o gecenin fiyat kodu kuruyla (rateCodeRate) gecenin dövizine
 *    çevrilir; boşsa (alan gelmeden önceki eleman) tutar gecenin dövizindedir. Elle tutar, girildiği andaki eleman para birimindedir.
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
     * HATA-159: tutarı elemanın para biriminden gecenin dövizine çevirir. Dönen: [gecenin dövizinde tutar, otel parasında kesin tutar].
     * Kesin tutar yalnız çevrilende doludur (500 TRY kahvaltı folyoya 500 yazılsın; EUR'ya çevrilip geri çevrilince 499,87 olmasın).
     *
     * @return array{0: float, 1: ?float}
     */
    public static function convert(float $amount, ?string $from, ?string $to, int $propertyId, string $date, ?float $toRate = null, ?float $fromRate = null): array
    {
        if (! $from || $from === $to) {
            return [$amount, null];
        }
        $rates = app(ExchangeRateService::class);
        // $toRate: gecenin kendi kuru (ContractExchangeRate; aktarılmış / yazılmış gece) — oda satırıyla aynı kur; $fromRate: kaynağın kendi kuru
        [$source, $target] = [$fromRate ?? $rates->rateCodeRate($propertyId, $from, $date), $toRate ?? $rates->rateCodeRate($propertyId, $to, $date)];
        if (! $source || ! $target) {
            throw new PostingException(__('pms.catalog.err_no_rate', ['currency' => $source ? $to : $from]));
        }
        $base = round($amount * $source, 2);

        return [round($base / $target, 2), $base];
    }

    /**
     * Bu rezervasyonun gecesi için çevirici: gecenin ve elemanın kuru sözleşme kuralından gelir (günün kuru değil).
     *
     * @return \Closure(float, ?string): array{0: float, 1: ?float}
     */
    private static function converter(ReservationNight $night, Reservation $reservation): \Closure
    {
        $date = $night->stay_date->toDateString();
        $nightRate = ContractExchangeRate::rate($reservation, $night->currency_code, $date, $night);

        return fn (float $amount, ?string $currency) => self::convert($amount, $currency, $night->currency_code, (int) $reservation->property_id, $date, $nightRate,
            $currency && $currency !== $night->currency_code ? ContractExchangeRate::elementRate($reservation, $currency, $date) : null);
    }

    /**
     * Paketin bir gecelik değeri gecenin / fiyatın dövizinde (rezervasyon geceleri, fiyat hesabı, pansiyon değişikliği aynı hesabı kullanır).
     * Gereken kur girilmemişse null.
     *
     * @param  iterable<object>  $elements
     */
    public static function value(iterable $elements, int $adults, int $children, ?string $currency, int $propertyId, string $date): ?float
    {
        $total = 0.0;
        try {
            foreach ($elements as $e) {
                $total += self::convert(self::elementAmount($e, $adults, $children), $e->currency_code ?? null, $currency, $propertyId, $date)[0];
            }
        } catch (PostingException) {
            return null;
        }

        return round($total, 2);
    }

    /**
     * Gecenin paket satırları. included: oda ücretinden düşülen; extra: ayrıca ücretlendirilen.
     * Satır: [element, gecenin dövizinde tutar, anahtar eki, paket id, otel parasında kesin tutar (yalnız çevrilen satırda)].
     *
     * @return array{included: array<string, array>, extra: array<string, array>}
     */
    public static function lines(ReservationNight $night, Reservation $reservation, ?Package $board): array
    {
        $out = ['included' => [], 'extra' => []];
        $date = $night->stay_date->toDateString();
        $adults = (int) $night->adults;
        $children = (int) $night->children;
        // Elemanın kendi dövizi rezervasyonun sözleşme kuruyla çevrilir (ContractExchangeRate: oda fiyatıyla aynı gün)
        $convert = self::converter($night, $reservation);
        if ($board && self::applies($board, $reservation, $date, null, null, $night->id)) {
            foreach ($board->elements as $element) {
                [$amount, $exact] = $convert(self::elementAmount($element, $adults, $children), $element->currency_code);
                if ($amount > 0) {
                    // Anahtar eki önceki sürümle aynı (pkg:<eleman>) — yeniden çalıştırmada çift kayıt olmaz
                    $out[$board->is_included_in_rate ? 'included' : 'extra'][$element->id] = [$element, $amount, 'pkg:'.$element->id, $board->id, $exact];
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
                    [$amount, $exact] = $convert(round($quantity * (float) $row->amount_override, 2), $row->currency_code);
                    $out[$side]['a'.$row->id] = [$element, $amount, 'addon:'.$row->id, $package->id, $exact];
                }

                continue;
            }
            foreach ($package->elements as $element) {
                [$amount, $exact] = $convert(round($quantity * self::elementAmount($element, $adults, $children), 2), $element->currency_code);
                if ($amount > 0) {
                    $out[$side]['a'.$row->id.':'.$element->id] = [$element, $amount, 'addon:'.$row->id.':'.$element->id, $package->id, $exact];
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
                $lines[$id][4] = null;   // oranlanan satır gecenin dövizindeki tutarından yazılır
                $done = round($done + $lines[$id][1], 2);
            }
            $clamped = ['night_amount' => $nightAmount, 'package_amount' => $packagePart, 'ratio' => round($ratio, 6)];
            $room = 0.0;
        }

        return ['included' => $lines, 'extra' => $extra, 'room' => $room, 'clamped' => $clamped];
    }

    /**
     * Ücret satırlarının otel parasındaki tutarları; gece kapanışı ve proforma aynı hesabı kullanır. Gecenin toplamı değişmez: çevrilmiş eleman
     * kendi kesin tutarıyla, oda "gece tutarının karşılığı − dahil paketler" ile yazılır. Çevrilmiş eleman yoksa her satır tek tek çevrilir.
     *
     * @param  array{included: array<string, array>, extra: array<string, array>, room: float}  $charges  nightCharges() sonucu
     * @return array{included: array<string, float>, extra: array<string, float>, room: float}
     */
    public static function baseAmounts(array $charges, float $nightAmount, float $rate): array
    {
        $line = fn (array $l) => $l[4] ?? round($l[1] * $rate, 2);
        $out = ['included' => array_map($line, $charges['included']), 'extra' => array_map($line, $charges['extra']), 'room' => round($charges['room'] * $rate, 2)];
        if (array_filter($charges['included'], fn ($l) => $l[4] !== null)) {
            $room = round(round($nightAmount * $rate, 2) - array_sum($out['included']), 2);
            if ($room < 0 || $charges['room'] <= 0) {   // oda payı 0: kuruş farkı son paket satırına
                $last = array_key_last($out['included']);
                $out['included'][$last] = round($out['included'][$last] + $room, 2);
                $room = 0.0;
            }
            $out['room'] = $room;
        }

        return $out;
    }

    /**
     * Gecenin pansiyon tutarı (ek paketler hariç) gecenin dövizinde: gece kapanışının geceye yazdığı ve kartın yazılmamış gecede gösterdiği.
     *
     * @param  array{included: array<string, array>, extra: array<string, array>}  $charges  nightCharges() sonucu
     * @return array{package_amount: float, package_included_amount: float}
     */
    public static function boardAmounts(array $charges): array
    {
        $sum = fn (array $lines) => array_sum(array_map(fn ($l) => str_starts_with($l[2], 'pkg:') ? $l[1] : 0, $lines));

        return ['package_amount' => round($sum($charges['included']) + $sum($charges['extra']), 2), 'package_included_amount' => round($sum($charges['included']), 2)];
    }

    /**
     * Karttaki gece tablosunun Paket sütunu: gecenin dövizinde; yazılmamış gecede gece kapanışının yazacağı tutar (elemanın para birimi
     * rezervasyondan sonra seçilmiş ya da kur değişmiş olabilir), yazılmış ve Fidelio'dan gelen gecede kayıtlı tutar. Kur yoksa null.
     */
    public static function shownBoardAmount(ReservationNight $night, Reservation $reservation): ?float
    {
        $id = $night->package_id ?: ($night->status === 'expected' && ! $night->legacy_id ? DB::table('pms_rate_codes')->where('id', $night->rate_code_id)->value('package_id') : null);
        $board = $id && $night->status === 'expected' && ! $night->legacy_id ? Package::query()->with('elements')->find($id) : null;
        if (! $board) {
            return (float) $night->package_amount;
        }
        try {
            return self::boardAmounts(self::nightCharges($night, $reservation, $board))['package_amount'];
        } catch (PostingException) {
            return null;
        }
    }

    /**
     * Bu gecelerin yazılması için kuru gereken eleman para birimleri (gece kapanışı hiçbir oda ücreti yazmadan denetler).
     *
     * @param  iterable<ReservationNight>  $nights
     * @return list<string>
     */
    public static function currencies(iterable $nights, string $date): array
    {
        $nights = collect($nights);
        $addons = DB::table('pms_reservation_packages')->whereIn('reservation_id', $nights->pluck('reservation_id')->unique()->all() ?: [0])
            ->where('date_from', '<=', $date)->where('date_to', '>=', $date)->get(['package_id', 'currency_code']);
        $packages = $nights->pluck('package_id')->merge(DB::table('pms_rate_codes')->whereIn('id', $nights->pluck('rate_code_id')->unique()->all() ?: [0])->pluck('package_id'))
            ->merge($addons->pluck('package_id'))->filter()->unique()->values()->all();

        return DB::table('pms_package_elements')->whereIn('package_id', $packages ?: [0])->whereNotNull('currency_code')->distinct()->pluck('currency_code')
            ->merge($addons->pluck('currency_code'))->filter()->unique()->values()->all();
    }

    /**
     * Gecenin fiyata dahil pansiyon payı (elle fiyatın alt sınırı). Elemanın para birimi seçiliyse güncel hesap (gece, para birimi seçilmeden
     * önce kurulmuş olabilir); yoksa gecede yazılı pay (Fidelio'dan gelen gecede Fidelio'nun tutarı). Paylaşım fiyatı seçili kayıtta gecedeki pay
     * bölünen tutara kırpılmış olabilir (SORU-49), bu yüzden orada da paketin gerçek değeri hesaplanır.
     */
    public static function includedShare(ReservationNight $night, Reservation $reservation): float
    {
        $board = $night->package_id ? Package::query()->with('elements')->find($night->package_id) : null;
        if (! $board || ! $board->is_included_in_rate || (! $reservation->share_rate_mode && $board->elements->whereNotNull('currency_code')->isEmpty())) {
            return (float) $night->package_included_amount;
        }
        $date = $night->stay_date->toDateString();
        if (! self::applies($board, $reservation, $date, null, null, $night->id)) {
            return 0.0;
        }

        try {   // gece kapanışının yazacağı pay: sözleşme kuruyla
            $convert = self::converter($night, $reservation);

            return round($board->elements->sum(fn ($e) => $convert(self::elementAmount($e, (int) $night->adults, (int) $night->children), $e->currency_code)[0]), 2);
        } catch (PostingException) {
            return (float) $night->package_included_amount;
        }
    }

    /**
     * HATA-159: yazılmamış gecelerde dahil paketler gece fiyatına eşit ya da üstündeyse (oda geliri 0) ya da eleman kuru yoksa uyarı.
     *
     * @return list<string>
     */
    public static function warnings(Reservation $reservation): array
    {
        $nights = $reservation->nightRows()->where('status', 'expected')->where('is_complimentary', false)->where('is_house_use', false)
            ->where('amount', '>', 0)->orderBy('stay_date')->get();
        $boards = Package::query()->with('elements')->whereIn('id', $nights->pluck('package_id')->filter()->unique()->all() ?: [0])->get()->keyBy('id');
        $addons = DB::table('pms_reservation_packages')->where('reservation_id', $reservation->id)->exists();
        $over = $missing = [];
        foreach ($nights as $night) {
            $board = $boards->get($night->package_id);
            if (! $addons && ! $board) {
                continue;
            }
            try {
                $charges = self::nightCharges($night, $reservation, $board);
            } catch (PostingException $e) {
                $missing[] = $e->getMessage();

                continue;
            }
            if ($charges['room'] <= 0 && $charges['included']) {
                $over[] = __('pms.nprice.below_package_item', ['date' => $night->stay_date->format('d.m.Y'),
                    'amount' => number_format((float) $night->amount, 2, ',', '.').' '.$night->currency_code,
                    'package' => number_format($charges['clamped']['package_amount'] ?? (float) $night->amount, 2, ',', '.').' '.$night->currency_code]);
            }
        }
        $list = implode('; ', array_slice($over, 0, 5)).(count($over) > 5 ? ' …' : '');

        return [...array_values(array_unique($missing)), ...($over ? [__('pms.catalog.over_warning', ['list' => $list, 'count' => count($over)])] : [])];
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
        $override = $override === null || $override === '' ? null : round((float) $override, 2);
        // Elle tutar, paketin ilk elemanının para birimindedir; kayıtta tutulur ki eleman sonradan değişince girilmiş tutarın anlamı değişmesin
        $currency = $override === null ? null : DB::table('pms_package_elements')->where('package_id', (int) $data['package_id'])->orderBy('id')->value('currency_code');

        return DB::transaction(function () use ($reservation, $data, $from, $to, $override, $currency) {
            ReservationLock::rows([$reservation->id]);   // tek kilit sırası: rezervasyon otel satırından önce
            if ($reservation->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id, $from, $to);   // FD-3
            }

            return DB::table('pms_reservation_packages')->insertGetId([
                'reservation_id' => $reservation->id, 'package_id' => (int) $data['package_id'], 'quantity' => max(1, (int) ($data['quantity'] ?? 1)),
                'date_from' => $from, 'date_to' => $to, 'amount_override' => $override, 'currency_code' => $currency,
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
