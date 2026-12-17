<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Rates\Models\TransactionCode;
use App\Support\GlobalSettings;
use Illuminate\Support\Facades\DB;

/**
 * Vergi muafiyeti (SORU-13, Suite8 Tax Exemption).
 *  - Muafiyet bir gelir kodu kümesidir; profile bağlanır, rezervasyon açılırken misafir → firma → acenta sırasıyla ilk muafiyet geçer
 *    ve rezervasyonda değiştirilebilir. Rezervasyonsuz hesapta (FA) hesabın kendi muafiyeti, yoksa ödeyen profilinki geçerlidir.
 *  - Genel ayar "Vergi muafiyeti" (billing.tax_exemption_handling) kapalıyken muafiyet uygulanmaz.
 *  - Muaf koda vergi atılmaz: fiyata dahil kodda brüt aynı kalır (net = brüt), hariç kodda tutar vergisiz kaydedilir.
 *  - Muafiyet yalnız bundan sonraki kayıtlara uygulanır; eski kayıtlar düzeltilip yeniden atılır.
 */
class TaxExemptionService
{
    public static function enabled(int $propertyId): bool
    {
        return (bool) GlobalSettings::value($propertyId, 'billing', 'tax_exemption_handling');
    }

    /** Folyoya atılan kayıtta kullanılacak muafiyet: ayar açık, muafiyet etkin ve kodu kapsıyorsa id, yoksa null. */
    public function applicable(Folio $folio, TransactionCode $code): ?int
    {
        if (! self::enabled((int) $folio->property_id)) {
            return null;
        }
        $id = $this->forFolio($folio);
        if (! $id) {
            return null;
        }
        $covers = DB::table('pms_tax_exemption_codes as c')->join('pms_tax_exemptions as e', 'e.id', '=', 'c.tax_exemption_id')
            ->where('c.tax_exemption_id', $id)->where('c.transaction_code_id', $code->id)->where('e.is_active', true)->exists();

        return $covers ? $id : null;
    }

    public function forFolio(Folio $folio): ?int
    {
        if ($folio->reservation_id) {
            $id = DB::table('pms_reservations')->where('id', $folio->reservation_id)->value('tax_exemption_id');

            return $id ? (int) $id : null;
        }
        if ($folio->tax_exemption_id) {
            return (int) $folio->tax_exemption_id;
        }
        $id = $folio->payee_profile_id ? DB::table('pms_profiles')->where('id', $folio->payee_profile_id)->value('tax_exemption_id') : null;

        return $id ? (int) $id : null;
    }

    /** Rezervasyona geçecek muafiyet: verilen profillerden (misafir, firma, acenta sırasıyla) etkin muafiyeti olan ilki. */
    public function inherited(array $profileIds): ?int
    {
        $ids = array_values(array_filter(array_map('intval', $profileIds)));
        if (! $ids) {
            return null;
        }
        $rows = DB::table('pms_profiles as p')->join('pms_tax_exemptions as e', 'e.id', '=', 'p.tax_exemption_id')->where('e.is_active', true)
            ->whereIn('p.id', $ids)->pluck('p.tax_exemption_id', 'p.id');
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                return (int) $rows[$id];
            }
        }

        return null;
    }

    /** Ekran listesi: etkin muafiyetler (seçili olan pasif olsa da görünür). */
    public static function options(int $propertyId, ?int $current = null)
    {
        return DB::table('pms_tax_exemptions')->where('property_id', $propertyId)
            ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', (int) $current))->orderBy('code')->get(['id', 'code', 'name']);
    }
}
