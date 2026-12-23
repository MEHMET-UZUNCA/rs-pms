<?php

namespace App\Domain\Migration;

use App\Domain\Migration\Center\ManualChanges;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Support\Audit\Audit;
use App\Support\SafeError;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Eksik kod sonradan açılınca (Geçiş Merkezi → Eksik kodlar → Tanımı aç) ya da elle tanımlanınca, daha önce aktarılmış kayıtların o koda
 * bağlı zorunlu olmayan alanını Fidelio'ya gitmeden ham kayıttan (pms_legacy_raw_records) tamamlar: profilde VIP (VIPCODE), rezervasyonda
 * VIP ve kanal (CHANNELCODE). Zorunlu kodu eksik rezervasyon zaten yazılmaz, aktarım yeniden dener.
 *
 * - Tetik: türün tablosunda artık var olan, bu tamamlamanın henüz işlemediği eksik kod satırı (açılış yolundan bağımsız; bu düzeltmeden
 *   önce açılmış kod da). Yeni kod gelince tur baştan başlar; tur bitince kodlar işlendi sayılır.
 * - Yalnız boş alan doldurulur, alan bazında koruma: profilin alanı personel değiştirmiş / boşaltmışsa, profil anonim ya da RS PMS'te
 *   birleştirilmişse yazılmaz (başka alanı elle değişmiş profilin boş alanı yazılır); rezervasyon RS PMS'te işlem görmüş (aktarım dışı folyo kaydı), durumu elle değişmiş ya da alan elle değiştirilmişse yazılmaz (korunan).
 * - Kod çevirisi: eksik kod satırı Fidelio kodunu (source_code) RS PMS koduna (code) çeviriyorsa (eslesme.json) o kullanılır.
 * - Zamanlayıcı her dakika, aktarım kilidi alınabilirse ve sırada aktarım partisi / istek yoksa, ~15 sn boyunca 500'lük kimlik partileri
 *   işler (kimlik sırasıyla, dizinli; istek içinde tarama yok). Her parti kısa bir işlem: satır kilidi, yeniden denetim, yazma, denetim izi.
 *   Kilit alınamazsa "aktarımın boşluğunu bekliyor" (waiting_since; hata değil): sık ve uzun aktarım partilerinde aktarım bitince tamamlanır.
 */
final class LegacyCodeBackfill
{
    public const KEY = 'fidelio_code_backfill';

    public const BATCH = 500;

    /** Varlık → tür → [Fidelio kolonu, RS PMS kolonu] */
    public const FIELDS = [
        'profiles' => ['vip_levels' => ['VIPCODE', 'vip_level_id']],
        'reservations' => ['vip_levels' => ['VIPCODE', 'vip_level_id'], 'channel_codes' => ['CHANNELCODE', 'channel_code_id']],
    ];

    private const TABLES = ['profiles' => 'pms_profiles', 'reservations' => 'pms_reservations'];

    private const AUDIT = ['profiles' => 'profile', 'reservations' => 'reservation'];

    /** Zamanlayıcı çalıştırmasının süre bütçesi (sn); testte 0: bir parti */
    public static float $budgetSeconds = 15.0;

    /** Zamanlayıcıdan sonra bekleme (sn): aynı dakikadaki aktarım partisi ve canlı eşitleme kilidi önce alır */
    public static int $startDelaySeconds = 10;

    /** @return array<string, mixed> */
    public static function state(int $propertyId): array
    {
        $raw = DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->value('value');

        return array_merge(['status' => 'idle', 'phase' => 'profiles', 'last_id' => 0, 'round' => 0, 'codes' => [], 'done_codes' => [],
            'filled' => ['profiles' => 0, 'reservations' => 0], 'kept' => ['profiles' => 0, 'reservations' => 0], 'checked' => ['profiles' => 0, 'reservations' => 0],
            'started_at' => null, 'finished_at' => null, 'last_run_at' => null, 'last_error' => null, 'waiting_since' => null], (array) json_decode((string) $raw, true));
    }

