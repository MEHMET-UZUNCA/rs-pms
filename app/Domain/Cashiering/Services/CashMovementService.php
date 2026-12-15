<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ExchangeRateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kasadaki para hareketleri — folyoya yazılmayan, yalnız kasiyerin kasasını değiştiren işlemler (Fidelio Currency Exchange, kasa devri).
 *
 *  - Döviz bozdurma (pms_currency_exchanges, Fidelio Currency Exchange): misafirden döviz alınır, karşılığı TL ödenir. Kur otelin günlük
 *    "Cash Rate" kurudur (Ayarlar → Döviz kurları; yoksa posting kuru). Komisyon (Exchange Rate Fee, exchange_fee_pct) misafire ödenen
 *    TL'den düşer. Kasa kapanışında nakit kodunun (900) döviz satırı (900|EUR) artı, TL satırı (900|TRY) eksi.
 *    Misafire döviz satışı (sell) yapılmaz (Suite8 davranışı belirsiz, soruldu).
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
    public function quote(int $propertyId, string $currency, float $foreignAmount, string $direction = 'buy'): array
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

        return ['rate' => $rate, 'gross' => $gross, 'fee' => $fee, 'local' => $direction === 'buy' ? round($gross - $fee, 2) : round($gross + $fee, 2),
            'fee_pct' => $pct, 'max' => isset($row->max_exchange_amount) ? (float) $row->max_exchange_amount : null];
    }

    /** @param array{profile_id?: ?int, folio_id?: ?int, guest?: ?string} $who */
    public function exchange(object $shift, string $currency, float $foreignAmount, string $direction, array $who, int $userId): int
    {
        $this->assertOpen($shift);
        $base = Property::query()->findOrFail($shift->property_id)->base_currency;
        if ($currency === $base || $foreignAmount <= 0 || $direction !== 'buy') {
            throw new PostingException(__('pms.cash.err_amount'));
        }
        if (! $this->cashCode((int) $shift->property_id, $currency) || ! $this->cashCode((int) $shift->property_id, $base)) {
            throw new PostingException(__('pms.cash.err_no_code', ['currency' => $currency]));
        }
        $q = $this->quote((int) $shift->property_id, $currency, $foreignAmount, $direction);
        if ($q['max'] !== null && $foreignAmount > $q['max']) {
            throw new PostingException(__('pms.cash.err_max', ['max' => number_format($q['max'], 2, ',', '.'), 'currency' => $currency]));
        }

        return DB::transaction(function () use ($shift, $currency, $foreignAmount, $direction, $who, $userId, $q) {
            $id = DB::table('pms_currency_exchanges')->insertGetId([
                'property_id' => $shift->property_id, 'business_date' => $shift->business_date, 'cashier_shift_id' => $shift->id,
                'profile_id' => $who['profile_id'] ?? null, 'folio_id' => $who['folio_id'] ?? null, 'direction' => $direction, 'currency_code' => $currency,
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

        return DB::table('pms_cash_transfers')->insertGetId([
            'property_id' => $propertyId, 'business_date' => $fromOrTarget->business_date, 'kind' => $kind,
            'from_shift_id' => $from?->id, 'to_shift_id' => $kind === 'transfer' ? $toShiftId : ($kind === 'float' ? $fromOrTarget->id : null),
            'currency_code' => $currency, 'amount' => round($amount, 2), 'status' => $immediate ? 'received' : 'requested',
            'requested_by' => $userId, 'requested_at' => now(), 'received_by' => $immediate ? $userId : null, 'received_at' => $immediate ? now() : null,
            'note' => $note, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Alıcı kasiyer devri / avansı teslim alır: tutar onun açık vardiyasına girer. */
    public function receive(int $transferId, object $shift, int $userId): void
    {
        $this->assertOpen($shift);
        DB::transaction(function () use ($transferId, $shift, $userId) {
            $t = DB::table('pms_cash_transfers')->where('id', $transferId)->lockForUpdate()->first();
            if (! $t || $t->status !== 'requested' || (int) $t->to_shift_id !== (int) $shift->id) {
                throw new PostingException(__('pms.cash.err_receive'));
            }
            DB::table('pms_cash_transfers')->where('id', $transferId)->update(['status' => 'received', 'received_by' => $userId, 'received_at' => now(), 'updated_at' => now()]);
        });
    }

    /** Teslim alınmamış devri gönderen iptal eder (para kasasına geri döner). */
    public function cancel(int $transferId, object $shift): void
    {
        DB::transaction(function () use ($transferId, $shift) {
            $t = DB::table('pms_cash_transfers')->where('id', $transferId)->lockForUpdate()->first();
            $own = $t && (int) $t->from_shift_id === (int) $shift->id;
            if (! $own || $t->status !== 'requested' || $shift->status !== 'open') {
                throw new PostingException(__('pms.cash.err_cancel'));
            }
            DB::table('pms_cash_transfers')->where('id', $transferId)->update(['status' => 'cancelled', 'updated_at' => now()]);
        });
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
                ->where(fn ($q) => $q->where('t.from_shift_id', $shift->id)->orWhere('t.to_shift_id', $shift->id))->orderBy('t.id')
                ->get(['t.*', 'fc.number as from_number', 'fc.name as from_name', 'tc.number as to_number', 'tc.name as to_name']),
        ];
    }

    private function assertOpen(object $shift): void
    {
        if ($shift->status !== 'open') {
            throw new PostingException(__('pms.err.shift_closed'));
        }
    }
}
