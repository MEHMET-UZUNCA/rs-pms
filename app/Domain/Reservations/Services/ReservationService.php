<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Cashiering\Services\CommissionService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\TaxExemptionService;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\NumberSequenceService;
use App\Domain\Core\Services\TaxCalculator;
use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Housekeeping\Services\RoomServiceFlagService;
use App\Domain\Housekeeping\Support\UndoRoomStatus;
use App\Domain\Inventory\Models\Room;
use App\Domain\Inventory\Models\RoomType;
use App\Domain\Inventory\Support\RoomLock;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Rates\Models\Package;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\AllowanceService;
use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Rates\Services\PromotionService;
use App\Domain\Rates\Services\RateCalculator;
use App\Domain\Reservations\Exceptions\CurrencyChangeException;
use App\Domain\Reservations\Exceptions\DirtyRoomException;
use App\Domain\Reservations\Exceptions\EarlyLateFeeException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Exceptions\RoomMoveReasonRequired;
use App\Domain\Reservations\Exceptions\RoomTypeChangeRequired;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Support\ChildCategories;
use App\Domain\Reservations\Support\EarlyLateDecision;
use App\Domain\Reservations\Support\LinkedGuestRules;
use App\Domain\Reservations\Support\NightRows;
use App\Domain\Reservations\Support\ReservationLock;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Domain\Reservations\Support\ShareRate;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rezervasyon yaşam döngüsü: açma, tarih değiştirme, iptal, oda atama, giriş, çıkış.
 * Gece satırları fiyat hesaplamasıyla doldurulur; elle girilen gece fiyatı (override) tarih değişikliğinde korunur.
 * Her değişiklikte müsaitlik ilgili aralık için yeniden hesaplanır ve durum geçmişi yazılır.
 */
class ReservationService
{
    /** HATA-117: kaydı durdurmayan uyarılar (ör. günübirlikle aynı gün gelen konaklama); çağıran ekran iletiye ekler. */
    private array $warnings = [];

    /** "Yeni rezervasyonla paylaş"ta seçilerek kopyalananlar; hazır seçim (kılavuz: kaydın kopyası) kişiler dışında hepsi */
    public const SHARE_COPY = ['manual_price', 'promotion', 'packages', 'fixed_charges', 'children'];

    public const SHARE_COPY_DEFAULT = ['manual_price', 'promotion', 'packages', 'fixed_charges'];

    /**
     * SORU-36: kişi sayısı oda tipi kapasitesini aşınca ekran uyarır ama kayıt durmaz (engel, gerekçe, ek onay yok). Kural RoomType::exceeded
     * (Web API aynı kuralla reddeder). Yalnız yeni kayıtta ya da kişi sayısı / oda tipi değişince çağrılır. Fidelio aktarımı ve eşitleme uyarmaz.
     */
    private function warnOverCapacity(Reservation $reservation): void
    {
        if (SyncContext::syncing()) {
            return;
        }
        $type = DB::table('pms_room_types')->where('id', $reservation->room_type_id)->first(['code', 'max_adults', 'max_children', 'max_occupancy']);
        $over = $type ? RoomType::exceeded($type, (int) $reservation->adults, (int) $reservation->children) : null;
        if ($over) {
            $this->warnings[] = __('pms.res.capacity_'.$over[0], ['type' => $type->code, 'allowed' => $over[1], 'given' => $over[2]]);
        }
        $this->warnShareCapacity($reservation);
    }

    /**
     * QA bo — otelin kararı: paylaşılan odada toplam kişi oda tipi kapasitesini aşarsa uyarır, kayıt sürer. Yalnız aynı odayı paylaşan açık
     * (beklenen / içeride) kayıtların, iş gününden önce olmayan ortak geceleri sayılır. Paylaşım kurulurken grubun bütün geceleri, sonra yalnız
     * değişen kaydın geceleri denetlenir. Paylaşım başına tek uyarı kalır (ara adımın uyarısı son durumla değişir).
     * Tarih değişikliğinde yalnız yeni eklenen geceler sayılır; kesinleşen ve geri alınan kaydın bütün geceleri yenidir.
     *
     * @param  list<string>  $oldDates  tarih değişikliğinden önceki geceler (yeniden uyarılmaz)
     */
    private function warnShareCapacity(Reservation $reservation, bool $wholeGroup = false, array $oldDates = []): void
    {
        if (SyncContext::syncing() || ! $reservation->share_group_id) {
            return;
        }
        $key = 'share-capacity-'.$reservation->share_group_id;
        unset($this->warnings[$key]);
        $sharers = in_array($reservation->status, ['confirmed', 'tentative', 'in_house'], true) ? $this->capacitySharers($reservation) : collect();
        if ($sharers->isEmpty()) {
            return;
        }
        $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
        $own = array_flip(array_diff($this->nightDates($reservation), $oldDates));
        $nights = [];
        foreach ([$reservation, ...$sharers] as $m) {
            foreach ($this->nightDates($m) as $date) {
                if ($date >= $bd && ($wholeGroup || isset($own[$date]))) {
                    $nights[$date][] = $m;
                }
            }
        }
        ksort($nights);
        // Henüz odası olmayan kayıtta kapasite paylaşanın odasınınkidir (iptaldeyken grubun oda tipi değişmiş olabilir)
        $typeId = ($reservation->room_id ? $reservation : $sharers->first(fn (Reservation $m) => $m->room_id !== null) ?? $reservation)->room_type_id;
        $type = DB::table('pms_room_types')->where('id', $typeId)->first(['code', 'max_adults', 'max_children', 'max_occupancy']);
        $worst = null;
        $dates = [];
        foreach ($nights as $date => $members) {
            $sum = fn (string $field) => array_sum(array_map(fn ($m) => (int) $m->{$field}, $members));
            $over = $type && count($members) > 1 ? RoomType::exceeded($type, $sum('adults'), $sum('children')) : null;
            if ($over) {
                $dates[] = CarbonImmutable::parse($date)->format('d.m.Y');
                $worst = $worst === null || $over[2] - $over[1] > $worst[2] - $worst[1] ? $over : $worst;
            }
        }
        if ($worst) {
            $this->warnings[$key] = __('pms.share.capacity_'.$worst[0], ['type' => $type->code, 'allowed' => $worst[1], 'given' => $worst[2],
                'dates' => implode(', ', array_slice($dates, 0, 3)).(count($dates) > 3 ? ' … '.end($dates) : '')]);
        }
    }

    /**
     * Kapasitede birlikte sayılan açık paylaşımcılar: geri alınan ya da bekleme listesinden kesinleşen kaydın odası henüz yoktur, paylaşanın
     * odasında sayılır. Grup birden çok odaya dağılmışsa hangi odaya gideceği bilinmez; yalnız aynı odadakiler sayılır (atanınca denetlenir).
     *
     * @return Collection<int, Reservation>
     */
    private function capacitySharers(Reservation $reservation): Collection
    {
        $open = Reservation::query()->where('share_group_id', $reservation->share_group_id)->where('id', '<>', $reservation->id)
            ->whereIn('status', ['confirmed', 'tentative', 'in_house'])->orderBy('id')->get();
        $rooms = $open->pluck('room_id')->push($reservation->room_id)->filter()->unique();

        return $rooms->count() > 1 ? $this->roomSharers($reservation) : $open;
    }

    /** @return list<string> */
    public function takeWarnings(): array
    {
        [$out, $this->warnings] = [array_values(array_unique($this->warnings)), []];

        return $out;
    }

    /** HATA-95: bütün konaklamayı sabit fiyatlı yapan elle fiyat kaynakları (gece / pansiyon değişikliği değil). */
    public const FIXED_SOURCES = ['card', 'legacy', 'fixed'];

    /** Son tarih değişikliğinde sabit fiyatla eklenen geceler (ekran iletisi için): ['nights' => n, 'total' => toplam oda tutarı] */
    public ?array $lastFixedExtension = null;

    public function __construct(
        private readonly RateCalculator $rates,
        private readonly TaxCalculator $taxes,
        private readonly AvailabilityService $availability,
        private readonly NumberSequenceService $numbers,
    ) {}

    /**
     * Tek kilit sırası: rezervasyon(lar; paylaşım grubu dahil, id sırasıyla) → oda(lar) → oda tipi (müsaitlik). İşlemin başında çağrılır;
     * verilen modeller kilit altındaki güncel değerleri alır (bayat durum / oda ile karar verilmez). Bkz. RoomLock.
     *
     * @param  Reservation|iterable<Reservation>  $reservations
     * @param  array<int|string|null>  $roomIds  rezervasyonların şimdiki odalarına ek olarak kilitlenecek (hedef) odalar
     * @param  array<int|string|null>  $roomTypeIds  ek (hedef) oda tipleri
     */
    public function lockForWrite(Reservation|iterable $reservations, array $roomIds = [], array $roomTypeIds = []): void
    {
        $models = collect($reservations instanceof Reservation ? [$reservations] : $reservations)->keyBy('id');
        $ids = $models->keys();
        if ($ids->isNotEmpty()) {
            $groups = Reservation::query()->whereIn('id', $ids)->whereNotNull('share_group_id')->distinct()->pluck('share_group_id');
            $ids = $groups->isEmpty() ? $ids : $ids->merge(Reservation::query()->whereIn('share_group_id', $groups)->pluck('id'));
        }
        foreach ($ids->map(fn ($id) => (int) $id)->unique()->sort() as $id) {
            $row = Reservation::query()->whereKey($id)->lockForUpdate()->first();
            $roomIds[] = $row?->room_id;
            array_push($roomTypeIds, $row?->room_type_id, $row?->charge_room_type_id);
            $propertyId = $row->property_id ?? $propertyId ?? null;
            $inBlock = ($inBlock ?? false) || $row?->block_id;
            if ($row && isset($models[$id]) && ! $models[$id]->isDirty()) {
                $models[$id]->setRawAttributes($row->getAttributes(), true);
            }
        }
        RoomLock::rooms($roomIds);
        // Tip kilidi gece eklenmeden önce: ekleme, yabancı anahtar için tipte paylaşımlı kilit alır; iki işlem sonra müsaitlikte yazma kilidine
        // geçerken birbirini bekler (deadlock).
        // Blok üyesi ya da tip değişikliği bütün tiplerin müsaitliğini yeniler: hepsi baştan, id sırasıyla kilitlenir.
        $types = collect([...$roomTypeIds, ...DB::table('pms_rooms')->whereIn('id', array_filter($roomIds))->pluck('room_type_id')])->filter()->map(fn ($id) => (int) $id)->unique();
        isset($propertyId) && (($inBlock ?? false) || $types->count() > 1) ? AvailabilityService::lockRoomTypes((int) $propertyId) : RoomLock::types($types);
    }

    /**
     * @param  array<string,mixed>  $data  property_id, profile_id, room_type_id, rate_code_id, arrival_date, departure_date, adults,
     *                                     reservation_type_id, market_segment_id, source_code_id + isteğe bağlı diğer rezervasyon alanları,
     *                                     child_bands [1=>n,2=>n,3=>n,4=>Other CA], extra_beds, manual_amount (tüm geceler için elle fiyat)
     */
    public function create(array $data, ?int $userId = null, bool $allowPast = false): Reservation
    {
        return DB::transaction(function () use ($data, $userId, $allowPast) {
            $arrival = CarbonImmutable::parse($data['arrival_date']);
            $departure = CarbonImmutable::parse($data['departure_date']);
            if ($departure->lte($arrival) && empty($data['is_day_use'])) {
                throw new ReservationException(__('pms.err.departure_after'));
            }
            if (! empty($data['is_day_use']) && ! $departure->isSameDay($arrival)) {   // EKSIK-105: günübirlikte çıkış = giriş
                throw new ReservationException(__('pms.err.day_use_same_day'));
            }
            if (! $allowPast) {
                $this->assertArrivalNotPast((int) $data['property_id'], $arrival);
            }
            // lockForWrite'taki gibi, geceler eklenmeden önce
            empty($data['block_id']) ? RoomLock::types([$data['room_type_id'], $data['charge_room_type_id'] ?? null]) : AvailabilityService::lockRoomTypes((int) $data['property_id']);
            $bands = ChildCategories::normalize($data['child_bands'] ?? []);
            $manual = $data['manual_amount'] ?? null;
            $manualReason = isset($data['manual_reason_code_id']) ? (int) $data['manual_reason_code_id'] : null;
            $source = $data['copy_nights'] ?? ['prices' => [], 'boards' => [], 'meta' => []];   // yalnız shareWithNew
            unset($data['child_bands'], $data['manual_amount'], $data['manual_reason_code_id'], $data['copy_nights']);

            $rateCode = RateCode::query()->findOrFail($data['rate_code_id']);
            $nights = empty($data['is_day_use']) ? max(1, $arrival->diffInDays($departure)) : 0;   // günübirlik: 0 gece (Fidelio)
            if (! array_key_exists('tax_exemption_id', $data)) {   // SORU-13: misafir → firma → acenta profilinin muafiyeti
                $data['tax_exemption_id'] = app(TaxExemptionService::class)
                    ->inherited([$data['profile_id'] ?? null, $data['company_profile_id'] ?? null, $data['agent_profile_id'] ?? null]);
            }
            if (! isset($data['wants_turndown'])) {   // Turndown: verilmediyse misafir profilinden (Suite8)
                $data['wants_turndown'] = (bool) DB::table('pms_profiles')->where('id', $data['profile_id'] ?? 0)->value('wants_turndown');
            }
            $reservation = Reservation::create(array_merge([
                'confirmation_number' => $this->numbers->next((int) $data['property_id'], 'confirmation'),
                'status' => 'confirmed',
                'original_departure_date' => $departure->toDateString(),
                'nights' => $nights,
                'charge_room_type_id' => $data['room_type_id'],
                'currency_code' => $rateCode->currency_code,
                'children' => (int) array_sum($bands),
                ...ChildCategories::columns($bands),
                'sale_date' => Property::query()->find($data['property_id'])->current_business_date,
                'created_by' => $userId, 'updated_by' => $userId,
            ], $data));
            if (! empty($data['promotion_id'])) {   // SORU-19 / 3b: denetim + kullanım sayısı
                app(PromotionService::class)->change($reservation, null, (int) $data['promotion_id'], $userId);
            }

            $this->buildNights($reservation, $bands, (int) ($data['extra_beds'] ?? 0), $manual, $source['prices'], $source['boards'], $source['meta'], $manualReason);
            app(ContractExchangeRate::class)->onCreate($reservation);   // sözleşme kuru: kayıt günü (Suite8 Exchange rates)
            $this->log($reservation, null, $reservation->status, $userId);
            $this->refreshAvailability($reservation, $arrival, $departure);
            app(BookingRules::class)->assertCapacity($reservation->fresh());   // HATA-26: her yol aynı sınır
            app(DepositPolicyService::class)->sync($reservation->fresh(), $userId, created: true);   // SORU-19: depozito politikası talepleri
            $this->warnOverCapacity($reservation->fresh());

            return $reservation->fresh(['nightRows']);
        }, 3);   // HATA-53: oda tipi kilidinde kilitlenme döngüsü olursa (en dış işlemde) yeniden denenir
    }

    /** Geçmiş geliş tarihi: girişi yapılamaz, envanteri tutar. Kural her çağıranda geçerlidir; yalnız `allowPast` ile kapatılır. */
    private function assertArrivalNotPast(int $propertyId, CarbonImmutable $arrival): void
    {
        $bd = Property::query()->findOrFail($propertyId)->current_business_date;
        if ($arrival->toDateString() < $bd->toDateString()) {
            throw new ReservationException(__('pms.err.arrival_past', ['date' => $arrival->format('d.m.Y'), 'bd' => $bd->format('d.m.Y')]));
        }
    }

    /** Tarih değişikliğinin kuralları (kart, elle fiyatlı kart kaydı, Room Rack, blok): bütün yollar aynı denetimden geçer. */
    private function assertDates(Reservation $reservation, CarbonImmutable $from, CarbonImmutable $to, bool $allowPast = false): void
    {
        $inHouse = $reservation->status === 'in_house';
        if ($inHouse && ! $from->isSameDay($reservation->arrival_date)) {
            throw new ReservationException(__('pms.err.inhouse_arrival'));
        }
        if ($to->lte($from) && ! ($reservation->is_day_use && $to->isSameDay($from))) {   // EKSIK-105: günübirlikte çıkış = giriş
            throw new ReservationException(__('pms.err.departure_after'));
        }
        if ($reservation->is_day_use && ! $to->isSameDay($from)) {
            throw new ReservationException(__('pms.err.day_use_same_day'));
        }
        if (! $allowPast && ! $inHouse && ! $from->isSameDay($reservation->arrival_date)) {
            $this->assertArrivalNotPast((int) $reservation->property_id, $from);
        }
        if ($inHouse && ! $allowPast) {   // misafir hâlâ odada: çıkış iş gününden önce olamaz
            $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date;
            if ($to->toDateString() < $bd->toDateString()) {
                throw new ReservationException(__('pms.err.inhouse_departure_past', ['date' => $to->format('d.m.Y'), 'bd' => $bd->format('d.m.Y')]));
            }
        }
    }

