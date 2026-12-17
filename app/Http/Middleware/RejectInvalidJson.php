<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Web API: Content-Type JSON olup gövdesi çözülemeyen istek 400 {"error": "invalid_json"} alır (docs/11 §11.4). Yoksa Laravel bozuk
 * gövdeyi boş sayar ve istemci yanıltıcı "alan zorunlu" (422) hataları görürdü. Gövde bir JSON nesnesi / dizisi olmalıdır.
 */
class RejectInvalidJson
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isJson() && ! in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $content = trim((string) $request->getContent());
            if ($content !== '') {
                $decoded = json_decode($content, true);
                $error = json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : (is_array($decoded) ? null : 'The body must be a JSON object.');
                if ($error !== null) {
                    return response()->json(['error' => 'invalid_json', 'message' => 'Request body is not valid JSON: '.$error], 400);
                }
            }
        }

        return $next($request);
    }
}
