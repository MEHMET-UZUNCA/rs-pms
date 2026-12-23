<?php

namespace App\Domain\Migration\Sync;

use App\Domain\Migration\Center\MigrationNote;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\FidelioProisvExtras;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Migration\LegacyStays;
use App\Support\SafeError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tamamlama imleci (proisv-tam): daha önce aktarılmış kayıtlara, onları yeniden okumadan yalnız bağlı PROISV view'larını okuyarak eksik
 * bilgiyi ekler ve satırları ham kayda yazar. Üç aşama, sırayla:
 *  - profiles: RS PMS profilleri id sırasıyla; kimlik bildirimi (PRO_GIYKIMBIL), bağlar, kartlar.
 *  - reservations: RS PMS rezervasyonları id sırasıyla; gece promosyonları (PRO_ISV_PROMOTIONS), sanal dahili numaralar (PRO_ISV_VIRTUALNUMBERS).
 *    Rezervasyon aktarımı bitmeden aşama bitmez: gelenleri işler, sonra "rezervasyonlar bekleniyor"da kalır, aktarım bitince kendiliğinden
 *    sürer (geçmiş aşaması RS PMS'te rezervasyonu olmayanı geçmiş konaklama sayar; aktarım sürerken bu yanlış olurdu).
 *  - history: RS PMS'e alınmamış Fidelio konaklamalarının promosyonları ve sanal numaraları (ham kayıt).
 *  - inventory: RS PMS'in ilk kendi gününden geriye 31 günlük dilimlerle oda / OOO / OOS (PRO_ISV_DAILY_ROOMBED_RMTYP,
 *    PRO_ISV_OOOROOMBEDS_ROOMTYPE) → yalnız satırı olmayan geçmiş günlerin pms_inventory_daily'si. Satırsız ilk dilimde biter.
 * Konum pms_settings'te (KEY). Başlat / duraklat / sürdür / baştan; parti hata verirse konum ilerlemez, aynı parti yeniden okunur (yazma her
 * adımda tekil: çift kayıt yok, dolu alanın üstüne yazılmaz). Aktarım partisiyle aynı kilit: ikisi aynı anda yazmaz. docs/06 §6.10.
 */
class FidelioCompletion
{
    public const KEY = 'fidelio_completion';

    public const STATES = ['idle', 'running', 'paused', 'done'];

    public const PHASES = ['profiles', 'reservations', 'history', 'inventory'];

    /** En eski gün okunamazsa envanter art arda bu kadar boş dilimde ya da INVENTORY_FLOOR'da biter */
    public const EMPTY_WINDOWS = 12;

    public const INVENTORY_FLOOR = '1990-01-01';

    public const ACTIONS = ['start', 'pause', 'resume', 'restart'];

    /** 317 bin profilde dakikada bir partiyle tur ~5,5 saat (200 ile ~26 saat; inceleme Dev3-5) */
    public const DEFAULT_BATCH = 1000;

    public const MIN_BATCH = 10;

    public const MAX_BATCH = 1000;

    /**
     * Rezervasyon aşamasında bir partinin gece bütçesi: promosyonlar gece kimliğiyle 100'lük sorgularla okunur; parti en çok ~20 gece +
     * ~10 rezervasyon sorgusu yapar, canlı eşitleme aynı kilidi uzun beklemez (inceleme Dev3). Tek rezervasyon bütçeyi aşsa da okunur.
     */
    public const MAX_NIGHTS = 2000;

    /** Envanter aşamasında bir partide okunan gün */
    public const INVENTORY_DAYS = 31;

    /** Üst üste bu kadar hatalı partide imleç duraklar */
    public const MAX_FAILURES = 3;

    /** Okunan view'lar (FidelioSource::rowsByIds varlıkları) */
    public const PARTS = ['identities', 'links', 'cards'];

    /** Rezervasyon aşamasının view'ları */
    public const RESERVATION_PARTS = ['promotions', 'virtual_numbers'];

    /** Envanter aşamasının view'ları (FidelioSource::rowsByDate) */
    public const DATE_PARTS = ['room_beds', 'ooo_beds'];