    /** Tarih değişikliği: kalan gecelerin elle fiyatı korunur, yeni geceler fiyat kodundan hesaplanır. */
    /**
     * @param  array<string, float>|null  $nightPrices  gece fiyatları (tarih → tutar, elle fiyat olarak): eski PMS eşitlemesi kaynağın gece
     *                                                  tutarını verir, fiyat kodunun RS PMS'te tutarı olmasa da işlem yapılır (HATA-31)
     * @param  bool  $allowPast  iş gününden önceki geliş / çıkış kabul edilir: yalnız eski PMS eşitlemesi (kaynakta olmuş işlemi yansıtır)
     * @param  bool  $shareDates  master / slave paylaşımda değişiklik öbür kayıtlara da uygulanır; gece kapanışının uzatması uygulatmaz
     */
    public function changeDates(Reservation $reservation, string $arrival, string $departure, ?int $userId = null, ?array $nightPrices = null, bool $allowPast = false, bool $shareDates = true): Reservation
    {
        return DB::transaction(function () use ($reservation, $arrival, $departure, $userId, $nightPrices, $allowPast, $shareDates) {
            $this->lockForWrite($reservation);
            $this->assertActive($reservation);
            $this->assertAuditAllows($reservation);
            $oldFrom = $reservation->arrival_date;
            $oldTo = $reservation->departure_date;
            $from = CarbonImmutable::parse($arrival);
            $to = CarbonImmutable::parse($departure);
            $this->assertDates($reservation, $from, $to, $allowPast);

            if ($reservation->status === 'in_house') {   // SORU-19 / 4: kısalınca kalmayacağı gecelerin ön fatura kayıtları geri alınır
                app(AdvanceBillService::class)->release($reservation, $to->toDateString(), $userId);
            }
            $active = $reservation->nightRows()->where('status', '<>', 'cancelled')->get();
            $kept = $active->where('is_overridden', true)->keyBy(fn ($n) => $n->stay_date->toDateString());
            // HATA-92: yalnız bütün konaklama elle / sabit fiyatlıysa (SORU-2: kart elle fiyatı ya da eski PMS eşitlemesi, nedensiz) yeni
            // geceler sabit fiyatla uzar. Gece bazlı fiyat değişikliği (neden kodlu, SORU-19/7) yalnız o geceyi korur; diğer ve yeni geceler
            // fiyat kodundan gelir.
            // HATA-95: sabit fiyat kaynağa göre (kart, eski PMS, sabit fiyat uzatması); neden koduna bakılmaz
            $fixedStay = $active->isNotEmpty() && $kept->count() === $active->count() && $kept->contains(fn ($n) => in_array($n->override_source, self::FIXED_SOURCES, true));
            $oldDates = $active->map(fn ($n) => $n->stay_date->toDateString())->all();
            $boards = $this->nightBoards($reservation);
            $meta = $this->overrideMeta($reservation);
            $replaced = $this->dropNights($reservation, ['expected']);   // HATA-101
            $reservation->update(['arrival_date' => $from->toDateString(), 'departure_date' => $to->toDateString(), 'nights' => $from->diffInDays($to), 'updated_by' => $userId]);
            $bands = $reservation->childBands();
            $overrides = $kept->map(fn ($n) => (float) $n->amount)->all();
            $this->lastFixedExtension = null;
            if ($fixedStay) {   // sabit (elle) fiyatlı rezervasyon: yeni geceler aynı fiyatla (SORU-2, otel kararı)
                $extra = $this->fixedPriceForNewNights($reservation->fresh(), $kept, $from, $to, $oldDates);
                if ($extra) {
                    $overrides += $extra;
                    // yeni geceler son kart / sabit gecenin nedenini taşır
                    $lastReason = $kept->sortKeys()->last(fn ($n) => in_array($n->override_source, self::FIXED_SOURCES, true))?->override_reason_code_id;
                    $meta += array_map(fn () => ['source' => 'fixed', 'reason' => $lastReason], $extra);
                }
            }
            if ($nightPrices) {
                $overrides = $nightPrices + $overrides;
                $meta = array_map(fn () => ['source' => 'legacy', 'reason' => null], $nightPrices) + $meta;
            }
            $this->buildNights($reservation->fresh(), $bands, (int) $reservation->extra_beds, null, $overrides, $boards, $meta, replaced: $replaced);
            if (isset($extra) && $extra !== []) {
                $this->lastFixedExtension = ['nights' => count($extra), 'total' => round((float) $reservation->fresh()->total_room_amount, 2)];
            }

            $this->assertRoomFreeOn($reservation->fresh(), $oldDates);   // HATA-114
            $this->recountStay($reservation->fresh(), $oldDates);
            $this->followShareRate($reservation->fresh(), $oldDates);
            $this->warnShareCapacity($reservation->fresh(), oldDates: $oldDates);   // QA bo: yeni kesişen geceler
            $this->refreshAvailability($reservation, $from->min($oldFrom), $to->max($oldTo));
            // Yalnız yeni eklenen geceler denetlenir (kısaltma ya da zaten dolu olan eski geceler engellenmez)
            $rules = app(BookingRules::class);
            $rules->assertCapacity($reservation->fresh(), $from, CarbonImmutable::parse($oldFrom));
            $rules->assertCapacity($reservation->fresh(), CarbonImmutable::parse($oldTo), $to);
            // HATA-141, Varsayılan (Suite8): her tarih değişikliğinde (Room Rack sürükle / uzat, kart, blok, API) fiyat kodu kuralları ve günlük
            // kısıtlamalar (kapalı, CTA / CTD, en az / en çok gece) uygulanır; yalnız reservations.rate_override yetkilisi onayla geçer
            if (! $from->isSameDay($oldFrom) || ! $to->isSameDay($oldTo)) {
                $rules->assertRate($reservation->fresh(), Property::query()->find($reservation->property_id)->current_business_date->toImmutable());
            }
            app(DepositPolicyService::class)->sync($reservation->fresh(), $userId);
            if ($shareDates) {
                $this->followMasterDates($reservation->fresh(), $oldFrom, $oldTo, $userId);
            }

            return $reservation->fresh(['nightRows']);
        });
    }

