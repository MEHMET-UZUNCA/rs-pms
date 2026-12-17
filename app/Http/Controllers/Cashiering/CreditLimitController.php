<?php

namespace App\Http\Controllers\Cashiering;

use App\Domain\Cashiering\Services\CreditLimitService;
use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\GlobalSettings;
use Illuminate\View\View;

/** Kasa → Kredi Limiti Aşımları (Suite8 Credit Limit list, SORU-19 / 2): limiti aşan açık hesaplar, en çok aşan üstte. */
class CreditLimitController extends Controller
{
    public function index(CreditLimitService $limits): View
    {
        $p = app(Property::class);

        return view('cashiering.credit-limits', [
            'rows' => $limits->overLimit($p->id), 'currency' => $p->base_currency,
            'default' => (float) GlobalSettings::value($p->id, 'billing', 'default_credit_limit'),
        ]);
    }
}
