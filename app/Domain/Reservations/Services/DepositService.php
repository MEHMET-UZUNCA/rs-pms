<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Support\Facades\DB;

/**
 * Depozito / ön ödeme takibi (Fidelio Deposit Requests): rezervasyona son tarih ve tutarla istek açılır; folyoya depozito kodu (992 / 904)
 * ile ödeme atılınca ödenen tutar en erken son tarihli isteklerden başlayarak dağıtılır (kısmi ödemede istek bekler, paid_amount artar). Son tarihi geçen bekleyen istekler navigatörde "Depozito" görünümünde listelenir.
 */
class DepositService
{
    /** HATA-96: bu durumlardaki rezervasyonun bekleyen depozito talebi olmaz. */
    public const CLOSED = ['cancelled', 'no_show', 'checked_out'];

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

    /**
     * Elle durum: "ödendi" işaretlenen istek ödeme kaydı olmadan tam ödenmiş sayılır (paid_amount = amount, posting yok); "bekliyor"a
     * dönen istek yeniden ödemelerden hesaplanır.
     */
    public function setStatus(Reservation $reservation, int $requestId, string $status, ?int $postingId = null): void
    {
        $row = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->where('id', $requestId)->first();
        if (! $row) {
            return;
        }
        DB::table('pms_deposit_requests')->where('id', $requestId)->update(['status' => $status, 'paid_posting_id' => $postingId,
            'paid_amount' => $status === 'paid' ? $row->amount : 0, 'updated_at' => now()]);
        $this->recompute($reservation);
        Audit::record('reservation', $reservation->id, 'deposit_'.$status, null, ['request' => $requestId, 'posting' => $postingId], null, $reservation->property_id);
    }

    /**
     * Depozito ödemesi atılınca (HATA-87): ödenen tutar kadar istek kapanır; kısmi ödemede istek "bekliyor" kalır, paid_amount artar,
     * kalan bekler. Döndürür: ödemenin ilk uygulandığı istek.
     */
    public function matchPayment(Reservation $reservation, int $postingId): ?int
    {
        $before = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->pluck('paid_amount', 'id')->map(fn ($v) => (float) $v);
        $this->recompute($reservation, $postingId);
        $after = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->orderBy('due_date')->orderBy('id')->get();
        $hit = $after->first(fn ($r) => (float) $r->paid_amount > ($before[$r->id] ?? 0.0) + 0.004);
        if ($hit) {
            Audit::record('reservation', $reservation->id, $hit->status === 'paid' ? 'deposit_paid' : 'deposit_partly_paid', null,
                ['request' => (int) $hit->id, 'posting' => $postingId, 'paid' => (float) $hit->paid_amount, 'amount' => (float) $hit->amount], null, $reservation->property_id);
        }

        return $hit ? (int) $hit->id : null;
    }

