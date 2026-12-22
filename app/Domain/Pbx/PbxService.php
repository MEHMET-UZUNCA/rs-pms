<?php

namespace App\Domain\Pbx;

use App\Domain\Cashiering\Exceptions\NightAuditRunningException;
use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Housekeeping\Services\RoomServiceFlagService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * FIAS arayüzleri — santral (LG-Ericsson iPECS eMG800) ve TV (Playroom IPTV). docs/16-arayuzler.md
 *
 * PMS → arayüz (kuyruk: pms_pbx_messages; dinleyici bağlantı açıkken gönderir):
 *   GI check-in (oda, misafir adı, dil, yetki) · GO check-out · GC oda değişimi / ad değişikliği · RE yetki, mesaj lambası (ML), rahatsız etmeyin (DN)
 *   WR / WC uyandırma isteği / iptali (santral) · DS … GI … DE yeniden eşitleme · NS / NE gece kapanışı başladı / bitti
 * Arayüz → PMS: PS ücret (santral: görüşme, TV: ücretli içerik; cevap PA) · WR / WC misafirin telefondan kurduğu uyandırma · WA uyandırma sonucu · DR eşitleme isteği.
 *
 * Yetki alanı arayüz türüne göre: santral CS (hat yetkisi, COS), TV "TV" (TV yetkisi).
 */
class PbxService
{
    public const KINDS = ['pbx', 'tv'];

    /** FIAS RS (oda durumu, telefondan tuşlanan kod) → kat hizmetleri kodu: 1/2 kirli, 3/4 temiz, 5/6 kontrol edildi (boş / dolu). */
    public const ROOM_STATUS = ['1' => 'DI', '2' => 'DI', '3' => 'CL', '4' => 'CL', '5' => 'INS', '6' => 'INS'];

    /** Arayüz türü → [yetki türü, FIAS alanı] */
    private const RIGHT = ['pbx' => ['cos', 'CS'], 'tv' => ['tv', 'TV']];

    private static ?bool $installed = null;

    public function __construct(private readonly PostingService $postings, private readonly HousekeepingService $housekeeping) {}

    /** @return Collection<int, object> */
    public function interfaces(int $propertyId, ?string $kind = null)
    {
        return DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->where('is_active', true)
            ->when($kind, fn ($q) => $q->where('kind', $kind))->orderBy('id')->get();
    }

    public function hasActive(int $propertyId, ?string $kind = null): bool
    {
        self::$installed ??= Schema::hasTable('pms_pbx_interfaces');

        return self::$installed && DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->where('is_active', true)
            ->when($kind, fn ($q) => $q->where('kind', $kind))->exists();
    }

    // ---- PMS → arayüz --------------------------------------------------------------------------------------------
    // Sıra ve alanlar IFC8 loglarıyla aynı (FIAS_IPN 19.11–01.12.2026): check-in GI + RE CS3, check-out RE CS0 + GO,
    // oda değişimi GC (RO eski oda) + RE yeni oda + RE eski oda. Santralin LR'de bildirmediği alanları dinleyici göndermez.

    public function checkIn(Reservation $r): void
    {
        $this->queueAll($r->property_id, null, fn ($i) => array_values(array_filter([
            new FiasRecord('GI', $this->guestFields($i, $r) + ($i->kind === 'tv' ? $this->right($i, $this->checkInRight($i, $r)) : [])),
            $i->kind === 'pbx' ? $this->roomEquipment($i, $this->roomNumber($r), $this->checkInRight($i, $r)) : null,
        ])), $r);
    }

