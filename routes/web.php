<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Cashiering\ArController;
use App\Http\Controllers\Cashiering\BillingController;
use App\Http\Controllers\Cashiering\CashierController;
use App\Http\Controllers\Cashiering\CashMovementController;
use App\Http\Controllers\Cashiering\FinancialAccountController;
use App\Http\Controllers\Cashiering\InvoiceController;
use App\Http\Controllers\Cashiering\QuickPostingController;
use App\Http\Controllers\FrontOffice\GuestRequestController;
use App\Http\Controllers\FrontOffice\HouseStatusController;
use App\Http\Controllers\FrontOffice\LogbookController;
use App\Http\Controllers\FrontOffice\LostFoundController;
use App\Http\Controllers\FrontOffice\LuggageController;
use App\Http\Controllers\FrontOffice\QueueController;
use App\Http\Controllers\FrontOffice\RoomMoveController;
use App\Http\Controllers\FrontOffice\RoomRackController;
use App\Http\Controllers\FrontOffice\WakeUpController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Housekeeping\HousekeepingController;
use App\Http\Controllers\Housekeeping\RoomsManagementController;
use App\Http\Controllers\Miscellaneous\NightAuditController;
use App\Http\Controllers\Miscellaneous\ReconciliationController;
use App\Http\Controllers\Profiles\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\Reservations\AvailabilityController;
use App\Http\Controllers\Reservations\BlockController;
use App\Http\Controllers\Reservations\ConfirmationLetterController;
use App\Http\Controllers\Reservations\DepositController;
use App\Http\Controllers\Reservations\FixedChargeController;
use App\Http\Controllers\Reservations\MealPlanController;
use App\Http\Controllers\Reservations\NavigatorController;
use App\Http\Controllers\Reservations\OverbookingController;
use App\Http\Controllers\Reservations\QuickReservationController;
use App\Http\Controllers\Reservations\RateQueryController;
use App\Http\Controllers\Reservations\ReservationCardController;
use App\Http\Controllers\Reservations\ReservationItemController;
use App\Http\Controllers\Reservations\ShareNewReservationController;
use App\Http\Controllers\Reservations\TurnawayController;
use App\Http\Controllers\Reservations\WaitlistController;
use App\Http\Controllers\Setup\AuditLogController;
use App\Http\Controllers\Setup\CatalogController;
use App\Http\Controllers\Setup\CodeTableController;
use App\Http\Controllers\Setup\ExchangeRateController;
use App\Http\Controllers\Setup\FidelioSyncController;
use App\Http\Controllers\Setup\GlobalSettingsController;
use App\Http\Controllers\Setup\ItemController;
use App\Http\Controllers\Setup\LoginScreenController;
use App\Http\Controllers\Setup\MigrationCenterController;
use App\Http\Controllers\Setup\OutletController;
use App\Http\Controllers\Setup\PackageController;
use App\Http\Controllers\Setup\PbxController;
use App\Http\Controllers\Setup\RateCodeController;
use App\Http\Controllers\Setup\ReservationOptionsController;
use App\Http\Controllers\Setup\RoleController;
use App\Http\Controllers\Setup\RoomController;
use App\Http\Controllers\Setup\RoomTypeController;
use App\Http\Controllers\Setup\ScheduledTaskController;
use App\Http\Controllers\Setup\ServicesController;
use App\Http\Controllers\Setup\SimphonyController;
use App\Http\Controllers\Setup\TransactionCodeController;
use App\Http\Controllers\Setup\UserController;
use Illuminate\Support\Facades\Route;

// Dil seçimi (girişten önce de çalışır; girişli kullanıcıda kalıcı olarak kaydedilir)
Route::get('/login/background', [LoginScreenController::class, 'image'])->name('login.background');   // oturumsuz: giriş ekranı görseli
Route::get('/login/logo', [LoginScreenController::class, 'logo'])->name('login.logo');   // oturumsuz: otelin yüklediği logo

Route::post('/locale/{locale}', function (string $locale) {
    abort_unless(array_key_exists($locale, config('app.locales')), 404);
    session(['locale' => $locale]);
    auth()->user()?->update(['locale' => $locale]);

    return back();
})->name('locale');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:20,1');
});

Route::get('/session', [LoginController::class, 'state'])->middleware('throttle:60,1')->name('session.state');   // oturum bekçisi (QA bh)

// Güvenlik G-7: tarayıcının CSP ihlal bildirimi (Report-Only) — oturumsuz, CSRF'siz, IP başına sınırlı; yalnız loga yazar.
Route::post('/csp-report', \App\Http\Controllers\CspReportController::class)->name('csp-report')
    ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)->middleware('throttle:30,1');   // HATA-134: Laravel 13 web grubundaki sınıf

