<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\MigrationCenter;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\NegotiatedRateImport;
use App\Domain\Migration\Center\SourceRegistry;
use App\Domain\Migration\LegacyCodeBackfill;
use App\Domain\Migration\LegacyMissingCodes;
use App\Domain\Migration\Sync\Connection\ConnectionCheck;
use App\Domain\Migration\Sync\FidelioRequests;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Geçiş Merkezi (docs/18-gecis-merkezi.md): eski PMS'ten geçişin kipi, kaynakları, modülleri, durumları, ön koşulları ve
 * geçiş gecesi kontrol listesi — tesis başına. Yetki setup.migration.
 */
class MigrationCenterController extends Controller
{
    public function __construct(private readonly MigrationCenter $center) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $settings = MigrationSettings::for($p->id);
        $adapter = SourceRegistry::pms($settings->pmsSource());
        $checks = session('migration_checks') ?? $this->center->prerequisites($p->id, false);

        return view('setup.migration.index', [
            'settings' => $settings, 'adapter' => $adapter, 'transfer' => $adapter->transfer($p->id), 'pos' => SourceRegistry::posInterface($p->id),
            'statuses' => $this->center->statuses($p->id), 'checks' => $checks, 'checklist' => $this->center->checklist($p->id),
            // Kurulacak bileşenler (CLI'nin son denetimi + zamanlayıcı nabzı + son bağlantı denemesi)
            'components' => $settings->pmsSource() === 'fidelio_suite8' ? app(ConnectionCheck::class)->panel($p->id) : null,
            // Eksik kodlar (aktarımın gördüğü, RS PMS'te olmayan; açılan / elle tanımlanan düşer)
            'missingCodes' => $settings->pmsSource() === 'fidelio_suite8' ? LegacyMissingCodes::pending($p->id) : null,
            'backfill' => $settings->pmsSource() === 'fidelio_suite8' ? LegacyCodeBackfill::state($p->id) : null,
            'changes' => DB::table('pms_migration_changes')->where('property_id', $p->id)->orderByDesc('id')->limit(8)->get(),
            // "Arayüzler canlı" adımında: santral / TV'ye dolu odaları yeniden gönder (paralel dönemde susturulanlar)
            'interfaces' => DB::table('pms_pbx_interfaces')->where('property_id', $p->id)->where('is_active', true)->orderBy('id')->get(['id', 'name', 'kind']),
        ]);
    }

    public function mode(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate(['mode' => ['required', Rule::in(MigrationSettings::MODES)], 'pms_source' => ['required', Rule::in(array_keys(SourceRegistry::PMS))],
            'pos_source' => ['nullable', Rule::in(array_keys(SourceRegistry::POS))]]);
        $pos = SourceRegistry::posInterface($p->id);
        $source = SourceRegistry::POS[$data['pos_source'] ?? ''] ?? null;
        if ($pos && $source && $source !== $pos->source && in_array('relay', [$source, $pos->source], true)) {
            return back()->withInput()->with('error', __('pms.simphony.err_relay_here'));   // adresler ve canlı bağlantı denetimi o ekranda
        }
        $settings = MigrationSettings::for($p->id);
        $changed = $settings->update(['mode' => $data['mode'], 'pms_source' => $data['pms_source']], $request->user()->id);
        if ($pos && ! empty($data['pos_source']) && ($pos->source ?? 'direct') !== SourceRegistry::POS[$data['pos_source']]) {
            DB::table('pms_pos_interfaces')->where('id', $pos->id)->update(['source' => SourceRegistry::POS[$data['pos_source']], 'updated_at' => now()]);
            Audit::record('settings', $p->id, 'updated', ['pos_source' => $pos->source ?? 'direct'], ['pos_source' => SourceRegistry::POS[$data['pos_source']]], MigrationSettings::KEY, $p->id);
            $changed[] = 'pos_source';
        }
        $this->center->syncReconTask($p->id, $request->user()->id);

        return back()->with('status', $changed ? __('pms.migration.saved') : __('pms.migration.unchanged'));
    }

    public function modules(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate([
            'transfer_enabled' => ['boolean'], 'transfer_every' => ['required', 'integer', 'min:1', 'max:1440'],
            'live_enabled' => ['boolean'], 'live_every' => ['required', 'integer', 'min:1', 'max:1440'], 'live_days' => ['required', 'integer', 'min:0', 'max:30'],
            'ifc8_enabled' => ['boolean'], 'folio_enabled' => ['boolean'],
            'silence' => ['array'], 'silence.*' => ['boolean'],
            'audit_enabled' => ['boolean'], 'daily_enabled' => ['boolean'],
            'recon_enabled' => ['boolean'], 'recon_recipients' => ['nullable', 'string', 'max:1000'], 'recon_time' => ['required', 'date_format:H:i'],
        ]);
        if (! empty($data['recon_enabled']) && ! $this->emails((string) ($data['recon_recipients'] ?? ''))) {
            return back()->withInput()->with('error', __('pms.migration.err_recipients'));
        }
        $settings = MigrationSettings::for($p->id);
        $adapter = SourceRegistry::pms($settings->pmsSource());
        $userId = $request->user()->id;
        $modules = [
            'live_sync' => ['enabled' => (bool) ($data['live_enabled'] ?? false), 'every_minutes' => (int) $data['live_every'], 'days_ahead' => (int) $data['live_days']],
            'fidelio_daily' => ['enabled' => (bool) ($data['daily_enabled'] ?? false)],
            'night_audit' => ['enabled' => (bool) ($data['audit_enabled'] ?? false)],
            'recon_email' => ['enabled' => (bool) ($data['recon_enabled'] ?? false), 'recipients' => (string) ($data['recon_recipients'] ?? ''), 'run_time' => $data['recon_time']],
        ];
        foreach (MigrationSettings::CHANNELS as $ch) {
            $modules['silence_'.$ch] = ['enabled' => (bool) ($data['silence'][$ch] ?? false)];
        }
        $changed = $settings->update(['modules' => $modules], $userId);

        $transfer = $adapter->transfer($p->id);
        if ($transfer['enabled'] !== (bool) ($data['transfer_enabled'] ?? false) || $transfer['every_minutes'] !== (int) $data['transfer_every']) {
            $adapter->setTransfer($p->id, (bool) ($data['transfer_enabled'] ?? false), (int) $data['transfer_every'], $userId);
            $changed[] = 'transfer';
        }
        $pos = SourceRegistry::posInterface($p->id);
        if ($pos && ($pos->source ?? null) === 'ifc8_log') {
            $new = ['is_active' => (bool) ($data['ifc8_enabled'] ?? false), 'log_post_to_folio' => (bool) ($data['folio_enabled'] ?? false)];
            $old = ['is_active' => (bool) $pos->is_active, 'log_post_to_folio' => (bool) $pos->log_post_to_folio];
            if ($new !== $old) {
                DB::table('pms_pos_interfaces')->where('id', $pos->id)->update($new + ['updated_at' => now()]);
                Audit::record('settings', $p->id, 'updated', $old, $new, 'pos.ifc8', $p->id);
                $changed[] = 'ifc8';
            }
        }
        $this->center->syncReconTask($p->id, $userId);

        return back()->with('status', $changed ? __('pms.migration.saved') : __('pms.migration.unchanged'));
    }

    /**
     * Şimdi denetle: kurulacak bileşenler (Java, Oracle sürücüsü, köprü) ve Fidelio bağlantısı CLI'de denetlenir: istek sıraya girer, zamanlayıcı
     * sonucu yazar (web süreci Java çalıştırmaz, Fidelio'ya bağlanmaz). Diğer ön koşullar hemen yenilenir.
     */
    public function check(Request $request, FidelioRequests $requests): RedirectResponse
    {
        $p = app(Property::class);
        $status = null;
        if (MigrationSettings::for($p->id)->pmsSource() === 'fidelio_suite8') {
            $r = $requests->queue($p->id, 'components', null, $request->user()?->id);
            $status = __($r->duplicate ? 'pms.fidelio_sync.already_queued' : 'pms.migration.comp.queued');
        }

        return back()->with('migration_checks', $this->center->prerequisites($p->id, true))->with('status', $status);
    }

    /** Eksik kodu açar (fiyat / kaynak / pazar / VIP; LegacyMissingCodes): Fidelio açıklamasıyla, "Fidelio'dan açıldı" işaretli. */
    public function openMissing(Request $request, int $id): RedirectResponse
    {
        $p = app(Property::class);
        $code = (string) DB::table('pms_legacy_missing_codes')->where('property_id', $p->id)->where('id', $id)->value('code');
        try {
            LegacyMissingCodes::open($p->id, $id, $request->user()?->id);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', __('pms.migration.missing.failed', ['code' => $code, 'error' => $e->getMessage()]));
        }
        LegacyCodeBackfill::check($p->id, false, $request->user()?->id);   // önceden aktarılmış kayıtlar zamanlayıcıyla parti parti tamamlanır

        return back()->with('status', __('pms.migration.missing.opened', ['code' => $code]));
    }

    public function openAllMissing(Request $request): RedirectResponse
    {
        $r = LegacyMissingCodes::openAll(app(Property::class)->id, $request->user()?->id);
        LegacyCodeBackfill::check(app(Property::class)->id, false, $request->user()?->id);
        $back = back()->with('status', __('pms.migration.missing.opened_all', ['count' => count($r['opened'])]));
        if ($r['failed']) {
            $back->with('error', collect($r['failed'])->map(fn ($e, $c) => __('pms.migration.missing.failed', ['code' => $c, 'error' => $e]))->implode(' '));
        }

        return $back;
    }

    /** Önceden aktarılmış kayıtları çözülmüş bütün kodlarla baştan tara (LegacyCodeBackfill; tarama zamanlayıcıda, istekte değil). */
    public function backfillMissing(Request $request): RedirectResponse
    {
        $s = LegacyCodeBackfill::check(app(Property::class)->id, true, $request->user()?->id);

        return back()->with('status', __($s['status'] === 'running' ? 'pms.migration.missing.backfill.queued' : 'pms.migration.missing.backfill.nothing'));
    }

    /** Şimdi eşitle: web isteği Fidelio okumaz; istek sıraya girer, zamanlayıcı ayrı süreçte kesin sınırla çalıştırır (docs/06 §6.6). */
    public function live(Request $request, FidelioRequests $requests): RedirectResponse
    {
        $p = app(Property::class);
        if (! MigrationSettings::for($p->id)->shadow()) {
            return back()->with('error', __('pms.migration.err_mode'));
        }
        $r = $requests->queue($p->id, 'live', null, $request->user()->id);

        return back()->with('status', __($r->duplicate ? 'pms.fidelio_sync.already_queued' : 'pms.fidelio_sync.queued'));
    }

    /** SORU-12: anlaşmalı fiyatlar eski PMS'in CSV dışa aktarımından (profil eski no, fiyat kodu, başlangıç, bitiş, sıra). */
    public function negotiatedRates(Request $request, NegotiatedRateImport $import): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:5120']], [], ['file' => __('pms.migration.neg_file')]);
        $r = DB::transaction(fn () => $import->run(app(Property::class)->id, $request->file('file')->getRealPath(), $request->user()->id));
        $back = back()->with('status', __('pms.migration.neg_done', ['imported' => $r['imported'], 'updated' => $r['updated'], 'skipped' => count($r['skipped'])]));

        return $r['skipped'] ? $back->with('error', implode(' · ', array_slice($r['skipped'], 0, 30)).(count($r['skipped']) > 30 ? ' …' : '')) : $back;
    }

    public function toggle(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:300']]);
        $this->center->toggle(app(Property::class)->id, $id, $request->user()->id, $data['note'] ?? null);

        return back();
    }

    public function addStep(Request $request): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate(['title' => ['required', 'string', 'max:200']]);
        $this->center->checklist($p->id);
        DB::table('pms_migration_checklist')->insert(['property_id' => $p->id, 'sort' => (int) DB::table('pms_migration_checklist')->where('property_id', $p->id)->max('sort') + 10,
            'title' => $data['title'], 'created_at' => now(), 'updated_at' => now()]);

        return back()->with('status', __('pms.migration.step_added'));
    }

    public function deleteStep(int $id): RedirectResponse
    {
        $p = app(Property::class)->id;
        DeletedRows::record('migration_step', $id, $p, DB::table('pms_migration_checklist')->where('property_id', $p)->where('id', $id)) ?: abort(404);

        return back()->with('status', __('pms.migration.step_deleted'));
    }

    /** Değişiklik kaydı: eski PMS'ten gelen her değişiklik (alan, eski → yeni, sonuç). */
    public function changes(Request $request): View
    {
        $p = app(Property::class);
        $result = in_array($request->query('result'), ['applied', 'kept_manual', 'failed', 'waiting'], true) ? $request->query('result') : null;
        $search = trim((string) $request->query('q', ''));
        $rows = DB::table('pms_migration_changes as c')->leftJoin('pms_reservations as r', 'r.id', '=', 'c.reservation_id')->leftJoin('pms_profiles as pr', 'pr.id', '=', 'r.profile_id')
            ->where('c.property_id', $p->id)->when($result, fn ($q) => $q->where('c.result', $result))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => Like::contains(Like::prefix($w, 'c.legacy_id', $search), 'pr.display_name', $search, 'or')))
            ->select('c.*', 'pr.display_name')->orderByDesc('c.id')->paginate(100)->withQueryString();

        return view('setup.migration.changes', ['rows' => $rows, 'result' => $result, 'search' => $search,
            // Bekleyen: son 24 saatte başlayan değil, şu an süren (tekrarlar aynı satırda kalır, created_at eskir)
            'counts' => DB::table('pms_migration_changes')->where('property_id', $p->id)->where('created_at', '>=', now()->subDay())
                ->selectRaw('result, COUNT(*) AS n')->groupBy('result')->pluck('n', 'result')->put('waiting', app(MigrationCenter::class)->waiting($p->id))]);
    }

    /** @return list<string> */
    private function emails(string $list): array
    {
        $items = array_filter(array_map('trim', preg_split('/[,;\s]+/', $list) ?: []));

        return $items && count(array_filter($items, fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))) === count($items) ? array_values($items) : [];
    }
}