    /**
     * Var olan ama henüz işlenmemiş eksik kod varsa turu (yeniden) başlatır. $all: bütün çözülmüş kodlarla baştan (ekrandaki "yeniden tara").
     *
     * @return array<string, mixed>
     */
    public static function check(int $propertyId, bool $all = false, ?int $userId = null): array
    {
        return self::mutate($propertyId, function (array $s) use ($propertyId, $all) {
            $resolved = self::resolved($propertyId);
            $new = array_values(array_diff($resolved, $all ? [] : array_merge($s['done_codes'], $s['status'] === 'running' ? $s['codes'] : [])));
            if (! $new && ! ($all && $resolved)) {
                return null;
            }
            $codes = array_values(array_unique(array_merge($s['status'] === 'running' ? $s['codes'] : [], $new)));

            // Yeni kod geçilmiş kayıtları da ilgilendirir: tur baştan, sayaçlar bu turun
            return ['status' => 'running', 'phase' => 'profiles', 'last_id' => 0, 'round' => (int) $s['round'] + 1, 'codes' => $codes,
                'done_codes' => array_values(array_diff($s['done_codes'], $codes)),
                'filled' => ['profiles' => 0, 'reservations' => 0], 'kept' => ['profiles' => 0, 'reservations' => 0], 'checked' => ['profiles' => 0, 'reservations' => 0],
                'started_at' => now()->toDateTimeString(), 'finished_at' => null, 'last_error' => null] + $s;
        }, $userId);
    }

    /**
     * Zamanlayıcı çalıştırması: aktarım kilidi alınamazsa ya da sırada aktarım partisi / istek varsa okumadan döner (sonraki dakika).
     *
     * @return array<string, mixed>|null null: kilit meşgul
     */
    public function run(int $propertyId): ?array
    {
        $s = self::check($propertyId);
        if ($s['status'] !== 'running') {
            return $s;
        }
        $lock = Cache::lock(FidelioSyncService::lockKey($propertyId), FidelioSyncService::LOCK_SECONDS);
        if (! $lock->get()) {
            self::waiting($propertyId, true);   // hata değil: aktarım partisi sürüyor, sonraki dakika yeniden denenir

            return null;
        }
        try {
            $began = microtime(true);
            $batches = 0;
            do {
                if ($this->othersWaiting($propertyId)) {
                    break;
                }
                $s = $this->batch($propertyId);
                $batches++;
            } while ($s['status'] === 'running' && $s['last_error'] === null && microtime(true) - $began < self::$budgetSeconds);

            return self::waiting($propertyId, $batches === 0);
        } finally {
            $lock->release();
        }
    }

    /**
     * Aktarımın boşluğunu bekliyor mu (kilit meşgul ya da sırada aktarım partisi / istek): ekranda "sırada" (hata değil). Bekleme başladığı an
     * kalır; bir parti işlenince kalkar.
     *
     * @return array<string, mixed>
     */
    private static function waiting(int $propertyId, bool $waiting): array
    {
        return self::mutate($propertyId, function (array $s) use ($waiting) {
            if ($s['status'] !== 'running' && ! $s['waiting_since']) {
                return null;
            }
            $since = $waiting && $s['status'] === 'running' ? ($s['waiting_since'] ?? now()->toDateTimeString()) : null;

            return $since === $s['waiting_since'] ? null : ['waiting_since' => $since] + $s;
        });
    }

    /** Sırası gelmiş aktarım imleci ya da sırada bekleyen istek (canlı eşitleme, ekran): yol verilir */
    private function othersWaiting(int $propertyId): bool
    {
        return DB::table('pms_fidelio_sync_requests')->where('property_id', $propertyId)->where('status', 'queued')->exists()
            || app(FidelioSyncService::class)->dueCursor($propertyId) !== null;
    }

    /** @return array<string, mixed> bir partiden sonraki durum */
    public function batch(int $propertyId): array
    {
        $s = self::state($propertyId);
        if ($s['status'] !== 'running') {
            return $s;
        }
        $round = (int) $s['round'];
        $entity = (string) $s['phase'];
        try {
            [$last, $checked, $filled, $kept] = Audit::withSource(FidelioImporter::AUDIT_SOURCE, fn () => $this->fill($propertyId, $entity, (int) $s['last_id']));
            $error = null;
        } catch (Throwable $e) {
            [$last, $checked, $filled, $kept, $error] = [(int) $s['last_id'], 0, 0, 0, Str::limit(SafeError::of($e), 490, '')];
            Log::warning('Fidelio kod tamamlama partisi hata verdi: '.$error);
        }

        return self::mutate($propertyId, function (array $now) use ($round, $entity, $last, $checked, $filled, $kept, $error) {
            if ((int) $now['round'] !== $round || $now['status'] !== 'running' || $now['phase'] !== $entity) {
                return null;   // bu arada yeni kod geldi (tur baştan): bu partinin konumu yazılmaz, yazılan alanlar kalır
            }
            $now['checked'][$entity] += $checked;
            $now['filled'][$entity] += $filled;
            $now['kept'][$entity] += $kept;
            $now['last_run_at'] = now()->toDateTimeString();
            $now['last_error'] = $error;
            if ($error !== null) {
                return $now;
            }
            if ($last === null) {   // aşama bitti
                if ($entity === 'profiles') {
                    return ['phase' => 'reservations', 'last_id' => 0] + $now;
                }

                return ['status' => 'done', 'last_id' => 0, 'finished_at' => now()->toDateTimeString(),
                    'done_codes' => array_values(array_unique(array_merge($now['done_codes'], $now['codes']))), 'codes' => []] + $now;
            }

            return ['last_id' => $last] + $now;
        });
    }

