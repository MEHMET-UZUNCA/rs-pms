<?php

use App\Http\Controllers\Api\V1\ReservationApiController;
use App\Http\Controllers\Api\V1\RoomServiceFlagApiController;
use App\Http\Controllers\Api\V1\WebController;
use App\Http\Middleware\AuthenticateApiClient;
use App\Http\Middleware\RequireApiScope;
use Illuminate\Support\Facades\Route;

// Web API v1 — otelin web sitesi bilgileri buradan okur (docs/11-web-api.md). Anahtar: php artisan pms:api-client "Web sitesi"
// Okuma ve yazma ayrı sayaçlarla, istemci anahtarına göre sınırlanır (AppServiceProvider: api-read 120/dk, api-write 30/dk; HATA-44)
// Anahtar kapsamı (pms_api_clients.scopes): "web" web sitesi uçları, "rooms" oda otomasyonu (boş = web)
Route::prefix('v1')->middleware([AuthenticateApiClient::class])->group(function () {
    // Oda servis işaretleri (MUR / DND) — oda otomasyonu, KNX ağ geçidi, Node-RED (docs/11-web-api.md §11.6)
    Route::middleware(RequireApiScope::class.':rooms')->group(function () {
        Route::get('/rooms/service-flags', [RoomServiceFlagApiController::class, 'index'])->middleware('throttle:api-read');
        Route::post('/rooms/{room}/service-flags', [RoomServiceFlagApiController::class, 'update'])->middleware('throttle:api-write');
    });
    Route::middleware(RequireApiScope::class.':web')->group(function () {
        Route::middleware('throttle:api-read')->group(function () {
            Route::get('/room-types', [WebController::class, 'roomTypes']);
            Route::get('/rate-codes', [WebController::class, 'rateCodes']);
            Route::get('/availability', [WebController::class, 'availability']);
            Route::get('/reservations/{confirmation}', [ReservationApiController::class, 'show']);
        });
        Route::middleware('throttle:api-write')->group(function () {
            Route::post('/reservations', [ReservationApiController::class, 'store']);
            Route::post('/reservations/{confirmation}/cancel', [ReservationApiController::class, 'cancel']);
        });
    });
});
