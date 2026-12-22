<?php

namespace App\Domain\Migration\Center;

use App\Domain\Migration\Daily\FidelioDailyService;
use App\Domain\Core\Models\Property;
use App\Domain\Reports\ScheduledTaskService;
use App\Support\Audit\Audit;
use App\Support\Heartbeat;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Geçiş Merkezi ekranının verisi: modül durumları, ön koşullar, geçiş gecesi kontrol listesi ve mutabakat e-postası görevi.
 */
class MigrationCenter
{
    /** Geçiş gecesi adımları (şablon); tesis ilk açtığında kendi listesine kopyalanır, sonra düzenlenebilir. */
    public const CHECKLIST = ['last_audit', 'final_sync', 'balances', 'business_date', 'reconciliation_clean', 'pos_switch', 'parallel_off', 'interfaces_live'];

    /** Eski PMS'in (Fidelio) son kapanan gününün saklandığı ayar: Fidelio dilim aktarımı okudukça yazar (FidelioSyncService::KEY). */
    private const LEGACY_STATE = 'fidelio.sync';

    public const RECON_TASK = 'migration_reconciliation';

    /**
     * Şu an odanın boşalmasını bekleyen rezervasyon sayısı: son başarılı canlı eşitleme turunda "oda dolu" görülenler, rezervasyon başına
     * bir kez. Beklemenin ne zaman başladığına bakılmaz. Tur sürerken ya da son tur hatalıysa önceki başarılı turdan bir eşitleme aralığı
     * geriye bakılır (sayaç turlar arasında 0'a düşmez); oda boşalınca kayıt sonraki turda sayımdan çıkar.
     */
    public function waiting(int $propertyId): int
    {
        $live = MigrationSettings::state($propertyId, 'live_sync');
        $run = $live['last_run_at'] ?? null;
        $ok = $live['last_ok_at'] ?? null;
        $since = $run && $ok && $ok >= $run ? Carbon::parse($run)
            : ($ok ? Carbon::parse($ok) : now())->subMinutes(max(1, (int) MigrationSettings::for($propertyId)->get('live_sync', 'every_minutes')));

        return DB::table('pms_migration_changes')->where('property_id', $propertyId)->where('result', 'waiting')
            ->whereRaw('COALESCE(last_seen_at, created_at) >= ?', [$since->toDateTimeString()])->distinct()->count('legacy_id');
    }

    /**
     * Ön koşullar. Kaynağa bağlantı denemesi yalnız $deep ile (ekrandaki "Denetle" düğmesi) yapılır.
     *
     * @return list<array{key: string, ok: ?bool, detail: string}>
     */
    public function prerequisites(int $propertyId, bool $deep): array
    {
        $settings = MigrationSettings::for($propertyId);
        $checks = SourceRegistry::pms($settings->pmsSource())->prerequisites($propertyId, $deep);
        $pos = SourceRegistry::posInterface($propertyId);
        if ($pos && ($pos->source ?? null) === 'ifc8_log') {
            $dir = (string) $pos->log_path;
            $ok = $dir !== '' && is_dir($dir) && is_readable($dir);
            $checks[] = ['key' => 'ifc8_folder', 'ok' => $ok, 'detail' => $dir === '' ? __('pms.migration.no_folder') : ($ok ? $dir : __('pms.simphony.err_folder', ['path' => $dir]))];
        } else {
            $checks[] = ['key' => 'ifc8_folder', 'ok' => null, 'detail' => __('pms.migration.not_ifc8')];
        }
        // Giriş sınırı / kilit ve görev kilitleri ortak önbellek ister: "array" her istekte sıfırlanır
        $driver = (string) config('cache.stores.'.config('cache.default').'.driver', config('cache.default'));
        $shared = ! in_array($driver, ['array', 'null'], true);
        $checks[] = ['key' => 'shared_cache', 'ok' => $shared, 'detail' => __($shared ? 'pms.migration.cache_ok' : 'pms.migration.cache_bad', ['driver' => $driver])];
        $beat = Heartbeat::last('scheduler');
        $checks[] = ['key' => 'scheduler', 'ok' => $beat && $beat->gt(now()->subMinutes(3)),
            'detail' => $beat ? __('pms.migration.last_beat', ['at' => $beat->format('d.m.Y H:i')]) : __('pms.migration.never')];

        return $checks;
    }

