<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\RegistrationCardService;
use App\Http\Controllers\Controller;
use App\Support\GlobalSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Bilgi faturası / proforma (Suite8 Information Invoice, SORU-19/9): konaklamanın tahmini dökümü, mali belge değil. Genel ayar
 * "Proforma fatura" kapalıysa sayfa yoktur. Her basım pms_documents'a yazılır (type = information_folio, channel = print).
 */
class ProformaController extends Controller
{
    public function __construct(private readonly ProformaService $proforma) {}

    public function show(Request $request, Reservation $reservation): View
    {
        $p = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $p->id, 404);
        abort_unless((bool) GlobalSettings::value($p->id, 'billing', 'proforma_invoice'), 404);
        $reservation->loadMissing(['profile', 'room', 'roomType', 'rateCode']);
        $lang = in_array($l = (string) $request->query('lang'), array_keys(config('app.locales')), true) ? $l : ($reservation->profile?->language_code ?: app()->getLocale());
        $cards = app(RegistrationCardService::class);
        $folio = Folio::query()->where('reservation_id', $reservation->id)->orderBy('window')->first();
        DB::table('pms_documents')->insert(['property_id' => $p->id, 'documentable_type' => 'reservation', 'documentable_id' => $reservation->id,
            'type' => ProformaService::TYPE, 'channel' => 'print', 'created_by' => $request->user()?->id, 'created_at' => now()]);

        return view('reservations.proforma', $this->proforma->build($reservation) + [
            'r' => $reservation, 'lang' => $lang, 'currency' => $p->base_currency,
            'billTo' => $folio ? app(InvoiceService::class)->defaultBillTo($folio)
                : ['name' => (string) $reservation->profile?->display_name, 'address' => null],
            'body' => $cards->render($cards->template((int) $p->id, $lang, ProformaService::TYPE), $cards->vars($reservation)),
            'back' => route('reservations.edit', $reservation),
        ]);
    }
}
