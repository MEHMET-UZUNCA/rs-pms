<?php

namespace App\Domain\NightAudit\Services;

use Illuminate\Support\Facades\DB;

/**
 * Suite8 defter bakiyeleri (Trial Balance): gece kapanışında misafir, depozito ve cari (A/R) defterinin gün bakiyesi pms_ledger_balances'e
 * yazılır — açılış (bir önceki kayıtlı günün kapanışı; yoksa o güne kadarki bütün hareketler), borç, alacak, kapanış.
 *  - Misafir / depozito: o defterdeki folyo kayıtları (borç = artı tutarlar, alacak = eksi tutarlar).
 *  - Cari: borç = A/R faturaları / borç kayıtları (artılar), alacak = tahsilatlar ve eksi borç kayıtları; kapanış = açılış + borç − alacak.
 * Geçmiş günler `pms:ledger-backfill` ile doldurulur.
 */
class LedgerBalanceService
{
    public const LEDGERS = ['guest', 'deposit', 'ar'];

    /** @return array<string, array{opening: float, debits: float, credits: float, closing: float}> */
    public function record(int $propertyId, string $businessDate): array
    {
        $out = [];
        foreach (self::LEDGERS as $ledger) {
            $row = $this->compute($propertyId, $businessDate, $ledger);
            DB::table('pms_ledger_balances')->updateOrInsert(['property_id' => $propertyId, 'business_date' => $businessDate, 'ledger' => $ledger],
                $row + ['updated_at' => now(), 'created_at' => now()]);
            $out[$ledger] = $row;
        }

        return $out;
    }

    /** @return array{opening: float, debits: float, credits: float, closing: float} */
    public function compute(int $propertyId, string $businessDate, string $ledger): array
    {
        $previous = DB::table('pms_ledger_balances')->where('property_id', $propertyId)->where('ledger', $ledger)->where('business_date', '<', $businessDate)
            ->orderByDesc('business_date')->value('closing');
        if ($ledger === 'ar') {
            $invoices = fn () => DB::table('pms_ar_invoices')->where('property_id', $propertyId);
            $payments = fn () => DB::table('pms_ar_payments')->where('property_id', $propertyId);
            $opening = $previous !== null ? (float) $previous
                : (float) $invoices()->where('business_date', '<', $businessDate)->sum('amount') - (float) $payments()->where('business_date', '<', $businessDate)->sum('amount');
            $debits = (float) $invoices()->where('business_date', $businessDate)->where('amount', '>', 0)->sum('amount')
                - (float) $payments()->where('business_date', $businessDate)->where('amount', '<', 0)->sum('amount');
            $credits = (float) $payments()->where('business_date', $businessDate)->where('amount', '>', 0)->sum('amount')
                - (float) $invoices()->where('business_date', $businessDate)->where('amount', '<', 0)->sum('amount');
        } else {
            $postings = fn () => DB::table('pms_postings')->where('property_id', $propertyId)->where('ledger', $ledger);
            $opening = $previous !== null ? (float) $previous : (float) $postings()->where('business_date', '<', $businessDate)->sum('amount');
            $debits = (float) $postings()->where('business_date', $businessDate)->where('amount', '>', 0)->sum('amount');
            $credits = -(float) $postings()->where('business_date', $businessDate)->where('amount', '<', 0)->sum('amount');
        }

        return ['opening' => round($opening, 2), 'debits' => round($debits, 2), 'credits' => round($credits, 2), 'closing' => round($opening + $debits - $credits, 2)];
    }

    /** Kayıtlı gün bakiyesi (gece kapanışında yazılmış), yoksa null. */
    public function stored(int $propertyId, string $businessDate, string $ledger): ?object
    {
        return DB::table('pms_ledger_balances')->where('property_id', $propertyId)->where('business_date', $businessDate)->where('ledger', $ledger)
            ->first(['opening', 'debits', 'credits', 'closing']);
    }
}
