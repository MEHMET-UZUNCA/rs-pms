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
 * HATA-142: uygulama UTC'den otel yerel saatine (config app.timezone) geçerken eski kayıtların zaman damgaları bir kez çevrilir
 * (docs/28 runbook: önce yedek). Her TIMESTAMP / DATETIME sütunu eski oturumla (veritabanının varsayılan saat dilimi, eski uygulama
 * bunu kullanıyordu) okunur, UTC anı yerel saate çevrilir (yaz / kış saati satır satır doğru) ve yeni oturumla (DbTimezone) yazılır.
 *
 * MySQL / MariaDB TIMESTAMP değerini içeride UTC saklar: sunucunun varsayılan saat dilimi UTC ise (önerilen; @@global.time_zone) eski
 * kayıtlar zaten doğru andır, yeni oturum onları yerel saatle okur; bu durumda yalnız yerel saat sütunları yeniden yazılır (mali kayıt
 * tablolarına dokunulmaz). Sunucu başka bir dilimdeyse ve SQLite'ta anlar tek tek çevrilir; mali kayıt koruması (FinancialRecordGuard)
 * olan tablo değiştirilemez, çevrilmeden bırakılır ve uyarılır (yalnız oluşturma saatleri; iş günü sütunları tarih olduğu için etkilenmez).
 *
 * Kullanıcının yerel saat olarak girdiği sütunlar (uyandırma saati, santral çağrı saati, transfer, etkinlik saatleri, görev son saati)
 * zaten yerel saattir; değerleri aynı kalır. Denetim kaydının JSON eski / yeni değerleri ve dosya adlarındaki saatler değişmez.
 * İkinci kez çalışmaz (pms_settings "timezone_shift"); --force ile yeniden.
 */
class TimezoneShift extends Command
{
    protected $signature = 'pms:timezone-shift {--from=UTC : Eski uygulama saat dilimi (yalnız UTC)} {--dry-run : Yalnız sayıları ve örnekleri göster}
        {--force : Daha önce çalıştıysa da çalıştır} {--allow-offset-session : Veritabanında saat dilimi tabloları yokken de yaz (önerilmez)}';

    protected $description = 'Eski UTC zaman damgalarını otel yerel saatine bir kez çevir (HATA-142; önce yedek alın)';

    /** Kullanıcının yerel saat olarak girdiği (çevrilmeyen) sütunlar */
    public const WALL_CLOCK = [
        'pms_wakeup_calls' => ['call_at'], 'pms_pbx_calls' => ['call_at'], 'pms_reservation_transports' => ['pickup_at'],
        'pms_events' => ['start_at', 'end_at'], 'pms_event_menus' => ['serve_at'], 'pms_event_tasks' => ['due_at'], 'pms_hk_assignments' => ['due_by'],
    ];

    /** Saat değil sayı tutan ya da geçici çerçeve tabloları */
    private const SKIP_TABLES = ['migrations', 'jobs', 'job_batches', 'cache', 'cache_locks', 'sessions'];