    /**
     * Modül başına durum: running / stopped / error / off, son çalışma, son hata, sayaç.
     *
     * @return array<string, array{state: string, last: ?string, error: ?string, counter: ?string}>
     */
    public function statuses(int $propertyId): array
    {
        $s = MigrationSettings::for($propertyId);
        $adapter = SourceRegistry::pms($s->pmsSource());
        $out = [];
        $state = fn (bool $enabled, ?string $error, ?string $last, int $withinMinutes) => ! $enabled ? 'off'
            : ($error ? 'error' : ($last && strtotime($last) >= now()->subMinutes($withinMinutes)->getTimestamp() ? 'running' : 'stopped'));
        $since = now()->subMinutes(10);

        // Profil / rezervasyon parti aktarımı (yeniden eskiye, varlık başına imleç)
        $transfer = $adapter->transfer($propertyId);
        $cursors = DB::table('pms_fidelio_sync_cursors')->where('property_id', $propertyId)->get();
        $failed = $cursors->first(fn ($c) => $c->status === 'paused' || $c->failures_in_row > 0)?->last_error;
        $last = $cursors->max('last_run_at');
        $out['transfer'] = ['state' => $state($transfer['enabled'] && $s->shadow(), $failed, $last, max(30, $transfer['every_minutes'] * 3)), 'last' => $last, 'error' => $failed,
            'counter' => __('pms.migration.counter_batches', ['count' => number_format((int) $cursors->sum('processed'), 0, ',', '.'),
                'done' => $cursors->where('status', 'done')->count(), 'all' => $cursors->count()])];

        // Canlı eşitleme
        $live = MigrationSettings::state($propertyId, 'live_sync');
        $error = ($live['last_error'] ?? null) && ($live['last_error_at'] ?? '') >= ($live['last_ok_at'] ?? '') ? $live['last_error'] : null;
        $out['live_sync'] = ['state' => $state($s->active('live_sync'), $error, $live['last_ok_at'] ?? null, max(5, (int) $s->get('live_sync', 'every_minutes') * 3)),
            'last' => $live['last_run_at'] ?? null, 'error' => $error,
            'counter' => __('pms.migration.counter_changes', ['applied' => DB::table('pms_migration_changes')->where('property_id', $propertyId)->where('created_at', '>=', $since)->where('result', 'applied')->count(),
                'kept' => DB::table('pms_migration_changes')->where('property_id', $propertyId)->where('created_at', '>=', $since)->where('result', 'kept_manual')->count(),
                'failed' => DB::table('pms_migration_changes')->where('property_id', $propertyId)->where('created_at', '>=', $since)->where('result', 'failed')->count()])
                // "Oda dolu": hata değil, oda boşalmayı bekleyen kayıt (her turda yeniden denenir; rezervasyon başına bir kez)
                .(($waiting = $this->waiting($propertyId))
                    ? ' · '.__('pms.migration.counter_waiting', ['count' => $waiting]) : '')];

        // POS: IFC8 log ve folyoya yazma
        $pos = SourceRegistry::posInterface($propertyId);
        $ifc8 = $pos && ($pos->source ?? null) === 'ifc8_log';
        $out['ifc8'] = ['state' => $state($ifc8 && (bool) $pos->is_active, $ifc8 ? ($pos->log_error ?? null) : null, $ifc8 ? ($pos->log_last_read_at ?? null) : null, 5),
            'last' => $ifc8 ? ($pos->log_last_read_at ?? null) : null, 'error' => $ifc8 ? ($pos->log_error ?? null) : null,
            'counter' => __('pms.migration.counter_checks', ['count' => $pos ? DB::table('pms_pos_postings')->where('interface_id', $pos->id)->where('created_at', '>=', $since)->count() : 0])];
        $lastPost = DB::table('pms_postings')->where('property_id', $propertyId)->where('source', 'simphony')->max('created_at');
        // Paralel dönemde anahtar açık olsa da yazılmaz (MigrationSettings::holdsInterfaceCharges): durum "kapalı"
        $out['post_to_folio'] = ['state' => $state($ifc8 && (bool) $pos->is_active && (bool) ($pos->log_post_to_folio ?? false) && ! $s->holdsInterfaceCharges(), null, $lastPost, 24 * 60), 'last' => $lastPost, 'error' => null,
            'counter' => __('pms.migration.counter_postings', ['count' => DB::table('pms_postings')->where('property_id', $propertyId)->where('source', 'simphony')->where('created_at', '>=', $since)->count()])];

        // Sessiz kanallar: son 24 saatte gönderilmeyen mesaj
        foreach (MigrationSettings::CHANNELS as $ch) {
            $count = in_array($ch, ['pbx', 'tv'], true) ? DB::table('pms_pbx_messages as m')->join('pms_pbx_interfaces as i', 'i.id', '=', 'm.pbx_interface_id')
                ->where('i.property_id', $propertyId)->where('i.kind', $ch)->where('m.status', 'suppressed')->where('m.created_at', '>=', now()->subDay())->count() : null;
            $out['silence_'.$ch] = ['state' => $s->silenced($ch) ? 'running' : 'off', 'last' => null, 'error' => null,
                'counter' => $count !== null ? __('pms.migration.counter_suppressed', ['count' => $count]) : null];
        }

        // Fidelio günlük toplamları: gece okuması bir gün içinde bitmiş olmalı
        $daily = FidelioDailyService::state($propertyId);
        $request = DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('kind', 'daily')->whereIn('status', ['done', 'failed'])->orderByDesc('id')->first(['status', 'error']);
        $error = $request?->status === 'failed' ? $request->error : ($daily['definition_errors'][0] ?? null);
        $out['fidelio_daily'] = ['state' => $state($s->active('fidelio_daily'), $error, $daily['read_at'], 26 * 60), 'last' => $daily['read_at'], 'error' => $error, 'counter' => null];

        $audit = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('status', 'completed')->orderByDesc('business_date')->first(['business_date', 'finished_at']);
        $out['night_audit'] = ['state' => $s->nightAuditAllowed() ? 'running' : 'off', 'last' => $audit->finished_at ?? null, 'error' => null,
            'counter' => $audit ? __('pms.migration.counter_audit', ['date' => Carbon::parse($audit->business_date)->format('d.m.Y')]) : null];

        $task = DB::table('pms_scheduled_tasks')->where('property_id', $propertyId)->where('report', self::RECON_TASK)->first();
        $out['recon_email'] = ['state' => $state((bool) ($task->is_active ?? false), ($task->last_status ?? null) === 'error' ? __('pms.migration.task_failed') : null, $task->last_run_at ?? null, 26 * 60),
            'last' => $task->last_run_at ?? null, 'error' => ($task->last_status ?? null) === 'error' ? __('pms.migration.task_failed') : null,
            'counter' => $task && $task->next_run_at ? __('pms.migration.counter_next', ['at' => Carbon::parse($task->next_run_at)->format('d.m.Y H:i')]) : null];

        return $out;
    }

