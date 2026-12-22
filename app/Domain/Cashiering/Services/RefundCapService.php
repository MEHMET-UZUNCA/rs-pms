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
 * SORU-35, Varsayılan (Suite8): misafir defterine eksi ödeme (iade; depozito 992 değil) iade edilebilecek tutarı aşamaz. HATA-137 (Suite8):
 * iade pencereyi hiçbir zaman sıfırın altına (misafir borçlu) götürmez. İade edilebilecek tutar = en küçüğü:
 *  - pencerenin toplam alacağı (bütün dövizler, otel para biriminde), iadenin kuruyla iade dövizine çevrilmiş;
 *  - alınan tutar (ödeme + misafir defterine aktarılan depozito, önceki iadeler düşülmüş): döviz iadesinde yalnız o dövizde alınan döviz
 *    tutarı (alınmayan döviz verilemez); otel para biriminde iadede bütün ödemelerin otel para birimindeki karşılığı.
 * Aşmak için `cashiering.refund_override` hakkı ve neden gerekir (denetim kaydı `refund_cap_override`). Ayar Genel ayarlar → Billing
 * `refund_cap_credit_balance` (varsayılan açık). Depozito iadesi kendi sınırıyla (HATA-120) denetlenir.
 */
class RefundCapService
{
    /** İade dövizinde iade edilebilecek tutar (en az 0). $rate: iade dövizinin otel para birimi karşılığı (otel para biriminde 1). */
    public function credit(Folio $folio, string $currency, string $baseCurrency, float $rate = 1.0): float
    {
        $rows = fn () => DB::table('pms_postings')->where('folio_id', $folio->id)->where('ledger', 'guest');
        $overall = -(float) $rows()->sum('amount');   // otel para biriminde pencere alacağı
        $received = fn () => $rows()->whereIn('kind', ['payment', 'deposit_transfer'])->whereNull('reversed_by_id');   // çevrilen / aktarılıp giden ödeme alınmış sayılmaz
        if ($currency === $baseCurrency) {
            return round(max(0.0, min($overall, -(float) $received()->sum('amount'))), 2);
        }
        $overallInCurrency = $rate > 0 ? floor($overall / $rate * 100 + 1e-6) / 100 : 0.0;   // aşağı yuvarlanır: çevrilen iade alacağı aşmaz

        return round(max(0.0, min($overallInCurrency, -(float) $received()->where('foreign_currency', $currency)->sum('foreign_amount'))), 2);
    }

    /**
     * @param  float  $refund  iade tutarı (artı), o dövizde
     */
    public function assert(Request $request, Folio $folio, string $currency, string $baseCurrency, float $refund, float $rate = 1.0): void
    {
        if (! GlobalSettings::value((int) $folio->property_id, 'billing', 'refund_cap_credit_balance')) {
            return;
        }
        $credit = $this->credit($folio, $currency, $baseCurrency, $rate);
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