    /** @return array{0: ?int, 1: int, 2: int, 3: int} son kimlik (null: aşama bitti), bakılan, doldurulan, korunan */
    private function fill(int $propertyId, string $entity, int $after): array
    {
        $table = self::TABLES[$entity];
        $fields = self::FIELDS[$entity];
        $rows = DB::table($table)->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)->whereNotNull('legacy_id')
            ->where('id', '>', $after)->where(function ($q) use ($fields) {
                foreach ($fields as [, $column]) {
                    $q->orWhereNull($column);
                }
            })->orderBy('id')->limit(self::BATCH)->get(array_merge(['id', 'legacy_id'], array_column($fields, 1)));
        if ($rows->isEmpty()) {
            return [null, 0, 0, 0];
        }
        $base = fn (string $legacy) => $entity === 'reservations' ? (string) preg_replace('/-\d+$/', '', $legacy) : $legacy;   // çok odalının kardeşi X-2
        $raws = DB::table(LegacyRawRecords::TABLE)->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)->where('entity', $entity)
            ->whereIn('legacy_id', $rows->map(fn ($r) => $base((string) $r->legacy_id))->unique()->values()->all())->pluck('data', 'legacy_id');
        $codes = [];
        foreach ($fields as $kind => $_) {
            $codes[$kind] = self::codes($propertyId, $kind);
        }
        $want = [];   // kayıt id → [kolon → kod id]
        foreach ($rows as $r) {
            $data = (array) json_decode((string) ($raws[$base((string) $r->legacy_id)] ?? ''), true);
            foreach ($fields as $kind => [$column, $target]) {
                if ($r->{$target} !== null) {
                    continue;
                }
                $value = trim((string) ($data['common'][$column] ?? $data['rows'][0][$column] ?? ''));
                if ($value === '' || in_array(Str::upper((string) preg_replace('/\s+/', ' ', $value)), FidelioImporter::PLACEHOLDERS, true)) {
                    continue;
                }
                $id = $codes[$kind]['map'][Str::upper($value)] ?? null;
                if ($id !== null) {
                    $want[(int) $r->id][$target] = $id;
                }
            }
            if (isset($want[(int) $r->id]) && $entity === 'profiles') {
                $want[(int) $r->id]['_fidelio_merged'] = trim((string) ($data['common']['MERGEDTO_PROFILE_ID'] ?? '')) !== '';
            }
        }
        [$filled, $kept] = $want ? DB::transaction(fn () => $this->write($propertyId, $entity, $want)) : [0, 0];

        return [(int) $rows->last()->id, $rows->count(), $filled, $kept];
    }

    /**
     * Kilit, yeniden denetim, yazma (yalnız hâlâ boşsa), denetim izi.
     *
     * @param  array<int, array<string, mixed>>  $want
     * @return array{0: int, 1: int} doldurulan, korunan kayıt
     */
    private function write(int $propertyId, string $entity, array $want): array
    {
        $table = self::TABLES[$entity];
        $ids = array_keys($want);
        sort($ids);
        $columns = array_column(self::FIELDS[$entity], 1);
        $current = DB::table($table)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()
            ->get(array_merge(['id'], $columns, $entity === 'profiles' ? ['merged_into_id', 'anonymized_at'] : ['status']))->keyBy('id');
        $manual = $this->manual($entity, $ids);
        [$filled, $kept] = [0, 0];
        foreach ($want as $id => $values) {
            $row = $current[$id] ?? null;
            $merged = (bool) ($values['_fidelio_merged'] ?? false);
            unset($values['_fidelio_merged']);
            if ($row === null) {
                continue;
            }
            $values = array_filter($values, fn ($v, $column) => $row->{$column} === null, ARRAY_FILTER_USE_BOTH);
            if (! $values) {
                continue;
            }
            if ($this->protected($entity, $row, $merged, $manual[$id] ?? [], array_keys($values))) {
                $kept++;

                continue;
            }
            $q = DB::table($table)->where('id', $id);
            foreach (array_keys($values) as $column) {
                $q->whereNull($column);
            }
            if ($q->update($values + ['updated_at' => now()]) > 0) {
                $filled++;
                Audit::record(self::AUDIT[$entity], $id, 'updated', array_fill_keys(array_keys($values), null), $values,
                    __('pms.migration.missing.backfill.audit'), $propertyId, FidelioImporter::AUDIT_SOURCE);
            }
        }

        return [$filled, $kept];
    }

    /**
     * Personelin elle yazdığı denetim kayıtları (aktarımın kuralı: kaynak boş ya da "manual" ve kullanıcılı): kayıt → değişen kolonlar.
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>>
     */
    private function manual(string $entity, array $ids): array
    {
        $out = [];
        $logs = DB::table('pms_audit_logs')->where('auditable_type', self::AUDIT[$entity])->whereIn('auditable_id', $ids)
            ->whereNotIn('action', ['created', 'row_deleted'])
            ->where(fn ($q) => $q->where('source', 'manual')->orWhere(fn ($w) => $w->whereNull('source')))->whereNotNull('user_id')
            ->get(['auditable_id', 'new_values', 'old_values']);
        foreach ($logs as $l) {
            $out[(int) $l->auditable_id] = array_values(array_unique(array_merge($out[(int) $l->auditable_id] ?? ['*'],
                array_keys((array) json_decode((string) $l->new_values, true)), array_keys((array) json_decode((string) $l->old_values, true)))));
        }

        return $out;
    }

    /** @param list<string> $manual elle değişen kolonlar ('*': elle değişiklik var) @param list<string> $columns */
    private function protected(string $entity, object $row, bool $mergedInFidelio, array $manual, array $columns): bool
    {
        if ($entity === 'profiles') {   // alan bazında: başka alanı elle değişmiş profilin boş VIP'i yazılır (elle yazılan hiçbir şey ezilmez)
            return $row->anonymized_at !== null || (! $mergedInFidelio && $row->merged_into_id !== null) || array_intersect($columns, $manual) !== [];
        }
        if (DB::table('pms_postings')->where('reservation_id', $row->id)->where('source', '<>', 'import')->exists()) {
            return true;   // RS PMS'te işlem görmüş: aktarım üzerine yazmaz
        }
        if (ManualChanges::of((int) $row->id)['status'] && ! in_array($row->status, ['tentative', 'confirmed', 'waitlist', 'inquiry'], true)) {
            return true;   // elle giriş / çıkış / iptal: aktarım dokunmaz
        }

        return array_intersect($columns, $manual) !== [];   // alanı personel değiştirmiş (boşaltmış)
    }

    /**
     * Türün RS PMS kodları ve eksik kod satırlarından Fidelio → RS PMS çevirisi (eslesme.json'la aktarılmışsa source_code → code).
     *
     * @return array{map: array<string, int>}
     */
    private static function codes(int $propertyId, string $kind): array
    {
        $ids = DB::table(LegacyMissingCodes::TABLES[$kind])->where('property_id', $propertyId)->pluck('id', 'code')
            ->mapWithKeys(fn ($id, $c) => [Str::upper((string) $c) => (int) $id])->all();
        $map = $ids;
        foreach (DB::table('pms_legacy_missing_codes')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
            ->where('kind', $kind)->whereNotNull('source_code')->get(['code', 'source_code']) as $m) {
            if (isset($ids[Str::upper((string) $m->code)])) {
                $map[Str::upper((string) $m->source_code)] = $ids[Str::upper((string) $m->code)];
            }
        }

        return ['map' => $map];
    }

    /** @return list<int> tamamlamanın baktığı türlerde, artık RS PMS'te var olan eksik kod satırları */
    private static function resolved(int $propertyId): array
    {
        $kinds = array_keys(array_merge(...array_values(self::FIELDS)));
        $rows = DB::table('pms_legacy_missing_codes')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
            ->whereIn('kind', $kinds)->get(['id', 'kind', 'code']);
        $out = [];
        $existing = [];
        foreach ($rows as $r) {
            $existing[$r->kind] ??= array_fill_keys(DB::table(LegacyMissingCodes::TABLES[$r->kind])->where('property_id', $propertyId)
                ->pluck('code')->map(fn ($c) => Str::upper((string) $c))->all(), true);
            if (isset($existing[$r->kind][Str::upper((string) $r->code)])) {
                $out[] = (int) $r->id;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * @param  \Closure(array<string, mixed>): ?array<string, mixed>  $change  null: yazma
     * @return array<string, mixed>
     */
    private static function mutate(int $propertyId, \Closure $change, ?int $userId = null): array
    {
        return DB::transaction(function () use ($propertyId, $change, $userId) {
            DB::table('pms_settings')->insertOrIgnore(['property_id' => $propertyId, 'key' => self::KEY, 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)->lockForUpdate()->value('id');
            $s = self::state($propertyId);
            $new = $change($s);
            if ($new === null) {
                return $s;
            }
            DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::KEY)
                ->update(['value' => json_encode($new, JSON_UNESCAPED_UNICODE), 'updated_by' => $userId, 'updated_at' => now()]);

            return $new;
        });
    }
}
