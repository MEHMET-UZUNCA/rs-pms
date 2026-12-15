<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\FidelioImporter;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ayarlar → Fidelio aktarımı (docs/06-fidelio-gecis.md §6.6): Fidelio veritabanından (ODBC) ay ay, her ayı ikiye bölerek (1–15, 16–ay sonu)
 * eskiden yeniye aktarır. Sıra: önce bütün profil dilimleri, sonra rezervasyonlar (ilk dilim içerideki misafirler, sonra geliş tarihine göre;
 * her dilimde o rezervasyonların ek misafirleri; aktarılmamış profil çıkarsa önce o getirilir). Açık bakiyeler geçiş gecesi tek seferde.
 * Zamanlayıcı ayarlanan aralıkla bir dilim çalıştırır (pms:fidelio-sync); ekrandan elle de. Hata olursa dilim geri alınır,
 * 3 denemeden sonra otomatik çalışma durur (sıra bozulmasın diye). Aynı kayıt ikinci kez gelirse güncellenir, çift kayıt olmaz.
 */
class FidelioSyncService
{
    public const KEY = 'fidelio.sync';

    /** Sıralı: rezervasyonlar profiller bitmeden başlamaz. */
    public const ENTITIES = ['profiles', 'reservations'];

    public const MAX_ATTEMPTS = 3;

