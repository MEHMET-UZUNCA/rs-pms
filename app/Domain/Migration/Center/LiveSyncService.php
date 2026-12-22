<?php

namespace App\Domain\Migration\Center;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Inventory\Models\Room;
use App\Domain\Migration\FidelioCurrency;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Paralel dönem canlı eşitlemesi (docs/18-gecis-merkezi.md §3): eski PMS'teki misafir hareketleri RS PMS'e işlenir.
 *
 *  - Pencere: içerideki misafirler + geliş / çıkışı dünden N gün sonrasına kadar olanlar + son değişenler (kaynak bağdaştırıcısı okur).
 *  - Durum geçişleri RS PMS'in kendi servisleriyle yapılır (giriş, çıkış, oda değişimi, iptal, no-show); eşitleme kaynağı işaretlenir.
 *    Eşitlemeyle çıkışta ödeme istenmez; bakiyesiz folyo kapanır ("eşitlemeyle kapandı"), bakiyeli folyo açık kalır.
 *  - Alan düzeyi koruma (SORU-8): personel RS PMS'te bir alanı (durum, oda, tarihler, kişi sayısı, fiyat) elle değiştirdiyse yalnız o alana
 *    dokunulmaz; fark "elle yapılan korundu" olarak yazılır ve mutabakatta görünür. Diğer alanlar kaynaktan gelmeye devam eder.
 *  - Elle yapılan durum yalnız o geçişi korur: kaynak yaşam döngüsünde ilerideyse (RS içeride ↔ kaynak çıkmış / iptal / no-show;
 *    RS rezerve ↔ kaynak iptal) kaynağın olayı uygulanır ve "elle yapılandan sonra uygulandı" yazılır (HATA-30).
 *  - Güvenlik ağı: eşitleme dolu bir odaya ikinci içerideki misafiri koymaz ("oda dolu: <rez>" hatası, mutabakatta görünür).
 *    Eşitlemeyle çıkan misafirin folyosunda bakiye varsa folyo açık kalır ve mutabakatta işaretlenir.
 *  - Yeni ve değişmiş (içeride olmayan) rezervasyonlar kaynağın aktarım kurallarıyla yazılır; korunan alanlar aktarımda RS PMS'teki değerle kalır.
 *  - Her değişiklik pms_migration_changes'e: alan, eski → yeni, sonuç.
 */
class LiveSyncService
{
    /** İşlem sırası: önce çıkış / iptal (oda boşalsın), sonra oda değişimi, sonra giriş. */
    private const ORDER = ['checked_out' => 0, 'cancelled' => 1, 'no_show' => 2, 'in_house' => 3];

    private const ACTIVE = ['confirmed', 'tentative', 'waitlist', 'inquiry'];

    /** Yaşam döngüsünde sıra: rezerve → içeride → kapanmış (çıkış / iptal / no-show). */
    private const RANK = ['inquiry' => 0, 'waitlist' => 0, 'tentative' => 0, 'confirmed' => 0, 'in_house' => 1, 'checked_out' => 2, 'cancelled' => 2, 'no_show' => 2];

    /** Alan düzeyi elle değişiklik: grup → değişiklik kaydında (pms_audit_logs) aranan rezervasyon alanları. */
    public const MANUAL_FIELDS = ManualChanges::FIELDS;

    /** @var array<string, int> */
    private array $stats = [];

    public function __construct(private readonly ReservationService $reservations) {}

    /** Zamanlayıcıdan: modül açık ve aralık dolduysa çalışır. */
    /** @var list<int> bu turda odasından çıkan içerideki rezervasyonlar (oda takası) */
    private array $vacating = [];

    /** @var array<int, array<string, bool>> tur içi elle değişiklik bayrakları (HATA-50: toplu okunur) */
    private array $manualCache = [];

    /** @var array<string, int> oda numarası → id (tur içi) */
    private array $roomIds = [];

    public function runDue(int $propertyId): ?array
    {
        $settings = MigrationSettings::for($propertyId);
        if (! $settings->active('live_sync')) {
            return null;
        }
        $last = MigrationSettings::state($propertyId, 'live_sync')['last_run_at'] ?? null;
        if ($last && CarbonImmutable::parse($last)->gt(now()->subMinutes(max(1, (int) $settings->get('live_sync', 'every_minutes')))->addSeconds(20))) {
            return null;
        }

        return $this->run($propertyId);
    }

    /**
     * Fidelio parti aktarımıyla aynı kilit (FidelioSyncService::lockKey): parti sürerken bu tur atlanır ("busy"), son çalışma zamanı
     * yazılmaz, sonraki zamanlayıcı turunda yeniden denenir.
     *
     * @return array<string, int|string>
     */
    public function run(int $propertyId, ?int $userId = null, ?string $owner = null): array
    {
        // $owner: ayrı süreçte (pms:fidelio-request), üst sürecin aldığı kilit devralınır, bırakılmaz (kesin süre sınırı, docs/06 §6.6)
        $lock = $owner !== null ? Cache::restoreLock(FidelioSyncService::lockKey($propertyId), $owner)
            : Cache::lock(FidelioSyncService::lockKey($propertyId), FidelioSyncService::LOCK_SECONDS);
        if ($owner !== null ? ! $lock->isOwnedByCurrentProcess() : ! $lock->get()) {
            return ['read' => 0, 'applied' => 0, 'applied_after_manual' => 0, 'kept_manual' => 0, 'failed' => 0, 'waiting' => 0, 'flagged' => 0, 'imported' => 0, 'busy' => 1];
        }
        try {
            return $this->runLocked($propertyId, $userId);
        } finally {
            if ($owner === null) {
                $lock->release();
            }
        }
    }

