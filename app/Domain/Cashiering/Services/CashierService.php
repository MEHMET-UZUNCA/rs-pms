<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Core\Models\Property;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kasiyer ve vardiya (Fidelio Cashier / Close Cashier).
 *  - Her kullanıcının bir kasiyer kaydı vardır (ilk kayıtta açılır; numara sıradaki).
 *  - Kullanıcı folyoya ilk elle kayıt ya da ödeme attığında vardiyası kendiliğinden açılır; kayıtlar vardiyaya bağlanır.
 *  - Kasa kapanışı: vardiyadaki ödemeler ödeme kodu ve para birimine göre toplanır (sistem tutarı), sayılan tutar girilir, fark yazılır,
 *    vardiya kapanır; sonraki kayıtta yeni vardiya açılır. Döviz bozdurma ve kasa devirleri (CashMovementService) de toplamlara girer.
 */
class CashierService
{
    public function cashier(int $propertyId, User $user): object
    {
        $cashier = DB::table('pms_cashiers')->where('property_id', $propertyId)->where('user_id', $user->id)->first();
        if ($cashier) {
            return $cashier;
        }

        return DB::transaction(function () use ($propertyId, $user) {
            $number = (int) DB::table('pms_cashiers')->where('property_id', $propertyId)->lockForUpdate()->max('number') + 1;
            $id = DB::table('pms_cashiers')->insertGetId([
                'property_id' => $propertyId, 'number' => $number, 'initials' => mb_substr((string) ($user->initials ?? $user->username), 0, 3),
                'name' => $user->name ?: $user->username, 'user_id' => $user->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('pms_cashiers')->where('id', $id)->first();
        });
    }

    /** Kullanıcının açık vardiyası (yoksa null). */
    public function openShift(int $propertyId, User $user): ?object
    {
        $cashier = DB::table('pms_cashiers')->where('property_id', $propertyId)->where('user_id', $user->id)->first();

        return $cashier ? DB::table('pms_cashier_shifts')->where('cashier_id', $cashier->id)->where('status', 'open')->orderByDesc('id')->first() : null;
    }

    /**
     * Açık vardiya; yoksa açılır (iş gününe). HATA-66: kasiyer satırı kilitlenir ve açık vardiya kilit altında yeniden aranır; veritabanında
     * kasiyer başına tek açık vardiya (open_cashier_id tekil) — eşzamanlı ilk iki kayıt aynı vardiyaya düşer.
     */
    public function shiftFor(int $propertyId, User $user): object
    {
        if ($shift = $this->openShift($propertyId, $user)) {
            return $shift;
        }
        $cashier = $this->cashier($propertyId, $user);

        return DB::transaction(function () use ($propertyId, $user, $cashier) {
            DB::table('pms_cashiers')->where('id', $cashier->id)->lockForUpdate()->first();
            $open = fn () => DB::table('pms_cashier_shifts')->where('cashier_id', $cashier->id)->where('status', 'open')->orderByDesc('id')->first();
            if ($shift = $open()) {
                return $shift;
            }
            try {
                $id = DB::table('pms_cashier_shifts')->insertGetId([
                    'property_id' => $propertyId, 'cashier_id' => $cashier->id, 'status' => 'open',
                    'business_date' => Property::query()->findOrFail($propertyId)->current_business_date->toDateString(),
                    'opened_at' => now(), 'opened_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return $open() ?? throw new PostingException(__('pms.err.shift_closed'));
            }

            return DB::table('pms_cashier_shifts')->where('id', $id)->first();
        });
    }

    /**
     * HATA-65: vardiyaya para giren / çıkan her kayıt vardiya satırını kilitler ve kilit altında hâlâ açık olduğunu doğrular; kapanış da
     * aynı satırı kilitler. Böylece kapanış toplamları hesaplanırken kapanan vardiyaya ödeme düşmez. Çağıranın işlemi içinde çağrılmalıdır.
     */
    public static function lockOpen(int $shiftId): object
    {
        $shift = DB::table('pms_cashier_shifts')->where('id', $shiftId)->lockForUpdate()->first();
        if (! $shift || $shift->status !== 'open') {
            throw new PostingException(__('pms.err.shift_closed'));
        }

        return $shift;
    }

    /**
     * Vardiyanın ödeme toplamları: ödeme kodu × para birimi. Sistem tutarı kasaya giren (ödeme pozitif, iade negatif);
     * dövizde döviz tutarı, TL karşılığı ayrıca.
     *
     * @return Collection<int, object{transaction_code_id: int, code: string, name: string, payment_kind: ?string, currency_code: string, system_amount: float, base_amount: float, count: int}>
     */
    public function totals(object $shift): Collection
    {
        $base = Property::query()->findOrFail($shift->property_id)->base_currency;

        $folio = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.cashier_shift_id', $shift->id)->whereIn('t.type', ['payment', 'deposit', 'paid_out'])
            ->groupBy('p.transaction_code_id', 't.code', 't.name', 't.payment_kind', 'p.foreign_currency', 't.type')
            ->selectRaw('p.transaction_code_id, t.code, t.name, t.payment_kind, p.foreign_currency, t.type,
                SUM(-p.amount) AS base_amount, SUM(-COALESCE(p.foreign_amount, p.amount)) AS system_amount, COUNT(*) AS cnt')
            ->get()->map(function ($r) use ($shift, $base) {
                // Paid-out (Suite8): misafire verilen nakit kasadan çıkar — o dövizin nakit satırından düşülür, ayrı sayılacak satır açılmaz
                $cash = $r->type === 'paid_out' ? app(CashMovementService::class)->cashCode((int) $shift->property_id, $base) : null;
                if ($cash) {
                    [$r->transaction_code_id, $r->code, $r->name, $r->payment_kind] = [(int) $cash->id, $cash->code, $cash->name, $cash->payment_kind];
                }

                return $r;
            });
        // Cari hesap (A/R) tahsilatları da kasaya girer; iptal eksi tutarla
        $ar = DB::table('pms_ar_payments as a')->join('pms_transaction_codes as t', 't.id', '=', 'a.transaction_code_id')->where('a.cashier_shift_id', $shift->id)
            ->groupBy('a.transaction_code_id', 't.code', 't.name', 't.payment_kind', 'a.currency_code')
            ->selectRaw('a.transaction_code_id, t.code, t.name, t.payment_kind, a.currency_code AS foreign_currency, SUM(a.amount) AS base_amount, SUM(a.amount) AS system_amount, COUNT(*) AS cnt')
            ->get()->map(function ($r) use ($base) {
                $r->foreign_currency = $r->foreign_currency === $base ? null : $r->foreign_currency;

                return $r;
            });

        // Döviz bozdurma ve kasa devirleri (folyoya yazılmaz, kasayı değiştirir)
        $cash = app(CashMovementService::class)->shiftRows($shift);

        return $folio->concat($ar)->concat($cash)->groupBy(fn ($r) => $r->transaction_code_id.'|'.($r->foreign_currency ?: $base))
            ->map(fn ($g) => (object) ['transaction_code_id' => (int) $g[0]->transaction_code_id, 'code' => $g[0]->code, 'name' => $g[0]->name, 'payment_kind' => $g[0]->payment_kind,
                'currency_code' => $g[0]->foreign_currency ?: $base, 'system_amount' => round((float) $g->sum('system_amount'), 2), 'base_amount' => round((float) $g->sum('base_amount'), 2),
                'count' => (int) $g->sum('cnt')])
            ->sortBy(fn ($r) => sprintf('%010d', (int) $r->code))->values();
    }

    /** Vardiyadaki harcama kayıtları toplamı (departman koduna göre). */
    public function charges(object $shift): Collection
    {
        return DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.cashier_shift_id', $shift->id)->whereNotIn('t.type', ['payment', 'deposit'])   // paid-out da listelenir (nakit satırından düşer)
            ->groupBy('t.code', 't.name')->orderByRaw('CAST(t.code AS UNSIGNED)')
            ->selectRaw('t.code, t.name, SUM(p.amount) AS amount, COUNT(*) AS cnt')->get();
    }

    /**
     * Kasa kapanışı. $counted: "kodId|döviz" => sayılan tutar (boşsa sistem tutarı kabul edilir).
     *
     * @param  array<string, float|string|null>  $counted
     */
    public function close(object $shift, array $counted, ?string $notes, int $userId): void
    {
        DB::transaction(function () use ($shift, $counted, $notes, $userId) {
            // HATA-65: kilit altında yeniden okunur; ödeme işlemleri kapanış bitene kadar bekler, sonra kapalı vardiyayı görüp reddedilir
            $shift = self::lockOpen((int) $shift->id);
            // Teslim alınmamış devir varken vardiya kapanmaz: para hiçbir kasada görünmezdi (HATA-22)
            $pending = app(CashMovementService::class)->pendingFor($shift)->count();
            if ($pending) {
                throw new PostingException(__('pms.cash.err_pending_close', ['count' => $pending]));
            }
            foreach ($this->totals($shift) as $t) {
                $raw = $counted[$t->transaction_code_id.'|'.$t->currency_code] ?? null;
                $value = $raw === null || $raw === '' ? $t->system_amount : round((float) str_replace(',', '.', (string) $raw), 2);
                DB::table('pms_cashier_shift_totals')->updateOrInsert(
                    ['shift_id' => $shift->id, 'transaction_code_id' => $t->transaction_code_id, 'currency_code' => $t->currency_code],
                    ['system_amount' => $t->system_amount, 'counted_amount' => $value, 'difference' => round($value - $t->system_amount, 2)]);
            }
            DB::table('pms_cashier_shifts')->where('id', $shift->id)->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $userId,
                'notes' => $notes, 'updated_at' => now()]);
        });
    }
}