    /** @return Collection<int, object> tesisin listesi (yoksa şablondan kopyalanır) */
    public function checklist(int $propertyId)
    {
        $existing = DB::table('pms_migration_checklist')->where('property_id', $propertyId)->whereNotNull('step_key')->pluck('sort', 'step_key');
        if (! DB::table('pms_migration_checklist')->where('property_id', $propertyId)->exists()) {
            foreach (self::CHECKLIST as $i => $step) {
                DB::table('pms_migration_checklist')->insert(['property_id' => $propertyId, 'sort' => ($i + 1) * 10, 'step_key' => $step, 'created_at' => now(), 'updated_at' => now()]);
            }
        } else {
            // Şablona sonradan eklenen adım (ör. "iş günü eşit") daha önce kopyalanmış listeye önceki adımın hemen arkasına eklenir
            $previous = 0;
            foreach (self::CHECKLIST as $step) {
                if (! isset($existing[$step])) {
                    DB::table('pms_migration_checklist')->insert(['property_id' => $propertyId, 'sort' => $previous + 5, 'step_key' => $step, 'created_at' => now(), 'updated_at' => now()]);
                    $existing[$step] = $previous + 5;
                }
                $previous = (int) $existing[$step];
            }
        }

        return DB::table('pms_migration_checklist as c')->leftJoin('pms_users as u', 'u.id', '=', 'c.done_by')->where('c.property_id', $propertyId)
            ->orderBy('c.sort')->orderBy('c.id')->get(['c.*', 'u.username']);
    }

