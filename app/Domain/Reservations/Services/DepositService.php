<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Depozito / ön ödeme takibi (Fidelio Deposit Requests): rezervasyona son tarih ve tutarla istek açılır; folyoya depozito kodu (992 / 904)
 * ile ödeme atılınca en eski bekleyen istek "ödendi" olur. Son tarihi geçen bekleyen istekler navigatörde "Depozito" görünümünde listelenir.
 */
class DepositService
{
    public function request(Reservation $reservation, string $dueDate, float $amount, string $currency): int
    {
        if (in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true)) {
            throw new ReservationException(__('pms.err.closed_reservation', ['status' => __('pms.res.statuses.'.$reservation->status)]));
        }
        $id = DB::table('pms_deposit_requests')->insertGetId(['reservation_id' => $reservation->id, 'due_date' => $dueDate, 'amount' => round($amount, 2),
            'currency_code' => $currency, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->refresh($reservation);
        Audit::record('reservation', $reservation->id, 'deposit_requested', null, ['due' => $dueDate, 'amount' => $amount, 'currency' => $currency], null, $reservation->property_id);

        return $id;
    }

    public function setStatus(Reservation $reservation, int $requestId, string $status, ?int $postingId = null): void
    {
        DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->where('id', $requestId)
            ->update(['status' => $status, 'paid_posting_id' => $postingId, 'updated_at' => now()]);
        $this->refresh($reservation);
        Audit::record('reservation', $reservation->id, 'deposit_'.$status, null, ['request' => $requestId, 'posting' => $postingId], null, $reservation->property_id);
    }

    /** Depozito ödemesi atılınca: en eski bekleyen istek ödendi sayılır. */
    public function matchPayment(Reservation $reservation, int $postingId): ?int
    {
        $pending = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->where('status', 'pending')->orderBy('due_date')->value('id');
        if ($pending) {
            $this->setStatus($reservation, (int) $pending, 'paid', $postingId);
        }

        return $pending ? (int) $pending : null;
    }

    /** Depozito aktarım kodu (Fidelio 904 Deposit transfer); yoksa ilk depozito tipli kod. */
    public const TRANSFER_CODE = '904';

    /**
     * Girişte depozito defteri bakiyesi misafir defterine aktarılır (SORU-6, Suite8 "deposit transferred to guest ledger at check-in").
     * Her folyoda depozito defterinin bakiyesi için iki kayıt: depozito defterine +X (defter kapanır), misafir defterine −X (ödeme olarak
     * folyoda kalır). Folyo bakiyesi değişmez, kasaya girmez (vardiyasız). Bakiye sıfırsa hiçbir şey yazılmaz: ikinci çağrı etkisizdir.
     *
     * @return float aktarılan toplam (pozitif = misafir lehine)
     */
    public function transferToGuestLedger(Reservation $reservation, ?int $userId = null): float
    {
        $folioIds = Folio::query()->where('reservation_id', $reservation->id)->pluck('id');
        $balances = DB::table('pms_postings')->whereIn('folio_id', $folioIds)->where('ledger', 'deposit')
            ->groupBy('folio_id')->selectRaw('folio_id, SUM(amount) as total')->pluck('total', 'folio_id');
        $code = $this->transferCode((int) $reservation->property_id);
        $moved = 0.0;
        foreach ($balances as $folioId => $total) {
            $total = round((float) $total, 2);
            if ($total == 0.0) {
                continue;
            }
            if (! $code) {
                throw new ReservationException(__('pms.deposit.err_no_transfer_code', ['code' => self::TRANSFER_CODE]));
            }
            $folio = Folio::query()->findOrFail($folioId);
            $text = __('pms.deposit.transfer_text');
            $attrs = ['kind' => 'deposit_transfer', 'posted_by' => $userId, 'source' => 'check_in'];
            // Depozito defterinden çıkış (+X) ve misafir defterine giriş (−X); ödeme gibi vergi yok
            $postings = app(PostingService::class);
            $postings->ledgerMove($folio, $code, -$total, 'deposit', $text, $attrs);
            $postings->ledgerMove($folio, $code, $total, 'guest', $text, $attrs);
            $moved += -$total;
        }
        if ($moved != 0.0) {
            Audit::record('reservation', $reservation->id, 'deposit_transferred', null, ['amount' => round($moved, 2)], null, $reservation->property_id);
        }

        return round($moved, 2);
    }

    /**
     * Girişi geri almada aktarım geri çevrilir: henüz geri çevrilmemiş depozito aktarım kayıtları ters kayıtla kapanır (depozito defteri eski
     * bakiyesine döner). Döndürür: geri çevrilen kayıt sayısı.
     */
    public function reverseGuestLedgerTransfer(Reservation $reservation, ?int $userId = null): int
    {
        $folioIds = Folio::query()->where('reservation_id', $reservation->id)->pluck('id');
        $open = Posting::query()->whereIn('folio_id', $folioIds)->where('kind', 'deposit_transfer')->whereNull('reversed_by_id')->whereNull('reversal_of_id')->orderBy('id')->get();
        foreach ($open as $posting) {
            app(PostingService::class)->reverse($posting, null, __('pms.deposit.transfer_undone'), $userId);
        }
        if ($open->isNotEmpty()) {
            Audit::record('reservation', $reservation->id, 'deposit_transfer_reversed', null, ['postings' => $open->pluck('id')->all()], null, $reservation->property_id);
        }

        return $open->count();
    }

    private function transferCode(int $propertyId): ?TransactionCode
    {
        return TransactionCode::query()->where('property_id', $propertyId)->where('type', 'deposit')->where('code', self::TRANSFER_CODE)->first()
            ?? TransactionCode::query()->where('property_id', $propertyId)->where('type', 'deposit')->where('is_active', true)->orderBy('code')->first();
    }

    /** Rezervasyondaki özet: bekleyen toplam ve en yakın son tarih (DepositPolicyService de çağırır). */
    public function refresh(Reservation $reservation): void
    {
        $pending = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->where('status', 'pending');
        $reservation->update(['deposit_required' => round((float) (clone $pending)->sum('amount'), 2), 'deposit_due_date' => (clone $pending)->min('due_date')]);
    }
}
