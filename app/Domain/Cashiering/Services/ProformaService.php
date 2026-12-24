<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Rates\Models\Package;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Services\ContractExchangeRate;
use App\Domain\Reservations\Services\FixedChargeService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Bilgi faturası / proforma (Suite8 Information Invoice, SORU-19/9). Mali belge değildir, fatura serisinden numara almaz.
 * Konaklamanın tahmini dökümü: rezervasyonun bütün pencerelerinde yazılmış (çevrilmemiş) kayıtlar + henüz yazılmamış geceler
 * (oda ücreti, gecenin tutarı) + gelecekteki sabit ücretler − alınan ödemeler ve depozito. Ücretsiz / house use geceler yazılmaz.
 */
class ProformaService
{
    public const TYPE = 'information_folio';

    /**
     * @return array{posted: list<object>, expected: list<array{date: string, code: ?string, description: string, quantity: float, amount: ?float, foreign?: ?array, no_rate?: string}>, no_rate: list<string>,
     *     deposit: float, charges: float, expected_total: float, payments: float, balance: float}
     */
    public function build(Reservation $r): array
    {
        $bd = CarbonImmutable::parse((string) DB::table('pms_properties')->where('id', $r->property_id)->value('current_business_date'));
        $folioIds = DB::table('pms_folios')->where('reservation_id', $r->id)->pluck('id');
        $posted = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->whereIn('p.folio_id', $folioIds)->where('p.ledger', 'guest')->whereNull('p.reversed_by_id')->whereNull('p.reversal_of_id')
            ->orderBy('p.business_date')->orderBy('p.id')
            ->get(['p.id', 'p.business_date', 't.code', 'p.description', 'p.quantity', 'p.amount', 'p.foreign_currency', 'p.foreign_amount'])->all();
        // Depozito defterinde kalan (girişte misafir defterine aktarılmamış) alınmış depozito
        $deposit = -round((float) DB::table('pms_postings')->whereIn('folio_id', $folioIds)->where('ledger', 'deposit')->sum('amount'), 2);

        $expected = [];
        if (in_array($r->status, ['confirmed', 'tentative', 'waitlist', 'in_house'], true)) {
            $expected = $this->nights($r);
            $expected = array_merge($expected, $this->fixedCharges($r, $bd));
            usort($expected, fn ($a, $b) => strcmp($a['date'], $b['date']));
        }

        $charges = round(array_sum(array_map(fn ($p) => $p->amount > 0 ? (float) $p->amount : 0.0, $posted)), 2);
        $payments = round(-array_sum(array_map(fn ($p) => $p->amount < 0 ? (float) $p->amount : 0.0, $posted)) + $deposit, 2);
        $expectedTotal = round(array_sum(array_column($expected, 'amount')), 2);   // kuru olmayan satırın tutarı null: toplama girmez

        return ['no_rate' => array_values(array_unique(array_filter(array_column($expected, 'no_rate')))), 'posted' => $posted, 'expected' => $expected, 'deposit' => $deposit, 'charges' => $charges, 'expected_total' => $expectedTotal,
            'payments' => $payments, 'balance' => round($charges + $expectedTotal - $payments, 2)];
    }

    /**
     * Yazılmamış gecelerin ücreti (oda + pansiyon + ek paket, vergi dahil), gece tarihine göre: otel para biriminde tutar (kur yoksa null) ve
     * dövizli gecede döviz tutarı.
     *
     * @return array<string, array{amount: ?float, currency: ?string, foreign: ?float}>
     */
    public function nightTotals(Reservation $r): array
    {
        return collect($this->nights($r))->groupBy('date')->map(function ($rows) {
            $foreign = $rows->pluck('foreign')->filter();

            return ['amount' => $rows->contains(fn ($e) => $e['amount'] === null) ? null : round($rows->sum('amount'), 2),
                'currency' => $foreign->first()['currency'] ?? null, 'foreign' => $foreign->isEmpty() ? null : round($foreign->sum('amount'), 2)];
        })->all();
    }

