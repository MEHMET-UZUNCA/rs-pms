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
use App\Http\Controllers\Reservations\ReservationCardController;
use App\Http\Controllers\Reservations\ReservationItemController;
use App\Http\Controllers\Reservations\TurnawayController;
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
Route::get('/giris/arka-plan', [LoginScreenController::class, 'image'])->name('login.background');   // oturumsuz: giriş ekranı görseli

Route::post('/dil/{locale}', function (string $locale) {
    abort_unless(array_key_exists($locale, config('app.locales')), 404);
    session(['locale' => $locale]);
    auth()->user()?->update(['locale' => $locale]);

    return back();
})->name('locale');

Route::middleware('guest')->group(function () {
    Route::get('/giris', [LoginController::class, 'show'])->name('login');
    Route::post('/giris', [LoginController::class, 'login'])->middleware('throttle:20,1');
});

Route::middleware(['auth', 'property'])->group(function () {
    Route::post('/cikis', [LoginController::class, 'logout'])->name('logout');
    Route::get('/sifre', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/sifre', [PasswordController::class, 'update'])->middleware('throttle:10,1')->name('password.update');
    Route::get('/', HomeController::class)->name('home');

    // Çeşitli → Gece Kapanışı (Night Audit)
    Route::middleware('permission:night_audit.view')->prefix('gece-kapanisi')->name('night-audit.')->group(function () {
        Route::get('/', [NightAuditController::class, 'index'])->name('index');
        Route::post('/', [NightAuditController::class, 'run'])->middleware('permission:night_audit.run')->name('run');
        Route::put('/cevaplar', [NightAuditController::class, 'answers'])->middleware('permission:night_audit.override')->name('answers');
    });

    // Kat Hizmetleri (Housekeeping)
    Route::middleware('permission:housekeeping.view')->prefix('kat-hizmetleri')->name('housekeeping.')->group(function () {
        Route::get('/', [HousekeepingController::class, 'index'])->name('index');
        Route::get('/mobil', [HousekeepingController::class, 'mobile'])->name('mobile');
        Route::post('/durum', [HousekeepingController::class, 'status'])->middleware('permission:housekeeping.status')->name('status');
        Route::post('/ariza', [HousekeepingController::class, 'outage'])->middleware('permission:housekeeping.outage')->name('outage');
        Route::post('/ariza/{outage}/kaldir', [HousekeepingController::class, 'release'])->whereNumber('outage')->middleware('permission:housekeeping.outage')->name('release');
    });

    Route::get('/hizli-rezervasyon', [QuickReservationController::class, 'index'])->middleware('permission:reservations.view')->name('reservations.quick');
    // Ön Büro → Oda Planı (Room Rack)
    Route::get('/oda-plani', [RoomRackController::class, 'index'])->middleware('permission:reservations.view')->name('front-office.room-rack');
    // Front Desk → Guest Requests (istek / şikâyet)
    Route::middleware('permission:front_office.requests')->prefix('istekler')->name('requests.')->group(function () {
        Route::get('/', [GuestRequestController::class, 'index'])->name('index');
        Route::post('/', [GuestRequestController::class, 'store'])->name('store');
        Route::get('/{trace}', [GuestRequestController::class, 'show'])->whereNumber('trace')->name('show');
        Route::post('/{trace}/durum', [GuestRequestController::class, 'status'])->whereNumber('trace')->name('status');
        Route::post('/{trace}/not', [GuestRequestController::class, 'note'])->whereNumber('trace')->name('note');
    });
    Route::get('/uyandirma', [WakeUpController::class, 'index'])->middleware('permission:reservations.view')->name('wake-up.index');
    Route::post('/uyandirma', [WakeUpController::class, 'store'])->middleware('permission:front_office.requests')->name('wake-up.store');
    Route::post('/uyandirma/{id}/iptal', [WakeUpController::class, 'cancel'])->whereNumber('id')->middleware('permission:front_office.requests')->name('wake-up.cancel');

    // Front Desk → Logbook, Luggage · Reservation → Turnaways
    Route::middleware('permission:front_office.logbook')->prefix('defter')->name('logbook.')->group(function () {
        Route::get('/', [LogbookController::class, 'index'])->name('index');
        Route::post('/', [LogbookController::class, 'store'])->name('store');
        Route::post('/okundu', [LogbookController::class, 'read'])->name('read-all');
        Route::post('/{id}/okundu', [LogbookController::class, 'read'])->whereNumber('id')->name('read');
        Route::delete('/{id}', [LogbookController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });
    Route::middleware('permission:front_office.luggage')->prefix('bagaj')->name('luggage.')->group(function () {
        Route::get('/', [LuggageController::class, 'index'])->name('index');
        Route::post('/', [LuggageController::class, 'store'])->name('store');
        Route::post('/{id}/teslim', [LuggageController::class, 'release'])->whereNumber('id')->name('release');
    });
    Route::get('/turnaway', [TurnawayController::class, 'index'])->middleware('permission:reservations.view')->name('turnaways.index');
    Route::post('/turnaway', [TurnawayController::class, 'store'])->middleware('permission:reservations.edit')->name('turnaways.store');
    Route::delete('/turnaway/{id}', [TurnawayController::class, 'destroy'])->whereNumber('id')->middleware('permission:reservations.edit')->name('turnaways.destroy');
    Route::get('/oda-degisimleri', [RoomMoveController::class, 'index'])->middleware('permission:reservations.view')->name('room-moves.index');
    Route::post('/oda-degisimleri/{move}/neden', [RoomMoveController::class, 'reason'])->whereNumber('move')->middleware('permission:reservations.edit')->name('room-moves.reason');
    Route::post('/oda-plani/{reservation}/tasi', [RoomRackController::class, 'move'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('front-office.room-rack.move');

    // Rezervasyon Navigatörü
    Route::middleware('permission:reservations.view')->prefix('rezervasyon')->name('reservations.')->group(function () {
        Route::get('/', [NavigatorController::class, 'index'])->name('navigator');
        Route::middleware('permission:reservations.edit')->group(function () {
            Route::get('/yeni', [ReservationCardController::class, 'create'])->name('create');
            Route::post('/', [ReservationCardController::class, 'store'])->name('store');
            Route::get('/profiller', [ReservationCardController::class, 'profiles'])->name('profiles');
            Route::get('/{reservation}', [ReservationCardController::class, 'edit'])->whereNumber('reservation')->name('edit');
            Route::put('/{reservation}', [ReservationCardController::class, 'update'])->whereNumber('reservation')->name('update');
            Route::post('/{reservation}/paylas', [ReservationCardController::class, 'share'])->whereNumber('reservation')->name('share');
            Route::delete('/{reservation}/paylas', [ReservationCardController::class, 'unshare'])->whereNumber('reservation')->name('unshare');
            Route::post('/{reservation}/yonlendirme', [ReservationCardController::class, 'addRouting'])->whereNumber('reservation')->name('routing.store');
            Route::delete('/{reservation}/yonlendirme/{rule}', [ReservationCardController::class, 'removeRouting'])->whereNumber(['reservation', 'rule'])->name('routing.destroy');
        });
        Route::get('/{reservation}/ozet', [NavigatorController::class, 'summary'])->name('summary');
        Route::get('/{reservation}/onay-mektubu', [ConfirmationLetterController::class, 'show'])->name('letter');
        Route::post('/{reservation}/onay-mektubu', [ConfirmationLetterController::class, 'send'])->middleware('permission:reservations.edit')->name('letter-send');
        Route::get('/hesap/{folio}/ozet', [NavigatorController::class, 'folioSummary'])->name('folio-summary');
        Route::post('/tercihler', [NavigatorController::class, 'preferences'])->name('preferences');
        Route::post('/{reservation}/geri-al', [NavigatorController::class, 'reinstate'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reinstate');
        Route::post('/{reservation}/giris-geri-al', [NavigatorController::class, 'undoCheckIn'])->whereNumber('reservation')->middleware('permission:reservations.checkin')->name('undo-check-in');
        Route::post('/{reservation}/cikis-geri-al', [NavigatorController::class, 'undoCheckOut'])->whereNumber('reservation')->middleware('permission:front_office.undo_checkout')->name('undo-check-out');
        Route::post('/{reservation}/iptal', [NavigatorController::class, 'cancel'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('cancel');
        Route::post('/{reservation}/giris', [NavigatorController::class, 'checkIn'])->middleware('permission:reservations.checkin')->name('check-in');
    });

    // Ayarlar → Kasa → Outlet'ler
    Route::middleware('permission:setup.outlets')->prefix('ayarlar/outletler')->name('setup.outlets.')->group(function () {
        Route::get('/', [OutletController::class, 'index'])->name('index');
        Route::get('/yeni', [OutletController::class, 'create'])->name('create');
        Route::post('/', [OutletController::class, 'store'])->name('store');
        Route::get('/{outlet}/duzenle', [OutletController::class, 'edit'])->name('edit');
        Route::get('/{outlet}/kopyala', [OutletController::class, 'copy'])->name('copy');
        Route::put('/{outlet}', [OutletController::class, 'update'])->name('update');
        Route::delete('/{outlet}', [OutletController::class, 'destroy'])->name('destroy');
        Route::post('/{outlet}/tasi/{direction}', [OutletController::class, 'move'])->whereIn('direction', ['up', 'down'])->name('move');
    });

    // Quick Keys → All Shortcuts
    Route::view('/kisayollar', 'shortcuts')->name('shortcuts');

    // Rooms Management → Out of Order, Room History
    Route::get('/arizali-odalar', [RoomsManagementController::class, 'outOfOrder'])->middleware('permission:housekeeping.view')->name('rooms.out-of-order');
    Route::get('/oda-gecmisi', [RoomsManagementController::class, 'history'])->name('rooms.history');

    // Rooms Management → House Status (Ctrl+H)
    Route::get('/house-status', HouseStatusController::class)->name('front-office.house-status');

    // Customer Relation → Profiles (Profil Navigatörü)
    Route::middleware('permission:profiles.view')->prefix('profiller')->name('profiles.')->group(function () {
        Route::get('/', [ProfileController::class, 'index'])->name('index');
        Route::get('/{profile}/ozet', [ProfileController::class, 'summary'])->whereNumber('profile')->name('summary');
        Route::middleware('permission:profiles.edit')->group(function () {
            Route::get('/yeni', [ProfileController::class, 'choose'])->name('choose');
            Route::get('/yeni/{type}', [ProfileController::class, 'create'])->name('create');
            Route::post('/yeni/{type}', [ProfileController::class, 'store'])->name('store');
            Route::get('/{profile}/duzenle', [ProfileController::class, 'edit'])->whereNumber('profile')->name('edit');
            Route::put('/{profile}', [ProfileController::class, 'update'])->whereNumber('profile')->name('update');
            Route::get('/{profile}/birlestir', [ProfileController::class, 'mergeForm'])->whereNumber('profile')->name('merge-form');
            Route::post('/{profile}/birlestir', [ProfileController::class, 'merge'])->whereNumber('profile')->name('merge');
            Route::post('/{profile}/anonim', [ProfileController::class, 'anonymize'])->whereNumber('profile')->name('anonymize');
            // Profil ekleri (Suite8 Preferences, Links, Membership, Negotiated Rates, Marketing)
            Route::get('/ara', [\App\Http\Controllers\Profiles\ProfileExtrasController::class, 'lookup'])->name('lookup');
            Route::post('/{profile}/ek/{kind}', [\App\Http\Controllers\Profiles\ProfileExtrasController::class, 'store'])->whereNumber('profile')
                ->whereIn('kind', \App\Http\Controllers\Profiles\ProfileExtrasController::KINDS)->name('extras.store');
            Route::post('/{profile}/ek/{kind}/{id}/sil', [\App\Http\Controllers\Profiles\ProfileExtrasController::class, 'destroy'])->whereNumber(['profile', 'id'])
                ->whereIn('kind', \App\Http\Controllers\Profiles\ProfileExtrasController::KINDS)->name('extras.destroy');
        });
    });

    // Multiboard: pansiyon değişikliği ve öğün sayıları
    Route::get('/overbooking', [OverbookingController::class, 'index'])->middleware('permission:reservations.view')->name('overbooking.index');
    Route::post('/overbooking', [OverbookingController::class, 'save'])->middleware('permission:reservations.overbooking')->name('overbooking.save');
    Route::get('/musaitlik', [AvailabilityController::class, 'index'])->middleware('permission:reservations.view')->name('availability.index');
    Route::post('/musaitlik/yeniden-hesapla', [AvailabilityController::class, 'rebuild'])->middleware('permission:reservations.view')->name('availability.rebuild');

    // Reservation → Block / Group Reservation
    Route::middleware('permission:reservations.view')->prefix('bloklar')->name('blocks.')->group(function () {
        Route::get('/', [BlockController::class, 'index'])->name('index');
        Route::get('/{block}', [BlockController::class, 'show'])->whereNumber('block')->name('show');
        Route::middleware('permission:reservations.edit')->group(function () {
            Route::get('/yeni', [BlockController::class, 'create'])->name('create');
            Route::post('/', [BlockController::class, 'store'])->name('store');
            Route::get('/{block}/duzenle', [BlockController::class, 'edit'])->whereNumber('block')->name('edit');
            Route::put('/{block}', [BlockController::class, 'update'])->whereNumber('block')->name('update');
            Route::post('/{block}/rezervasyonlar', [BlockController::class, 'pickUp'])->whereNumber('block')->name('pick-up');
            Route::post('/{block}/islem', [BlockController::class, 'bulk'])->whereNumber('block')->name('bulk');
            Route::put('/{block}/kota', [BlockController::class, 'inventory'])->whereNumber('block')->name('inventory');
        });
    });

    // Rezervasyon seçenekleri (Alt+O): uyari | not | ozel | ikram | transfer | provizyon | guvence
    Route::post('/rezervasyon/{reservation}/secenek/{kind}', [\App\Http\Controllers\Reservations\ReservationOptionsController::class, 'store'])->whereNumber('reservation')
        ->whereIn('kind', ['alert', 'note', 'special', 'amenity', 'transport', 'authorization', 'deposit'])->middleware('permission:reservations.edit')->name('reservations.options.store');
    Route::post('/rezervasyon/{reservation}/secenek/{kind}/{id}', [\App\Http\Controllers\Reservations\ReservationOptionsController::class, 'update'])->whereNumber(['reservation', 'id'])
        ->whereIn('kind', ['alert', 'note', 'special', 'amenity', 'transport', 'authorization', 'deposit'])->middleware('permission:reservations.edit')->name('reservations.options.update');
    Route::post('/rezervasyon/{reservation}/depozito', [DepositController::class, 'store'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.deposits.store');
    Route::post('/rezervasyon/{reservation}/depozito/{deposit}', [DepositController::class, 'status'])->whereNumber(['reservation', 'deposit'])->middleware('permission:reservations.edit')->name('reservations.deposits.status');
    Route::post('/rezervasyon/{reservation}/envanter', [ReservationItemController::class, 'store'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.items.store');
    Route::delete('/rezervasyon/{reservation}/envanter/{item}', [ReservationItemController::class, 'destroy'])->whereNumber(['reservation', 'item'])->middleware('permission:reservations.edit')->name('reservations.items.destroy');
    Route::get('/raporlar', [ReportController::class, 'index'])->name('reports.index');   // yetki rapor grubuna göre denetçide
    Route::get('/ayarlar/degisiklik-kaydi', [AuditLogController::class, 'index'])->middleware('permission:setup.audit')->name('setup.audit');
    Route::middleware('permission:setup.options')->prefix('ayarlar/fidelio-aktarim')->name('setup.fidelio-sync')->group(function () {
        Route::get('/', [FidelioSyncController::class, 'index'])->name('');
        Route::post('/', [FidelioSyncController::class, 'save'])->name('.save');
        Route::post('/test', [FidelioSyncController::class, 'test'])->name('.test');
        Route::post('/plan', [FidelioSyncController::class, 'plan'])->name('.plan');
        Route::post('/aktar', [FidelioSyncController::class, 'run'])->name('.run');
        Route::post('/yeniden', [FidelioSyncController::class, 'reset'])->name('.reset');
        Route::post('/bakiyeler', [FidelioSyncController::class, 'balances'])->name('.balances');
    });
    // Geçiş Merkezi (docs/18-gecis-merkezi.md) ve mutabakat
    Route::middleware('permission:setup.migration')->prefix('ayarlar/gecis-merkezi')->name('setup.migration')->group(function () {
        Route::get('/', [MigrationCenterController::class, 'index'])->name('');
        Route::post('/kip', [MigrationCenterController::class, 'mode'])->name('.mode');
        Route::post('/moduller', [MigrationCenterController::class, 'modules'])->name('.modules');
        Route::post('/denetle', [MigrationCenterController::class, 'check'])->name('.check');
        Route::post('/esitle', [MigrationCenterController::class, 'live'])->name('.live');
        Route::post('/adim', [MigrationCenterController::class, 'addStep'])->name('.step');
        Route::post('/adim/{id}', [MigrationCenterController::class, 'toggle'])->whereNumber('id')->name('.toggle');
        Route::delete('/adim/{id}', [MigrationCenterController::class, 'deleteStep'])->whereNumber('id')->name('.step.delete');
        Route::get('/degisiklikler', [MigrationCenterController::class, 'changes'])->name('.changes');
    });
    Route::get('/mutabakat', [ReconciliationController::class, 'index'])->middleware('permission:migration.reconcile')->name('migration.reconciliation');
    Route::get('/ayarlar/servisler', [ServicesController::class, 'index'])->middleware('permission:setup.options')->name('setup.services');
    Route::get('/ayarlar/genel', [GlobalSettingsController::class, 'edit'])->middleware('permission:setup.options')->name('setup.global');
    Route::post('/ayarlar/genel/{tab}', [GlobalSettingsController::class, 'update'])->where('tab', '[a-z_]+')->middleware('permission:setup.options')->name('setup.global.update');
    Route::middleware('permission:setup.options')->prefix('ayarlar/zamanlanmis-gorevler')->name('setup.tasks.')->group(function () {
        Route::get('/', [ScheduledTaskController::class, 'index'])->name('index');
        Route::get('/yeni', [ScheduledTaskController::class, 'create'])->name('create');
        Route::post('/', [ScheduledTaskController::class, 'store'])->name('store');
        Route::get('/{id}/duzenle', [ScheduledTaskController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [ScheduledTaskController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/{id}', [ScheduledTaskController::class, 'destroy'])->whereNumber('id')->name('destroy');
        Route::post('/{id}/calistir', [ScheduledTaskController::class, 'execute'])->whereNumber('id')->name('execute');
        Route::get('/{id}/calisma/{run}/{file}', [ScheduledTaskController::class, 'download'])->whereNumber(['id', 'run', 'file'])->name('download');
    });
    Route::middleware('permission:setup.interfaces')->prefix('ayarlar/simphony')->name('setup.simphony')->group(function () {
        Route::get('/', [SimphonyController::class, 'index'])->name('');
        Route::post('/', [SimphonyController::class, 'update'])->name('.update');
        Route::post('/oku', [SimphonyController::class, 'read'])->name('.read');
    });
    Route::middleware('permission:setup.interfaces')->prefix('ayarlar/arayuzler')->name('setup.pbx')->group(function () {
        Route::get('/', [PbxController::class, 'index'])->name('');
        Route::post('/{id}', [PbxController::class, 'update'])->whereNumber('id')->name('.update');
        Route::post('/{id}/esitle', [PbxController::class, 'resync'])->whereNumber('id')->name('.resync');
        Route::post('/{id}/oda', [PbxController::class, 'room'])->whereNumber('id')->name('.room');
    });
    Route::get('/ayarlar/giris-ekrani', [LoginScreenController::class, 'edit'])->middleware('permission:setup.options')->name('setup.login-screen');
    Route::post('/ayarlar/giris-ekrani', [LoginScreenController::class, 'update'])->middleware('permission:setup.options')->name('setup.login-screen.update');
    // Ayar tanımları: fiyat kategorileri, sezonlar, paketler (setup.rates); departman kodu grupları, vergiler, ödeme türleri (setup.transaction_codes)
    Route::middleware('permission:setup.rates')->prefix('ayarlar')->name('setup.')->group(function () {
        Route::get('/fiyat-kategorileri', [CatalogController::class, 'categories'])->name('categories.index');
        Route::post('/fiyat-kategorileri', [CatalogController::class, 'saveCategory'])->name('categories.store');
        Route::put('/fiyat-kategorileri/{id}', [CatalogController::class, 'saveCategory'])->whereNumber('id')->name('categories.update');
        Route::delete('/fiyat-kategorileri/{id}', [CatalogController::class, 'deleteCategory'])->whereNumber('id')->name('categories.destroy');
        Route::get('/sezonlar', [CatalogController::class, 'seasons'])->name('seasons.index');
        Route::post('/sezonlar', [CatalogController::class, 'saveSeason'])->name('seasons.store');
        Route::put('/sezonlar/{id}', [CatalogController::class, 'saveSeason'])->whereNumber('id')->name('seasons.update');
        Route::delete('/sezonlar/{id}', [CatalogController::class, 'deleteSeason'])->whereNumber('id')->name('seasons.destroy');
        Route::post('/sezonlar/{id}/tarihler', [CatalogController::class, 'addSeasonDates'])->whereNumber('id')->name('seasons.dates.store');
        Route::delete('/sezonlar/{id}/tarihler/{range}', [CatalogController::class, 'deleteSeasonDates'])->whereNumber(['id', 'range'])->name('seasons.dates.destroy');
        Route::get('/paketler', [PackageController::class, 'index'])->name('packages.index');
        Route::post('/paketler', [PackageController::class, 'save'])->name('packages.store');
        Route::put('/paketler/{id}', [PackageController::class, 'save'])->whereNumber('id')->name('packages.update');
        Route::delete('/paketler/{id}', [PackageController::class, 'destroy'])->whereNumber('id')->name('packages.destroy');
        Route::post('/paketler/{id}/elemanlar', [PackageController::class, 'saveElement'])->whereNumber('id')->name('packages.elements.store');
        Route::put('/paketler/{id}/elemanlar/{element}', [PackageController::class, 'saveElement'])->whereNumber(['id', 'element'])->name('packages.elements.update');
        Route::delete('/paketler/{id}/elemanlar/{element}', [PackageController::class, 'deleteElement'])->whereNumber(['id', 'element'])->name('packages.elements.destroy');
    });
    Route::middleware('permission:setup.options')->prefix('ayarlar/kodlar')->name('setup.')->group(function () {
        Route::get('/{key?}', [CodeTableController::class, 'index'])->where('key', '[a-z_]+')->name('codes');
        Route::post('/{key}', [CodeTableController::class, 'save'])->where('key', '[a-z_]+')->name('codes.store');
        Route::put('/{key}/{id}', [CodeTableController::class, 'save'])->where('key', '[a-z_]+')->whereNumber('id')->name('codes.update');
        Route::delete('/{key}/{id}', [CodeTableController::class, 'destroy'])->where('key', '[a-z_]+')->whereNumber('id')->name('codes.destroy');
    });
    Route::middleware('permission:setup.transaction_codes')->prefix('ayarlar')->name('setup.')->group(function () {
        Route::get('/departman-gruplari', [CatalogController::class, 'groups'])->name('groups.index');
        Route::post('/departman-gruplari', [CatalogController::class, 'saveGroup'])->name('groups.store');
        Route::put('/departman-gruplari/{id}', [CatalogController::class, 'saveGroup'])->whereNumber('id')->name('groups.update');
        Route::delete('/departman-gruplari/{id}', [CatalogController::class, 'deleteGroup'])->whereNumber('id')->name('groups.destroy');
        Route::get('/vergiler', [CatalogController::class, 'taxes'])->name('taxes.index');
        Route::post('/vergiler', [CatalogController::class, 'saveTax'])->name('taxes.store');
        Route::put('/vergiler/{id}', [CatalogController::class, 'saveTax'])->whereNumber('id')->name('taxes.update');
        Route::delete('/vergiler/{id}', [CatalogController::class, 'deleteTax'])->whereNumber('id')->name('taxes.destroy');
        Route::get('/odeme-turleri', [CatalogController::class, 'paymentTypes'])->name('payment-types.index');
        Route::put('/odeme-turleri/{id}', [CatalogController::class, 'savePaymentType'])->whereNumber('id')->name('payment-types.update');
    });
    Route::middleware('permission:setup.rooms')->prefix('ayarlar/oda-tipleri')->name('setup.room-types.')->group(function () {
        Route::get('/', [RoomTypeController::class, 'index'])->name('index');
        Route::post('/', [RoomTypeController::class, 'store'])->name('store');
        Route::put('/{type}', [RoomTypeController::class, 'update'])->whereNumber('type')->name('update');
        Route::delete('/{type}', [RoomTypeController::class, 'destroy'])->whereNumber('type')->name('destroy');
    });
    Route::middleware('permission:setup.rooms')->prefix('ayarlar/odalar')->name('setup.rooms.')->group(function () {
        Route::get('/', [RoomController::class, 'index'])->name('index');
        Route::get('/yeni', [RoomController::class, 'create'])->name('create');
        Route::post('/', [RoomController::class, 'store'])->name('store');
        Route::get('/{room}', [RoomController::class, 'edit'])->whereNumber('room')->name('edit');
        Route::put('/{room}', [RoomController::class, 'update'])->whereNumber('room')->name('update');
        Route::delete('/{room}', [RoomController::class, 'destroy'])->whereNumber('room')->name('destroy');
    });
    Route::middleware('permission:setup.options')->prefix('ayarlar/envanter')->name('setup.items.')->group(function () {
        Route::get('/', [ItemController::class, 'index'])->name('index');
        Route::post('/', [ItemController::class, 'store'])->name('store');
        Route::put('/{item}', [ItemController::class, 'update'])->whereNumber('item')->name('update');
        Route::delete('/{item}', [ItemController::class, 'destroy'])->whereNumber('item')->name('destroy');
    });
    Route::post('/rezervasyon/{reservation}/sabit-ucret', [FixedChargeController::class, 'store'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.fixed-charges.store');
    Route::delete('/rezervasyon/{reservation}/sabit-ucret/{charge}', [FixedChargeController::class, 'destroy'])->whereNumber(['reservation', 'charge'])->middleware('permission:reservations.edit')->name('reservations.fixed-charges.destroy');
    Route::post('/rezervasyon/{reservation}/pansiyon', [MealPlanController::class, 'change'])->whereNumber('reservation')->middleware('permission:reservations.edit')->name('reservations.board');
    Route::get('/ogun-sayilari', [MealPlanController::class, 'forecast'])->middleware('permission:reservations.view')->name('meal-plan.forecast');

    // Front Desk → Queue Rooms
    Route::middleware('permission:reservations.view')->group(function () {
        Route::get('/bekleyen-odalar', [QueueController::class, 'index'])->name('queue.index');
        Route::post('/rezervasyon/{reservation}/kuyruk', [QueueController::class, 'add'])->whereNumber('reservation')->name('queue.add');
        Route::delete('/rezervasyon/{reservation}/kuyruk', [QueueController::class, 'remove'])->whereNumber('reservation')->name('queue.remove');
    });

    // Front Desk → Lost & Found
    Route::middleware('permission:front_office.lost_found')->prefix('kayip-esya')->name('lost-found.')->group(function () {
        Route::get('/', [LostFoundController::class, 'index'])->name('index');
        Route::get('/yeni/{kind}', [LostFoundController::class, 'create'])->whereIn('kind', ['lost', 'found'])->name('create');
        Route::post('/yeni/{kind}', [LostFoundController::class, 'store'])->whereIn('kind', ['lost', 'found'])->name('store');
        Route::post('/eslestir', [LostFoundController::class, 'match'])->name('match');
        Route::get('/{item}', [LostFoundController::class, 'show'])->whereNumber('item')->name('show');
        Route::get('/{item}/duzenle', [LostFoundController::class, 'edit'])->whereNumber('item')->name('edit');
        Route::put('/{item}', [LostFoundController::class, 'update'])->whereNumber('item')->name('update');
        Route::delete('/{item}', [LostFoundController::class, 'destroy'])->whereNumber('item')->name('destroy');
        Route::post('/{item}/ayir', [LostFoundController::class, 'unmatch'])->whereNumber('item')->name('unmatch');
        Route::post('/{item}/kapat', [LostFoundController::class, 'resolve'])->whereNumber('item')->name('resolve');
        Route::post('/{item}/not', [LostFoundController::class, 'note'])->whereNumber('item')->name('note');
    });

    // Ön Büro → New Financial Account (PM hesabı)
    Route::middleware('permission:cashiering.ar')->prefix('cari')->name('ar.')->group(function () {
        Route::get('/', [ArController::class, 'index'])->name('index');
        Route::get('/yeni', [ArController::class, 'create'])->name('create');
        Route::post('/', [ArController::class, 'store'])->name('store');
        Route::get('/{id}', [ArController::class, 'show'])->whereNumber('id')->name('show');
        Route::get('/{id}/duzenle', [ArController::class, 'edit'])->whereNumber('id')->name('edit');
        Route::put('/{id}', [ArController::class, 'update'])->whereNumber('id')->name('update');
        Route::post('/{id}/tahsilat', [ArController::class, 'payment'])->whereNumber('id')->name('payment');
        Route::post('/{id}/tahsilat/{payment}/iptal', [ArController::class, 'reversePayment'])->whereNumber(['id', 'payment'])->name('payment.reverse');
        Route::post('/{id}/borc', [ArController::class, 'charge'])->whereNumber('id')->name('charge');
        Route::get('/{id}/ekstre', [ArController::class, 'statement'])->whereNumber('id')->name('statement');
        Route::post('/{id}/ekstre/gonder', [ArController::class, 'mailStatement'])->whereNumber('id')->name('statement.mail');
        Route::get('/{id}/hatirlatma', [ArController::class, 'reminder'])->whereNumber('id')->name('reminder');
    });
    Route::middleware('permission:cashiering.accounts')->prefix('hesaplar')->name('accounts.')->group(function () {
        Route::get('/yeni', [FinancialAccountController::class, 'create'])->name('create');
        Route::post('/', [FinancialAccountController::class, 'store'])->name('store');
        Route::get('/{folio}/duzenle', [FinancialAccountController::class, 'edit'])->name('edit');
        Route::put('/{folio}', [FinancialAccountController::class, 'update'])->name('update');
    });

    // Ayarlar → Rate Management → Fiyat kodları (Fidelio Rates / Rate Edit)
    Route::middleware('permission:setup.rates')->prefix('ayarlar/fiyat-kodlari')->name('setup.rates.')->group(function () {
        Route::get('/', [RateCodeController::class, 'index'])->name('index');
        Route::get('/yeni', [RateCodeController::class, 'create'])->name('create');
        Route::post('/', [RateCodeController::class, 'store'])->name('store');
        Route::get('/{rate}/ozet', [RateCodeController::class, 'summary'])->name('summary');
        Route::get('/{rate}/duzenle', [RateCodeController::class, 'edit'])->name('edit');
        Route::post('/{rate}/kopyala', [RateCodeController::class, 'copy'])->name('copy');
        Route::put('/{rate}', [RateCodeController::class, 'update'])->name('update');
        Route::delete('/{rate}', [RateCodeController::class, 'destroy'])->name('destroy');
        Route::get('/{rate}/detay/yeni', [RateCodeController::class, 'detailCreate'])->name('details.create');
        Route::post('/{rate}/detay', [RateCodeController::class, 'detailStore'])->name('details.store');
        Route::get('/{rate}/detay/{detail}/duzenle', [RateCodeController::class, 'detailEdit'])->name('details.edit');
        Route::get('/{rate}/detay/{detail}/kopyala', [RateCodeController::class, 'detailCopy'])->name('details.copy');
        Route::put('/{rate}/detay/{detail}', [RateCodeController::class, 'detailUpdate'])->name('details.update');
        Route::delete('/{rate}/detay/{detail}', [RateCodeController::class, 'detailDestroy'])->name('details.destroy');
    });

    // Ayarlar → Kasa → Döviz kurları (Fidelio Exchange Rates)
    Route::middleware('permission:setup.exchange_rates')->prefix('ayarlar/doviz-kurlari')->name('setup.exchange.')->group(function () {
        Route::get('/', [ExchangeRateController::class, 'index'])->name('index');
        Route::post('/cek', [ExchangeRateController::class, 'fetch'])->name('fetch');
        Route::put('/kaynak', [ExchangeRateController::class, 'source'])->name('source');
        Route::get('/{currency}/duzenle', [ExchangeRateController::class, 'edit'])->where('currency', '[A-Z]{3}')->name('edit');
        Route::put('/{currency}', [ExchangeRateController::class, 'update'])->where('currency', '[A-Z]{3}')->name('update');
    });

    // Ayarlar → Rezervasyon seçenekleri (Fidelio Global Settings → Reservation)
    Route::middleware('permission:setup.options')->group(function () {
        Route::get('/ayarlar/rezervasyon-secenekleri', [ReservationOptionsController::class, 'edit'])->name('setup.options.reservation');
        Route::put('/ayarlar/rezervasyon-secenekleri', [ReservationOptionsController::class, 'update'])->name('setup.options.reservation.update');
    });

    // Ayarlar → Sistem → Kullanıcılar ve Roller
    Route::middleware('permission:setup.users')->prefix('ayarlar')->group(function () {
        Route::get('/kullanicilar', [UserController::class, 'index'])->name('setup.users.index');
        Route::get('/kullanicilar/yeni', [UserController::class, 'create'])->name('setup.users.create');
        Route::post('/kullanicilar', [UserController::class, 'store'])->name('setup.users.store');
        Route::get('/kullanicilar/{user}/duzenle', [UserController::class, 'edit'])->name('setup.users.edit');
        Route::put('/kullanicilar/{user}', [UserController::class, 'update'])->name('setup.users.update');
        Route::post('/kullanicilar/{user}/sifre', [UserController::class, 'resetPassword'])->name('setup.users.password');
        Route::post('/kullanicilar/{user}/kilit-ac', [UserController::class, 'unlock'])->middleware('permission:setup.users.unlock')->name('setup.users.unlock');
        Route::get('/roller', [RoleController::class, 'index'])->name('setup.roles.index');
        Route::get('/roller/yeni', [RoleController::class, 'create'])->name('setup.roles.create');
        Route::post('/roller', [RoleController::class, 'store'])->name('setup.roles.store');
        Route::get('/roller/{role}/duzenle', [RoleController::class, 'edit'])->whereNumber('role')->name('setup.roles.edit');
        Route::get('/roller/{role}/kopyala', [RoleController::class, 'copy'])->whereNumber('role')->name('setup.roles.copy');
        Route::put('/roller/{role}', [RoleController::class, 'update'])->whereNumber('role')->name('setup.roles.update');
        Route::delete('/roller/{role}', [RoleController::class, 'destroy'])->whereNumber('role')->name('setup.roles.destroy');
    });

    // Ayarlar → Kasa → Departman Kodları
    Route::middleware('permission:setup.transaction_codes')->prefix('ayarlar/departman-kodlari')->name('setup.transaction-codes.')->group(function () {
        Route::get('/', [TransactionCodeController::class, 'index'])->name('index');
        Route::get('/yeni', [TransactionCodeController::class, 'create'])->name('create');
        Route::post('/', [TransactionCodeController::class, 'store'])->name('store');
        Route::get('/{code}/duzenle', [TransactionCodeController::class, 'edit'])->name('edit');
        Route::get('/{code}/kopyala', [TransactionCodeController::class, 'copy'])->name('copy');
        Route::put('/{code}', [TransactionCodeController::class, 'update'])->name('update');
        Route::delete('/{code}', [TransactionCodeController::class, 'destroy'])->name('destroy');
        Route::post('/{code}/tasi/{direction}', [TransactionCodeController::class, 'move'])->whereIn('direction', ['up', 'down'])->name('move');
    });

    // Kasa → Folyo (Billing)
    // Cashiering → Posting (toplu hızlı kayıt) ve Passer By
    Route::middleware(['permission:cashiering.billing', 'permission:cashiering.post'])->prefix('kasa-islem')->name('cashiering.')->group(function () {
        Route::get('/kayit', [QuickPostingController::class, 'index'])->name('posting');
        Route::post('/kayit', [QuickPostingController::class, 'store'])->name('posting.store');
        Route::get('/passer-by', [QuickPostingController::class, 'passerBy'])->name('passer-by');
        Route::post('/passer-by', [QuickPostingController::class, 'openPasserBy'])->name('passer-by.store');
    });
    Route::middleware('permission:cashiering.billing')->prefix('folyo')->name('billing.')->group(function () {
        Route::get('/rezervasyon/{reservation}', [BillingController::class, 'reservation'])->name('reservation');
        Route::get('/hesap/{folio}', [BillingController::class, 'account'])->name('account');
        Route::post('/kayit', [BillingController::class, 'post'])->middleware('permission:cashiering.post')->name('post');
        Route::post('/odeme', [BillingController::class, 'payment'])->middleware('permission:cashiering.post')->name('payment');
        Route::post('/kayit/{posting}/duzelt', [BillingController::class, 'correct'])->middleware('permission:cashiering.reverse')->name('correct');
        Route::post('/kayit/{posting}/aktar', [BillingController::class, 'transfer'])->middleware('permission:cashiering.post')->name('transfer');
        Route::post('/hesap/{folio}/kapat', [QuickPostingController::class, 'closeAccount'])->middleware('permission:cashiering.post')->name('close-account');
        Route::post('/rezervasyon/{reservation}/cikis', [BillingController::class, 'checkOut'])->middleware('permission:reservations.checkout')->name('check-out');
        Route::get('/{folio}/yazdir', [InvoiceController::class, 'folio'])->whereNumber('folio')->name('print');
        Route::post('/{folio}/fatura', [InvoiceController::class, 'issue'])->whereNumber('folio')->middleware('permission:cashiering.post')->name('invoice');
    });
    Route::post('/fatura/{invoice}/iade', [InvoiceController::class, 'credit'])->whereNumber('invoice')->middleware('permission:cashiering.credit_bill')->name('invoices.credit');
    Route::post('/fatura/{invoice}/yazdirildi', [InvoiceController::class, 'printed'])->whereNumber('invoice')->middleware('permission:cashiering.billing')->name('invoices.printed');
    Route::get('/fatura/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice')->middleware('permission:cashiering.billing')->name('invoices.show');

    // Cashiering → Close Cashier
    Route::middleware('permission:cashiering.post')->prefix('kasa')->name('cashier.')->group(function () {
        Route::get('/', [CashierController::class, 'index'])->name('index');
        Route::post('/kapat', [CashierController::class, 'close'])->name('close');
        Route::get('/vardiya/{shift}', [CashierController::class, 'report'])->whereNumber('shift')->name('report');
        Route::get('/depozito/{movement}/makbuz', [CashMovementController::class, 'depositReceipt'])->whereNumber('movement')
            ->middleware('permission:reservations.security_deposit')->name('deposit.receipt');   // SORU-11b
        // Döviz bozdurma ve kasa devri (docs/19-kasa-hareketleri.md)
        Route::middleware('permission:cashiering.exchange')->group(function () {
            Route::post('/doviz', [CashMovementController::class, 'exchange'])->name('exchange');
            Route::get('/doviz/{exchange}/makbuz', [CashMovementController::class, 'receipt'])->whereNumber('exchange')->name('exchange.receipt');
        });
        Route::middleware('permission:cashiering.cash_transfer')->group(function () {
            Route::post('/devir', [CashMovementController::class, 'transfer'])->name('transfer');
            Route::post('/devir/{transfer}/teslim', [CashMovementController::class, 'receive'])->whereNumber('transfer')->name('transfer.receive');
            Route::post('/devir/{transfer}/iptal', [CashMovementController::class, 'cancel'])->whereNumber('transfer')->name('transfer.cancel');
        });
    });
});
