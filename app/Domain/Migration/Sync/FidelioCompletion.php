<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\FidelioImporter;
use App\Support\SafeError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tamamlama imleci (proisv-tam): daha önce aktarılmış Fidelio profillerine, profilleri yeniden okumadan yalnız profile bağlı view'ları
 * okuyarak (PRO_GIYKIMBIL, PRO_ISV_IND_FAM_LINKS, PRO_ISV_MEMBERCARDINFO) eksik bilgiyi ekler ve satırları ham kayda yazar.
 * RS PMS profilleri id sırasıyla, parti parti gezilir; konum pms_settings'te (KEY) tutulur. Başlat / duraklat / sürdür / baştan;
 * parti hata verirse konum ilerlemez, aynı parti yeniden okunur (yazma her adımda tekil: çift kayıt yok, dolu alanın üstüne yazılmaz).
 * Aktarım partisiyle aynı kilit: ikisi aynı anda yazmaz. docs/06-fidelio-gecis.md §6.10.
 */
class FidelioCompletion
{
    public const KEY = 'fidelio_completion';

    public const STATES = ['idle', 'running', 'paused', 'done'];

    public const ACTIONS = ['start', 'pause', 'resume', 'restart'];

    public const DEFAULT_BATCH = 200;

    public const MIN_BATCH = 10;

    public const MAX_BATCH = 1000;

    /** Üst üste bu kadar hatalı partide imleç duraklar */
    public const MAX_FAILURES = 3;

    /** Okunan view'lar (FidelioSource::rowsByIds varlıkları) */
    public const PARTS = ['identities', 'links', 'cards'];

    public function __construct(private readonly FidelioSyncService $sync, private readonly FidelioImporter $importer) {}

    /** @return array<string, mixed> */
    public function state(int $propertyId): array
    {
        $raw = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value');

        return array_merge(['status' => 'idle', 'last_id' => 0, 'batch' => self::DEFAULT_BATCH, 'processed' => 0, 'filled' => 0, 'tc_added' => 0,
            'links_added' => 0, 'cards_added' => 0, 'failures' => 0, 'last_error' => null, 'last_rows' => 0, 'last_run_at' => null, 'notes' => [],
            'started_at' => null, 'finished_at' => null], (array) json_decode((string) $raw, true));
    }

    /** Aktarılmış (Fidelio kimlikli) profil sayısı ve kalan: ekrandaki ilerleme */
    public function progress(int $propertyId): array
    {
        $state = $this->state($propertyId);
        $q = fn () => DB::table('pms_profiles')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)->whereNotNull('legacy_id');

