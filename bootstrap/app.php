<?php

use App\Http\Middleware\EnsureActiveSession;
use App\Http\Middleware\NormalizeAmountInput;
use App\Http\Middleware\RequirePasswordChange;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetCurrentProperty;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        // H2-12: sağlık denetimi kendi denetçimizle (düz metin, dış kaynak yok; web grubu dışında, oturumsuz)
        then: fn () => \Illuminate\Support\Facades\Route::get('/up', \App\Http\Controllers\HealthController::class)->name('health'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['property' => SetCurrentProperty::class, 'permission' => RequirePermission::class]);
        $middleware->redirectGuestsTo(fn (Request $request) => \App\Support\Http\SessionNotice::loginUrl($request));   // QA bh: "oturum sona erdi" iletisi
        $middleware->append(SecurityHeaders::class);
        $middleware->api(prepend: [\App\Http\Middleware\RejectInvalidJson::class]);   // bozuk JSON gövde → 400 invalid_json
        $middleware->web(append: [\App\Http\Middleware\TranslateLegacyQuery::class, EnsureActiveSession::class, SetLocale::class, RequirePasswordChange::class, NormalizeAmountInput::class, \App\Http\Middleware\KeepTypedDateInput::class, \App\Http\Middleware\KeepFlashOnBackgroundRequest::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Web API hataları tek biçimde: {error, message[, errors]} (docs/11 §11.4)
        $exceptions->render(fn (\Throwable $e, Request $request) => $request->is('api/*') ? \App\Support\Http\ApiErrors::render($e) : null);
        // QA bh: süresi dolmuş form (419) boş hata sayfası yerine giriş ekranına / aynı sayfaya iletiyle döner
        $exceptions->render(fn (\Symfony\Component\HttpKernel\Exception\HttpException $e, Request $request) => $e->getStatusCode() === 419 && ! $request->expectsJson()
            ? \App\Support\Http\SessionNotice::expiredForm($request) : null);
    })->create();
