<?php

namespace App\Support\Http;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Web API hata gövdesi tek biçimde: {"error": "<kod>", "message": "..."}; alan hatalarında ek olarak "errors" (alan → iletiler).
 * Laravel'in varsayılan 422 / 404 / 429 gövdeleri /api/* altında bu biçime çevrilir (docs/11 §11.4). Sunucu hataları (500) Laravel'e kalır.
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

        return null;
    }
}
