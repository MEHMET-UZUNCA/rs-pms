<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Güvenlik G-7: tarayıcının CSP ihlal bildirimi (Report-Only kipi) loga yazılır — CSP uygulanmadan önce hangi ekranın neyi kullandığı
 * görülür. Oturum ve CSRF gerekmez (tarayıcı kendisi gönderir); IP başına sınırlı. Adreslerden sorgu dizesi atılır (kişisel veri olmasın).
 */
class CspReportController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $body = json_decode((string) $request->getContent(), true);
        $report = is_array($body) ? ($body['csp-report'] ?? $body[0]['body'] ?? $body) : [];
        $url = fn ($v) => Str::limit((string) strtok((string) $v, '?#'), 200, '');
        Log::warning('CSP ihlali', [
            'page' => $url($report['document-uri'] ?? $report['documentURL'] ?? ''),
            'directive' => Str::limit((string) ($report['violated-directive'] ?? $report['effectiveDirective'] ?? ''), 60, ''),
            'blocked' => $url($report['blocked-uri'] ?? $report['blockedURL'] ?? ''),
            'source' => $url($report['source-file'] ?? $report['sourceFile'] ?? ''),
            'line' => (int) ($report['line-number'] ?? $report['lineNumber'] ?? 0),
        ]);

        return response()->noContent();
    }
}