        return ['total' => $q()->count(), 'left' => $q()->where('id', '>', (int) $state['last_id'])->count()];
    }

    /** @param array<string, mixed> $values */
    private function put(int $propertyId, array $values, ?int $userId = null): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }

    /** start (ilk kez ya da bittikten sonra kaldığı yerden), pause, resume, restart (en baştan: sayaçlar sıfırlanır). */
    public function control(int $propertyId, string $action, ?int $userId = null, ?int $batch = null): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('Bilinmeyen işlem: '.$action);
        }
        $s = $this->state($propertyId);
        $s = match ($action) {
            'start', 'resume' => ['status' => 'running', 'failures' => 0, 'finished_at' => null, 'started_at' => $s['started_at'] ?? now()->toDateTimeString()] + $s,
            'pause' => ['status' => $s['status'] === 'running' ? 'paused' : $s['status']] + $s,
            'restart' => ['status' => 'running', 'last_id' => 0, 'processed' => 0, 'filled' => 0, 'tc_added' => 0, 'links_added' => 0, 'cards_added' => 0,
                'failures' => 0, 'last_error' => null, 'notes' => [], 'started_at' => now()->toDateTimeString(), 'finished_at' => null] + $s,
        };
        if ($batch !== null) {
            $s['batch'] = max(self::MIN_BATCH, min(self::MAX_BATCH, $batch));
        }
        $this->put($propertyId, $s, $userId);

        return $s;
    }

    /**
     * Bir parti: konumdan sonraki en çok "batch" profilin kimlik bildirimi, bağları ve kartları. Kilit alınamazsa ya da imleç çalışmıyorsa
     * null. $owner: istek sürecinde üst sürecin kilit anahtarı.
     *
     * @return array<string, mixed>|null güncel durum
     */
    public function runBatch(int $propertyId, ?int $userId = null, ?string $owner = null): ?array
    {
        $lock = $owner !== null ? Cache::restoreLock(FidelioSyncService::lockKey($propertyId), $owner)
            : Cache::lock(FidelioSyncService::lockKey($propertyId), FidelioSyncService::LOCK_SECONDS);
        if ($owner !== null ? ! $lock->isOwnedByCurrentProcess() : ! $lock->get()) {
            return null;
        }
        try {
            $s = $this->state($propertyId);
            if ($s['status'] !== 'running') {
                return $s;
            }
            $profiles = DB::table('pms_profiles')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
                ->whereNotNull('legacy_id')->where('id', '>', (int) $s['last_id'])->orderBy('id')->limit((int) $s['batch'])->pluck('legacy_id', 'id');
            if ($profiles->isEmpty()) {
                $s = ['status' => 'done', 'last_rows' => 0, 'finished_at' => now()->toDateTimeString(), 'last_run_at' => now()->toDateTimeString()] + $s;
                $this->put($propertyId, $s, $userId);

                return $s;
            }
            $ids = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $profiles->all()), 'ctype_digit')));
            try {
                $s = $this->batch($propertyId, $ids, $s, $userId);
                $s = ['last_id' => (int) $profiles->keys()->max(), 'processed' => (int) $s['processed'] + $profiles->count(), 'last_rows' => $profiles->count(),
                    'failures' => 0, 'last_error' => null] + $s;
            } catch (Throwable $e) {
                $failures = (int) $s['failures'] + 1;
                $s = ['failures' => $failures, 'last_error' => Str::limit(SafeError::of($e), 490, ''), 'last_rows' => 0,
                    'status' => $failures >= self::MAX_FAILURES ? 'paused' : 'running'] + $s;
                Log::warning('Fidelio tamamlama partisi hata verdi ('.$failures.'/'.self::MAX_FAILURES.'): '.SafeError::of($e));
            }
            $s['last_run_at'] = now()->toDateTimeString();
            // Parti sürerken duraklatıldıysa duraklatılmış kalır
            if ($this->state($propertyId)['status'] === 'paused') {
                $s['status'] = 'paused';
            }
            $this->put($propertyId, $s, $userId);

            return $s;
        } finally {
            if ($owner === null) {
                $lock->release();
            }
        }
    }

    /**
     * Okuma önce (hiçbir yazma açık değilken), yazma sonra. Yalnız view yokluğu (ORA-00942) geçilir ve nota yazılır; diğer okuma hatası
     * partiyi hiçbir şey yazmadan durdurur.
     *
     * @param  list<string>  $ids  Fidelio PROFILE_ID
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function batch(int $propertyId, array $ids, array $s, ?int $userId): array
    {
        $source = $this->sync->source($propertyId);
        $read = [];
        foreach (self::PARTS as $part) {
            try {
                $read[$part] = $ids ? iterator_to_array($source->rowsByIds($part, $ids), false) : [];
            } catch (Throwable $e) {
                if (! str_contains($e->getMessage(), 'ORA-00942')) {
                    throw $e;
                }
                $read[$part] = [];
                $s['notes'][$part] = MigrationNote::make('pms.fidelio_completion.view_missing', ['part' => '@pms.fidelio_completion.parts.'.$part]);
            }
        }
        foreach ($read as $part => $rows) {
            if (! $rows) {
                continue;
            }
            $groups = [];
            foreach ($rows as $row) {
                $groups[trim((string) ($row['PROFILE_ID'] ?? ''))][] = $row;
            }
            // Aktarım partisi gibi kısa işlemler: WRITE_CHUNK profil başına bir işlem (kilitler kısa)
            foreach (array_chunk(array_values($groups), FidelioSyncService::WRITE_CHUNK) as $chunk) {
                $r = $this->importer->importFrom($part, $propertyId, array_merge(...$chunk), 'fidelio-completion:'.$part, [], $userId);
                match ($part) {
                    'identities' => [$s['filled'] += (int) ($r['filled'] ?? 0), $s['tc_added'] += (int) ($r['tc_added'] ?? 0)],
                    'links' => $s['links_added'] += (int) ($r['added'] ?? 0),
                    'cards' => $s['cards_added'] += (int) ($r['added'] ?? 0),
                };
            }
        }

        return $s;
    }
}
