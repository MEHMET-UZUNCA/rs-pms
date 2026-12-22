<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Form hatayla geri dönünce tarih alanı kullanıcının yazdığı biçimde (21.12.2026) gelsin. Denetleyiciler tarihi doğrulamadan önce
 * isteğe ISO (2026-12-21) ya da çözülemezse 'x' olarak yazar (BusinessDateInput); geri dönüşte eski girdi o değeri taşıyordu.
 * Bu katman isteğin ilk hâlini tutar; eski girdide ISO tarihe / 'x'e çevrilmiş metin alanı varsa yazılanı geri koyar.
 */
class KeepTypedDateInput
{
    private const CONVERTED = '/^(\d{4}-\d{2}-\d{2}|x)$/';

    public function handle(Request $request, Closure $next): Response
    {
        $typed = in_array($request->method(), ['POST', 'PUT', 'PATCH'], true) && ! $request->isJson() ? $request->request->all() : [];
        $response = $next($request);
        if ($typed && $request->hasSession() && is_array($old = $request->session()->get('_old_input'))) {
            $changed = false;
            foreach ($old as $key => $value) {
                $raw = $typed[$key] ?? null;
                if (is_string($value) && is_string($raw) && $raw !== $value && preg_match(self::CONVERTED, $value)) {
                    $old[$key] = $raw;
                    $changed = true;
                }
            }
            if ($changed) {
                $request->session()->flash('_old_input', $old);
            }
        }

        return $response;
    }
}
