<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Sync\Connection\JdbcTransport;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Fidelio aktarımı → Bağlantı (docs/06 §6.6): Oracle JDBC (varsayılan; sunucu, port, servis adı / SID, kullanıcı, şifre, şema) ya
 * da ODBC (DSN, karakter kümesi). Şifre şifreli saklanır, ekrana geri yazılmaz, boş bırakılırsa korunur. Sunucu / port / ad sıkı denetlenir
 * (JDBC URL'sine enjeksiyon olmaz; köprü aynı denetimi yeniden yapar). "Bağlantıyı dene" isteği sıraya girer, zamanlayıcı çalıştırır.
 */
class FidelioConnectionController extends Controller
{
    public function index(FidelioSyncService $sync, FidelioRequests $requests): View
    {
        $p = app(Property::class);
        $settings = $sync->settings($p->id);
        $last = $requests->lastFinished($p->id, 'test');

        return view('setup.fidelio-connection', [
            'settings' => $settings,
            'last' => $last,
            'lastResult' => $last ? (array) json_decode((string) $last->result, true) : [],
            'pending' => $requests->recent($p->id, 20)->first(fn ($r) => $r->kind === 'test' && in_array($r->status, ['queued', 'running'], true)),
            'heartbeat' => $settings['heartbeat_at'] && Carbon::parse($settings['heartbeat_at'])->gt(now()->subMinutes(FidelioSyncService::HEARTBEAT_MINUTES)),
        ]);
    }

    public function save(Request $request, FidelioSyncService $sync): RedirectResponse
    {
        $jdbc = $request->input('driver', 'jdbc') === 'jdbc';
        $data = $request->validate([
            'driver' => ['required', Rule::in(['jdbc', 'odbc'])],
            'host' => [$jdbc ? 'required' : 'nullable', 'string', 'max:253', 'regex:'.JdbcTransport::HOST],
            'port' => [$jdbc ? 'required' : 'nullable', 'integer', 'between:1,65535'],
            'service' => [$jdbc ? 'required' : 'nullable', 'string', 'max:128', 'regex:'.JdbcTransport::SERVICE],
            'service_form' => ['required', Rule::in(JdbcTransport::FORMS)],
            'username' => [$jdbc ? 'required' : 'nullable', 'string', 'max:128', 'regex:'.JdbcTransport::USER],
            'password' => ['nullable', 'string', 'max:200'],
            'schema' => ['nullable', 'string', 'max:30', 'regex:/^\w*$/'],
            'dsn' => [$jdbc ? 'nullable' : 'required', 'string', 'max:500'],
            'encoding' => ['nullable', Rule::in(['auto', 'UTF-8', 'Windows-1254'])],
        ], [], collect(['driver', 'host', 'port', 'service', 'service_form', 'username', 'password', 'schema', 'dsn', 'encoding'])
            ->mapWithKeys(fn ($f) => [$f => __('pms.fidelio_sync.'.$f)])->all());
        $data['port'] = (int) ($data['port'] ?? 1521) ?: 1521;
        $data['encoding'] ??= 'auto';
        if ($jdbc) {
            unset($data['dsn'], $data['encoding']);   // ODBC alanları yalnız ODBC seçiliyken değişir
        }
        $sync->save(app(Property::class)->id, $data, $request->user()?->id);

        return redirect()->route('setup.fidelio-sync.connection')->with('status', __('pms.fidelio_sync.connection_saved'));
    }
}
