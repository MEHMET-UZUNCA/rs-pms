<?php

namespace App\Http\Controllers;

use App\Domain\Core\Models\Property;
use App\Domain\FrontOffice\Services\DashboardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Ana sayfa: ön büro kontrol paneli (rezervasyon ya da kat hizmetleri yetkisi olana); diğerlerine kullanabildiği ekranlar.
 * Yalnız kat hizmetleri yetkisi olanlar (kat şefi / görevlisi, rezervasyon yetkisi yok) doğrudan tablet ekranına gider.
 */
class HomeController extends Controller
{
    public function __invoke(DashboardService $dashboard): View|RedirectResponse
    {
        if (Gate::allows('permission', 'housekeeping.view') && ! Gate::allows('permission', 'reservations.view')) {
            return redirect()->route('housekeeping.mobile');
        }
        $show = Gate::allows('permission', 'reservations.view') || Gate::allows('permission', 'housekeeping.view');

        $p = app(Property::class);
        $logbook = Gate::allows('permission', 'front_office.logbook')
            ? FrontOffice\LogbookController::unreadImportant($p->id, (int) auth()->id(), $p->current_business_date->toDateString()) : 0;

        return view('home', ['dash' => $show ? $dashboard->compute($p->id) : null, 'logbookUnread' => $logbook]);
    }
}