    /** Zamanlayıcıya göre sırası geldi mi (modül açık ve aralık doldu); runDue'nun okumasız denetimi. */
    public function due(int $propertyId): bool
    {
        $settings = MigrationSettings::for($propertyId);
        if (! $settings->active('live_sync')) {
            return false;
        }
        $last = MigrationSettings::state($propertyId, 'live_sync')['last_run_at'] ?? null;

        return ! ($last && CarbonImmutable::parse($last)->gt(now()->subMinutes(max(1, (int) $settings->get('live_sync', 'every_minutes')))->addSeconds(20)));
    }

    /** @return array<string, int|string> */
    private function runLocked(int $propertyId, ?int $userId): array
    {
        $settings = MigrationSettings::for($propertyId);
        $adapter = SourceRegistry::pms($settings->pmsSource());
        $this->stats = ['read' => 0, 'applied' => 0, 'applied_after_manual' => 0, 'kept_manual' => 0, 'failed' => 0, 'waiting' => 0, 'flagged' => 0, 'imported' => 0];
        MigrationSettings::remember($propertyId, 'live_sync', ['last_run_at' => now()->toDateTimeString()]);
        try {
            $records = $adapter->liveReservations($propertyId, (int) $settings->get('live_sync', 'days_ahead'));
            $this->stats['read'] = count($records);
            usort($records, fn ($a, $b) => (self::ORDER[$a['status']] ?? 9) <=> (self::ORDER[$b['status']] ?? 9));
            $existing = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $adapter->legacySystem())
                ->whereIn('legacy_id', array_column($records, 'id'))->pluck('id', 'legacy_id')->all();
            // Çok odalı kaynak rezervasyonu RS PMS'te X, X-2, X-3 …: durum değişikliği hepsine işler (denetim bulgu 3)
            $siblings = $this->siblings($propertyId, $adapter->legacySystem(), array_keys($existing));
            $import = [];
            // HATA-50: rezervasyonlar, elle değişiklik bayrakları ve oda numaraları tek seferde okunur (kayıt başına sorgu yok)
            $models = Reservation::query()->whereIn('id', array_merge(array_values($existing), array_merge([0], ...array_values(array_map('array_values', $siblings)))))->get()->keyBy('id');
            $this->preloadManual($models);
            $this->roomIds = DB::table('pms_rooms')->where('property_id', $propertyId)->pluck('id', 'number')->map(fn ($id) => (int) $id)->all();
            SyncContext::run($adapter->syncSource(), function () use ($records, $existing, $siblings, $propertyId, $userId, &$import, $adapter, $models) {
                // İki tur: oda takası (A ↔ B) ilk turda çakışırsa ikinci turda yerine oturur
                $retry = [];
                $this->vacating = $this->vacating($propertyId, $records, $existing, $models);
                foreach ($records as $rec) {
                    $id = $existing[$rec['id']] ?? null;
                    if (! $id) {
                        if (! in_array($rec['status'], ['checked_out', 'cancelled', 'no_show'], true)) {
                            $import[] = $rec;
                        }

                        continue;
                    }
                    $r = $models[$id] ?? Reservation::query()->findOrFail($id);
                    $rest = $this->apply($propertyId, $r, $rec, $userId, false);
                    if ($rest) {
                        $retry[] = [$id, $rec];
                    }
                    // Kardeşler: aynı durum (oda kaynakta yalnız başta); oda sayısı düştüyse fazlası iptal
                    $rooms = max(1, (int) ($rec['rooms'] ?? 1));
                    foreach ($siblings[$rec['id']] ?? [] as $n => $sid) {
                        // Kendi kimliğiyle günlüğe: odasız kardeşin girişi yapılamazsa hata her turda yeni satır değil, tekrar sayısı olur
                        $sib = ['id' => $rec['id'].'-'.$n, 'room' => null, 'status' => $n > $rooms ? 'cancelled' : $rec['status']] + $rec;
                        if ($this->apply($propertyId, $models[$sid] ?? Reservation::query()->findOrFail($sid), $sib, $userId, false)) {
                            $retry[] = [$sid, $sib];
                        }
                    }
                    if (($keep = $this->refreshable($r, $rec)) !== null) {
                        $import[] = $rec + ['keep' => $keep];
                    }
                }
                foreach ($retry as [$id, $rec]) {
                    $this->apply($propertyId, Reservation::query()->findOrFail($id), $rec, $userId, true);
                }
                $import = array_values(array_filter($import, fn ($rec) => $this->roomFree($propertyId, $rec)));
                if ($import) {
                    $this->import($propertyId, $adapter, $import, $userId);
                }
            });
            $this->manualCache = [];
            MigrationSettings::remember($propertyId, 'live_sync', ['last_ok_at' => now()->toDateTimeString(), 'last_error' => null, 'last_stats' => $this->stats]);
        } catch (Throwable $e) {
            $this->manualCache = [];
            MigrationSettings::remember($propertyId, 'live_sync', ['last_error' => Str::limit(\App\Support\SafeError::of($e), 300, ''), 'last_error_at' => now()->toDateTimeString()]);
            $this->stats['error'] = Str::limit(\App\Support\SafeError::of($e), 300, '');
        }