    /** @var array<string, mixed> */
    public const DEFAULTS = ['dsn' => null, 'username' => null, 'password' => null, 'schema' => 'V8LIVE', 'encoding' => 'auto',
        'with_cancelled' => false, 'balance_code' => '879', 'auto' => false, 'balances_result' => null, 'every_minutes' => 5, 'last_run_at' => null,
        'fidelio_closed_date' => null];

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
        $changed = array_keys(array_filter($new, fn ($v, $k) => ! in_array($k, ['last_run_at', 'balances_result', 'fidelio_closed_date'], true) && ($old[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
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
        if (! in_array($entity, self::ENTITIES, true)) {
            throw new \InvalidArgumentException('Bilinmeyen varlık: '.$entity);
        }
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
            // profiller: sonda tarihi boş olanlar · rezervasyonlar: başta içerideki misafirler (geliş tarihi plan başından önce olabilir)
            if ($entity === 'reservations') {
                array_unshift($periods, [null, null]);
            } else {
                $periods[] = [null, null];
            }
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

    /** Sıradaki dilim: tamamlanmamış en eski (takılı kalan "running" 30 dakika sonra hatalı sayılır). Varlık verilmezse sıralı: profiller bitmeden rezervasyon yok. */
    public function nextChunk(int $propertyId, ?string $entity = null): ?object
    {
        DB::table('pms_fidelio_sync_chunks')->where('property_id', $propertyId)->where('status', 'running')->where('started_at', '<', now()->subMinutes(30))
            ->update(['status' => 'failed', 'error' => 'Yarıda kaldı (zaman aşımı)', 'updated_at' => now()]);
        foreach ($entity ? [$entity] : self::ENTITIES as $e) {
            $chunk = DB::table('pms_fidelio_sync_chunks')->where('property_id', $propertyId)->where('entity', $e)
                ->where('status', '!=', 'done')->orderBy('sort')->first();
            if ($chunk) {
                return $chunk;
            }
        }

        return null;
    }

    /** Zamanlayıcıdan: otomatik açık ve aralık dolmuşsa bir dilim. */
    public function runDue(int $propertyId, ?int $userId = null): ?object
    {
        $s = $this->settings($propertyId);
        if (! MigrationSettings::for($propertyId)->shadow()) {
            return null;   // Geçiş Merkezi: kip kapalı ya da geçiş tamamlandı
        }
        if (! $s['auto'] || ($s['last_run_at'] && CarbonImmutable::parse($s['last_run_at'])->gt(now()->subMinutes(max(1, (int) $s['every_minutes']))))) {
            return null;
        }
        $chunk = $this->nextChunk($propertyId);
        if (! $chunk || $chunk->status === 'running' || ($chunk->status === 'failed' && $chunk->attempts >= self::MAX_ATTEMPTS)) {
            return null;   // hatalı dilim elle düzeltilmeden sonrakine geçilmez
        }

        return $this->run($propertyId, $chunk->id, $userId);
    }

    /** Tamamlanan dilimleri yeniden bekletir (geçişten önce son kez eşitlemek için). */
    public function reset(int $propertyId, string $entity): int
    {
        return DB::table('pms_fidelio_sync_chunks')->where('property_id', $propertyId)->where('entity', $entity)->whereIn('status', ['done', 'failed'])
            ->update(['status' => 'pending', 'attempts' => 0, 'error' => null, 'updated_at' => now()]);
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
        $label = 'odbc:'.$chunk->entity.':'.($chunk->period_from ?? ($chunk->entity === 'reservations' ? 'iceride' : 'tarihsiz')).($chunk->period_to ? '..'.$chunk->period_to : '');
        try {
            [$stats, $details] = $chunk->entity === 'reservations'
                ? $this->reservationChunk($propertyId, $chunk, $label, $userId)
                : $this->profileChunk($propertyId, $chunk, $label, $userId);
            $details += array_filter(['missing_codes' => $stats['missing_codes'] ?? [], 'skipped' => $stats['skipped_reasons'] ?? []]);
            DB::table('pms_fidelio_sync_chunks')->where('id', $chunk->id)->update(['status' => 'done',
                'read' => $stats['reservations'] ?? $stats['read'], 'created' => $stats['created'], 'updated' => $stats['updated'], 'failed' => $stats['failed'],
                'batch_id' => $stats['batch_id'], 'details' => $details ? json_encode($details) : null, 'finished_at' => now(), 'updated_at' => now()]);
        } catch (Throwable $e) {
            DB::table('pms_fidelio_sync_chunks')->where('id', $chunk->id)->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 490, ''),
                'finished_at' => now(), 'updated_at' => now()]);
        }

        return DB::table('pms_fidelio_sync_chunks')->where('id', $chunk->id)->first();
    }

    /**
     * Profil dilimi + bu profillerin kimlik bildirimleri (TC kimlik no, uyruk).
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function profileChunk(int $propertyId, object $chunk, string $label, ?int $userId): array
    {
        $source = $this->source($propertyId);
        $rows = [];
        foreach ($source->rows('profiles', $chunk->period_from, $chunk->period_to) as $row) {
            $rows[] = $row;
        }
        $stats = $this->importer->importFrom('profiles', $propertyId, $rows, $label, [], $userId);

        return [$stats, $this->identities($propertyId, $source, array_column($rows, 'PROFILE_ID'), $label, $userId)];
    }

    /**
     * PRO_GIYKIMBIL'den TC kimlik no ve uyruk. View yoksa ya da okunamazsa aktarım durmaz, dilim ayrıntısına not düşülür.
     *
     * @param  list<mixed>  $ids
     * @return array<string, mixed>
     */
    private function identities(int $propertyId, FidelioSource $source, array $ids, string $label, ?int $userId): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $ids), 'ctype_digit')));
        if (! $ids) {
            return [];
        }
        try {
            $s = $this->importer->importFrom('identities', $propertyId, $source->rowsByIds('identities', $ids), $label.':identities', [], $userId);

            return array_filter(['tc_added' => $s['tc_added'], 'nationality_set' => $s['nationality_set']]);
        } catch (Throwable $e) {
            return ['identities_error' => Str::limit($e->getMessage(), 200, '')];
        }
    }

    /**
     * Kesim günü: Fidelio'nun açık iş günü (son kapanan gün + 1); okunamazsa RS PMS iş günü. Okunan gün ayarlarda gösterilmek üzere saklanır.
     */
    private function cutoff(int $propertyId, FidelioSource $source): string
    {
        try {
            $closed = $source->closedDate();
        } catch (Throwable) {
            $closed = null;
        }
        if ($closed) {
            $this->remember($propertyId, ['fidelio_closed_date' => $closed]);

            return CarbonImmutable::parse($closed)->addDay()->toDateString();
        }

        return substr((string) DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date'), 0, 10);
    }

    /**
     * Rezervasyon dilimi: satırlar → eksik profiller (misafir, şirket, acenta) kimlikle getirilir → rezervasyonlar → ek misafirler
     * (eksik profilleriyle). Sonuç ayrıntısı dilim kaydında.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function reservationChunk(int $propertyId, object $chunk, string $label, ?int $userId): array
    {
        $source = $this->source($propertyId);
        $cutoff = $this->cutoff($propertyId, $source);
        $rows = [];
        foreach ($source->rows('reservations', $chunk->period_from, $chunk->period_to, $cutoff) as $row) {
            $rows[] = $row;
        }

        return $this->importRows($propertyId, $rows, $label, $userId, $cutoff);
    }

    /**
     * Rezervasyon satırlarını yazar: eksik profiller (misafir, şirket, acenta) kimlikle getirilir → rezervasyonlar → ek misafirler
     * (eksik profilleriyle) → kimlik bildirimleri. Dilim aktarımı ve canlı eşitleme (Geçiş Merkezi) kullanır.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} sonuç ve ayrıntı
     */
    public function importRows(int $propertyId, array $rows, string $label, ?int $userId, ?string $cutoff = null, array $keep = []): array
    {
        $source = $this->source($propertyId);
        $settings = $this->settings($propertyId);
        $cutoff ??= $this->cutoff($propertyId, $source);
        $details = ['profiles_fetched' => $this->fetchMissingProfiles($propertyId, $source, $rows, ['PROFILE_ID', 'COMPANYNAME_ID', 'AGENTNAME_ID'], $label, $userId)];
        $stats = $this->importer->importFrom('reservations', $propertyId, $rows, $label, ['from' => $cutoff, 'with_cancelled' => (bool) $settings['with_cancelled'], 'keep' => $keep ?: null], $userId);
        $details['nights'] = $stats['nights'] ?? 0;

        $ids = array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) ($r['RESERVATION_ID'] ?? '')), $rows))));
        $guests = [];
        foreach ($ids ? $source->rowsByIds('guests', $ids) : [] as $row) {
            $guests[] = $row;
        }
        if ($guests) {
            $details['profiles_fetched'] += $this->fetchMissingProfiles($propertyId, $source, $guests, ['MULTIGUEST_PROFILE_ID'], $label, $userId);
            $g = $this->importer->importFrom('guests', $propertyId, $guests, $label.':guests', [], $userId);
            $details['guests'] = $g['created'];
        }
        $profileIds = [];
        foreach (array_merge($rows, $guests) as $r) {
            $profileIds[] = $r['PROFILE_ID'] ?? null;
            $profileIds[] = $r['MULTIGUEST_PROFILE_ID'] ?? null;
        }
        $details += $this->identities($propertyId, $source, $profileIds, $label, $userId);
        $details['cutoff'] = $cutoff;

        return [$stats, array_filter($details)];
    }

    /**
     * Satırlarda geçen ama RS PMS'e henüz gelmemiş profilleri (profil dilimi bittikten sonra açılanlar) kimlikle getirir.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     */
    private function fetchMissingProfiles(int $propertyId, FidelioSource $source, array $rows, array $columns, string $label, ?int $userId): int
    {
        $wanted = [];
        foreach ($rows as $r) {
            foreach ($columns as $c) {
                $v = trim((string) ($r[$c] ?? ''));
                if ($v !== '' && ctype_digit($v)) {
                    $wanted[$v] = true;
                }
            }
        }
        if (! $wanted) {
            return 0;
        }
        $have = DB::table('pms_profiles')->where('legacy_system', FidelioImporter::SYSTEM)->whereIn('legacy_id', array_map('strval', array_keys($wanted)))->pluck('legacy_id')->flip();
        $missing = array_values(array_diff(array_map('strval', array_keys($wanted)), array_map('strval', array_keys($have->all()))));
        if (! $missing) {
            return 0;
        }
        $stats = $this->importer->importFrom('profiles', $propertyId, $source->rowsByIds('profiles', $missing), $label.':profiles', [], $userId);

        return (int) $stats['created'];
    }

    /**
     * Geçiş gecesi: RS PMS'e aktarılmış içerideki rezervasyonların Fidelio açık bakiyeleri (pencere başına tek devir kaydı, 6.4).
     * Aynı pencere ikinci kez yazılmaz.
     *
     * @return array<string, mixed>
     */
    public function balances(int $propertyId, ?int $userId = null): array
    {
        $ids = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)->where('status', 'in_house')
            ->pluck('legacy_id')->map(fn ($id) => preg_replace('/-\d+$/', '', (string) $id))->unique()->values()->all();
        if (! $ids) {
            throw new \RuntimeException(__('pms.fidelio_sync.err_no_in_house'));
        }
        $s = $this->settings($propertyId);
        $stats = $this->importer->importFrom('balances', $propertyId, $this->source($propertyId)->rowsByIds('balances', $ids), 'odbc:balances',
            ['balance_code' => (string) $s['balance_code']], $userId);
        $result = array_intersect_key($stats, array_flip(['read', 'windows', 'posted', 'failed', 'fidelio_balance', 'imported_balance'])) + ['at' => now()->toDateTimeString()];
        $value = (array) json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value'), true);
        $value['balances_result'] = $result;
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);

        return $result + ['errors' => $stats['errors'] ?? []];
    }

    private function touch(int $propertyId): void
    {
        $this->remember($propertyId, ['last_run_at' => now()->toDateTimeString()]);
    }

    /** @param array<string, mixed> $values çalışma bilgisi (şifreye dokunmadan) */
    private function remember(int $propertyId, array $values): void
    {
        $row = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY);
        $value = array_replace((array) json_decode((string) (clone $row)->value('value'), true), $values);
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY], ['value' => json_encode($value), 'updated_at' => now(), 'created_at' => now()]);
    }
}
