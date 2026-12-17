<?php

namespace App\Support\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Web API hata gövdesi tek biçimde: {"error": "<kod>", "message": "..."}; alan hatalarında ek olarak "errors" (alan → iletiler).
 * Laravel'in varsayılan 422 / 404 / 429 gövdeleri /api/* altında bu biçime çevrilir (docs/11 §11.4).
 * Güvenlik (tester bulgusu): APP_DEBUG açık olsa bile /api/* altında iz (trace), dosya yolu ya da istisna sınıfı dönmez; beklenmeyen
 * hata genel bir 500 iletisiyle döner, ayrıntı yalnız log'a gider (Laravel render'dan önce report eder).
 */
final class ApiErrors
{
    public const CODES = [401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 409 => 'conflict',
        422 => 'validation', 429 => 'too_many_requests', 503 => 'unavailable'];

    public static function render(Throwable $e): ?JsonResponse
    {
        if ($e instanceof ValidationException) {
            return response()->json(['error' => 'validation', 'message' => $e->getMessage(), 'errors' => $e->errors()], $e->status);
        }
        if ($e instanceof AuthenticationException) {
            return response()->json(['error' => 'unauthorized', 'message' => 'Missing or invalid API key.'], 401);
        }
        if ($e instanceof HttpExceptionInterface && isset(self::CODES[$e->getStatusCode()])) {
            $status = $e->getStatusCode();
            $message = $e->getMessage() !== '' && ! str_contains($e->getMessage(), '\\') ? $e->getMessage() : (JsonResponse::$statusTexts[$status] ?? 'Error');

            return response()->json(['error' => self::CODES[$status], 'message' => $message], $status, $e->getHeaders());
        }
        if ($e instanceof HttpResponseException) {   // hazır cevap (ör. denetleyicinin kendi JSON'u) olduğu gibi döner
            return null;
        }
        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return response()->json(['error' => $status >= 500 ? 'server_error' : 'error', 'message' => JsonResponse::$statusTexts[$status] ?? 'Error'], $status, $e->getHeaders());
        }

        return response()->json(['error' => 'server_error', 'message' => 'Server error.'], 500);
    }
}
