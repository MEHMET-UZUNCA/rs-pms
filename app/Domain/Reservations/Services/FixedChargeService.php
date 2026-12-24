<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationLock;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Support\Audit\DeletedRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fidelio Fixed Charges: rezervasyona bağlı, gece kapanışında kendiliğinden folyoya yazılan ücretler (otopark, ek yatak, bebek karyolası,
 * evcil hayvan …). Sıklık: once (başlangıç gününde bir kez), daily (her gece), weekly (başlangıç gününün haftanın aynı gününde).
 * Kayıt, kapanan iş gününe (stay_date) yazılır; aynı gün ikinci kez yazılmaz (idempotency anahtarı + last_posted_date).
 * Döviz (Reservations.txt 2811; boş = otel para birimi): tutar rezervasyonun sözleşme kuruyla (Ratecode Rate, Cashier.txt 6075) çevrilir.
 */
class FixedChargeService
{
    public const FREQUENCIES = ['once', 'daily', 'weekly'];

    public function __construct(private readonly PostingService $postings, private readonly FolioService $folios) {}

    /** @param  array{transaction_code_id: int, description?: ?string, quantity: float|int|string, amount: float|int|string, frequency: string, date_from: string, date_to: string, folio_window?: int, currency_code?: ?string} $data */
    public function add(Reservation $reservation, array $data): int
    {
        if (in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true)) {
            throw new ReservationException(__('pms.err.fixed_closed'));
        }
        $from = CarbonImmutable::parse($data['date_from']);
        $to = CarbonImmutable::parse($data['date_to']);
        $lastNight = $reservation->departure_date->toImmutable()->subDay();
        if ($from->lt($reservation->arrival_date->toImmutable()) || $to->gt($lastNight) || $to->lt($from)) {
            throw new ReservationException(__('pms.err.fixed_dates', ['from' => $reservation->arrival_date->format('d.m.Y'), 'to' => $lastNight->format('d.m.Y')]));
        }

        return DB::transaction(function () use ($reservation, $data, $from, $to) {
            ReservationLock::rows([$reservation->id]);   // tek kilit sırası: rezervasyon otel satırından önce
            if ($reservation->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id, $from->toDateString(), $to->toDateString());   // FD-3
            }

            $id = DB::table('pms_fixed_charges')->insertGetId([
                'reservation_id' => $reservation->id, 'transaction_code_id' => $data['transaction_code_id'], 'description' => $data['description'] ?? null,
                'quantity' => $data['quantity'], 'amount' => $data['amount'], 'frequency' => $data['frequency'],
                'date_from' => $from->toDateString(), 'date_to' => $to->toDateString(), 'folio_window' => $data['folio_window'] ?? 1,
                'currency_code' => $this->foreign((int) $reservation->property_id, $data['currency_code'] ?? null),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->syncDeposits($reservation);

            return $id;
        });
    }

