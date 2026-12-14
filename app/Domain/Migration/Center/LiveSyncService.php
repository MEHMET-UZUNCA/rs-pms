<?php

namespace App\Domain\Migration\Center;

use App\Domain\Inventory\Models\Room;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Paralel dönem canlı eşitlemesi (docs/18-gecis-merkezi.md §3): eski PMS'teki misafir hareketleri RS PMS'e işlenir.
 *
 *  - Pencere: içerideki misafirler + geliş / çıkışı dünden N gün sonrasına kadar olanlar + son değişenler (kaynak bağdaştırıcısı okur).
 *  - Durum geçişleri RS PMS'in kendi servisleriyle yapılır (giriş, çıkış, oda değişimi, iptal, no-show); eşitleme kaynağı işaretlenir.
 *    Eşitlemeyle çıkışta ödeme istenmez, folyo bakiyesi kapatılmaz (folyo "eşitlemeyle kapandı" işaretlenir).
 *  - Personel bir alanı RS PMS'te elle değiştirdiyse (giriş / çıkış / iptal / oda) o alana dokunulmaz: fark değişiklik kaydına
 *    "elle yapılan korundu" olarak yazılır ve mutabakatta görünür.
 *  - Yeni ve değişmiş (elle dokunulmamış, içeride olmayan) rezervasyonlar kaynağın aktarım kurallarıyla yazılır.
 *  - Her değişiklik pms_migration_changes'e: alan, eski → yeni, sonuç.
 */
class LiveSyncService
{
    /** İşlem sırası: önce çıkış / iptal (oda boşalsın), sonra oda değişimi, sonra giriş. */
    private const ORDER = ['checked_out' => 0, 'cancelled' => 1, 'no_show' => 2, 'in_house' => 3];

    private const ACTIVE = ['confirmed', 'tentative', 'waitlist', 'inquiry'];

    /** @var array<string, int> */
    private array $stats = [];

    public function __construct(private readonly ReservationService $reservations) {}

    /** Zamanlayıcıdan: modül açık ve aralık dolduysa çalışır. */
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

    /** @return array<string, int|string> */
    public function run(int $propertyId, ?int $userId = null): array
    {
        $settings = MigrationSettings::for($propertyId);
        $adapter = SourceRegistry::pms($settings->pmsSource());
        $this->stats = ['read' => 0, 'applied' => 0, 'kept_manual' => 0, 'failed' => 0, 'imported' => 0];
        MigrationSettings::remember($propertyId, 'live_sync', ['last_run_at' => now()->toDateTimeString()]);
        try {
            $records = $adapter->liveReservations($propertyId, (int) $settings->get('live_sync', 'days_ahead'));
            $this->stats['read'] = count($records);
            usort($records, fn ($a, $b) => (self::ORDER[$a['status']] ?? 9) <=> (self::ORDER[$b['status']] ?? 9));
            $existing = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $adapter->legacySystem())
                ->whereIn('legacy_id', array_column($records, 'id'))->pluck('id', 'legacy_id')->all();
            $import = [];
            SyncContext::run($adapter->syncSource(), function () use ($records, $existing, $propertyId, $userId, &$import, $adapter) {
                // İki tur: oda takası (A ↔ B) ilk turda çakışırsa ikinci turda yerine oturur
                $retry = [];
                foreach ($records as $rec) {
                    $id = $existing[$rec['id']] ?? null;
                    if (! $id) {
                        if (! in_array($rec['status'], ['checked_out', 'cancelled', 'no_show'], true)) {
                            $import[] = $rec;
                        }

                        continue;
                    }
                    $rest = $this->apply($propertyId, Reservation::query()->findOrFail($id), $rec, $userId, false);
                    if ($rest) {
                        $retry[] = [$id, $rec];
                    }
                    if ($this->refreshable($id, $rec)) {
                        $import[] = $rec;
                    }
                }
                foreach ($retry as [$id, $rec]) {
                    $this->apply($propertyId, Reservation::query()->findOrFail($id), $rec, $userId, true);
                }
                if ($import) {
                    $this->import($propertyId, $adapter, $import, $userId);
                }
            });
            MigrationSettings::remember($propertyId, 'live_sync', ['last_ok_at' => now()->toDateTimeString(), 'last_error' => null, 'last_stats' => $this->stats]);
        } catch (Throwable $e) {
            MigrationSettings::remember($propertyId, 'live_sync', ['last_error' => Str::limit($e->getMessage(), 300, ''), 'last_error_at' => now()->toDateTimeString()]);
            $this->stats['error'] = Str::limit($e->getMessage(), 300, '');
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
        $roomId = $rec['room'] ? DB::table('pms_rooms')->where('property_id', $propertyId)->where('number', $rec['room'])->value('id') : null;
        $retry = false;

        if ($target !== $r->status && ! ($target === 'confirmed' && $r->status === 'tentative')) {
            if ($manual['status']) {
                $this->log($r, (string) $rec['id'], 'status', $r->status, $target, 'kept_manual');
            } else {
                $from = $r->status;
                $ok = $this->attempt($r, (string) $rec['id'], 'status', $from, $target, function () use ($r, $target, $roomId, $userId, $propertyId) {
                    $this->transition($propertyId, $r, $target, $roomId, $userId);
                }, ! $lastTry && $target === 'in_house');
                $retry = $retry || $ok === null;
                $r->refresh();
            }
        }

        // Oda: içeride ya da gelecek rezervasyonda kaynağın odası (eşitleme durumu değiştirmediyse de)
        if ($roomId && (int) $r->room_id !== (int) $roomId && in_array($r->status, ['in_house', 'confirmed', 'tentative'], true)) {
            $old = $r->room_id ? DB::table('pms_rooms')->where('id', $r->room_id)->value('number') : null;
            if ($manual['room']) {
                $this->log($r, (string) $rec['id'], 'room', $old, $rec['room'], 'kept_manual');
            } else {
                $ok = $this->attempt($r, (string) $rec['id'], 'room', $old, $rec['room'],
                    fn () => $this->reservations->assignRoom($r, Room::query()->findOrFail($roomId), $userId), ! $lastTry);
                $retry = $retry || $ok === null;
                $r->refresh();
            }
        }

        // Çıkış tarihi (uzatma / erken çıkış haberi): içerideki misafirde; gelecek rezervasyonların tarihleri aktarımla güncellenir
        if ($r->status === 'in_house' && $rec['departure'] && $r->departure_date->toDateString() !== $rec['departure'] && $target === 'in_house') {
            $this->attempt($r, (string) $rec['id'], 'departure', $r->departure_date->toDateString(), (string) $rec['departure'],
                fn () => $this->reservations->changeDates($r, $r->arrival_date->toDateString(), (string) $rec['departure'], $userId), false);
        }

        return $retry;
    }

