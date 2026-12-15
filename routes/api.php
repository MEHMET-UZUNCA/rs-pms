<?php

use App\Http\Controllers\Api\V1\ReservationApiController;
use App\Http\Controllers\Api\V1\WebController;
use App\Http\Middleware\AuthenticateApiClient;
use Illuminate\Support\Facades\Route;

// Web API v1 — otelin web sitesi bilgileri buradan okur (docs/11-web-api.md). Anahtar: php artisan pms:api-client "Web sitesi"
// Okuma ve yazma ayrı sayaçlarla, istemci anahtarına göre sınırlanır (AppServiceProvider: api-read 120/dk, api-write 30/dk; HATA-44)
Route::prefix('v1')->middleware([AuthenticateApiClient::class])->group(function () {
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