    public function delete(Reservation $reservation, int $id): void
    {
        DB::transaction(function () use ($reservation, $id) {
            ReservationLock::rows([$reservation->id]);   // tek kilit sırası: rezervasyon otel satırından önce
            $row = DB::table('pms_fixed_charges')->where('reservation_id', $reservation->id)->where('id', $id)->first();
            if ($row && $reservation->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id, (string) $row->date_from, (string) $row->date_to);   // FD-3
            }
            DeletedRows::of('reservation', $reservation->id, (int) $reservation->property_id, DB::table('pms_fixed_charges')->where('reservation_id', $reservation->id)->where('id', $id));
            $this->syncDeposits($reservation);
        });
    }

    /** Yüzde türündeki depozito talebi sabit ücretleri de içerir (Suite8 Add fixed charges to total amount for deposits). */
    private function syncDeposits(Reservation $reservation): void
    {
        if (ReservationOptions::get((int) $reservation->property_id)['deposit_include_fixed_charges']) {
            app(DepositPolicyService::class)->sync($reservation->fresh(), auth()->id());
        }
    }

    /**
     * Konaklamanın bütün sabit ücretleri, yazılacağı geceye göre ve folyoya yazılacak tutarla (otel para birimi; vergi hariç kodda vergi dahil).
     * Yazılmış ücretler de içindedir. $items: ücretli envanter kalemleri de (postItems ile aynı kural). Dövizli ücretin kuru yoksa o gün null.
     *
     * @return array<string, ?float> tarih => tutar
     */
    public function planned(Reservation $reservation, bool $items = false): array
    {
        $folio = new Folio(['property_id' => $reservation->property_id, 'reservation_id' => $reservation->id, 'window' => 1]);
        $arrival = $reservation->arrival_date->toImmutable();
        $departure = $reservation->departure_date->toImmutable();
        $charges = DB::table('pms_fixed_charges')->where('reservation_id', $reservation->id)->orderBy('id')->get();
        if ($items) {
            $charges = $charges->concat(DB::table('pms_reservation_items as ri')->join('pms_items as i', 'i.id', '=', 'ri.item_id')->where('ri.reservation_id', $reservation->id)
                ->whereNotNull('i.transaction_code_id')->where('i.price', '>', 0)->get(['i.transaction_code_id', 'i.price as amount', 'ri.quantity', 'ri.date_from', 'ri.date_to'])
                ->each(function ($i) {
                    $i->frequency = 'daily';
                    $i->date_to = CarbonImmutable::parse($i->date_to)->subDay()->toDateString();   // kalemin bitişi hariçtir
                }));
        }
        $codes = TransactionCode::query()->findMany($charges->pluck('transaction_code_id')->unique())->keyBy('id');
        $out = [];
        foreach ($charges as $charge) {
            $code = $codes->get($charge->transaction_code_id);
            for ($d = $arrival; $d->lt($departure); $d = $d->addDay()) {
                if (self::isDue($charge, $d)) {
                    $key = $d->toDateString();
                    $amount = $this->amounts($reservation, $charge, $key)['amount'];
                    if ($amount === null || (array_key_exists($key, $out) && $out[$key] === null)) {
                        $out[$key] = null;

                        continue;
                    }
                    $out[$key] = round(($out[$key] ?? 0) + ($code ? $this->postings->chargeTotal($folio, $code, $amount, $d) : $amount), 2);
                }
            }
        }

        return $out;
    }

    /** Otel para birimi boş saklanır. */
    private function foreign(int $propertyId, ?string $currency): ?string
    {
        return $currency && $currency !== Property::query()->whereKey($propertyId)->value('base_currency') ? $currency : null;
    }

    /**
     * Ücretin bir gecelik tutarı (adetle, vergi eklenmeden): gece kapanışı, proforma, kart ve depozito aynı hesabı kullanır. Yazılmış gecede
     * kaydın kuru. Kur yoksa amount null.
     *
     * @return array{amount: ?float, currency: ?string, foreign: ?float, rate: ?float}
     */
    public function amounts(Reservation $reservation, object $charge, string $date): array
    {
        $total = round((float) $charge->amount * (float) $charge->quantity, 2);
        $currency = $charge->currency_code ?? null;
        if (! $currency) {
            return ['amount' => $total, 'currency' => null, 'foreign' => null, 'rate' => null];
        }
        $posted = ($charge->last_posted_date ?? null) && $date <= substr((string) $charge->last_posted_date, 0, 10)
            ? (float) DB::table('pms_postings')->where('idempotency_key', "fixed:{$date}:{$charge->id}")->value('exchange_rate') : 0.0;
        $rate = $posted ?: ContractExchangeRate::chargeRate($reservation, $currency, $date);

        return ['amount' => $rate ? round($total * $rate, 2) : null, 'currency' => $currency, 'foreign' => $total, 'rate' => $rate ?: null];
    }

    /** Bu gece yazılacak dövizli ücretlerden kuru olmayan ilk döviz (gece kapanışı hiçbir ücret yazmadan denetler). */
    public function missingRate(int $propertyId, string $businessDate): ?string
    {
        foreach ($this->dueRows($propertyId, $businessDate)->whereNotNull('currency_code') as $charge) {
            if ($this->amounts(Reservation::query()->findOrFail($charge->reservation_id), $charge, $businessDate)['amount'] === null) {
                return $charge->currency_code;
            }
        }

        return null;
    }

    /** İçerideki rezervasyonların o gece yazılacak, henüz yazılmamış ücretleri. */
    private function dueRows(int $propertyId, string $businessDate): Collection
    {
        $date = CarbonImmutable::parse($businessDate);

        return DB::table('pms_fixed_charges as f')->join('pms_reservations as r', 'r.id', '=', 'f.reservation_id')
            ->where('r.property_id', $propertyId)->where('r.status', 'in_house')
            ->where('f.date_from', '<=', $businessDate)->where('f.date_to', '>=', $businessDate)
            ->where(fn ($q) => $q->whereNull('f.last_posted_date')->orWhere('f.last_posted_date', '<', $businessDate))
            ->orderBy('f.id')->get(['f.*'])->filter(fn ($charge) => self::isDue($charge, $date));
    }

    /** Ücret bu gece yazılacak mı? */
    public static function isDue(object $charge, CarbonImmutable $date): bool
    {
        $from = CarbonImmutable::parse($charge->date_from);
        if ($date->lt($from) || $date->gt(CarbonImmutable::parse($charge->date_to))) {
            return false;
        }

        return match ($charge->frequency) {
            'once' => $date->isSameDay($from),
            'weekly' => $date->dayOfWeek === $from->dayOfWeek,
            default => true,
        };
    }

    /**
     * Gece kapanışı: içerideki rezervasyonların o geceye düşen sabit ücretlerini yazar.
     *
     * @return array{fixed_charges_posted: int, fixed_charges_amount: float, item_charges_posted: int, item_charges_amount: float}
     */
    public function postForDate(int $propertyId, string $businessDate, ?int $userId): array
    {
        $count = 0;
        $total = 0.0;
        foreach ($this->dueRows($propertyId, $businessDate) as $charge) {
            $reservation = Reservation::query()->findOrFail($charge->reservation_id);
            $folio = Folio::query()->where('reservation_id', $reservation->id)->where('window', $charge->folio_window)->where('status', 'open')->first()
                ?? $this->folios->window($reservation, (int) $charge->folio_window);
            $code = TransactionCode::query()->findOrFail($charge->transaction_code_id);
            $sum = $this->amounts($reservation, $charge, $businessDate);
            if ($sum['amount'] === null) {
                throw new PostingException(__('pms.fixed.err_no_rate', ['currency' => $sum['currency']]));
            }
            // Dövizli ücret: folyoya otel parası; döviz tutarı ve kur kayda yazılır (folyo ve faturada görünür)
            $unit = $sum['currency'] ? $sum['amount'] / (float) $charge->quantity : (float) $charge->amount;
            $amount = (float) $this->postings->charge($folio, $code, $unit, (float) $charge->quantity, $charge->description ?: $code->name, ($sum['currency'] ? [
                'foreign_currency' => $sum['currency'], 'foreign_amount' => $sum['foreign'], 'foreign_unit_price' => (float) $charge->amount, 'exchange_rate' => $sum['rate'],
            ] : []) + [
                'source' => 'fixed_charge', 'posted_by' => $userId, 'stay_date' => $businessDate, 'idempotency_key' => "fixed:{$businessDate}:{$charge->id}",
            ])->amount;
            DB::table('pms_fixed_charges')->where('id', $charge->id)->update(['last_posted_date' => $businessDate, 'updated_at' => now()]);
            $count++;
            $total += $amount;
        }

        return ['fixed_charges_posted' => $count, 'fixed_charges_amount' => round($total, 2)] + $this->postItems($propertyId, $businessDate, $userId);
    }

    /**
     * Envanter kalemleri (Inventory sekmesi: bebek yatağı, ek yatak …): fiyatı ve departman kodu tanımlı kalemin ücreti, kalemin
     * gecelerine (date_from ≤ gece < date_to) düşen her gece kapanışında adet × fiyat olarak 1. pencereye yazılır.
     *
     * @return array{item_charges_posted: int, item_charges_amount: float}
     */
    private function postItems(int $propertyId, string $businessDate, ?int $userId): array
    {
        $rows = DB::table('pms_reservation_items as ri')->join('pms_reservations as r', 'r.id', '=', 'ri.reservation_id')->join('pms_items as i', 'i.id', '=', 'ri.item_id')
            ->where('r.property_id', $propertyId)->where('r.status', 'in_house')->where('ri.date_from', '<=', $businessDate)->where('ri.date_to', '>', $businessDate)
            ->whereNotNull('i.transaction_code_id')->where('i.price', '>', 0)->orderBy('ri.id')
            ->get(['ri.id', 'ri.reservation_id', 'ri.quantity', 'i.name', 'i.price', 'i.transaction_code_id']);
        $count = 0;
        $total = 0.0;
        foreach ($rows as $row) {
            $reservation = Reservation::query()->findOrFail($row->reservation_id);
            $folio = Folio::query()->where('reservation_id', $reservation->id)->where('window', 1)->where('status', 'open')->first() ?? $this->folios->window($reservation, 1);
            $posting = $this->postings->charge($folio, TransactionCode::query()->findOrFail($row->transaction_code_id), (float) $row->price, (float) $row->quantity, $row->name, [
                'source' => 'fixed_charge', 'posted_by' => $userId, 'stay_date' => $businessDate, 'idempotency_key' => "item:{$businessDate}:{$row->id}",
            ]);
            if ($posting->wasRecentlyCreated) {
                $count++;
                $total += (float) $posting->amount;
            }
        }

        return ['item_charges_posted' => $count, 'item_charges_amount' => round($total, 2)];
    }
}