    private function transition(int $propertyId, Reservation $r, string $target, ?int $roomId, ?int $userId): void
    {
        $room = fn () => $roomId && (int) $r->room_id !== (int) $roomId
            ? $this->reservations->assignRoom($r, Room::query()->findOrFail($roomId), $userId) : $r;
        match (true) {
            $target === 'in_house' && in_array($r->status, ['confirmed', 'tentative'], true) => $this->reservations->checkIn($room(), $userId),
            $target === 'in_house' && in_array($r->status, ['cancelled', 'no_show'], true) => (function () use ($r, $room, $userId) {
                $this->reservations->reinstate($r, $userId);
                $r->refresh();
                $this->reservations->checkIn($room(), $userId);
            })(),
            $target === 'checked_out' && $r->status === 'in_house' => $this->reservations->checkOut($r, $userId),
            $target === 'checked_out' && in_array($r->status, ['confirmed', 'tentative'], true) => $this->reservations->checkOut($this->reservations->checkIn($room(), $userId), $userId),
            $target === 'cancelled' && in_array($r->status, self::ACTIVE, true) => $this->reservations->cancel($r, $this->cancelReason($propertyId), $userId),
            $target === 'no_show' && in_array($r->status, ['confirmed', 'tentative'], true) => $this->reservations->noShow($r, $userId),
            in_array($target, ['confirmed', 'tentative'], true) && $r->status === 'in_house' => $this->reservations->undoCheckIn($r, $userId),
            in_array($target, ['confirmed', 'tentative'], true) && in_array($r->status, ['cancelled', 'no_show'], true) => $this->reservations->reinstate($r, $userId),
            default => throw new \RuntimeException(__('pms.migration.unsupported', ['from' => $r->status, 'to' => $target])),
        };
    }

    /**
     * İşlemi dener ve kaydeder. Oda çakışmasında ilk turda kayıt yazmadan ikinci tura bırakır.
     *
     * @return bool|null true başarılı · false hatalı · null ikinci tura kaldı
     */
    private function attempt(Reservation $r, string $legacy, string $field, ?string $old, ?string $new, \Closure $action, bool $deferOnClash): ?bool
    {
        try {
            DB::transaction(fn () => $action());
            $this->log($r, $legacy, $field, $old, $new, 'applied');

            return true;
        } catch (Throwable $e) {
            if ($deferOnClash) {
                return null;
            }
            $this->log($r, $legacy, $field, $old, $new, 'failed', $e->getMessage());

            return false;
        }
    }

