<?php

namespace App\Console\Commands;

use App\Support\Database\FinancialRecordGuard;
use App\Support\DbTimezone;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HATA-142 / denetim 9: uygulama UTC'den otel yerel saatine (config app.timezone) geçerken ESKİ kodun yazdığı zaman damgaları bir kez
 * çevrilir (docs/28 §28.1a; önce yedek). Eski kod metni UTC olarak, veritabanının varsayılan oturumuyla (@@global.time_zone) yazıyordu;
 * yeni kod yerel saati yerel oturumla (DbTimezone) yazar.
 *
 * Kesim anı (cut-over): yeni kodun yazmaya başladığı an. Bundan sonra yazılan satır zaten doğrudur, çevrilmez. Sırası:
 *   --before (otel saati) → yarım kalan çevirmenin kesimi → güncellemenin kaydettiği an → hiçbiri yoksa: karışık veri işareti varsa
 *   REDDEDER (yeni kodun kalp atışı yerel farkla yazılmış, ya da UTC'ye göre gelecekte kayıt var), yoksa bütün satırlar eskidir.
 * Güncellemenin kaydı: scripts/guncelle.sh, eski dinleyiciler durdurulduktan hemen sonra ve site açılmadan (--record-cutover). Canlıda
 *   yapılandırma önbellekli: güncellemeden önce "git pull" yapılsa da yeni kod eski önbellekteki app.timezone (UTC) ile UTC yazar, yerel
 *   saat betiğin optimize adımından sonra başlar. Önbellek yoksa yeni kod çekildiği an yerel yazar: betik o anı (git reflog) verir.
 *   Yalnız eski betik çalışırsa göç 2026_12_27_120000 göç anını kaydeder (yedek yol).
 * Satır kararı yazma saatiyle (updated_at, yoksa created_at; eski oturumla okunan metin, kesimin UTC metniyle karşılaştırılır):
 *   kesimden önce → bütün sütunları çevrilir; sonra → yalnız kesimden önceki created_at çevrilir (oluşturma saati bir kez yazılır).
 *   Yazma saati sütunu olmayan tablo, kesim verilmişse "karar yok" olarak listelenir ve çevrilmez (tahmin edilmez).
 *
 * MySQL / MariaDB TIMESTAMP içeride UTC saklar: varsayılan oturum UTC ise (önerilen) eski anlar zaten doğrudur; yalnız kullanıcının yerel
 * saat olarak girdiği sütunlar (WALL_CLOCK) aynı metinle yeni oturumda yeniden yazılır. Başka dilimde ve SQLite'ta (ve DATETIME
 * sütunlarında) anlar satır satır UTC → yerel çevrilir (yaz / kış doğru). Mali kayıt koruması olan tablo değiştirilemez, uyarılır.
 *
 * Gerçek çalıştırma bakım modunda ve bu projenin servisleri (dinleyiciler, kuyruk, dakikalık işler) dururken yapılır. İlerleme
 * (tablo ve son id) her dilimle AYNI işlemde pms_settings "timezone_shift.progress"e yazılır: yarıda kalırsa yeniden çalıştırma kaldığı
 * yerden devam eder, çevrilmiş satır ikinci kez kaymaz. Bitince "timezone_shift" işareti; sonra komut çalışmaz.
 * --dry-run hiçbir şey yazmaz (yalnız SELECT), otel çalışırken de güvenlidir: tablo tablo taşınacak / kesim sonrası satır sayıları ve
 * birkaç örnek (yalnız id ve saat; kişisel veri yok).
 */
class TimezoneShift extends Command
{
    protected $signature = 'pms:timezone-shift {--from=UTC : Eski uygulama saat dilimi (yalnız UTC)}
        {--before= : Kesim anı, otel saatiyle (ör. "2026-12-20 03:10"; sonunda Z / +00:00 varsa o bölge): bundan sonra yazılan satır çevrilmez}
        {--dry-run : Hiçbir şey yazmadan tablo tablo sayılar ve örnekler}
        {--record-cutover= : (scripts/guncelle.sh) kesim anını kaydet, UTC "Y-m-d H:i:s"}
        {--since= : (--record-cutover ile) bu güncellemenin başladığı an, UTC; göçün bu güncellemede kaydettiği kesimin yerine geçilir}
        {--allow-offset-session : Veritabanında saat dilimi tabloları yokken de çalış (önerilmez)}';

