<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ExchangeRateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kasadaki para hareketleri — folyoya yazılmayan, yalnız kasiyerin kasasını değiştiren işlemler (Fidelio Currency Exchange, kasa devri,
 * güvence depozitosu alma / iade — SORU-11b).
 *
 *  - Döviz bozdurma (pms_currency_exchanges, Fidelio Currency Exchange): misafirden döviz alınır, karşılığı TL ödenir. Kur otelin günlük
 *    "Cash Rate" kurudur (Ayarlar → Döviz kurları; yoksa posting kuru). Komisyon (Exchange Rate Fee, exchange_fee_pct) misafire ödenen
 *    TL'den düşer. Kasa kapanışında nakit kodunun (900) döviz satırı (900|EUR) artı, TL satırı (900|TRY) eksi.
 *    Otel yalnız döviz ALIR; misafire döviz satışı (sell) yoktur (SORU-3, otel kararı). Yön her zaman 'buy'.
 *  - Kasa devri / para çekme (pms_cash_transfers): drop (merkez kasaya / kasaya bırakma), bank_deposit (bankaya yatırma) — vardiyadan
 *    hemen düşer; float (açılış avansı) — kasiyerin vardiyasına hemen girer; transfer (başka kasiyere) — gönderen vardiyadan hemen düşer,
 *    alıcı teslim alınca onun vardiyasına girer. Teslim alınmamış devir gönderen tarafından iptal edilebilir (vardiyası açıkken).
 */
class CashMovementService
{
    public const KINDS = ['drop', 'transfer', 'float', 'bank_deposit'];

    public function __construct(private readonly ExchangeRateService $rates) {}

    /**
     * Kasa kapanışında para hareketinin satırı: nakit ödeme kodu (payment_kind cash, ör. 900) × para birimi — dövizli nakit ödemeler de
     * aynı kodla döviz cinsinden tutulur (900|EUR), böylece kasiyer her dövizi tek satırda sayar. Kod yoksa null.
     */
    public function cashCode(int $propertyId, string $currency): ?object
    {
        $base = Property::query()->findOrFail($propertyId)->base_currency;

        return DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('type', 'payment')->where('is_active', true)
            ->where('payment_kind', 'cash')->where(fn ($c) => $c->whereNull('currency_code')->orWhere('currency_code', $base))
            ->orderByRaw('CAST(code AS UNSIGNED)')->first(['id', 'code', 'name', 'payment_kind']);
    }

    /**
     * Döviz bozdurma için kur ve tutarlar (ekranda ön izleme ve kayıt).
     *
     * @return array{rate: float, gross: float, fee: float, local: float, fee_pct: float, max: ?float}
     */
    public function quote(int $propertyId, string $currency, float $foreignAmount): array
    {
        $row = $this->rates->current($propertyId, $currency);
        if (! $row) {
            throw new PostingException(__('pms.cash.err_no_rate', ['currency' => $currency]));
        }
        $pick = ['cash_rate', 'posting_rate'];
        $rate = 0.0;
        foreach ($pick as $field) {
            if ((float) $row->{$field} > 0) {
                $rate = (float) $row->{$field};
                break;
            }
        }
        if ($rate <= 0) {
            throw new PostingException(__('pms.cash.err_no_rate', ['currency' => $currency]));
        }
        $gross = round($foreignAmount * $rate, 2);
        $pct = (float) ($row->exchange_fee_pct ?? 0);
        $fee = round($gross * $pct / 100, 2);

        return ['rate' => $rate, 'gross' => $gross, 'fee' => $fee, 'local' => round($gross - $fee, 2),
            'fee_pct' => $pct];
    }