    /** Sayaçlar (ekran ve komut) */
    public const COUNTERS = ['processed', 'filled', 'tc_added', 'links_added', 'cards_added', 'reservations_processed', 'history_processed', 'promotions_added',
        'virtual_added', 'inventory_written', 'days_read'];

    public function __construct(private readonly FidelioSyncService $sync, private readonly FidelioImporter $importer, private readonly FidelioProisvExtras $extras) {}

    /** @return array<string, mixed> */
    public function state(int $propertyId): array
    {
        $raw = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value');

        return array_merge(['status' => 'idle', 'phase' => 'profiles', 'last_id' => 0, 'last_reservation_id' => 0, 'last_history_id' => 0, 'inventory_to' => null, 'inventory_floor' => null, 'inventory_empty' => 0, 'inventory_done' => false, 'waiting' => false,
            'batch' => self::DEFAULT_BATCH, 'failures' => 0, 'last_error' => null, 'last_rows' => 0, 'last_run_at' => null, 'notes' => [],
            'started_at' => null, 'finished_at' => null, 'round' => 0, 'in_flight' => null] + array_fill_keys(self::COUNTERS, 0), (array) json_decode((string) $raw, true));
    }

    /**
     * Aşamanın parti büyüklüğü: ekrandaki parti, süre bütçesine sığmadıysa öğrenilen üst sınır (cap; kayıtlı parti değişmez).
     *
     * @param  array<string, mixed>  $s
     */
    private static function limit(array $s): int
    {
        $cap = $s['cap'][(string) $s['phase']] ?? null;

        return max(self::MIN_BATCH, min((int) $s['batch'], $cap !== null ? (int) $cap : PHP_INT_MAX));
    }

    /**
     * Partinin süresine göre aşamanın üst sınırı (yavaş view): bütçeyi (FidelioSyncService::READ_BUDGET_SECONDS) aşan partiden sonra
     * orantılı küçülür, bütçenin yarısında biten partiden sonra ikiye katlanarak ekrandaki partiye döner (folyo arşiviyle aynı kural).
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private static function fit(array $s, string $phase, int $limit, float $ms): array
    {
        $budget = FidelioSyncService::READ_BUDGET_SECONDS * 1000;
        $cap = $s['cap'][$phase] ?? null;
        if ($ms > $budget) {
            // 100 kimlikten (bir sorgu) aşağı inmez: yavaş view'da sorgu süresi 62–100 kimlikte aynı; 1000'de ölçülmedi, 70 sn'de bitmemişti; 100'ün altına küçülmek süre kazandırmaz
            $floor = max(self::MIN_BATCH, min((int) $s['batch'], OdbcFidelioSource::IDS_PER_QUERY));
            $s['cap'][$phase] = max($floor, min($limit - 1, (int) floor($limit * $budget / $ms)));
            Log::notice('Fidelio tamamlama: '.$phase.' partisi '.round($ms / 1000).' sn; parti '.$limit.' → '.$s['cap'][$phase]);
        } elseif ($cap !== null && $ms * 2 < $budget) {
            $s['cap'][$phase] = (int) $cap * 2 >= (int) $s['batch'] ? null : (int) $cap * 2;
        }

        return $s;
    }

    /** Ekrandaki ilerleme: aktarılmış profil / rezervasyon sayısı ve kalan */
    public function progress(int $propertyId): array
    {
        $state = $this->state($propertyId);
        $q = fn (string $table) => DB::table($table)->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)->whereNotNull('legacy_id');