        return $this->stats;
    }

    /**
     * Bir rezervasyonun durum, oda ve çıkış tarihini kaynağa uydurur.
     *
     * @param  array<string, mixed>  $rec
     * @return bool oda çakışması nedeniyle ikinci tura kalan iş var mı
     */
    private function apply(int $propertyId, Reservation $r, array $rec, ?int $userId, bool $lastTry): bool
    {
        $manual = $this->manual($r);
        $target = (string) $rec['status'];
        $roomId = $rec['room'] ? ($this->roomIds[(string) $rec['room']] ?? DB::table('pms_rooms')->where('property_id', $propertyId)->where('number', $rec['room'])->value('id')) : null;
        $retry = false;

        if ($target !== $r->status) {
            // Elle yapılan geçiş korunur; kaynak yaşam döngüsünde ilerideyse (yeni olay) kaynağınki uygulanır (HATA-30)
            $ahead = (self::RANK[$target] ?? 0) > (self::RANK[$r->status] ?? 0);
            if ($manual['status'] && ! $ahead) {
                $this->log($r, (string) $rec['id'], 'status', $r->status, $target, 'kept_manual');
            } else {
                $from = $r->status;
                $ok = $this->attempt($r, (string) $rec['id'], 'status', $from, $target, function () use ($r, $from, $target, $roomId, $userId, $propertyId, $rec) {
                    // A1: kilitle yeniden bak; okunduktan sonra durum değiştiyse ya da elle geçiş yapıldıysa (kaynak ilerde değilse) dokunulmaz
                    $this->relock($r);
                    if ($r->status !== $from || (ManualChanges::of((int) $r->id, $r->room_assigned_by)['status'] && (self::RANK[$target] ?? 0) <= (self::RANK[$r->status] ?? 0))) {
                        throw new KeptManual;
                    }
                    if ($target === 'in_house') {   // güvenlik ağı: dolu odaya ikinci içerideki misafir konmaz
                        $this->assertRoomFree($propertyId, $roomId ?? $r->room_id, $r, $rec);
                    }
                    $this->transition($propertyId, $r, $target, $roomId, $userId);
                }, ! $lastTry && $target === 'in_house', $manual['status'] ? 'applied_after_manual' : 'applied');
                $retry = $retry || $ok === null;
                $r->refresh();
                if ($ok && $target === 'checked_out') {
                    $this->flagOpenBalance($r, (string) $rec['id']);
                }
            }
        }

        // Oda: içeride ya da gelecek rezervasyonda kaynağın odası (eşitleme durumu değiştirmediyse de)
        if ($roomId && (int) $r->room_id !== (int) $roomId && in_array($r->status, ['in_house', 'confirmed', 'tentative'], true)) {
            $old = $r->room_id ? DB::table('pms_rooms')->where('id', $r->room_id)->value('number') : null;
            if ($manual['room']) {
                $this->log($r, (string) $rec['id'], 'room', $old, $rec['room'], 'kept_manual');
            } else {
                // Dolu odaya ilgisiz ikinci misafir konmaz; aynı turda odasından çıkan (takas) sayılmaz (HATA-46)
                $ok = $this->attempt($r, (string) $rec['id'], 'room', $old, $rec['room'], function () use ($r, $roomId, $userId, $propertyId, $rec) {
                    $this->relock($r);   // A1
                    if (ManualChanges::of((int) $r->id, $r->room_assigned_by)['room'] || ! in_array($r->status, ['in_house', 'confirmed', 'tentative'], true)) {
                        throw new KeptManual;
                    }
                    if ($r->status === 'in_house') {
                        $this->assertRoomFree($propertyId, (int) $roomId, $r, $rec);
                    }
                    $this->reservations->assignRoom($r, Room::query()->findOrFail($roomId), $userId, null, $this->vacating);
                }, ! $lastTry);
                $retry = $retry || $ok === null;
                $r->refresh();
            }
        }

        // Çıkış tarihi (uzatma / erken çıkış haberi): içerideki misafirde; gelecek rezervasyonların tarihleri aktarımla güncellenir
        if ($r->status === 'in_house' && $rec['departure'] && $r->departure_date->toDateString() !== $rec['departure'] && $target === 'in_house') {
            if ($manual['dates']) {
                $this->log($r, (string) $rec['id'], 'departure', $r->departure_date->toDateString(), (string) $rec['departure'], 'kept_manual');
            } else {
                // Gece fiyatı kaynağınki (RATECODEAMOUNT / elle fiyat): RS PMS'te fiyat kodunun tutarı olmasa da uzatma işlenir (HATA-31)
                $this->attempt($r, (string) $rec['id'], 'departure', $r->departure_date->toDateString(), (string) $rec['departure'],
                    function () use ($r, $rec, $userId) {
                        $this->relock($r);   // A1
                        if ($r->status !== 'in_house' || ManualChanges::of((int) $r->id, $r->room_assigned_by)['dates']) {
                            throw new KeptManual;
                        }
                        $this->reservations->changeDates($r, $r->arrival_date->toDateString(), (string) $rec['departure'], $userId,
                            $this->sourcePrices($rec, $r->arrival_date->toDateString(), (string) $rec['departure'], $r), allowPast: true);
                    }, false);
                $r->refresh();
            }
        }

        return $retry;
    }

    private function setOption(Reservation $r, string $target, ?int $userId): void
    {
        $from = $r->status;
        $r->update(['status' => $target, 'updated_by' => $userId]);
        DB::table('pms_reservation_status_logs')->insert(['reservation_id' => $r->id, 'from_status' => $from, 'to_status' => $target,
            'business_date' => DB::table('pms_properties')->where('id', $r->property_id)->value('current_business_date'), 'user_id' => $userId, 'created_at' => now()]);
        app(AvailabilityService::class)->rebuild((int) $r->property_id, $r->arrival_date, $r->departure_date->subDay()->max($r->arrival_date));
    }

    /**
     * Çok odalı rezervasyonların kardeşleri: kaynak kimliği → [oda sırası (2, 3, …) → RS PMS kimliği].
     *
     * @param  list<string>  $legacyIds
     * @return array<string, array<int, int>>
     */
    private function siblings(int $propertyId, string $system, array $legacyIds): array
    {
        $out = [];
        foreach (array_chunk(array_map('strval', $legacyIds), 200) as $part) {
            $rows = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $system)
                ->where(function ($q) use ($part) {
                    foreach ($part as $id) {
                        $q->orWhere('legacy_id', 'like', $id.'-%');
                    }
                })->get(['id', 'legacy_id']);
            foreach ($rows as $row) {
                if (preg_match('/^(.+)-(\d+)$/', (string) $row->legacy_id, $m) && in_array($m[1], $part, true)) {
                    $out[$m[1]][(int) $m[2]] = (int) $row->id;
                }
            }
        }
        foreach ($out as &$list) {
            ksort($list);
        }

        return $out;
    }

    private function releaseAuthorizations(Reservation $r): Reservation
    {
        app(\App\Domain\Reservations\Services\ReservationOptionsService::class)->releaseAuthorizations($r);

        return $r;
    }

    private function transition(int $propertyId, Reservation $r, string $target, ?int $roomId, ?int $userId): void
    {
        $room = fn () => $roomId && (int) $r->room_id !== (int) $roomId
            ? $this->reservations->assignRoom($r, Room::query()->findOrFail($roomId), $userId) : $r;
        match (true) {
            // Opsiyon ↔ kesin (denetim bulgu 4): yalnız durum; satış türü değiştiği için envanter yeniden sayılır
            in_array($target, ['confirmed', 'tentative'], true) && in_array($r->status, ['confirmed', 'tentative'], true) => $this->setOption($r, $target, $userId),
            $target === 'in_house' && in_array($r->status, ['confirmed', 'tentative'], true) => $this->reservations->checkIn($room(), $userId),
            $target === 'in_house' && in_array($r->status, ['cancelled', 'no_show'], true) => (function () use ($r, $room, $userId) {
                $this->reservations->reinstate($r, $userId);
                $r->refresh();
                $this->reservations->checkIn($room(), $userId);
            })(),
            // HATA-57: kaynakta çıkış yapıldı — tekli çıkıştaki gibi kart ön provizyonları da bırakılır
            $target === 'checked_out' && $r->status === 'in_house' => $this->releaseAuthorizations($this->reservations->checkOut($r, $userId)),
            $target === 'checked_out' && in_array($r->status, ['confirmed', 'tentative'], true) => $this->releaseAuthorizations($this->reservations->checkOut($this->reservations->checkIn($room(), $userId), $userId)),
            $target === 'cancelled' && in_array($r->status, self::ACTIVE, true) => $this->reservations->cancel($r, $this->cancelReason($propertyId), $userId),
            $target === 'no_show' && in_array($r->status, ['confirmed', 'tentative'], true) => $this->reservations->noShow($r, $userId),
            // RS PMS'te elle (deneme) giriş yapılmış, kaynakta iptal / no-show: giriş geri alınır, sonra kaynağın durumu
            in_array($target, ['cancelled', 'no_show'], true) && $r->status === 'in_house' => (function () use ($r, $target, $userId, $propertyId) {
                $undone = $this->reservations->undoCheckIn($r, $userId);
                $target === 'cancelled' ? $this->reservations->cancel($undone, $this->cancelReason($propertyId), $userId) : $this->reservations->noShow($undone, $userId);
            })(),
            in_array($target, ['confirmed', 'tentative'], true) && $r->status === 'in_house' => $this->reservations->undoCheckIn($r, $userId),
            in_array($target, ['confirmed', 'tentative'], true) && in_array($r->status, ['cancelled', 'no_show'], true) => $this->reservations->reinstate($r, $userId),
            default => throw new \RuntimeException(MigrationNote::make('pms.migration.unsupported', ['from' => $r->status, 'to' => $target])),
        };
    }

    /**
     * İşlemi dener ve kaydeder. Oda çakışmasında ilk turda kayıt yazmadan ikinci tura bırakır.
     *
     * @return bool|null true başarılı · false hatalı · null ikinci tura kaldı
     */
    private function attempt(Reservation $r, string $legacy, string $field, ?string $old, ?string $new, \Closure $action, bool $deferOnClash, string $result = 'applied'): ?bool
    {
        try {
            DB::transaction(fn () => $action());
            $this->log($r, $legacy, $field, $old, $new, $result);

            return true;
        } catch (KeptManual) {   // kilitle bakıldığında elle değişmiş: geri alındı
            $r->refresh();
            $this->log($r, $legacy, $field, $old, $new, 'kept_manual');

            return false;
        } catch (Throwable $e) {
            \App\Support\Database\LockConflict::rethrow($e);   // 1205 / 1213: tur geri alınır, yeniden denenir
            if ($deferOnClash) {
                return null;
            }
            $this->log($r, $legacy, $field, $old, $new, self::roomOccupied($e) ? 'waiting' : 'failed', \App\Support\SafeError::of($e));

            return false;
        }
    }

    /**
     * Rezervasyonu ortak kilit sırasıyla kilitler ve modeli kilitli (son) hâliyle tazeler: denetim ve yazma aynı işlemde (inceleme A1, A2).
     * Ekran işlemleriyle aynı sıra: paylaşım grubunun bütün rezervasyonları id sırasıyla (yalnız bu satır değil; paylaşımlı odada ters sıra
     * 1213 doğurur), sonra oda. ReservationService::lockForWrite varsa (birleşik dal) o kullanılır.
     */
    private function relock(Reservation $r): void
    {
        if (method_exists($this->reservations, 'lockForWrite')) {
            $this->reservations->lockForWrite($r);

            return;
        }
        FidelioImporter::lockReservations([(int) $r->id]);
        $r->setRawAttributes(Reservation::query()->whereKey($r->id)->firstOrFail()->getAttributes(), true);
    }

    /**
     * Personelin RS PMS'te elle değiştirdiği alanlar (SORU-8, alan düzeyi): durum (giriş, çıkış, iptal, no-show, geri alma), oda (atama / değişim),
     * tarihler, kişi sayısı, fiyat (fiyat kodu / elle fiyat). Tarih / kişi / fiyat değişiklik kaydından (pms_audit_logs) okunur: kaynağı "manual"
     * olan, ya da kaynak sütunu öncesinden kalmış ve bir kullanıcının yaptığı güncelleme. Eski PMS aktarımı denetim kaydı yazmaz.
     *
     * @return array{status: bool, room: bool, dates: bool, pax: bool, rate: bool}
     */
    public function manual(Reservation $r): array
    {
        if (isset($this->manualCache[$r->id])) {
            return ['room' => $this->manualCache[$r->id]['room'] || $r->room_assigned_by !== null] + $this->manualCache[$r->id];
        }
        $out = ManualChanges::of((int) $r->id, $r->room_assigned_by);   // parti aktarımıyla ortak kural

        return $out;
    }

    /**
     * manual() bayraklarını turdaki tüm rezervasyonlar için üç sorguyla okur. Eşitlemenin kendi işlemleri "manual" kaynaklı
     * olmadığından bayraklar tur içinde değişmez.
     *
     * @param  \Illuminate\Support\Collection<int, Reservation>  $models
     */
    private function preloadManual($models): void
    {
        $this->manualCache = [];
        $ids = $models->keys()->all();
        if (! $ids) {
            return;
        }
        $blank = ['status' => false, 'room' => false] + array_fill_keys(array_keys(self::MANUAL_FIELDS), false);
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($chunk as $id) {
                $this->manualCache[$id] = $blank;
            }
            foreach (DB::table('pms_reservation_status_logs')->whereIn('reservation_id', $chunk)->where('source', 'manual')->whereNotNull('from_status')->distinct()->pluck('reservation_id') as $id) {
                $this->manualCache[(int) $id]['status'] = true;
            }
            foreach (DB::table('pms_reservation_room_moves')->whereIn('reservation_id', $chunk)->where('source', 'manual')->distinct()->pluck('reservation_id') as $id) {
                $this->manualCache[(int) $id]['room'] = true;
            }
            $logs = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->whereIn('auditable_id', $chunk)->whereIn('action', ['updated', 'status_changed'])
                ->where(fn ($q) => $q->where('source', 'manual')->orWhere(fn ($w) => $w->whereNull('source')->whereNotNull('user_id')))
                ->get(['auditable_id', 'new_values']);
            foreach ($logs as $log) {
                $changed = array_keys((array) json_decode((string) $log->new_values, true));
                foreach (self::MANUAL_FIELDS as $group => $fields) {
                    $this->manualCache[(int) $log->auditable_id][$group] = $this->manualCache[(int) $log->auditable_id][$group] || array_intersect($fields, $changed) !== [];
                }
            }
        }
    }

    /**
     * Kaynak kaydın özeti (HATA-50): alanlar ve ham satırlar sıralı; korunan alan grupları dahil.
     *
     * @param  array<string, mixed>  $rec
     */
    /**
     * SORU-14: özete giren kaynak kolonları — yalnız aktarımın okuduğu kolonlar. Fidelio'nun türettiği / kullanılmayan kolonlar
     * (CURRENT_DETAIL_ID, CURRENTROOM*, CALCULATEDSTATUS* — durum $rec['status'] ile zaten özette —, EXCHANGERATE, POSTAMOUNT,
     * TOTAL_*, NETPOSTAMOUNT, varış istatistikleri; docs/fidelio/kolon-kolon.md "Türetilir / Kullanılmaz") her turda değişse de
     * rezervasyon yeniden aktarılmaz.
     */
    public const HASH_COLUMNS = ['ACTUAL_ARRIVALTIME', 'AGENTNAME_ID', 'ARRIVALDATE', 'ARRIVALTIME', 'BILLINGINFO', 'BOOKER', 'CA1', 'CA2', 'CA3', 'CANCEL',
        'CHANNELCODE', 'CHILDREN', 'CHTEXT', 'COMPANYNAME_ID', 'COMPLIMENT', 'CREATED_DATE', 'CREATED_USER', 'CREATED_USERNAME', 'CREDITLIMIT', 'CRSRESNR',
        'CURRENCY', 'DEPARTUREDATE', 'DEPARTURETIME', 'DETAIL_DATE', 'DETAIL_ID', 'EXPECTED_ARRIVALTIME', 'EXPECTED_DEPARTURETIME', 'FOREIGNNETRATECODEAMOUNT',
        'FOREIGNRATECODEAMOUNT', 'FOREIGNRATEMANUAL', 'FREECHILD', 'GUARANTEECODE', 'GUESTNAME', 'HOUSE', 'MARKETCODE', 'NETRATECODEAMOUNT', 'NOOFADULTS',
        'NOOFROOMS', 'ORIGINAL_DEPARTUREDATE', 'OTHERCA', 'PACKAGEAMOUNT', 'PACKAGEAMOUNT_INCLUDED', 'PACKAGEFOREIGNAMOUNT', 'PACKAGEFOREIGNAMOUNT_INCLUDED',
        'PARTY_LONGDESC', 'POSDISCOUNT', 'PROFILE_ID', 'RATECODE', 'RATECODEAMOUNT', 'RATEMANUAL', 'RATEROOMTYPE', 'REMARKS', 'RESERVATIONSTATUS',
        'RESERVATION_ID', 'ROOMNUMBER', 'ROOMTYPE', 'SALEDATE', 'SHARENUMBER', 'SOURCECODE', 'SOURCENAME', 'VIPCODE'];

    public static function hash(array $rec): string
    {
        $norm = function ($v) use (&$norm) {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($norm, $v);
            array_is_list($v) ? null : ksort($v);

            return $v;
        };
        unset($rec['rooms']);   // türetilmiş (NOOFROOMS ham satırda); önceki özetler geçerli kalsın
        $rec = $norm($rec);
        if (isset($rec['raw']) && is_array($rec['raw'])) {
            // Satır başına bir kez kodlanır, sonra sıralanır (karşılaştırmada her seferinde json_encode yok)
            $only = array_flip(self::HASH_COLUMNS);
            $raw = array_map(fn ($row) => (string) json_encode(is_array($row) ? array_intersect_key($row, $only) : $row), array_values($rec['raw']));
            sort($raw, SORT_STRING);
            $rec['raw'] = $raw;
        }
        if (isset($rec['keep']) && is_array($rec['keep'])) {
            sort($rec['keep']);
        }

        return sha1((string) json_encode($rec));
    }

    /**
     * Aktarımla tazelenecek mi: gelecek (içeride / kapanmış değil) ve durumu kaynağınkiyle aynı. Dönen liste aktarımda korunacak
     * (elle değiştirilmiş) alan gruplarıdır; null tazelenmez.
     *
     * @return list<string>|null
     */
    private function refreshable(Reservation $r, array $rec): ?array
    {
        if (! in_array($r->status, self::ACTIVE, true) || $r->status !== $rec['status']) {
            return null;
        }
        $m = $this->manual($r);
        $keep = array_keys(array_filter(['dates' => $m['dates'], 'room' => $m['room'], 'pax' => $m['pax'], 'rate' => $m['rate'], 'comments' => $m['comments'], 'share' => $m['share'] ?? false]));
        // HATA-50: kaynak satırı ve korunan alanlar son aktarımdakiyle aynıysa yeniden aktarılmaz (RS PMS'te elle değişiklik özeti siler)
        if ($r->legacy_hash !== null && hash_equals($r->legacy_hash, self::hash($rec + ['keep' => $keep]))) {
            return null;
        }
        if ($m['dates'] && $rec['arrival'] && ($r->arrival_date->toDateString() !== $rec['arrival'] || $r->departure_date->toDateString() !== $rec['departure'])) {
            $this->log($r, (string) $rec['id'], 'dates', $r->arrival_date->toDateString().' – '.$r->departure_date->toDateString(), $rec['arrival'].' – '.$rec['departure'], 'kept_manual');
        }

        return $keep;
    }

    /**
     * Kaynağın gece fiyatları (tarih → tutar): elle fiyat, yoksa fiyat kodu tutarı. Kaynakta satırı olmayan geceye son bilinen tutar.
     * Dövizli rezervasyonda (CURRENCY → FidelioCurrency, yerel değil) dövizli kolonlar (FOREIGNRATEMANUAL / FOREIGNRATECODEAMOUNT): gece
     * tutarı rezervasyonun para birimindedir (aktarımla aynı kural). TRL yerel sayılır (TRY).
     *
     * @param  array<string, mixed>  $rec
     * @return array<string, float>
     */
    private function sourcePrices(array $rec, string $from, string $to, ?Reservation $r = null): array
    {
        $byDate = [];
        $fx = new FidelioCurrency;
        $base = $r ? (string) DB::table('pms_properties')->where('id', $r->property_id)->value('base_currency') : null;
        foreach ((array) ($rec['raw'] ?? []) as $row) {
            $date = substr((string) ($row['DETAIL_DATE'] ?? ''), 0, 10);
            $raw = trim((string) ($row['CURRENCY'] ?? ''));
            $currency = $raw === '' ? ($r?->currency_code ?? $base) : $fx->code($raw);
            if ($currency === null) {
                continue;   // bilinmeyen para birimi: tahmin yok, gece fiyatı verilmez (fiyat kodundan hesaplanır ya da işlem hata verir)
            }
            $foreign = $base !== null && $currency !== $base;
            $amount = $row[$foreign ? 'FOREIGNRATEMANUAL' : 'RATEMANUAL'] ?? null;
            $amount = $amount === null || $amount === '' ? ($row[$foreign ? 'FOREIGNRATECODEAMOUNT' : 'RATECODEAMOUNT'] ?? null) : $amount;
            if ($date !== '' && is_numeric(str_replace(',', '.', (string) $amount))) {
                $byDate[$date] = round((float) str_replace(',', '.', (string) $amount), 2);
            }
        }
        if (! $byDate) {
            return [];
        }
        ksort($byDate);
        $out = [];
        $last = reset($byDate);
        for ($d = CarbonImmutable::parse($from); $d->lt(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $last = $byDate[$d->toDateString()] ?? $last;
            $out[$d->toDateString()] = $last;
        }

        return $out;
    }

    /**
     * Bu turda odasından çıkacak içerideki rezervasyonlar: kaynağın odası farklı ve oda elle değiştirilmemiş. Oda takasında
     * (A → B'nin odası, B → A'nın odası) sıra ne olursa olsun hedef odadaki bu misafirler "dolu" sayılmaz (HATA-46).
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, int>  $existing
     * @return list<int>
     */
    private function vacating(int $propertyId, array $records, array $existing, $models = null): array
    {
        $out = [];
        $numbers = array_flip($this->roomIds);
        foreach ($records as $rec) {
            $id = $existing[$rec['id']] ?? null;
            if (! $id || $rec['status'] !== 'in_house' || ! $rec['room']) {
                continue;
            }
            $r = $models[$id] ?? Reservation::query()->find($id);
            $current = $r?->room_id ? ($numbers[(int) $r->room_id] ?? DB::table('pms_rooms')->where('id', $r->room_id)->value('number')) : null;
            if ($r && $r->status === 'in_house' && $current !== null && (string) $current !== (string) $rec['room'] && ! $this->manual($r)['room']) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * Odadaki (başka) içerideki misafir: paylaşım (share) ortağı, bu turda odasından çıkan ve günübirlik sayılmaz; gelen kayıt günübirlikse
     * oda dolu sayılmaz (Fidelio'da günübirlik ile konaklayan, birden çok günübirlik aynı odada aynı gün olur; canlı veri 22.12.2026).
     * Paylaşım grubu kaynağın bütün gecelerindeki SHARENUMBER'lardan (FidelioImporter::shareGroupFor).
     */
    private function occupant(int $propertyId, ?int $roomId, ?Reservation $r, array $rec): ?object
    {
        $raw = (array) ($rec['raw'] ?? []);
        $head = $raw[0] ?? [];
        if (! $roomId || ($head && FidelioImporter::dayUse((int) ($head['CALCULATEDSTATUS'] ?? 0), FidelioImporter::date((string) ($head['ARRIVALDATE'] ?? '')),
            FidelioImporter::date((string) ($head['DEPARTUREDATE'] ?? ''))))) {
            return null;
        }
        $shares = array_values(array_filter([$r?->share_group_id, FidelioImporter::shareGroupFor($propertyId, $raw)]));

        return DB::table('pms_reservations')->where('property_id', $propertyId)->where('room_id', $roomId)->where('status', 'in_house')->where('is_day_use', false)
            ->when($r, fn ($q) => $q->where('id', '<>', $r->id))->when($this->vacating, fn ($q) => $q->whereNotIn('id', $this->vacating))
            ->where(fn ($q) => $q->whereNull('legacy_id')->orWhere('legacy_id', '<>', (string) $rec['id']))
            ->when($shares, fn ($q) => $q->where(fn ($w) => $w->whereNull('share_group_id')->orWhereNotIn('share_group_id', $shares)))
            ->first(['id', 'confirmation_number', 'legacy_id']);
    }

    private function assertRoomFree(int $propertyId, ?int $roomId, ?Reservation $r, array $rec): void
    {
        if ($o = $this->occupant($propertyId, $roomId, $r, $rec)) {
            throw new \RuntimeException(MigrationNote::make('pms.migration.room_occupied', ['res' => $o->confirmation_number ?: '#'.$o->legacy_id]));
        }
    }

    /**
     * "Oda dolu": hata değil bekleme (sonuç `waiting`). Kayıt her turda yeniden denenir; değişiklik kaydında aynı satırın sayacı artar
     * (×n, ilk / son görülme), hata sayacı şişmez. Oda boşalınca kendiliğinden işlenir.
     */
    private static function roomOccupied(Throwable $e): bool
    {
        return str_contains($e->getMessage(), 'pms.migration.room_occupied');
    }

    /** Yeni içerideki misafir (walk-in) aktarılmadan önce: oda doluysa aktarılmaz, "oda bekliyor" yazılır (hata sayılmaz). */
    private function roomFree(int $propertyId, array $rec): bool
    {
        if ($rec['status'] !== 'in_house' || ! $rec['room']) {
            return true;
        }
        $roomId = DB::table('pms_rooms')->where('property_id', $propertyId)->where('number', $rec['room'])->value('id');
        $r = Reservation::query()->where('property_id', $propertyId)->where('legacy_id', (string) $rec['id'])->first();
        try {
            $this->assertRoomFree($propertyId, $roomId ? (int) $roomId : null, $r, $rec);

            return true;
        } catch (\RuntimeException $e) {
            $this->stats['waiting']++;
            $this->record(['property_id' => $propertyId, 'reservation_id' => $r?->id, 'legacy_id' => Str::limit((string) $rec['id'], 50, ''),
                'field' => 'status', 'old_value' => null, 'new_value' => 'in_house', 'result' => 'waiting', 'note' => Str::limit(\App\Support\SafeError::of($e), 300, ''),
                'source' => SyncContext::source(), 'created_at' => now()]);

            return false;
        }
    }

    /** Eşitlemeyle çıkışta folyoda bakiye kaldıysa folyo açık kalır; mutabakatta görünsün diye işaretlenir (HATA-30). */
    private function flagOpenBalance(Reservation $r, string $legacy): void
    {
        $open = DB::table('pms_folios')->where('reservation_id', $r->id)->where('status', 'open')->where('balance', '<>', 0)->get(['folio_number', 'balance']);
        if ($open->isNotEmpty()) {
            $this->log($r, $legacy, 'folio', null, $open->map(fn ($f) => $f->folio_number.': '.number_format((float) $f->balance, 2, ',', '.'))->implode(' · '), 'flagged',
                MigrationNote::make('pms.migration.open_balance'));
        }
    }

    /**
     * Gece imzası: tarih, fiyat kodu, tutar. label: "3 gece · 13.500,00".
     *
     * @param  list<int>  $ids
     * @return array<int, array{sig: string, label: string}>
     */
    private function nightSignatures(array $ids): array
    {
        $out = [];
        if (! $ids) {
            return $out;
        }
        $rows = DB::table('pms_reservation_nights')->whereIn('reservation_id', $ids)->orderBy('stay_date')->get(['reservation_id', 'stay_date', 'rate_code_id', 'amount']);
        foreach ($rows->groupBy('reservation_id') as $id => $nights) {
            $out[(int) $id] = ['sig' => $nights->map(fn ($n) => substr((string) $n->stay_date, 0, 10).':'.$n->rate_code_id.':'.number_format((float) $n->amount, 2, '.', ''))->implode('|'),
                'label' => $nights->count().' × '.number_format((float) $nights->sum('amount'), 2, ',', '.')];
        }
        foreach ($ids as $id) {
            $out[(int) $id] ??= ['sig' => '', 'label' => '0'];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $records */
    private function import(int $propertyId, PmsSourceAdapter $adapter, array $records, ?int $userId): void
    {
        $ids = array_column($records, 'id');
        $fields = ['arrival_date', 'departure_date', 'room_id', 'rate_code_id', 'room_type_id', 'adults', 'status'];
        $before = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $adapter->legacySystem())->whereIn('legacy_id', $ids)
            ->get(array_merge(['id', 'legacy_id'], $fields))->keyBy('legacy_id');
        $nightsBefore = $this->nightSignatures($before->pluck('id')->all());
        try {
            $result = $adapter->import($propertyId, $records, $userId);
        } catch (Throwable $e) {
            \App\Support\Database\LockConflict::rethrow($e);   // 1205 / 1213: tur geri alınır, yeniden denenir
            $this->stats['failed']++;
            $this->record(['property_id' => $propertyId, 'field' => 'import', 'result' => 'failed',
                'note' => Str::limit(\App\Support\SafeError::of($e), 300, ''), 'source' => SyncContext::source(), 'created_at' => now()]);

            return;
        }
        $after = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $adapter->legacySystem())->whereIn('legacy_id', $ids)
            ->get(array_merge(['id', 'legacy_id'], $fields))->keyBy('legacy_id');
        $rooms = fn ($id) => $id ? DB::table('pms_rooms')->where('id', $id)->value('number') : null;
        $nightsAfter = null;
        foreach ($after as $legacy => $a) {
            $b = $before[$legacy] ?? null;
            if (! $b) {
                $this->stats['imported']++;
                $this->record(['property_id' => $propertyId, 'reservation_id' => $a->id, 'legacy_id' => $legacy, 'field' => 'created',
                    'new_value' => $a->status, 'result' => 'applied', 'source' => SyncContext::source(), 'created_at' => now()]);

                continue;
            }
            // SORU-14: gece fiyatı / gece sayısı değişikliği de uygulanan değişikliktir (tarih ve fiyat kodu aynı kalsa bile)
            $nightsAfter ??= $this->nightSignatures($after->pluck('id')->all());
            if (($nightsBefore[$a->id] ?? null) !== null && ($nightsBefore[$a->id]['sig'] ?? '') !== ($nightsAfter[$a->id]['sig'] ?? '')) {
                $this->record(['property_id' => $propertyId, 'reservation_id' => $a->id, 'legacy_id' => $legacy, 'field' => 'nights',
                    'old_value' => $nightsBefore[$a->id]['label'], 'new_value' => $nightsAfter[$a->id]['label'] ?? '', 'result' => 'applied',
                    'source' => SyncContext::source(), 'created_at' => now()]);
                $this->stats['applied']++;
            }
            foreach ($fields as $f) {
                if ((string) $b->{$f} !== (string) $a->{$f}) {
                    [$old, $new] = $f === 'room_id' ? [$rooms($b->{$f}), $rooms($a->{$f})] : [$b->{$f}, $a->{$f}];
                    $this->record(['property_id' => $propertyId, 'reservation_id' => $a->id, 'legacy_id' => $legacy,
                        'field' => str_replace('_id', '', $f), 'old_value' => Str::limit((string) $old, 200, ''), 'new_value' => Str::limit((string) $new, 200, ''),
                        'result' => 'applied', 'source' => SyncContext::source(), 'created_at' => now()]);
                    $this->stats['applied']++;
                }
            }
        }
        $failed = [];
        foreach ((array) ($result['errors'] ?? []) as $key => $message) {
            $failed[is_string($key) ? $key : trim((string) strstr((string) $message, ':', true))] = true;
        }
        // HATA-50: başarıyla aktarılanların kaynak özeti saklanır; sonraki turda değişmemişse atlanır
        $hashes = [];
        foreach ($records as $rec) {
            if (! isset($failed[(string) $rec['id']]) && isset($after[$rec['id']])) {
                $hashes[self::hash($rec + ['keep' => $rec['keep'] ?? []])][] = $after[$rec['id']]->id;
            }
        }
        foreach ($hashes as $hash => $ids) {
            DB::table('pms_reservations')->whereIn('id', $ids)->update(['legacy_hash' => $hash]);
        }
        foreach ((array) ($result['errors'] ?? []) as $legacy => $message) {
            $this->stats['failed']++;
            $this->record(['property_id' => $propertyId, 'legacy_id' => Str::limit((string) $legacy, 50, ''), 'field' => 'import',
                'result' => 'failed', 'note' => Str::limit((string) $message, 300, ''), 'source' => SyncContext::source(), 'created_at' => now()]);
        }
    }

    /**
     * Değişiklik kaydı. Korundu / hata / işaretlendi satırı, aynı kaydın aynı alanındaki son satırla birebir aynıysa
     * yeni satır açılmaz: sayaç ve son görülme güncellenir (her turda aynı satır birikmesin).
     *
     * @param  array<string, mixed>  $row
     */
    private function record(array $row): void
    {
        if (in_array($row['result'], ['kept_manual', 'failed', 'waiting', 'flagged'], true)) {
            $last = DB::table('pms_migration_changes')->where('property_id', $row['property_id'])
                ->where('legacy_id', $row['legacy_id'] ?? null)->where('field', $row['field'])->orderByDesc('id')->first();
            if ($last && $last->result === $row['result'] && $last->note === ($row['note'] ?? null)
                && $last->old_value === (isset($row['old_value']) ? (string) $row['old_value'] : null)
                && $last->new_value === (isset($row['new_value']) ? (string) $row['new_value'] : null)) {
                DB::table('pms_migration_changes')->where('id', $last->id)->update(['repeat_count' => DB::raw('repeat_count + 1'), 'last_seen_at' => now()]);

                return;
            }
            $row['last_seen_at'] = now();   // ilk görülme de görülmedir: sayaçlar ikinci turu beklemez
        }
        DB::table('pms_migration_changes')->insert($row);
    }

    private function log(Reservation $r, string $legacy, string $field, ?string $old, ?string $new, string $result, ?string $note = null): void
    {
        $this->stats[$result] = ($this->stats[$result] ?? 0) + 1;
        $this->record(['property_id' => $r->property_id, 'reservation_id' => $r->id, 'legacy_id' => $legacy, 'field' => $field,
            'old_value' => $old, 'new_value' => $new, 'result' => $result, 'note' => $note ? Str::limit($note, 300, '') : null,
            'source' => SyncContext::source(), 'created_at' => now()]);
    }

    /** Eşitlemeyle iptal nedeni (iptal nedenleri tablosunda "SYNC"; yoksa açılır). */
    private function cancelReason(int $propertyId): int
    {
        $id = DB::table('pms_reason_codes')->where('property_id', $propertyId)->where('category', 'cancellation')->where('code', 'SYNC')->value('id');

        return (int) ($id ?? DB::table('pms_reason_codes')->insertGetId(['property_id' => $propertyId, 'category' => 'cancellation', 'code' => 'SYNC',
            'name' => 'Eski PMS\'te iptal / Cancelled in legacy PMS', 'is_active' => true]));
    }
}