    public function checkOut(Reservation $r, ?string $roomNumber = null): void
    {
        $room = $roomNumber ?? $this->roomNumber($r);
        if ($room === '') {
            return;
        }
        // Paylaşımda (share) biri çıkarken odada başka içerideki misafir kaldıysa hat kapanmaz: yalnız GO GS=Y (Suite8 / IFC8; HATA-37).
        // Son çıkan hattı kapatır. Check-in geri almada da aynı.
        $staying = $this->othersInRoom($r, $room);
        $this->queueAll($r->property_id, null, fn ($i) => array_values(array_filter([
            $i->kind === 'pbx' && ! $staying ? $this->roomEquipment($i, $room, $i->checkout_right) : null,
            new FiasRecord('GO', ['RN' => $room, 'G#' => (string) $r->id, 'GS' => $r->share_group_id || $staying ? 'Y' : 'N']),
        ])), $r);
    }

    public function roomMove(Reservation $r, string $oldRoom): void
    {
        // Eski odada başka içerideki misafir kaldıysa (swap partneri / share) hat kapanmaz (HATA-52; HATA-37'nin taşıma karşılığı).
        $staying = $this->othersInRoom($r, $oldRoom);
        $this->queueAll($r->property_id, null, fn ($i) => array_values(array_filter([
            new FiasRecord('GC', $this->guestFields($i, $r) + ['RO' => $oldRoom]),
            $i->kind === 'pbx' ? $this->roomEquipment($i, $this->roomNumber($r), $this->checkInRight($i, $r)) : null,
            $i->kind === 'pbx' && ! $staying ? $this->roomEquipment($i, $oldRoom, $i->checkout_right) : null,
        ])), $r);
    }

    /** Oda numarasında bu rezervasyon dışında içeride misafir var mı. */
    private function othersInRoom(Reservation $r, string $room): bool
    {
        return DB::table('pms_reservations as x')->join('pms_rooms as rm', 'rm.id', '=', 'x.room_id')
            ->where('x.property_id', $r->property_id)->where('rm.number', $room)->where('x.status', 'in_house')->where('x.id', '<>', $r->id)->exists();
    }

    public function guestChanged(Reservation $r): void
    {
        $this->queueAll($r->property_id, null, fn ($i) => new FiasRecord('GC', $this->guestFields($i, $r)), $r);
    }

    /** Rezervasyonsuz hesap (Fidelio sanal oda, ör. 9054, 9400) santrale açılır / kapanır: numarası sayıysa. */
    public function accountOpened(object $folio): void
    {
        if (! self::isExtension($folio->folio_number)) {
            return;
        }
        $this->queueAll((int) $folio->property_id, 'pbx', fn ($i) => [
            new FiasRecord('GI', ['RN' => $folio->folio_number, 'G#' => (string) $folio->id, 'GS' => 'N', 'GN' => self::formattedName((string) $folio->name, ''), 'GL' => 'EA']),
            $this->roomEquipment($i, $folio->folio_number, $i->checkin_right),
        ]);
    }

    public function accountClosed(object $folio): void
    {
        if (! self::isExtension($folio->folio_number)) {
            return;
        }
        $this->queueAll((int) $folio->property_id, 'pbx', fn ($i) => array_values(array_filter([
            $this->roomEquipment($i, $folio->folio_number, $i->checkout_right),
            new FiasRecord('GO', ['RN' => $folio->folio_number, 'G#' => (string) $folio->id, 'GS' => 'N']),
        ])));
    }

    public static function isExtension(?string $number): bool
    {
        return (bool) preg_match('/^\d{3,6}$/', (string) $number);
    }

    /** Odaya yetki / mesaj lambası / rahatsız etmeyin. cos ve dnd santrale, tv TV'ye, ml ikisine de gider. */
    public function setRight(int $propertyId, string $room, string $kind, string $code, ?Reservation $r = null): void
    {
        $key = ['cos' => 'CS', 'ml' => 'ML', 'dnd' => 'DN', 'tv' => 'TV'][$kind];
        $target = ['cos' => 'pbx', 'dnd' => 'pbx', 'tv' => 'tv', 'ml' => null][$kind];
        $this->queueAll($propertyId, $target, function ($i) use ($room, $kind, $code, $key) {
            $value = DB::table('pms_pbx_rights')->where('property_id', $i->property_id)->where('kind', $kind)->where('code', $code)->value('ifc_value') ?? $code;

            return new FiasRecord('RE', ['RN' => $room, $key => (string) $value]);
        }, $r);
    }