    private const MARK = 'timezone_shift';

    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) config('app.timezone');
        if (strtoupper($from) !== 'UTC') {
            $this->error('Yalnız --from=UTC desteklenir.');

            return self::FAILURE;
        }
        if (in_array(strtoupper($to), ['UTC', 'Z', '+00:00'], true)) {
            $this->error('Uygulama saat dilimi UTC; önce APP_TIMEZONE ayarlayın (varsayılan Europe/Nicosia).');

            return self::FAILURE;
        }
        $db = DB::connection();
        $mysql = in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
        $state = DbTimezone::state();
        if ($mysql && ! $state['named'] && ! $this->option('allow-offset-session')) {
            $this->error('Veritabanında saat dilimi tabloları yok (oturum '.$state['zone'].'). Önce yükleyin: mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb -u root mysql (docs/28).');

            return self::FAILURE;
        }
        $done = DB::table('pms_settings')->whereNull('property_id')->where('key', self::MARK)->value('value');
        if ($done && ! $this->option('force') && ! $this->option('dry-run')) {
            $this->error('Zaman damgaları daha önce çevrildi: '.$done.' (yeniden çalıştırmak için --force).');

            return self::FAILURE;
        }

        $columns = $this->columns();
        $dry = (bool) $this->option('dry-run');
        $storedUtc = $mysql && $this->globalIsUtc();
        if ($storedUtc) {
            $this->info('Veritabanı varsayılan saat dilimi UTC: eski anlar zaten doğru, yalnız yerel saat sütunları yeniden yazılır.');
        }
        $rows = [];
        $guarded = [];
        $total = 0;
        foreach ($columns as $table => $cols) {
            $wall = self::WALL_CLOCK[$table] ?? [];
            $shift = $storedUtc ? [] : array_values(array_diff($cols, $wall));
            $keep = array_values(array_intersect($cols, $wall));
            $count = 0;
            if ($shift !== [] || ($mysql && $keep !== [])) {
                try {
                    $count = $dry ? $this->count($table, $shift ?: $keep) : $this->shiftTable($table, array_merge($shift, $mysql ? $keep : []), $wall, $to, $mysql);
                } catch (QueryException $e) {
                    if (! str_contains($e->getMessage(), FinancialRecordGuard::MESSAGE)) {
                        throw $e;
                    }
                    $guarded[] = $table;
                    $shift = [];
                }
            }
            $total += $count;
            $rows[] = [$table, implode(', ', $shift) ?: '—', implode(', ', $keep) ?: '—', $count];
        }
        $this->table(['Tablo', 'Çevrilen sütunlar', 'Yerel saat (aynı kalır)', $dry ? 'Dolu satır' : 'Güncellenen satır'], $rows);
        if ($guarded !== []) {
            $this->warn('Mali kayıt koruması: '.implode(', ', $guarded).' çevrilmedi (oluşturma saatleri UTC kalır).');
        }
        if ($dry) {
            $this->info("Deneme: {$total} satır çevrilecek (UTC → {$to}). Örnek: ".CarbonImmutable::parse('2026-07-01 09:00:00', 'UTC')->setTimezone($to)->format('Y-m-d H:i')
                .' / '.CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC')->setTimezone($to)->format('Y-m-d H:i').' (UTC 09:00 yaz / kış).');

            return self::SUCCESS;
        }
        DB::table('pms_settings')->updateOrInsert(['property_id' => null, 'key' => self::MARK],
            ['value' => json_encode(['from' => 'UTC', 'to' => $to, 'at' => now()->toIso8601String(), 'rows' => $total]), 'updated_at' => now(), 'created_at' => now()]);
        $this->info("{$total} satırın zaman damgası UTC → {$to} çevrildi.");

        return self::SUCCESS;
    }

    /** @return array<string, list<string>> tablo => zaman damgası sütunları (yalnız "id" anahtarlı tablolar) */
    private function columns(): array
    {
        $out = [];
        foreach (Schema::getTables() as $t) {
            $table = $t['name'];
            if (in_array($table, self::SKIP_TABLES, true)) {
                continue;
            }
            $all = Schema::getColumns($table);
            $cols = array_values(array_map(fn ($c) => $c['name'], array_filter($all, fn ($c) => in_array(strtolower((string) $c['type_name']), ['timestamp', 'datetime'], true))));
            if ($cols === []) {
                continue;
            }
            if (! in_array('id', array_column($all, 'name'), true)) {
                $this->warn("{$table}: id sütunu yok, atlandı (".implode(', ', $cols).')');

                continue;
            }
            $out[$table] = $cols;
        }
        ksort($out);

        return $out;
    }

    /** Eski oturum (sunucunun varsayılanı) şu an UTC mi: TIMESTAMP değerleri UTC metinle yazılmış ve doğru an olarak saklanmış. */
    private function globalIsUtc(): bool
    {
        $db = DB::connection();
        $db->statement('SET time_zone = @@global.time_zone');
        try {
            return (int) $db->selectOne('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS d')->d === 0;
        } finally {
            DbTimezone::apply($db);
        }
    }

    private function count(string $table, array $cols): int
    {
        return DB::table($table)->where(fn ($q) => array_map(fn ($c) => $q->orWhereNotNull($c), $cols))->count();
    }

    /** Eski oturumla okur, UTC → yerel çevirir, yeni oturumla yazar; yerel saat sütunları aynı metinle yeniden yazılır (oturum farkı için). */
    private function shiftTable(string $table, array $cols, array $wall, string $to, bool $mysql): int
    {
        $db = DB::connection();
        $updated = 0;
        $lastId = 0;
        while (true) {
            if ($mysql) {
                $db->statement('SET time_zone = @@global.time_zone');   // eski uygulamanın oturumu
            }
            $chunk = DB::table($table)->where('id', '>', $lastId)->orderBy('id')->limit(500)->get(array_merge(['id'], $cols));
            if ($mysql) {
                DbTimezone::apply($db);
            }
            if ($chunk->isEmpty()) {
                break;
            }
            $db->transaction(function () use ($chunk, $table, $cols, $wall, $to, &$updated) {
                foreach ($chunk as $row) {
                    $set = [];
                    foreach ($cols as $c) {
                        if ($row->{$c} === null) {
                            continue;
                        }
                        $value = substr((string) $row->{$c}, 0, 19);
                        $set[$c] = in_array($c, $wall, true) ? $value : CarbonImmutable::parse($value, 'UTC')->setTimezone($to)->format('Y-m-d H:i:s');
                    }
                    if ($set !== []) {
                        DB::table($table)->where('id', $row->id)->update($set);
                        $updated++;
                    }
                }
            });
            $lastId = (int) $chunk->last()->id;
        }

        return $updated;
    }
}
