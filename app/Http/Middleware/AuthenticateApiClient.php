<?php

namespace App\Http\Middleware;

use App\Domain\Core\Models\Property;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Web API: "Authorization: Bearer <anahtar>" — anahtarın SHA-256 özeti pms_api_clients'ta aranır (etkin ve süresi dolmamış); tesis anahtardan belirlenir. */
class AuthenticateApiClient
{
    /**
     * Anahtarın istemcisi (istekte bir kez okunur). Sayaç (throttle) Laravel'in ara katman sırasında bu sınıftan önce
     * çalışabildiği için oradan da çağrılır (AppServiceProvider: api-read / api-write).
     */
    public static function client(Request $request): ?object
    {
        if (! $request->attributes->has('api_client')) {
            $token = (string) $request->bearerToken();
            $request->attributes->set('api_client', $token !== ''
                ? DB::table('pms_api_clients')->where('token_hash', hash('sha256', $token))->where('is_active', true)
                    ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->first() : null);   // G-5: süresi dolan anahtar geçersiz
        }

        return $request->attributes->get('api_client');
    }

    public function handle(Request $request, Closure $next): Response
    {
        $client = self::client($request);
        if (! $client) {
            return response()->json(['error' => 'unauthorized', 'message' => 'Missing or invalid API key.'], 401);
        }
        DB::table('pms_api_clients')->where('id', $client->id)->update(['last_used_at' => now()]);
        app()->instance(Property::class, Property::query()->findOrFail($client->property_id));
        $request->attributes->set('api_client', $client);

        return $next($request);
    }
}
