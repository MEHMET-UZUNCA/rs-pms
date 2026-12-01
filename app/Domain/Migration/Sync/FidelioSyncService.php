<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\FidelioImporter;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ayarlar → Fidelio aktarımı (docs/06-fidelio-gecis.md §6.6): Fidelio veritabanından (ODBC) profilleri ay ay, her ayı ikiye bölerek
 * (1–15, 16–ay sonu) eskiden yeniye aktarır. Zamanlayıcı ayarlanan aralıkla bir dilim çalıştırır (pms:fidelio-sync); ekrandan elle de.
 * Her dilim tek işlemde yazılır; hata olursa geri alınır, 3 denemeden sonra otomatik çalışma durur (sıra bozulmasın diye).
 * Aynı profil ikinci kez gelirse güncellenir (legacy_id), çift kayıt olmaz.
 */
class FidelioSyncService
{
    public const KEY = 'fidelio.sync';

    public const ENTITIES = ['profiles'];

    public const MAX_ATTEMPTS = 3;

    /** @var array<string, mixed> */
    public const DEFAULTS = ['dsn' => null, 'username' => null, 'password' => null, 'schema' => 'V8LIVE', 'encoding' => 'auto',
        'auto' => false, 'every_minutes' => 5, 'last_run_at' => null];

    public function __construct(private readonly FidelioImporter $importer) {}

    /** @return array<string, mixed> şifre çözülmüş ayarlar */
    public function settings(int $propertyId): array
    {
        $stored = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value'), true);
        $s = array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        if ($s['password']) {
            try {
                $s['password'] = Crypt::decryptString($s['password']);
            } catch (Throwable) {
                $s['password'] = null;
            }
        }

        return $s;
    }

