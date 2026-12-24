<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\CashMovementService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\ReservationLock;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use App\Support\Audit\DeletedRows;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rezervasyon seçenekleri (Suite8 Reservation → Options, kartta Alt+O "Seçenekler" sekmesi; docs/03):
 *  - Uyarılar (alerts): rezervasyon açılınca, girişte ya da çıkışta gösterilen ileti.
 *  - Notlar: kategorili; dahili / misafire açık; "girişte göster".
 *  - Özel istekler (specials): kod listesinden; profil tercihleri rezervasyona alınabilir.
 *  - İkramlar (amenities): teslim günü, tekrar (bir kez / her gün), adet; teslim edildi / iptal.
 *  - Transferler: geliş / dönüş, araç tipi, saat, yer, uçuş, kişi; onaylandı / yapıldı / iptal.
 *  - Ödeme provizyonu (billing authorization, kart ön provizyonu): istenen tutar, onay kodu, son geçerlilik; çıkışta kendiliğinden bırakılır.
 *  - Güvence depozitosu (security deposit): istenen, alınan, iade, kesinti. SORU-11b: alma / iade kasiyerin açık vardiyasından geçer
 *    (security_deposit_in / out, döviz bazında; yükümlülük, gelir değil — folyoya yazılmaz), kasa kapanışında ve vardiya raporunda ayrı
 *    satır, makbuz (SD…). Kesinti (hasar vb.) folyoya seçilen harcama koduyla yazılır, depozito aynı tutar azalır.
 *  - Ücretli ikram / transfer (kod tablosunda gelir kodu + fiyat): hizmet günü folyoya bir kez yazılır (gece kapanışı ya da "teslim edildi" /
 *    "yapıldı"); fiyat yoksa ikram, kayıt yok.
 */
class ReservationOptionsService
{
    public const ALERT_AREAS = ['reservation', 'check_in', 'check_out'];

    public const AMENITY_CYCLES = ['once', 'daily'];

    public const TRANSPORT_DIRECTIONS = ['arrival', 'departure'];

    public const AUTH_STATUSES = ['requested', 'approved', 'declined', 'released'];

    public const DEPOSIT_METHODS = ['cash', 'card_preauth', 'transfer'];

    /** HATA-55: kesintide folyoya yazılan "depozitodan mahsup" alacağının varsayılan kodu (Ayarlar → Rezervasyon seçenekleri'nden değişir). */
    public const DEPOSIT_APPLIED_CODE = '905';

    /** Depozito yöntemi → kasadaki ödeme türü (payment_kind). */
    private const DEPOSIT_PAYMENT_KIND = ['cash' => 'cash', 'card_preauth' => 'card', 'transfer' => 'bank_transfer'];

    /* ---------- uyarılar ---------- */

