<?php

namespace App\Support\Defaults;

use Illuminate\Support\Facades\DB;

/**
 * Departman kodlarının arrangement kodu (Fidelio Arrangement Codes) — boş olanlara Fidelio mantığıyla verilir, girilmişe dokunulmaz:
 * konaklama ve pansiyon grupları (10, 11, 12, 15, 16) ACC, diğer gelirler EXT; ödemeler türüne göre CC / CAS / CL / BNK / CHE.
 */
class ArrangementCodes
{
    public const ACCOMMODATION_GROUPS = ['10', '11', '12', '15', '16'];

    public const PAYMENT = ['card' => 'CC', 'cash' => 'CAS', 'foreign_cash' => 'CAS', 'city_ledger' => 'CL', 'bank_transfer' => 'BNK', 'cheque' => 'CHE'];

    public static function infer(int $propertyId): int
    {
        $count = 0;
        $codes = DB::table('pms_transaction_codes as t')->leftJoin('pms_transaction_code_groups as g', 'g.id', '=', 't.group_id')
            ->where('t.property_id', $propertyId)->where(fn ($q) => $q->whereNull('t.arrangement_code')->orWhere('t.arrangement_code', ''))
            ->get(['t.id', 't.type', 't.payment_kind', 'g.code as group_code']);
        foreach ($codes as $c) {
            $arrangement = match ($c->type) {
                'revenue' => in_array((string) $c->group_code, self::ACCOMMODATION_GROUPS, true) ? 'ACC' : 'EXT',
                'payment' => self::PAYMENT[$c->payment_kind] ?? null,
                default => null,
            };
            if ($arrangement) {
                DB::table('pms_transaction_codes')->where('id', $c->id)->update(['arrangement_code' => $arrangement]);
                $count++;
            }
        }

        return $count;
    }
}