Route::middleware(['auth', 'property'])->group(function () {
    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
    Route::get('/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/password', [PasswordController::class, 'update'])->middleware('throttle:10,1')->name('password.update');
    Route::get('/', HomeController::class)->name('home');

    // Çeşitli → Gece Kapanışı (Night Audit)
    Route::middleware('permission:night_audit.view')->prefix('night-audit')->name('night-audit.')->group(function () {
        Route::get('/', [NightAuditController::class, 'index'])->name('index');
        Route::post('/', [NightAuditController::class, 'run'])->middleware('permission:night_audit.run')->name('run');
        Route::put('/answers', [NightAuditController::class, 'answers'])->middleware('permission:night_audit.override')->name('answers');
    });

    // EKSIK-73: ikram teslim listesi (kat hizmetleri / F&B)
    Route::middleware('permission:reservations.amenity_deliver')->prefix('amenities')->name('amenities.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Housekeeping\AmenityDeliveryController::class, 'index'])->name('index');
        Route::post('/{id}', [\App\Http\Controllers\Housekeeping\AmenityDeliveryController::class, 'update'])->whereNumber('id')->name('update');
    });

    // Kat Hizmetleri (Housekeeping)
    Route::middleware('permission:housekeeping.view')->prefix('housekeeping')->name('housekeeping.')->group(function () {
        Route::get('/', [HousekeepingController::class, 'index'])->name('index');
        Route::get('/mobile', [HousekeepingController::class, 'mobile'])->name('mobile');
        Route::get('/print', [HousekeepingController::class, 'print'])->name('print');   // Suite8 4415 HSK Rooms per Search
        Route::post('/status', [HousekeepingController::class, 'status'])->middleware('permission:housekeeping.status')->name('status');
        Route::post('/outages', [HousekeepingController::class, 'outage'])->middleware('permission:housekeeping.outage')->name('outage');
        Route::post('/outages/{outage}/release', [HousekeepingController::class, 'release'])->whereNumber('outage')->middleware('permission:housekeeping.outage')->name('release');
        // B5: Inspected kontrol listesi
        Route::get('/inspect/{room}', [\App\Http\Controllers\Housekeeping\InspectionController::class, 'show'])->middleware(['permission:housekeeping.status', 'permission:housekeeping.inspect'])->name('inspect');
        Route::post('/inspect/{room}', [\App\Http\Controllers\Housekeeping\InspectionController::class, 'store'])->middleware(['permission:housekeeping.status', 'permission:housekeeping.inspect'])->name('inspect.store');
        // Turndown (akşam yatak hazırlığı; housekeeping.turndown_enabled)
        Route::get('/turndown', [\App\Http\Controllers\Housekeeping\TurndownController::class, 'index'])->name('turndown');
        Route::post('/turndown/{reservation}', [\App\Http\Controllers\Housekeeping\TurndownController::class, 'mark'])->whereNumber('reservation')->middleware('permission:housekeeping.status')->name('turndown.mark');
    });

    Route::get('/quick-reservation', [QuickReservationController::class, 'index'])->middleware('permission:reservations.view')->name('reservations.quick');
    Route::get('/rate-query', [RateQueryController::class, 'index'])->middleware('permission:reservations.view')->name('reservations.rate-query');
    // Ön Büro → Oda Planı (Room Rack)
    Route::get('/room-rack', [RoomRackController::class, 'index'])->middleware('permission:reservations.view')->name('front-office.room-rack');
    // Front Desk → Guest Requests (istek / şikâyet)
    Route::middleware('permission:front_office.requests')->prefix('requests')->name('requests.')->group(function () {
        Route::get('/', [GuestRequestController::class, 'index'])->name('index');
        Route::post('/', [GuestRequestController::class, 'store'])->name('store');
        Route::get('/{trace}', [GuestRequestController::class, 'show'])->whereNumber('trace')->name('show');
        Route::post('/{trace}/status', [GuestRequestController::class, 'status'])->whereNumber('trace')->name('status');
        Route::post('/{trace}/notes', [GuestRequestController::class, 'note'])->whereNumber('trace')->name('note');
    });
    Route::get('/wake-up', [WakeUpController::class, 'index'])->middleware('permission:reservations.view')->name('wake-up.index');
    Route::post('/wake-up', [WakeUpController::class, 'store'])->middleware('permission:front_office.requests')->name('wake-up.store');
    Route::post('/wake-up/{id}/cancel', [WakeUpController::class, 'cancel'])->whereNumber('id')->middleware('permission:front_office.requests')->name('wake-up.cancel');

    // Front Desk → Logbook, Luggage · Reservation → Turnaways
    Route::middleware('permission:front_office.logbook')->prefix('logbook')->name('logbook.')->group(function () {
        Route::get('/', [LogbookController::class, 'index'])->name('index');
        Route::post('/', [LogbookController::class, 'store'])->name('store');
        Route::post('/read', [LogbookController::class, 'read'])->name('read-all');
        Route::post('/{id}/read', [LogbookController::class, 'read'])->whereNumber('id')->name('read');
        Route::delete('/{id}', [LogbookController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    Route::middleware('permission:front_office.luggage')->prefix('luggage')->name('luggage.')->group(function () {
        Route::get('/', [LuggageController::class, 'index'])->name('index');
        Route::post('/', [LuggageController::class, 'store'])->name('store');
        Route::post('/{id}/release', [LuggageController::class, 'release'])->whereNumber('id')->name('release');
    });
    // Reservation → Waitlist (Suite8): öncelik, neden, müsaitlik; kesinleştirme reservations.confirm-waitlist
    Route::get('/waitlist', [WaitlistController::class, 'index'])->middleware('permission:reservations.view')->name('waitlist.index');
    Route::put('/waitlist/{reservation}', [WaitlistController::class, 'update'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('waitlist.update');
    Route::get('/turnaway', [TurnawayController::class, 'index'])->middleware('permission:reservations.view')->name('turnaways.index');
    Route::post('/turnaway', [TurnawayController::class, 'store'])->middleware('permission:reservations.edit')->name('turnaways.store');
    Route::delete('/turnaway/{id}', [TurnawayController::class, 'destroy'])->whereNumber('id')->middleware('permission:reservations.edit')->name('turnaways.destroy');
    Route::get('/room-moves', [RoomMoveController::class, 'index'])->middleware('permission:reservations.view')->name('room-moves.index');
    Route::post('/room-moves/{move}/reason', [RoomMoveController::class, 'reason'])->whereNumber('move')->middleware('permission:reservations.edit')->name('room-moves.reason');
    Route::post('/room-rack/{reservation}/move', [RoomRackController::class, 'move'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('front-office.room-rack.move');

    // Rezervasyon Navigatörü
    Route::middleware('permission:reservations.view')->prefix('reservations')->name('reservations.')->group(function () {
        Route::get('/', [NavigatorController::class, 'index'])->name('navigator');
        Route::get('/{reservation}/fidelio/folio', [\App\Http\Controllers\LegacyRecordController::class, 'reservationFolio'])->whereNumber('reservation')
            ->middleware('permission:cashiering.billing')->name('fidelio-folio');   // folyo arşivi, salt okunur (SORU-45)
        Route::middleware('permission:reservations.edit')->group(function () {
            Route::get('/new', [ReservationCardController::class, 'create'])->name('create');
            Route::post('/', [ReservationCardController::class, 'store'])->name('store');
            Route::get('/profiles', [ReservationCardController::class, 'profiles'])->name('profiles');
            Route::get('/negotiated-rates', [ReservationCardController::class, 'negotiated'])->name('negotiated');
            Route::get('/{reservation}', [ReservationCardController::class, 'edit'])->whereNumber('reservation')->name('edit');
            Route::get('/{reservation}/fidelio', [\App\Http\Controllers\LegacyRecordController::class, 'reservation'])->whereNumber('reservation')->name('fidelio');   // kartın yetkisi
            Route::put('/{reservation}', [ReservationCardController::class, 'update'])->whereNumber('reservation')->name('update');
            Route::post('/{reservation}/share', [ReservationCardController::class, 'share'])->whereNumber('reservation')->name('share');
            Route::get('/{reservation}/share-new', [ShareNewReservationController::class, 'create'])->whereNumber('reservation')->name('share-new');
            Route::post('/{reservation}/share-new', [ShareNewReservationController::class, 'store'])->whereNumber('reservation')->name('share-new.store');
            Route::post('/{reservation}/share-price', [ReservationCardController::class, 'sharePrices'])->whereNumber('reservation')->name('share-price');
            Route::post('/{reservation}/share-role', [ReservationCardController::class, 'shareRole'])->whereNumber('reservation')->name('share-role');
            Route::delete('/{reservation}/share', [ReservationCardController::class, 'unshare'])->whereNumber('reservation')->name('unshare');
            Route::post('/{reservation}/block', [ReservationCardController::class, 'attachBlock'])->whereNumber('reservation')->name('block.attach');
            Route::delete('/{reservation}/block', [ReservationCardController::class, 'detachBlock'])->whereNumber('reservation')->name('block.detach');
            Route::post('/{reservation}/routing', [ReservationCardController::class, 'addRouting'])->whereNumber('reservation')->name('routing.store');
            Route::delete('/{reservation}/routing/{rule}', [ReservationCardController::class, 'removeRouting'])->whereNumber(['reservation', 'rule'])->name('routing.destroy');
        });
        Route::get('/{reservation}/summary', [NavigatorController::class, 'summary'])->name('summary');
        Route::get('/{reservation}/confirmation-letter', [ConfirmationLetterController::class, 'show'])->name('letter');
        Route::post('/{reservation}/confirmation-letter', [ConfirmationLetterController::class, 'send'])->middleware('permission:reservations.edit')->name('letter-send');
        Route::get('/account/{folio}/summary', [NavigatorController::class, 'folioSummary'])->name('folio-summary');
        Route::post('/preferences', [NavigatorController::class, 'preferences'])->name('preferences');
        Route::post('/{reservation}/reinstate', [NavigatorController::class, 'reinstate'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reinstate');
        Route::post('/{reservation}/confirm-waitlist', [NavigatorController::class, 'confirmWaitlist'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('confirm-waitlist');   // HATA-123
        Route::get('/{reservation}/undo-check-in', [NavigatorController::class, 'undoCheckInForm'])->whereNumber('reservation')->middleware('permission:reservations.checkin')->name('undo-check-in-form');
        Route::post('/{reservation}/undo-check-in', [NavigatorController::class, 'undoCheckIn'])->whereNumber('reservation')->middleware('permission:reservations.checkin')->name('undo-check-in');
        Route::post('/{reservation}/undo-check-out', [NavigatorController::class, 'undoCheckOut'])->whereNumber('reservation')->middleware('permission:front_office.undo_checkout')->name('undo-check-out');
        Route::post('/{reservation}/cancel', [NavigatorController::class, 'cancel'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('cancel');
        Route::post('/{reservation}/check-in', [NavigatorController::class, 'checkIn'])->middleware('permission:reservations.checkin')->name('check-in');
        Route::get('/{reservation}/check-in-rooms', [NavigatorController::class, 'checkInRooms'])->whereNumber('reservation')->middleware('permission:reservations.checkin')->name('check-in-rooms');
    });

    // Ayarlar → Kasa → Outlet'ler
    Route::middleware('permission:setup.outlets')->prefix('settings/outlets')->name('setup.outlets.')->group(function () {
        Route::get('/', [OutletController::class, 'index'])->name('index');
        Route::get('/new', [OutletController::class, 'create'])->name('create');
        Route::post('/', [OutletController::class, 'store'])->name('store');
        Route::get('/{outlet}/edit', [OutletController::class, 'edit'])->name('edit');
        Route::get('/{outlet}/copy', [OutletController::class, 'copy'])->name('copy');
        Route::put('/{outlet}', [OutletController::class, 'update'])->name('update');
        Route::delete('/{outlet}', [OutletController::class, 'destroy'])->name('destroy');
        Route::post('/{outlet}/move/{direction}', [OutletController::class, 'move'])->whereIn('direction', ['up', 'down'])->name('move');
    });

    // Quick Keys → All Shortcuts
    Route::view('/shortcuts', 'shortcuts')->name('shortcuts');

    // Rooms Management → Out of Order, Room History
    Route::get('/out-of-order-rooms', [RoomsManagementController::class, 'outOfOrder'])->middleware('permission:housekeeping.view')->name('rooms.out-of-order');
    Route::get('/room-history', [RoomsManagementController::class, 'history'])->name('rooms.history');

    // Rooms Management → House Status (Ctrl+H)
    Route::get('/house-status', HouseStatusController::class)->name('front-office.house-status');

    // Parti 7 (odalar): oda servis işaretleri MUR / DND, Discrepant Rooms (EKSIK-20)
    Route::post('/housekeeping/service-flags', [\App\Http\Controllers\Housekeeping\RoomServiceFlagController::class, 'update'])
        ->middleware(['permission:housekeeping.view', 'permission:housekeeping.service_flags'])->name('housekeeping.service-flags');
    Route::get('/room-discrepancies', [\App\Http\Controllers\Housekeeping\RoomDiscrepancyController::class, 'index'])->name('rooms.discrepancies');
    Route::post('/room-discrepancies/hk-status', [\App\Http\Controllers\Housekeeping\RoomDiscrepancyController::class, 'report'])
        ->middleware('permission:housekeeping.hk_occupancy')->name('rooms.discrepancies.report');
    Route::post('/room-discrepancies/note', [\App\Http\Controllers\Housekeeping\RoomDiscrepancyController::class, 'note'])->name('rooms.discrepancies.note');

    // Customer Relation → Profiles (Profil Navigatörü)
    Route::middleware('permission:profiles.view')->prefix('profiles')->name('profiles.')->group(function () {
        Route::get('/', [ProfileController::class, 'index'])->name('index');
        Route::get('/{profile}/summary', [ProfileController::class, 'summary'])->whereNumber('profile')->name('summary');
        Route::get('/{profile}/fidelio/stays/{legacy}/folio', [\App\Http\Controllers\LegacyRecordController::class, 'stayFolio'])->whereNumber('profile')
            ->where('legacy', '[0-9]{1,18}')->middleware('permission:cashiering.billing')->name('fidelio-stay-folio');   // folyo arşivi, salt okunur (SORU-44)
        Route::middleware('permission:profiles.edit')->group(function () {
            Route::get('/new', [ProfileController::class, 'choose'])->name('choose');
            Route::get('/new/{type}', [ProfileController::class, 'create'])->name('create');
            Route::post('/new/{type}', [ProfileController::class, 'store'])->name('store');
            Route::get('/{profile}/edit', [ProfileController::class, 'edit'])->whereNumber('profile')->name('edit');
            Route::get('/{profile}/fidelio', [\App\Http\Controllers\LegacyRecordController::class, 'profile'])->whereNumber('profile')->name('fidelio');   // kartın yetkisi
            Route::get('/{profile}/fidelio/stays/{legacy}', [\App\Http\Controllers\LegacyRecordController::class, 'stay'])->whereNumber('profile')
                ->where('legacy', '[A-Za-z0-9_-]{1,50}')->name('fidelio-stay');   // geçmiş konaklama satırı, kartın yetkisi
            Route::put('/{profile}', [ProfileController::class, 'update'])->whereNumber('profile')->name('update');
            Route::get('/{profile}/merge', [ProfileController::class, 'mergeForm'])->whereNumber('profile')->middleware('permission:profiles.merge')->name('merge-form');   // SORU-48
            Route::post('/{profile}/merge', [ProfileController::class, 'merge'])->whereNumber('profile')->middleware('permission:profiles.merge')->name('merge');
            // Profil ekleri (Suite8 Preferences, Links, Membership, Negotiated Rates, Marketing)
            Route::get('/search', [\App\Http\Controllers\Profiles\ProfileExtrasController::class, 'lookup'])->name('lookup');
            Route::post('/{profile}/extras/{kind}', [\App\Http\Controllers\Profiles\ProfileExtrasController::class, 'store'])->whereNumber('profile')
                ->whereIn('kind', \App\Http\Controllers\Profiles\ProfileExtrasController::KINDS)->name('extras.store');
            Route::post('/{profile}/extras/{kind}/{id}/delete', [\App\Http\Controllers\Profiles\ProfileExtrasController::class, 'destroy'])->whereNumber(['profile', 'id'])
                ->whereIn('kind', \App\Http\Controllers\Profiles\ProfileExtrasController::KINDS)->name('extras.destroy');
        });
    });

    // Multiboard: pansiyon değişikliği ve öğün sayıları
    Route::get('/overbooking', [OverbookingController::class, 'index'])->middleware('permission:reservations.view')->name('overbooking.index');
    Route::post('/overbooking', [OverbookingController::class, 'save'])->middleware('permission:reservations.overbooking')->name('overbooking.save');
    Route::get('/availability', [AvailabilityController::class, 'index'])->middleware('permission:reservations.view')->name('availability.index');
    Route::post('/availability/rebuild', [AvailabilityController::class, 'rebuild'])->middleware('permission:reservations.view')->name('availability.rebuild');

    // Reservation → Block / Group Reservation
    Route::middleware('permission:reservations.view')->prefix('blocks')->name('blocks.')->group(function () {
        Route::get('/', [BlockController::class, 'index'])->name('index');
        Route::get('/{block}', [BlockController::class, 'show'])->whereNumber('block')->name('show');
        Route::middleware('permission:reservations.edit')->group(function () {
            Route::get('/new', [BlockController::class, 'create'])->name('create');
            Route::post('/', [BlockController::class, 'store'])->name('store');
            Route::get('/{block}/edit', [BlockController::class, 'edit'])->whereNumber('block')->name('edit');
            Route::put('/{block}', [BlockController::class, 'update'])->whereNumber('block')->name('update');
            Route::post('/{block}/reservations', [BlockController::class, 'pickUp'])->whereNumber('block')->name('pick-up');
            Route::post('/{block}/bulk', [BlockController::class, 'bulk'])->whereNumber('block')->name('bulk');
            Route::post('/{block}/fidelio-group', [BlockController::class, 'attachGroup'])->whereNumber('block')->name('attach-group');
            Route::put('/{block}/inventory', [BlockController::class, 'inventory'])->whereNumber('block')->name('inventory');
        });
    });

    // Rezervasyon seçenekleri (Alt+O): uyari | not | ozel | ikram | transfer | provizyon | guvence
    Route::post('/reservations/{reservation}/options/{kind}', [\App\Http\Controllers\Reservations\ReservationOptionsController::class, 'store'])->whereNumber('reservation')
        ->whereIn('kind', ['alert', 'note', 'special', 'amenity', 'transport', 'authorization', 'deposit'])->middleware('permission:reservations.edit')->name('reservations.options.store');
    Route::post('/reservations/{reservation}/options/{kind}/{id}', [\App\Http\Controllers\Reservations\ReservationOptionsController::class, 'update'])->whereNumber(['reservation', 'id'])
        ->whereIn('kind', ['alert', 'note', 'special', 'amenity', 'transport', 'authorization', 'deposit'])->middleware('permission:reservations.edit')->name('reservations.options.update');
    Route::post('/reservations/{reservation}/deposits', [DepositController::class, 'store'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.deposits.store');
    Route::post('/reservations/{reservation}/deposits/{deposit}', [DepositController::class, 'status'])->whereNumber(['reservation', 'deposit'])->middleware('permission:reservations.edit')->name('reservations.deposits.status');
    Route::post('/reservations/{reservation}/guests', [\App\Http\Controllers\Reservations\ReservationGuestController::class, 'store'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.guests.store');
    Route::delete('/reservations/{reservation}/guests/{guest}', [\App\Http\Controllers\Reservations\ReservationGuestController::class, 'destroy'])->whereNumber(['reservation', 'guest'])->middleware('permission:reservations.edit')->name('reservations.guests.destroy');
    Route::post('/reservations/{reservation}/items', [ReservationItemController::class, 'store'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.items.store');
    Route::delete('/reservations/{reservation}/items/{item}', [ReservationItemController::class, 'destroy'])->whereNumber(['reservation', 'item'])->middleware('permission:reservations.edit')->name('reservations.items.destroy');
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');   // yetki rapor grubuna göre denetçide
    // Favori raporlar (docs/10 §10.7): yetki raporun grubuna göre denetçide
    Route::post('/reports/saved', [\App\Http\Controllers\SavedReportController::class, 'store'])->name('reports.saved.store');
    Route::get('/reports/saved/{id}', [\App\Http\Controllers\SavedReportController::class, 'run'])->whereNumber('id')->name('reports.saved.run');
    Route::delete('/reports/saved/{id}', [\App\Http\Controllers\SavedReportController::class, 'destroy'])->whereNumber('id')->name('reports.saved.destroy');
    // Bütçe ve manuel istatistikler (docs/10 §10.5–10.6)
    Route::middleware('permission:statistics.budget')->prefix('statistics/budget')->name('statistics.budget')->group(function () {
        Route::get('/', [\App\Http\Controllers\Miscellaneous\BudgetController::class, 'index'])->name('');
        Route::post('/month', [\App\Http\Controllers\Miscellaneous\BudgetController::class, 'month'])->name('.month');
        Route::post('/days', [\App\Http\Controllers\Miscellaneous\BudgetController::class, 'days'])->name('.days');
    });
    Route::middleware('permission:statistics.manual')->prefix('statistics/manual')->name('statistics.manual')->group(function () {
        Route::get('/', [\App\Http\Controllers\Miscellaneous\ManualStatisticsController::class, 'index'])->name('');
        Route::post('/', [\App\Http\Controllers\Miscellaneous\ManualStatisticsController::class, 'store'])->name('.store');
    });
    Route::get('/settings/audit-log', [AuditLogController::class, 'index'])->middleware('permission:setup.audit')->name('setup.audit');
    Route::middleware('permission:setup.migration')->prefix('settings/fidelio-import')->name('setup.fidelio-sync')->group(function () {
        Route::get('/', [FidelioSyncController::class, 'index'])->name('');
        Route::post('/', [FidelioSyncController::class, 'save'])->name('.save');
        Route::post('/test', [FidelioSyncController::class, 'test'])->name('.test');
        Route::get('/connection', [\App\Http\Controllers\Setup\FidelioConnectionController::class, 'index'])->name('.connection');
        Route::post('/connection', [\App\Http\Controllers\Setup\FidelioConnectionController::class, 'save'])->name('.connection.save');
        Route::post('/trial', [FidelioSyncController::class, 'trial'])->name('.trial');
        Route::post('/entity/{entity}', [FidelioSyncController::class, 'entity'])->whereIn('entity', ['profiles', 'reservations'])->name('.entity');
        Route::post('/entity/{entity}/{action}', [FidelioSyncController::class, 'control'])->whereIn('entity', ['profiles', 'reservations'])
            ->whereIn('action', FidelioSyncController::ACTIONS)->name('.control');
        Route::post('/master/{action}', [FidelioSyncController::class, 'master'])->whereIn('action', FidelioSyncController::MASTER)->name('.master');
        Route::post('/balances', [FidelioSyncController::class, 'balances'])->name('.balances');
        Route::post('/completion/{action}', [FidelioSyncController::class, 'completion'])->whereIn('action', \App\Domain\Migration\Sync\FidelioCompletion::ACTIONS)->name('.completion');
        Route::post('/folio/{action}', [FidelioSyncController::class, 'folio'])->whereIn('action', \App\Domain\Migration\Sync\FidelioFolioArchive::ACTIONS)->name('.folio');
        Route::get('/gaps', [\App\Http\Controllers\Setup\LegacyGapController::class, 'index'])->name('.gaps');
        Route::get('/gaps/export', [\App\Http\Controllers\Setup\LegacyGapController::class, 'export'])->name('.gaps.export');
        Route::get('/gaps/orphans/{entity}/{key}', [\App\Http\Controllers\Setup\LegacyGapController::class, 'orphan'])
            ->whereIn('entity', array_keys(\App\Domain\Migration\LegacyRawRecordView::ORPHAN_ENTITIES))->where('key', 'bos:[0-9a-f]{16}')->name('.gaps.orphan');   // kimliksiz satır
        Route::post('/gaps/{gap}', [\App\Http\Controllers\Setup\LegacyGapController::class, 'decide'])->whereNumber('gap')->name('.gaps.decide');
    });
    // Geçiş Merkezi (docs/18-gecis-merkezi.md) ve mutabakat
    Route::middleware('permission:setup.migration')->prefix('settings/migration-center')->name('setup.migration')->group(function () {
        Route::get('/', [MigrationCenterController::class, 'index'])->name('');
        Route::post('/mode', [MigrationCenterController::class, 'mode'])->name('.mode');
        Route::post('/modules', [MigrationCenterController::class, 'modules'])->name('.modules');
        Route::post('/check', [MigrationCenterController::class, 'check'])->name('.check');
        Route::post('/sync', [MigrationCenterController::class, 'live'])->name('.live');
        Route::post('/steps', [MigrationCenterController::class, 'addStep'])->name('.step');
        Route::post('/steps/{id}', [MigrationCenterController::class, 'toggle'])->whereNumber('id')->name('.toggle');
        Route::delete('/steps/{id}', [MigrationCenterController::class, 'deleteStep'])->whereNumber('id')->name('.step.delete');
        Route::get('/changes', [MigrationCenterController::class, 'changes'])->name('.changes');
        Route::post('/negotiated-rates', [MigrationCenterController::class, 'negotiatedRates'])->name('.negotiated');
        Route::post('/missing-codes/open-all', [MigrationCenterController::class, 'openAllMissing'])->name('.missing.open-all');
        Route::post('/missing-codes/backfill', [MigrationCenterController::class, 'backfillMissing'])->name('.missing.backfill');
        Route::post('/missing-codes/{id}', [MigrationCenterController::class, 'openMissing'])->whereNumber('id')->name('.missing.open');
    });
    Route::get('/reconciliation', [ReconciliationController::class, 'index'])->middleware('permission:migration.reconcile')->name('migration.reconciliation');
    Route::middleware('permission:migration.reconcile')->prefix('reconciliation/daily')->name('migration.daily')->group(function () {
        Route::get('/', [\App\Http\Controllers\Miscellaneous\DailyOccupancyController::class, 'index'])->name('');
        Route::get('/export', [\App\Http\Controllers\Miscellaneous\DailyOccupancyController::class, 'export'])->name('.export');
        Route::post('/read', [\App\Http\Controllers\Miscellaneous\DailyOccupancyController::class, 'read'])->middleware('permission:setup.migration')->name('.read');
    });
    Route::get('/settings/services', [ServicesController::class, 'index'])->middleware('permission:setup.options')->name('setup.services');
    Route::get('/settings/general', [GlobalSettingsController::class, 'edit'])->middleware('permission:setup.options')->name('setup.global');
    Route::post('/settings/general/{tab}', [GlobalSettingsController::class, 'update'])->where('tab', '[a-z_]+')->middleware('permission:setup.options')->name('setup.global.update');
    Route::middleware('permission:setup.options')->prefix('settings/scheduled-tasks')->name('setup.tasks.')->group(function () {
        Route::get('/', [ScheduledTaskController::class, 'index'])->name('index');
        Route::get('/new', [ScheduledTaskController::class, 'create'])->name('create');
        Route::post('/', [ScheduledTaskController::class, 'store'])->name('store');
        Route::get('/{id}/edit', [ScheduledTaskController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [ScheduledTaskController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [ScheduledTaskController::class, 'destroy'])->whereNumber('id')->name('destroy');
        Route::post('/{id}/run', [ScheduledTaskController::class, 'execute'])->whereNumber('id')->name('execute');
        Route::get('/{id}/runs/{run}/{file}', [ScheduledTaskController::class, 'download'])->whereNumber(['id', 'run', 'file'])->name('download');
    });
    Route::middleware('permission:setup.interfaces')->prefix('settings/simphony')->name('setup.simphony')->group(function () {
        Route::get('/', [SimphonyController::class, 'index'])->name('');
        Route::post('/', [SimphonyController::class, 'update'])->name('.update');
        Route::post('/read', [SimphonyController::class, 'read'])->name('.read');
    });
    Route::middleware('permission:setup.interfaces')->prefix('settings/interfaces')->name('setup.pbx')->group(function () {
        Route::get('/', [PbxController::class, 'index'])->name('');
        Route::post('/{id}', [PbxController::class, 'update'])->whereNumber('id')->name('.update');
        Route::post('/{id}/sync', [PbxController::class, 'resync'])->whereNumber('id')->name('.resync');
        Route::post('/{id}/room', [PbxController::class, 'room'])->whereNumber('id')->name('.room');
    });
    Route::get('/settings/login-screen', [LoginScreenController::class, 'edit'])->middleware('permission:setup.options')->name('setup.login-screen');
    Route::post('/settings/login-screen', [LoginScreenController::class, 'update'])->middleware('permission:setup.options')->name('setup.login-screen.update');
    // Ayar tanımları: fiyat kategorileri, sezonlar, paketler (setup.rates); departman kodu grupları, vergiler, ödeme türleri (setup.transaction_codes)
    Route::middleware('permission:setup.rates')->prefix('settings')->name('setup.')->group(function () {
        Route::get('/rate-categories', [CatalogController::class, 'categories'])->name('categories.index');
        Route::post('/rate-categories', [CatalogController::class, 'saveCategory'])->name('categories.store');
        Route::put('/rate-categories/{id}', [CatalogController::class, 'saveCategory'])->whereNumber('id')->name('categories.update');
        Route::delete('/rate-categories/{id}', [CatalogController::class, 'deleteCategory'])->whereNumber('id')->name('categories.destroy');
        Route::get('/seasons', [CatalogController::class, 'seasons'])->name('seasons.index');
        Route::post('/seasons', [CatalogController::class, 'saveSeason'])->name('seasons.store');
        Route::put('/seasons/{id}', [CatalogController::class, 'saveSeason'])->whereNumber('id')->name('seasons.update');
        Route::delete('/seasons/{id}', [CatalogController::class, 'deleteSeason'])->whereNumber('id')->name('seasons.destroy');
        Route::post('/seasons/{id}/dates', [CatalogController::class, 'addSeasonDates'])->whereNumber('id')->name('seasons.dates.store');
        Route::delete('/seasons/{id}/dates/{range}', [CatalogController::class, 'deleteSeasonDates'])->whereNumber(['id', 'range'])->name('seasons.dates.destroy');
        Route::get('/packages', [PackageController::class, 'index'])->name('packages.index');
        Route::post('/packages', [PackageController::class, 'save'])->name('packages.store');
        Route::put('/packages/{id}', [PackageController::class, 'save'])->whereNumber('id')->name('packages.update');
        Route::delete('/packages/{id}', [PackageController::class, 'destroy'])->whereNumber('id')->name('packages.destroy');
        Route::post('/packages/{id}/elements', [PackageController::class, 'saveElement'])->whereNumber('id')->name('packages.elements.store');
        Route::put('/packages/{id}/elements/{element}', [PackageController::class, 'saveElement'])->whereNumber(['id', 'element'])->name('packages.elements.update');
        Route::delete('/packages/{id}/elements/{element}', [PackageController::class, 'deleteElement'])->whereNumber(['id', 'element'])->name('packages.elements.destroy');
    });
    // B5: Inspected kontrol listesi şablonları
    Route::middleware('permission:setup.rooms')->prefix('settings/inspection-checklists')->name('setup.inspection-checklists.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\InspectionChecklistController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\InspectionChecklistController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\InspectionChecklistController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\InspectionChecklistController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    Route::middleware('permission:setup.options')->prefix('settings/codes')->name('setup.')->group(function () {
        Route::get('/{key?}', [CodeTableController::class, 'index'])->where('key', '[a-z_]+')->name('codes');
        Route::post('/{key}', [CodeTableController::class, 'save'])->where('key', '[a-z_]+')->name('codes.store');
        Route::put('/{key}/{id}', [CodeTableController::class, 'save'])->where('key', '[a-z_]+')->whereNumber('id')->name('codes.update');
        Route::delete('/{key}/{id}', [CodeTableController::class, 'destroy'])->where('key', '[a-z_]+')->whereNumber('id')->name('codes.destroy');
    });
    Route::middleware('permission:setup.transaction_codes')->prefix('settings')->name('setup.')->group(function () {
        Route::get('/department-groups', [CatalogController::class, 'groups'])->name('groups.index');
        Route::post('/department-groups', [CatalogController::class, 'saveGroup'])->name('groups.store');
        Route::put('/department-groups/{id}', [CatalogController::class, 'saveGroup'])->whereNumber('id')->name('groups.update');
        Route::delete('/department-groups/{id}', [CatalogController::class, 'deleteGroup'])->whereNumber('id')->name('groups.destroy');
        Route::get('/taxes', [CatalogController::class, 'taxes'])->name('taxes.index');
        Route::post('/taxes', [CatalogController::class, 'saveTax'])->name('taxes.store');
        Route::put('/taxes/{id}', [CatalogController::class, 'saveTax'])->whereNumber('id')->name('taxes.update');
        Route::delete('/taxes/{id}', [CatalogController::class, 'deleteTax'])->whereNumber('id')->name('taxes.destroy');
        Route::get('/payment-types', [CatalogController::class, 'paymentTypes'])->name('payment-types.index');
        Route::put('/payment-types/{id}', [CatalogController::class, 'savePaymentType'])->whereNumber('id')->name('payment-types.update');
    });
    Route::middleware('permission:setup.rooms')->prefix('settings/room-types')->name('setup.room-types.')->group(function () {
        Route::get('/', [RoomTypeController::class, 'index'])->name('index');
        Route::post('/', [RoomTypeController::class, 'store'])->name('store');
        Route::put('/{type}', [RoomTypeController::class, 'update'])->whereNumber('type')->name('update');
        Route::delete('/{type}', [RoomTypeController::class, 'destroy'])->whereNumber('type')->name('destroy');
    });
    Route::middleware('permission:setup.rooms')->prefix('settings/rooms')->name('setup.rooms.')->group(function () {
        Route::get('/', [RoomController::class, 'index'])->name('index');
        Route::get('/new', [RoomController::class, 'create'])->name('create');
        Route::post('/', [RoomController::class, 'store'])->name('store');
        Route::get('/{room}', [RoomController::class, 'edit'])->whereNumber('room')->name('edit');
        Route::put('/{room}', [RoomController::class, 'update'])->whereNumber('room')->name('update');
        Route::delete('/{room}', [RoomController::class, 'destroy'])->whereNumber('room')->name('destroy');
    });
    Route::middleware('permission:setup.options')->prefix('settings/items')->name('setup.items.')->group(function () {
        Route::get('/', [ItemController::class, 'index'])->name('index');
        Route::post('/', [ItemController::class, 'store'])->name('store');
        Route::put('/{item}', [ItemController::class, 'update'])->whereNumber('item')->name('update');
        Route::delete('/{item}', [ItemController::class, 'destroy'])->whereNumber('item')->name('destroy');
    });
    Route::post('/reservations/{reservation}/fixed-charges', [FixedChargeController::class, 'store'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.fixed-charges.store');
    Route::delete('/reservations/{reservation}/fixed-charges/{charge}', [FixedChargeController::class, 'destroy'])->whereNumber(['reservation', 'charge'])->middleware('permission:reservations.edit')->name('reservations.fixed-charges.destroy');
    // HATA-115: ek paketler (add-on)
    Route::post('/reservations/{reservation}/packages', [\App\Http\Controllers\Reservations\ReservationPackageController::class, 'store'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.packages.store');
    Route::delete('/reservations/{reservation}/packages/{package}', [\App\Http\Controllers\Reservations\ReservationPackageController::class, 'destroy'])->whereNumber(['reservation', 'package'])->middleware('permission:reservations.edit')->name('reservations.packages.destroy');
    Route::post('/reservations/{reservation}/board', [MealPlanController::class, 'change'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.board');
    Route::get('/meal-counts', [MealPlanController::class, 'forecast'])->middleware('permission:reservations.view')->name('meal-plan.forecast');

    // Front Desk → Queue Rooms
    Route::middleware('permission:reservations.view')->group(function () {
        Route::get('/queue-rooms', [QueueController::class, 'index'])->name('queue.index');
        // Güvenlik: kuyruğa alma / çıkarma rezervasyonu değiştirir (girişe hazırlık) — görüntüleme izni yetmez
        Route::post('/reservations/{reservation}/queue', [QueueController::class, 'add'])->whereNumber('reservation')->middleware('permission:reservations.checkin')->name('queue.add');
        Route::delete('/reservations/{reservation}/queue', [QueueController::class, 'remove'])->whereNumber('reservation')->middleware('permission:reservations.checkin')->name('queue.remove');
    });

    // Front Desk → Lost & Found
    Route::middleware('permission:front_office.lost_found')->prefix('lost-found')->name('lost-found.')->group(function () {
        Route::get('/', [LostFoundController::class, 'index'])->name('index');
        Route::get('/new/{kind}', [LostFoundController::class, 'create'])->whereIn('kind', ['lost', 'found'])->name('create');
        Route::post('/new/{kind}', [LostFoundController::class, 'store'])->whereIn('kind', ['lost', 'found'])->name('store');
        Route::post('/match', [LostFoundController::class, 'match'])->name('match');
        Route::get('/{item}', [LostFoundController::class, 'show'])->whereNumber('item')->name('show');
        Route::get('/{item}/edit', [LostFoundController::class, 'edit'])->whereNumber('item')->name('edit');
        Route::put('/{item}', [LostFoundController::class, 'update'])->whereNumber('item')->name('update');
        Route::delete('/{item}', [LostFoundController::class, 'destroy'])->whereNumber('item')->name('destroy');
        Route::post('/{item}/unmatch', [LostFoundController::class, 'unmatch'])->whereNumber('item')->name('unmatch');
        Route::post('/{item}/close', [LostFoundController::class, 'resolve'])->whereNumber('item')->name('resolve');
        Route::post('/{item}/notes', [LostFoundController::class, 'note'])->whereNumber('item')->name('note');
    });

    // Ön Büro → New Financial Account (PM hesabı)
    Route::middleware('permission:cashiering.ar')->prefix('accounts-receivable')->name('ar.')->group(function () {
        Route::get('/', [ArController::class, 'index'])->name('index');
        Route::get('/new', [ArController::class, 'create'])->name('create');
        Route::post('/', [ArController::class, 'store'])->name('store');
        Route::get('/{id}', [ArController::class, 'show'])->whereNumber('id')->name('show');
        Route::get('/{id}/edit', [ArController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [ArController::class, 'update'])->whereNumber('id')->name('update');
        Route::post('/{id}/payments', [ArController::class, 'payment'])->whereNumber('id')->name('payment');
        Route::get('/{id}/payments/{payment}/receipt', [ArController::class, 'paymentReceipt'])->whereNumber(['id', 'payment'])->name('payment.receipt');
        Route::post('/{id}/payments/{payment}/cancel', [ArController::class, 'reversePayment'])->whereNumber(['id', 'payment'])->name('payment.reverse');
        Route::post('/{id}/charges', [ArController::class, 'charge'])->whereNumber('id')->name('charge');
        Route::post('/{id}/withholdings/{withholding}/certificate', [ArController::class, 'withholdingCertificate'])->whereNumber(['id', 'withholding'])->name('withholding.certificate');   // Geliştirici 1, parti 5: stopaj
        Route::get('/{id}/statement', [ArController::class, 'statement'])->whereNumber('id')->name('statement');
        // Geliştirici 1: Suite8 A/R — dağıtım / geri alma, hesaplar arası aktarım, silme (write-off, ayrı yetki)
        Route::post('/{id}/payments/{payment}/allocate', [ArController::class, 'allocate'])->whereNumber(['id', 'payment'])->name('payment.allocate');
        Route::post('/{id}/allocations/{allocation}/cancel', [ArController::class, 'unallocate'])->whereNumber(['id', 'allocation'])->name('allocation.cancel');
        Route::post('/{id}/credits/{credit}/apply', [ArController::class, 'applyCredit'])->whereNumber(['id', 'credit'])->name('credit.apply');   // EKSIK-111
        Route::post('/{id}/invoices/transfer', [ArController::class, 'transfer'])->whereNumber('id')->name('invoices.transfer');
        Route::post('/{id}/invoices/write-off', [ArController::class, 'writeOff'])->whereNumber('id')->middleware('permission:cashiering.ar_write_off')->name('invoices.write_off');
        Route::post('/{id}/statement/send', [ArController::class, 'mailStatement'])->whereNumber('id')->name('statement.mail');
        Route::get('/{id}/reminder', [ArController::class, 'reminder'])->whereNumber('id')->name('reminder');
    });
    Route::middleware('permission:cashiering.accounts')->prefix('financial-accounts')->name('accounts.')->group(function () {
        Route::get('/new', [FinancialAccountController::class, 'create'])->name('create');
        Route::post('/', [FinancialAccountController::class, 'store'])->name('store');
        Route::get('/{folio}/edit', [FinancialAccountController::class, 'edit'])->name('edit');
        Route::put('/{folio}', [FinancialAccountController::class, 'update'])->name('update');
    });

    // Ayarlar → Rate Management → Fiyat kodları (Fidelio Rates / Rate Edit)
    Route::middleware('permission:setup.rates')->prefix('settings/rate-codes')->name('setup.rates.')->group(function () {
        Route::get('/', [RateCodeController::class, 'index'])->name('index');
        Route::get('/new', [RateCodeController::class, 'create'])->name('create');
        Route::post('/', [RateCodeController::class, 'store'])->name('store');
        Route::get('/{rate}/summary', [RateCodeController::class, 'summary'])->name('summary');
        Route::get('/{rate}/edit', [RateCodeController::class, 'edit'])->name('edit');
        Route::post('/{rate}/copy', [RateCodeController::class, 'copy'])->name('copy');
        Route::put('/{rate}', [RateCodeController::class, 'update'])->name('update');
        Route::delete('/{rate}', [RateCodeController::class, 'destroy'])->name('destroy');
        Route::get('/{rate}/details/new', [RateCodeController::class, 'detailCreate'])->name('details.create');
        Route::post('/{rate}/details', [RateCodeController::class, 'detailStore'])->name('details.store');
        Route::get('/{rate}/details/{detail}/edit', [RateCodeController::class, 'detailEdit'])->name('details.edit');
        Route::get('/{rate}/details/{detail}/copy', [RateCodeController::class, 'detailCopy'])->name('details.copy');
        Route::put('/{rate}/details/{detail}', [RateCodeController::class, 'detailUpdate'])->name('details.update');
        Route::delete('/{rate}/details/{detail}', [RateCodeController::class, 'detailDestroy'])->name('details.destroy');
    });

    // Ayarlar → Kasa → Döviz kurları (Fidelio Exchange Rates)
    Route::middleware('permission:setup.exchange_rates')->prefix('settings/exchange-rates')->name('setup.exchange.')->group(function () {
        Route::get('/', [ExchangeRateController::class, 'index'])->name('index');
        Route::post('/fetch', [ExchangeRateController::class, 'fetch'])->name('fetch');
        Route::put('/source', [ExchangeRateController::class, 'source'])->name('source');
        Route::get('/{currency}/edit', [ExchangeRateController::class, 'edit'])->where('currency', '[A-Z]{3}')->name('edit');
        Route::put('/{currency}', [ExchangeRateController::class, 'update'])->where('currency', '[A-Z]{3}')->name('update');
    });

    // Ayarlar → Rezervasyon seçenekleri (Fidelio Global Settings → Reservation)
    Route::middleware('permission:setup.options')->group(function () {
        Route::get('/settings/reservation-options', [ReservationOptionsController::class, 'edit'])->name('setup.options.reservation');
        Route::put('/settings/reservation-options', [ReservationOptionsController::class, 'update'])->name('setup.options.reservation.update');
    });

    // Ayarlar → Sistem → Kullanıcılar ve Roller
    Route::middleware('permission:setup.users')->prefix('settings')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('setup.users.index');
        Route::get('/users/new', [UserController::class, 'create'])->name('setup.users.create');
        Route::post('/users', [UserController::class, 'store'])->name('setup.users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('setup.users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('setup.users.update');
        Route::post('/users/{user}/password', [UserController::class, 'resetPassword'])->name('setup.users.password');
        Route::post('/users/{user}/unlock', [UserController::class, 'unlock'])->middleware('permission:setup.users.unlock')->name('setup.users.unlock');
        Route::get('/roles', [RoleController::class, 'index'])->name('setup.roles.index');
        Route::get('/roles/new', [RoleController::class, 'create'])->name('setup.roles.create');
        Route::post('/roles', [RoleController::class, 'store'])->name('setup.roles.store');
        Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->whereNumber('role')->name('setup.roles.edit');
        Route::get('/roles/{role}/copy', [RoleController::class, 'copy'])->whereNumber('role')->name('setup.roles.copy');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->whereNumber('role')->name('setup.roles.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->whereNumber('role')->name('setup.roles.destroy');
    });

    // Ayarlar → Kasa → Departman Kodları
    Route::middleware('permission:setup.transaction_codes')->prefix('settings/transaction-codes')->name('setup.transaction-codes.')->group(function () {
        Route::get('/', [TransactionCodeController::class, 'index'])->name('index');
        Route::get('/new', [TransactionCodeController::class, 'create'])->name('create');
        Route::post('/', [TransactionCodeController::class, 'store'])->name('store');
        Route::get('/{code}/edit', [TransactionCodeController::class, 'edit'])->name('edit');
        Route::get('/{code}/copy', [TransactionCodeController::class, 'copy'])->name('copy');
        Route::put('/{code}', [TransactionCodeController::class, 'update'])->name('update');
        Route::delete('/{code}', [TransactionCodeController::class, 'destroy'])->name('destroy');
        Route::post('/{code}/move/{direction}', [TransactionCodeController::class, 'move'])->whereIn('direction', ['up', 'down'])->name('move');
    });

    // Kasa → Folyo (Billing)
    // Cashiering → Posting (toplu hızlı kayıt) ve Passer By
    Route::middleware(['permission:cashiering.billing', 'permission:cashiering.post'])->prefix('cashier')->name('cashiering.')->group(function () {
        Route::get('/postings', [QuickPostingController::class, 'index'])->name('posting');
        Route::post('/postings', [QuickPostingController::class, 'store'])->name('posting.store');
        Route::get('/passer-by', [QuickPostingController::class, 'passerBy'])->name('passer-by');
        Route::post('/passer-by', [QuickPostingController::class, 'openPasserBy'])->name('passer-by.store');
    });
    Route::middleware('permission:cashiering.billing')->prefix('folios')->name('billing.')->group(function () {
        Route::get('/reservations/{reservation}', [BillingController::class, 'reservation'])->name('reservation');
        Route::get('/account/{folio}', [BillingController::class, 'account'])->name('account');
        Route::post('/postings', [BillingController::class, 'post'])->middleware('permission:cashiering.post')->name('post');
        Route::post('/payments', [BillingController::class, 'payment'])->middleware('permission:cashiering.post')->name('payment');
        Route::post('/postings/{posting}/correct', [BillingController::class, 'correct'])->middleware('permission:cashiering.reverse')->name('correct');
        Route::post('/postings/{posting}/transfer', [BillingController::class, 'transfer'])->middleware('permission:cashiering.post')->name('transfer');
        Route::post('/postings/{posting}/split', [BillingController::class, 'split'])->middleware('permission:cashiering.post')->name('split');   // Geliştirici 1: Suite8 Split
        Route::post('/postings/{posting}/adjust', [BillingController::class, 'adjust'])->middleware('permission:cashiering.adjust')->name('adjust');   // Geliştirici 1: Suite8 Adjust
        Route::post('/account/{folio}/close', [QuickPostingController::class, 'closeAccount'])->middleware('permission:cashiering.post')->name('close-account');
        Route::post('/reservations/{reservation}/check-out', [BillingController::class, 'checkOut'])->middleware('permission:reservations.checkout')->name('check-out');
        Route::get('/{folio}/print', [InvoiceController::class, 'folio'])->whereNumber('folio')->name('print');
        Route::get('/postings/{posting}/receipt', [BillingController::class, 'paidOutReceipt'])->name('receipt');   // paid-out ve ödeme makbuzu
        Route::post('/{folio}/invoice', [InvoiceController::class, 'issue'])->whereNumber('folio')->middleware('permission:cashiering.post')->name('invoice');
    });
    Route::post('/invoices/{invoice}/credit', [InvoiceController::class, 'credit'])->whereNumber('invoice')->middleware('permission:cashiering.credit_bill')->name('invoices.credit');
    Route::post('/invoices/{invoice}/printed', [InvoiceController::class, 'printed'])->whereNumber('invoice')->middleware('permission:cashiering.billing')->name('invoices.printed');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice')->middleware('permission:cashiering.billing')->name('invoices.show');

    // Cashiering → Close Cashier
    Route::middleware('permission:cashiering.post')->prefix('cashier')->name('cashier.')->group(function () {
        Route::get('/', [CashierController::class, 'index'])->name('index');
        Route::post('/close', [CashierController::class, 'close'])->name('close');
        Route::get('/shifts/{shift}', [CashierController::class, 'report'])->whereNumber('shift')->name('report');
        Route::get('/deposits/{movement}/receipt', [CashMovementController::class, 'depositReceipt'])->whereNumber('movement')
            ->middleware('permission:reservations.security_deposit')->name('deposit.receipt');   // SORU-11b
        // Döviz bozdurma ve kasa devri (docs/19-kasa-hareketleri.md)
        Route::middleware('permission:cashiering.exchange')->group(function () {
            Route::post('/exchange', [CashMovementController::class, 'exchange'])->name('exchange');
            Route::get('/exchange/{exchange}/receipt', [CashMovementController::class, 'receipt'])->whereNumber('exchange')->name('exchange.receipt');
        });
        Route::middleware('permission:cashiering.cash_transfer')->group(function () {
            Route::post('/transfers', [CashMovementController::class, 'transfer'])->name('transfer');
            Route::post('/transfers/{transfer}/receive', [CashMovementController::class, 'receive'])->whereNumber('transfer')->name('transfer.receive');
            Route::post('/transfers/{transfer}/cancel', [CashMovementController::class, 'cancel'])->whereNumber('transfer')->name('transfer.cancel');
        });
    });

    // --- Geliştirici 1, parti 5 (finans) ---
    // SORU-13: vergi muafiyeti tanımları ve kasada folyoya uygulama
    Route::middleware('permission:setup.tax_exemption')->prefix('settings/tax-exemptions')->name('setup.tax-exemptions.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\TaxExemptionController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\TaxExemptionController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\TaxExemptionController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\TaxExemptionController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    Route::post('/folios/{folio}/tax-exemption', [BillingController::class, 'taxExemption'])->whereNumber('folio')
        ->middleware(['permission:cashiering.billing', 'permission:cashiering.tax_exemption_apply'])->name('billing.tax-exemption');
    // Acenta komisyonu: kod tanımları ve komisyon işlemleri
    Route::middleware('permission:setup.commission')->prefix('settings/commission-codes')->name('setup.commission-codes.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\CommissionCodeController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\CommissionCodeController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\CommissionCodeController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\CommissionCodeController::class, 'destroy'])->whereNumber('id')->name('destroy');
        Route::post('/{id}/rules', [\App\Http\Controllers\Setup\CommissionCodeController::class, 'addRule'])->whereNumber('id')->name('rules.store');
        Route::delete('/{id}/rules/{rule}', [\App\Http\Controllers\Setup\CommissionCodeController::class, 'deleteRule'])->whereNumber(['id', 'rule'])->name('rules.destroy');
    });
    Route::middleware('permission:cashiering.commission')->prefix('commissions')->name('commissions.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Cashiering\CommissionController::class, 'index'])->name('index');
        Route::post('/calculate', [\App\Http\Controllers\Cashiering\CommissionController::class, 'calculate'])->name('calculate');
        Route::post('/action', [\App\Http\Controllers\Cashiering\CommissionController::class, 'action'])->name('action');
        Route::post('/{id}/adjust', [\App\Http\Controllers\Cashiering\CommissionController::class, 'adjust'])->whereNumber('id')->name('adjust');
        Route::get('/statement/{agent}', [\App\Http\Controllers\Cashiering\CommissionController::class, 'statement'])->whereNumber('agent')->name('statement');
    });
    // Logo aktarımı (docs/05): hesap eşlemesi ve günlük partiler
    Route::middleware('permission:setup.logo')->prefix('settings/logo')->name('setup.logo.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Cashiering\LogoController::class, 'mappings'])->name('index');
        Route::post('/', [\App\Http\Controllers\Cashiering\LogoController::class, 'saveMappings'])->name('save');
    });
    Route::middleware('permission:cashiering.logo')->prefix('logo')->name('logo.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Cashiering\LogoController::class, 'index'])->name('index');
        Route::post('/generate', [\App\Http\Controllers\Cashiering\LogoController::class, 'generate'])->name('generate');
        Route::post('/{id}/regenerate', [\App\Http\Controllers\Cashiering\LogoController::class, 'regenerate'])->whereNumber('id')->name('regenerate');
        Route::get('/{id}/download', [\App\Http\Controllers\Cashiering\LogoController::class, 'download'])->whereNumber('id')->name('download');
        Route::post('/{id}/send', [\App\Http\Controllers\Cashiering\LogoController::class, 'send'])->whereNumber('id')->name('send');
    });
    // Hediye çeki (voucher): tür tanımları ve kasada çek kesme / iptal / yazdırma (kullanım folyoda ödeme koduyla)
    Route::middleware('permission:setup.voucher')->prefix('settings/voucher-types')->name('setup.voucher-types.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\VoucherTypeController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\VoucherTypeController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\VoucherTypeController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\VoucherTypeController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    Route::middleware('permission:cashiering.voucher')->prefix('vouchers')->name('vouchers.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Cashiering\VoucherController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Cashiering\VoucherController::class, 'store'])->name('store');
        Route::post('/{id}/cancel', [\App\Http\Controllers\Cashiering\VoucherController::class, 'cancel'])->whereNumber('id')->name('cancel');
        Route::get('/{id}/print', [\App\Http\Controllers\Cashiering\VoucherController::class, 'print'])->whereNumber('id')->name('print');
    });
    // Suite8 Rebate: indirim kodu tanımları ve rezervasyona bağlama (harcama atılırken indirim kaydı kendiliğinden)
    Route::middleware('permission:setup.rebate')->prefix('settings/rebate-codes')->name('setup.rebate-codes.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\RebateCodeController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\RebateCodeController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\RebateCodeController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\RebateCodeController::class, 'destroy'])->whereNumber('id')->name('destroy');
        Route::post('/{id}/rules', [\App\Http\Controllers\Setup\RebateCodeController::class, 'addRule'])->whereNumber('id')->name('rules.store');
        Route::delete('/{id}/rules/{rule}', [\App\Http\Controllers\Setup\RebateCodeController::class, 'deleteRule'])->whereNumber(['id', 'rule'])->name('rules.destroy');
    });
    // EKSIK-68: kayıt kartı (tek rezervasyon / günün gelişleri) ve belge şablonları
    Route::middleware('permission:reservations.view')->group(function () {
        Route::get('/reservations/{reservation}/registration-card', [\App\Http\Controllers\Reservations\RegistrationCardController::class, 'show'])->whereNumber('reservation')->name('reservations.registration-card');
        Route::get('/registration-cards', [\App\Http\Controllers\Reservations\RegistrationCardController::class, 'batch'])->name('registration-cards.batch');
    });
    Route::middleware('permission:setup.document_templates')->prefix('settings/document-templates')->name('setup.document-templates.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\DocumentTemplateController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\DocumentTemplateController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\DocumentTemplateController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\DocumentTemplateController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    // H2-11: web API anahtarları (pms:api-client ile aynı kurallar)
    Route::middleware('permission:setup.api_clients')->prefix('settings/api-clients')->name('setup.api-clients.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\ApiClientController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\ApiClientController::class, 'store'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\ApiClientController::class, 'update'])->whereNumber('id')->name('update');
        Route::post('/{id}/revoke', [\App\Http\Controllers\Setup\ApiClientController::class, 'revoke'])->whereNumber('id')->name('revoke');
    });
    // --- Geliştirici 1, parti 6 (fiyat kısıtlamaları) ---
    Route::middleware('permission:setup.rate_restrictions')->prefix('settings/rate-restrictions')->name('setup.rate-restrictions.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\RateRestrictionController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\RateRestrictionController::class, 'apply'])->name('apply');
    });
    Route::middleware('permission:reservations.edit')->group(function () {
        Route::post('/reservations/{reservation}/rebates', [\App\Http\Controllers\Reservations\RebateController::class, 'store'])->whereNumber('reservation')->name('reservations.rebates.store');
        Route::delete('/reservations/{reservation}/rebates/{link}', [\App\Http\Controllers\Reservations\RebateController::class, 'destroy'])->whereNumber(['reservation', 'link'])->name('reservations.rebates.destroy');
    });
    // --- Geliştirici 1, SORU-19 (iptal / depozito politikaları, kredi limiti) ---
    Route::middleware('permission:setup.policies')->prefix('settings/policies')->name('setup.policies.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\PolicyController::class, 'index'])->name('index');
        Route::post('/{type}', [\App\Http\Controllers\Setup\PolicyController::class, 'save'])->whereIn('type', ['cancellation', 'deposit'])->name('store');
        Route::put('/{type}/{id}', [\App\Http\Controllers\Setup\PolicyController::class, 'save'])->whereIn('type', ['cancellation', 'deposit'])->whereNumber('id')->name('update');
        Route::delete('/{type}/{id}', [\App\Http\Controllers\Setup\PolicyController::class, 'destroy'])->whereIn('type', ['cancellation', 'deposit'])->whereNumber('id')->name('destroy');
        Route::post('/{type}/{id}/rules', [\App\Http\Controllers\Setup\PolicyController::class, 'addRule'])->whereIn('type', ['cancellation', 'deposit'])->whereNumber('id')->name('rules.store');
        Route::delete('/{type}/{id}/rules/{rule}', [\App\Http\Controllers\Setup\PolicyController::class, 'deleteRule'])->whereIn('type', ['cancellation', 'deposit'])->whereNumber(['id', 'rule'])->name('rules.destroy');
    });
    Route::middleware('permission:reservations.edit')->get('/reservations/{reservation}/cancel-penalty', [NavigatorController::class, 'penalty'])->whereNumber('reservation')->name('reservations.cancel-penalty');
    Route::middleware('permission:reservations.edit')->prefix('reservations/{reservation}/no-show')->whereNumber('reservation')->group(function () {
        Route::get('/', [NavigatorController::class, 'noShowForm'])->name('reservations.no-show-form');
        Route::post('/', [NavigatorController::class, 'noShow'])->name('reservations.no-show');
    });
    Route::middleware(['permission:reservations.edit', 'permission:reservations.rate_override'])->post('/reservations/{reservation}/fx-refresh', [\App\Http\Controllers\Reservations\NightPriceController::class, 'fxRefresh'])->whereNumber('reservation')->name('reservations.fx-refresh');
    Route::middleware(['permission:reservations.edit', 'permission:reservations.rate_override'])->post('/reservations/{reservation}/night-prices', [\App\Http\Controllers\Reservations\NightPriceController::class, 'update'])->whereNumber('reservation')->name('reservations.night-prices');
    Route::middleware('permission:cashiering.billing')->get('/cashier/credit-limits', [\App\Http\Controllers\Cashiering\CreditLimitController::class, 'index'])->name('cashiering.credit-limits');
    Route::middleware('permission:setup.rates')->prefix('settings/day-types')->name('setup.day-types.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\DayTypeController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\DayTypeController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\DayTypeController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\DayTypeController::class, 'destroy'])->whereNumber('id')->name('destroy');
        Route::post('/calendar', [\App\Http\Controllers\Setup\DayTypeController::class, 'calendar'])->name('calendar');
    });
    Route::middleware(['permission:cashiering.billing', 'permission:cashiering.post'])->post('/folios/reservations/{reservation}/advance-bill', [\App\Http\Controllers\Cashiering\AdvanceBillController::class, 'store'])->whereNumber('reservation')->name('billing.advance-bill');
    Route::middleware('permission:setup.rates')->prefix('settings/promotions')->name('setup.promotions.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\PromotionController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\PromotionController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\PromotionController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\PromotionController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    Route::middleware('permission:setup.rate_guardrails')->prefix('settings/rate-guardrails')->name('setup.rate-guardrails.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\RateGuardrailController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\RateGuardrailController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\RateGuardrailController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\RateGuardrailController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    // Parti 6: doluluğa göre fiyat (Suite8 occupancy based rates)
    Route::middleware('permission:setup.occupancy_rates')->prefix('settings/occupancy-rates')->name('setup.occupancy-rates.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\OccupancyRateController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\Setup\OccupancyRateController::class, 'save'])->name('store');
        Route::put('/{id}', [\App\Http\Controllers\Setup\OccupancyRateController::class, 'save'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [\App\Http\Controllers\Setup\OccupancyRateController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    // B4 minibar girişi (kat hizmetleri, masaüstü ve telefon)
    Route::middleware('permission:housekeeping.minibar')->prefix('housekeeping/minibar')->name('housekeeping.minibar')->group(function () {
        Route::get('/', [\App\Http\Controllers\Housekeeping\MinibarController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Housekeeping\MinibarController::class, 'store'])->name('.store');
    });
    // SORU-19/9 bilgi faturası / proforma (mali belge değil)
    Route::middleware('permission:cashiering.billing')->get('/reservations/{reservation}/proforma', [\App\Http\Controllers\Reservations\ProformaController::class, 'show'])->whereNumber('reservation')->name('reservations.proforma');
    // SORU-19/5 ekler (Suite8 Linked Documents): dosya yalnız bu yollardan verilir (storage/app/private)
    Route::middleware('permission:attachments.view')->group(function () {
        Route::get('/{type}/{id}/attachments', [\App\Http\Controllers\AttachmentController::class, 'index'])->whereIn('type', ['reservations', 'profiles'])->whereNumber('id')->name('attachments.index');
        Route::get('/attachments/{attachment}/download', [\App\Http\Controllers\AttachmentController::class, 'download'])->whereNumber('attachment')->name('attachments.download');
        Route::get('/attachments/{attachment}/preview', [\App\Http\Controllers\AttachmentController::class, 'preview'])->whereNumber('attachment')->name('attachments.preview');
    });
    // Tarama kutusu (kimlik / pasaport tarayıcısı, docs/23)
    Route::middleware('permission:setup.options')->prefix('settings/scan-inbox')->name('setup.scan-inbox')->group(function () {
        Route::get('/', [\App\Http\Controllers\Setup\ScanInboxSettingsController::class, 'edit']);
        Route::post('/', [\App\Http\Controllers\Setup\ScanInboxSettingsController::class, 'update'])->name('.update');
        Route::post('/test', [\App\Http\Controllers\Setup\ScanInboxSettingsController::class, 'test'])->name('.test');
    });
    Route::middleware(['permission:attachments.manage', 'permission:attachments.sensitive'])->prefix('front-office/scan-inbox')->name('scan-inbox.')->group(function () {
        Route::get('/', [\App\Http\Controllers\FrontOffice\ScanInboxController::class, 'index'])->name('index');
        Route::get('/{id}/preview', [\App\Http\Controllers\FrontOffice\ScanInboxController::class, 'preview'])->whereNumber('id')->name('preview');
        Route::post('/{id}/link', [\App\Http\Controllers\FrontOffice\ScanInboxController::class, 'link'])->whereNumber('id')->name('link');
        Route::post('/{id}/ignore', [\App\Http\Controllers\FrontOffice\ScanInboxController::class, 'ignore'])->whereNumber('id')->name('ignore');
        Route::post('/{id}/retry', [\App\Http\Controllers\FrontOffice\ScanInboxController::class, 'retry'])->whereNumber('id')->name('retry');
    });
    Route::middleware('permission:attachments.manage')->group(function () {
        Route::post('/{type}/{id}/attachments', [\App\Http\Controllers\AttachmentController::class, 'store'])->whereIn('type', ['reservations', 'profiles'])->whereNumber('id')->name('attachments.store');
        Route::delete('/attachments/{attachment}', [\App\Http\Controllers\AttachmentController::class, 'destroy'])->whereNumber('attachment')->name('attachments.destroy');
    });
});

// Eski Türkçe adresler (yer imleri, basılı bağlantılar, e-postalar): yeni İngilizce adrese 301. Tablo: config/legacy_paths.php
foreach (config('legacy_paths', []) as $legacyPath => $targetRoute) {
    Route::get($legacyPath, \App\Http\Controllers\LegacyRedirectController::class)->defaults('_target', $targetRoute);
}