    /**
     * Gerçek depozito ödemelerinden (folyolardaki çevrilmemiş "deposit" kayıtları) bekleyen / ödenmiş isteklere dağıtım: en erken son
     * tarihten başlayarak her isteğe tutarı kadar. Para birimi: ana para birimindeki istek ana para birimindeki ödemelerle, dövizli istek aynı
     * dövizle alınan ödemenin döviz tutarıyla karşılanır. Elle "ödendi" işaretlenen (ödeme kaydı olmayan) istek dağıtıma girmez.
     * Ödeme çevrildiğinde de çağrılır; istek yeniden "bekliyor" olur.
     */
    public function recompute(Reservation $reservation, ?int $postingId = null): void
    {
        $base = (string) DB::table('pms_properties')->where('id', $reservation->property_id)->value('base_currency');
        $payments = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $reservation->id)
            ->where('p.kind', 'deposit')->whereNull('p.reversed_by_id')->whereNull('p.reversal_of_id')->orderBy('p.id')
            ->get(['p.id', 'p.amount', 'p.foreign_currency', 'p.foreign_amount']);
        $pool = [];
        $poolBase = [];   // aynı ödemelerin otel para birimi karşılığı (ödeme kaydının kuruyla)
        foreach ($payments as $p) {
            $foreign = $p->foreign_currency && $p->foreign_currency !== $base && $p->foreign_amount !== null;
            $cur = $foreign ? $p->foreign_currency : $base;
            $pool[$cur] = ($pool[$cur] ?? 0.0) + ($foreign ? abs((float) $p->foreign_amount) * ((float) $p->amount <= 0 ? 1 : -1) : -(float) $p->amount);
            $poolBase[$cur] = ($poolBase[$cur] ?? 0.0) - (float) $p->amount;
        }
        // SORU-26, Varsayılan (Suite8): başka dövizle alınan depozito da isteğe sayılır (ödeme kuruyla otel para birimine, oradan isteğin
        // dövizine günün folyo kuruyla). billing.deposit_request_same_currency_only açıksa yalnız aynı dövizle ödeme sayılır.
        $crossCurrency = ! GlobalSettings::value((int) $reservation->property_id, 'billing', 'deposit_request_same_currency_only');
        $last = $postingId ?? ($payments->last()->id ?? null);
        $closed = in_array($reservation->status, self::CLOSED, true);
        $rows = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->whereIn('status', ['pending', 'paid'])
            ->orderBy('due_date')->orderBy('id')->get();
        $rows = $rows->reject(fn ($row) => $row->status === 'paid' && ! $row->paid_posting_id)->values();   // elle ödendi
        // 1. geçiş: her istek önce kendi dövizindeki ödemeyle (SORU-26 / 1764: TRY ve EUR istekte EUR ödeme önce EUR isteğine)
        $applied = [];
        foreach ($rows as $row) {
            $amount = round((float) $row->amount, 2);
            $apply = round(max(0.0, min($pool[$row->currency_code] ?? 0.0, $amount)), 2);
            if ($apply > 0) {
                $share = $apply / max(0.01, $pool[$row->currency_code]);
                $poolBase[$row->currency_code] -= $poolBase[$row->currency_code] * $share;
            }
            $pool[$row->currency_code] = ($pool[$row->currency_code] ?? 0.0) - $apply;
            $applied[$row->id] = $apply;
        }
        foreach ($rows as $row) {
            $amount = round((float) $row->amount, 2);
            $apply = $applied[$row->id];
            // 2. geçiş: eksik kalan, kendi dövizindeki isteklere dağıtıldıktan sonra artan başka döviz ödemesiyle
            if ($crossCurrency && $apply < $amount - 0.004) {
                $apply = round($apply + $this->applyOtherCurrencies($pool, $poolBase, $row->currency_code, $base, $amount - $apply, (int) $reservation->property_id), 2);
            }
            $status = $apply >= $amount - 0.004 ? 'paid' : 'pending';
            if ($closed && $status === 'pending') {
                // HATA-96: kapanmış (iptal / no-show / çıkış) rezervasyonda talep yeniden açılmaz (cancelPending ile aynı sonuç)
                DB::table('pms_deposit_requests')->where('id', $row->id)->update($apply > 0
                    ? ['status' => 'paid', 'amount' => $apply, 'paid_amount' => $apply, 'paid_posting_id' => $row->paid_posting_id ?? $last, 'updated_at' => now()]
                    : ['status' => 'cancelled', 'paid_amount' => 0, 'paid_posting_id' => null, 'updated_at' => now()]);

                continue;
            }
            $same = $row->paid_posting_id && round((float) $row->paid_amount, 2) === $apply;
            $posting = $apply > 0 ? ($same ? $row->paid_posting_id : $last) : null;
            if ($status !== $row->status || round((float) $row->paid_amount, 2) !== $apply || (int) $row->paid_posting_id !== (int) $posting) {
                DB::table('pms_deposit_requests')->where('id', $row->id)->update(['status' => $status, 'paid_amount' => $apply, 'paid_posting_id' => $posting, 'updated_at' => now()]);
            }
        }
        $this->refresh($reservation);
    }

    /**
     * SORU-26: isteğin dövizi dışındaki ödemelerden eksik kadarını karşılar (havuzlar yerinde azalır). Dönen tutar isteğin dövizinde.
     *
     * @param  array<string, float>  $pool  döviz => döviz tutarı
     * @param  array<string, float>  $poolBase  döviz => otel para birimi karşılığı
     */
    private function applyOtherCurrencies(array &$pool, array &$poolBase, string $currency, string $base, float $need, int $propertyId): float
    {
        $rate = $currency === $base ? 1.0 : (float) (app(ExchangeRateService::class)->current($propertyId, $currency)?->posting_rate ?? 0);
        if ($rate <= 0) {
            return 0.0;
        }
        $needBase = $need * $rate;
        $applied = 0.0;
        foreach ($poolBase as $cur => $value) {
            if ($cur === $currency || $value < 0.005 || $needBase < 0.005) {
                continue;
            }
            $take = min($value, $needBase);
            $pool[$cur] -= $pool[$cur] * $take / $value;
            $poolBase[$cur] -= $take;
            $needBase -= $take;
            $applied += $take / $rate;
        }

        return min($need, $applied);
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
        // Para birimi başına ayrı çift: dövizli depozito misafir defterinde de o dövizle durur (iade sınırı ve kur farkı dövize bakar).
        // Çevrilmiş kayıt ve tersi (net sıfır) dışarıda: eski ters kayıtlar döviz taşımaz, para birimi ayrımını bozar.
        $balances = DB::table('pms_postings')->whereIn('folio_id', $folioIds)->where('ledger', 'deposit')->whereNull('reversed_by_id')->whereNull('reversal_of_id')
            ->groupBy('folio_id', 'foreign_currency')->orderBy('folio_id')->orderBy('foreign_currency')
            ->selectRaw('folio_id, foreign_currency, SUM(amount) as total, SUM(foreign_amount) as foreign_total')->get();
        $code = $this->transferCode((int) $reservation->property_id);
        $moved = 0.0;
        foreach ($balances as $row) {
            $total = round((float) $row->total, 2);
            if ($total == 0.0) {
                continue;
            }
            if (! $code) {
                throw new ReservationException(__('pms.deposit.err_no_transfer_code', ['code' => self::TRANSFER_CODE]));
            }
            $folio = Folio::query()->findOrFail($row->folio_id);
            $text = __('pms.deposit.transfer_text');
            $foreign = round((float) $row->foreign_total, 2);
            $fx = fn (int $sign) => $row->foreign_currency && $foreign != 0.0
                ? ['foreign_currency' => $row->foreign_currency, 'foreign_amount' => $sign * $foreign, 'exchange_rate' => round($total / $foreign, 8)] : [];
            $attrs = ['kind' => 'deposit_transfer', 'posted_by' => $userId, 'source' => 'check_in'];
            // Depozito defterinden çıkış (+X) ve misafir defterine giriş (−X); ödeme gibi vergi yok
            $postings = app(PostingService::class);
            $postings->ledgerMove($folio, $code, -$total, 'deposit', $text, $attrs + $fx(-1));
            $postings->ledgerMove($folio, $code, $total, 'guest', $text, $attrs + $fx(1));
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
        if (in_array($reservation->status, self::CLOSED, true)) {
            $reservation->update(['deposit_required' => 0, 'deposit_due_date' => null]);   // HATA-96

            return;
        }
        $pending = DB::table('pms_deposit_requests')->where('reservation_id', $reservation->id)->where('status', 'pending');
        $open = (clone $pending)->get(['amount', 'paid_amount'])->sum(fn ($r) => max(0.0, (float) $r->amount - (float) $r->paid_amount));   // HATA-87: kalan
        $reservation->update(['deposit_required' => round($open, 2), 'deposit_due_date' => (clone $pending)->min('due_date')]);
    }
}