    /** @param array<string, mixed> $values şifre boşsa eskisi kalır */
    public function save(int $propertyId, array $values, ?int $userId): void
    {
        $old = $this->settings($propertyId);
        $new = array_replace($old, array_intersect_key($values, self::DEFAULTS));
        if (array_key_exists('password', $values) && ($values['password'] === null || $values['password'] === '')) {
            $new['password'] = $old['password'];
        }
        $changed = array_keys(array_filter($new, fn ($v, $k) => $k !== 'last_run_at' && ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            // Şifre denetim kaydına yazılmaz
            Audit::record('settings', $propertyId, 'updated', null, ['changed' => $changed], self::KEY, $propertyId);
        }
        $new['password'] = $new['password'] ? Crypt::encryptString((string) $new['password']) : null;
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($new), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }

    public function source(int $propertyId): FidelioSource
    {
        if (app()->bound(FidelioSource::class)) {
            return app(FidelioSource::class);
        }

        return new OdbcFidelioSource($this->settings($propertyId));
    }

    /**
     * Plan: başlangıç ayından bitiş ayına yarım aylık dilimler (eskiden yeniye), istenirse sonda tarihi boş kayıtlar.
     * Tamamlanmış dilimler korunur; bekleyen / hatalı olanlar yeniden kurulur.
     *
     * @return int oluşturulan dilim sayısı
     */
    public function plan(int $propertyId, string $entity, string $fromMonth, string $toMonth, bool $undated): int
    {
        $from = CarbonImmutable::createFromFormat('!Y-m', $fromMonth);
        $to = CarbonImmutable::createFromFormat('!Y-m', $toMonth);
        if (! $from || ! $to || $to->lt($from)) {
            throw new \InvalidArgumentException(__('pms.fidelio_sync.err_range'));
        }
        $periods = [];
        for ($m = $from; $m->lte($to); $m = $m->addMonth()) {
            $periods[] = [$m->toDateString(), $m->day(16)->toDateString()];
            $periods[] = [$m->day(16)->toDateString(), $m->addMonth()->toDateString()];
        }
        if ($undated) {
            $periods[] = [null, null];
        }

        return DB::transaction(function () use ($propertyId, $entity, $periods) {
            $base = DB::table('pms_fidelio_sync_chunks')->where('property_id', $propertyId)->where('entity', $entity);
            (clone $base)->whereIn('status', ['pending', 'failed'])->delete();
            $done = (clone $base)->get(['period_from', 'period_to'])->map(fn ($c) => $c->period_from.'|'.$c->period_to)->flip();
            $sort = (int) (clone $base)->max('sort');
            $n = 0;
            foreach ($periods as [$f, $t]) {
                if (isset($done[$f.'|'.$t])) {
                    continue;
                }
                DB::table('pms_fidelio_sync_chunks')->insert(['property_id' => $propertyId, 'entity' => $entity, 'sort' => ++$sort,
                    'period_from' => $f, 'period_to' => $t, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
                $n++;
            }

            return $n;
        });
    }

    /** Sıradaki dilim: tamamlanmamış en eski (takılı kalan "running" 30 dakika sonra hatalı sayılır). */
    public function nextChunk(int $propertyId, string $entity): ?object
    {
        DB::table('pms_fidelio_sync_chunks')->where('property_id', $propertyId)->where('status', 'running')->where('started_at', '<', now()->subMinutes(30))
            ->update(['status' => 'failed', 'error' => 'Yarıda kaldı (zaman aşımı)', 'updated_at' => now()]);

        return DB::table('pms_fidelio_sync_chunks')->where('property_id', $propertyId)->where('entity', $entity)
            ->where('status', '!=', 'done')->orderBy('sort')->first();
    }

    /** Zamanlayıcıdan: otomatik açık ve aralık dolmuşsa bir dilim. */
    public function runDue(int $propertyId, ?int $userId = null): ?object
    {
        $s = $this->settings($propertyId);
        if (! $s['auto'] || ($s['last_run_at'] && CarbonImmutable::parse($s['last_run_at'])->gt(now()->subMinutes(max(1, (int) $s['every_minutes']))))) {
            return null;
        }
        foreach (self::ENTITIES as $entity) {
            $chunk = $this->nextChunk($propertyId, $entity);
            if ($chunk && $chunk->status !== 'running' && ! ($chunk->status === 'failed' && $chunk->attempts >= self::MAX_ATTEMPTS)) {
                return $this->run($propertyId, $chunk->id, $userId);
            }
        }

        return null;
    }

    /** Dilimi çalıştırır (elle "sıradakini aktar" / "tekrar dene" ya da zamanlayıcı). */
    public function run(int $propertyId, int $chunkId, ?int $userId = null): object
    {
        $chunk = DB::table('pms_fidelio_sync_chunks')->where('property_id', $propertyId)->where('id', $chunkId)->first() ?? abort(404);
        $claimed = DB::table('pms_fidelio_sync_chunks')->where('id', $chunk->id)->where('status', '!=', 'running')
            ->update(['status' => 'running', 'attempts' => $chunk->attempts + 1, 'started_at' => now(), 'error' => null, 'updated_at' => now()]);
        if (! $claimed) {
            return $chunk;   // başka bir çalışma sürüyor
        }
        $this->touch($propertyId);
        $label = 'odbc:'.$chunk->entity.':'.($chunk->period_from ?? 'tarihsiz').($chunk->period_to ? '..'.$chunk->period_to : '');
        try {
            $rows = $this->source($propertyId)->rows($chunk->entity, $chunk->period_from, $chunk->period_to);
            $stats = $this->importer->importProfilesFrom($propertyId, $rows, $label, $userId);
            DB::table('pms_fidelio_sync_chunks')->where('id', $chunk->id)->update(['status' => 'done', 'read' => $stats['read'], 'created' => $stats['created'],
                'updated' => $stats['updated'], 'failed' => $stats['failed'], 'batch_id' => $stats['batch_id'], 'finished_at' => now(), 'updated_at' => now()]);
        } catch (Throwable $e) {
            DB::table('pms_fidelio_sync_chunks')->where('id', $chunk->id)->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 490, ''),
                'finished_at' => now(), 'updated_at' => now()]);
        }

        return DB::table('pms_fidelio_sync_chunks')->where('id', $chunk->id)->first();
    }

    private function touch(int $propertyId): void
    {
        $row = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY);
        $value = (array) json_decode((string) (clone $row)->value('value'), true);
        $value['last_run_at'] = now()->toDateTimeString();
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
    }
}
