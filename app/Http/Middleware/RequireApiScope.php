<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Web API anahtarının kapsamı (pms_api_clients.scopes, virgüllü): "web" (web sitesi: oda tipi, fiyat, müsaitlik, rezervasyon),
 * "rooms" (oda otomasyonu / KNX: servis işaretleri). Boş kapsam = "web" (kapsamdan önce açılmış anahtarlar).
 */
class RequireApiScope
{
    /** @return list<string> */
    public static function scopes(?object $client): array
    {
        $scopes = array_values(array_filter(array_map('trim', explode(',', (string) ($client->scopes ?? '')))));

        return $scopes ?: ['web'];
    }

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        if (! in_array($scope, self::scopes(AuthenticateApiClient::client($request)), true)) {
            return response()->json(['error' => 'forbidden', 'message' => 'This API key is not allowed to use this endpoint.'], 403);
        }

        return $next($request);
    }
}
