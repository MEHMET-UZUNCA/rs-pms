<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Reservations\Support\ReservationLock;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Services\AllowanceService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * SORU-19 / 4 — Advance Bill (Suite8; otel kararı gelene kadar Suite8 varsayılanı):
 *  - İçerideki misafirin bugünden çıkışa kadar yazılmamış bütün gecelerinin oda + pansiyon ücreti şimdi yazılır (gece kapanışıyla aynı
 *    hesap: yönlendirme, Multiboard, HATA-93). Kayıtların kaynağı `advance_bill`, iş günü bugündür; gece "posted" olur, gece kapanışı o
 *    geceyi bir daha yazmaz. Fatura kasa ekranından her zamanki gibi kesilir (ön fatura).
 *  - Ücretsiz / house use geceler ön faturaya girmez (gece kapanışı işler).
 *  - Erken çıkış (çıkış tarihi öne çekilir ya da erken check-out): kalmayacağı gecelerin ön fatura kayıtları geri alınır. Faturalanmamış
 *    kayıt ters kayıtla çevrilir (bağlı indirim de); faturalanmışsa aynı departman koduyla eksi "düzeltme" satırı yazılır (fatura
 *    değişmez; yeni faturada / iade faturasında görünür). Kısmi düzeltilmiş kaydın neti geri alınır (FD-8). Gece iptal edilir (kayıtlar ona bağlı kalır).
 *    Folyoda oluşan alacak kasadan iade edilir.
 */
class AdvanceBillService
{
    public const SOURCE = 'advance_bill';

    public function __construct(private readonly PostingService $postings) {}

    /** @return array{nights: int, amount: float} */
    public function post(Reservation $reservation, ?int $userId = null): array
    {
        return DB::transaction(function () use ($reservation, $userId) {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($reservation->status !== 'in_house') {
                throw new ReservationException(__('pms.adv.err_status'));
            }
            $property = Property::query()->findOrFail($reservation->property_id);
            $bd = $property->current_business_date->toDateString();
            $nights = $reservation->nightRows()->where('status', 'expected')->where('stay_date', '>=', $bd)
                ->where('is_complimentary', false)->where('is_house_use', false)->orderBy('stay_date')->with('reservation')->get();
            if ($nights->isEmpty()) {
                throw new ReservationException(__('pms.adv.err_none'));
            }
            $audit = app(NightAuditService::class);
            $total = 0.0;
            foreach ($nights as $night) {
                // Aynı gece daha önce ön faturalanıp geri alındıysa yeni anahtar (geri alınan kayıt yeniden kullanılmaz)
                $round = Posting::query()->where('idempotency_key', 'like', "advance:{$night->id}:%:room")->count() + 1;
                $audit->postNight($property, $night, $userId, self::SOURCE, "advance:{$night->id}:{$round}");
                // Düşük (a): iletideki tutar yazılan toplamdır — oda fiyatı + fiyata dahil olmayan pansiyon / paket / sabit ücretler
                $total += (float) Posting::query()->where('idempotency_key', 'like', "advance:{$night->id}:{$round}:%")->sum('amount');
            }
            $summary = ['nights' => $nights->count(), 'amount' => round($total, 2)];
            Audit::record('reservation', $reservation->id, 'advance_bill', null, $summary + ['from' => $bd,
                'to' => $nights->last()->stay_date->toDateString()], null, $reservation->property_id);

            return $summary;
        });
    }

    /** Ön faturalı ama henüz gece kapanışından geçmemiş gece var mı (kartta / kasada bilgi). */
    public function advancedNights(Reservation $reservation, string $from): int
    {
        return $reservation->nightRows()->where('status', 'posted')->where('stay_date', '>=', $from)
            ->whereExists(fn ($q) => $q->from('pms_postings as p')->whereColumn('p.reservation_night_id', 'pms_reservation_nights.id')->where('p.source', self::SOURCE))
            ->count();
    }