        return ['total' => $q('pms_profiles')->count(), 'left' => $q('pms_profiles')->where('id', '>', (int) $state['last_id'])->count(),
            'reservations' => $q('pms_reservations')->count(), 'reservations_left' => $q('pms_reservations')->where('id', '>', (int) $state['last_reservation_id'])->count()];
    }

    /**
     * RS PMS'in ilk kendi günü: ilk gece kapanışının iş günü, yoksa bugünkü iş günü. Envanter yalnız bundan önceki günlere yazılır.
     */
    public static function firstOwnDay(int $propertyId): string
    {
        $business = substr((string) DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date'), 0, 10);
        $audit = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->min('business_date');

        return $audit !== null ? min(substr((string) $audit, 0, 10), $business) : $business;
    }

    /** @param array<string, mixed> $values */
    private function put(int $propertyId, array $values, ?int $userId = null): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $propertyId, 'key' => self::KEY],
            ['value' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'updated_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
    }

    /**
     * start (ilk kez ya da bittikten sonra kaldığı yerden: yeni aktarılan profil / rezervasyonlar), pause, resume, restart (en baştan:
     * konumlar ve sayaçlar sıfırlanır, yazılan silinmez).
     */
    public function control(int $propertyId, string $action, ?int $userId = null, ?int $batch = null): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('Bilinmeyen işlem: '.$action);
        }

        return DB::transaction(function () use ($propertyId, $action, $userId, $batch) {
            $this->lockRow($propertyId);
            $s = $this->state($propertyId);
            $s = $this->apply($s, $action);
            if ($batch !== null) {
                $s['batch'] = max(self::MIN_BATCH, min(self::MAX_BATCH, $batch));
            }
            $this->put($propertyId, $s, $userId);

            return $s;
        });
    }

    /** Ayar satırını kilitler (yoksa açar): denetim ve parti sonu yazımı sırayla. */
    private function lockRow(int $propertyId): void
    {
        DB::table('pms_settings')->insertOrIgnore(['property_id' => $propertyId, 'key' => self::KEY, 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->lockForUpdate()->value('id');
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function apply(array $s, string $action): array
    {
        return match ($action) {
            'start' => ['in_flight' => null, 'status' => 'running', 'phase' => $s['status'] === 'done' ? 'profiles' : $s['phase'], 'failures' => 0, 'finished_at' => null,
                'started_at' => $s['started_at'] ?? now()->toDateTimeString()] + $s,
            'resume' => ['in_flight' => null, 'status' => 'running', 'failures' => 0, 'finished_at' => null, 'started_at' => $s['started_at'] ?? now()->toDateTimeString()] + $s,
            'pause' => ['status' => $s['status'] === 'running' ? 'paused' : $s['status']] + $s,
            // Tur numarası: sürmekte olan parti sonunda eski konumu yazmaz (inceleme Dev3-3)
            'restart' => ['in_flight' => null, 'round' => (int) $s['round'] + 1, 'status' => 'running', 'phase' => 'profiles', 'last_id' => 0, 'last_reservation_id' => 0, 'last_history_id' => 0, 'inventory_to' => null, 'inventory_floor' => null, 'inventory_empty' => 0, 'inventory_done' => false, 'waiting' => false,
                'failures' => 0, 'last_error' => null, 'notes' => [], 'started_at' => now()->toDateTimeString(), 'finished_at' => null]
                + array_fill_keys(self::COUNTERS, 0) + $s,
        };
    }

    /**
     * Bir parti (çalışan aşamanın). Kilit alınamazsa null; imleç çalışmıyorsa durumu döner. $owner: istek sürecinde üst sürecin kilit anahtarı.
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
            // Önceki parti bitmeden süreç sonlandı (çökme, süre sınırı, bellek): hata sayılır, üçüncüde imleç duraklar (inceleme Dev4).
            // İşaret partiden önce kaydedilir; parti hangi yoldan biterse bitsin sonunda kalkar.
            if ($s['in_flight'] !== null) {
                $s = ['failures' => (int) $s['failures'] + 1, 'in_flight' => null, 'last_rows' => 0,
                    'last_error' => __('pms.fidelio_completion.interrupted', ['at' => $s['in_flight']])] + $s;
                $s['cap'][(string) $s['phase']] = max(self::MIN_BATCH, intdiv(self::limit($s), 2));   // çoğu kez kesin süre sınırı: yarıya
                Log::warning('Fidelio tamamlama partisi ('.$s['phase'].') yarıda kesilmiş ('.$s['failures'].'/'.self::MAX_FAILURES.').');
                if ($s['failures'] >= self::MAX_FAILURES) {
                    return $this->finish($propertyId, ['status' => 'paused'] + $s, $userId);
                }
            }
            $s = $this->finish($propertyId, ['in_flight' => now()->toDateTimeString()] + $s, $userId);
            [$phase, $limit, $began] = [(string) $s['phase'], self::limit($s), FidelioSyncService::clockMs()];
            try {
                $s = match ($s['phase']) {
                    'reservations' => $this->reservationBatch($propertyId, $s, $userId),
                    'history' => $this->historyBatch($propertyId, $s),
                    'inventory' => $this->inventoryBatch($propertyId, $s),
                    default => $this->profileBatch($propertyId, $s, $userId),
                };
                $s = self::fit(['failures' => 0, 'last_error' => null] + $s, $phase, $limit, FidelioSyncService::clockMs() - $began);
            } catch (Throwable $e) {
                $failures = (int) $s['failures'] + 1;
                $s = ['failures' => $failures, 'last_error' => Str::limit(SafeError::of($e), 490, ''), 'last_rows' => 0,
                    'status' => $failures >= self::MAX_FAILURES ? 'paused' : 'running'] + $s;
                Log::warning('Fidelio tamamlama partisi ('.$s['phase'].') hata verdi ('.$failures.'/'.self::MAX_FAILURES.'): '.SafeError::of($e));
            }
            $s['last_run_at'] = now()->toDateTimeString();

            return $this->finish($propertyId, ['in_flight' => null] + $s, $userId);
        } finally {
            if ($owner === null) {
                $lock->release();
            }
        }
    }

    /**
     * Partinin durumunu yazar. Parti sürerken verilen denetim korunur: baştan alındıysa (tur değişti) bu partinin ilerlemesi yazılmaz;
     * duraklatma ve parti büyüklüğü ekrandaki gibi kalır.
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function finish(int $propertyId, array $s, ?int $userId): array
    {
        return DB::transaction(function () use ($propertyId, $s, $userId) {
            // Parti sürerken verilen denetim korunur: baştan alındıysa (tur değişti) bu partinin ilerlemesi yazılmaz; duraklatma ve parti
            // büyüklüğü ekrandaki gibi kalır.
            $this->lockRow($propertyId);
            $now = $this->state($propertyId);
            if ((int) $now['round'] !== (int) $s['round']) {
                return $now;
            }
            $s['batch'] = $now['batch'];
            if ($now['status'] === 'paused') {
                $s['status'] = 'paused';
            }
            $this->put($propertyId, $s, $userId);

            return $s;
        });
    }

    /** Sonraki aşama (envanter bittiyse yeniden okunmaz) ya da bitti. @param array<string, mixed> $s */
    private function next(array $s): array
    {
        $at = array_search($s['phase'], self::PHASES, true);
        foreach (array_slice(self::PHASES, (int) $at + 1) as $phase) {
            if ($phase !== 'inventory' || ! $s['inventory_done']) {
                return ['phase' => $phase, 'last_rows' => 0] + $s;
            }
        }

        return ['status' => 'done', 'phase' => 'profiles', 'last_rows' => 0, 'finished_at' => now()->toDateTimeString()] + $s;
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function profileBatch(int $propertyId, array $s, ?int $userId): array
    {
        $profiles = DB::table('pms_profiles')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
            ->whereNotNull('legacy_id')->where('id', '>', (int) $s['last_id'])->orderBy('id')->limit(self::limit($s))->pluck('legacy_id', 'id');
        if ($profiles->isEmpty()) {
            return $this->next($s);
        }
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $profiles->all()), 'ctype_digit')));
        $read = $this->read($propertyId, self::PARTS, $ids, $s);
        foreach ($read as $part => $rows) {
            foreach ($this->chunks($rows, 'PROFILE_ID') as $chunk) {
                $r = $this->importer->importFrom($part, $propertyId, $chunk, 'fidelio-completion:'.$part, [], $userId);
                match ($part) {
                    'identities' => [$s['filled'] += (int) ($r['filled'] ?? 0), $s['tc_added'] += (int) ($r['tc_added'] ?? 0)],
                    'links' => $s['links_added'] += (int) ($r['added'] ?? 0),
                    'cards' => $s['cards_added'] += (int) ($r['added'] ?? 0),
                };
            }
        }

        return ['last_id' => (int) $profiles->keys()->max(), 'processed' => (int) $s['processed'] + $profiles->count(), 'last_rows' => $profiles->count()] + $s;
    }

    /** @param array<string, mixed> $s @return array<string, mixed> */
    private function reservationBatch(int $propertyId, array $s, ?int $userId): array
    {
        $reservations = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
            ->whereNotNull('legacy_id')->where('id', '>', (int) $s['last_reservation_id'])->orderBy('id')->limit(self::limit($s))->pluck('legacy_id', 'id');
        if ($reservations->isEmpty()) {
            // Rezervasyon aktarımı bitmediyse aşama bitmez: bekler, aktarım bitince (ya da yeni rezervasyon gelince) kendiliğinden sürer
            return $this->reservationsFinished($propertyId) ? $this->next(['waiting' => false] + $s) : ['waiting' => true, 'last_rows' => 0] + $s;
        }
        $s['waiting'] = false;
        $counts = DB::table('pms_reservation_nights')->whereIn('reservation_id', $reservations->keys()->all())->whereNotNull('legacy_id')
            ->groupBy('reservation_id')->selectRaw('reservation_id, COUNT(*) AS c')->pluck('c', 'reservation_id')->all();
        // Id sırasıyla ardışık önek: gece bütçesi aşılınca kalanlar sonraki partide
        $keep = [];
        $total = 0;
        foreach ($reservations as $id => $legacy) {
            $total += (int) ($counts[$id] ?? 0);
            if ($keep && $total > self::MAX_NIGHTS) {
                break;
            }
            $keep[$id] = $legacy;
        }
        $reservations = collect($keep);
        $ids = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $reservations->all()), 'ctype_digit')));
        $nights = DB::table('pms_reservation_nights')->whereIn('reservation_id', $reservations->keys()->all())->whereNotNull('legacy_id')->pluck('legacy_id')
            ->map(fn ($v) => trim((string) $v))->filter(fn ($v) => ctype_digit($v))->unique()->values()->all();
        $read = $this->read($propertyId, ['promotions'], $nights, $s) + $this->read($propertyId, ['virtual_numbers'], $ids, $s);
        foreach ($this->chunks($read['promotions'], 'RESDETAIL_ID', 100) as $chunk) {
            $s['promotions_added'] += $this->extras->promotions($propertyId, $chunk)['added'];
        }
        // Okuması başarılı, hiç satırı gelmeyen gece: aktarım satırları "Fidelio'da artık yok". View tümden boş ya da okunamadıysa işaretlenmez.
        if ($read['promotions'] && ! isset($s['notes']['promotions'])) {
            $seen = array_flip(array_map(fn ($r) => trim((string) ($r['RESDETAIL_ID'] ?? '')), $read['promotions']));
            foreach (array_chunk(array_values(array_filter($nights, fn ($n) => ! isset($seen[$n]))), 100) as $absent) {
                $this->extras->promotions($propertyId, [], $absent);
            }
        }
        foreach ($this->chunks($read['virtual_numbers'], 'RESERVATION_ID', 100) as $chunk) {
            $s['virtual_added'] += $this->extras->virtualNumbers($propertyId, $chunk)['added'];
        }

        return ['last_reservation_id' => (int) $reservations->keys()->max(), 'reservations_processed' => (int) $s['reservations_processed'] + $reservations->count(),
            'last_rows' => $reservations->count()] + $s;
    }

    /** Rezervasyon aktarımı bir kez sonuna dek bitti mi (folyo arşivi ve açık bakiye kapısıyla aynı kural). */
    public function reservationsFinished(int $propertyId): bool
    {
        return FidelioSyncService::finished($propertyId, 'reservations');
    }

    /**
     * Rezervasyonları bekliyor ve işlenecek yeni rezervasyon yok: zamanlayıcı istek açmaz (bekleme günlerce sürebilir; her dakika boş istek
     * kaydı birikmesin). Aktarım bitince ya da yeni rezervasyon gelince false.
     */
    public function idle(int $propertyId): bool
    {
        $s = $this->state($propertyId);

        return $s['status'] === 'running' && $s['phase'] === 'reservations' && $s['waiting'] && ! $this->reservationsFinished($propertyId)
            && ! DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
                ->whereNotNull('legacy_id')->where('id', '>', (int) $s['last_reservation_id'])->exists();
    }

    /**
     * Rezervasyona alınmamış Fidelio konaklamaları (rezervasyon ham kaydı olup RS PMS'te rezervasyonu olmayan; geçmiş konaklama listesi
     * bunlardan kurulur): gecelerinin promosyonları ve sanal numaraları okunur, ham kayda ve veri farkına yazılır (RS PMS'te gece /
     * rezervasyon olmadığı için tabloya yazılmaz). Ham kayıt id sırasıyla; gece bütçesi rezervasyon aşamasıyla aynı (inceleme Dev2).
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function historyBatch(int $propertyId, array $s): array
    {
        $records = DB::table(LegacyRawRecords::TABLE)->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
            ->where('entity', 'reservations')->where('id', '>', (int) $s['last_history_id'])
            ->whereNotExists(fn ($q) => $q->from('pms_reservations as r')->where('r.property_id', $propertyId)->where('r.legacy_system', FidelioImporter::SYSTEM)
                ->whereColumn('r.legacy_id', LegacyRawRecords::TABLE.'.legacy_id'))
            ->orderBy('id')->limit(self::limit($s))->get(['id', 'legacy_id', 'data']);
        if ($records->isEmpty()) {
            return $this->next($s);
        }
        $ids = $nights = [];
        $total = $taken = 0;
        $last = (int) $s['last_history_id'];
        foreach ($records as $rec) {
            $own = [];
            foreach (LegacyStays::expand((array) json_decode((string) $rec->data, true)) as $row) {
                $n = trim((string) ($row['DETAIL_ID'] ?? ''));
                if (ctype_digit($n)) {
                    $own[$n] = true;
                }
            }
            if ($taken && $total + count($own) > self::MAX_NIGHTS) {
                break;
            }
            $taken++;
            $total += count($own);
            $nights += $own;
            if (ctype_digit(trim((string) $rec->legacy_id))) {
                $ids[] = trim((string) $rec->legacy_id);
            }
            $last = (int) $rec->id;
        }
        $read = $this->read($propertyId, ['promotions'], array_map('strval', array_keys($nights)), $s) + $this->read($propertyId, ['virtual_numbers'], $ids, $s);
        foreach ($this->chunks($read['promotions'], 'RESDETAIL_ID', 100) as $chunk) {
            $this->extras->promotions($propertyId, $chunk);
        }
        foreach ($this->chunks($read['virtual_numbers'], 'RESERVATION_ID', 100) as $chunk) {
            $this->extras->virtualNumbers($propertyId, $chunk);
        }

        return ['last_history_id' => $last, 'history_processed' => (int) $s['history_processed'] + $taken, 'last_rows' => $taken] + $s;
    }

    /**
     * Envanter: RS PMS'in ilk kendi gününden geriye 31 günlük dilimler, Fidelio'nun en eski gününe kadar (iki view'ın MIN(DDATE)'i turda bir
     * kez okunur). En eski gün okunamazsa art arda EMPTY_WINDOWS boş dilimde ya da INVENTORY_FLOOR'da biter. Boş dilimler aynı partide
     * geçilir (en çok EMPTY_WINDOWS). Bir view okunamıyorsa (izin yok) aşama bu turda atlanır: konum ilerlemez, "bitti" yazılmaz (inceleme Dev2 / Dev3).
     *
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function inventoryBatch(int $propertyId, array $s): array
    {
        $before = self::firstOwnDay($propertyId);
        $source = $this->sync->source($propertyId);
        $missing = false;
        $guard = function (string $part, \Closure $read) use (&$s, &$missing) {
            try {
                $out = $read();
                unset($s['notes'][$part]);

                return $out;
            } catch (Throwable $e) {
                if (! str_contains($e->getMessage(), 'ORA-00942')) {
                    throw $e;
                }
                $missing = true;
                $s['notes'][$part] = MigrationNote::make('pms.fidelio_completion.view_missing', ['part' => '@pms.fidelio_completion.parts.'.$part]);

                return null;
            }
        };
        if ($s['inventory_floor'] === null) {   // turda bir kez: Fidelio'nun en eski günü
            $oldest = [];
            try {
                foreach (self::DATE_PARTS as $part) {
                    $oldest[] = $guard($part, fn () => $source->oldestDate($part, $before));
                }
                $s['inventory_floor'] = $missing ? null : (array_filter($oldest) ? min(array_filter($oldest)) : $before);
                $s['inventory_empty'] = 0;
            } catch (Throwable $e) {
                // Sorgu desteklenmiyor (kolon / tür / yetki): yedek sınır. Geçici hata (zaman aşımı vb.) parti hatasıdır: sonraki partide
                // yeniden denenir, en eski gün okunmadan yedeğe geçilmez (inceleme Dev2).
                if (! preg_match('/ORA-(00904|00932|01031)/', $e->getMessage())) {
                    throw $e;
                }
                Log::warning('Fidelio en eski envanter günü sorgusu desteklenmiyor, yedek sınır: '.SafeError::of($e));
                $s['inventory_floor'] = 'fallback';
                $s['inventory_empty'] = 0;
            }
            if ($missing) {
                return $this->next($s);
            }
        }
        $fallback = $s['inventory_floor'] === 'fallback';
        $floor = $fallback ? self::INVENTORY_FLOOR : (string) $s['inventory_floor'];
        $to = $s['inventory_to'] !== null ? min((string) $s['inventory_to'], $before) : $before;
        for ($w = 0; $w < self::EMPTY_WINDOWS; $w++) {
            if ($to <= $floor) {
                return $this->next(['inventory_done' => true, 'inventory_to' => $to] + $s);
            }
            $from = max($floor, CarbonImmutable::parse($to)->subDays(self::INVENTORY_DAYS)->toDateString());
            $rows = [];
            foreach (self::DATE_PARTS as $part) {
                $rows[$part] = $guard($part, fn () => iterator_to_array($source->rowsByDate($part, $from, $to), false)) ?? [];
            }
            // Yalnız biri eksikken pencereler ilerleyip o günler yazılmadan geçilmez
            if ($missing) {
                return $this->next($s);
            }
            if (! $rows['room_beds'] && ! $rows['ooo_beds']) {
                $s['inventory_empty'] = (int) $s['inventory_empty'] + 1;
                $s['inventory_to'] = $to = $from;
                if ($fallback && $s['inventory_empty'] >= self::EMPTY_WINDOWS) {
                    return $this->next(['inventory_done' => true] + $s);
                }

                continue;
            }
            $r = $this->extras->inventory($propertyId, $rows['room_beds'], $rows['ooo_beds'], $before);

            return ['inventory_to' => $from, 'inventory_empty' => 0, 'inventory_written' => (int) $s['inventory_written'] + $r['written'] + $r['updated'],
                'days_read' => (int) $s['days_read'] + $r['days'], 'last_rows' => $r['days']] + $s;
        }

        return ['last_rows' => 0] + $s;
    }

    /**
     * Okuma önce (hiçbir yazma açık değilken). Yalnız view yokluğu (ORA-00942) geçilir ve nota yazılır; diğer okuma hatası partiyi hiçbir
     * şey yazmadan durdurur.
     *
     * @param  list<string>  $parts
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $s
     * @return array<string, list<array<string, mixed>>>
     */
    private function read(int $propertyId, array $parts, array $ids, array &$s): array
    {
        $source = $this->sync->source($propertyId);
        $read = [];
        foreach ($parts as $part) {
            try {
                $read[$part] = $ids ? iterator_to_array($source->rowsByIds($part, $ids), false) : [];
                unset($s['notes'][$part]);
            } catch (Throwable $e) {
                if (! str_contains($e->getMessage(), 'ORA-00942')) {
                    throw $e;
                }
                $read[$part] = [];
                $s['notes'][$part] = MigrationNote::make('pms.fidelio_completion.view_missing', ['part' => '@pms.fidelio_completion.parts.'.$part]);
            }
        }

        return $read;
    }

    /**
     * Kayıt başına gruplanmış kısa işlem dilimleri (aktarım partisi gibi; kilitler kısa).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<list<array<string, mixed>>>
     */
    private function chunks(array $rows, string $key, int $size = FidelioSyncService::WRITE_CHUNK): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[trim((string) ($row[$key] ?? ''))][] = $row;
        }

        return array_map(fn ($chunk) => array_merge(...$chunk), array_chunk(array_values($groups), $size));
    }
}
