<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Reservations\Models\Reservation;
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
     * @return array{posted: list<object>, expected: list<array{date: string, code: ?string, description: string, quantity: float, amount: float}>,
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
            $roomCode = DB::table('pms_rate_codes as rc')->join('pms_transaction_codes as t', 't.id', '=', 'rc.room_transaction_code_id')
                ->where('rc.id', $r->rate_code_id)->first(['t.code', 't.name']);
            $nights = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', 'expected')
                ->where('is_complimentary', false)->where('is_house_use', false)->where('amount', '>', 0)->orderBy('stay_date')->get(['stay_date', 'amount']);
            foreach ($nights as $n) {
                $date = substr((string) $n->stay_date, 0, 10);
                $expected[] = ['date' => $date, 'code' => $roomCode?->code, 'description' => trim(($roomCode?->name ?? __('pms.proforma.room')).' '.CarbonImmutable::parse($date)->format('d.m.Y')),
                    'quantity' => 1.0, 'amount' => round((float) $n->amount, 2)];
            }
            $expected = array_merge($expected, $this->fixedCharges($r, $bd));
            usort($expected, fn ($a, $b) => strcmp($a['date'], $b['date']));
        }

        $charges = round(array_sum(array_map(fn ($p) => $p->amount > 0 ? (float) $p->amount : 0.0, $posted)), 2);
        $payments = round(-array_sum(array_map(fn ($p) => $p->amount < 0 ? (float) $p->amount : 0.0, $posted)) + $deposit, 2);
        $expectedTotal = round(array_sum(array_column($expected, 'amount')), 2);

        return ['posted' => $posted, 'expected' => $expected, 'deposit' => $deposit, 'charges' => $charges, 'expected_total' => $expectedTotal,
            'payments' => $payments, 'balance' => round($charges + $expectedTotal - $payments, 2)];
    }

    /** Gelecek gecelere düşen sabit ücretler (gece kapanışının yazacağı tarihler: iş günü ≤ tarih < çıkış, son yazılandan sonra). */
    private function fixedCharges(Reservation $r, CarbonImmutable $bd): array
    {
        $rows = [];
        $departure = CarbonImmutable::parse($r->departure_date);
        $start = CarbonImmutable::parse($r->arrival_date)->max($bd);
        foreach (DB::table('pms_fixed_charges as f')->join('pms_transaction_codes as t', 't.id', '=', 'f.transaction_code_id')
            ->where('f.reservation_id', $r->id)->orderBy('f.id')->get(['f.*', 't.code', 't.name']) as $f) {
            for ($d = $start; $d->lt($departure); $d = $d->addDay()) {
                if ($f->last_posted_date && $d->toDateString() <= substr((string) $f->last_posted_date, 0, 10)) {
                    continue;
                }
                if (FixedChargeService::isDue($f, $d)) {
                    $rows[] = ['date' => $d->toDateString(), 'code' => $f->code, 'description' => $f->description ?: $f->name,
                        'quantity' => (float) $f->quantity, 'amount' => round((float) $f->amount * (float) $f->quantity, 2)];
                }
            }
        }

        return $rows;
    }
}