    public function addAlert(Reservation $r, string $area, string $message, ?int $userId): int
    {
        return (int) DB::table('pms_alerts')->insertGetId(['property_id' => $r->property_id, 'alertable_type' => Reservation::class, 'alertable_id' => $r->id,
            'area' => $area, 'message' => $message, 'is_active' => true, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function closeAlert(Reservation $r, int $id): void
    {
        DB::table('pms_alerts')->where('alertable_type', Reservation::class)->where('alertable_id', $r->id)->where('id', $id)
            ->update(['is_active' => false, 'updated_at' => now()]) ?: throw new ReservationException(__('pms.opt.not_found'));
    }

    /**
     * Gösterilecek iletiler: etkin uyarılar (alan) + girişte "girişte göster" işaretli notlar.
     *
     * @return list<string>
     */
    public function messagesFor(Reservation $r, string $area): array
    {
        $out = DB::table('pms_alerts')->where('alertable_type', Reservation::class)->where('alertable_id', $r->id)->where('is_active', true)
            ->where('area', $area)->orderBy('id')->pluck('message')->all();
        if ($area === 'check_out') {
            array_push($out, ...$this->incomingRoutings($r));   // HATA-113
            array_push($out, ...self::lateCheckOut($r));
        }
        if ($area === 'check_in') {
            array_push($out, ...DB::table('pms_notes')->where('notable_type', Reservation::class)->where('notable_id', $r->id)->where('show_on_check_in', true)
                ->orderBy('id')->pluck('note')->all());
            if (! $r->payment_token_id && ReservationOptions::get((int) $r->property_id)['ask_credit_card_at_check_in']) {   // Suite8 Ask for Credit Card at Check-In
                $out[] = __('pms.opt.no_credit_card');
            }
        }

        return array_values(array_map('strval', $out));
    }

    /**
     * Suite8 Default Check Out Time (Setup.txt 16956): resmî çıkış saati geçtiyse kasiyer çıkışta uyarılır; günübirlikte Day use saati. İş günü
     * takvimden bir günden çok gerideyse (paralel dönem, geride kalan gece kapanışı) saat karşılaştırması anlamsızdır, uyarılmaz.
     *
     * @return list<string>
     */
    private static function lateCheckOut(Reservation $r): array
    {
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $r->property_id)->value('current_business_date'));
        $departure = CarbonImmutable::parse($r->departure_date->toDateString());
        if ($departure->gt($bd) || $bd->lt(CarbonImmutable::today()->subDay())) {
            return [];
        }
        $fees = app(EarlyLateFeeService::class);
        if ($fees->live($r, 'late_departure')->isNotEmpty() || $fees->question($r, 'late_departure')) {
            return [];   // Late Departure ücreti yazılmış ya da şimdi sorulacak: gecikme biliniyor, kasiyere ikinci kez sorulmaz
        }
        $time = ReservationOptions::officialTimes((int) $r->property_id, (bool) $r->is_day_use)[1];

        return now()->gt($departure->setTimeFromTimeString($time)) ? [__('pms.opt.late_check_out', ['time' => $time, 'date' => $departure->format('d.m.Y')])] : [];
    }

    /**
     * HATA-113 (Suite8 check-out'ta routing gösterir): başka açık rezervasyonların harcamaları bu rezervasyona (ya da folyosuna)
     * yönlendiriliyorsa çıkışta uyarılır; çıkıştan sonra o harcamalar kaynağın kendi folyosunda kalır (yönlendirme hedefi kapanır).
     *
     * @return list<string>
     */
    public function incomingRoutings(Reservation $r): array
    {
        $folios = DB::table('pms_folios')->where('reservation_id', $r->id)->pluck('id')->all();

        return DB::table('pms_routing_rules as x')->join('pms_reservations as s', 's.id', '=', 'x.source_reservation_id')
            ->leftJoin('pms_rooms as room', 'room.id', '=', 's.room_id')->leftJoin('pms_profiles as g', 'g.id', '=', 's.profile_id')
            ->where('x.is_active', true)->where('s.id', '<>', $r->id)->whereIn('s.status', ['confirmed', 'in_house'])
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('x.target_type', 'reservation')->where('x.target_reservation_id', $r->id))
                ->orWhere(fn ($w) => $w->where('x.target_type', 'folio')->whereIn('x.target_folio_id', $folios ?: [0])))
            ->groupBy('s.id', 's.confirmation_number', 'room.number', 'g.display_name')->orderBy('s.id')
            ->get(['s.confirmation_number', 'room.number', 'g.display_name'])
            ->map(fn ($s) => __('pms.opt.routing_incoming', ['room' => $s->number ?? '—', 'name' => (string) $s->display_name, 'no' => $s->confirmation_number]))->all();
    }

    /* ---------- notlar ---------- */

    public function addNote(Reservation $r, ?int $categoryId, string $note, bool $internal, bool $showOnCheckIn, ?int $userId): int
    {
        return (int) DB::table('pms_notes')->insertGetId(['property_id' => $r->property_id, 'notable_type' => Reservation::class, 'notable_id' => $r->id,
            'note_category_id' => $categoryId, 'note' => $note, 'is_internal' => $internal, 'show_on_check_in' => $showOnCheckIn,
            'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function deleteNote(Reservation $r, int $id): void
    {
        DeletedRows::of('reservation', $r->id, (int) $r->property_id, DB::table('pms_notes')->where('notable_type', Reservation::class)->where('notable_id', $r->id)->where('id', $id))
            ?: throw new ReservationException(__('pms.opt.not_found'));
    }

    /* ---------- özel istekler ---------- */

    public function addSpecial(Reservation $r, int $specialId, ?string $note, ?int $userId): void
    {
        DB::table('pms_reservation_special_requests')->updateOrInsert(['reservation_id' => $r->id, 'special_request_id' => $specialId],
            ['note' => $note, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function removeSpecial(Reservation $r, int $id): void
    {
        DeletedRows::of('reservation', $r->id, (int) $r->property_id, DB::table('pms_reservation_special_requests')->where('reservation_id', $r->id)->where('id', $id))
            ?: throw new ReservationException(__('pms.opt.not_found'));
    }

    /** Suite8: misafir profilindeki tercihler (preferences) rezervasyonun özel isteklerine alınır. Eklenen sayı. */
    public function copyProfilePreferences(Reservation $r, ?int $userId): int
    {
        $n = 0;
        $prefs = DB::table('pms_profile_preferences as pp')->join('pms_special_requests as s', 's.id', '=', 'pp.special_request_id')
            ->where('pp.profile_id', $r->profile_id)->where('s.is_active', true)->whereNull('s.deleted_at')->get(['pp.special_request_id', 'pp.note']);
        foreach ($prefs as $p) {
            if (! DB::table('pms_reservation_special_requests')->where('reservation_id', $r->id)->where('special_request_id', $p->special_request_id)->exists()) {
                $this->addSpecial($r, (int) $p->special_request_id, $p->note, $userId);
                $n++;
            }
        }

        return $n;
    }

    /* ---------- ikramlar ---------- */

    public function addAmenity(Reservation $r, int $amenityId, string $date, string $cycle, int $quantity, ?string $note, ?int $userId): int
    {
        $this->assertInStay($r, $date);

        return (int) DB::table('pms_reservation_amenities')->insertGetId(['reservation_id' => $r->id, 'amenity_id' => $amenityId, 'deliver_date' => $date,
            'cycle' => $cycle, 'quantity' => $quantity, 'status' => 'pending', 'note' => $note, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Bir kezlik ikram: satırın durumu. Her gün tekrarlanan ikramda teslim gün başınadır (pms_reservation_amenity_deliveries): satır "bekliyor"
     * kalır, ertesi gün yeniden listelenir; iptal kalan günlerin hepsini kapatır.
     *
     * @param  ?string  $date  her gün tekrarlananda hizmet günü (varsayılan iş günü)
     */
    public function setAmenityStatus(Reservation $r, int $id, string $status, ?int $userId, ?string $date = null): void
    {
        $row = DB::table('pms_reservation_amenities')->where('reservation_id', $r->id)->where('id', $id)->first() ?? throw new ReservationException(__('pms.opt.not_found'));
        if ($row->cycle === 'daily' && $row->status === 'pending' && $status !== 'cancelled') {
            $this->setDailyDelivery($r, $row, $status, $userId, $date);

            return;
        }
        if ($row->status !== 'pending' && $status !== 'pending') {
            throw new ReservationException(__('pms.opt.err_closed'));
        }
        DB::transaction(function () use ($r, $row, $status, $userId) {
            DB::table('pms_reservation_amenities')->where('id', $row->id)->update(['status' => $status,
                'delivered_by' => $status === 'delivered' ? $userId : null, 'delivered_at' => $status === 'delivered' ? now() : null, 'updated_at' => now()]);
            if ($status === 'delivered') {   // ücretliyse bugünün (bir kezlikte teslim gününün) kaydı
                $bd = Property::query()->findOrFail($r->property_id)->current_business_date->toDateString();
                $this->postAmenity($row->id, $row->cycle === 'once' ? substr((string) $row->deliver_date, 0, 10) : $bd, $userId);
            }
        });
    }

    private function setDailyDelivery(Reservation $r, object $row, string $status, ?int $userId, ?string $date): void
    {
        $bd = Property::query()->findOrFail($r->property_id)->current_business_date->toDateString();
        $date ??= $bd;
        if ($date > $bd || ! $this->amenityDue($r, $row, $date)) {
            throw new ReservationException(__('pms.opt.err_amenity_date', ['date' => CarbonImmutable::parse($date)->format('d.m.Y')]));
        }
        DB::transaction(function () use ($r, $row, $status, $userId, $date) {
            $table = DB::table('pms_reservation_amenity_deliveries');
            if ($status === 'pending') {
                DeletedRows::of('reservation', $r->id, (int) $r->property_id, $table->where('reservation_amenity_id', $row->id)->where('service_date', $date));

                return;
            }
            if (! $table->insertOrIgnore(['reservation_amenity_id' => $row->id, 'service_date' => $date, 'delivered_by' => $userId, 'delivered_at' => now()])) {
                throw new ReservationException(__('pms.opt.err_closed'));
            }
            $this->postAmenity((int) $row->id, $date, $userId);
        });
    }

    /** Her gün tekrarlanan ikram o gün verilir mi: ilk teslim gününden çıkıştan önceki güne kadar. */
    private function amenityDue(Reservation $r, object $row, string $date): bool
    {
        return $row->cycle === 'daily' && $row->status !== 'cancelled' && substr((string) $row->deliver_date, 0, 10) <= $date && $r->departure_date->toDateString() > $date;
    }

    /** Karttaki satır: her gün tekrarlanan ikramın bugünkü teslimi (pending / delivered; bugün verilmiyorsa ya da bir kezlikse null). */
    public function amenityDayStatus(Reservation $r, object $row): ?string
    {
        $bd = Property::query()->findOrFail($r->property_id)->current_business_date->toDateString();
        if (! $this->amenityDue($r, $row, $bd)) {
            return null;
        }

        return DB::table('pms_reservation_amenity_deliveries')->where('reservation_amenity_id', $row->id)->where('service_date', $bd)->exists() ? 'delivered' : 'pending';
    }

    /**
     * Ücretli ikramın bir hizmet gününün folyo kaydı (fiyat × adet, kod tablosundaki gelir koduyla). Aynı gün için ikinci kez yazılmaz;
     * fiyat ya da kod yoksa ikramdır, kayıt yok. Folyo açık değilse (misafir içeride değil) yazılmaz, sonraki gece kapanışı dener.
     */
    public function postAmenity(int $reservationAmenityId, string $date, ?int $userId): ?int
    {
        $row = DB::table('pms_reservation_amenities as x')->join('pms_amenities as a', 'a.id', '=', 'x.amenity_id')->where('x.id', $reservationAmenityId)
            ->first(['x.*', 'a.transaction_code_id', 'a.price', 'a.name']);
        if (! $row || $row->status === 'cancelled' || ! $row->transaction_code_id || (float) $row->price <= 0
            || DB::table('pms_reservation_amenity_postings')->where('reservation_amenity_id', $row->id)->where('service_date', $date)->exists()) {
            return null;
        }
        $posting = $this->serviceCharge((int) $row->reservation_id, (int) $row->transaction_code_id, round((float) $row->price * (int) $row->quantity, 2),
            (int) $row->quantity, $row->name.' '.CarbonImmutable::parse($date)->format('d.m.Y'), 'amenity:'.$row->id.':'.$date, $userId);
        if ($posting === null) {
            return null;
        }
        DB::table('pms_reservation_amenity_postings')->insert(['reservation_amenity_id' => $row->id, 'service_date' => $date, 'posting_id' => $posting, 'created_at' => now()]);

        return $posting;
    }

    /** Ücretli transferin folyo kaydı (bir kez; posting_id). Hizmet günü: alış tarihi, yoksa geliş / çıkış günü. */
    public function postTransport(int $transportId, ?int $userId): ?int
    {
        $row = DB::table('pms_reservation_transports as x')->join('pms_transport_types as t', 't.id', '=', 'x.transport_type_id')->where('x.id', $transportId)
            ->first(['x.*', 't.transaction_code_id', 't.price', 't.name']);
        if (! $row || $row->posting_id || $row->status === 'cancelled' || ! $row->transaction_code_id || (float) $row->price <= 0) {
            return null;
        }
        $posting = $this->serviceCharge((int) $row->reservation_id, (int) $row->transaction_code_id, round((float) $row->price, 2), 1,
            trim($row->name.' '.($row->flight_no ?? '')), 'transport:'.$row->id, $userId);
        if ($posting !== null) {
            DB::table('pms_reservation_transports')->where('id', $row->id)->update(['posting_id' => $posting, 'updated_at' => now()]);
        }

        return $posting;
    }

    /**
     * Gece kapanışı: kapanan güne kadar (dahil) hizmet günü gelmiş, yazılmamış ücretli ikram ve transferler (içerideki misafir).
     *
     * Yazılamayan satır (geçersiz kod, kapalı folyo …) gece kapanışını durdurmaz (HATA-56): atlanır, "services_skipped" listesinde
     * oda / hizmet / neden ile raporlanır ve sonraki kapanış yeniden dener.
     *
     * @return array{amenities_posted: int, transports_posted: int, services_skipped?: list<string>}
     */
    public function postServicesForDate(int $propertyId, string $bd, ?int $userId): array
    {
        $skipped = [];
        $attempt = function (callable $post, int $reservationId, string $label) use (&$skipped): bool {
            try {
                return DB::transaction(fn () => $post()) !== null;   // savepoint: yarım kayıt kalmaz
            } catch (ReservationException|PostingException $e) {
                $room = DB::table('pms_reservations as r')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->where('r.id', $reservationId)->value('rm.number');
                $skipped[] = trim(($room ? $room.' · ' : '').$label.': '.$e->getMessage());

                return false;
            }
        };
        $amenities = 0;
        $rows = DB::table('pms_reservation_amenities as x')->join('pms_reservations as r', 'r.id', '=', 'x.reservation_id')->join('pms_amenities as a', 'a.id', '=', 'x.amenity_id')
            ->where('r.property_id', $propertyId)->where('r.status', 'in_house')->where('x.status', '<>', 'cancelled')
            ->whereNotNull('a.transaction_code_id')->where('a.price', '>', 0)->where('x.deliver_date', '<=', $bd)
            ->get(['x.id', 'x.cycle', 'x.deliver_date', 'x.reservation_id', 'a.name']);
        foreach ($rows as $row) {
            $first = substr((string) $row->deliver_date, 0, 10);
            $date = $row->cycle === 'daily' ? $bd : $first;   // her gün: kapanan günün kaydı; bir kez: teslim günü (kaçırıldıysa geriye dönük)
            $amenities += $attempt(fn () => $this->postAmenity((int) $row->id, $date, $userId), (int) $row->reservation_id, (string) $row->name) ? 1 : 0;
        }
        $transports = 0;
        $rows = DB::table('pms_reservation_transports as x')->join('pms_reservations as r', 'r.id', '=', 'x.reservation_id')->join('pms_transport_types as t', 't.id', '=', 'x.transport_type_id')
            ->where('r.property_id', $propertyId)->where('r.status', 'in_house')->where('x.status', '<>', 'cancelled')->whereNull('x.posting_id')
            ->whereNotNull('t.transaction_code_id')->where('t.price', '>', 0)
            ->get(['x.id', 'x.pickup_at', 'x.direction', 'r.arrival_date', 'r.departure_date', 'x.reservation_id', 't.name']);
        foreach ($rows as $row) {
            $day = $row->pickup_at ? substr((string) $row->pickup_at, 0, 10) : substr((string) ($row->direction === 'arrival' ? $row->arrival_date : $row->departure_date), 0, 10);
            if ($day <= $bd) {
                $transports += $attempt(fn () => $this->postTransport((int) $row->id, $userId), (int) $row->reservation_id, (string) $row->name) ? 1 : 0;
            }
        }

        return ['amenities_posted' => $amenities, 'transports_posted' => $transports] + ($skipped ? ['services_skipped' => $skipped] : []);
    }

    /** Rezervasyonun 1. penceresine (yönlendirme kurallarıyla) harcama; folyo açık değilse null. */
    private function serviceCharge(int $reservationId, int $codeId, float $amount, int $quantity, string $text, string $key, ?int $userId): ?int
    {
        $r = Reservation::query()->find($reservationId);
        if (! $r || $r->status !== 'in_house') {
            return null;
        }
        $folio = Folio::query()->where('reservation_id', $r->id)->where('window', 1)->where('status', 'open')->first();
        if (! $folio) {
            return null;
        }
        // HATA-56: yalnız etkin gelir kodu (eski tanımlarda ödeme / depozito kodu kalmış olabilir) — anlaşılır hata, 500 değil
        $code = TransactionCode::query()->withTrashed()->find($codeId);
        if (! $code || $code->trashed() || ! $code->is_active || $code->type !== 'revenue') {
            throw new ReservationException(__('pms.opt.err_service_code', ['code' => $code->code ?? '#'.$codeId]));
        }
        try {
            return (int) app(PostingService::class)->charge($folio, $code, $amount / max(1, $quantity), $quantity, $text,
                ['posted_by' => $userId, 'idempotency_key' => 'svc:'.$key])->id;
        } catch (PostingException $e) {
            throw new ReservationException($e->getMessage());
        }
    }

    /**
     * Günün teslim listesi (kat hizmetleri / F&B): bir kezlik o gün, her gün tekrarlananlar konaklama boyunca; durum o günün teslimidir.
     *
     * @return Collection<int, object>
     */
    public function amenitiesDue(int $propertyId, string $date): Collection
    {
        return DB::table('pms_reservation_amenities as ra')->join('pms_reservations as r', 'r.id', '=', 'ra.reservation_id')
            ->join('pms_amenities as a', 'a.id', '=', 'ra.amenity_id')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')
            ->where('r.property_id', $propertyId)->whereIn('r.status', ['confirmed', 'tentative', 'in_house'])->where('ra.status', '<>', 'cancelled')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('ra.cycle', 'once')->where('ra.deliver_date', $date))
                ->orWhere(fn ($w) => $w->where('ra.cycle', 'daily')->where('ra.deliver_date', '<=', $date)->where('r.departure_date', '>', $date)))
            ->leftJoin('pms_reservation_amenity_deliveries as d', fn ($j) => $j->on('d.reservation_amenity_id', '=', 'ra.id')->where('d.service_date', $date)->where('ra.cycle', 'daily'))
            ->orderBy('rm.number')->select([DB::raw("CASE WHEN d.id IS NULL THEN ra.status ELSE 'delivered' END AS status")])->addSelect(['ra.id', 'ra.quantity', 'ra.cycle', 'a.code', 'a.name', 'a.department', 'rm.number as room', 'r.id as reservation_id'])->get();
    }

    /* ---------- transferler ---------- */

    /** @param array{direction: string, transport_type_id: int, pickup_at: ?string, location: ?string, flight_no: ?string, persons: int, note: ?string} $data */
    public function addTransport(Reservation $r, array $data, ?int $userId): int
    {
        if ($data['pickup_at']) {
            $day = substr($data['pickup_at'], 0, 10);
            $expected = $data['direction'] === 'arrival' ? $r->arrival_date->toDateString() : $r->departure_date->toDateString();
            if (abs(CarbonImmutable::parse($day)->diffInDays(CarbonImmutable::parse($expected), false)) > 1) {
                throw new ReservationException(__('pms.opt.err_transport_day', ['date' => CarbonImmutable::parse($expected)->format('d.m.Y')]));
            }
        }

        return (int) DB::table('pms_reservation_transports')->insertGetId($data + ['reservation_id' => $r->id, 'status' => 'requested', 'created_by' => $userId,
            'created_at' => now(), 'updated_at' => now()]);
    }

    public function setTransportStatus(Reservation $r, int $id, string $status, ?int $userId = null): void
    {
        $row = DB::table('pms_reservation_transports')->where('reservation_id', $r->id)->where('id', $id)->first() ?? throw new ReservationException(__('pms.opt.not_found'));
        if (in_array($row->status, ['done', 'cancelled'], true)) {
            throw new ReservationException(__('pms.opt.err_closed'));
        }
        DB::transaction(function () use ($row, $status, $userId) {
            DB::table('pms_reservation_transports')->where('id', $row->id)->update(['status' => $status, 'updated_at' => now()]);
            if ($status === 'done') {
                $this->postTransport((int) $row->id, $userId);
            }
        });
    }

    /* ---------- ödeme provizyonu ---------- */

    /** Önerilen provizyon tutarı (Suite8: konaklama tutarı + sabit ücretler). */
    public function suggestedAuthorization(Reservation $r): float
    {
        // FD-11: öneri rezervasyonun dövizindedir; sabit ücretler önce otel para birimine çevrilir (kur yoksa eklenmez)
        $today = Property::query()->findOrFail($r->property_id)->current_business_date->toDateString();
        $fixed = DB::table('pms_fixed_charges')->where('reservation_id', $r->id)->get(['amount', 'currency_code'])
            ->sum(fn ($f) => (float) $f->amount * ($f->currency_code ? (float) ContractExchangeRate::chargeRate($r, $f->currency_code, $today) : 1.0));
        $rate = ContractExchangeRate::rate($r, $r->currency_code, null);   // sözleşme kuru
        $fixed = $rate ? $fixed / $rate : 0.0;

        return round((float) $r->total_room_amount + max(0, $fixed), 2);
    }

    public function requestAuthorization(Reservation $r, float $amount, string $currency, ?string $note, ?int $userId): int
    {
        if (! $r->payment_token_id) {
            throw new ReservationException(__('pms.opt.err_no_card'));
        }

        return (int) DB::table('pms_billing_authorizations')->insertGetId(['reservation_id' => $r->id, 'type' => 'card_preauth', 'payment_token_id' => $r->payment_token_id,
            'amount' => $amount, 'currency_code' => $currency, 'status' => 'requested', 'note' => $note, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** requested → approved (onay kodu zorunlu) / declined · approved → released. */
    public function setAuthorizationStatus(Reservation $r, int $id, string $status, ?string $approvalCode, ?string $expiresAt, ?int $userId): void
    {
        $row = DB::table('pms_billing_authorizations')->where('reservation_id', $r->id)->where('id', $id)->first() ?? throw new ReservationException(__('pms.opt.not_found'));
        $allowed = ['requested' => ['approved', 'declined'], 'approved' => ['released']][$row->status] ?? [];
        if (! in_array($status, $allowed, true)) {
            throw new ReservationException(__('pms.opt.err_auth_step', ['from' => __('pms.opt.auth_statuses.'.$row->status), 'to' => __('pms.opt.auth_statuses.'.$status)]));
        }
        if ($status === 'approved' && trim((string) $approvalCode) === '') {
            throw new ReservationException(__('pms.opt.err_approval_code'));
        }
        DB::table('pms_billing_authorizations')->where('id', $row->id)->update(array_filter([
            'approval_code' => $status === 'approved' ? trim((string) $approvalCode) : null,
            'approved_by' => $status === 'approved' ? $userId : null, 'approved_at' => $status === 'approved' ? now() : null,
            'expires_at' => $status === 'approved' ? ($expiresAt ?: now()->addDays(7)) : null,
            'released_at' => $status === 'released' ? now() : null,
        ], fn ($v) => $v !== null) + ['status' => $status, 'updated_at' => now()]);
    }

    /** Çıkışta onaylı provizyonlar bırakılır (karttaki blokaj kalkar; sanal POS bağlanınca iptal mesajı da gider). */
    public function releaseAuthorizations(Reservation $r): int
    {
        return DB::table('pms_billing_authorizations')->where('reservation_id', $r->id)->whereIn('status', ['approved', 'requested'])
            ->update(['status' => 'released', 'released_at' => now(), 'updated_at' => now()]);
    }

    /* ---------- güvence depozitosu ---------- */

    public function requireDeposit(Reservation $r, string $method, float $amount, string $currency, ?int $userId): int
    {
        return (int) DB::table('pms_security_deposits')->insertGetId(['property_id' => $r->property_id, 'reservation_id' => $r->id, 'profile_id' => $r->profile_id,
            'method' => $method, 'required_amount' => $amount, 'currency_code' => $currency, 'status' => 'required', 'created_by' => $userId,
            'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * collect: alındı · refund: iade (referans) · withhold: kesinti (gerekçe ve harcama kodu zorunlu). Kalan = alınan − iade − kesinti.
     * Alma / iade kullanıcının açık kasa vardiyasından geçer (vardiya yoksa yapılmaz); kesinti folyoya yazılır. Dönen: hareket kimliği.
     */
    public function moveDeposit(Reservation $r, int $id, string $action, float $amount, ?string $text, User $user, ?int $withholdCodeId = null): int
    {
        $shift = null;
        if ($action !== 'withhold') {
            $shift = app(CashierService::class)->openShift((int) $r->property_id, $user)
                ?? throw new ReservationException(__('pms.opt.err_no_shift'));
        }

        return DB::transaction(function () use ($r, $id, $action, $amount, $text, $user, $shift, $withholdCodeId) {
            ReservationLock::rows([$r->id]);   // rezervasyon vardiyadan ve depozitodan önce
            if ($shift) {
                $shift = CashierService::lockOpen((int) $shift->id);   // HATA-65
            }
            $d = DB::table('pms_security_deposits')->where('reservation_id', $r->id)->where('id', $id)->lockForUpdate()->first()
                ?? throw new ReservationException(__('pms.opt.not_found'));
            $held = round((float) $d->collected_amount - (float) $d->refunded_amount - (float) $d->withheld_amount, 2);
            if ($action !== 'collect' && $amount > $held + 0.004) {
                throw new ReservationException(__('pms.opt.err_deposit_more', ['held' => number_format($held, 2, ',', '.')]));
            }
            if ($action === 'withhold' && trim((string) $text) === '') {
                throw new ReservationException(__('pms.opt.err_withhold_reason'));
            }
            $property = Property::query()->findOrFail($r->property_id);
            $baseAmount = $this->baseAmount($property, (string) $d->currency_code, $amount);
            $movement = ['property_id' => $r->property_id, 'security_deposit_id' => $d->id, 'reservation_id' => $r->id,
                'business_date' => $property->current_business_date->toDateString(), 'currency_code' => $d->currency_code, 'amount' => round($amount, 2),
                'base_amount' => $baseAmount, 'reference' => $text !== null && trim($text) !== '' ? trim($text) : null, 'posted_by' => $user->id, 'created_at' => now()];
            if ($action === 'withhold') {
                $code = $withholdCodeId ? TransactionCode::query()->where('property_id', $r->property_id)->whereKey($withholdCodeId)->first() : null;
                if (! $code || in_array($code->type, ['payment', 'deposit', 'paid_out', 'internal'], true)) {
                    throw new ReservationException(__('pms.opt.err_withhold_code'));
                }
                try {
                    $folio = Folio::query()->where('reservation_id', $r->id)->where('window', 1)->first() ?? app(FolioService::class)->window($r, 1);
                    $posting = app(PostingService::class)->charge($folio, $code, $baseAmount, 1, __('pms.opt.withhold_text', ['reason' => trim((string) $text)]),
                        ['posted_by' => $user->id, 'note' => 'security_deposit:'.$d->id, 'amount_is_gross' => true]);   // mahsupla aynı tutar
                } catch (PostingException $e) {
                    throw new ReservationException($e->getMessage());
                }
                // HATA-55: kesinti tutarı depozitodan karşılanır — misafir ikinci kez ödemesin diye aynı tutarda "depozitodan mahsup" alacağı
                // (ödeme tipi, vardiyasız: para depozito alınırken kasaya zaten girdi). Folyo net 0; ters kayıt ikisini birlikte çevirir.
                $applied = $this->depositAppliedCode((int) $r->property_id);
                try {
                    $credit = app(PostingService::class)->payment($posting->folio()->firstOrFail(), $applied, $baseAmount,
                        __('pms.opt.deposit_applied_text', ['reason' => trim((string) $text)]), ['posted_by' => $user->id, 'note' => 'security_deposit:'.$d->id]);
                } catch (PostingException $e) {
                    throw new ReservationException($e->getMessage());
                }
                $openShift = app(CashierService::class)->openShift((int) $r->property_id, $user);
                $movement += ['kind' => 'withhold', 'transaction_code_id' => $code->id, 'posting_id' => $posting->id, 'applied_posting_id' => $credit->id,
                    'cashier_shift_id' => $openShift?->id];   // vardiya raporunda "mahsup" satırı (kasa toplamına girmez)
            } else {
                $payment = $this->depositPaymentCode((int) $r->property_id, (string) $d->method, (string) $d->currency_code)
                    ?? throw new ReservationException(__('pms.cash.err_no_code', ['currency' => $d->currency_code]));
                $movement += ['kind' => $action === 'collect' ? 'security_deposit_in' : 'security_deposit_out', 'cashier_shift_id' => $shift->id,
                    'transaction_code_id' => $payment->id];
            }
            $movementId = (int) DB::table('pms_security_deposit_movements')->insertGetId($movement);
            DB::table('pms_security_deposit_movements')->where('id', $movementId)->update(['document_no' => 'SD'.str_pad((string) $movementId, 6, '0', STR_PAD_LEFT)]);

            $values = match ($action) {
                'collect' => ['collected_amount' => (float) $d->collected_amount + $amount] + ($text ? ['card_reference' => $text] : []),
                'refund' => ['refunded_amount' => (float) $d->refunded_amount + $amount] + ($text ? ['refund_reference' => $text] : []),
                'withhold' => ['withheld_amount' => (float) $d->withheld_amount + $amount, 'reason' => trim(($d->reason ? $d->reason.' · ' : '').$text)],
            };
            $values['status'] = self::depositStatus(array_merge((array) $d, $values));
            DB::table('pms_security_deposits')->where('id', $d->id)->update($values + ['updated_at' => now()]);

            return $movementId;
        });
    }

    /** @param array<string, mixed> $d */
    private static function depositStatus(array $d): string
    {
        $left = round((float) $d['collected_amount'] - (float) $d['refunded_amount'] - (float) $d['withheld_amount'], 2);

        return match (true) {
            (float) $d['collected_amount'] <= 0 => 'required',
            $left > 0 && (float) $d['refunded_amount'] + (float) $d['withheld_amount'] > 0 => 'partially_refunded',
            $left > 0 => 'collected',
            (float) $d['withheld_amount'] > 0 => 'withheld',
            default => 'refunded',
        };
    }

    /** Depozitodan mahsup kodu: ayardaki kod (etkin ödeme / depozito kodu, ayar ekranıyla aynı kural GlobalSettings::codeRule), yoksa varsayılan 905. */
    public function depositAppliedCode(int $propertyId): TransactionCode
    {
        $code = (string) (ReservationOptions::get($propertyId)['deposit_applied_code'] ?: self::DEPOSIT_APPLIED_CODE);

        return GlobalSettings::codeRule(TransactionCode::query()->where('property_id', $propertyId)->where('code', $code), 'deposit_applied_code')->first()
            ?? throw new ReservationException(__('pms.opt.err_applied_code', ['code' => $code]));
    }

    /** Varsayılan mahsup kodunu (905, ödeme tipi, nakit dışı tür) yoksa açar — göç ve tanım verisi. */
    public static function ensureDepositAppliedCode(int $propertyId): void
    {
        if (DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', self::DEPOSIT_APPLIED_CODE)->exists()) {
            return;
        }
        $group = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->whereIn('code', ['904', '900'])->orderByDesc('code')->value('group_id')
            ?? DB::table('pms_transaction_code_groups')->where('property_id', $propertyId)->orderByDesc('code')->value('id');
        if (! $group) {
            return;
        }
        DB::table('pms_transaction_codes')->insert(['property_id' => $propertyId, 'group_id' => $group, 'code' => self::DEPOSIT_APPLIED_CODE,
            'name' => 'Security deposit applied', 'type' => 'payment', 'payment_kind' => 'deposit_applied', 'manual_post_allowed' => false,
            'is_tax_inclusive' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Ters kayıt kancası (PostingService::reverse): kesintinin gelir ya da mahsup kaydı çevrilince diğeri de çevrilir, kesinti geri alınır
     * (depozito yeniden elde). Çağrı tekrar girerse hareket zaten geri alınmış olduğundan durur.
     */
    public function onPostingReversed(int $postingId, ?int $userId): void
    {
        $m = DB::table('pms_security_deposit_movements')->where('kind', 'withhold')->whereNull('reversed_at')
            ->where(fn ($q) => $q->where('posting_id', $postingId)->orWhere('applied_posting_id', $postingId))->lockForUpdate()->first();
        if (! $m) {
            return;
        }
        DB::table('pms_security_deposit_movements')->where('id', $m->id)->update(['reversed_at' => now(), 'reversed_by' => $userId]);
        $d = DB::table('pms_security_deposits')->where('id', $m->security_deposit_id)->lockForUpdate()->first();
        $values = ['withheld_amount' => max(0, round((float) $d->withheld_amount - (float) $m->amount, 2))];
        $values['status'] = self::depositStatus(array_merge((array) $d, $values));
        DB::table('pms_security_deposits')->where('id', $d->id)->update($values + ['updated_at' => now()]);
        $partner = (int) ((int) $m->posting_id === $postingId ? $m->applied_posting_id : $m->posting_id);
        $p = $partner ? Posting::query()->find($partner) : null;
        if ($p && ! $p->reversed_by_id) {
            app(PostingService::class)->reverse($p, null, __('pms.opt.withhold_reversed'), $userId);
        }
    }

    /** Depozitonun kasadaki ödeme kodu: nakit → nakit kodu (dövizli nakit aynı kodla döviz cinsinden), kart / havale → o türün dövize uyan kodu. */
    public function depositPaymentCode(int $propertyId, string $method, string $currency): ?object
    {
        $kind = self::DEPOSIT_PAYMENT_KIND[$method] ?? 'cash';
        if ($kind === 'cash') {
            return app(CashMovementService::class)->cashCode($propertyId, $currency);
        }
        $base = Property::query()->findOrFail($propertyId)->base_currency;

        return DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('type', 'payment')->where('is_active', true)->where('payment_kind', $kind)
            ->where(fn ($q) => $q->where('currency_code', $currency)->orWhereNull('currency_code')->when($currency === $base, fn ($w) => $w->orWhere('currency_code', $base)))
            ->orderByRaw('CASE WHEN currency_code = ? THEN 0 ELSE 1 END', [$currency])->orderByRaw('CAST(code AS UNSIGNED)')->first(['id', 'code', 'name', 'payment_kind']);
    }

    private function baseAmount(Property $property, string $currency, float $amount): float
    {
        if ($currency === $property->base_currency) {
            return round($amount, 2);
        }
        $rate = (float) (app(ExchangeRateService::class)->current($property->id, $currency)?->posting_rate ?? 0);
        if ($rate <= 0) {
            throw new ReservationException(__('pms.cash.err_no_rate', ['currency' => $currency]));
        }

        return round($amount * $rate, 2);
    }

    /**
     * Elde tutulan güvence, döviz bazında (HATA-58: farklı dövizler toplanmaz; çıkışta uyarı için).
     *
     * @return array<string, float> döviz => tutar (yalnız elde kalanı olanlar)
     */
    public function depositHeld(Reservation $r): array
    {
        return DB::table('pms_security_deposits')->where('reservation_id', $r->id)->groupBy('currency_code')
            ->selectRaw('currency_code, SUM(collected_amount - refunded_amount - withheld_amount) AS h')->pluck('h', 'currency_code')
            ->map(fn ($h) => round((float) $h, 2))->filter(fn ($h) => $h > 0.004)->all();
    }

    /** "500,00 EUR, 1.000,00 TRY" (uyarı metni için) */
    public static function formatHeld(array $held): string
    {
        return collect($held)->map(fn ($v, $c) => number_format($v, 2, ',', '.').' '.$c)->implode(', ');
    }

    private function assertInStay(Reservation $r, string $date): void
    {
        if ($date < $r->arrival_date->toDateString() || $date > $r->departure_date->toDateString()) {
            throw new ReservationException(__('pms.opt.err_stay', ['from' => $r->arrival_date->format('d.m.Y'), 'to' => $r->departure_date->format('d.m.Y')]));
        }
    }
}