    protected $description = 'Eski UTC zaman damgalarını otel yerel saatine bir kez çevir (HATA-142; önce yedek, bakım modu)';

    /** Kullanıcının yerel saat olarak girdiği (değeri aynı kalan) sütunlar */
    public const WALL_CLOCK = [
        'pms_wakeup_calls' => ['call_at'], 'pms_pbx_calls' => ['call_at'], 'pms_reservation_transports' => ['pickup_at'],
        'pms_events' => ['start_at', 'end_at'], 'pms_event_menus' => ['serve_at'], 'pms_event_tasks' => ['due_at'], 'pms_hk_assignments' => ['due_by'],
    ];

    /** Bu projenin çalışırken veritabanına yazan servisleri (docs/15 §15.9 cron satırları, routes/console.php) */
    public const SERVICES = ['pms:simphony-listen', 'pms:interface-listen', 'queue:work', 'pms:simphony-ifc8-import', 'pms:simphony-relay-import', 'pms:migration-live',
        'pms:fidelio-sync', 'pms:scan-inbox', 'pms:scheduled-tasks'];

    /** Saat değil sayı tutan ya da geçici çerçeve tabloları */
    private const SKIP_TABLES = ['migrations', 'jobs', 'job_batches', 'cache', 'cache_locks', 'sessions'];

    public const MARK = 'timezone_shift';

    public const CUTOVER = 'timezone_shift.cutover';

    public const PROGRESS = 'timezone_shift.progress';

    private const CHUNK = 500;

    private bool $mysql = false;