    /** Uyandırma santrale: WR (kur) / WC (iptal). */
    public function wakeUp(int $propertyId, string $room, CarbonImmutable $at, bool $cancel = false, ?Reservation $r = null): void
    {
        $this->queueAll($propertyId, 'pbx', fn () => new FiasRecord($cancel ? 'WC' : 'WR', ['RN' => $room, 'DA' => $at->format('ymd'), 'TI' => $at->format('His')]), $r);
    }

    /**
     * Gece kapanışı başladı (NS) / bitti (NE) — Suite8 / IFC8 FIAS "Night Audit Start / End". Kapanış "running" olunca NS, çıkınca
     * (tamamlandı, durdu ya da hata) NE. Arada arayüzün gönderdiği ücret AS=NA ile geri çevrilir, arayüz NE'den sonra yeniden gönderir (HATA-106).
     * Genel Ayarlar → Night Audit → "interface_signal": declared = yalnız LR'de NS / NE bildiren arayüze (Varsayılan (Suite8): FIAS'ta
     * PMS arayüzün istemediği kayıt tipini göndermez), always = her etkin arayüze, off = gönderilmez.
     *
     * @return int kuyruğa yazılan arayüz sayısı
     */
    public function nightAudit(int $propertyId, bool $start): int
    {
        $mode = (string) GlobalSettings::value($propertyId, 'night_audit', 'interface_signal');
        if ($mode === 'off' || ! $this->hasActive($propertyId)) {
            return 0;
        }
        $type = $start ? 'NS' : 'NE';
        $count = 0;
        foreach ($this->interfaces($propertyId) as $interface) {
            $declared = json_decode((string) $interface->link_records, true) ?: [];
            if ($mode !== 'always' && ! isset($declared[$type])) {
                continue;
            }
            $this->queue($interface, [new FiasRecord($type, $this->stamp())]);
            $count++;
        }

        return $count;
    }

    /** Arayüzün bütün odalarını PMS ile eşitler: DS, her oda (dolu: GI + RE, boş: RE + GO), sanal odalar, DE. */
    public function resync(object $interface): void
    {
        $this->queue($interface, [new FiasRecord('DS', $this->stamp()), ...$this->resyncRecords($interface), new FiasRecord('DE', $this->stamp())]);
    }

    /** @return list<FiasRecord> */
    private function resyncRecords(object $interface): array
    {
        $records = [];
        $guests = Reservation::query()->with('profile')->where('property_id', $interface->property_id)->where('status', 'in_house')->whereNotNull('room_id')
            ->orderBy('id')->get()->groupBy('room_id');
        $rooms = DB::table('pms_rooms')->where('property_id', $interface->property_id)->where('is_active', true)->whereNull('deleted_at')->orderBy('number')->get(['id', 'number']);
        foreach ($rooms as $room) {
            $r = $guests[$room->id][0] ?? null;
            if ($r) {   // Fidelio eşitlemesi: SF (swap flag) işaretli
                $records[] = new FiasRecord('GI', $this->guestFields($interface, $r) + ($interface->kind === 'tv' ? $this->right($interface, $this->checkInRight($interface, $r)) : []) + ['SF' => '']);
                if ($interface->kind === 'pbx') {
                    $records[] = $this->roomEquipment($interface, $room->number, $this->checkInRight($interface, $r), true);
                }
            } else {
                if ($interface->kind === 'pbx') {
                    $records[] = $this->roomEquipment($interface, $room->number, $interface->checkout_right, true);
                }
                $records[] = new FiasRecord('GO', ['RN' => $room->number, 'GS' => 'N', 'SF' => '']);
            }
        }
        if ($interface->kind === 'pbx') {
            foreach (DB::table('pms_folios')->where('property_id', $interface->property_id)->whereNull('reservation_id')->where('status', 'open')->orderBy('folio_number')->get() as $f) {
                if (self::isExtension($f->folio_number)) {
                    $records[] = new FiasRecord('GI', ['RN' => $f->folio_number, 'G#' => (string) $f->id, 'GS' => 'N', 'GN' => self::formattedName((string) $f->name, ''), 'GL' => 'EA', 'SF' => '']);
                    $records[] = $this->roomEquipment($interface, $f->folio_number, $interface->checkin_right, true);
                }
            }
        }

        return array_values(array_filter($records));
    }