    /**
     * Erken çıkış: $from (dahil) ve sonrasındaki ön faturalı gecelerin kayıtları geri alınır.
     *
     * @return array{nights: int, reversed: float, corrected: float}
     */
    public function release(Reservation $reservation, string $from, ?int $userId = null): array
    {
        $out = ['nights' => 0, 'reversed' => 0.0, 'corrected' => 0.0];
        $nights = ReservationNight::query()->where('reservation_id', $reservation->id)->where('status', 'posted')->where('stay_date', '>=', $from)
            ->whereExists(fn ($q) => $q->from('pms_postings as p')->whereColumn('p.reservation_night_id', 'pms_reservation_nights.id')->where('p.source', self::SOURCE))
            ->orderBy('stay_date')->get();
        if ($nights->isEmpty()) {
            return $out;
        }

        return DB::transaction(function () use ($reservation, $nights, $userId, $out) {
            ReservationLock::rows([$reservation->id]);
            foreach ($nights as $night) {
                $note = __('pms.adv.release_note', ['date' => $night->stay_date->format('d.m.Y')]);
                $charges = Posting::query()->where('reservation_night_id', $night->id)->where('source', self::SOURCE)->whereNull('reversal_of_id')
                    ->where('kind', 'charge')->orderBy('id')->get();
                // Kaydın bugünkü hali: aktarılmış kopyaları ve bölünmüş parçaları (aktarılıp bölünen kayıtta gece bağı yoktur)
                $rows = $charges->flatMap(fn (Posting $charge) => $charge->lineage())->unique('id');
                $live = $rows->whereNull('reversed_by_id');   // elle çevrilmiş kaydın hali yoktur
                foreach ($live as $row) {
                    $this->undo($row, $note, $userId, $out);   // çevrilince faturasız indirimi de çevrilir
                }
                if ($live->isNotEmpty()) {
                    $discounts = Posting::query()->whereIn('discount_of_id', $rows->pluck('id'))->where('kind', 'discount')->orderBy('id')->get()
                        ->flatMap(fn (Posting $discount) => $discount->lineage())->unique('id')->whereNull('reversed_by_id');
                    foreach ($discounts as $discount) {
                        $this->undo($discount, $note, $userId, $out);
                    }
                }
                // FD-7: faturalanmış ya da bölünmüş paket satırında hak ters kayıtla kalkmaz
                app(AllowanceService::class)->revoke($charges->pluck('id')->map(fn ($id) => (int) $id)->all(), Folio::query()->findOrFail($charges->first()->folio_id), $userId);
                // Mali kayıtlar değişmez ve geceye bağlı kalır: gece silinmez, iptal edilir. Aynı tarih yeniden konaklamaya girerse
                // ReservationService::buildNights bu satırı yeniden kullanır.
                $night->update(['status' => 'cancelled', 'posted_posting_id' => null, 'room_id' => null]);   // HATA-102: oda bloke kalmaz
                $out['nights']++;
            }
            $out['reversed'] = round($out['reversed'], 2);
            $out['corrected'] = round(-$out['corrected'], 2);
            Audit::record('reservation', $reservation->id, 'advance_bill_released', null, $out + ['from' => $nights->first()->stay_date->toDateString()],
                null, $reservation->property_id);

            return $out;
        });
    }

    /**
     * FD-8: kayıt, üzerindeki kısmi düzeltmelerle (Adjust) birlikte, net tutarı kadar geri alınır. Kayıt ve düzeltmeleri faturasızsa önce
     * düzeltmeler, sonra kayıt çevrilir; biri faturalıysa kalan net tutar kadar düzeltme satırı yazılır (kayda bağlı: aynı gece yeniden ön
     * faturalanıp yine çözülürse ikinci kez geri verilmez).
     *
     * @param  array{nights: int, reversed: float, corrected: float}  $out
     */
    private function undo(Posting $p, string $note, ?int $userId, array &$out): void
    {
        $adjustments = $this->postings->adjustmentsOf($p);
        $net = round((float) $p->amount + $adjustments->sum(fn (Posting $a) => (float) $a->amount), 2);
        if (! $p->invoice_id && ! $adjustments->contains(fn (Posting $a) => (bool) $a->invoice_id)) {
            foreach ($adjustments as $adjustment) {
                $this->postings->reverse($adjustment, null, $note, $userId);
            }
            $this->postings->reverse($p, null, $note, $userId);
            $out['reversed'] += $net;
        } elseif (abs($net) >= 0.005) {
            $this->postings->correct($p, -$net, __('pms.adv.correction', ['text' => $p->description]), ['source' => self::SOURCE, 'note' => $note, 'posted_by' => $userId]);
            $out['corrected'] -= $net;
        }
    }
}
