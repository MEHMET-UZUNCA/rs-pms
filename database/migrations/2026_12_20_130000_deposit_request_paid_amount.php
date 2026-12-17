<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-87: kısmi depozito ödemesi isteğin tamamını "ödendi" yapıyordu. İstekte ödenen tutar (paid_amount) tutulur; ödendi = paid_amount ≥ amount.
 * Mevcut veri gerçek ödemelerden (çevrilmemiş "deposit" kayıtları) yeniden hesaplanır (DepositService::recompute ile aynı kural); elle
 * "ödendi" işaretlenmiş (ödeme kaydı olmayan) istek tam ödenmiş kalır. Rezervasyonun deposit_required kalanı da yeniden yazılır.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_deposit_requests', 'paid_amount')) {
            Schema::table('pms_deposit_requests', function (Blueprint $table) {
                $table->decimal('paid_amount', 14, 2)->default(0)->after('amount');
            });
        }
        DB::table('pms_deposit_requests')->where('status', 'paid')->whereNull('paid_posting_id')->update(['paid_amount' => DB::raw('amount')]);

        foreach (DB::table('pms_deposit_requests')->distinct()->pluck('reservation_id') as $resId) {
            $res = DB::table('pms_reservations')->where('id', $resId)->first(['id', 'property_id']);
            if (! $res) {
                continue;
            }
            $base = (string) DB::table('pms_properties')->where('id', $res->property_id)->value('base_currency');
            $payments = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $resId)
                ->where('p.kind', 'deposit')->whereNull('p.reversed_by_id')->whereNull('p.reversal_of_id')->orderBy('p.id')
                ->get(['p.id', 'p.amount', 'p.foreign_currency', 'p.foreign_amount']);
            $pool = [];
            foreach ($payments as $p) {
                $foreign = $p->foreign_currency && $p->foreign_currency !== $base && $p->foreign_amount !== null;
                $cur = $foreign ? $p->foreign_currency : $base;
                $pool[$cur] = ($pool[$cur] ?? 0.0) + ($foreign ? abs((float) $p->foreign_amount) * ((float) $p->amount <= 0 ? 1 : -1) : -(float) $p->amount);
            }
            $last = $payments->last()->id ?? null;
            $rows = DB::table('pms_deposit_requests')->where('reservation_id', $resId)->whereIn('status', ['pending', 'paid'])->orderBy('due_date')->orderBy('id')->get();
            foreach ($rows as $row) {
                if ($row->status === 'paid' && ! $row->paid_posting_id) {
                    continue;
                }
                $amount = round((float) $row->amount, 2);
                $apply = round(max(0.0, min($pool[$row->currency_code] ?? 0.0, $amount)), 2);
                $pool[$row->currency_code] = ($pool[$row->currency_code] ?? 0.0) - $apply;
                DB::table('pms_deposit_requests')->where('id', $row->id)->update([
                    'status' => $apply >= $amount - 0.004 ? 'paid' : 'pending', 'paid_amount' => $apply,
                    'paid_posting_id' => $apply > 0 ? ($row->paid_posting_id ?? $last) : null,
                ]);
            }
            $pending = DB::table('pms_deposit_requests')->where('reservation_id', $resId)->where('status', 'pending')->get(['amount', 'paid_amount', 'due_date']);
            DB::table('pms_reservations')->where('id', $resId)->update([
                'deposit_required' => round($pending->sum(fn ($r) => max(0.0, (float) $r->amount - (float) $r->paid_amount)), 2),
                'deposit_due_date' => $pending->min('due_date'),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pms_deposit_requests', 'paid_amount')) {
            Schema::table('pms_deposit_requests', fn (Blueprint $table) => $table->dropColumn('paid_amount'));
        }
    }
};