    /**
     * Personelin RS PMS'te elle yaptığı: durum (giriş, çıkış, iptal, no-show, geri alma) ve oda (atama / değişim).
     *
     * @return array{status: bool, room: bool}
     */
    public function manual(Reservation $r): array
    {
        return [
            'status' => DB::table('pms_reservation_status_logs')->where('reservation_id', $r->id)->where('source', 'manual')->whereNotNull('from_status')->exists(),
            'room' => $r->room_assigned_by !== null
                || DB::table('pms_reservation_room_moves')->where('reservation_id', $r->id)->where('source', 'manual')->exists(),
        ];
    }

    /** Aktarımla tazelenecek mi: elle dokunulmamış, gelecek (içeride / kapanmış değil) ve durumu kaynağınkiyle aynı. */
    private function refreshable(int $id, array $rec): bool
    {
        $r = Reservation::query()->find($id);
        if (! $r || ! in_array($r->status, self::ACTIVE, true) || $r->status !== $rec['status']) {
            return false;
        }
        $m = $this->manual($r);

        return ! $m['status'] && ! $m['room'];
    }

    /** @param list<array<string, mixed>> $records */
    private function import(int $propertyId, PmsSourceAdapter $adapter, array $records, ?int $userId): void
    {
        $ids = array_column($records, 'id');
        $fields = ['arrival_date', 'departure_date', 'room_id', 'rate_code_id', 'room_type_id', 'adults', 'status'];
        $before = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $adapter->legacySystem())->whereIn('legacy_id', $ids)
            ->get(array_merge(['id', 'legacy_id'], $fields))->keyBy('legacy_id');
        try {
            $result = $adapter->import($propertyId, $records, $userId);
        } catch (Throwable $e) {
            $this->stats['failed']++;
            DB::table('pms_migration_changes')->insert(['property_id' => $propertyId, 'field' => 'import', 'result' => 'failed',
                'note' => Str::limit($e->getMessage(), 300, ''), 'source' => SyncContext::source(), 'created_at' => now()]);

            return;
        }
        $after = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $adapter->legacySystem())->whereIn('legacy_id', $ids)
            ->get(array_merge(['id', 'legacy_id'], $fields))->keyBy('legacy_id');
        $rooms = fn ($id) => $id ? DB::table('pms_rooms')->where('id', $id)->value('number') : null;
        foreach ($after as $legacy => $a) {
            $b = $before[$legacy] ?? null;
            if (! $b) {
                $this->stats['imported']++;
                DB::table('pms_migration_changes')->insert(['property_id' => $propertyId, 'reservation_id' => $a->id, 'legacy_id' => $legacy, 'field' => 'created',
                    'new_value' => $a->status, 'result' => 'applied', 'source' => SyncContext::source(), 'created_at' => now()]);

                continue;
            }
            foreach ($fields as $f) {
                if ((string) $b->{$f} !== (string) $a->{$f}) {
                    [$old, $new] = $f === 'room_id' ? [$rooms($b->{$f}), $rooms($a->{$f})] : [$b->{$f}, $a->{$f}];
                    DB::table('pms_migration_changes')->insert(['property_id' => $propertyId, 'reservation_id' => $a->id, 'legacy_id' => $legacy,
                        'field' => str_replace('_id', '', $f), 'old_value' => Str::limit((string) $old, 200, ''), 'new_value' => Str::limit((string) $new, 200, ''),
                        'result' => 'applied', 'source' => SyncContext::source(), 'created_at' => now()]);
                    $this->stats['applied']++;
                }
            }
        }
        foreach ((array) ($result['errors'] ?? []) as $legacy => $message) {
            $this->stats['failed']++;
            DB::table('pms_migration_changes')->insert(['property_id' => $propertyId, 'legacy_id' => Str::limit((string) $legacy, 50, ''), 'field' => 'import',
                'result' => 'failed', 'note' => Str::limit((string) $message, 300, ''), 'source' => SyncContext::source(), 'created_at' => now()]);
        }
    }

    private function log(Reservation $r, string $legacy, string $field, ?string $old, ?string $new, string $result, ?string $note = null): void
    {
        $this->stats[$result] = ($this->stats[$result] ?? 0) + 1;
        DB::table('pms_migration_changes')->insert(['property_id' => $r->property_id, 'reservation_id' => $r->id, 'legacy_id' => $legacy, 'field' => $field,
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
