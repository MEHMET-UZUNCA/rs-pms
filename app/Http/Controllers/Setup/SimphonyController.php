<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Pos\Simphony\Ifc8LogImporter;
use App\Domain\Pos\Simphony\RelayStatus;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Simphony (POS): veri kaynağı seçimi — doğrudan (Simphony RS PMS'e TCP ile bağlanır, pms:simphony-listen) ya da IFC8 log klasörü
 * (Fidelio canlıyken IFC8'in yazdığı M87POS_SPH_IFC1_*.RTF okunur, pms:simphony-ifc8-import) ya da aktarıcı (Simphony → RS PMS → IFC8;
 * scripts/simphony-aktarici.php, §4.8). Durum, klasör kontrolü ve son çekler.
 * docs/04-simphony.md §4.7.
 */
class SimphonyController extends Controller
{
    public const SOURCES = ['direct', 'ifc8_log', 'relay'];

    public function index(): View
    {
        $p = app(Property::class);
        $i = $this->interface($p->id);
        $folder = null;
        if ($i->log_path) {
            $dir = rtrim($i->log_path, '/\\');
            $files = is_dir($dir) && is_readable($dir) ? (glob($dir.'/'.($i->log_pattern ?: 'M87POS_SPH_IFC*.RTF')) ?: []) : [];
            usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
            $folder = ['ok' => is_dir($dir) && is_readable($dir), 'count' => count($files),
                'latest' => $files ? ['name' => basename($files[0]), 'size' => filesize($files[0]), 'time' => filemtime($files[0])] : null];
        }
        $today = $p->current_business_date->toDateString();

        return view('setup.simphony', [
            'i' => $i, 'folder' => $folder, 'relayLive' => RelayStatus::live(), 'relayHealth' => RelayStatus::health($i),
            'totals' => DB::table('pms_pos_postings')->where('interface_id', $i->id)->where('business_date', $today)
                ->selectRaw('status, COUNT(*) as n, SUM(total_amount) as total')->groupBy('status')->get()->keyBy('status'),
            'postings' => DB::table('pms_pos_postings as p')->leftJoin('pms_outlets as o', 'o.id', '=', 'p.outlet_id')->where('p.interface_id', $i->id)
                ->orderByDesc('p.id')->limit(40)->get(['p.*', 'o.name as outlet_name']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $i = $this->interface($p->id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'source' => ['required', Rule::in(self::SOURCES)],
            'listen_host' => ['required', 'string', 'max:100'], 'listen_port' => ['required', 'integer', 'between:1,65535'],
            'allowed_ips' => ['nullable', 'required_if:source,relay', 'string', 'max:500'],
            'relay_host' => ['nullable', 'required_if:source,relay', 'ipv4'], 'relay_port' => ['nullable', 'required_if:source,relay', 'integer', 'between:1,65535'],
            'log_path' => ['nullable', 'required_if:source,ifc8_log', 'string', 'max:500'], 'log_pattern' => ['required', 'string', 'max:100', 'regex:/^[\w.*?\-\[\]]+$/'],
        ], [], ['log_path' => __('pms.simphony.log_path'), 'log_pattern' => __('pms.simphony.log_pattern'),
            'allowed_ips' => __('pms.simphony.allowed_ips'), 'relay_host' => __('pms.simphony.relay_host'), 'relay_port' => __('pms.simphony.relay_port')]);
        $ips = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($data['allowed_ips'] ?? '')))));
        if ($data['source'] === 'relay') {
            if (array_filter($ips, fn ($ip) => ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))) {
                return back()->withInput()->withErrors(['allowed_ips' => __('pms.simphony.err_relay_ips')]);   // ad / ağ aralığı eşleşmez, kasa reddedilirdi
            }
            $own = str_starts_with($data['relay_host'], '127.') || in_array($data['relay_host'], ['0.0.0.0', $data['listen_host'], $request->server('SERVER_ADDR')], true);
            if ($own && (int) $data['relay_port'] === (int) $data['listen_port']) {
                return back()->withInput()->withErrors(['relay_host' => __('pms.simphony.err_relay_loop')]);
            }
        }
        // Kasa şu an aktarıcı üzerinden Fidelio'ya bağlı: bağlantıyı kesecek değişiklik ayrıca onaylanır
        $cuts = $i->source !== $data['source'] || (bool) $i->is_active !== $request->boolean('is_active') || $i->listen_host !== $data['listen_host']
            || (int) $i->listen_port !== (int) $data['listen_port'] || $i->relay_host !== ($data['relay_host'] ?? null) || (int) $i->relay_port !== (int) ($data['relay_port'] ?? 0);
        if ($cuts && ! $request->boolean('relay_cut') && RelayStatus::live()) {
            return back()->withInput()->withErrors(['relay_cut' => __('pms.simphony.err_relay_live')]);
        }
        DB::table('pms_pos_interfaces')->where('id', $i->id)->update(array_merge($data, [
            'allowed_ips' => $ips ? json_encode($ips) : null, 'log_path' => ! empty($data['log_path']) ? rtrim(trim($data['log_path']), '/\\') : null,
            'log_post_to_folio' => $request->boolean('log_post_to_folio'), 'is_active' => $request->boolean('is_active'), 'updated_at' => now(),
        ]));
        $new = $this->interface($p->id);
        $audit = fn (object $r) => ['source' => $r->source, 'is_active' => (bool) $r->is_active, 'listen' => $r->listen_host.':'.$r->listen_port,
            'relay' => $r->relay_host ? $r->relay_host.':'.$r->relay_port : null, 'allowed_ips' => $r->allowed_ips];
        if ($audit($i) !== $audit($new)) {
            Audit::record('settings', $p->id, 'updated', $audit($i), $audit($new), 'pos.simphony', $p->id);
        }
        if (! RelayStatus::configure($new)) {
            return redirect()->route('setup.simphony')->withErrors(['source' => __('pms.simphony.err_relay_config')]);
        }

        return redirect()->route('setup.simphony')->with('status', __('pms.simphony.saved'));
    }

    /** Klasörü hemen okur (zamanlayıcıyı beklemeden). */
    public function read(Ifc8LogImporter $importer): RedirectResponse
    {
        $i = $this->interface(app(Property::class)->id);
        if ($i->source !== 'ifc8_log' || ! $i->log_path) {
            return back()->withErrors(['log_path' => __('pms.simphony.err_not_log')]);
        }
        try {
            $s = $importer->run($i);
        } catch (\Throwable $e) {
            DB::table('pms_pos_interfaces')->where('id', $i->id)->update(['log_error' => Str::limit($e->getMessage(), 250, '')]);

            return back()->withErrors(['log_path' => $e->getMessage()]);
        }

        return redirect()->route('setup.simphony')->with('status', __('pms.simphony.read_done', $s));
    }

    private function interface(int $propertyId): object
    {
        $i = DB::table('pms_pos_interfaces')->where('property_id', $propertyId)->where('system', 'simphony')->orderBy('id')->first();
        if (! $i) {
            DB::table('pms_pos_interfaces')->insert(['property_id' => $propertyId, 'name' => 'Simphony MF_ENH', 'system' => 'simphony', 'protocol' => 'simphony_enhanced',
                'listen_host' => '0.0.0.0', 'listen_port' => 5010, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
            $i = DB::table('pms_pos_interfaces')->where('property_id', $propertyId)->where('system', 'simphony')->orderBy('id')->first();
        }

        return $i;
    }
}