    public function handle(): int
    {
        if (($record = $this->option('record-cutover')) !== null) {
            return $this->recordCutover((string) $record, (string) $this->option('since'));
        }
        $to = (string) config('app.timezone');
        if (strtoupper((string) $this->option('from')) !== 'UTC') {
            $this->error('Yalnız --from=UTC desteklenir.');

            return self::FAILURE;
        }
        if (in_array(strtoupper($to), ['UTC', 'Z', '+00:00'], true)) {
            $this->error('Uygulama saat dilimi UTC; önce APP_TIMEZONE ayarlayın (varsayılan Europe/Nicosia).');

            return self::FAILURE;
        }
        $this->mysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
        $state = DbTimezone::state();
        if ($this->mysql && ! $state['named'] && ! $this->option('allow-offset-session')) {
            $this->error('Veritabanında saat dilimi tabloları yok (oturum '.$state['zone'].'). Önce yükleyin: mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb -u root mysql (docs/28).');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        if ($done = $this->setting(self::MARK)) {
            $this->line('Zaman damgaları daha önce çevrildi: '.$done);
            if ($dry) {
                return self::SUCCESS;
            }
            $this->error('İkinci kez çalışmaz (saatler iki kez kayardı). Geri almak gerekirse yedekten dönülür (docs/15 §15.6).');

            return self::FAILURE;
        }

        $progress = json_decode((string) $this->setting(self::PROGRESS), true) ?: null;
        $cut = $this->cutover($progress);
        if ($cut === null) {
            return self::FAILURE;
        }
        [$cutover, $source] = $cut;
        if (! $dry) {
            if (! app()->isDownForMaintenance()) {
                $this->error('Önce bakım modu: php artisan down (deneme için --dry-run).');

                return self::FAILURE;
            }
            if ($running = $this->runningServices()) {
                $this->error('Bu projenin servisleri çalışıyor; önce durdurun (docs/28 §28.1a): '.implode(', ', $running));

                return self::FAILURE;
            }
        }

        $storedUtc = $this->mysql && $this->globalIsUtc();
        $this->info(match ($source) {
            'option' => "Kesim (--before): {$cutover} UTC = ".$this->local($cutover, $to).' otel saati. Bundan sonra yazılan satır çevrilmez.',
            'progress' => "Yarım kalan çevirme sürüyor; kesim {$cutover} UTC.",
            'recorded' => "Kesim (güncellemede kaydedilen): {$cutover} UTC = ".$this->local($cutover, $to).' otel saati.',
            default => 'Kesim verilmedi, karışık veri işareti yok: bütün satırlar eski koddan.',
        });
        if ($storedUtc) {
            $this->info('Veritabanı varsayılan saat dilimi UTC: TIMESTAMP anları zaten doğru; yalnız yerel saat sütunları (ve DATETIME) yeniden yazılır.');
        }

        $plans = $this->plans($storedUtc, $source);

        return $dry ? $this->dryRun($plans, $cutover, $to) : $this->shiftAll($plans, $cutover, $source, $to, $progress);
    }

    /**
     * Güncellemenin kesim kaydı (scripts/guncelle.sh). Kayıt varsa değişmez; yalnız göçün bu güncellemede (--since'ten sonra) koyduğu
     * yedek kaydın yerine geçer. Kesimden önce yerel farkla yazılmış kalp atışı varsa (yeni kod daha önce çalışmış) kaydetmez: kesim
     * bilinmiyor, komut --before ister.
     */
    private function recordCutover(string $utc, string $since): int
    {
        $format = '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/';
        if (! preg_match($format, $utc) || ($since !== '' && ! preg_match($format, $since))) {
            $this->error('--record-cutover ve --since "Y-m-d H:i:s" (UTC) olmalı.');

            return self::FAILURE;
        }
        if ($this->setting(self::MARK)) {
            $this->line('Saat dilimi çevirmesi yapılmış; kesim kaydı gerekmez.');

            return self::SUCCESS;
        }
        $existing = json_decode((string) $this->setting(self::CUTOVER), true);
        // göçün bu güncellemede yazdığı yedek kayıt (yazıldığı an --since'ten sonra) betiğin kesimine bırakılır
        $thisUpdate = ($existing['source'] ?? '') === 'migration' && $since !== '' && (string) ($existing['recorded_at'] ?? '') >= $since;
        if ($existing && ! $thisUpdate) {
            $this->line('Saat dilimi kesimi zaten kayıtlı: '.($existing['utc'] ?? '?').' UTC.');

            return self::SUCCESS;
        }
        $cut = CarbonImmutable::parse($utc, 'UTC');
        foreach (DB::table('pms_settings')->whereNull('property_id')->where('key', 'like', 'heartbeat.%')->pluck('value', 'key') as $key => $value) {
            $stamp = (string) json_decode((string) $value);
            if (preg_match('/([+-]\d\d:\d\d)$/', $stamp, $m) && $m[1] !== '+00:00' && CarbonImmutable::parse($stamp)->lt($cut->subMinute())) {
                $this->warn("Saat dilimi kesimi kaydedilmedi: {$key} = {$stamp}, yeni kod kesimden önce yazmış. Çevirmede --before verin (docs/28 §28.1a).");
                DB::table('pms_settings')->whereNull('property_id')->where('key', self::CUTOVER)->delete();

                return self::SUCCESS;
            }
        }
        DB::table('pms_settings')->updateOrInsert(['property_id' => null, 'key' => self::CUTOVER],
            ['value' => json_encode(['utc' => $utc, 'source' => 'guncelle']), 'created_at' => now(), 'updated_at' => now()]);
        $this->info("Saat dilimi kesimi kaydedildi: {$utc} UTC (pms:timezone-shift bunu kullanır).");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>|null  $progress
     * @return array{0: string, 1: string}|null [kesim UTC metni, kaynak]
     */
    private function cutover(?array $progress): ?array
    {
        $option = $this->option('before');
        if ($option !== null && $option !== '') {
            try {
                $cut = CarbonImmutable::parse((string) $option, (string) config('app.timezone'))->utc()->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                $this->error('--before okunamadı: '.$option.' (ör. "2026-12-20 03:10", otel saati).');

                return null;
            }
            if ($progress && ($progress['cutover'] ?? null) !== $cut) {
                $this->error("Yarım kalan çevirme başka kesimle başladı ({$progress['cutover']} UTC); aynı kesimle devam edin (--before'u verin ya da kaldırın).");

                return null;
            }

            return [$cut, 'option'];
        }
        if ($progress) {
            return [(string) $progress['cutover'], ($progress['source'] ?? '') === 'none' ? 'none' : 'progress'];
        }
        if ($recorded = json_decode((string) $this->setting(self::CUTOVER), true)) {
            return [(string) $recorded['utc'], 'recorded'];
        }
        if ($signs = self::mixedDataSigns()) {
            $this->error('Karışık veri işareti: yeni (yerel saatli) kod bu veritabanına yazmış. Kesim anını verin: --before="YYYY-MM-DD SS:DD" (yeni kodun canlıya girdiği an, otel saati).');
            foreach ($signs as $sign) {
                $this->line('  - '.$sign);
            }

            return null;
        }

        return [now()->utc()->format('Y-m-d H:i:s'), 'none'];
    }

    /**
     * Yeni (yerel saatli) kodun bu veritabanına yazdığını gösteren işaretler: yerel farkla yazılmış kalp atışı (Heartbeat ISO 8601 yazar;
     * eski kod +00:00), ya da eski oturumla okununca UTC'ye göre gelecekte kalan created_at (yerel metin). Göç de kullanır.
     *
     * @return list<string>
     */
    public static function mixedDataSigns(): array
    {
        $signs = [];
        foreach (DB::table('pms_settings')->whereNull('property_id')->where('key', 'like', 'heartbeat.%')->pluck('value', 'key') as $key => $value) {
            $stamp = (string) json_decode((string) $value);
            if (preg_match('/([+-]\d\d:\d\d)$/', $stamp, $m) && $m[1] !== '+00:00') {
                $signs[] = "{$key} = {$stamp} (yerel farkla yazılmış kalp atışı)";
            }
        }
        $limit = now()->utc()->addMinutes(10)->format('Y-m-d H:i:s');
        self::withOldSession(function () use (&$signs, $limit) {
            foreach (Schema::getTables() as $t) {
                if (in_array($t['name'], self::SKIP_TABLES, true) || ! Schema::hasColumn($t['name'], 'created_at')) {
                    continue;
                }
                $max = DB::table($t['name'])->max('created_at');
                if ($max !== null && substr((string) $max, 0, 19) > $limit) {
                    $signs[] = "{$t['name']}: created_at {$max} UTC'ye göre gelecekte (yerel saatle yazılmış)";
                }
            }
        });

        return array_slice($signs, 0, 10);
    }

    /**
     * @return array<string, array{convert: list<string>, rewrite: list<string>, write: ?string, created: bool, undecided: bool}>
     */
    private function plans(bool $storedUtc, string $source): array
    {
        $plans = [];
        foreach (Schema::getTables() as $t) {
            $table = $t['name'];
            if (in_array($table, self::SKIP_TABLES, true)) {
                continue;
            }
            $all = Schema::getColumns($table);
            $names = array_column($all, 'name');
            $wall = self::WALL_CLOCK[$table] ?? [];
            $convert = [];
            $rewrite = [];
            foreach ($all as $c) {
                $type = strtolower((string) $c['type_name']);
                if (! in_array($type, ['timestamp', 'datetime'], true)) {
                    continue;
                }
                if (in_array($c['name'], $wall, true)) {
                    // yerel saat: metin aynı; MySQL TIMESTAMP'te yalnız oturum farkı için yeniden yazılır
                    if ($this->mysql && $type === 'timestamp') {
                        $rewrite[] = $c['name'];
                    }

                    continue;
                }
                if ($storedUtc && $type === 'timestamp') {
                    continue;   // TIMESTAMP içeride UTC: an zaten doğru
                }
                $convert[] = $c['name'];
            }
            if ($convert === [] && $rewrite === []) {
                continue;
            }
            if (! in_array('id', $names, true)) {
                $this->warn("{$table}: id sütunu yok, atlandı (".implode(', ', array_merge($convert, $rewrite)).')');

                continue;
            }
            $write = in_array('updated_at', $names, true) ? 'updated_at' : (in_array('created_at', $names, true) ? 'created_at' : null);
            $plans[$table] = ['convert' => $convert, 'rewrite' => $rewrite, 'write' => $write, 'created' => in_array('created_at', $convert, true),
                'undecided' => $write === null && $source !== 'none'];
        }
        ksort($plans);

        return $plans;
    }

    /** @param array<string, array<string, mixed>> $plans */
    private function dryRun(array $plans, string $cutover, string $to): int
    {
        $rows = [];
        $examples = [];
        $undecided = [];
        $total = 0;
        $this->oldSession(function () use ($plans, $cutover, $to, &$rows, &$examples, &$undecided, &$total) {
            foreach ($plans as $table => $plan) {
                $cols = array_merge($plan['convert'], $plan['rewrite']);
                $filled = fn () => DB::table($table)->where(fn ($q) => array_map(fn ($c) => $q->orWhereNotNull($c), $cols));
                if ($plan['undecided']) {
                    $undecided[] = $table;
                    $rows[] = [$table, implode(', ', $plan['convert']) ?: '—', implode(', ', $plan['rewrite']) ?: '—', '—', '—', '—', $filled()->count().' (karar yok)'];

                    continue;
                }
                $w = $plan['write'];
                $before = $w ? $filled()->where($w, '<', $cutover)->count() : $filled()->count();
                $after = $w ? $filled()->where($w, '>=', $cutover)->count() : 0;
                $createdOnly = $w && $plan['created'] ? $filled()->where($w, '>=', $cutover)->where('created_at', '<', $cutover)->count() : 0;
                $noTime = $w ? $filled()->whereNull($w)->count() : 0;
                $total += $before + $createdOnly;
                $rows[] = [$table, implode(', ', $plan['convert']) ?: '—', implode(', ', $plan['rewrite']) ?: '—', $before, $after, $createdOnly, $noTime ?: '—'];
                $sample = $filled()->when($w, fn ($q) => $q->where($w, '<', $cutover))->orderBy('id')->limit(2)->get(array_merge(['id'], $cols));
                foreach ($sample as $row) {   // tablo başına en çok iki satır; çevrilen ve yerel saat sütunundan birer örnek (yalnız id ve saat)
                    $parts = [];
                    foreach ([$plan['convert'], $plan['rewrite']] as $kind => $list) {
                        foreach ($list as $c) {
                            if ($row->{$c} !== null) {
                                $old = substr((string) $row->{$c}, 0, 19);
                                $parts[] = "{$c} {$old} → ".($kind === 1 ? $old.' (yerel, aynı)' : $this->local($old, $to));

                                break;
                            }
                        }
                    }
                    $parts && $examples[] = "{$table} #{$row->id} ".implode('; ', $parts);
                }
            }
        });
        $this->table(['Tablo', 'Çevrilen sütunlar', 'Yerel saat (metin aynı)', 'Taşınacak satır', 'Kesimden sonra (dokunulmaz)',
            'Yalnız created_at', 'Yazma saati boş / karar yok'], $rows);
        if ($examples) {
            $this->line('Örnekler (eski metin → yeni):');
            foreach ($examples as $e) {
                $this->line('  '.$e);
            }
        }
        if ($undecided) {
            $this->warn('Karar yok (yazma saati sütunu yok, kesimle ayrılamıyor; çevrilmez, elle bakılır): '.implode(', ', $undecided));
        }
        $this->info("Deneme: {$total} satır çevrilecek (UTC → {$to}); hiçbir şey yazılmadı.");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array<string, mixed>>  $plans
     * @param  array<string, mixed>|null  $progress
     */
    private function shiftAll(array $plans, string $cutover, string $source, string $to, ?array $progress): int
    {
        $progress ??= ['cutover' => $cutover, 'source' => $source, 'started' => now()->toIso8601String(), 'tables' => [], 'done' => [], 'guarded' => [], 'undecided' => [], 'rows' => 0];
        $save = fn () => DB::table('pms_settings')->updateOrInsert(['property_id' => null, 'key' => self::PROGRESS],
            ['value' => json_encode($progress), 'updated_at' => now(), 'created_at' => now()]);
        DB::transaction($save);
        foreach ($plans as $table => $plan) {
            if (in_array($table, $progress['done'], true) || in_array($table, $progress['guarded'], true)) {
                continue;
            }
            if ($plan['undecided']) {
                $progress['undecided'] = array_values(array_unique([...$progress['undecided'], $table]));
                DB::transaction($save);

                continue;
            }
            $cols = array_merge($plan['convert'], $plan['rewrite']);
            $lastId = (int) ($progress['tables'][$table] ?? 0);
            while (true) {
                $chunk = $this->oldSession(fn () => DB::table($table)->where('id', '>', $lastId)->orderBy('id')->limit(self::CHUNK)
                    ->get(array_values(array_unique(array_filter(['id', ...$cols, $plan['write'], $plan['created'] ? 'created_at' : null])))));
                try {
                    DB::transaction(function () use ($chunk, $table, $plan, $cols, $cutover, $to, &$progress, &$lastId, $save) {
                        foreach ($chunk as $row) {
                            $set = [];
                            foreach ($this->columnsToShift($row, $plan, $cols, $cutover) as $c) {
                                $value = substr((string) $row->{$c}, 0, 19);
                                $set[$c] = in_array($c, $plan['rewrite'], true) ? $value : $this->local($value, $to);
                            }
                            if ($set !== []) {
                                DB::table($table)->where('id', $row->id)->update($set);
                                $progress['rows']++;
                            }
                        }
                        if ($chunk->isEmpty()) {
                            $progress['done'][] = $table;
                            unset($progress['tables'][$table]);
                        } else {
                            $lastId = (int) $chunk->last()->id;
                            $progress['tables'][$table] = $lastId;
                        }
                        $save();   // ilerleme dilimle aynı işlemde
                    });
                } catch (QueryException $e) {
                    if (! str_contains($e->getMessage(), FinancialRecordGuard::MESSAGE)) {
                        throw $e;
                    }
                    $progress = json_decode((string) $this->setting(self::PROGRESS), true);   // geri alınan dilimin sayaçları
                    $progress['guarded'][] = $table;
                    DB::transaction($save);
                    $this->warn("{$table}: mali kayıt koruması, çevrilmedi.");

                    break;
                }
                if ($chunk->isEmpty()) {
                    break;
                }
            }
        }
        DB::table('pms_settings')->updateOrInsert(['property_id' => null, 'key' => self::MARK], ['updated_at' => now(), 'created_at' => now(),
            'value' => json_encode(['from' => 'UTC', 'to' => $to, 'at' => now()->toIso8601String(), 'cutover_utc' => $cutover, 'source' => $source,
                'rows' => $progress['rows'], 'guarded' => $progress['guarded'], 'undecided' => $progress['undecided']])]);
        if ($progress['guarded']) {
            $this->warn('Mali kayıt koruması: '.implode(', ', $progress['guarded']).' çevrilmedi (oluşturma saatleri UTC kalır).');
        }
        if ($progress['undecided']) {
            $this->warn('Karar yok, çevrilmedi (yazma saati sütunu yok): '.implode(', ', $progress['undecided']));
        }
        $this->info("{$progress['rows']} satırın zaman damgası UTC → {$to} çevrildi (kesim {$cutover} UTC).");

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  list<string>  $cols
     * @return list<string>
     */
    private function columnsToShift(object $row, array $plan, array $cols, string $cutover): array
    {
        $before = fn (?string $c) => $c !== null && $row->{$c} !== null && substr((string) $row->{$c}, 0, 19) < $cutover;
        $shift = $plan['write'] === null || $before($plan['write'])
            ? $cols
            : ($plan['created'] && $before('created_at') ? ['created_at'] : []);   // kesimden sonra değişmiş satır: yalnız oluşturma saati

        return array_values(array_filter($shift, fn ($c) => $row->{$c} !== null));
    }

    private function local(string $utc, string $to): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone($to)->format('Y-m-d H:i:s');
    }

    private function oldSession(callable $read): mixed
    {
        return self::withOldSession($read);
    }

    /** Eski uygulamanın oturumuyla (sunucunun varsayılanı) okur; sonra yeni oturuma döner (SQLite'ta oturum yok). */
    private static function withOldSession(callable $read): mixed
    {
        $db = DB::connection();
        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return $read();
        }
        $db->statement('SET time_zone = @@global.time_zone');
        try {
            return $read();
        } finally {
            DbTimezone::apply($db);
        }
    }

    /** Eski oturum (sunucunun varsayılanı) UTC mi: TIMESTAMP değerleri UTC metinle yazılmış ve doğru an olarak saklanmış. */
    private function globalIsUtc(): bool
    {
        return (bool) $this->oldSession(fn () => (int) DB::selectOne('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS d')->d === 0);
    }

    /** @return list<string> bu proje klasöründen çalışan servisler ("pid komut") */
    private function runningServices(): array
    {
        $base = realpath(base_path()) ?: base_path();
        $found = [];
        foreach (glob('/proc/[0-9]*') ?: [] as $proc) {
            $pid = (int) basename($proc);
            if ($pid === getmypid()) {
                continue;
            }
            $cmd = str_replace("\0", ' ', (string) @file_get_contents("{$proc}/cmdline"));
            foreach (self::SERVICES as $service) {
                if (! str_contains($cmd, 'artisan '.$service)) {
                    continue;
                }
                $cwd = @readlink("{$proc}/cwd");
                if (str_contains($cmd, $base.'/artisan '.$service) || ($cwd !== false && (realpath($cwd) ?: $cwd) === $base)) {
                    $found[] = "{$pid} {$service}";
                }
            }
        }

        return $found;
    }

    private function setting(string $key): ?string
    {
        $value = DB::table('pms_settings')->whereNull('property_id')->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }
}