    /** RE: hat yetkisi; eşitlemede mesaj lambası ve rahatsız etmeyin de (N). */
    private function roomEquipment(object $interface, string $room, ?string $right, bool $full = false): ?FiasRecord
    {
        $fields = ['RN' => $room] + $this->right($interface, $right);
        if (count($fields) === 1 && ! $full) {
            return null;
        }

        return new FiasRecord('RE', $fields + ($full ? ['ML' => 'N', 'DN' => 'N'] : []));
    }

    // ---- Arayüz → PMS --------------------------------------------------------------------------------------------

    /**
     * Gelen kaydı işler, cevap kayıtlarını döndürür.
     *
     * @return list<FiasRecord>
     */
    public function handle(object $interface, FiasRecord $in): array
    {
        DB::table('pms_pbx_interfaces')->where('id', $interface->id)->update(['last_seen_at' => now()]);
        if (! in_array($in->type, ['LA', 'LS'], true)) {
            DB::table('pms_pbx_messages')->insert(['pbx_interface_id' => $interface->id, 'direction' => 'in', 'record_type' => $in->type,
                'payload' => Str::limit($in->text(), 990, ''), 'room_number' => mb_substr(trim($in->get('RN')), 0, 10) ?: null, 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
        }

        return match ($in->type) {
            // Bağlantı (IFC8 ile aynı): PMS LS gönderir, santral LD + LR'ler ile cevap verir, PMS LA ile bağlantıyı açar. Santral dakikada bir
            // LA gönderir; açık bağlantıda cevap verilmez. LE gelince LE dönülür.
            'LS' => [new FiasRecord('LS', $this->stamp())],
            'LD' => $this->link($interface, 'starting', []),
            'LR' => $this->linkRecord($interface, $in),
            'LA' => DB::table('pms_pbx_interfaces')->where('id', $interface->id)->value('link_status') === 'up' ? [] : $this->link($interface, 'up', [new FiasRecord('LA', $this->stamp())]),
            'LE' => $this->link($interface, 'down', [new FiasRecord('LE', $this->stamp())]),
            'DR' => [new FiasRecord('DS', $this->stamp()), ...$this->resyncRecords($interface), new FiasRecord('DE', $this->stamp())],
            'PS' => [$this->postCharge($interface, $in)],
            'WR', 'WC', 'WA' => $this->wakeUpFromInterface($interface, $in),
            'RE' => $this->roomFromInterface($interface, $in),
            default => [],
        };
    }

    /**
     * @param  list<FiasRecord>  $reply
     * @return list<FiasRecord>
     */
    private function link(object $interface, string $status, array $reply): array
    {
        DB::table('pms_pbx_interfaces')->where('id', $interface->id)->update(['link_status' => $status]);

        return $reply;
    }

    /** LR: santralin bildirdiği kayıt tipi ve alanları (RI = tip, FL = alan kodları art arda) saklanır; dinleyici gönderirken bunlara uyar. @return list<FiasRecord> */
    private function linkRecord(object $interface, FiasRecord $in): array
    {
        $type = $in->get('RI');
        if ($type !== '') {
            $map = json_decode((string) DB::table('pms_pbx_interfaces')->where('id', $interface->id)->value('link_records'), true) ?: [];
            $map[$type] = str_split($in->get('FL'), 2);
            DB::table('pms_pbx_interfaces')->where('id', $interface->id)->update(['link_records' => json_encode($map)]);
        }

        return [];
    }

    /**
     * Kaydı santralin LR'de bildirdiği alanlara indirir (bağlantı kayıtları L* ve tanımsız tipler olduğu gibi).
     *
     * @param  array<string, list<string>>  $declared
     */
    public static function conform(FiasRecord $record, array $declared): FiasRecord
    {
        if (str_starts_with($record->type, 'L') || ! isset($declared[$record->type])) {
            return $record;
        }

        return new FiasRecord($record->type, array_intersect_key($record->fields, array_flip($declared[$record->type])));
    }

    /** Fidelio biçimli ad (GuestFormattedname): "SOYAD...AD", büyük harf, Türkçe karaktersiz. */
    public static function formattedName(string $last, string $first): string
    {
        $up = fn (string $v) => mb_strtoupper(Str::ascii(trim($v), 'tr'));

        return Str::limit($up($last).'...'.$up($first), 40, '');
    }

    /** PS: ücret → misafirin 1. penceresine arayüzün departman kodu ile. TA kuruş cinsinden (FIAS). */
    private function postCharge(object $interface, FiasRecord $in): FiasRecord
    {
        $room = trim($in->get('RN'));
        $amount = round(((int) $in->get('TA', '0')) / 100, 2);
        $seq = $in->get('P#');
        $callAt = $this->when($in->get('DA'), $in->get('TI'));
        $answer = fn (string $status, ?string $text = null) => new FiasRecord('PA', array_filter(['RN' => $room, 'AS' => $status, 'CT' => $text, 'P#' => $seq] + $this->stamp(), fn ($v) => $v !== null && $v !== ''));
        $seqKey = mb_substr($seq, 0, 20);   // denetim 12: sütun boyları (sıra 20, oda 10, numara 40)
        $existing = $seq !== '' ? DB::table('pms_pbx_calls')->where('pbx_interface_id', $interface->id)->where('sequence', $seqKey)->where('call_at', $callAt)->first() : null;
        if ($existing && $existing->status === 'rejected' && $existing->reject_reason === NightAuditRunningException::CODE) {
            DB::table('pms_pbx_calls')->where('id', $existing->id)->delete();   // HATA-106: kapanış sırasındaki ret geçici, tekrarında yazılır
            $existing = null;
        }
        if ($existing) {
            return $answer($existing->status === 'posted' ? 'OK' : 'NG');   // aynı kayıt tekrar geldi: ikinci kez yazılmaz
        }

        $reservation = $this->guestIn((int) $interface->property_id, $room);
        $log = ['property_id' => $interface->property_id, 'pbx_interface_id' => $interface->id, 'room_number' => mb_substr($room, 0, 10), 'reservation_id' => $reservation?->id,
            'sequence' => $seqKey ?: null, 'dialed' => mb_substr($in->get('DD'), 0, 40) ?: null, 'duration_seconds' => $this->seconds($in->get('DU')), 'amount' => $amount,
            'call_at' => $callAt, 'raw' => Str::limit($in->text(), 990, ''), 'created_at' => now(), 'updated_at' => now()];
        $reject = function (string $reason, string $status) use ($log, $answer) {
            DB::table('pms_pbx_calls')->insert($log + ['status' => 'rejected', 'reject_reason' => $reason]);

            return $answer($status, $reason);
        };

        if (! $reservation) {
            return $reject('room_not_occupied', 'UR');
        }
        if (MigrationSettings::for((int) $interface->property_id)->holdsInterfaceCharges()) {
            return $reject('parallel_period', 'NG');   // paralel dönem: asıl folyo eski PMS'te, ücret oraya yazılır (çift olmasın)
        }
        if (! $reservation->room_charges_allowed) {
            return $reject('no_post', 'NG');
        }
        $folio = Folio::query()->where('reservation_id', $reservation->id)->where('window', 1)->where('status', 'open')->first();
        $minibar = $in->get('PT') === 'M' || $in->get('MA') !== '';
        $article = $minibar && $in->get('MA') !== ''
            ? DB::table('pms_articles')->where('property_id', $interface->property_id)->where('code', $in->get('MA'))->where('is_active', true)->first() : null;
        $codeId = $article->transaction_code_id ?? ($minibar ? ($interface->minibar_transaction_code_id ?: $interface->transaction_code_id) : $interface->transaction_code_id);
        $code = $codeId ? TransactionCode::find($codeId) : null;
        if ($article && abs($amount) < 0.005) {
            $amount = round((float) $article->price * max(1, (int) $in->get('M#', '1')), 2);   // santral tutar göndermediyse ürün fiyatı
            $log['amount'] = $amount;
        }
        if (! $folio || ! $code) {
            return $reject($folio ? 'no_department_code' : 'no_folio', 'NG');
        }
        if (abs($amount) < 0.005) {
            DB::table('pms_pbx_calls')->insert($log + ['status' => 'posted']);

            return $answer('OK');   // ücretsiz görüşme: kayıt tutulur, folyoya yazılmaz
        }
        try {
            DB::transaction(function () use ($folio, $code, $amount, $in, $interface, $seq, $callAt, $log, $article) {
                $posting = $this->postings->charge($folio, $code, $amount, 1, $this->chargeText($interface, $in, $article ?? null), [
                    'source' => $interface->kind === 'tv' ? 'tv' : 'pbx', 'reference' => Str::limit(strtoupper($interface->kind).' '.$in->get('DD'), 50, ''),
                    'idempotency_key' => 'pbx:'.$interface->id.':'.($seq ?: md5($in->text())).':'.$callAt,
                ]);
                DB::table('pms_pbx_calls')->insert($log + ['status' => 'posted', 'posting_id' => $posting->id]);
            }, PostingService::ATTEMPTS);
        } catch (NightAuditRunningException) {
            return $reject(NightAuditRunningException::CODE, 'NA');   // FIAS AS=NA: gece kapanışı, santral sonra yeniden gönderir
        } catch (PostingException $e) {
            return $reject(Str::limit(Str::snake(Str::ascii($e->getMessage())), 30, ''), 'NG');
        }

        return $answer('OK');
    }

    /**
     * WR / WC: misafir telefondan uyandırma kurdu / iptal etti · WA: santral aradı (AS: OK cevaplandı, diğerleri cevapsız / meşgul).
     *
     * @return list<FiasRecord>
     */
    private function wakeUpFromInterface(object $interface, FiasRecord $in): array
    {
        $room = trim($in->get('RN'));
        $reservation = $this->guestIn((int) $interface->property_id, $room);
        if (! $reservation) {
            return [];
        }
        $at = $this->when($in->get('DA'), $in->get('TI'));
        $calls = DB::table('pms_wakeup_calls')->where('reservation_id', $reservation->id)->where('status', 'pending');
        if ($in->type === 'WR') {
            if (! (clone $calls)->where('call_at', $at)->exists()) {
                DB::table('pms_wakeup_calls')->insert(['property_id' => $interface->property_id, 'reservation_id' => $reservation->id, 'room_id' => $reservation->room_id,
                    'call_at' => $at, 'status' => 'pending', 'source' => 'pbx', 'created_at' => now(), 'updated_at' => now()]);
            }
        } elseif ($in->type === 'WC') {
            $calls->where('call_at', $at)->update(['status' => 'cancelled', 'updated_at' => now()]);
        } else {
            $id = (clone $calls)->where('call_at', '<=', CarbonImmutable::parse($at)->addMinutes(30)->toDateTimeString())->orderBy('call_at')->value('id');
            if ($id) {
                DB::table('pms_wakeup_calls')->where('id', $id)->update(['status' => $in->get('AS', 'OK') === 'OK' ? 'done' : 'failed', 'done_at' => now(), 'updated_at' => now()]);
            }
        }

        return [];
    }

    /**
     * RE (santralden): kat görevlisi oda telefonundan kod tuşladı → RS oda durumu (temiz / kirli / kontrol edildi);
     * misafir telefondan rahatsız etmeyin açtı / kapattı → DN (oda servis işareti DND, kaynak "interface" — Parti 7).
     *
     * @return list<FiasRecord>
     */
    private function roomFromInterface(object $interface, FiasRecord $in): array
    {
        $room = DB::table('pms_rooms')->where('property_id', $interface->property_id)->where('number', trim($in->get('RN')))->first(['id', 'hk_flag', 'service_flag']);
        if (! $room) {
            return [];
        }
        // Kod tabloları → Arayüz yetkileri, tür "rs": IFC değeri = RS, kod = kat hizmetleri kodu + RS numarası (CL3 → CL); tanım yoksa varsayılan
        $mapped = $in->get('RS') !== '' ? DB::table('pms_pbx_rights')->where('property_id', $interface->property_id)->where('kind', 'rs')->where('is_active', true)
            ->where('ifc_value', $in->get('RS'))->value('code') : null;
        $code = $mapped ? preg_replace('/\d+$/', '', $mapped) : (self::ROOM_STATUS[$in->get('RS')] ?? null);
        if ($code && $interface->room_status_from_phone) {
            try {
                $this->housekeeping->setStatus((int) $interface->property_id, [(int) $room->id], $code, null);
            } catch (\Throwable) {
                // kod pasifse yok sayılır
            }
        }
        if (isset($in->fields['DN'])) {
            // İdempotent: aynı durum tekrar gelirse değişmez; DND açılınca MUR kapanır
            app(RoomServiceFlagService::class)->set((int) $interface->property_id, (int) $room->id, 'dnd',
                in_array($in->get('DN'), ['1', 'Y'], true), ['source' => 'interface', 'source_name' => (string) ($interface->name ?? 'PBX')]);
        }

        return [];
    }

    // ---- Yardımcılar ---------------------------------------------------------------------------------------------

    private function guestIn(int $propertyId, string $room): ?Reservation
    {
        return Reservation::query()->where('property_id', $propertyId)->where('status', 'in_house')
            ->whereHas('room', fn ($q) => $q->where('number', $room))->orderBy('id')->first();
    }

    /** @return array<string, string> RN, G#, GS, GN (SOYAD...AD), GL (İngilizce EA) — ek alanlar TV için, santral LR'sinde yoksa gönderilmez */
    private function guestFields(object $interface, Reservation $r): array
    {
        $profile = $r->profile;
        $names = (bool) $interface->send_names;
        $last = (string) ($profile?->last_name ?: $profile?->company_name ?: $profile?->display_name ?? '');

        return array_filter([
            'RN' => $this->roomNumber($r), 'G#' => (string) $r->id, 'GS' => $r->share_group_id ? 'Y' : 'N',
            'GN' => $names ? self::formattedName($last, (string) ($profile?->first_name ?? '')) : '',
            'GL' => $interface->kind === 'pbx' ? 'EA' : self::language($profile?->language_code),   // Fidelio santrale her misafir için EA gönderir
            'GF' => $names ? Str::ascii((string) ($profile?->first_name ?? ''), 'tr') : '',
            'GT' => $names ? Str::ascii((string) ($profile?->title ?? ''), 'tr') : '',
            'GA' => $r->arrival_date?->format('ymd') ?? '', 'GD' => $r->departure_date?->format('ymd') ?? '',
            'GV' => (string) ($r->vip_level_id ? DB::table('pms_vip_levels')->where('id', $r->vip_level_id)->value('code') : ''),
        ], fn ($v) => $v !== '');
    }

    /** FIAS dil kodu: Fidelio İngilizce için EA gönderir; diğerleri iki harf büyük. */
    public static function language(?string $code): string
    {
        $code = strtolower((string) ($code ?: 'en'));

        return $code === 'en' ? 'EA' : strtoupper($code);
    }

    private function checkInRight(object $interface, Reservation $r): ?string
    {
        return ($interface->kind === 'pbx' ? $r->pbx_cos : null) ?: $interface->checkin_right;
    }

    /** @return array<string, string> FIAS yetki alanı (santral CS, TV "TV") */
    private function right(object $interface, ?string $code): array
    {
        if (! $code) {
            return [];
        }
        [$kind, $key] = self::RIGHT[$interface->kind] ?? self::RIGHT['pbx'];
        $value = DB::table('pms_pbx_rights')->where('property_id', $interface->property_id)->where('kind', $kind)->where('code', $code)->value('ifc_value') ?? $code;

        return [$key => (string) $value];
    }

    /** Güncel oda numarası (oda değişiminde yüklü ilişki eski odayı gösterebilir). */
    private function roomNumber(Reservation $r): string
    {
        return (string) ($r->room_id ? DB::table('pms_rooms')->where('id', $r->room_id)->value('number') : '');
    }

    /** @return array{DA: string, TI: string} */
    private function stamp(): array
    {
        return ['DA' => now()->format('ymd'), 'TI' => now()->format('His')];
    }

    private function when(string $date, string $time): string
    {
        try {
            return CarbonImmutable::createFromFormat('ymd His', ($date ?: now()->format('ymd')).' '.str_pad($time ?: '000000', 6, '0'))->toDateTimeString();
        } catch (\Throwable) {
            return now()->toDateTimeString();
        }
    }

    private function seconds(string $du): ?int
    {
        if ($du === '') {
            return null;
        }
        $du = str_pad($du, 6, '0', STR_PAD_LEFT);

        return (int) substr($du, 0, 2) * 3600 + (int) substr($du, 2, 2) * 60 + (int) substr($du, 4, 2);
    }

    private function chargeText(object $interface, FiasRecord $in, ?object $article = null): string
    {
        if ($in->get('PT') === 'M' || $in->get('MA') !== '') {
            return trim('Minibar '.($article->name ?? $in->get('MA')).' x'.max(1, (int) $in->get('M#', '1')));
        }
        if ($interface->kind === 'tv') {
            return trim('TV '.($in->get('CT') ?: $in->get('DD')));
        }
        $du = $this->seconds($in->get('DU'));

        return trim('Tel '.$in->get('DD').($du !== null ? ' '.gmdate($du >= 3600 ? 'H:i:s' : 'i:s', $du) : ''));
    }

    /** @param \Closure(object): (FiasRecord|list<FiasRecord>) $build */
    private function queueAll(int $propertyId, ?string $kind, \Closure $build, ?Reservation $r = null): void
    {
        foreach ($this->interfaces($propertyId, $kind) as $interface) {
            $records = $build($interface);
            $this->queue($interface, is_array($records) ? $records : [$records], $r);
        }
    }

    /** @param list<FiasRecord> $records */
    private function queue(object $interface, array $records, ?Reservation $r = null): void
    {
        // Paralel dönem (Geçiş Merkezi): eski PMS canlıyken arayüze gönderilmez, "suppressed" olarak saklanır
        $status = MigrationSettings::for((int) $interface->property_id)->silenced((string) $interface->kind) ? 'suppressed' : 'pending';
        foreach ($records as $record) {
            DB::table('pms_pbx_messages')->insert(['pbx_interface_id' => $interface->id, 'direction' => 'out', 'record_type' => $record->type,
                'payload' => Str::limit($record->text(), 990, ''), 'room_number' => $record->get('RN') ?: null, 'reservation_id' => $r?->id,
                'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