    /** Eski PMS'in açık iş günü (son kapanan gün + 1, Y-m-d); aktarım henüz okumadıysa null. */
    public static function legacyOpenDay(int $propertyId): ?string
    {
        $state = json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::LEGACY_STATE)->value('value'), true);
        $closed = is_array($state) ? ($state['fidelio_closed_date'] ?? null) : null;

        return $closed ? Carbon::parse($closed)->addDay()->toDateString() : null;
    }

    public function toggle(int $propertyId, int $id, ?int $userId, ?string $note): void
    {
        $row = DB::table('pms_migration_checklist')->where('property_id', $propertyId)->where('id', $id)->first() ?? abort(404);
        $done = $row->done_at === null;
        DB::table('pms_migration_checklist')->where('id', $id)->update(['done_at' => $done ? now() : null, 'done_by' => $done ? $userId : null,
            'note' => $note !== null && $note !== '' ? $note : $row->note, 'updated_at' => now()]);
        Audit::record('settings', $propertyId, 'updated', ['checklist.'.($row->step_key ?? $row->id) => $row->done_at ? 'done' : 'open'],
            ['checklist.'.($row->step_key ?? $row->id) => $done ? 'done' : 'open'], MigrationSettings::KEY, $propertyId);
    }

    /**
     * Mutabakat e-postası: Zamanlanmış görevler'de "Geçiş mutabakatı" görevi (günlük, verilen saatte, alıcılara). Modül kapanınca görev durur.
     */
    public function syncReconTask(int $propertyId, ?int $userId): void
    {
        $s = MigrationSettings::for($propertyId);
        $task = DB::table('pms_scheduled_tasks')->where('property_id', $propertyId)->where('report', self::RECON_TASK)->first();
        $active = $s->active('recon_email') && trim((string) $s->get('recon_email', 'recipients')) !== '';
        $values = ['recipients' => (string) $s->get('recon_email', 'recipients'), 'run_time' => (string) $s->get('recon_email', 'run_time'), 'is_active' => $active,
            'rhythm' => 'daily', 'date_mode' => 'yesterday', 'format' => 'html', 'destination' => 'email', 'updated_at' => now()];
        try {
            $next = app(ScheduledTaskService::class)->nextRun((object) array_merge((array) ($task ?? []), $values, ['property_id' => $propertyId, 'weekdays' => null, 'month_day' => null, 'next_run_at' => null]),
                Property::query()->findOrFail($propertyId));
            $values['next_run_at'] = $active ? $next : null;
        } catch (Throwable) {
            $values['next_run_at'] = null;
        }
        if ($task) {
            DB::table('pms_scheduled_tasks')->where('id', $task->id)->update($values);
        } elseif ($active) {
            DB::table('pms_scheduled_tasks')->insert($values + ['property_id' => $propertyId, 'name' => __('pms.recon.title'), 'report' => self::RECON_TASK,
                'subject' => __('pms.recon.title'), 'created_by' => $userId, 'created_at' => now()]);
        }
    }
}
