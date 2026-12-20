<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * H2-12: sağlık denetimi `/up`. Laravel'in hazır sayfası dışarıdan CDN (Tailwind) yüklüyordu; CSP engelliyordu. Düz metin, dış kaynak yok:
 * veritabanı yanıt verir ve DiagnosingHealth dinleyicileri hata atmazsa 200 "OK", yoksa 503 "FAIL" (bakım modunda Laravel zaten 503 döner).
 * Oturum / çerez yok (web ara katman grubu dışında).
 */
class HealthController
{
    public function __invoke(): Response
    {
        try {
            DB::select('SELECT 1');
            Event::dispatch(new DiagnosingHealth);
        } catch (\Throwable $e) {
            Log::warning('Sağlık denetimi başarısız: '.$e->getMessage());

            return response("FAIL\n", 503, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
        }

        return response("OK\n", 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