    /** @param array{profile_id?: ?int, folio_id?: ?int, guest?: ?string} $who */
    public function exchange(object $shift, string $currency, float $foreignAmount, array $who, int $userId): int
    {
        $this->assertOpen($shift);
        $base = Property::query()->findOrFail($shift->property_id)->base_currency;
        if ($currency === $base || $foreignAmount <= 0) {
            throw new PostingException(__('pms.cash.err_amount'));
        }
        if (! $this->cashCode((int) $shift->property_id, $currency) || ! $this->cashCode((int) $shift->property_id, $base)) {
            throw new PostingException(__('pms.cash.err_no_code', ['currency' => $currency]));
        }
        $q = $this->quote((int) $shift->property_id, $currency, $foreignAmount);

        return DB::transaction(function () use ($shift, $currency, $foreignAmount, $who, $userId, $q) {
            CashierService::lockOpen((int) $shift->id);   // HATA-65
            $id = DB::table('pms_currency_exchanges')->insertGetId([
                'property_id' => $shift->property_id, 'business_date' => $shift->business_date, 'cashier_shift_id' => $shift->id,
                'profile_id' => $who['profile_id'] ?? null, 'folio_id' => $who['folio_id'] ?? null, 'direction' => 'buy', 'currency_code' => $currency,
                'foreign_amount' => round($foreignAmount, 2), 'exchange_rate' => $q['rate'], 'local_amount' => $q['local'], 'fee_amount' => $q['fee'],
                'document_no' => null, 'posted_by' => $userId, 'created_at' => now(),
            ]);
            DB::table('pms_currency_exchanges')->where('id', $id)->update(['document_no' => 'EX'.str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);

            return $id;
        });
    }

    public function transfer(object $fromOrTarget, string $kind, string $currency, float $amount, ?int $toShiftId, ?string $note, int $userId): int
    {
        if (! in_array($kind, self::KINDS, true) || $amount <= 0) {
            throw new PostingException(__('pms.cash.err_amount'));
        }
        $propertyId = (int) $fromOrTarget->property_id;
        if (! $this->cashCode($propertyId, $currency)) {
            throw new PostingException(__('pms.cash.err_no_code', ['currency' => $currency]));
        }
        // float: kasaya giren açılış avansı (gönderen kasa yok, alıcı bu vardiya); diğerleri bu vardiyadan çıkar
        $from = $kind === 'float' ? null : $fromOrTarget;
        if ($from) {
            $this->assertOpen($from);
        }
        if ($kind === 'transfer') {
            $to = $toShiftId ? DB::table('pms_cashier_shifts')->where('id', $toShiftId)->where('property_id', $propertyId)->first() : null;
            if (! $to || $to->status !== 'open' || (int) $to->id === (int) $fromOrTarget->id) {
                throw new PostingException(__('pms.cash.err_target'));
            }
        }
        $immediate = $kind !== 'transfer';

        return DB::transaction(function () use ($propertyId, $fromOrTarget, $from, $kind, $toShiftId, $currency, $amount, $immediate, $userId, $note) {
            CashierService::lockOpen((int) $fromOrTarget->id);   // HATA-65: kapanan vardiyadan / vardiyaya devir yazılmaz

            return DB::table('pms_cash_transfers')->insertGetId([
            'property_id' => $propertyId, 'business_date' => $fromOrTarget->business_date, 'kind' => $kind,
            'from_shift_id' => $from?->id, 'to_shift_id' => $kind === 'transfer' ? $toShiftId : ($kind === 'float' ? $fromOrTarget->id : null),
            'currency_code' => $currency, 'amount' => round($amount, 2), 'status' => $immediate ? 'received' : 'requested',
            'requested_by' => $userId, 'requested_at' => now(), 'received_by' => $immediate ? $userId : null, 'received_at' => $immediate ? now() : null,
            'note' => $note, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /**
     * Alıcı kasiyer devri teslim alır: tutar o an AÇIK vardiyasına girer (devir hangi vardiyasına gönderilmiş olursa olsun — HATA-22).
     * İade edilmiş ama gönderenin açık vardiyası yokken bekleyen devir de aynı yolla gönderenin yeni vardiyasına alınır.
     */
    public function receive(int $transferId, object $shift, int $userId): void
    {
        $this->assertOpen($shift);
        DB::transaction(function () use ($transferId, $shift, $userId) {
            CashierService::lockOpen((int) $shift->id);   // HATA-65
            $t = DB::table('pms_cash_transfers')->where('id', $transferId)->lockForUpdate()->first();
            $cashierOf = fn ($shiftId) => (int) DB::table('pms_cashier_shifts')->where('id', $shiftId)->value('cashier_id');
            if ($t && $t->status === 'requested' && $cashierOf($t->to_shift_id) === (int) $shift->cashier_id && (int) $t->from_shift_id !== (int) $shift->id) {
                DB::table('pms_cash_transfers')->where('id', $transferId)->update(['to_shift_id' => $shift->id, 'status' => 'received', 'received_by' => $userId,
                    'received_at' => now(), 'updated_at' => now()]);

                return;
            }
            if ($t && $t->status === 'returned' && ! $t->return_shift_id && $cashierOf($t->from_shift_id) === (int) $shift->cashier_id) {
                DB::table('pms_cash_transfers')->where('id', $transferId)->update(['return_shift_id' => $shift->id, 'received_by' => $userId,
                    'received_at' => now(), 'updated_at' => now()]);

                return;
            }
            throw new PostingException(__('pms.cash.err_receive'));
        });
    }

    /**
     * Teslim alınmamış devri gönderen (ya da amir) geri alır. Gönderenin vardiyası açıksa devir iptal olur (para hiç çıkmamış sayılır);
     * kapanmışsa "iade" olur: para gönderenin şu an açık vardiyasına girer, açık vardiyası yoksa açınca teslim alır.
     */
    public function cancel(int $transferId, ?object $shift, bool $supervisor = false): void
    {
        DB::transaction(function () use ($transferId, $shift, $supervisor) {
            $t = DB::table('pms_cash_transfers')->where('id', $transferId)->lockForUpdate()->first();
            $from = $t?->from_shift_id ? DB::table('pms_cashier_shifts')->where('id', $t->from_shift_id)->first() : null;
            $own = $from && $shift && (int) $from->cashier_id === (int) $shift->cashier_id;
            if (! $t || ! $from || $t->status !== 'requested' || (! $own && ! $supervisor)) {
                throw new PostingException(__('pms.cash.err_cancel'));
            }
            if ($from->status === 'open') {
                DB::table('pms_cash_transfers')->where('id', $transferId)->update(['status' => 'cancelled', 'updated_at' => now()]);

                return;
            }
            $back = DB::table('pms_cashier_shifts')->where('cashier_id', $from->cashier_id)->where('status', 'open')->orderByDesc('id')->value('id');
            DB::table('pms_cash_transfers')->where('id', $transferId)->update(['status' => 'returned', 'return_shift_id' => $back,
                'received_at' => $back ? now() : null, 'updated_at' => now()]);
        });
    }

    /** Kasiyerin bekleyen devirleri: teslim alacakları ve iadesini bekledikleri (kapanış bunlar varken yapılmaz). */
    public function pendingFor(object $shift): Collection
    {
        return DB::table('pms_cash_transfers as t')->join('pms_cashier_shifts as fs', 'fs.id', '=', 't.from_shift_id')->join('pms_cashiers as c', 'c.id', '=', 'fs.cashier_id')
            ->leftJoin('pms_cashier_shifts as ts', 'ts.id', '=', 't.to_shift_id')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('t.status', 'requested')->where('ts.cashier_id', $shift->cashier_id))
                ->orWhere(fn ($w) => $w->where('t.status', 'returned')->whereNull('t.return_shift_id')->where('fs.cashier_id', $shift->cashier_id)))
            ->orderBy('t.id')->get(['t.*', 'c.number', 'c.name']);
    }

    /** Gönderilmiş, teslim alınmamış devirler (önceki vardiyalardan; amir için bütün kasiyerler) — geri alınabilir. */
    public function outstanding(int $propertyId, ?object $shift, bool $supervisor): Collection
    {
        return DB::table('pms_cash_transfers as t')->join('pms_cashier_shifts as fs', 'fs.id', '=', 't.from_shift_id')->join('pms_cashiers as fc', 'fc.id', '=', 'fs.cashier_id')
            ->leftJoin('pms_cashier_shifts as ts', 'ts.id', '=', 't.to_shift_id')->leftJoin('pms_cashiers as tc', 'tc.id', '=', 'ts.cashier_id')
            ->where('t.property_id', $propertyId)->where('t.status', 'requested')
            ->when(! $supervisor, fn ($q) => $q->where('fs.cashier_id', $shift?->cashier_id ?? 0)->where('t.from_shift_id', '<>', $shift?->id ?? 0))
            ->orderBy('t.id')->get(['t.*', 'fc.number as from_number', 'fc.name as from_name', 'tc.number as to_number', 'tc.name as to_name']);
    }

    /**
     * Vardiyanın kasa kapanışına giren para hareketleri: [kodId|döviz => {system, base, count}] — CashierService::totals'a eklenir.
     *
     * @return Collection<int, object>
     */
    public function shiftRows(object $shift): Collection
    {
        $propertyId = (int) $shift->property_id;
        $base = Property::query()->findOrFail($propertyId)->base_currency;
        $rows = collect();
        $add = function (string $currency, float $amount, float $baseAmount) use (&$rows, $propertyId) {
            $code = $this->cashCode($propertyId, $currency);
            if (! $code) {
                return;
            }
            $rows->push((object) ['transaction_code_id' => (int) $code->id, 'code' => $code->code, 'name' => $code->name, 'payment_kind' => $code->payment_kind,
                'foreign_currency' => $currency, 'system_amount' => $amount, 'base_amount' => $baseAmount, 'cnt' => 1]);
        };
        foreach (DB::table('pms_currency_exchanges')->where('cashier_shift_id', $shift->id)->get() as $x) {
            $sign = $x->direction === 'buy' ? 1 : -1;
            $add($x->currency_code, $sign * (float) $x->foreign_amount, $sign * round((float) $x->foreign_amount * (float) $x->exchange_rate, 2));
            $add($base, -$sign * (float) $x->local_amount, -$sign * (float) $x->local_amount);
        }
        $rate = fn (string $c) => $c === $base ? 1.0 : (float) ($this->rates->current($propertyId, $c)?->posting_rate ?? 0);
        foreach (DB::table('pms_cash_transfers')->where('from_shift_id', $shift->id)->where('status', '<>', 'cancelled')->get() as $t) {
            $add($t->currency_code, -(float) $t->amount, -round((float) $t->amount * $rate($t->currency_code), 2));
        }
        foreach (DB::table('pms_cash_transfers')->where('to_shift_id', $shift->id)->where('status', 'received')->get() as $t) {
            $add($t->currency_code, (float) $t->amount, round((float) $t->amount * $rate($t->currency_code), 2));
        }
        foreach (DB::table('pms_cash_transfers')->where('return_shift_id', $shift->id)->where('status', 'returned')->get() as $t) {   // iade: gönderene geri
            $add($t->currency_code, (float) $t->amount, round((float) $t->amount * $rate($t->currency_code), 2));
        }
        // Güvence depozitosu (SORU-11b): alınan kasaya girer, iade çıkar — kendi ödeme koduyla (nakit / kart / havale), döviz cinsinden
        foreach (DB::table('pms_security_deposit_movements as m')->join('pms_transaction_codes as t', 't.id', '=', 'm.transaction_code_id')
            ->where('m.cashier_shift_id', $shift->id)->whereIn('m.kind', ['security_deposit_in', 'security_deposit_out'])
            ->get(['m.*', 't.code', 't.name', 't.payment_kind']) as $d) {
            $sign = $d->kind === 'security_deposit_in' ? 1 : -1;
            $rows->push((object) ['transaction_code_id' => (int) $d->transaction_code_id, 'code' => $d->code, 'name' => $d->name, 'payment_kind' => $d->payment_kind,
                'foreign_currency' => $d->currency_code === $base ? null : $d->currency_code, 'system_amount' => $sign * (float) $d->amount,
                'base_amount' => $sign * (float) $d->base_amount, 'cnt' => 1]);
        }

        return $rows;
    }

    /** Vardiyanın döviz bozdurmaları ve devirleri (ekran ve kapanış raporu için). */
    public function movements(object $shift): array
    {
        return [
            'exchanges' => DB::table('pms_currency_exchanges as x')->leftJoin('pms_profiles as p', 'p.id', '=', 'x.profile_id')
                ->where('x.cashier_shift_id', $shift->id)->orderBy('x.id')->get(['x.*', 'p.display_name']),
            'transfers' => DB::table('pms_cash_transfers as t')
                ->leftJoin('pms_cashier_shifts as fs', 'fs.id', '=', 't.from_shift_id')->leftJoin('pms_cashiers as fc', 'fc.id', '=', 'fs.cashier_id')
                ->leftJoin('pms_cashier_shifts as ts', 'ts.id', '=', 't.to_shift_id')->leftJoin('pms_cashiers as tc', 'tc.id', '=', 'ts.cashier_id')
                ->where(fn ($q) => $q->where('t.from_shift_id', $shift->id)->orWhere('t.to_shift_id', $shift->id)->orWhere('t.return_shift_id', $shift->id))->orderBy('t.id')
                ->get(['t.*', 'fc.number as from_number', 'fc.name as from_name', 'tc.number as to_number', 'tc.name as to_name']),
            'deposits' => $this->depositMovements($shift),
        ];
    }

    /**
     * Vardiyanın güvence depozitosu hareketleri (SORU-11b) ve döviz bazında net tutar — kapanışta ve vardiya raporunda ayrı satır.
     * Yükümlülüktür (misafire geri verilecek para), gelir değildir.
     *
     * @return array{rows: Collection<int, object>, totals: array<string, array{in: float, out: float}>}
     */
    public function depositMovements(object $shift): array
    {
        $rows = DB::table('pms_security_deposit_movements as m')->join('pms_reservations as r', 'r.id', '=', 'm.reservation_id')
            ->leftJoin('pms_profiles as p', 'p.id', '=', 'r.profile_id')->leftJoin('pms_transaction_codes as t', 't.id', '=', 'm.transaction_code_id')
            ->where('m.cashier_shift_id', $shift->id)->orderBy('m.id')->get(['m.*', 'r.confirmation_number', 'p.display_name', 't.code', 't.name as code_name']);
        $totals = [];
        foreach ($rows as $m) {
            $totals[$m->currency_code] ??= ['in' => 0.0, 'out' => 0.0];
            if ($m->kind === 'withhold') {   // HATA-55: kesinti mahsup edildi (kasadaki para gelire döner; kasa toplamını değiştirmez)
                if (! $m->reversed_at) {
                    $totals[$m->currency_code]['applied'] = ($totals[$m->currency_code]['applied'] ?? 0.0) + (float) $m->amount;
                }

                continue;
            }
            $totals[$m->currency_code][$m->kind === 'security_deposit_in' ? 'in' : 'out'] += (float) $m->amount;
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    private function assertOpen(object $shift): void
    {
        if ($shift->status !== 'open') {
            throw new PostingException(__('pms.err.shift_closed'));
        }
    }
}
