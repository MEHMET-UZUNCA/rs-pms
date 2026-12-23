<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ApiClientService;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireApiScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Ayarlar → Arayüzler ve aktarım → Web API anahtarları (H2-11): liste (kapsam, sınır, bitiş, son kullanım), yeni anahtar, ad / sınır
 * değişikliği, iptal. Anahtar yalnız açıldıktan sonraki ilk sayfada görünür (oturumda şifreli ve tek seferlik; sayfa önbelleğe alınmaz).
 */
class ApiClientController extends Controller
{
    public function __construct(private readonly ApiClientService $service) {}

    public function index(Request $request): Response
    {
        $rows = DB::table('pms_api_clients')->where('property_id', $this->p())->orderByDesc('is_active')->orderBy('name')->orderBy('id')->get()
            ->each(function ($c) {
                $c->scope_list = RequireApiScope::scopes($c);
                $c->state = ! $c->is_active ? 'revoked' : ($c->expires_at && $c->expires_at <= now()->toDateTimeString() ? 'expired' : 'active');
            });
        $current = $request->query('id') ? $rows->where('state', '!=', 'revoked')->firstWhere('id', (int) $request->query('id')) : null;
        $token = session('api_token') ? Crypt::decryptString(session('api_token')) : null;

        return response()->view('setup.api-clients', ['rows' => $rows, 'current' => $current, 'token' => $token])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, [
            'scopes' => ['required', 'array'], 'scopes.*' => [Rule::in(ApiClientService::SCOPES)],
            'days' => ['required', 'integer', 'between:0,'.ApiClientService::MAX_DAYS],
        ]);
        $made = $this->service->create($this->p(), $data['name'], $data['scopes'], (int) $data['days'], $this->limits($data));

        return redirect()->route('setup.api-clients.index')->with('status', __('pms.api_clients.created', ['name' => $data['name']]))
            ->with('api_token', Crypt::encryptString($made['token']));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $client = $this->client($id);
        abort_unless((bool) $client->is_active, 404);
        $data = $this->validated($request);
        $this->service->update($client, ['name' => $data['name']] + $this->limits($data));

        return redirect()->route('setup.api-clients.index')->with('status', __('pms.common.saved', ['name' => $data['name']]));
    }

    public function revoke(int $id): RedirectResponse
    {
        $client = $this->client($id);
        $this->service->revoke($client);

        return redirect()->route('setup.api-clients.index')->with('status', __('pms.api_clients.revoked', ['name' => $client->name]));
    }

    /** @param array<string, mixed> $extra */
    private function validated(Request $request, array $extra = []): array
    {
        $limit = ['nullable', 'integer', 'between:1,'.ApiClientService::MAX_PER_MINUTE];

        return $request->validate(['name' => ['required', 'string', 'max:100'], 'read_per_minute' => $limit, 'write_per_minute' => $limit] + $extra, [], [
            'name' => __('pms.common.name'), 'scopes' => __('pms.api_clients.scope'), 'scopes.*' => __('pms.api_clients.scope'), 'days' => __('pms.api_clients.days'),
            'read_per_minute' => __('pms.api_clients.read'), 'write_per_minute' => __('pms.api_clients.write')]);
    }

    /** @return array{read_per_minute: ?int, write_per_minute: ?int} */
    private function limits(array $data): array
    {
        return array_map(fn ($v) => $v === null ? null : (int) $v, ['read_per_minute' => $data['read_per_minute'] ?? null, 'write_per_minute' => $data['write_per_minute'] ?? null]);
    }

    private function client(int $id): object
    {
        return DB::table('pms_api_clients')->where('property_id', $this->p())->where('id', $id)->first() ?? abort(404);
    }

    private function p(): int
    {
        return app(Property::class)->id;
    }
}
