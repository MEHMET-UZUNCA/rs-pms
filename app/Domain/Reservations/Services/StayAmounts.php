<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Rates\Models\Package;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Rates\Services\RateCalculator;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Support\ChildCategories;
use App\Domain\Reservations\Support\ReservationOptions;
use Illuminate\Support\Collection;

/**
 * Rezervasyon kartında gösterilen tutarlar (Suite8 Reservation 1 → Show original rate amount, Show sum of extra charges). Yalnız okur:
 * gece fiyatı, folyo ve aktarılan kayıt değişmez.
 */
class StayAmounts
{
    public function __construct(private readonly RateCalculator $rates) {}

    /**
     * original ve extras (tarih => tutar) null ise seçenek kapalıdır ya da gösterilecek bir şey yoktur; toplam null ise hesaplanamamıştır.
     *
     * @return array{original: array<string, ?float>|null, original_total: ?float, extras: array<string, ?float>|null, extras_total: ?float}
     */
    public function for(Reservation $r): array
    {
        $options = ReservationOptions::get((int) $r->property_id);
        $nights = $r->nightRows->where('status', '!=', 'cancelled')->sortBy('stay_date');
        $original = $options['show_original_rate'] ? $this->original($r, $nights) : [];
        $extras = $options['show_extra_charges'] && ! in_array($r->status, ['cancelled', 'no_show'], true) ? $this->extras($r, $nights) : null;
        $total = fn (?array $rows) => ! $rows || in_array(null, $rows, true) ? null : round(array_sum($rows), 2);

        return [
            'original' => $original ?: null,
            // Konaklamanın asıl oda tutarı: elle fiyatlı gecelerde kodun fiyatı, diğer gecelerde gecenin kendi tutarı
            'original_total' => $original ? $total($nights->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => array_key_exists($n->stay_date->toDateString(), $original)
                ? $original[$n->stay_date->toDateString()] : (float) $n->amount])->all()) : null,
            'extras' => $extras, 'extras_total' => $extras === [] ? 0.0 : $total($extras),
        ];
    }

    /**
     * Elle fiyatlı gecelerde fiyat kodunun kendi fiyatı, gecenin dövizinde; kodda o güne fiyat yoksa ya da kodun dövizi gecenin dövizinden
     * başkaysa (kod sonradan değişmiş) null.
     *
     * @param  Collection<int, ReservationNight>  $nights
     * @return array<string, ?float>
     */
    private function original(Reservation $r, Collection $nights): array
    {
        $out = [];
        foreach ($nights->filter(fn ($n) => $n->is_overridden && $n->rateCode) as $n) {
            $out[$n->stay_date->toDateString()] = $n->rateCode->currency_code === $n->currency_code
                ? $this->rates->quote($n->rateCode, (int) $n->charge_room_type_id, $n->stay_date, (int) $n->adults, array_map(fn ($c) => (int) $n->{$c}, ChildCategories::FIELDS),
                    (int) $r->extra_beds, 0, $r->room?->number)->amount : null;
        }

        return $out;
    }

    /**
     * Gecenin ek ücretleri otel para biriminde, folyoya yazılacak tutarla (vergi hariç kodda vergi dahil): fiyata dahil olmayan paketler, sabit
     * ücretler ve ücretli envanter kalemleri. Paketin kuru girilmemişse o gece null.
     *
     * @param  Collection<int, ReservationNight>  $nights
     * @return array<string, ?float>
     */
    private function extras(Reservation $r, Collection $nights): array
    {
        $out = app(FixedChargeService::class)->planned($r, true);
        $postings = app(PostingService::class);
        $folio = new Folio(['property_id' => $r->property_id, 'reservation_id' => $r->id, 'window' => 1]);
        foreach ($nights->where('is_complimentary', false)->where('is_house_use', false) as $n) {   // gece kapanışı ücretsiz geceye paket yazmaz
            $date = $n->stay_date->toDateString();
            $board = $n->package_id ? Package::query()->with('elements')->find($n->package_id) : $n->rateCode?->package;
            try {
                $lines = PackagePosting::nightCharges($n, $r, $board)['extra'];
            } catch (PostingException) {
                $out[$date] = null;

                continue;
            }
            if ($lines === []) {
                continue;
            }
            $rate = app(ExchangeRateService::class)->rateCodeRate((int) $r->property_id, $n->currency_code, $date);
            foreach ($lines as [$element, $amount, , , $exact]) {
                $code = TransactionCode::query()->find($element->transaction_code_id);
                $base = $exact ?? ($rate === null ? null : round($amount * $rate, 2));
                $out[$date] = $base === null || (array_key_exists($date, $out) && $out[$date] === null) ? null
                    : round(($out[$date] ?? 0) + ($code ? $postings->chargeTotal($folio, $code, $base, $n->stay_date) : $base), 2);
            }
        }
        ksort($out);

        return $out;
    }
}