    /**
     * Rezervasyon kartından düzenleme. Tarih değişirse geceler yeniden kurulur (elle fiyat korunur); oda tipi, fiyat kodu, kişi sayısı ya da
     * elle fiyat değişirse gelmemiş geceler yeniden fiyatlanır; oda değişirse oda atama kuralları (çakışma, arıza) uygulanır.
     *
     * @param  array<string,mixed>  $data  rezervasyon alanları + isteğe bağlı child_bands [1=>n,…], manual_amount, room_id
     */
    public function update(Reservation $reservation, array $data, ?int $userId = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $data, $userId) {
            $this->lockForWrite($reservation, [$data['room_id'] ?? null], [$data['room_type_id'] ?? null, $data['charge_room_type_id'] ?? null]);
            $this->assertActive($reservation);
            if (isset($data['adults']) && (int) $data['adults'] === 0 && (int) $reservation->adults !== 0) {
                $this->assertZeroAdultsAllowed($reservation);
            }
            $zeroSharer = $this->zeroSharer($reservation);
            [$oldRoomType, $oldBlock, $oldResType] = [(int) $reservation->room_type_id, (int) $reservation->block_id, (int) $reservation->reservation_type_id];
            $people = fn (Reservation $x) => [(int) $x->room_type_id, (int) $x->adults, (int) $x->children];   // SORU-36
            $peopleBefore = $people($reservation);
            $sharePeople = fn (Reservation $x) => [(int) $x->adults, $x->childBands(), (int) $x->extra_beds];
            $sharePeopleBefore = $sharePeople($reservation);
            $bands = isset($data['child_bands']) ? ChildCategories::normalize($data['child_bands']) : $reservation->childBands();
            $bandsChanged = $bands !== $reservation->childBands();   // toplam aynı kalsa da kategori dağılımı fiyatı değiştirir
            $manual = array_key_exists('manual_amount', $data) ? $data['manual_amount'] : null;
            $manualReason = isset($data['manual_reason_code_id']) ? (int) $data['manual_reason_code_id'] : null;
            unset($data['manual_reason_code_id']);
            $roomId = array_key_exists('room_id', $data) ? ($data['room_id'] ? (int) $data['room_id'] : null) : $reservation->room_id;
            [$arrival, $departure] = [$data['arrival_date'] ?? null, $data['departure_date'] ?? null];
            $moveReason = isset($data['room_move_reason_id']) ? (int) $data['room_move_reason_id'] : null;
            unset($data['child_bands'], $data['manual_amount'], $data['room_id'], $data['arrival_date'], $data['departure_date'], $data['room_move_reason_id']);

            $pricing = ['room_type_id', 'rate_code_id', 'adults', 'promotion_id'];
            $oldPromotion = $reservation->promotion_id ? (int) $reservation->promotion_id : null;
            $repricing = $manual !== null || collect($pricing)->contains(fn ($f) => array_key_exists($f, $data) && (string) $data[$f] !== (string) $reservation->{$f})
                || $bandsChanged;
            if ($repricing) {
                $this->assertAuditAllows($reservation);
            }

            $rateChanged = array_key_exists('rate_code_id', $data) && (string) $data['rate_code_id'] !== (string) $reservation->rate_code_id;
            if (isset($data['rate_code_id'])) {
                $data['currency_code'] = RateCode::query()->whereKey($data['rate_code_id'])->value('currency_code') ?? $reservation->currency_code;
            }
            // HATA-140: fiyat oda tipi yalnız oda tipi kartta değişince onu izler; taşımada korunan fiyat oda tipi (upgrade) sonraki kayıtta bozulmaz
            if (isset($data['room_type_id']) && (int) $data['room_type_id'] !== $oldRoomType && $reservation->status !== 'in_house') {
                $data['charge_room_type_id'] = $data['room_type_id'];
            }
            // HATA-136 (Suite8): paylaşımlı odada oda tipi bütün paylaşımcılarda aynı kalır (oda / atama aşağıda grupça değişir).
            $typeSharers = isset($data['room_type_id']) && (int) $data['room_type_id'] !== $oldRoomType && ! SyncContext::syncing() ? $this->roomSharers($reservation) : collect();
            foreach ($typeSharers as $m) {
                $this->assertSharerNotLocked($m);
                // HATA-140: fiyat oda tipi ana rezervasyondaki kuralla (içeride değilse oda tipini izler) değişir; paylaşımcılarda farklı kalmaz
                $follow = $reservation->status !== 'in_house' && $m->status !== 'in_house';
                $m->update(array_merge(['room_type_id' => (int) $data['room_type_id'], 'updated_by' => $userId],
                    $follow ? ['charge_room_type_id' => (int) $data['room_type_id']] : []));
                $m->nightRows()->where('status', 'expected')->update(['room_type_id' => (int) $data['room_type_id']]);
                if ($follow) {
                    $this->repriceExpected($m->fresh());
                }
            }
            // SORU-13: muafiyeti olmayan rezervasyona yeni bağlanan misafir / firma / acentanın muafiyeti geçer (alan elle verilmediyse)
            $profiles = ['profile_id', 'company_profile_id', 'agent_profile_id'];
            if (! array_key_exists('tax_exemption_id', $data) && ! $reservation->tax_exemption_id
                && collect($profiles)->contains(fn ($f) => array_key_exists($f, $data) && (int) $data[$f] !== (int) $reservation->{$f})) {
                $inherited = app(TaxExemptionService::class)
                    ->inherited(array_map(fn ($f) => array_key_exists($f, $data) ? $data[$f] : $reservation->{$f}, $profiles));
                if ($inherited) {
                    $data['tax_exemption_id'] = $inherited;
                }
            }
            $marketChanged = array_key_exists('market_segment_id', $data) && (int) $data['market_segment_id'] !== (int) $reservation->market_segment_id;
            $reservation->update(array_merge($data, $bandsChanged ? ['children' => array_sum($bands)] + ChildCategories::columns($bands) : [], ['updated_by' => $userId]));
            if ($marketChanged) {   // gelir ve istatistik gecenin segmentinden okunur: gelmemiş geceler başlığı izler, yazılmışlar değişmez
                $reservation->nightRows()->where('status', 'expected')->update(['market_segment_id' => $data['market_segment_id']]);
            }
            if (array_key_exists('promotion_id', $data)) {   // SORU-19 / 3b
                app(PromotionService::class)->change($reservation, $oldPromotion, $data['promotion_id'] ? (int) $data['promotion_id'] : null, $userId);
            }

            [$oldFrom, $oldTo] = [$reservation->arrival_date, $reservation->departure_date];
            $from = CarbonImmutable::parse($arrival ?? $oldFrom);
            $to = CarbonImmutable::parse($departure ?? $oldTo);
            if (! $from->isSameDay($oldFrom) || ! $to->isSameDay($oldTo)) {
                if ($manual === null) {
                    $reservation = $this->changeDates($reservation->fresh(), $from->toDateString(), $to->toDateString(), $userId);
                } else {
                    // Elle fiyat verildi: tarihler değişir, bütün gelmemiş geceler aşağıda bu fiyatla yeniden kurulur.
                    $this->assertDates($reservation, $from, $to);
                    $manualOldDates = $reservation->activeNights()->pluck('stay_date')->map(fn ($d) => $d->toDateString())->all();
                    if ($reservation->status === 'in_house') {   // changeDates ile aynı: kalmayacağı gecelerin ön fatura kayıtları geri alınır
                        app(AdvanceBillService::class)->release($reservation, $to->toDateString(), $userId);
                    }
                    $reservation->update(['arrival_date' => $from->toDateString(), 'departure_date' => $to->toDateString(), 'nights' => $from->diffInDays($to)]);
                    $end = $reservation->is_day_use ? $to->addDay() : $to;   // günübirlik: tek gece giriş günü
                    $this->discardNights($reservation, $this->dropNights($reservation, ['expected'],
                        fn ($q) => $q->where('stay_date', '<', $from->toDateString())->orWhere('stay_date', '>=', $end->toDateString())));
                }
            }
            if ($repricing) {
                // nights:all — elle fiyatlar tarih bazında korunur (yeniden canlanan gece de)
                $kept = $manual === null ? $reservation->nightRows()->where('is_overridden', true)->get()
                    ->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => (float) $n->amount])->all() : [];
                // Pansiyon gecenin özelliğidir (Suite8 Multiboard): yalnız fiyat kodu değişince fiyat kodunun pansiyonuna döner
                $boards = $rateChanged ? [] : $this->nightBoards($reservation);
                $meta = $manual === null ? $this->overrideMeta($reservation) : [];
                $replaced = $this->dropNights($reservation, ['expected']);   // HATA-101
                $this->buildNights($reservation->fresh(), $bands, (int) $reservation->extra_beds, $manual !== null ? (float) $manual : null, $kept, $boards, $meta, $manualReason, $replaced);
            }

            $reservation = $reservation->fresh();
            // SORU-50: fiyat toplam kişiye göreyse kişi sayısı değişince diğer paylaşanların payı da yenilenir (yazılmış / elle fiyatlı gece hariç)
            if ($repricing && $reservation->share_group_id && $reservation->share_rate_mode && $reservation->share_rate_together && $sharePeople($reservation) !== $sharePeopleBefore) {
                $members = Reservation::query()->where('share_group_id', $reservation->share_group_id)->orderBy('id')->get();
                $this->repriceShared($members->where('id', '<>', $reservation->id), $this->sharedDates($members), false);
            }
            if ($repricing && ($zeroSharer || $this->zeroSharer($reservation))) {   // 0 yetişkinli paylaşanın payı bu kaydın fiyatından gelir
                $this->repriceZeroShare($reservation);
            }
            if (isset($manualOldDates)) {   // elle fiyatlı tarih değişikliği: denetimler yeni geceler kurulduktan sonra (changeDates ile aynı)
                if ($roomId === $reservation->room_id) {
                    $this->assertRoomFreeOn($reservation, $manualOldDates);   // HATA-114
                }
                $this->recountStay($reservation, $manualOldDates);
                $this->followShareRate($reservation, $manualOldDates);
                $this->warnShareCapacity($reservation, oldDates: $manualOldDates);
                $this->followMasterDates($reservation, $oldFrom, $oldTo, $userId);
                $this->refreshAvailability($reservation, $from->min($oldFrom), $to->max($oldTo));
                $rules = app(BookingRules::class);
                $rules->assertCapacity($reservation, $from, CarbonImmutable::parse($oldFrom));
                $rules->assertCapacity($reservation, CarbonImmutable::parse($oldTo), $to);
                $rules->assertRate($reservation, Property::query()->find($reservation->property_id)->current_business_date->toImmutable());   // HATA-141
            }
            if ($roomId !== $reservation->room_id) {
                if ($roomId) {
                    $reservation = $this->assignRoom($reservation, Room::query()->findOrFail($roomId), $userId, $moveReason);
                } elseif ($reservation->status !== 'in_house') {
                    $this->assertRoomNotLocked($reservation, null);
                    // HATA-136 (Suite8): paylaşımlı odanın ataması bütün paylaşımcılardan kalkar; içerideki ya da "Oda değiştirilmez" paylaşımcı varsa kalkmaz
                    $sharers = SyncContext::syncing() ? collect() : $this->roomSharers($reservation);
                    foreach ($sharers as $m) {
                        if ($m->status === 'in_house') {
                            throw new ReservationException(__('pms.res.err_share_inhouse', ['no' => $m->confirmation_number ?: '#'.$m->id]));
                        }
                        $this->assertSharerNotLocked($m);
                    }
                    foreach ($sharers->push($reservation) as $m) {
                        $m->update(['room_id' => null]);
                        $m->nightRows()->update(['room_id' => null /* nights:all — oda bütün satırlardan kalkar */]);
                    }
                } else {
                    throw new ReservationException(__('pms.err.inhouse_room'));
                }
            }
            $this->refreshAvailability($reservation, $from->min($oldFrom), $to->max($oldTo), $oldRoomType, $oldBlock);   // eski tipin bırakılan geceleri de
            foreach ($typeSharers as $m) {
                $this->refreshAvailability($m->fresh(), $m->arrival_date, $m->departure_date, $oldRoomType);
            }
            // Oda tipi ya da rezervasyon tipi (ör. opsiyon → garantili, müsaitlikten düşmeye başlar) değişince bütün konaklama denetlenir
            if ($oldRoomType !== (int) $reservation->room_type_id || $oldResType !== (int) $reservation->reservation_type_id) {
                app(BookingRules::class)->assertCapacity($reservation->fresh());
            }
            app(DepositPolicyService::class)->sync($reservation->fresh(), $userId);   // fiyat kodu / tarih / fiyat değişince
            if ($people($reservation->fresh()) !== $peopleBefore) {
                $this->warnOverCapacity($reservation->fresh());
            }

            return $reservation->fresh(['nightRows']);
        });
    }

    /**
     * Suite8 Reservation 2 → "Ask if new rate code has different currency" (Setup.txt 17334–17344): ayar açıkken fiyat kodu başka dövizli koda
     * değişirse onay sorulur. "Hayır" yeni kodu uygulamaz ("Answer No aborts rate change operation" gibi): RS PMS'te rezervasyonun dövizi hep
     * fiyat kodunun dövizidir.
     */
    public function assertCurrencyChange(Reservation $reservation, int $rateCodeId, bool $confirmed): void
    {
        if (! $confirmed && ($question = $this->currencyQuestion($reservation, $rateCodeId)) !== null) {
            throw new CurrencyChangeException($question);
        }
    }

    /** Sorulacak onay; ayar kapalıysa, kod değişmiyorsa ya da döviz aynıysa null. */
    public function currencyQuestion(Reservation $reservation, int $rateCodeId): ?string
    {
        if ($rateCodeId === (int) $reservation->rate_code_id || ! ReservationOptions::get((int) $reservation->property_id)['ask_currency_change']) {
            return null;
        }
        $to = RateCode::query()->whereKey($rateCodeId)->value('currency_code');

        return $to && $reservation->currency_code && $to !== $reservation->currency_code
            ? __('pms.card.currency_question', ['from' => $reservation->currency_code, 'to' => $to]) : null;
    }

    /**
     * "Bloğa bağla"da kullanıcının seçtiği blok fiyatı: rezervasyon bloğun fiyat koduna geçer, gelmemiş geceler blok gece fiyatıyla (yoksa fiyat
     * koduyla) yeniden fiyatlanır; elle fiyatlı gece korunur. Kod zaten aynıysa yalnız geceler yenilenir (blok gece fiyatı farklı olabilir).
     */
    public function useBlockRate(Reservation $reservation, int $rateCodeId, ?int $userId = null): Reservation
    {
        if ((int) $reservation->rate_code_id !== $rateCodeId) {
            return $this->update($reservation, ['rate_code_id' => $rateCodeId], $userId);
        }

        return DB::transaction(function () use ($reservation, $userId) {
            $this->lockForWrite($reservation);
            $this->assertAuditAllows($reservation);
            $this->repriceExpected($reservation);
            $this->repriceZeroShare($reservation->fresh());
            app(DepositPolicyService::class)->sync($reservation->fresh(), $userId);

            return $reservation->fresh(['nightRows']);
        });
    }

    public function cancel(Reservation $reservation, int $reasonCodeId, ?int $userId = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $reasonCodeId, $userId) {
            $this->lockForWrite($reservation);
            if (! in_array($reservation->status, ['inquiry', 'tentative', 'confirmed', 'waitlist'], true)) {
                throw new ReservationException(__('pms.err.cancel_status'));
            }
            $from = $reservation->status;
            $oldDates = $this->nightDates($reservation);
            $reservation->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason_code_id' => $reasonCodeId,
                'cancellation_number' => $this->numbers->next($reservation->property_id, 'cancellation'), 'room_id' => null,
            ]);
            $reservation->nightRows()->where('status', 'expected')->update(['status' => 'cancelled', 'room_id' => null]);
            $this->log($reservation, $from, 'cancelled', $userId, $reasonCodeId);
            $this->followShareRate($reservation, $oldDates);
            app(DepositPolicyService::class)->cancelPending($reservation);
            $this->refreshAvailability($reservation, $reservation->arrival_date, $reservation->departure_date);

            return $reservation->fresh();
        });
    }

    /**
     * HATA-123 (Suite8 Waitlist): bekleme listesindeki rezervasyon müsaitlik varsa kesinleşir. Bekleme listesi envanter düşmez ve kapasite
     * denetimine girmez; kesinleştirmede gelişten çıkışa her gece için müsaitlik (ve overbooking sınırı) denetlenir — yer yoksa ileti,
     * reservations.overbooking yetkisiyle "yine de". Geliş tarihi geçmişse kesinleştirilemez (gece kapanışı ayrı ele alır).
     */
    public function confirmWaitlist(Reservation $reservation, ?int $userId = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $userId) {
            $this->lockForWrite($reservation);   // paylaşım grubu da kilitlenir (SORU-49)
            if ($reservation->status !== 'waitlist') {
                throw new ReservationException(__('pms.res.err_waitlist_status'));
            }
            $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
            if ($reservation->arrival_date->toDateString() < $bd) {
                throw new ReservationException(__('pms.res.err_waitlist_past'));
            }
            $reservation->update(['status' => 'confirmed', 'updated_by' => $userId]);
            $this->refreshAvailability($reservation, $reservation->arrival_date, $reservation->departure_date);
            app(BookingRules::class)->assertCapacity($reservation->fresh());
            $this->log($reservation, 'waitlist', 'confirmed', $userId);
            $this->followShareRate($reservation, []);
            $this->warnShareCapacity($reservation->fresh());

            return $reservation->fresh();
        });
    }

    /**
     * Reinstate (Fidelio): iptal edilmiş ya da no-show rezervasyonu geri alır. Geliş tarihi geçmişse bugüne çekilir (çıkış bugünden sonra olmalı);
     * geceler yeniden kurulur (elle fiyatlar korunur), önceki durumuna (kesin / opsiyon) döner, oda atanmamış olarak kalır.
     */
    public function reinstate(Reservation $reservation, ?int $userId = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $userId) {
            $this->lockForWrite($reservation);
            if (! in_array($reservation->status, ['cancelled', 'no_show'], true)) {
                throw new ReservationException(__('pms.res.err_reinstate_status'));
            }
            $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toImmutable();
            $arrival = $reservation->arrival_date->toImmutable()->max($bd);
            // HATA-119: günübirlikte çıkış = giriş; giriş günü geçmemişse geri alınabilir
            $departure = $reservation->departure_date->toImmutable();
            if ($reservation->is_day_use ? ! $departure->isSameDay($arrival) : $departure->lte($arrival)) {
                throw new ReservationException(__('pms.res.err_reinstate_dates'));
            }
            $previous = DB::table('pms_reservation_status_logs')->where('reservation_id', $reservation->id)->whereNotIn('to_status', ['cancelled', 'no_show'])
                ->orderByDesc('id')->value('to_status');
            $status = in_array($previous, ['tentative', 'waitlist', 'inquiry'], true) ? $previous : 'confirmed';
            $from = $reservation->status;
            $cancellationNo = $reservation->cancellation_number;   // low d: numara temizlenir, durum geçmişinde kalır
            // nights:all — iptalden geri alınan rezervasyonun bütün geceleri iptaldir
            $kept = $reservation->nightRows()->where('is_overridden', true)->get()->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => (float) $n->amount])->all();
            $boards = $this->nightBoards($reservation, true);
            $meta = $this->overrideMeta($reservation);
            $replaced = $this->dropNights($reservation, ['cancelled', 'expected']);   // HATA-101
            $reservation->update(['status' => $status, 'cancelled_at' => null, 'cancelled_by' => null, 'cancel_reason_code_id' => null, 'no_show_at' => null, 'no_show_fee_method' => null, 'cancellation_number' => null,
                'arrival_date' => $arrival->toDateString(), 'nights' => $arrival->diffInDays($reservation->departure_date), 'updated_by' => $userId]);
            $bands = $reservation->childBands();
            $this->buildNights($reservation->fresh(), $bands, (int) $reservation->extra_beds, null, $kept, $boards, $meta, replaced: $replaced);
            $this->log($reservation, $from, $status, $userId, null, $cancellationNo);
            $this->followShareRate($reservation->fresh(), []);
            $this->warnShareCapacity($reservation->fresh());
            $this->recountStay($reservation->fresh(), []);   // 2.1: dönen bütün geceler eklenen sayılır; kota yetmezse uyarır, kaydeder
            $this->refreshAvailability($reservation, $arrival, $reservation->departure_date);
            app(BookingRules::class)->assertCapacity($reservation->fresh());
            app(DepositPolicyService::class)->sync($reservation->fresh(), $userId);

            return $reservation->fresh(['nightRows']);
        });
    }

    /** Giriş geri alınamıyorsa nedeni (pencere ve işlem aynı denetimi kullanır). */
    public function undoCheckInBlocker(Reservation $reservation): ?string
    {
        $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
        if ($reservation->status !== 'in_house' || substr((string) $reservation->check_in_business_date, 0, 10) !== $bd) {
            return __('pms.res.err_undo_day');
        }
        // Depozito defteri kayıtları ve girişteki depozito aktarımı (ve ters kayıtları) girişi geri almayı engellemez
        $folioIds = $reservation->folios()->pluck('id');
        $transfers = DB::table('pms_postings')->whereIn('folio_id', $folioIds)->where('kind', 'deposit_transfer')->pluck('id');
        // Erken geliş ücreti girişin kaydıdır: kendisi ve tersi engellemez, geri almada çevrilir (EarlyLateFeeService::undoable)
        $fees = app(EarlyLateFeeService::class)->undoable($reservation)->pluck('id');
        $transfers = $transfers->merge($fees);

        return DB::table('pms_postings')->whereIn('folio_id', $folioIds)->where('ledger', '!=', 'deposit')->where('kind', '!=', 'deposit_transfer')->whereNotIn('id', $fees)
            ->where(fn ($q) => $q->whereNull('reversal_of_id')->orWhereNotIn('reversal_of_id', $transfers))->exists() ? __('pms.res.err_undo_postings') : null;
    }

    /**
     * Undo Check-in (Fidelio): yanlış girişi geri alır — yalnız giriş günü içinde ve folyolarda kayıt yoksa. Rezervasyon girişten önceki
     * durumuna (kesin / opsiyon) döner, oda boşalır. Odanın kat durumu $roomStatus olur (Suite8 "Select room status"); verilmezse girişten önceki
     * durum, girişten sonra değiştirildiyse bugünkü (UndoRoomStatus). Odada başka içeride misafir varsa ve eski PMS eşitlemesinde değişmez.
     */
    public function undoCheckIn(Reservation $reservation, ?int $userId = null, ?string $roomStatus = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $userId, $roomStatus) {
            $this->lockForWrite($reservation);
            if ($blocker = $this->undoCheckInBlocker($reservation)) {
                throw new ReservationException($blocker);
            }
            NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id);   // FD-3
            $roomChoice = SyncContext::syncing() ? null : UndoRoomStatus::choices($reservation);
            if ($roomChoice && $roomStatus !== null && ! isset($roomChoice['options'][$roomStatus])) {
                throw new ReservationException(__('pms.res.err_undo_room_status'));
            }
            app(EarlyLateFeeService::class)->reverseOnUndoCheckIn($reservation, $userId);
            app(DepositService::class)->reverseGuestLedgerTransfer($reservation, $userId);
            // Girişten önceki durum geçmişten okunur (eski giriş kayıtlarında from_status hep "confirmed" yazılmıştı; to_status doğru)
            $previous = DB::table('pms_reservation_status_logs')->where('reservation_id', $reservation->id)->whereIn('to_status', ['confirmed', 'tentative'])
                ->orderByDesc('id')->value('to_status') ?? 'confirmed';
            $reservation->update(['status' => $previous, 'checked_in_at' => null, 'checked_in_by' => null, 'check_in_business_date' => null, 'updated_by' => $userId]);
            ReservationGuestService::stamp($reservation->id, 'undo_check_in');
            if ($reservation->room_id) {
                $other = $this->otherInRoom($reservation);
                Room::query()->whereKey($reservation->room_id)->where('current_reservation_id', $reservation->id)
                    ->update($other ? ['current_reservation_id' => $other->id] : ['fo_status' => 'vacant', 'current_reservation_id' => null]);
            }
            $target = $roomChoice ? $roomStatus ?? $roomChoice['default'] : null;
            if ($target !== null && $target !== $roomChoice['current']) {
                app(HousekeepingService::class)->setStatus((int) $reservation->property_id, [(int) $reservation->room_id], $roomChoice['options'][$target], $userId, true, UndoRoomStatus::SOURCE_UNDO);
                Audit::record('reservation', $reservation->id, 'undo_check_in_room_status', ['hk_status' => $roomChoice['current']],
                    ['room' => $roomChoice['room'], 'hk_status' => $target], null, $reservation->property_id);
            }
            $this->log($reservation, 'in_house', $previous, $userId);
            if ($previous !== 'confirmed') {   // opsiyon kesin satıştan düşer
                $this->refreshAvailability($reservation, $reservation->arrival_date, $reservation->departure_date);
            }

            return $reservation->fresh();
        });
    }

    /**
     * @param  list<int>  $vacating  aynı işlemde odasından çıkan rezervasyonlar (eşitlemede oda takası A ↔ B): çakışma sayılmaz
     */
    /** Suite8 "Do not move" (`is_room_locked`): atanmış oda değiştirilemez ve kaldırılamaz; önce kartta işaret kaldırılır. Aktarım etkilemez. */
    private function assertRoomNotLocked(Reservation $reservation, ?int $roomId): void
    {
        if ($reservation->is_room_locked && $reservation->room_id && (int) $reservation->room_id !== (int) $roomId && ! SyncContext::syncing()) {
            throw new ReservationException(__('pms.res.err_room_locked', ['room' => $reservation->room?->number ?? '']));
        }
    }

    /**
     * Odaya atama / oda değişikliği. HATA-136 (Suite8): paylaşımlı odada (share) oda değişikliği bütün paylaşım grubuna uygulanır — aynı
     * odadaki (ya da hep birlikte odasız) açık paylaşımcılar da yeni odaya geçer; herhangi birinde "Oda değiştirilmez" varsa taşıma reddedilir.
     * Eski PMS eşitlemesi her rezervasyonu ayrı gönderir; orada grup uygulanmaz.
     */
    public function assignRoom(Reservation $reservation, Room $room, ?int $userId = null, ?int $moveReasonId = null, array $vacating = [], bool $changeType = false): Reservation
    {
        return DB::transaction(function () use ($reservation, $room, $userId, $moveReasonId, $vacating, $changeType) {
            $this->lockForWrite($reservation, [$room->id]);   // çakışma / arıza denetimi ile yazma arasına başka atama ya da OOO giremez
            $room->refresh();
            $group = SyncContext::syncing() ? collect() : $this->roomSharers($reservation);
            $oldRoom = (int) $reservation->room_id;
            $sharers = $group->filter(fn (Reservation $m) => (int) $m->room_id !== (int) $room->id);
            // HATA-140, Varsayılan (Suite8): başka tipteki odaya taşımada oda tipinin değişmesi sorulur; onaylanınca rezervasyonun ve bütün
            // paylaşımcıların oda tipi odanın tipi olur. Fiyat oda tipi (charge) ve fiyat aynı kalır (fiyatsız upgrade / downgrade).
            // Soru oda denetimlerinden (Oda değiştirilmez, dolu, arızalı) sonra sorulur; atama işlem içinde geri alınır.
            $typeChange = ! SyncContext::syncing() && (int) $room->room_type_id !== (int) $reservation->room_type_id;
            foreach ($sharers as $m) {
                $this->assertSharerNotLocked($m);
            }
            // Suite8 Mandatory room move reason for checked in guests: neden bütün paylaşımcılara yazılır (TT 18531, 21096)
            if (! $moveReasonId && ! SyncContext::syncing() && ReservationOptions::get((int) $reservation->property_id)['room_move_reason_mandatory']
                && collect([$reservation])->concat($sharers)->contains(fn (Reservation $m) => $m->status === 'in_house' && $m->room_id && (int) $m->room_id !== (int) $room->id)) {
                throw new RoomMoveReasonRequired(__('pms.moves.reason_required'));
            }
            $result = $this->assignSingle($reservation, $room, $userId, $moveReasonId, $vacating);
            foreach ($sharers as $m) {
                $this->assignSingle($m->fresh(), $room, $userId, $moveReasonId, $vacating);
            }
            if ($typeChange && ! $changeType) {
                throw new RoomTypeChangeRequired(__('pms.res.err_room_type_change', ['room' => $room->number,
                    'type' => DB::table('pms_room_types')->where('id', $room->room_type_id)->value('code'),
                    'current' => DB::table('pms_room_types')->where('id', $reservation->room_type_id)->value('code')]));
            }
            if ($typeChange) {
                foreach ($group->push($result) as $m) {
                    $this->keepRateChangeType($m->fresh(), (int) $room->room_type_id, $room->number, $userId);
                }
                $this->warnOverCapacity($result->fresh());
            } elseif ($oldRoom !== (int) $room->id) {
                $this->warnShareCapacity($result->fresh());
            }

            return $result->fresh();
        });
    }

    /** Suite8 Assign room if room type has only one room: tipin tek etkin odası (ayar kapalıysa ya da tipte başka oda varsa null). */
    public function onlyRoom(int $propertyId, int $roomTypeId): ?Room
    {
        if (! ReservationOptions::get($propertyId)['assign_only_room']) {
            return null;
        }
        $rooms = Room::query()->where('property_id', $propertyId)->where('room_type_id', $roomTypeId)->where('is_active', true)->limit(2)->get();

        return $rooms->count() === 1 ? $rooms->first() : null;
    }

    /** HATA-140: oda tipi değişir, fiyat oda tipi (charge), fiyat ve fiyat kodu kalır; gelmemiş gecelerin oda tipi de değişir. */
    private function keepRateChangeType(Reservation $reservation, int $typeId, string $roomNumber, ?int $userId): void
    {
        $old = (int) $reservation->room_type_id;
        if ($old === $typeId) {
            return;
        }
        $reservation->update(['room_type_id' => $typeId, 'updated_by' => $userId]);
        $reservation->nightRows()->where('status', 'expected')->update(['room_type_id' => $typeId]);
        Audit::record('reservation', (int) $reservation->id, 'room_type_changed', ['room_type_id' => $old], ['room_type_id' => $typeId,
            'charge_room_type_id' => (int) $reservation->charge_room_type_id, 'room' => $roomNumber], null, (int) $reservation->property_id);
        $this->refreshAvailability($reservation->fresh(), $reservation->arrival_date, $reservation->departure_date, $old);
    }

    /**
     * HATA-136: rezervasyonla aynı odayı paylaşan (odası yoksa onunla birlikte odasız) açık paylaşımcılar.
     *
     * @return Collection<int, Reservation>
     */
    private function roomSharers(Reservation $reservation): Collection
    {
        if (! $reservation->share_group_id) {
            return collect();
        }

        return Reservation::query()->where('share_group_id', $reservation->share_group_id)->where('id', '<>', $reservation->id)
            ->whereIn('status', ['confirmed', 'tentative', 'in_house'])
            ->when($reservation->room_id, fn ($q) => $q->where('room_id', $reservation->room_id), fn ($q) => $q->whereNull('room_id'))
            ->orderBy('id')->get();
    }

    /** HATA-136 (Suite8): paylaşımcılardan birinde "Oda değiştirilmez" varsa paylaşımlı oda değişmez / kaldırılamaz. */
    private function assertSharerNotLocked(Reservation $sharer): void
    {
        if ($sharer->is_room_locked && $sharer->room_id && ! SyncContext::syncing()) {
            throw new ReservationException(__('pms.res.err_share_room_locked', ['no' => $sharer->confirmation_number ?: '#'.$sharer->id, 'room' => $sharer->room?->number ?? '']));
        }
    }

    private function assignSingle(Reservation $reservation, Room $room, ?int $userId, ?int $moveReasonId, array $vacating): Reservation
    {
        return DB::transaction(function () use ($reservation, $room, $userId, $moveReasonId, $vacating) {
            $this->assertActive($reservation);
            if ($reservation->status === 'waitlist' && ! SyncContext::syncing()) {   // HATA-123: bekleme listesine oda verilmez
                throw new ReservationException(__('pms.res.err_waitlist_room'));
            }
            if ((int) $room->property_id !== (int) $reservation->property_id || ! $room->is_active || $room->is_pseudo) {
                throw new ReservationException(__('pms.err.room_not_assignable', ['room' => $room->number]));
            }
            $this->assertRoomNotLocked($reservation, $room->id);
            $from = $reservation->status === 'in_house'
                ? Property::query()->find($reservation->property_id)->current_business_date->toDateString()
                : $reservation->arrival_date->toDateString();
            $to = $reservation->departure_date->toDateString();

            // Suite8: içerideki misafir, başka (paylaşım dışı) içerideki misafirin odasına taşınamaz — "Oda dolu" (HATA-46)
            if ($reservation->status === 'in_house') {
                $occupant = Reservation::query()->where('room_id', $room->id)->where('status', 'in_house')->where('id', '<>', $reservation->id)
                    ->when($vacating, fn ($q) => $q->whereNotIn('id', $vacating))
                    ->when($reservation->share_group_id, fn ($q) => $q->where(fn ($w) => $w->whereNull('share_group_id')->orWhere('share_group_id', '<>', $reservation->share_group_id)))
                    ->first(['id', 'confirmation_number']);
                if ($occupant) {
                    throw new ReservationException(__('pms.err.room_occupied_by', ['res' => $occupant->confirmation_number ?: '#'.$occupant->id]));
                }
            }

            // HATA-117: günübirlikte tek gece giriş günüdür (çıkış = giriş); denetim iki yönde de aynı
            $dayUse = (bool) $reservation->is_day_use;
            // Günübirlik ve çıkışı bugün olan misafir de bugün odayı kullanır: arıza denetimi en az bir gün (eşitlemede eski PMS ana kaynak)
            $outageTo = SyncContext::syncing() ? $to : max($to, CarbonImmutable::parse($from)->addDay()->toDateString());
            $clashes = ReservationNight::query()->active()->where('room_id', $room->id)->where('reservation_id', '<>', $reservation->id)
                ->when($vacating, fn ($q) => $q->whereNotIn('reservation_id', $vacating))
                ->whereBetween('stay_date', [$from, $dayUse ? $from : CarbonImmutable::parse($to)->subDay()->toDateString()])
                ->whereHas('reservation', fn ($q) => $q->whereIn('status', ['confirmed', 'in_house', 'tentative'])
                    ->when($reservation->share_group_id, fn ($w) => $w->where(fn ($x) => $x->whereNull('share_group_id')->orWhere('share_group_id', '<>', $reservation->share_group_id))))
                ->with('reservation:id,is_day_use,arrival_date,confirmation_number,status')->get(['id', 'reservation_id', 'stay_date']);   // paylaşımlı odada (share) aynı gruptakiler çakışma sayılmaz
            // Varsayılan (Suite8): günübirlik misafirin günü odaya geceleyecek misafir gelebilir (ayar day_use_same_day_arrival); uyarıyla kabul
            $sameDay = ReservationOptions::get($reservation->property_id)['day_use_same_day_arrival'] ? $clashes->filter(fn ($n) => $dayUse
                // HATA-125: geceleyecek misafir zaten içerideyse oda dolu — günübirlik verilemez
                ? ! $n->reservation->is_day_use && $n->reservation->status !== 'in_house' && $n->reservation->arrival_date->toDateString() === $n->stay_date->toDateString()
                : $n->reservation->is_day_use && $n->stay_date->toDateString() === $reservation->arrival_date->toDateString()) : collect();
            if ($clashes->count() > $sameDay->count()) {
                throw new ReservationException(__('pms.err.room_taken', ['room' => $room->number]));
            }
            foreach ($sameDay as $n) {
                $this->warnings[] = __('pms.err.day_use_shared_room', ['room' => $room->number, 'date' => $n->stay_date->format('d.m.Y'), 'res' => $n->reservation->confirmation_number]);
            }
            $outage = DB::table('pms_room_outages')->where('room_id', $room->id)->where('type', 'ooo')->whereNull('released_at')
                ->where('date_from', '<', $outageTo)->where('date_to', '>', $from)->exists();
            if ($outage) {
                throw new ReservationException(__('pms.err.room_ooo', ['room' => $room->number]));
            }

            $previous = $reservation->room_id;
            $reservation->update(['room_id' => $room->id, 'room_assigned_by' => SyncContext::syncing() ? null : $userId, 'room_assigned_at' => now()]);
            $reservation->activeNights()->where('stay_date', '>=', $from)->update(['room_id' => $room->id]);
            if ($reservation->status === 'in_house' && $previous && (int) $previous !== (int) $room->id) {
                DB::table('pms_reservation_room_moves')->insert([
                    'reservation_id' => $reservation->id, 'from_room_id' => $previous, 'to_room_id' => $room->id,
                    'business_date' => $from, 'reason_code_id' => $moveReasonId, 'user_id' => $userId, 'source' => SyncContext::source(), 'created_at' => now(),
                ]);
                // Eski oda yalnız başka içerideki misafir yoksa boşalır (oda takası: A 1102→2410, B 2410→1102 — HATA-35); kalan varsa
                // oda işaretçisi geçerliyse korunur, yoksa odadakine geçer
                $old = Room::query()->whereKey($previous)->lockForUpdate()->first();
                $stays = Reservation::query()->where('room_id', $previous)->where('status', 'in_house')->where('id', '<>', $reservation->id)->orderBy('id')->pluck('id');
                if ($stays->isEmpty()) {
                    $old?->update(['fo_status' => 'vacant', 'hk_status' => 'dirty', 'hk_status_changed_at' => now(), 'current_reservation_id' => null]);   // oda değişimi: eski oda Dirty
                    app(RoomServiceFlagService::class)->clear($reservation->property_id, (int) $previous, 'room_move', $userId);   // MUR / DND kalkar
                } elseif ($old) {
                    $old->update(['fo_status' => 'occupied', 'current_reservation_id' => $stays->contains((int) $old->current_reservation_id) ? $old->current_reservation_id : $stays->first()]);
                }
                $room->update(['fo_status' => 'occupied', 'current_reservation_id' => $reservation->id]);
            }

            return $reservation->fresh();
        });
    }

    /**
     * @param  bool  $dirtyApproved  HATA-94: "uyar" kipinde kirli odaya giriş onaylandı (çağıran reservations.dirty_check_in yetkisini denetler)
     * @param  ?EarlyLateDecision  $fee  Suite8 Early Arrival Ask: penceredeki karar; gerekip de verilmediyse EarlyLateFeeException, giriş yapılmaz
     */
    public function checkIn(Reservation $reservation, ?int $userId = null, bool $dirtyApproved = false, ?EarlyLateDecision $fee = null): Reservation
    {
        try {
            return $this->checkInLocked($reservation, $userId, $dirtyApproved, $fee);
        } catch (UniqueConstraintViolationException) {
            // HATA-67: aynı rezervasyona / odaya eşzamanlı ikinci giriş isteği 500 yerine anlaşılır ileti alır
            throw new ReservationException(__('pms.err.checkin_concurrent'));
        }
    }

    /**
     * HATA-94: rezervasyonun odası "uyar" kipinde kirli mi (dirty / pickup)? Kirliyse oda numarası. "Engelle" kipinde girişi zaten
     * checkIn reddeder; "izin ver" kipinde ve eşitlemede (eski PMS) null.
     * İçeride misafiri olan (dolu) odada sorulmaz: kirli olması içerideki misafirdendir.
     */
    public function dirtyRoomToConfirm(Reservation $reservation): ?string
    {
        if (SyncContext::syncing() || ! $reservation->room_id || ReservationOptions::get($reservation->property_id)['dirty_room_check_in'] !== 'warn') {
            return null;
        }
        $room = Room::query()->whereKey($reservation->room_id)->first(['number', 'hk_status', 'fo_status']);

        return $room && $room->fo_status !== 'occupied' && in_array($room->hk_status, ['dirty', 'pickup'], true) ? (string) $room->number : null;
    }

    private function checkInLocked(Reservation $reservation, ?int $userId, bool $dirtyApproved = false, ?EarlyLateDecision $fee = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $userId, $dirtyApproved, $fee) {
            // Satır kilitlenir ve durum kilit altında yeniden okunur: ikinci eşzamanlı giriş "zaten içeride" iletisini alır
            $this->lockForWrite($reservation);   // oda ve tip de, kapanış denetiminden (otel satırı) önce
            $reservation->setRawAttributes(Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            $property = Property::query()->findOrFail($reservation->property_id);
            $today = $property->current_business_date;
            if (! in_array($reservation->status, ['confirmed', 'tentative'], true)) {
                throw new ReservationException(__('pms.err.checkin_status', ['status' => __('pms.res.statuses.'.$reservation->status)]));
            }
            $before = $reservation->status;
            $sync = SyncContext::syncing();   // eski PMS'ten eşitleme: giriş eski PMS'te yapıldı, iş günü ve kirli oda kuralı uygulanmaz
            if (! $sync && ! $reservation->arrival_date->isSameDay($today)) {
                throw new ReservationException(__('pms.err.checkin_day'));
            }
            if (! $reservation->room_id) {
                throw new ReservationException(__('pms.err.checkin_room'));
            }
            NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id);   // FD-3
            $room = Room::query()->whereKey($reservation->room_id)->lockForUpdate()->firstOrFail();
            $partnerInRoom = $reservation->share_group_id && $room->current_reservation_id
                && Reservation::query()->whereKey($room->current_reservation_id)->where('share_group_id', $reservation->share_group_id)->where('status', 'in_house')->exists();
            // Eski PMS'ten eşitlemede günübirlik oda dolu sayılmaz: Fidelio'da günübirlik ile aynı gün gelen konaklayan, birden çok günübirlik
            // aynı odada olur (canlı veri 22.12.2026); giriş orada yapıldı. Odanın "şimdiki" misafiri konaklayan kalır.
            $dayUseInRoom = $sync && $room->current_reservation_id && ($reservation->is_day_use
                || Reservation::query()->whereKey($room->current_reservation_id)->where('status', 'in_house')->where('is_day_use', true)->exists());
            if ($room->fo_status === 'occupied' && (int) $room->current_reservation_id !== (int) $reservation->id && ! $partnerInRoom && ! $dayUseInRoom) {
                throw new ReservationException(__('pms.err.room_occupied', ['room' => $room->number]));
            }
            $keepCurrent = $partnerInRoom || ($dayUseInRoom && $reservation->is_day_use && $room->fo_status === 'occupied');
            $dirtyMode = ReservationOptions::get($reservation->property_id)['dirty_room_check_in'];
            // İçeride misafiri olan odaya (paylaşımın ikinci girişi) kirli oda sorulmaz: oda, girişte / gece kapanışında dolu oda Dirty
            // ayarıyla kirlidir (Room Status after Check In / N/A if occupied); temizliği içerideki misafirin odası olarak yapılır
            $dirty = ! $sync && $room->fo_status !== 'occupied' && in_array($room->hk_status, ['dirty', 'pickup'], true);
            // Suite8 Reservation 2 → Multi guest link: kişi sayısı, eksik belge ve yaş (otelde kapalı)
            if (! $sync && ($errors = LinkedGuestRules::checkInErrors($reservation))) {
                throw new ReservationException(implode(' ', $errors));
            }
            if ($dirty && $dirtyMode === 'block') {
                throw new ReservationException(__('pms.res.dirty_blocked', ['room' => $room->number]));
            }
            // HATA-94: "uyar" kipinde kirli odaya giriş önce sorulur; yalnız reservations.dirty_check_in yetkisiyle onaylanır
            if ($dirty && $dirtyMode === 'warn') {
                if (! $dirtyApproved) {
                    throw new DirtyRoomException((string) $room->number, __('pms.res.dirty_confirm', ['room' => $room->number]));
                }
                Audit::record('reservation', $reservation->id, 'dirty_room_check_in', null, ['room' => $room->number, 'hk_status' => $room->hk_status],
                    null, $reservation->property_id);
            }
            // Suite8 Early Arrival: karar ve tutar girişten önce belli olur, kayıt aynı işlemde girişten sonra yazılır (yazılamazsa giriş de olmaz)
            $early = app(EarlyLateFeeService::class)->decide($reservation, 'early_arrival', $fee, $this->warnings);

            $now = now();
            $reservation->update(['status' => 'in_house', 'checked_in_at' => $now, 'checked_in_by' => $userId, 'queued_at' => null,
                'check_in_business_date' => $sync ? $reservation->arrival_date->toDateString() : $today->toDateString()]);
            ReservationGuestService::stamp($reservation->id, 'check_in');
            if (! $sync) {   // Suite8 "Refresh at check in": sözleşme kuru giriş günü (Fidelio eşitlemesinde aktarılan kur kalır)
                app(ContractExchangeRate::class)->onCheckIn($reservation, $userId);
            }
            $hkBefore = $room->hk_status;
            $room->update(['fo_status' => 'occupied', 'current_reservation_id' => $keepCurrent ? $room->current_reservation_id : $reservation->id]
                + (($status = ReservationOptions::roomStatus($reservation->property_id, 'status_after_check_in')) && $status !== $hkBefore ? ['hk_status' => $status, 'hk_status_changed_at' => $now] : []));
            if ($status) {   // giriş geri alınırsa önceki kat durumu buradan bulunur
                UndoRoomStatus::logCheckIn((int) $reservation->property_id, (int) $room->id, $hkBefore, $status, $userId, $now);
            }
            if (! $reservation->folios()->where('window', 1)->exists()) {
                Folio::create([
                    'property_id' => $reservation->property_id, 'folio_number' => $this->numbers->next($reservation->property_id, 'folio'),
                    'type' => 'guest', 'reservation_id' => $reservation->id, 'window' => 1, 'payee_profile_id' => $reservation->profile_id,
                    'window_type_id' => FolioService::windowType((int) $reservation->property_id, 1)?->id,   // SORU-19 / 6
                    'opened_business_date' => $today->toDateString(),
                ]);
            }
            // SORU-6: depozito defteri bakiyesi misafir folyosuna (misafir defterine) aktarılır
            app(DepositService::class)->transferToGuestLedger($reservation, $userId);
            if ($early) {
                try {
                    app(EarlyLateFeeService::class)->apply($reservation, $early, $userId);
                } catch (PostingException $e) {
                    throw new ReservationException($e->getMessage());
                }
            }
            $this->log($reservation, $before, 'in_house', $userId, at: $now);
            if ($before !== 'confirmed') {   // opsiyon girişle kesin satış olur
                $this->refreshAvailability($reservation, $reservation->arrival_date, $reservation->departure_date);
            }

            return $reservation->fresh();
        });
    }

    /** @param  ?EarlyLateDecision  $fee  Suite8 Late Departure Ask: penceredeki karar; gerekip de verilmediyse EarlyLateFeeException */
    public function checkOut(Reservation $reservation, ?int $userId = null, ?EarlyLateDecision $fee = null): Reservation
    {
        $this->postDayUse($reservation, $userId);   // HATA-116
        $this->settleAllowances($reservation, $userId);
        $this->postLateDeparture($reservation, $userId, $fee);

        return DB::transaction(function () use ($reservation, $userId, $fee) {
            $this->lockForWrite($reservation);
            if ($reservation->status !== 'in_house') {
                throw new ReservationException(__('pms.err.checkout_status'));
            }
            if ($fee && ! $fee->post) {   // atlanan ücretin denetim kaydı çıkışla birlikte kalır (reddedilen çıkışta yazılmaz)
                $fees = app(EarlyLateFeeService::class);
                if ($plan = $fees->decide($reservation, 'late_departure', $fee)) {
                    $fees->apply($reservation, $plan, $userId);
                }
            }
            // FD-3: bu gece yazılmamış (ya da ön faturalı) ise çıkış geceyi iptal eder; yazılmış gecede çıkış serbest
            if ($reservation->nightRows()->where('status', 'expected')->where('stay_date', '>=', Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString())->exists()
                || app(AdvanceBillService::class)->advancedNights($reservation, Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString()) > 0) {
                NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id);
            }
            $sync = SyncContext::syncing();   // eski PMS'te çıkış yapıldı: ödeme istenmez, bakiye olduğu gibi kalır
            // SORU-19 / 4: erken çıkışta kalmayacağı gecelerin ön fatura kayıtları geri alınır; alacak oluşursa önce iade edilmeli
            $bdNow = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
            // HATA-116: günübirlikte bugünün gecesi kalınmış gecedir (ön faturası geri alınmaz)
            $releaseFrom = $reservation->is_day_use ? CarbonImmutable::parse($bdNow)->addDay()->toDateString() : $bdNow;
            $released = $sync ? ['nights' => 0] : app(AdvanceBillService::class)->release($reservation, $releaseFrom, $userId);
            // FD-14: folyolar kilitlenir, bakiye kilit altında okunur; o sırada yazılan kayıt kapanan folyoda ödenmemiş kalmaz
            $unpaid = $reservation->folios()->where('status', 'open')->lockForUpdate()->get()->filter(fn ($f) => (float) $f->balance != 0.0);
            if ($released['nights'] > 0 && $unpaid->isNotEmpty()) {
                throw new ReservationException(__('pms.adv.err_checkout_balance', ['n' => $released['nights']]));
            }
            $open = $unpaid->pluck('folio_number');
            if (! $sync && $open->isNotEmpty()) {
                throw new ReservationException(__('pms.err.checkout_balance', ['folios' => $open->implode(', ')]));
            }
            $today = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
            $departure = $reservation->departure_date->toDateString();
            if ($sync && $departure > $today && $departure <= now()->toDateString()) {
                $today = $departure;   // RS PMS'te gece kapanışı geride kaldıysa çıkış günü eski PMS'inki
            }

            $oldDeparture = $reservation->departure_date->toImmutable();
            $early = $oldDeparture->toDateString() > $today;   // erken çıkış: çıkış tarihi bugüne çekilir (planlanan tarih planned_departure_date'te)
            $reservation->update(['status' => 'checked_out', 'checked_out_at' => now(), 'checked_out_by' => $userId, 'check_out_business_date' => $today,
                'planned_departure_date' => $oldDeparture->toDateString()]
                + ($early ? ['departure_date' => $today, 'nights' => max(0, (int) $reservation->arrival_date->diffInDays(CarbonImmutable::parse($today)))] : []));
            ReservationGuestService::stamp($reservation->id, 'check_out');
            // Eşitlemeyle çıkışta bakiyesi olan folyo açık kalır (eski PMS ana kaynak; mutabakatta işaretlenir — HATA-30)
            $reservation->folios()->where('status', 'open')->when($sync, fn ($q) => $q->where('balance', 0))
                ->update(['status' => 'closed', 'closed_business_date' => $today, 'closed_by' => $userId, 'closed_source' => SyncContext::source()]);
            $oldDates = $this->nightDates($reservation);
            $reservation->nightRows()->where('status', 'expected')->where('stay_date', '>=', $today)->update(['status' => 'cancelled']); // erken çıkış
            $this->refreshTotals($reservation);
            $this->followShareRate($reservation, $oldDates);
            app(DepositPolicyService::class)->cancelPending($reservation);   // HATA-96: kapanmış rezervasyonda bekleyen talep kalmaz
            if ($reservation->room_id) {
                $other = $this->otherInRoom($reservation);
                if ($other) {   // odada içeride başka misafir (paylaşım ortağı, eşitlemede günübirlik / konaklayan): oda dolu kalır, şimdiki misafir ona geçer
                    Room::query()->whereKey($reservation->room_id)
                        ->where(fn ($q) => $q->whereNull('current_reservation_id')->orWhere('current_reservation_id', $reservation->id)
                            ->orWhereNotIn('current_reservation_id', Reservation::query()->where('room_id', $reservation->room_id)->where('status', 'in_house')->select('id')))
                        ->update(['fo_status' => 'occupied', 'current_reservation_id' => $other->id]);
                } else {
                    $status = ReservationOptions::roomStatus($reservation->property_id, 'status_after_check_out');
                    Room::query()->whereKey($reservation->room_id)->update(['fo_status' => 'vacant', 'current_reservation_id' => null]
                        + ($status ? ['hk_status' => $status, 'hk_status_changed_at' => now()] : []));
                    app(RoomServiceFlagService::class)->clear($reservation->property_id, (int) $reservation->room_id, 'check_out', $userId);   // MUR / DND kalkar
                }
            }
            $this->log($reservation, 'in_house', 'checked_out', $userId);
            $this->refreshAvailability($reservation, CarbonImmutable::parse($today), $oldDeparture);
            if ($reservation->agent_profile_id) {   // acenta komisyonu çıkışta hesaplanır; hata çıkışı durdurmaz (ekrandan yeniden hesaplanır)
                try {
                    app(CommissionService::class)->calculate($reservation->fresh(), $userId);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return $reservation->fresh();
        });
    }

    /**
     * HATA-116 (Suite8): günübirlik rezervasyonun oda ücreti çıkışta yazılır (gece kapanışını beklemez) ve oda geliridir. Ayrı işlemde
     * yazılır: bakiye ödenmeden çıkış reddedilse de ücret folyoda kalır, misafir ödeyip yeniden çıkış yapar. İkram / ev kullanımı gecesi
     * yalnız "yazıldı" olur (gece kapanışı gibi). Eşitlemede (eski PMS ana kaynak) yazılmaz.
     *
     * HATA-124: çıkışı kendi işlemine saran çağıran (kasa, blok çıkışı) bunu işlemden ÖNCE çağırır; yoksa ücret iç işlem (savepoint)
     * olur ve çıkış reddiyle birlikte geri alınır. Gece "yazıldı" olunca tekrar yazılmaz (yeniden deneme çift kayıt yapmaz).
     *
     * @return float bu çağrıda folyolara eklenen tutar (yazılmadıysa 0)
     */
    /**
     * Paket harcama hakkı: kalan hak çıkışta kapatılır; "credit" ise alacak folyoya yazılır. HATA-127: kasa / blok çıkışında çıkış
     * işleminden önce ve ayrı çağrılır; çıkış bakiye yüzünden reddedilse de alacak folyoda kalır (kapanan hak yeniden yazılmaz).
     * Folyo bakiyesindeki değişim döner (alacakta eksi).
     */
    public function settleAllowances(Reservation $reservation, ?int $userId): float
    {
        if ($reservation->status !== 'in_house' || SyncContext::syncing()) {
            return 0.0;
        }
        $balance = fn () => (float) $reservation->folios()->sum('balance');
        $before = $balance();
        DB::transaction(function () use ($reservation, $userId) {
            ReservationLock::rows([$reservation->id]);   // rezervasyon haklardan önce (çek kaydıyla aynı sıra)
            app(AllowanceService::class)->settle(null, $reservation->id, null, $userId);
        });

        return round($balance() - $before, 2);
    }

    /**
     * Suite8 Late Departure: çıkıştan önce, ayrı işlemde yazılır (günübirlik ücreti gibi); çıkış bakiye yüzünden reddedilse de ücret folyoda
     * kalır, misafir ödeyip yeniden çıkış yapar ve ikinci kez yazılmaz. Çıkışı kendi işlemine saran çağıran bunu işlemden ÖNCE çağırır.
     *
     * @return float bu çağrıda yazılan ücret
     *
     * @throws EarlyLateFeeException Ask'ta karar yok ya da kabul edilmedi
     */
    public function postLateDeparture(Reservation $reservation, ?int $userId, ?EarlyLateDecision $fee = null): float
    {
        if ($reservation->status !== 'in_house' || SyncContext::syncing()) {
            return 0.0;
        }
        try {
            return DB::transaction(function () use ($reservation, $userId, $fee) {
                ReservationLock::rows([$reservation->id]);
                $current = Reservation::query()->findOrFail($reservation->id);
                if ($current->status !== 'in_house') {   // eşzamanlı ikinci istek: ilki çıkışı yaptı
                    return 0.0;
                }
                $fees = app(EarlyLateFeeService::class);
                $plan = $fees->decide($current, 'late_departure', $fee, $this->warnings);

                return $plan && ! $plan['skip'] ? (float) $fees->apply($current, $plan, $userId)?->amount : 0.0;
            });
        } catch (PostingException $e) {
            throw new ReservationException($e->getMessage());
        }
    }

    public function postDayUse(Reservation $reservation, ?int $userId): float
    {
        if (! $reservation->is_day_use || $reservation->status !== 'in_house' || SyncContext::syncing()) {
            return 0.0;
        }
        $balance = fn () => (float) $reservation->folios()->sum('balance');
        $before = $balance();
        $property = Property::query()->findOrFail($reservation->property_id);
        $nights = $reservation->nightRows()->where('status', 'expected')->where('stay_date', '<=', $property->current_business_date->toDateString())->with('reservation')->get();
        foreach ($nights as $night) {
            DB::transaction(function () use ($property, $night, $userId) {
                if ($night->is_complimentary || $night->is_house_use) {
                    $night->update(['status' => 'posted']);

                    return;
                }
                try {
                    $round = DB::table('pms_postings')->where('idempotency_key', 'like', "dayuse:{$night->id}:%:room")->count() + 1;
                    app(NightAuditService::class)->postNight($property, $night, $userId, 'check_out', "dayuse:{$night->id}:{$round}");
                } catch (PostingException $e) {
                    throw new ReservationException($e->getMessage());
                }
            });
        }

        return round($balance() - $before, 2);
    }

    /**
     * Reinstate Departed Guest (Suite8 Undo Check-out, EKSIK-38): yalnız çıkışla aynı iş gününde. Oda hâlâ boş olmalı (başka içerideki
     * misafir yok); misafir yeniden içeride, çıkışta kapanan folyolar açılır. Çıkış tarihi bugün kalır (uzatma ayrıca yapılır).
     * Santral / TV: rezervasyon içeride olunca GI + RE CS3 kuyruğa girer (PbxObserver).
     */
    public function undoCheckOut(Reservation $reservation, ?int $userId = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $userId) {
            $this->lockForWrite($reservation);
            $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
            if ($reservation->status !== 'checked_out' || substr((string) $reservation->check_out_business_date, 0, 10) !== $bd) {
                throw new ReservationException(__('pms.res.err_undo_checkout_day'));
            }
            NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id);   // FD-3
            if ($reservation->room_id) {
                $occupant = Reservation::query()->where('room_id', $reservation->room_id)->where('status', 'in_house')->where('id', '<>', $reservation->id)
                    ->when($reservation->share_group_id, fn ($q) => $q->where(fn ($w) => $w->whereNull('share_group_id')->orWhere('share_group_id', '<>', $reservation->share_group_id)))
                    ->first(['confirmation_number']);
                if ($occupant) {
                    throw new ReservationException(__('pms.err.room_occupied_by', ['res' => $occupant->confirmation_number]));
                }
            }
            // SORU-11: erken çıkış geri alınınca çıkış anındaki planlanan tarih (bugünden sonraysa) geri gelir; iptal edilen geceler eski fiyat
            // ve durumuyla açılır, müsaitlik yeniden hesaplanır, overbooking sınırı uygulanır. Planlanan tarih bugün ya da geçmişse çıkış bugün kalır.
            $planned = $this->plannedDeparture($reservation, $bd);
            $restore = $planned !== null && $planned > $bd && $reservation->departure_date->toDateString() === $bd && ! $reservation->is_day_use;
            $oldDates = $reservation->activeNights()->pluck('stay_date')->map(fn ($d) => $d->toDateString())->all();
            $reservation->update(['status' => 'in_house', 'checked_out_at' => null, 'checked_out_by' => null, 'check_out_business_date' => null,
                'planned_departure_date' => null, 'updated_by' => $userId]
                + ($restore ? ['departure_date' => $planned, 'nights' => (int) $reservation->arrival_date->diffInDays(CarbonImmutable::parse($planned))] : []));
            ReservationGuestService::stamp($reservation->id, 'undo_check_out');   // beraberindeki misafirler
            if ($restore) {
                $reservation->nightRows()->where('status', 'cancelled')->where('stay_date', '>=', $bd)->where('stay_date', '<', $planned)
                    ->update(['status' => 'expected', 'room_id' => $reservation->room_id]);
                $this->refreshTotals($reservation);
            }
            // Oda bu arada başka rezervasyona verilmiş ya da arızaya alınmışsa çıkış geri alınamaz (bugün: misafir odaya döner)
            $this->assertRoomFreeOn($reservation->fresh(), $oldDates, $bd);
            if ($restore) {
                $this->followShareRate($reservation->fresh(), $oldDates, true);
                $this->recountStay($reservation->fresh(), $oldDates);   // 2.1: geri gelen gecelerde kota yetmezse uyarır, kaydeder
                $this->refreshAvailability($reservation, CarbonImmutable::parse($bd), CarbonImmutable::parse($planned));
                app(BookingRules::class)->assertCapacity($reservation->fresh(), CarbonImmutable::parse($bd), CarbonImmutable::parse($planned));
            }
            $reservation->folios()->where('status', 'closed')->where('closed_business_date', $bd)
                ->update(['status' => 'open', 'closed_business_date' => null, 'closed_by' => null, 'closed_source' => null]);
            if ($reservation->room_id) {
                $room = Room::query()->whereKey($reservation->room_id)->lockForUpdate()->first();
                $room?->update(['fo_status' => 'occupied'] + ($room->current_reservation_id ? [] : ['current_reservation_id' => $reservation->id]));
            }
            $this->log($reservation, 'checked_out', 'in_house', $userId);
            $late = app(EarlyLateFeeService::class)->live($reservation, 'late_departure');
            if ($late->isNotEmpty()) {   // çıkışın geç ayrılış ücreti folyoda kalır; yeniden çıkışta ikinci kez yazılmaz
                $this->warnings[] = __('pms.elf.undo_check_out_warning', ['amount' => number_format((float) $late->sum('amount'), 2, ',', '.')]);
            }
            $this->warnShareCapacity($reservation->fresh());   // odaya dönen misafirle paylaşılan odanın kapasitesi aşılıyorsa uyarır, kaydeder
            Audit::record('reservation', $reservation->id, 'check_out_undone', ['status' => 'checked_out'], ['status' => 'in_house'], null, $reservation->property_id);

            return $reservation->fresh();
        });
    }

    /**
     * Çıkış anında planlanan çıkış tarihi (planned_departure_date). Sütun eklenmeden önceki çıkışta boştur: o zaman ilk planlanan tarih,
     * yalnız bugünden o tarihe kadar her gecenin iptal satırı duruyorsa kullanılır (arada kısaltılmış konaklama gecesiz uzamaz).
     */
    private function plannedDeparture(Reservation $reservation, string $bd): ?string
    {
        if ($reservation->planned_departure_date) {
            return $reservation->planned_departure_date->toDateString();
        }
        $original = $reservation->original_departure_date?->toDateString();
        if (! $original || $original <= $bd) {
            return null;
        }
        // nights:all — çıkışta iptal edilen geceler sayılır
        $nights = $reservation->nightRows()->where('status', 'cancelled')->where('stay_date', '>=', $bd)->where('stay_date', '<', $original)->count();

        return $nights === (int) CarbonImmutable::parse($bd)->diffInDays(CarbonImmutable::parse($original)) ? $original : null;
    }

    /** No-show (gece kapanışı ve eski PMS'ten eşitleme): oda boşalır, beklenen geceler iptal, bekleyen depozito talepleri kapanır, blok kotası yenilenir. */
    public function noShow(Reservation $reservation, ?int $userId = null, ?string $source = null): Reservation
    {
        return DB::transaction(function () use ($reservation, $userId, $source) {
            $this->lockForWrite($reservation);
            if (! in_array($reservation->status, ['confirmed', 'tentative'], true)) {
                throw new ReservationException(__('pms.err.closed_reservation', ['status' => __('pms.res.statuses.'.$reservation->status)]));
            }
            $from = $reservation->status;
            $oldDates = $this->nightDates($reservation);
            $reservation->update(['status' => 'no_show', 'no_show_at' => now(), 'room_id' => null, 'updated_by' => $userId]);
            $reservation->nightRows()->where('status', 'expected')->update(['status' => 'cancelled', 'room_id' => null]);
            $this->log($reservation, $from, 'no_show', $userId, source: $source);   // night_audit: eşitleme bunu elle değişiklik saymaz
            $this->followShareRate($reservation, $oldDates);
            app(DepositPolicyService::class)->cancelPending($reservation);
            $this->refreshAvailability($reservation, $reservation->arrival_date, $reservation->departure_date);

            return $reservation->fresh();
        });
    }

    /** Rezervasyon seçeneklerindeki "no-show sonrası oda durumu": no-show'un boşalttığı odaya (yalnız boşsa) uygulanır. */
    public function roomAfterNoShow(int $propertyId, ?int $roomId): void
    {
        if ($roomId && ($status = ReservationOptions::roomStatus($propertyId, 'status_after_no_show'))) {
            DB::table('pms_rooms')->where('id', $roomId)->where('fo_status', 'vacant')->update(['hk_status' => $status, 'hk_status_changed_at' => now()]);
        }
    }

    /** FD-3: içerideki misafirin kapanmakta olan gecesi değişecekse gece kapanışının bitmesi beklenir. */
    private function assertAuditAllows(Reservation $reservation): void
    {
        if ($reservation->status === 'in_house') {
            NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id);
        }
    }

    /**
     * HATA-140: paylaşımcının gelmemiş geceleri yeni fiyat oda tipiyle yeniden fiyatlanır (elle fiyat, pansiyon ve override bilgisi korunur).
     *
     * @param  list<string>|null  $dates  verilirse yalnız bu tarihlerin elle fiyatlı olmayan geceleri (SORU-49); öteki gecelere dokunulmaz
     */
    private function repriceExpected(Reservation $reservation, ?array $dates = null): void
    {
        // nights:all — elle fiyatlar tarih bazında korunur (yeniden canlanan gece de)
        $kept = $reservation->nightRows()->where('is_overridden', true)->get()->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => (float) $n->amount])->all();
        $boards = $this->nightBoards($reservation);
        $meta = $this->overrideMeta($reservation);
        $replaced = $this->dropNights($reservation, ['expected'], $dates === null ? null : fn ($q) => $q->where('is_overridden', false)->whereIn('stay_date', $dates));
        $this->buildNights($reservation->fresh(), $reservation->childBands(),
            (int) $reservation->extra_beds, null, $kept, $boards, $meta, replaced: $replaced);
    }

    /**
     * HATA-101 / HATA-150: geceler yeniden kurulmadan önce iptal durumuna alınır, silinmez; buildNights süren geceyi (aynı tarih) yerinde
     * günceller (id, legacy_id ve Fidelio gece promosyonları kalır), listeden kalanı discardNights siler.
     *
     * @param  list<string>  $statuses
     * @return list<int> yeniden kurulacak gecelerin id'leri
     */
    private function dropNights(Reservation $reservation, array $statuses, ?\Closure $only = null): array
    {
        $ids = $reservation->nightRows()->whereIn('status', $statuses)->when($only, fn ($q) => $q->where($only))->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids) {
            $reservation->nightRows()->whereIn('id', $ids)->update(['status' => 'cancelled', 'room_id' => null, 'posted_posting_id' => null]);
        }

        return $ids;
    }

    /**
     * Konaklamada artık olmayan geceler. Mali kayıt bağlı gece (ör. ön fatura sonra geri alınmış, kayıtları ters çevrilmiş) silinemez
     * (pms_postings.reservation_night_id, FinancialRecordGuard): iptal durumunda kalır. Bağsız gece izi yazılarak silinir (NightRows).
     *
     * @param  list<int>  $ids
     */
    private function discardNights(Reservation $reservation, array $ids): void
    {
        $linked = $ids ? DB::table('pms_postings')->whereIn('reservation_night_id', $ids)->distinct()->pluck('reservation_night_id')->map(fn ($id) => (int) $id)->all() : [];
        NightRows::delete((int) $reservation->id, (int) $reservation->property_id, array_values(array_diff($ids, $linked)));
    }

    /**
     * Yerinde güncellenen gecenin Fidelio döviz alanları: yeni hesabın karşılığı değişmediyse kalır, değiştiyse boşalır (eski tutar kalmaz).
     *
     * @param  array<string, mixed>  $new
     * @return array<string, null>
     */
    private function staleForeign(ReservationNight $night, array $new): array
    {
        $currency = $night->currency_code !== $new['currency_code'];
        $pairs = ['foreign_amount' => 'amount', 'foreign_net_amount' => 'net_amount', 'package_foreign_amount' => 'package_amount',
            'package_included_foreign_amount' => 'package_included_amount', 'manual_foreign_amount' => 'manual_amount'];
        $stale = array_filter($pairs, fn ($base) => $currency || ($night->{$base} === null) !== ($new[$base] === null)
            || abs((float) $night->{$base} - (float) $new[$base]) >= 0.005);

        return array_fill_keys(array_keys($stale), null) + ($currency ? ['exchange_rate' => null] : []);
    }

    /**
     * Geceler yeniden kurulurken elle fiyatın kaynağı ve nedeni (SORU-19/7, HATA-95) korunur: tarih => [kaynak, neden kodu].
     *
     * @return array<string, array{source: ?string, reason: ?int}>
     */
    private function overrideMeta(Reservation $reservation): array
    {
        // nights:all — tarih bazında elle fiyat bilgisi (gece yeniden canlanırsa korunur)
        return DB::table('pms_reservation_nights')->where('reservation_id', $reservation->id)->where('is_overridden', true)
            ->get(['stay_date', 'override_source', 'override_reason_code_id', 'package_included_amount'])
            ->mapWithKeys(fn ($n) => [substr((string) $n->stay_date, 0, 10) => ['source' => $n->override_source,
                'reason' => $n->override_reason_code_id !== null ? (int) $n->override_reason_code_id : null,
                'included' => (float) $n->package_included_amount]])->all();
    }

    /**
     * @param  array<int,int>  $bands
     * @param  array<string,float>  $overrides  tarih => elle fiyat
     * @param  array<string,int>  $boards  tarih => gecenin pansiyonu (Multiboard). Listede olmayan gece fiyat kodunun pansiyonunu alır;
     *                                     uzatmada (son geceden sonraki geceler) son gecenin pansiyonu sürer.
     * @param  array<string, array{source: ?string, reason: ?int}>  $meta  tarih => elle fiyatın kaynağı ve nedeni (listede yoksa: legacy)
     * @param  ?int  $manualReason  kart elle fiyatının neden kodu (HATA-95); kart elle fiyatlı geceler "card" kaynaklıdır
     * @param  list<int>  $replaced  dropNights'ın verdiği geceler: tarihi süren yerinde güncellenir, kalanı silinir (HATA-150)
     */
    private function buildNights(Reservation $reservation, array $bands, int $extraBeds, ?float $manual, array $overrides = [], array $boards = [], array $meta = [], ?int $manualReason = null, array $replaced = []): void
    {
        $rateCode = RateCode::query()->with('package.elements', 'roomTransactionCode')->findOrFail($reservation->rate_code_id);
        ksort($boards);
        $lastBoardDate = array_key_last($boards);
        $packages = Package::query()->with('elements')->whereIn('id', array_filter(array_values($boards)) ?: [0])->get()->keyBy('id');
        // HATA-150: süren gece yerinde güncellenir; SORU-19 / 4: ön faturası geri alınmış (iptal) gece aynı tarih konaklamaya girince yeniden kullanılır
        $revive = $reservation->nightRows()->where('status', 'cancelled')->get()->keyBy(fn ($n) => $n->stay_date->toDateString());
        $existing = $reservation->nightRows()->where('status', '<>', 'cancelled')->pluck('stay_date')->map(fn ($d) => $d->toDateString())->all();
        $children = (int) array_sum($bands);
        $last = $reservation->is_day_use ? $reservation->arrival_date : CarbonImmutable::parse($reservation->departure_date)->subDay();
        // SORU-19 / 3b: promosyon yalnız fiyat kodundan gelen gecelere uygulanır (elle / gece fiyatı değiştirilmiş geceye değil)
        $promoPlan = $manual === null ? app(PromotionService::class)->plan($reservation, array_keys($overrides)) : null;
        $promoRows = [];
        $belowPackage = [];   // HATA-100
        $shareOthers = ShareRate::others($reservation);   // SORU-49: paylaşım fiyatı seçiliyse, geceye göre diğer paylaşanlar
        // Suite8 (s. 233): paylaşımda 0 yetişkinli kaydın hesap fiyatı 0'dır (varsa çocuk tutarı); oda bazlı blok fiyatı da ona yazılmaz
        $inShare = $reservation->share_group_id !== null;
        $zeroAdults = $inShare && (int) $reservation->adults === 0;
        // Düşük (b): blok gece fiyatı (Suite8 block rate) — elle / gece fiyatı yoksa fiyat kodunun yerine; elle fiyat sayılmaz. Bağlanırken
        // kendi fiyatını koruyan üye (uses_block_rate = false) sonraki tarih / kişi değişikliğinde de blok fiyatına geçmez
        $blockRates = $reservation->block_id && DB::table('pms_reservations')->where('id', $reservation->id)->value('uses_block_rate') ? DB::table('pms_block_inventory')->where('block_id', $reservation->block_id)->where('room_type_id', $reservation->room_type_id)
            ->whereNotNull('rate_override')->get(['date', 'rate_override'])->mapWithKeys(fn ($r) => [substr((string) $r->date, 0, 10) => (float) $r->rate_override])->all() : [];

        for ($day = CarbonImmutable::parse($reservation->arrival_date); $day->lte($last); $day = $day->addDay()) {
            if (in_array($day->toDateString(), $existing, true)) {
                continue;
            }
            $quote = $this->rates->quote($rateCode, (int) $reservation->charge_room_type_id, $day, (int) $reservation->adults, $bands, $extraBeds, 0,
                $reservation->room_id ? Room::query()->whereKey($reservation->room_id)->value('number') : null, $inShare);
            $override = $overrides[$day->toDateString()] ?? $manual;
            [$source, $reason] = match (true) {
                $override === null => [null, null],
                isset($overrides[$day->toDateString()]) => [$meta[$day->toDateString()]['source'] ?? 'legacy', $meta[$day->toDateString()]['reason'] ?? null],
                default => ['card', $manualReason],
            };
            $blockRate = $override === null && ! $zeroAdults ? ($blockRates[$day->toDateString()] ?? null) : null;
            $date = $day->toDateString();
            $shared = $override === null && isset($shareOthers[$date]);
            // SORU-50: odadaki toplam kişinin fiyatı; pansiyon payı yine kaydın kendi kişileriyle ($quote), paket iki kez sayılmaz
            $room = $shared && $reservation->share_rate_together ? ShareRate::room($reservation, $bands, $extraBeds, $shareOthers[$date]) : null;
            $roomAmount = $room && $blockRate === null ? $this->rates->quote($rateCode, (int) $reservation->charge_room_type_id, $day, $room['adults'], $room['bands'], $room['extra_beds'], 0,
                $reservation->room_id ? Room::query()->whereKey($reservation->room_id)->value('number') : null, true)->amount : null;
            $amount = $override ?? $blockRate ?? $roomAmount ?? $quote->amount
                ?? ($zeroAdults && $children === 0 && $extraBeds === 0 ? 0.0 : null);   // s. 233: 0 yetişkinde fiyat 0, fiyat kodunda fiyat aranmaz
            if ($amount === null) {
                throw new ReservationException(__('pms.err.no_rate', ['rate' => $rateCode->code, 'date' => $day->format('d.m.Y')]));
            }
            if ($shared) {
                $amount = $room ? $amount : $this->shareBase($reservation, (float) $amount, $day, $shareOthers[$date]);
                $amount = ShareRate::portion($reservation->share_rate_mode, (int) $reservation->id, array_map(fn ($m) => $m['mode'], $shareOthers[$date]),
                    (float) $amount, $room['weights'] ?? []);
            }
            $net = $this->taxes->split($rateCode->roomTransactionCode, (float) $amount, $day)['net'];
            $packageId = array_key_exists($date, $boards) ? $boards[$date]
                : ($lastBoardDate !== null && $date > $lastBoardDate ? $boards[$lastBoardDate] : $rateCode->package_id);
            [$packageAmount, $included] = [$quote->packageAmount, $rateCode->package?->is_included_in_rate ? $quote->packageAmount : 0];
            if ((int) $packageId !== (int) $rateCode->package_id) {
                $package = $packageId ? ($packages[$packageId] ?? null) : null;
                $packageAmount = $package ? PackagePosting::value($package->elements, (int) $reservation->adults, $children, $reservation->currency_code,
                    (int) $reservation->property_id, $date) ?? 0.0 : 0.0;
                $included = $package?->is_included_in_rate ? $packageAmount : 0;
            }
            // HATA-115: pansiyonun yazma ritmi dışındaki gecede pansiyon payı yok (gece fiyatının tamamı oda geliri)
            $nightBoard = $packageId ? ($packages[$packageId] ?? ((int) $packageId === (int) $rateCode->package_id ? $rateCode->package : null)) : null;
            if ($nightBoard && ($nightBoard->posting_rhythm ?? 'every_night') !== 'every_night' && ! PackagePosting::applies($nightBoard, $reservation, $date)) {
                [$packageAmount, $included] = [0.0, 0];
            }
            if ($shared && (float) $included > (float) $amount) {   // gece kapanışı da pansiyonu gece tutarına oranlar (HATA-93)
                $packageAmount = $included = (float) $amount;
            }
            // HATA-93: kartta girilen elle fiyat fiyata dahil pansiyon payının altına inemez (oda payı eksi olurdu)
            if ($source === 'card' && (float) $amount < (float) $included - 0.005) {
                throw new ReservationException(__('pms.nprice.err_below_package', ['date' => $day->format('d.m.Y'), 'amount' => number_format((float) $included, 2, ',', '.')]));
            }
            // HATA-100: elle fiyatlı gecede (gece / sabit / eski PMS fiyatı) pansiyon payı artıp gece fiyatını aşarsa işlem durur; kullanıcı önce
            // gece fiyatını düzeltir. Eşitleme (eski PMS ana kaynak) etkilenmez.
            if ($source !== null && $source !== 'card' && isset($meta[$date]['included']) && ! SyncContext::syncing()
                && (float) $amount < (float) $included - 0.005 && (float) $included > (float) $meta[$date]['included'] + 0.005) {
                $belowPackage[] = __('pms.nprice.below_package_item', ['date' => $day->format('d.m.Y'), 'amount' => number_format((float) $amount, 2, ',', '.'),
                    'package' => number_format((float) $included, 2, ',', '.')]);
            }
            $promoDiscount = $promoPlan && $source === null && $blockRate === null ? app(PromotionService::class)->discount($promoPlan, $date, (float) $amount, (float) $included) : 0.0;
            if ($promoDiscount > 0) {
                $amount = round((float) $amount - $promoDiscount, 2);
                $net = $this->taxes->split($rateCode->roomTransactionCode, (float) $amount, $day)['net'];
            }
            $attributes = [
                'reservation_id' => $reservation->id, 'property_id' => $reservation->property_id, 'stay_date' => $day->toDateString(),
                'room_type_id' => $reservation->room_type_id, 'charge_room_type_id' => $reservation->charge_room_type_id, 'room_id' => $reservation->room_id,
                'rate_code_id' => $rateCode->id, 'package_id' => $packageId, 'adults' => $reservation->adults, 'children' => $children,
                'free_children' => (int) $reservation->free_children, ...ChildCategories::columns($bands),
                'amount' => $amount, 'net_amount' => $net, 'package_amount' => $packageAmount, 'package_included_amount' => $included,
                'manual_amount' => $override, 'is_overridden' => $override !== null, 'override_source' => $source, 'override_reason_code_id' => $reason,
                'currency_code' => $reservation->currency_code, 'market_segment_id' => $reservation->market_segment_id,
                'is_complimentary' => (bool) $reservation->is_complimentary, 'is_house_use' => (bool) $reservation->is_house_use,
            ];
            if ($old = $revive[$date] ?? null) {
                // HATA-150: yalnız RS PMS'in kendi promosyon satırı yenilenir; Fidelio satırı (legacy_system) işaretiyle (removed_at) olduğu gibi kalır
                DB::table('pms_reservation_night_promotions')->where('reservation_night_id', $old->id)->whereNull('legacy_system')->delete();
                $old->update($attributes + $this->staleForeign($old, $attributes) + ['status' => 'expected', 'posted_posting_id' => null]);
                $night = $old;
                $replaced = array_diff($replaced, [(int) $old->id]);
            } else {
                $night = ReservationNight::create($attributes);
            }
            if ($promoDiscount > 0) {
                $promoRows[] = ['reservation_night_id' => $night->id, 'promotion_id' => $promoPlan['promo']->id, 'amount' => $promoDiscount];
            }
        }
        if ($belowPackage) {
            throw new ReservationException(__('pms.nprice.err_package_over', ['list' => implode('; ', $belowPackage)]));
        }
        if ($promoRows) {
            DB::table('pms_reservation_night_promotions')->insert($promoRows);
        }
        $this->discardNights($reservation, array_values($replaced));

        $this->refreshTotals($reservation);
        if (! SyncContext::syncing()) {
            array_push($this->warnings, ...PackagePosting::warnings($reservation));   // HATA-159: paket gece fiyatının tamamını alıyor
        }
    }

    /**
     * Kılavuzun iki Spread tanımı birlikte (Reservation Manual 8.9, s. 233, 240, 241): payı bölünen tutar kaydın kendi hesaplanan fiyatıdır; 0
     * yetişkinli kaydın kendi fiyatı olmadığından odayı ödeyen yetişkinli kayıtların fiyatından eşit pay alır (2 + 0 yetişkin: iki kayıt da çift
     * fiyatın yarısı). Yetişkinli kayıt birden çoksa fiyatlarının ortalaması bölünür; 0 yetişkinli kaydın çocuk tutarı odaya eklenir. Böylece
     * 0 yetişkinli kayıt eklenince odanın toplamı değişmez. Elle girilmiş fiyat seçim yapılırken bölünür (spreadEntered).
     *
     * @param  array<int, array<string, mixed>>  $others  ShareRate::others'ın o geceki kayıtları
     */
    private function shareBase(Reservation $reservation, float $own, CarbonImmutable $day, array $others): float
    {
        $self = (int) $reservation->adults === 0;
        if (! $self && ! array_filter($others, fn ($o) => $o['adults'] === 0)) {
            return $own;
        }
        $rooms = $self ? 0.0 : $own;
        $children = $self ? $own : 0.0;
        $payers = $self ? 0 : 1;
        foreach ($others as $o) {
            $payers += $o['adults'] > 0 && $self ? 1 : 0;
            if (($o['adults'] > 0 && ! $self) || ($o['adults'] === 0 && array_sum($o['bands']) === 0)) {
                continue;
            }
            $price = $this->sharerPrice($reservation, $o, $day);
            $o['adults'] > 0 ? $rooms += $price : $children += $price;
        }

        return round(($payers > 0 ? $rooms / $payers : 0.0) + $children, 2);
    }

    /**
     * Suite8 "spread the entered price among all" (s. 241): Fiyat bölüşülür seçilince, 0 yetişkinli paylaşanı olan gecede ödeyen kayıtların fiyatı
     * elle girilmişse girilen toplam kayıtlara eşit bölünür ve elle fiyat olarak kalır (kaynak ve neden korunur). Toplam değişmediğinden yeniden
     * uygulanması da aynı sonucu verir. Yazılmış gece ve bir ödeyeni fiyat kodundan gelen gece bölünmez.
     */
    private function spreadEntered(Collection $members): void
    {
        $open = $members->whereIn('status', ['confirmed', 'tentative', 'in_house']);
        $ids = $open->pluck('id')->all();
        $bd = Property::query()->findOrFail($members->first()->property_id)->current_business_date->toDateString();
        $byDate = ReservationNight::query()->whereIn('reservation_id', $ids)->where('status', '<>', 'cancelled')->where('stay_date', '>=', $bd)->orderBy('reservation_id')->get()
            ->groupBy(fn ($n) => $n->stay_date->toDateString());
        $old = $new = [];
        foreach ($byDate as $date => $nights) {
            $payers = $nights->filter(fn ($n) => (int) $n->adults > 0);
            $entered = $nights->where('is_overridden', true);
            if ($nights->count() < 2 || $payers->isEmpty() || $payers->count() === $nights->count() || $payers->contains(fn ($n) => ! $n->is_overridden)
                || $nights->contains(fn ($n) => $n->status !== 'expected') || $nights->pluck('currency_code')->unique()->count() > 1) {
                continue;
            }
            $total = round((float) $entered->sum(fn ($n) => (float) $n->amount), 2);
            $source = $payers->first();
            $modes = $nights->mapWithKeys(fn ($n) => [(int) $n->reservation_id => ShareRate::SPLIT])->all();
            foreach ($nights as $night) {
                $id = (int) $night->reservation_id;
                $amount = ShareRate::portion(ShareRate::SPLIT, $id, array_diff_key($modes, [$id => 1]), $total);
                if ($night->is_overridden && round((float) $night->amount, 2) === $amount) {
                    continue;
                }
                $code = RateCode::query()->with('roomTransactionCode')->findOrFail($night->rate_code_id);
                $old[$id][$date] = round((float) $night->amount, 2);
                $new[$id][$date] = $amount;
                $values = ['amount' => $amount, 'net_amount' => $this->taxes->split($code->roomTransactionCode, $amount, CarbonImmutable::parse($date))['net'], 'manual_amount' => $amount,
                    'is_overridden' => true, 'override_source' => $source->override_source, 'override_reason_code_id' => $source->override_reason_code_id, 'currency_code' => $night->currency_code]
                    + ((float) $night->package_included_amount > $amount ? ['package_amount' => $amount, 'package_included_amount' => $amount]
                        : ['package_amount' => $night->package_amount, 'package_included_amount' => $night->package_included_amount]);
                DB::table('pms_reservation_night_promotions')->where('reservation_night_id', $night->id)->whereNull('legacy_system')->delete();
                $night->update($values + $this->staleForeign($night, $values));
            }
        }
        foreach ($new as $id => $amounts) {
            $m = $members->firstWhere('id', $id)->fresh();
            if ($m->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $m->property_id, min(array_keys($amounts)), max(array_keys($amounts)));   // FD-3
            }
            $this->refreshTotals($m);
            Audit::record('reservation', $id, 'share_price_changed', $old[$id], $amounts, null, (int) $m->property_id);
            app(DepositPolicyService::class)->sync($m->fresh());
        }
    }

    /**
     * Başka paylaşanın o geceki hesaplanan fiyatı (blok gece fiyatı ya da fiyat kodu), bu rezervasyonun dövizinde. Dövizler farklıysa her kaydın
     * kendi sözleşme kuruyla çevrilir (ContractExchangeRate): folyoya yazılırken de o kur kullanılır, günün kuru değil.
     */
    private function sharerPrice(Reservation $reservation, array $other, CarbonImmutable $day): float
    {
        $rate = RateCode::query()->findOrFail($other['rate_code_id']);
        $amount = $other['block_id'] && $other['uses_block_rate'] && $other['adults'] > 0 ? DB::table('pms_block_inventory')->where('block_id', $other['block_id'])
            ->where('room_type_id', $other['room_type_id'])->whereDate('date', $day->toDateString())->value('rate_override') : null;
        $amount ??= $this->rates->quote($rate, (int) $other['charge_room_type_id'], $day, $other['adults'], $other['bands'], $other['extra_beds'], 0,
            $other['room_id'] ? Room::query()->whereKey($other['room_id'])->value('number') : null, true)->amount;
        if ($amount === null) {
            throw new ReservationException(__('pms.err.no_rate', ['rate' => $rate->code, 'date' => $day->format('d.m.Y')]));
        }
        if ($other['currency_code'] === $reservation->currency_code) {
            return (float) $amount;
        }
        $date = $day->toDateString();
        $own = fn (Reservation $r) => ContractExchangeRate::rate($r, $r->currency_code, $date, $r->activeNights()->whereDate('stay_date', $date)->first()
            ?? (object) ['stay_date' => $date, 'currency_code' => $r->currency_code]);
        try {
            return PackagePosting::convert((float) $amount, $other['currency_code'], $reservation->currency_code, (int) $reservation->property_id, $date,
                $own($reservation), $own(Reservation::query()->findOrFail($other['id'])))[0];
        } catch (PostingException $e) {
            throw new ReservationException($e->getMessage());
        }
    }

    /** Fiyatı seçilmiş (kişi başına hesaplanmayan) paylaşımda 0 yetişkinli kayıt var mı: payı öbür kaydın fiyatına bağlıdır. */
    private function zeroSharer(Reservation $reservation): bool
    {
        return $reservation->share_group_id && $reservation->share_rate_mode && ! $reservation->share_rate_together
            && Reservation::query()->where('share_group_id', $reservation->share_group_id)->where('adults', 0)->exists();
    }

    /** 0 yetişkinli paylaşanı olan odada bir kaydın fiyatı (kişi, fiyat kodu, blok fiyatı) değişince öbürlerinin payı yenilenir. */
    private function repriceZeroShare(Reservation $reservation): void
    {
        if (! $reservation->share_group_id || SyncContext::syncing()) {
            return;
        }
        $members = Reservation::query()->where('share_group_id', $reservation->share_group_id)->orderBy('id')->get();
        if ($members->contains(fn ($m) => $m->share_rate_mode && ! $m->share_rate_together)) {
            $this->repriceShared($members->where('id', '<>', $reservation->id), $this->sharedDates($members), false);
        }
    }

    /** Suite8: 0 yetişkin yalnız paylaşımda, odada en az bir yetişkinli açık kayıt varken girilir (eşitleme kaynağı olduğu gibi yansıtır). */
    private function assertZeroAdultsAllowed(Reservation $reservation): void
    {
        if (! SyncContext::syncing() && ! ($reservation->share_group_id && Reservation::query()->where('share_group_id', $reservation->share_group_id)
            ->where('id', '<>', $reservation->id)->whereIn('status', ['confirmed', 'tentative', 'waitlist', 'in_house'])->where('adults', '>', 0)->exists())) {
            throw new ReservationException(__('pms.share.err_zero_adults'));
        }
    }

    /** 0 yetişkinli paylaşan bir gece odada yetişkinsiz kalırsa (öbürü iptal, kısaldı, çıktı) gece 0 fiyatlanır: resepsiyon uyarılır. */
    private function warnNoAdults(Reservation $reservation): void
    {
        if (SyncContext::syncing()) {
            return;
        }
        unset($this->warnings[$key = 'share-adults-'.$reservation->share_group_id]);
        $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
        $dates = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.share_group_id', $reservation->share_group_id)->whereIn('r.status', ['confirmed', 'tentative', 'in_house'])->where('n.status', 'expected')
            ->where('n.stay_date', '>=', $bd)->groupBy('n.stay_date')->havingRaw('SUM(n.adults) = 0')->orderBy('n.stay_date')->pluck('n.stay_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->format('d.m.Y'))->all();
        if ($dates) {
            $this->warnings[$key] = __('pms.share.warn_no_adults', ['dates' => implode(', ', array_slice($dates, 0, 3)).(count($dates) > 3 ? ' … '.end($dates) : '')]);
        }
    }

    /** Rezervasyondaki oda ve pansiyon toplamı = iptal olmayan gecelerin toplamı. */
    private function refreshTotals(Reservation $reservation): void
    {
        $active = fn () => $reservation->nightRows()->where('status', '<>', 'cancelled');
        $reservation->update(['total_room_amount' => (float) $active()->sum('amount'), 'total_package_amount' => (float) $active()->sum('package_amount')]);
    }

    /**
     * Sabit fiyatlı rezervasyon uzatılınca (SORU-2, otel kararı): yeni hafta içi gece, konaklamanın son hafta içi gecesinin elle fiyatını;
     * yeni hafta sonu gecesi son hafta sonu gecesinin elle fiyatını, yoksa fiyat kodunun o tarihteki hafta sonu fiyatını (listede yer almaz,
     * fiyat kodundan hesaplanır), o da yoksa elle fiyatı alır. Hafta sonu günleri fiyat kodunun tanımıdır. Fiyat kodunda o tarihe fiyat
     * olmasa da uzatma yapılır.
     *
     * @param  Collection<string, ReservationNight>  $kept  tarih => elle fiyatlı gece
     * @param  list<string>  $oldDates  değişiklikten önceki gecelerin tarihleri
     * @return array<string, float> yeni tarih => fiyat
     */
    private function fixedPriceForNewNights(Reservation $reservation, $kept, CarbonImmutable $from, CarbonImmutable $to, array $oldDates): array
    {
        $rateCode = RateCode::query()->findOrFail($reservation->rate_code_id);
        $weekend = fn (CarbonImmutable $d) => ((int) $rateCode->weekend_days & (1 << ($d->dayOfWeekIso - 1))) !== 0;
        $sorted = $kept->sortKeys();
        $lastWeekday = $sorted->filter(fn ($n, $d) => ! $weekend(CarbonImmutable::parse($d)))->last();
        $lastWeekend = $sorted->filter(fn ($n, $d) => $weekend(CarbonImmutable::parse($d)))->last();
        $fallback = (float) ($lastWeekday ?? $sorted->last())->amount;
        // HATA-92: eski konaklamanın geceleri (silinmeden önce okunur) yeni gece sayılmaz
        // nights:all — HATA-92: var olan her tarih (iptal gece dahil) yeni gece sayılmaz
        $existing = array_merge($oldDates, $reservation->nightRows()->pluck('stay_date')->map(fn ($d) => $d->toDateString())->all());
        $bands = $reservation->childBands();
        $prices = [];
        for ($d = $from; $d->lt($to); $d = $d->addDay()) {
            $date = $d->toDateString();
            if (isset($kept[$date]) || in_array($date, $existing, true)) {
                continue;
            }
            if (! $weekend($d)) {
                $prices[$date] = $fallback;
            } elseif ($lastWeekend) {
                $prices[$date] = (float) $lastWeekend->amount;
            } else {
                $quote = $this->rates->quote($rateCode, (int) $reservation->charge_room_type_id, $d, (int) $reservation->adults, $bands, (int) $reservation->extra_beds);
                $row = $quote->rateAmountId ? DB::table('pms_rate_amounts')->where('id', $quote->rateAmountId)->first() : null;
                $hasWeekendPrice = $row && collect(['weekend_price_default', 'weekend_price_1', 'weekend_price_2', 'weekend_price_3', 'weekend_price_4'])
                    ->contains(fn ($c) => $row->{$c} !== null);
                if (! $hasWeekendPrice || $quote->amount === null) {
                    $prices[$date] = $fallback;
                }
            }
        }

        return $prices;
    }

    /**
     * Gecelerin pansiyonu (tarih => package_id), geceler yeniden kurulmadan önce — Multiboard'da elle değiştirilmiş pansiyon korunur.
     *
     * @return array<string, int> pansiyonsuz (NULL) geceler listede yoktur, fiyat kodunun pansiyonunu alır
     */
    private function nightBoards(Reservation $reservation, bool $withCancelled = false): array
    {
        return $reservation->nightRows()->when(! $withCancelled, fn ($q) => $q->where('status', '<>', 'cancelled'))->get(['stay_date', 'package_id'])
            ->filter(fn ($n) => $n->package_id !== null)->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => (int) $n->package_id])->all();
    }

    /**
     * HATA-114 (Suite8): odası atanmış rezervasyonun (içerideki dahil) uzatılan / taşınan yeni gecelerinde oda başka (paylaşım dışı) etkin
     * rezervasyonda ise işlem reddedilir; iki rezervasyon aynı odayı tutamaz. Kullanıcı önce oda değiştirir. Eski PMS eşitlemesinde
     * (kaynak ana) denetlenmez. Oda yeni gecelerden birinde arızalıysa (OOO) da reddedilir. Çağıran oda satırını kilitlemiştir.
     *
     * @param  list<string>  $oldDates  değişiklikten önceki gece tarihleri (bunlar denetlenmez)
     * @param  ?string  $today  verilirse arıza bu gün için de denetlenir (çıkışı geri alınan misafir bugün odaya döner)
     */
    private function assertRoomFreeOn(Reservation $reservation, array $oldDates, ?string $today = null): void
    {
        if (! $reservation->room_id || SyncContext::syncing()) {
            return;
        }
        $new = $reservation->activeNights()->pluck('stay_date')->map(fn ($d) => $d->toDateString())->diff($oldDates)->values()->all();
        foreach (array_unique(array_filter([...$new, $today])) as $date) {
            if (DB::table('pms_room_outages')->where('room_id', $reservation->room_id)->where('type', 'ooo')->whereNull('released_at')
                ->where('date_from', '<=', $date)->where('date_to', '>', $date)->exists()) {
                throw new ReservationException(__('pms.err.room_ooo_on', ['room' => Room::query()->whereKey($reservation->room_id)->value('number'),
                    'date' => CarbonImmutable::parse($date)->format('d.m.Y')]));
            }
        }
        if (! $new) {
            return;
        }
        $clash = ReservationNight::query()->active()->where('room_id', $reservation->room_id)->where('reservation_id', '<>', $reservation->id)->whereIn('stay_date', $new)
            ->whereHas('reservation', fn ($q) => $q->whereIn('status', ['confirmed', 'in_house', 'tentative'])
                ->when($reservation->share_group_id, fn ($w) => $w->where(fn ($x) => $x->whereNull('share_group_id')->orWhere('share_group_id', '<>', $reservation->share_group_id))))
            ->with('reservation:id,confirmation_number')->orderBy('stay_date')->first();
        if ($clash) {
            throw new ReservationException(__('pms.err.room_taken_extend', ['room' => Room::query()->whereKey($reservation->room_id)->value('number'),
                'date' => $clash->stay_date->format('d.m.Y'), 'res' => $clash->reservation?->confirmation_number ?: '#'.$clash->reservation_id]));
        }
    }

    private function assertActive(Reservation $reservation): void
    {
        if (in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true)) {
            throw new ReservationException(__('pms.err.closed_reservation', ['status' => __('pms.res.statuses.'.$reservation->status)]));
        }
    }

    /**
     * Blok üyesinin tarihi değişti ya da üye geri geldi (iptal / no-show / erken çıkış geri alma, 2.1): eklenen gecede kota yetmezse ya da gece
     * blok tarihinin dışındaysa uyarır, kaydeder (HATA-149, SORU-42). Tek yer; kotadan alım, kota düşürme ve oda tipi değişikliği reddedilir.
     *
     * @param  list<string>  $oldDates  değişiklikten önceki geceler
     */
    private function recountStay(Reservation $reservation, array $oldDates): void
    {
        if ($reservation->block_id && ! $reservation->is_day_use) {
            $added = $reservation->activeNights()->pluck('stay_date')->map(fn ($d) => $d->toDateString())->reject(fn ($d) => in_array($d, $oldDates, true))->sort()->values()->all();
            array_push($this->warnings, ...BlockService::recountStay($reservation, $added));
        }
    }

    /**
     * Müsaitliği yeniler. Blok üyesinde önce bloğun "alınan" sayısı yeniden sayılır (Suite8: iptal, no-show, kısaltma, oda tipi değişikliği
     * hemen kotaya yansır; oda bloğa döner) ve bütün oda tipleri yenilenir — kalan kota başka tipte de değişmiş olabilir.
     */
    private function refreshAvailability(Reservation $reservation, $from, $to, ?int $previousRoomTypeId = null, ?int $previousBlockId = null): void
    {
        $blockIds = array_unique(array_filter([(int) $reservation->block_id, (int) $previousBlockId]));
        foreach ($blockIds as $blockId) {
            BlockService::recount($blockId);
        }
        $type = $blockIds || ($previousRoomTypeId && $previousRoomTypeId !== (int) $reservation->room_type_id) ? null : (int) $reservation->room_type_id;
        $this->availability->rebuild($reservation->property_id, CarbonImmutable::parse($from), CarbonImmutable::parse($to), $type);
    }

    /**
     * Paylaşımlı oda (Fidelio Share): iki rezervasyon aynı odada kalır. Tarihleri çakışmalı ve ikisi de açık (beklenen / içeride) olmalı.
     * Ortak share_group_id alırlar; birinin odası varsa diğerine de o oda atanır. Müsaitlik ve doluluk raporlarında grup tek oda sayılır.
     *
     * @param  ?string  $price  SORU-49 (Suite8 Shares → Price): own = herkes kendi fiyatı, split = bölüşülür, full = tam fiyat $reservation'da.
     *                          Verilmezse grubun seçimi sürer; seçim yoksa fiyatlar değişmez (kılavuzun varsayılanı).
     * @param  bool  $master  Suite8 Master / Slave: $reservation asıl (master), diğerleri slave olur. false: bağımsız paylaşım (varsayılan); var
     *                        olan master / slave gruba katılan kayıt slave olur.
     */
    public function share(Reservation $reservation, Reservation $partner, ?int $userId = null, ?string $price = null, bool $master = false): void
    {
        DB::transaction(function () use ($reservation, $partner, $userId, $price, $master) {
            $this->lockForWrite([$reservation, $partner], [$reservation->room_id, $partner->room_id]);
            foreach ([$reservation, $partner] as $r) {
                if (! in_array($r->status, ['confirmed', 'tentative', 'waitlist', 'in_house'], true)) {
                    throw new ReservationException(__('pms.share.err_status', ['no' => $r->confirmation_number]));
                }
            }
            if ((int) $reservation->id === (int) $partner->id || (int) $reservation->property_id !== (int) $partner->property_id) {
                throw new ReservationException(__('pms.share.err_self'));
            }
            if ($reservation->arrival_date->gte($partner->departure_date) || $partner->arrival_date->gte($reservation->departure_date)) {
                throw new ReservationException(__('pms.share.err_dates'));
            }
            $group = $reservation->share_group_id ?: ($partner->share_group_id ?: min($reservation->id, $partner->id));
            $members = Reservation::query()->whereIn('share_group_id', array_filter([$reservation->share_group_id, $partner->share_group_id]))->pluck('id')
                ->push($reservation->id, $partner->id)->unique();
            // Farklı odalarda içerideki misafirler paylaşamaz: iki oda dolu kalır ama biri satılabilir görünürdü. Önce oda değiştirilir.
            $occupied = Reservation::query()->whereIn('id', $members)->where('status', 'in_house')->whereNotNull('room_id')->orderBy('id')->get(['id', 'room_id']);
            if ($occupied->pluck('room_id')->unique()->count() > 1) {
                throw new ReservationException(__('pms.share.err_in_house_rooms', ['rooms' => Room::query()->whereIn('id', $occupied->pluck('room_id'))->orderBy('number')->pluck('number')->implode(', ')]));
            }
            $this->auditShare(Reservation::query()->whereIn('id', $members)->where(fn ($q) => $q->whereNull('share_group_id')->orWhere('share_group_id', '<>', $group))
                ->pluck('share_group_id', 'id')->all(), $group, (int) $reservation->property_id);
            Reservation::query()->whereIn('id', $members)->update(['share_group_id' => $group, 'updated_by' => $userId]);

            // Oda: odası olanın odası diğerine de atanır (paylaşım grubu çakışma sayılmaz); içerideki misafir varsa onun odası
            $withRoom = $occupied->isNotEmpty() ? Reservation::query()->findOrFail($occupied->first()->id) : ($reservation->fresh()->room_id ? $reservation->fresh() : ($partner->fresh()->room_id ? $partner->fresh() : null));
            if ($withRoom) {
                foreach (Reservation::query()->whereIn('id', $members)->where('id', '<>', $withRoom->id)->get() as $m) {
                    if ((int) $m->room_id !== (int) $withRoom->room_id && $m->status !== 'in_house') {
                        $this->assignRoom($m, Room::query()->findOrFail($withRoom->room_id), $userId, changeType: true);   // HATA-140: paylaşımcı odanın tipini alır
                    }
                }
            }
            foreach (Reservation::query()->whereIn('id', $members)->get() as $m) {
                $this->refreshAvailability($m, $m->arrival_date->toImmutable(), $m->departure_date->toImmutable());
            }
            $masterId = $master ? (int) $reservation->id : (int) (Reservation::query()->where('share_group_id', $group)->where('share_role', 'master')
                ->orderByRaw('CASE WHEN id IN (?, ?) THEN 0 ELSE 1 END', [$reservation->id, $partner->id])->orderBy('id')->value('id') ?? 0);
            if ($masterId) {
                $this->applyShareRoles((int) $group, $masterId, $userId);
            }
            $this->setShareRate($reservation->fresh(), $price, $userId);
            $this->warnShareCapacity($reservation->fresh(), true);
        });
    }

    /**
     * "Yeni rezervasyonla paylaş" konaklaması: kopya, asıl kaydın kalan geceleridir (içerideki misafirde bugünden).
     *
     * @return array{CarbonImmutable, CarbonImmutable} [geliş, çıkış]
     */
    public function newSharerStay(Reservation $original): array
    {
        if (! in_array($original->status, ['confirmed', 'tentative', 'waitlist', 'in_house'], true)) {
            throw new ReservationException(__('pms.share.err_status', ['no' => $original->confirmation_number]));
        }
        [$from, $to] = [$original->arrival_date->toImmutable(), $original->departure_date->toImmutable()];
        if ($original->status === 'in_house') {
            $from = $from->max(Property::query()->findOrFail($original->property_id)->current_business_date->toImmutable());
        }
        if ($original->is_day_use || $to->lte($from)) {
            throw new ReservationException(__('pms.share.err_new_stay', ['no' => $original->confirmation_number]));
        }

        return [$from, $to];
    }

    /**
     * Suite8 "Share with new reservation" (Reservation Manual 8.9, s. 234): asıl kaydın kopyası başka misafirle açılır ve aynı işlemde
     * paylaştırılır; biri olmazsa hiçbiri yazılmaz. Kılavuz: "a copy of the original reservation is created". Hep kopyalanan: tarih, oda, oda
     * tipi, fiyat kodu, durum, blok, pazar / kaynak kodları, firma / acenta, garanti türü, ücretsiz / otel kullanımı, kur yenileme ayarı.
     * $copy ile: elle fiyat, promosyon, paketler (gecelerin pansiyonu dahil), sabit ücretler; çocuk ve ek yatak yalnız istenirse (kişiler,
     * ekranda sorulan yetişkin gibi, iki kez sayılmasın). 0 yetişkinli kopyaya elle fiyat geçmez (s. 233: "the RATE AMOUNT will default to
     * zero"), paylaşım fiyatı seçilmiş odada da (payı odanın fiyatından gelir). Kopyalanmayan: kart ve notlar (kılavuzun Add On istisnası),
     * depozito, kredi limiti, ek misafir. Kopya paylaşım grubunda doğar: overbooking, blok kotası ve müsaitlik ikinci oda saymaz.
     *
     * @param  bool  $master  asıl kayıt master, yeni kayıt slave olur; false: bağımsız (grup zaten master / slave ise yeni kayıt slave olur)
     * @param  list<string>  $copy  SHARE_COPY içinden
     */
    public function shareWithNew(Reservation $original, int $profileId, int $adults, bool $master = false, ?int $userId = null, array $copy = self::SHARE_COPY_DEFAULT): Reservation
    {
        return DB::transaction(function () use ($original, $profileId, $adults, $master, $userId, $copy) {
            $this->lockForWrite($original);
            [$from, $to] = $this->newSharerStay($original);
            if (! $original->share_group_id) {   // önce asıl kayıt gruba girer: kopyanın geceleri yazılırken oda zaten tektir
                $this->auditShare([$original->id => null], (int) $original->id, (int) $original->property_id);
                Reservation::query()->whereKey($original->id)->update(['share_group_id' => $original->id, 'updated_by' => $userId]);
                $original->refresh();
            }

            // Kopya asıl kaydın tuttuğu odadadır, müsaitliği değiştirmez: dolu ya da fazla satılmış gecede de açılır
            return BookingRules::heldByBlock(function () use ($original, $profileId, $adults, $master, $userId, $from, $to, $copy) {
                $new = $this->create([
                    ...$original->only(['property_id', 'status', 'share_group_id', 'option_date', 'room_type_id', 'charge_room_type_id', 'rate_code_id', 'block_id', 'uses_block_rate',
                        'reservation_type_id', 'market_segment_id', 'source_code_id', 'channel_code_id', 'company_profile_id', 'agent_profile_id', 'source_profile_id',
                        'group_profile_id', 'guarantee_type', 'room_charges_allowed', 'is_complimentary', 'is_house_use',
                        'fx_refresh_at_check_in', 'fx_refresh_method', 'fx_refresh_value', 'fx_refresh_day']),
                    ...(in_array('promotion', $copy, true) && $original->promotion_id ? ['promotion_id' => (int) $original->promotion_id] : []),
                    ...(in_array('children', $copy, true) ? ['child_bands' => $original->childBands(), 'extra_beds' => (int) $original->extra_beds] : []),
                    'status' => $original->status === 'in_house' ? 'confirmed' : $original->status,
                    'profile_id' => $profileId, 'adults' => $adults, 'arrival_date' => $from->toDateString(), 'departure_date' => $to->toDateString(),
                    'copy_nights' => $nights = $this->copyNights($original, $adults, $from, $copy),
                    'is_rate_overridden' => $nights['prices'] !== [],
                ], $userId);
                if ($adults === 0) {
                    $this->assertZeroAdultsAllowed($new);
                }
                $this->copyCharges($original, $new, $copy, $userId);
                $this->share($original, $new, $userId, null, $master);

                return $new->fresh();
            });
        }, 3);
    }

    /**
     * "Yeni rezervasyonla paylaş": asıl kaydın kopyaya geçen gece fiyatları ve pansiyonları (buildNights'ın alanlarıyla).
     *
     * @return array{prices: array<string, float>, boards: array<string, int>, meta: array<string, array{source: ?string, reason: ?int}>}
     */
    private function copyNights(Reservation $original, int $adults, CarbonImmutable $from, array $copy): array
    {
        $rest = fn (array $rows) => array_filter($rows, fn ($date) => $date >= $from->toDateString(), ARRAY_FILTER_USE_KEY);
        // Elle fiyat gecenin dövizindedir: yalnız kopyayla aynı fiyat kodundaki geceler
        $prices = in_array('manual_price', $copy, true) && $adults > 0 && ! $original->share_rate_mode
            ? $rest($original->activeNights()->where('is_overridden', true)->where('rate_code_id', $original->rate_code_id)
                ->where('currency_code', $original->currency_code)->get()->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => (float) $n->amount])->all()) : [];

        return ['prices' => $prices, 'boards' => in_array('packages', $copy, true) ? $rest($this->nightBoards($original)) : [],
            'meta' => array_intersect_key($this->overrideMeta($original), $prices)];
    }

    /** "Yeni rezervasyonla paylaş": ek paketler ve sabit ücretler (kalan geceler; geçmişte bir kez yazılan yeniden yazılmaz). */
    private function copyCharges(Reservation $original, Reservation $new, array $copy, ?int $userId): void
    {
        $from = $new->arrival_date->toDateString();
        $last = CarbonImmutable::parse($new->departure_date)->subDay()->toDateString();
        if (in_array('packages', $copy, true)) {
            foreach (DB::table('pms_reservation_packages as rp')->join('pms_packages as p', 'p.id', '=', 'rp.package_id')->where('rp.reservation_id', $original->id)
                ->orderBy('rp.id')->get(['rp.*', 'p.posting_rhythm']) as $row) {
                [$start, $end] = [substr((string) $row->date_from, 0, 10), substr((string) $row->date_to, 0, 10)];
                $past = ($row->posting_rhythm === 'once' && $start < $from) || ($row->posting_rhythm === 'arrival' && $original->arrival_date->toDateString() < $from);
                if ($past || $end < $from || $start > $last) {
                    continue;
                }
                DB::table('pms_reservation_packages')->insert(['reservation_id' => $new->id, 'package_id' => $row->package_id, 'quantity' => $row->quantity,
                    'date_from' => max($start, $from), 'date_to' => min($end, $last), 'amount_override' => $row->amount_override, 'currency_code' => $row->currency_code,
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }
        if (in_array('fixed_charges', $copy, true)) {
            foreach (DB::table('pms_fixed_charges')->where('reservation_id', $original->id)->orderBy('id')->get() as $row) {
                [$start, $end] = [CarbonImmutable::parse($row->date_from), min(substr((string) $row->date_to, 0, 10), $last)];
                while ($row->frequency !== 'once' && $start->toDateString() < $from) {   // haftalık ücretin günü korunur
                    $start = $start->addDays($row->frequency === 'weekly' ? 7 : 1);
                }
                if ($start->toDateString() < $from || $start->toDateString() > $end) {
                    continue;
                }
                app(FixedChargeService::class)->add($new, ['date_from' => $start->toDateString(), 'date_to' => $end]
                    + array_intersect_key((array) $row, array_flip(['transaction_code_id', 'description', 'quantity', 'amount', 'frequency', 'folio_window', 'currency_code'])));
            }
        }
        app(DepositPolicyService::class)->sync($new->fresh(), $userId);
    }

    /**
     * Ekranın kopya seçenekleri: asıl kayıtta bulunanlar (SHARE_COPY sırasıyla).
     *
     * @return list<string>
     */
    public function shareCopyChoices(Reservation $original): array
    {
        $has = ['manual_price' => ! $original->share_rate_mode && $original->activeNights()->where('is_overridden', true)->exists(),
            'promotion' => $original->promotion_id && ReservationOptions::get((int) $original->property_id)['calculate_rate_promotions'],
            'packages' => DB::table('pms_reservation_packages')->where('reservation_id', $original->id)->exists()
                || DB::table('pms_reservation_nights as n')->join('pms_rate_codes as c', 'c.id', '=', 'n.rate_code_id')->where('n.reservation_id', $original->id)->where('n.status', '<>', 'cancelled')
                    ->whereRaw('COALESCE(n.package_id, 0) <> COALESCE(c.package_id, 0)')->exists(),   // geceye göre değiştirilmiş pansiyon
            'fixed_charges' => DB::table('pms_fixed_charges')->where('reservation_id', $original->id)->exists(),
            'children' => array_sum($original->childBands()) + (int) $original->extra_beds > 0];

        return array_values(array_filter(self::SHARE_COPY, fn ($k) => $has[$k]));
    }

    /** Suite8 Master Share / Independent Share: kurulmuş paylaşımda bu kayıt asıl olur (diğerleri slave) ya da grup bağımsız paylaşıma döner. */
    public function changeShareRole(Reservation $reservation, bool $master, ?int $userId = null): void
    {
        DB::transaction(function () use ($reservation, $master, $userId) {
            $this->lockForWrite($reservation);
            $this->assertActive($reservation);
            if (! $reservation->share_group_id) {
                throw new ReservationException(__('pms.share.err_not_shared'));
            }
            $this->applyShareRoles((int) $reservation->share_group_id, $master ? (int) $reservation->id : null, $userId);
        });
    }

    /**
     * Grubun rollerini ve slave'lerden master'a kendiliğinden kurulan fatura talimatını yazar ($masterId null: bağımsız, talimat kalkar).
     * Elle girilmiş talimatlara dokunulmaz; yazılmış harcamalar taşınmaz.
     */
    private function applyShareRoles(int $group, ?int $masterId, ?int $userId): void
    {
        $members = Reservation::query()->where('share_group_id', $group)->orderBy('id')->get();
        DB::table('pms_routing_rules')->whereIn('source_reservation_id', $members->pluck('id'))->where('is_share', true)->where('is_active', true)
            ->when($masterId, fn ($q) => $q->where(fn ($w) => $w->where('source_reservation_id', $masterId)->orWhere('target_reservation_id', '<>', $masterId)))
            ->update(['is_active' => false, 'updated_at' => now()]);
        foreach ($members as $m) {
            $role = $masterId === null ? null : ((int) $m->id === $masterId ? 'master' : 'slave');
            if ($m->share_role !== $role) {
                $m->update(['share_role' => $role, 'updated_by' => $userId]);
            }
            if ($role === 'slave') {
                DB::table('pms_routing_rules')->updateOrInsert(['source_reservation_id' => $m->id, 'is_share' => true, 'target_type' => 'reservation', 'target_reservation_id' => $masterId],
                    ['property_id' => $m->property_id, 'is_active' => true, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /**
     * Suite8 Master / Slave: girişten sonra girişi sorulacak paylaşanlar (bugün gelen, odası atanmış).
     *
     * @return list<array{url: string, label: string}>
     */
    public function sharersToCheckIn(Reservation $reservation): array
    {
        if (! $reservation->share_group_id || ! $reservation->share_role) {
            return [];
        }

        return Reservation::query()->with('profile')->where('share_group_id', $reservation->share_group_id)->whereNotNull('share_role')->where('id', '<>', $reservation->id)
            ->whereIn('status', ['confirmed', 'tentative'])->where('room_id', $reservation->room_id)->whereDate('arrival_date', $reservation->arrival_date->toDateString())
            ->orderBy('id')->get()->map(fn (Reservation $m) => ['url' => route('reservations.check-in', $m), 'label' => trim($m->confirmation_number.' '.$m->profile?->display_name)])->all();
    }

    /**
     * Suite8 Master / Slave: geliş / çıkış değişikliği sorulmadan bütün paylaşanlara uygulanır (değişen uç aynı tarih olur). İçerideki
     * kaydın gelişi değişmez. Bağımsız paylaşımda, eşitlemede ve günübirlik / konaklama karışık odada uygulanmaz.
     */
    private function followMasterDates(Reservation $reservation, $oldFrom, $oldTo, ?int $userId): void
    {
        [$from, $to] = [$reservation->arrival_date, $reservation->departure_date];
        [$fromChanged, $toChanged] = [! $from->isSameDay($oldFrom), ! $to->isSameDay($oldTo)];
        if (! $reservation->share_group_id || ! $reservation->share_role || SyncContext::syncing() || (! $fromChanged && ! $toChanged)) {
            return;
        }
        $fixed = $this->lastFixedExtension;
        foreach (Reservation::query()->where('share_group_id', $reservation->share_group_id)->where('id', '<>', $reservation->id)->whereNotNull('share_role')
            ->where('is_day_use', $reservation->is_day_use)->whereIn('status', ['confirmed', 'tentative', 'waitlist', 'in_house'])->orderBy('id')->get() as $m) {
            $arrival = $fromChanged && $m->status !== 'in_house' ? $from : $m->arrival_date;
            $departure = $toChanged ? $to : $m->departure_date;
            if ($arrival->isSameDay($m->arrival_date) && $departure->isSameDay($m->departure_date)) {
                continue;
            }
            $this->changeDates($m, $arrival->toDateString(), $departure->toDateString(), $userId, shareDates: false);
        }
        $this->lastFixedExtension = $fixed;
    }

    /** SORU-49 (Suite8 Shares → Spread Price / Full Price / Calculated Price): kurulmuş paylaşımın fiyat seçimi değişir. */
    public function changeShareRate(Reservation $reservation, string $price, ?int $userId = null): void
    {
        DB::transaction(function () use ($reservation, $price, $userId) {
            $this->lockForWrite($reservation);
            $this->assertActive($reservation);
            if (! $reservation->share_group_id) {
                throw new ReservationException(__('pms.share.err_not_shared'));
            }
            $this->setShareRate($reservation, $price, $userId);
        });
    }

    /**
     * Grubun fiyat seçimini yazar, yalnız paylaşılan gelmemiş geceleri yeniden fiyatlar. Seçim yoksa ve verilmediyse hiçbir geceye
     * dokunulmaz. Fidelio'dan aktarılan paylaşımda seçim yapılmaz: gece tutarları Fidelio'daki gibi kalır.
     */
    private function setShareRate(Reservation $reservation, ?string $price, ?int $userId): void
    {
        $members = Reservation::query()->where('share_group_id', $reservation->share_group_id)->orderBy('id')->get();
        $had = $members->contains(fn ($m) => $m->share_rate_mode !== null);
        if (! $had && in_array($price, [null, 'own'], true)) {
            return;
        }
        if (in_array($price, [ShareRate::SPLIT, ShareRate::FULL], true) && ShareRate::imported((int) $reservation->property_id, (int) $reservation->share_group_id)) {
            throw new ReservationException(__('pms.share.err_imported'));
        }
        $payer = (int) $reservation->id;
        $spread = $price === ShareRate::SPLIT;
        // SORU-50: ayar seçim yapılırken okunur ve grupta kalır; sonradan değişmesi var olan paylaşımı yeniden hesaplatmaz (kılavuzun notu)
        $together = $price === null ? $members->contains(fn ($m) => $m->share_rate_mode !== null && $m->share_rate_together)
            : $price !== 'own' && ReservationOptions::get((int) $reservation->property_id)['calculate_share_price_together'];
        if ($price === null) {   // yeni katılan, grubun seçimine uyar
            $current = $reservation->share_rate_mode ?? $members->pluck('share_rate_mode')->filter()->first();
            $price = $current === ShareRate::SPLIT ? ShareRate::SPLIT : ShareRate::FULL;
            $payer = $reservation->share_rate_mode === ShareRate::FULL ? $payer : (int) ($members->firstWhere('share_rate_mode', ShareRate::FULL)?->id ?? $members->first()->id);
        }
        foreach ($members as $m) {
            $mode = match ($price) {
                'own' => null, ShareRate::SPLIT => ShareRate::SPLIT, default => (int) $m->id === $payer ? ShareRate::FULL : ShareRate::ZERO
            };
            if ($m->share_rate_mode !== $mode || $m->share_rate_together !== $together) {
                $m->update(['share_rate_mode' => $mode, 'share_rate_together' => $together, 'updated_by' => $userId]);
            }
        }
        if ($spread && ! $together) {
            $this->spreadEntered($members);
        }
        $this->repriceShared($members, $this->sharedDates($members), true);
    }

    /** @return list<string> gruptan en az iki kaydın iptal olmayan gecesinin bulunduğu tarihler */
    private function sharedDates(Collection $members): array
    {
        return array_keys(array_filter(array_count_values($members->flatMap(fn ($m) => $this->nightDates($m))->all()), fn ($n) => $n > 1));
    }

    /** @return list<string> rezervasyonun iptal olmayan gecelerinin tarihleri */
    private function nightDates(Reservation $reservation): array
    {
        return $reservation->activeNights()->pluck('stay_date')->map(fn ($d) => $d->toDateString())->values()->all();
    }

    /**
     * SORU-49: fiyat seçimi olan paylaşımda bir kaydın geceleri değişince (uzama, kısalma, erken çıkış, iptal, no-show, geri alma) yalnız
     * değişen gecelerde diğer paylaşanların payı yenilenir: tek kalan tam fiyat öder, yeniden paylaşılan gece yine bölüşülür.
     *
     * @param  list<string>  $oldDates  değişiklikten önceki geceler
     */
    private function followShareRate(Reservation $reservation, array $oldDates, bool $withSelf = false): void
    {
        if (! $reservation->share_group_id) {
            return;
        }
        $this->warnNoAdults($reservation);
        if (! $reservation->share_rate_mode) {
            return;
        }
        $now = $this->nightDates($reservation);
        $changed = [...array_diff($oldDates, $now), ...array_diff($now, $oldDates)];
        if ($changed) {
            $this->repriceShared(Reservation::query()->where('share_group_id', $reservation->share_group_id)
                ->when(! $withSelf, fn ($q) => $q->where('id', '<>', $reservation->id))->orderBy('id')->get(), $changed, false);
        }
    }

    /**
     * Verilen tarihlerin gelmemiş, iş gününden önce olmayan ve elle fiyatlı olmayan gecelerini yeniden fiyatlar; eski / yeni tutar denetim
     * kaydına yazılır. Yazılmış geceye dokunulmaz.
     *
     * @param  iterable<Reservation>  $members
     * @param  list<string>  $dates
     * @param  bool  $strict  true: fiyat bulunamazsa işlem durur (kullanıcının seçimi); false: asıl işlem sürer, uyarı verilir
     */
    private function repriceShared(iterable $members, array $dates, bool $strict): void
    {
        foreach ($members as $member) {
            $m = $member->fresh();
            if (! in_array($m->status, ['confirmed', 'tentative', 'waitlist', 'in_house'], true)) {
                continue;
            }
            $bd ??= Property::query()->findOrFail($m->property_id)->current_business_date->toDateString();
            $open = array_values(array_filter($dates, fn ($d) => $d >= $bd));
            $amounts = fn () => $m->nightRows()->where('status', 'expected')->where('is_overridden', false)->whereIn('stay_date', $open)->orderBy('stay_date')->get(['stay_date', 'amount'])
                ->mapWithKeys(fn ($n) => [$n->stay_date->toDateString() => round((float) $n->amount, 2)])->all();
            $old = $open ? $amounts() : [];
            if (! $old) {
                continue;
            }
            if ($m->status === 'in_house') {
                NightAuditGate::assertNightChangeAllowed((int) $m->property_id, min(array_keys($old)), max(array_keys($old)));   // FD-3
            }
            try {
                DB::transaction(fn () => $this->repriceExpected($m, array_keys($old)));
            } catch (ReservationException $e) {
                if ($strict) {
                    throw $e;
                }
                $this->warnings[] = __('pms.share.warn_reprice', ['no' => $m->confirmation_number ?: '#'.$m->id, 'reason' => $e->getMessage()]);

                continue;
            }
            $new = $amounts();
            if ($changes = array_filter($new, fn ($amount, $date) => $amount !== ($old[$date] ?? null), ARRAY_FILTER_USE_BOTH)) {
                Audit::record('reservation', (int) $m->id, 'share_price_changed', array_intersect_key($old, $changes), $changes, null, (int) $m->property_id);
                app(DepositPolicyService::class)->sync($m->fresh());
            }
        }
    }

    /**
     * Toplu güncellemede model olayı yok: paylaşım değişikliği her rezervasyon için denetim kaydına yazılır. Eski PMS aktarımı elle kurulan /
     * çözülen paylaşımı buradan tanır, ezmez (ManualChanges "share").
     *
     * @param  array<int, int|null>  $old  rezervasyon id → eski grup
     */
    private function auditShare(array $old, ?int $group, int $propertyId): void
    {
        foreach ($old as $id => $was) {
            Audit::record('reservation', (int) $id, 'updated', ['share_group_id' => $was], ['share_group_id' => $group], null, $propertyId);
        }
    }

    /**
     * Paylaşımdan çıkar. İçeride değilse oda ataması kaldırılır (oda diğer misafirde kalır); grupta tek kişi kalırsa grup çözülür. Ayrılan
     * misafir bir oda daha tutar: ortak gecelerde müsaitlik denetlenir (overbooking sınırı; yetkili "yine de" ile geçer).
     */
    public function unshare(Reservation $reservation, ?int $userId = null): void
    {
        DB::transaction(function () use ($reservation, $userId) {
            $this->lockForWrite($reservation);
            $group = $reservation->share_group_id;
            if (! $group) {
                return;
            }
            $others = Reservation::query()->where('share_group_id', $group)->where('id', '<>', $reservation->id);
            if ($reservation->status === 'in_house' && (clone $others)->where('status', 'in_house')->where('room_id', $reservation->room_id)->exists()) {
                throw new ReservationException(__('pms.share.err_both_in_house'));
            }
            $open = (clone $others)->whereIn('status', ['confirmed', 'tentative', 'waitlist', 'in_house'])->pluck('adults');
            if (! SyncContext::syncing() && ((int) $reservation->adults === 0 || ($open->isNotEmpty() && (int) $open->sum() === 0))) {   // 0 yetişkin yalnız paylaşımda
                throw new ReservationException(__('pms.share.err_zero_unshare'));
            }
            if ($reservation->share_role === 'master' || (clone $others)->count() === 1) {   // asıl kayıt ayrılırsa ya da tek kalırsa bağımsız
                $this->applyShareRoles((int) $group, null, $userId);
            } elseif ($reservation->share_role) {
                DB::table('pms_routing_rules')->where('source_reservation_id', $reservation->id)->where('is_share', true)->update(['is_active' => false, 'updated_at' => now()]);
            }
            $reservation->refresh();
            $shared = (clone $others)->whereIn('status', ['inquiry', 'tentative', 'confirmed', 'in_house'])->where('arrival_date', '<', $reservation->departure_date->toDateString())
                ->where('departure_date', '>', $reservation->arrival_date->toDateString())->selectRaw('MIN(arrival_date) AS f, MAX(departure_date) AS t')->first();
            $values = ['share_group_id' => null, 'share_role' => null, 'updated_by' => $userId];
            // SORU-49: ayrılan kayıt kendi odasını tutar, kendi fiyatına döner; kalanların payı yeniden hesaplanır
            $priced = $reservation->share_rate_mode !== null;
            $rest = $priced ? (clone $others)->orderBy('id')->get() : collect();
            $sharedDates = $priced ? $this->sharedDates($rest->concat([$reservation])) : [];
            $values += $priced ? ['share_rate_mode' => null, 'share_rate_together' => false] : [];
            if ($reservation->status !== 'in_house' && $reservation->room_id && (clone $others)->where('room_id', $reservation->room_id)->exists()) {
                $values += ['room_id' => null];
                $reservation->nightRows()->update(['room_id' => null /* nights:all */]);
            }
            $reservation->update($values);
            if ((clone $others)->count() === 1) {
                $this->auditShare((clone $others)->pluck('share_group_id', 'id')->all(), null, (int) $reservation->property_id);
                $others->update(['share_group_id' => null]);
            }
            if ($priced) {
                foreach ($rest as $i => $m) {   // tek kalanda seçim kalkar; tam fiyatı ödeyen ayrıldıysa sıradaki öder
                    $mode = $rest->count() === 1 ? null : ($i === 0 && $m->share_rate_mode === ShareRate::ZERO && ! $rest->contains('share_rate_mode', ShareRate::FULL) ? ShareRate::FULL : $m->share_rate_mode);
                    $m = $m->fresh();
                    if ($m->share_rate_mode !== $mode) {
                        $m->update(['share_rate_mode' => $mode, 'updated_by' => $userId] + ($mode === null ? ['share_rate_together' => false] : []));
                    }
                }
                $this->repriceShared([...$rest, $reservation], $sharedDates, false);
            }
            $this->refreshAvailability($reservation, $reservation->arrival_date->toImmutable(), $reservation->departure_date->toImmutable());
            if ($shared?->f) {
                $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toImmutable();
                app(BookingRules::class)->assertCapacity($reservation->fresh(), CarbonImmutable::parse($shared->f)->max($bd), CarbonImmutable::parse($shared->t));
            }
        });
    }

    /**
     * Aynı odada içeride kalan başka misafir (yoksa null): paylaşım ortağı ya da eşitlemede aynı odadaki günübirlik / konaklayan
     * (checkInLocked). Öncelik: paylaşım ortağı, sonra konaklayan (günübirlik değil), sonra en küçük id. Oda ancak son misafir çıkınca boşalır.
     */
    private function otherInRoom(Reservation $reservation): ?Reservation
    {
        return Reservation::query()->where('room_id', $reservation->room_id)->where('status', 'in_house')->where('id', '<>', $reservation->id)
            ->orderByRaw('CASE WHEN share_group_id IS NOT NULL AND share_group_id = ? THEN 0 ELSE 1 END', [$reservation->share_group_id ?? 0])
            ->orderBy('is_day_use')->orderBy('id')->first();
    }

    private function log(Reservation $reservation, ?string $from, string $to, ?int $userId, ?int $reasonCodeId = null, ?string $note = null, ?string $source = null, ?\DateTimeInterface $at = null): void
    {
        DB::table('pms_reservation_status_logs')->insert([
            'reservation_id' => $reservation->id, 'from_status' => $from, 'to_status' => $to, 'reason_code_id' => $reasonCodeId, 'note' => $note,
            'business_date' => Property::query()->find($reservation->property_id)->current_business_date->toDateString(),
            'user_id' => $userId, 'source' => $source ?? SyncContext::source(), 'created_at' => $at ?? now(),
        ]);
    }
}
