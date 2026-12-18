<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\RefundCapException;
use App\Domain\Cashiering\Models\Folio;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * SORU-35, Varsayılan (Suite8): misafir defterine eksi ödeme (iade; depozito 992 değil) o penceredeki o dövizin alacak bakiyesini aşamaz.
 * Alacak = −(penceredeki misafir defteri kayıtlarının o dövizdeki toplamı): otel para biriminde döviz işaretsiz kayıtların tutarı, dövizde
 * o dövizin döviz tutarı. Aşmak için `cashiering.refund_override` hakkı ve neden gerekir (denetim kaydı `refund_cap_override`).
 * Ayar Genel ayarlar → Billing `refund_cap_credit_balance` (varsayılan açık). Depozito iadesi kendi sınırıyla (HATA-120) denetlenir.
 */
class RefundCapService
{
    /** Penceredeki o dövizin alacak bakiyesi (artı = misafirin alacağı). */
    public function credit(Folio $folio, string $currency, string $baseCurrency): float
    {
        $rows = DB::table('pms_postings')->where('folio_id', $folio->id)->where('ledger', 'guest');

        return $currency === $baseCurrency
            ? round(-(float) $rows->where(fn ($q) => $q->whereNull('foreign_currency')->orWhere('foreign_currency', $baseCurrency))->sum('amount'), 2)
            : round(-(float) $rows->where('foreign_currency', $currency)->sum('foreign_amount'), 2);
    }

    /**
     * @param  float  $refund  iade tutarı (artı), o dövizde
     */
    public function assert(Request $request, Folio $folio, string $currency, string $baseCurrency, float $refund): void
    {
        if (! GlobalSettings::value((int) $folio->property_id, 'billing', 'refund_cap_credit_balance')) {
            return;
        }
        $credit = $this->credit($folio, $currency, $baseCurrency);
        if ($refund <= $credit + 0.005) {
            return;
        }
        $money = fn (float $v) => number_format($v, 2, ',', '.');
        if (! $request->boolean('refund_override') || ! Gate::allows('permission', 'cashiering.refund_override')) {
            throw new RefundCapException(__('pms.refund_cap.over', ['amount' => $money($refund), 'credit' => $money(max(0, $credit)), 'currency' => $currency]));
        }
        $reason = trim((string) $request->input('refund_reason'));
        if ($reason === '') {
            throw ValidationException::withMessages(['refund_reason' => __('pms.refund_cap.err_reason')]);
        }
        Audit::record('folio', (int) $folio->id, 'refund_cap_override', ['credit' => $credit], ['refund' => $refund, 'currency' => $currency],
            mb_substr($reason, 0, 200), (int) $folio->property_id);
    }
}