    /**
     * FD-10: beklenen geceler gece kapanışının yazacağı gibi — dövizli gece fiyat kodu kuruyla otel para birimine çevrilir, ayrıca
     * ücretlendirilen pansiyon ve ek paketler kendi satırında, vergi hariç kodda vergi eklenir. Fiyata dahil pansiyon oda satırındadır.
     * Kuru girilmemiş dövizde tutar null, `no_rate` döviz kodu olur (belgede not düşülür; toplam o satırları içermez).
     *
     * @return list<array<string, mixed>>
     */
    private function nights(Reservation $r): array
    {
        $postings = app(PostingService::class);
        $folio = new Folio(['property_id' => $r->property_id, 'reservation_id' => $r->id, 'window' => 1]);
        $rows = [];
        $nights = ReservationNight::query()->where('reservation_id', $r->id)->where('status', 'expected')->where('is_complimentary', false)
            ->where('is_house_use', false)->orderBy('stay_date')->get();
        $rateCodes = RateCode::query()->with('package.elements', 'roomTransactionCode')->findMany($nights->pluck('rate_code_id')->unique())->keyBy('id');
        foreach ($nights as $night) {
            $date = $night->stay_date->toDateString();
            $rateCode = $rateCodes->get($night->rate_code_id);
            $board = $night->package_id ? Package::query()->with('elements')->find($night->package_id) : $rateCode?->package;
            $rate = ContractExchangeRate::rate($r, $night->currency_code, $date, $night);   // sözleşme kuru (gece kapanışıyla aynı)
            $missing = $rate === null ? $night->currency_code : null;
            try {
                $charges = PackagePosting::nightCharges($night, $r, $board);
            } catch (PostingException) {   // HATA-159: paket elemanının kuru yok; gece kapanışı da kur girilmeden yazmaz
                $missing ??= collect(PackagePosting::currencies([$night], $date))->first(fn ($c) => ContractExchangeRate::elementRate($r, $c, $date) === null);
                $charges = ['included' => [], 'extra' => [], 'room' => (float) $night->amount];
            }
            $base = PackagePosting::baseAmounts($charges, (float) $night->amount, $rate ?? 1.0);
            $total = function (array $lines) use ($postings, $folio, $missing, $night): ?float {   // [kod, gecenin dövizinde tutar, otel parasında tutar]
                return $missing !== null ? null : round(array_sum(array_map(fn ($l) => $l[0]
                    ? $postings->chargeTotal($folio, $l[0], $l[2], $night->stay_date) : $l[2], $lines)), 2);
            };
            $row = function (?TransactionCode $code, string $text, array $lines) use (&$rows, $total, $date, $rate, $missing, $night) {
                $amount = round(array_sum(array_column($lines, 1)), 2);
                if ($amount <= 0) {
                    return;
                }
                $foreign = $rate === 1.0 ? null : ['currency' => $night->currency_code, 'amount' => $amount];
                $rows[] = ['date' => $date, 'code' => $code?->code, 'description' => $text, 'quantity' => 1.0, 'amount' => $total($lines), 'foreign' => $foreign]
                    + ($missing !== null ? ['no_rate' => $missing] : []);
            };
            $code = fn (object $element) => TransactionCode::query()->find($element->transaction_code_id);
            $roomCode = $rateCode?->roomTransactionCode;
            $row($roomCode, trim(($roomCode?->name ?? __('pms.proforma.room')).' '.$night->stay_date->format('d.m.Y')),
                [[$roomCode, $charges['room'], $base['room']], ...array_map(fn ($l, $b) => [$code($l[0]), $l[1], $b], array_values($charges['included']), array_values($base['included']))]);
            foreach ($charges['extra'] as $id => [$element, $amount]) {
                $c = $code($element);
                $row($c, trim(($c?->name ?? '').' '.$night->stay_date->format('d.m.Y')), [[$c, $amount, $base['extra'][$id]]]);
            }
        }

        return $rows;
    }

    /** Gelecek gecelere düşen sabit ücretler (gece kapanışının yazacağı tarihler: iş günü ≤ tarih < çıkış, son yazılandan sonra). */
    private function fixedCharges(Reservation $r, CarbonImmutable $bd): array
    {
        $rows = [];
        $folio = new Folio(['property_id' => $r->property_id, 'reservation_id' => $r->id, 'window' => 1]);
        $departure = CarbonImmutable::parse($r->departure_date);
        $start = CarbonImmutable::parse($r->arrival_date)->max($bd);
        foreach (DB::table('pms_fixed_charges as f')->join('pms_transaction_codes as t', 't.id', '=', 'f.transaction_code_id')
            ->where('f.reservation_id', $r->id)->orderBy('f.id')->get(['f.*', 't.code', 't.name']) as $f) {
            $code = TransactionCode::query()->findOrFail($f->transaction_code_id);
            for ($d = $start; $d->lt($departure); $d = $d->addDay()) {
                if ($f->last_posted_date && $d->toDateString() <= substr((string) $f->last_posted_date, 0, 10)) {
                    continue;
                }
                if (FixedChargeService::isDue($f, $d)) {
                    $sum = app(FixedChargeService::class)->amounts($r, $f, $d->toDateString());   // dövizli ücret: gece kapanışının yazacağı kurla
                    $rows[] = ['date' => $d->toDateString(), 'code' => $f->code, 'description' => $f->description ?: $f->name, 'quantity' => (float) $f->quantity,
                        'amount' => $sum['amount'] === null ? null : app(PostingService::class)->chargeTotal($folio, $code, $sum['amount']),
                        'foreign' => $sum['currency'] ? ['currency' => $sum['currency'], 'amount' => $sum['foreign']] : null] + ($sum['amount'] === null ? ['no_rate' => $sum['currency']] : []);
                }
            }
        }

        return $rows;
    }
}
