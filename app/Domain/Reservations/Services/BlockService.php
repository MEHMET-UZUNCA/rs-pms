<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Core\Models\Property;
use App\Domain\Inventory\Models\Room;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Reservations\Exceptions\BlockOverbookingException;
use App\Domain\Reservations\Exceptions\EarlyLateFeeException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Blok / grup rezervasyonu (Fidelio Block, Elektraweb Grup Rezervasyon).
 *  - Blok başlığı: kod, ad, tip (group / allotment), durum (tentative / definite / cancelled), acenta / şirket, grup profili, tarihler,
 *    fiyat kodu, pazar, kaynak, opsiyon (cutoff) tarihi.
 *  - Oda kotası: oda tipi başına gece gece (pms_block_inventory); başlıkta tek sayı, ayrıntı ekranında gece gece düzenlenir; alınan (picked_up)
 *    rezervasyonlardan sayılır; opsiyon / bırakma gününde alınmamış odalar bırakılır (released).
 *  - Kotadan rezervasyon (pick-up): rooming list'teki her isim için ayrı rezervasyon; isim yoksa grup adıyla açılır, sonra kartta düzeltilir.
 *  - Toplu işler: boş ve temiz odaları otomatik atama, toplu giriş.
 *  - Bloğa bağla / bloktan çıkar: var olan bireysel rezervasyon üye olur ya da üyelikten çıkar (attach / detach); kota yetmezse uyarır, kaydeder.
 *  - Ana hesap (master): grup adına rezervasyonsuz hesap; üyelerin oda ve pansiyon ücretleri gece kapanışında buraya yönlendirilir.
 */
class BlockService
{
    /** Bloktan alınan odada kişi verilmediyse; öğün tahmininde alınmamış oda da böyle sayılır. */
    public const DEFAULT_ADULTS = 2;

    public const TYPES = ['group', 'allotment'];

    public const STATUSES = ['tentative', 'definite', 'cancelled'];

    public function __construct(
        private readonly ReservationService $reservations,
        private readonly AvailabilityService $availability,
        private readonly FolioService $folios,
    ) {}

    /**
     * @param  array<string, mixed>  $data  blok alanları
     * @param  array<int, int>  $rooms  oda tipi id => oda sayısı (her gece)
     * @param  ?string  $overbookReason  kapasite aşımında amir gerekçesi (assertCapacity)
     */
    public function save(int $propertyId, array $data, array $rooms, ?Block $block, ?int $userId, ?string $overbookReason = null): Block
    {
        return DB::transaction(function () use ($propertyId, $data, $rooms, $block, $userId, $overbookReason) {
            // Kilit sırası: üyeler (blok kesinleşirken durumları değişir) → oda tipleri → kota
            if ($block?->exists && $block->status !== 'definite' && ($data['status'] ?? null) === 'definite') {
                $this->reservations->lockForWrite(Reservation::query()->where('block_id', $block->id)->where('status', 'tentative')->get());
            }
            AvailabilityService::lockRoomTypes($propertyId);
            $heldBefore = $block?->exists ? $this->heldRooms($block) : [];
            $from = CarbonImmutable::parse($data['start_date']);
            $to = CarbonImmutable::parse($data['end_date']);   // çıkış günü (son gece = bir önceki gün)
            if ($to->lte($from)) {
                throw new ReservationException(__('pms.err.block_dates'));
            }
            if ($block && $block->exists) {
                // HATA-149: yalnız tarih daraltma üyeyi dışarıda bırakamaz; önceden blok tarihini aşan üye (uzatma, uyarıyla kaydedilir) başka düzenlemeyi durdurmaz
                [$later, $earlier] = [$from->gt($block->start_date->toImmutable()), $to->lt($block->end_date->toImmutable())];
                if (($later || $earlier) && Reservation::query()->where('block_id', $block->id)->whereNotIn('status', ['cancelled', 'no_show'])
                    ->where(fn ($q) => $q->when($later, fn ($w) => $w->orWhere('arrival_date', '<', $from->toDateString()))
                        ->when($earlier, fn ($w) => $w->orWhere('departure_date', '>', $to->toDateString())))->exists()) {
                    throw new ReservationException(__('pms.err.block_outside'));
                }
                // Fidelio: açık üyesi olan blok iptal edilemez; önce üyeler iptal edilir ya da bloktan çıkarılır (otel kararı, HATA-13)
                if (($data['status'] ?? $block->status) === 'cancelled' && $block->status !== 'cancelled') {
                    $open = Reservation::query()->where('block_id', $block->id)->whereIn('status', ['inquiry', 'waitlist', 'tentative', 'confirmed', 'in_house'])->count();
                    if ($open > 0) {
                        throw new ReservationException(__('pms.err.block_open_members', ['count' => $open]));
                    }
                }
                $oldFrom = $block->start_date->toImmutable();
                $oldTo = $block->end_date->toImmutable();
                $wasDefinite = $block->status === 'definite';
                $block->update($data);
                if (! $wasDefinite && $block->status === 'definite') {
                    $confirmed = Reservation::query()->where('block_id', $block->id)->where('status', 'tentative')->pluck('id')->all();
                    self::confirmMembers($block, $userId);   // HATA-109
                }
            } else {
                $oldFrom = $from;
                $oldTo = $to;
                $block = Block::create($data + ['property_id' => $propertyId, 'created_by' => $userId])->refresh();   // veritabanı varsayılanları (deducts_inventory)
            }
            if (! $block->group_profile_id && $block->type === 'group') {
                $block->update(['group_profile_id' => DB::table('pms_profiles')->insertGetId([
                    'property_id' => $propertyId, 'type' => 'group', 'company_name' => $block->name, 'display_name' => $block->name,
                    'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
                ])]);
            }

            // HATA-108: alınmış üyesi olan oda tipi bloktan çıkarılamaz (kotası sessizce silinirdi); önce üyeler taşınır ya da iptal edilir
            $removed = DB::table('pms_block_inventory')->where('block_id', $block->id)->whereNotIn('room_type_id', array_keys(array_filter($rooms)) ?: [0])
                ->distinct()->pluck('room_type_id')->all();
            if ($removed) {
                $members = Reservation::query()->where('pms_reservations.block_id', $block->id)->whereNotIn('pms_reservations.status', ['cancelled', 'no_show'])
                    ->whereIn('pms_reservations.room_type_id', $removed)
                    ->join('pms_room_types as t', 't.id', '=', 'pms_reservations.room_type_id')->groupBy('t.code')->selectRaw('t.code, COUNT(*) AS c')->first();
                if ($members) {
                    throw new ReservationException(__('pms.err.block_type_picked', ['type' => $members->code, 'count' => (int) $members->c]));
                }
            }
            // Kota: blok dışındaki geceler silinir, her tip için her gece aynı sayı
            DeletedRows::of('block', $block->id, $propertyId, DB::table('pms_block_inventory')->where('block_id', $block->id)
                ->where(fn ($q) => $q->where('date', '<', $from->toDateString())->orWhere('date', '>=', $to->toDateString())->orWhereNotIn('room_type_id', array_keys(array_filter($rooms)) ?: [0])));
            // Başlıktaki sayı değişmediyse gece gece düzenlenmiş kota korunur; yalnız yeni geceler eklenir
            $before = self::headerCounts($block->id);
            foreach (array_filter($rooms) as $typeId => $count) {
                $changed = ! isset($before[$typeId]) || (int) $before[$typeId] !== (int) $count;
                for ($d = $from; $d->lt($to); $d = $d->addDay()) {
                    $key = ['block_id' => $block->id, 'room_type_id' => $typeId, 'date' => $d->toDateString()];
                    $picked = $changed ? (int) DB::table('pms_block_inventory')->where($key)->value('picked_up') : 0;
                    // HATA-107: kota alınanın altına inemez (gece gece kota ekranıyla aynı kural); aşılmış kotayı artırmak serbest
                    if ($picked > (int) $count && (int) $count < (int) DB::table('pms_block_inventory')->where($key)->value('allotted')) {
                        throw new ReservationException(__('pms.err.block_below_pickup', ['date' => $d->format('d.m.Y'), 'picked' => $picked]));
                    }
                    if ($changed || ! DB::table('pms_block_inventory')->where($key)->exists()) {
                        DB::table('pms_block_inventory')->updateOrInsert($key, ['allotted' => (int) $count]);
                    }
                }
            }
            $this->recountPickup($block);
            // Kesinleşen üyenin blok tarihini aşan geceleri de satışa döner
            $stay = ($confirmed ?? []) ? Reservation::query()->whereIn('id', $confirmed)->selectRaw('MIN(arrival_date) AS f, MAX(departure_date) AS t')->toBase()->first() : null;
            $this->availability->rebuild($propertyId, $from->min($oldFrom)->min(CarbonImmutable::parse($stay->f ?? $from)), $to->max($oldTo)->max(CarbonImmutable::parse($stay->t ?? $to)));
            $this->assertCapacity($block, $heldBefore, $overbookReason, $confirmed ?? []);

            return $block->fresh();
        });
    }

    /** @var list<string> kaydı durdurmayan uyarılar (opsiyon blokta kapasite aşımı); ekran iletiye ekler */
    private array $warnings = [];

    /** @return list<string> */
    public function takeWarnings(): array
    {
        [$out, $this->warnings] = [$this->warnings, []];

        return $out;
    }

    private function deducts(Block $block): bool
    {
        return $block->status === 'definite' && (bool) $block->deducts_inventory;
    }

    /**
     * Müsaitlikten düşen (kesin) bloğun bugünden sonraki gecelerde tuttuğu oda: kota − bırakılan. Diğer bloklar otelden oda tutmaz.
     *
     * @return array<string, int> "oda tipi|tarih" => oda
     */
    private function heldRooms(Block $block): array
    {
        return $this->deducts($block) ? $this->requestedRooms($block) : [];
    }

    /** @return array<string, int> "oda tipi|tarih" => kota − bırakılan (iş gününden itibaren) */
    private function requestedRooms(Block $block): array
    {
        return DB::table('pms_block_inventory')->where('block_id', $block->id)->where('date', '>=', self::businessDate((int) $block->property_id)->toDateString())
            ->orderBy('date')->orderBy('room_type_id')->get(['room_type_id', 'date', 'allotted', 'released'])
            ->mapWithKeys(fn ($r) => [$r->room_type_id.'|'.substr((string) $r->date, 0, 10) => max(0, (int) $r->allotted - (int) $r->released)])->all();
    }

    /**
     * Blok kapasitesi (otel kararı): kesin blokta bir gecede bir oda tipi için istenen oda, otelin satılabilir odasını (oda − arızalı − satılan
     * − diğer kesin bloklar + overbooking sınırı) aşarsa reservations.overbooking yetkisi olan gerekçe yazarak geçer (denetim kaydı), diğerleri
     * reddedilir. Yalnız bu kayıtta artan geceler denetlenir: daha önce onaylanmış aşım her kayıtta yeniden sorulmaz. Opsiyon blokta yalnız
     * uyarı. Çağıran oda tiplerini kilitlemiş ve müsaitliği yenilemiştir.
     *
     * @param  array<string, int>  $heldBefore  kayıttan önce tutulan (heldRooms)
     * @param  list<int>  $confirmed  bu kayıtta kesinleşen üyeler: blok dışı ya da kotayı aşan geceleri de otelden oda düşer, aynı kuralla denetlenir
     */
    private function assertCapacity(Block $block, array $heldBefore, ?string $reason, array $confirmed = []): void
    {
        if ($block->status === 'cancelled' || BookingRules::exempted()) {
            return;
        }
        $definite = $this->deducts($block);
        $raised = array_filter($this->requestedRooms($block), fn ($n, $key) => $n > ($heldBefore[$key] ?? 0), ARRAY_FILTER_USE_BOTH);
        if ($definite && $confirmed) {
            $raised += $this->beyondQuota($block, $confirmed);
        }
        if (! $raised) {
            return;
        }
        $dates = array_map(fn ($key) => explode('|', $key)[1], array_keys($raised));
        $free = DB::table('pms_inventory_daily as i')->join('pms_room_types as t', 't.id', '=', 'i.room_type_id')->where('i.property_id', $block->property_id)
            ->whereBetween('i.date', [min($dates), max($dates)])->get(['i.room_type_id', 'i.date', 'i.available', 'i.overbooking_limit', 't.code'])
            ->keyBy(fn ($r) => $r->room_type_id.'|'.substr((string) $r->date, 0, 10));
        $nights = [];
        foreach ($raised as $key => $requested) {
            if (! $row = $free[$key] ?? null) {
                continue;   // sahte (pseudo) oda tipi: müsaitliği tutulmaz
            }
            // Kesin bloğun odası müsaitlikten düşülmüştür: bloğa uygun oda = kalan + bloğun kendi odası
            $available = (int) $row->available + (int) $row->overbooking_limit + ($definite ? $requested : 0);
            if ($requested > $available) {
                $nights[] = ['date' => substr((string) $row->date, 0, 10), 'type' => (string) $row->code, 'requested' => $requested, 'available' => max(0, $available)];
            }
        }
        if (! $nights) {
            return;
        }
        $list = collect($nights)->take(10)->map(fn ($n) => __('pms.block.over_item', ['date' => CarbonImmutable::parse($n['date'])->format('d.m.Y')] + $n))->implode('; ')
            .(count($nights) > 10 ? ' '.__('pms.block.over_more', ['count' => count($nights) - 10]) : '');
        if (! $definite) {
            $this->warnings[] = __('pms.block.over_warning', ['list' => $list]);

            return;
        }
        $may = Gate::allows('permission', 'reservations.overbooking');
        $reason = trim((string) $reason);
        if (! $may || $reason === '') {
            throw new BlockOverbookingException(__($may ? 'pms.block.over_approve' : 'pms.block.over_denied', ['list' => $list]));
        }
        Audit::record('block', (int) $block->id, 'overbooking_approved', null, ['nights' => $nights], $reason, (int) $block->property_id);
    }

    /**
     * Verilen üyelerin blok kotasının karşılamadığı geceleri (blok tarihi dışı ya da alınan > kota): bloğun üyelerinin o gece tuttuğu oda.
     *
     * @param  list<int>  $ids
     * @return array<string, int> "oda tipi|tarih" => oda
     */
    private function beyondQuota(Block $block, array $ids): array
    {
        $covered = DB::table('pms_block_inventory')->where('block_id', $block->id)->whereRaw('allotted >= picked_up')->get(['room_type_id', 'date'])
            ->mapWithKeys(fn ($r) => [$r->room_type_id.'|'.substr((string) $r->date, 0, 10) => true])->all();
        $nights = fn (?array $only) => DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.block_id', $block->id)->whereIn('r.status', ['confirmed', 'in_house'])->where('n.status', '<>', 'cancelled')
            ->when($only, fn ($q) => $q->whereIn('r.id', $only))->where('n.stay_date', '>=', self::businessDate((int) $block->property_id)->toDateString())
            ->groupBy('n.room_type_id', 'n.stay_date')
            ->selectRaw('n.room_type_id, n.stay_date, COUNT(DISTINCT CASE WHEN r.share_group_id IS NULL THEN -r.id ELSE r.share_group_id END) AS c')->get()
            ->mapWithKeys(fn ($r) => [$r->room_type_id.'|'.substr((string) $r->stay_date, 0, 10) => (int) $r->c])->all();

        return array_diff_key(array_intersect_key($nights(null), $nights($ids)), $covered);
    }

    /**
     * HATA-109 (Suite8): blok kesinleşince (tentative → definite) önceden alınmış kesin olmayan (tentative) üyeler kesin (confirmed) olur;
     * durum geçmişine yazılır. Envanteri çağıran yeniler (save sonunda blok aralığı; veri göçünde ayrıca).
     *
     * @return int kesinleşen üye sayısı
     */
    public static function confirmMembers(Block $block, ?int $userId, ?string $source = null, ?int $onlyId = null): int
    {
        $ids = Reservation::query()->where('block_id', $block->id)->where('status', 'tentative')->when($onlyId, fn ($q) => $q->whereKey($onlyId))->pluck('id')->all();
        if (! $ids) {
            return 0;
        }
        Reservation::query()->whereIn('id', $ids)->update(['status' => 'confirmed', 'updated_at' => now()]);
        $bd = Property::query()->find($block->property_id)->current_business_date->toDateString();
        DB::table('pms_reservation_status_logs')->insert(array_map(fn ($id) => ['reservation_id' => $id, 'from_status' => 'tentative', 'to_status' => 'confirmed',
            'business_date' => $bd, 'user_id' => $userId, 'source' => $source ?? SyncContext::source(), 'created_at' => now()], $ids));

        return count($ids);
    }

    /**
     * Başlıktaki "her gece oda" sayısı: oda tipinin gecelerinde en sık geçen kota (eşitlikte büyük olan). Gece gece düzenlenmiş
     * istisnalar başlığı değiştirmez.
     *
     * @return array<int, int>
     */
    public static function headerCounts(int $blockId): array
    {
        return DB::table('pms_block_inventory')->where('block_id', $blockId)->groupBy('room_type_id', 'allotted')
            ->selectRaw('room_type_id, allotted, COUNT(*) AS c')->get()->groupBy('room_type_id')
            ->map(fn ($rows) => (int) $rows->sortBy([['c', 'desc'], ['allotted', 'desc']])->first()->allotted)->all();
    }

    /** Alınan oda sayısı: bloktaki iptal edilmemiş rezervasyonların geceleri; odayı paylaşan üyeler tek oda (müsaitlikle aynı kural). */
    public function recountPickup(Block $block): void
    {
        self::recount((int) $block->id);
    }

    /**
     * recountPickup'ın statik hâli: ReservationService bloğun üyesinde her değişiklikte (iptal, no-show, tarih, oda tipi, geri alma) çağırır
     * — Suite8'de "alınan" sayısı hemen güncellenir (HATA-12). BlockService ReservationService'e bağlı olduğundan statik.
     *
     * @param  bool  $allowOver  alınan kotayı aşabilir: var olan rezervasyonu bağlama (uyarır, kaydeder). Eski PMS eşitlemesi de reddedilmez
     *                           (kaynakta olmuş değişiklik; üye Fidelio'dan gelmiş olabilir)
     * @param  list<string>  $overDates  kotanın aşılabildiği geceler: tarih değişikliğinde konaklamaya eklenenler (SORU-42)
     */
    public static function recount(int $blockId, bool $allowOver = false, array $overDates = []): void
    {
        $picked = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.block_id', $blockId)->whereNotIn('r.status', ['cancelled', 'no_show'])->where('n.status', '!=', 'cancelled')
            ->groupBy('n.room_type_id', 'n.stay_date')->selectRaw('n.room_type_id, n.stay_date, COUNT(DISTINCT CASE WHEN r.share_group_id IS NULL THEN -r.id ELSE r.share_group_id END) AS c')->get()
            ->keyBy(fn ($r) => $r->room_type_id.'|'.substr((string) $r->stay_date, 0, 10));
        // Düşük (a): bırakılmış gecelerde (opsiyon geçmiş ya da bırakma gününe girilmiş — releaseDue ile aynı kural) üyeden boşalan oda
        // bloğa değil otele döner: bırakılan = kota − alınan
        $block = Block::query()->find($blockId);
        $bd = $block ? self::businessDate((int) $block->property_id) : null;
        $releasedUntil = match (true) {
            ! $block || $block->status === 'cancelled' => null,
            $block->cutoff_date && $block->cutoff_date->toImmutable()->lt($bd) => $block->end_date->toDateString(),
            (int) $block->release_days > 0 => $bd->addDays((int) $block->release_days)->toDateString(),
            default => null,
        };
        foreach (DB::table('pms_block_inventory')->where('block_id', $blockId)->get() as $row) {
            $p = (int) ($picked[$row->room_type_id.'|'.substr((string) $row->date, 0, 10)]->c ?? 0);
            // HATA-107: alınan kota üstüne çıkamaz (Varsayılan (Suite8): reddedilir). Kota düşürme, kotadan alım, oda tipi değişikliği
            // buradan geçer; çağıran işlem (transaction) geri alınır. Üyenin tarih değişikliği ve geri alınması (iptal / no-show / erken çıkış)
            // eklenen gecelerde recountStay ile uyarıyla geçer (SORU-42, 2.1). Zaten fazla olan eski veri azaltılırken engellenmez.
            if (! $allowOver && ! SyncContext::syncing() && ! in_array(substr((string) $row->date, 0, 10), $overDates, true) && $p > (int) $row->allotted && $p > (int) $row->picked_up) {
                throw new ReservationException(__('pms.err.block_over_allotment', ['date' => CarbonImmutable::parse($row->date)->format('d.m.Y'),
                    'type' => (string) DB::table('pms_room_types')->where('id', $row->room_type_id)->value('code'), 'allotted' => (int) $row->allotted, 'picked' => $p]));
            }
            $day = substr((string) $row->date, 0, 10);
            // yalnız bırakılmış (ya da dolu, bırakılacak boş oda kalmamış) gece; bırakma henüz çalışmadıysa kota bloğa kalır
            $done = (int) $row->released > 0 || (int) $row->allotted <= (int) $row->picked_up;
            $released = $releasedUntil && $done && $day >= $bd->toDateString() && $day <= $releasedUntil
                ? max(0, (int) $row->allotted - $p) : max(0, min((int) $row->released, (int) $row->allotted - $p));
            DB::table('pms_block_inventory')->where('id', $row->id)->update(['picked_up' => $p, 'released' => $released]);
        }
    }

    /**
     * Oda tipi başına kota / alınan / kalan (blok boyunca en düşük kalan).
     *
     * @return Collection<int, object{room_type_id: int, code: string, name: string, allotted: int, picked_up: int, released: int, remaining: int}>
     */
    public function summary(Block $block): Collection
    {
        return DB::table('pms_block_inventory as bi')->join('pms_room_types as t', 't.id', '=', 'bi.room_type_id')->where('bi.block_id', $block->id)
            ->groupBy('bi.room_type_id', 't.code', 't.name', 't.sort')->orderBy('t.sort')
            ->selectRaw('bi.room_type_id, t.code, t.name, MAX(bi.allotted) AS allotted, MAX(bi.picked_up) AS picked_up, MAX(bi.released) AS released, MIN(CASE WHEN bi.allotted > bi.picked_up + bi.released THEN bi.allotted - bi.picked_up - bi.released ELSE 0 END) AS remaining')
            ->get();
    }

    /**
     * Kotadan rezervasyon açar. $names boşsa $count kadar grup adıyla açılır.
     *
     * @param  list<string>  $names  "Soyad, Ad" ya da "Ad Soyad" satırları
     * @param  array<string, mixed>  $extra  adults, reservation_type_id, arrival_date, departure_date
     * @return list<Reservation>
     */
    public function pickUp(Block $block, int $roomTypeId, int $count, array $names, array $extra, ?int $userId): array
    {
        if ($block->status === 'cancelled') {
            throw new ReservationException(__('pms.err.block_cancelled'));
        }
        $names = array_values(array_filter(array_map('trim', $names), fn ($n) => $n !== ''));
        $count = max($count, count($names));
        if ($count < 1 || $count > 200) {
            throw new ReservationException(__('pms.err.block_count'));
        }
        $arrival = CarbonImmutable::parse($extra['arrival_date'] ?? $block->start_date);
        $departure = CarbonImmutable::parse($extra['departure_date'] ?? $block->end_date);
        if ($arrival->lt($block->start_date->toImmutable()) || $departure->gt($block->end_date->toImmutable()) || $departure->lte($arrival)) {
            throw new ReservationException(__('pms.err.block_range'));
        }
        if (! $block->rate_code_id || ! $block->market_segment_id || ! $block->source_code_id) {
            throw new ReservationException(__('pms.err.block_codes'));
        }

        return DB::transaction(function () use ($block, $roomTypeId, $count, $names, $extra, $arrival, $departure, $userId) {
            // Eşzamanlı alımda kota aşılmasın: blok satırı kilitlenir, kalan kilit altında yeniden sayılır
            // (oda tipleri bloktan önce: üye ekleyen başka işlem de tipi kilitleyip blok satırını paylaşımlı okur)
            AvailabilityService::lockRoomTypes((int) $block->property_id);
            Block::query()->whereKey($block->id)->lockForUpdate()->first();
            $this->recountPickup($block);
            $remaining = (int) DB::table('pms_block_inventory')->where('block_id', $block->id)->where('room_type_id', $roomTypeId)
                ->whereBetween('date', [$arrival->toDateString(), $departure->subDay()->toDateString()])->selectRaw('MIN(CASE WHEN allotted > picked_up + released THEN allotted - picked_up - released ELSE 0 END) AS r')->value('r');
            if ($remaining < $count) {
                throw new ReservationException(__('pms.err.block_short', ['left' => $remaining]));
            }
            $created = [];
            for ($i = 0; $i < $count; $i++) {
                $profileId = $this->guestProfile($block, $names[$i] ?? null, $userId);
                $open = fn () => $this->reservations->create([
                    'property_id' => $block->property_id, 'profile_id' => $profileId, 'room_type_id' => $roomTypeId, 'rate_code_id' => $block->rate_code_id,
                    'arrival_date' => $arrival->toDateString(), 'departure_date' => $departure->toDateString(), 'adults' => (int) ($extra['adults'] ?? self::DEFAULT_ADULTS),
                    'reservation_type_id' => $extra['reservation_type_id'], 'market_segment_id' => $block->market_segment_id, 'source_code_id' => $block->source_code_id,
                    'block_id' => $block->id, 'group_profile_id' => $block->group_profile_id,
                    'agent_profile_id' => $this->profileType($block->profile_id) === 'travel_agent' ? $block->profile_id : null,
                    'company_profile_id' => $this->profileType($block->profile_id) === 'company' ? $block->profile_id : null,
                    'status' => $block->status === 'definite' ? 'confirmed' : 'tentative',
                ], $userId);
                // Müsaitlikten düşen kesin blokta oda zaten ayrılmıştır (aşımı blok kaydında onaylandı); kalan yukarıda kilit altında sayıldı
                $created[] = $this->deducts($block) ? BookingRules::heldByBlock($open) : $open();
            }
            $this->recountPickup($block);
            $this->availability->rebuild($block->property_id, $arrival, $departure, $roomTypeId);

            return $created;
        });
    }

    /**
     * Üyenin tarihi değişti: alınan yeniden sayılır. Eklenen gecede kota yetmezse ya da gece blok tarihinin dışındaysa uyarır, kaydeder
     * (HATA-149, SORU-42 otel kararı; bağlamayla aynı). Blok dışı gece kotaya yazılmaz. Otel toplamını çağıran denetler (overbooking).
     *
     * @param  list<string>  $added  konaklamaya eklenen geceler
     * @return list<string> uyarılar
     */
    public static function recountStay(Reservation $reservation, array $added): array
    {
        $block = Block::query()->find($reservation->block_id);
        if (! $block) {
            return [];
        }
        $before = self::nightsOf($block, $reservation);
        self::recount((int) $block->id, false, $added);
        if (SyncContext::syncing()) {
            return [];
        }
        $bd = self::businessDate((int) $block->property_id)->toDateString();
        $added = array_values(array_filter($added, fn ($d) => $d >= $bd));
        [$first, $end] = [$block->start_date->toDateString(), $block->end_date->toDateString()];
        $outside = array_values(array_filter($added, fn ($d) => $d < $first || $d >= $end));
        $short = array_values(array_intersect($added, self::drawn($before, self::nightsOf($block, $reservation))['short']));

        return array_values(array_filter([
            $outside ? __('pms.block.stay_outside', ['block' => $block->code, 'from' => $block->start_date->format('d.m.Y'), 'to' => $block->end_date->format('d.m.Y'), 'dates' => self::dateList($outside)]) : null,
            $short ? __('pms.block.stay_over', ['block' => $block->code, 'dates' => self::dateList($short)]) : null,
        ]));
    }

    /**
     * Sayımdan önce ve sonra: alınanı artan geceler, kalan kota olmadan artanlar (short).
     *
     * @return array{raised: list<string>, short: list<string>}
     */
    private static function drawn(Collection $before, Collection $after): array
    {
        $raised = $after->filter(fn ($n, $date) => (int) $n->picked_up > (int) $before[$date]->picked_up)->keys();

        return ['raised' => $raised->all(), 'short' => $raised->filter(fn ($date) => (int) $before[$date]->allotted <= (int) $before[$date]->picked_up + (int) $before[$date]->released)->values()->all()];
    }

    /** @param  list<string>  $dates */
    private static function dateList(array $dates): string
    {
        return collect($dates)->take(10)->map(fn ($d) => CarbonImmutable::parse($d)->format('d.m.Y'))->implode(', ').(count($dates) > 10 ? ' …' : '');
    }

    /** Bloğa bağlanabilen rezervasyon durumları (bekleme listesi oda tutmaz, önce kesinleşir) */
    public const ATTACHABLE = ['tentative', 'confirmed', 'in_house'];

    /**
     * Rezervasyonun bağlanabileceği bloklar: iptal değil, durum kodu alıma açık, blok tarihleri konaklamayı kapsar ve oda tipinin her gecesinde
     * kota satırı var. Kotası yetmeyen blok da listelenir (kalan 0; bağlamada uyarılır).
     *
     * @return Collection<int, object{id: int, code: string, name: string, status: string, start_date: string, end_date: string, rate_code_id: ?int, rate_code: ?string, remaining: int}>
     */
    public function candidates(Reservation $reservation, ?int $blockId = null): Collection
    {
        if ($reservation->block_id || $reservation->is_day_use || ! in_array($reservation->status, self::ATTACHABLE, true)) {
            return collect();
        }
        [$from, $to] = [$reservation->arrival_date->toDateString(), $reservation->departure_date->toDateString()];

        return DB::table('pms_blocks as b')->join('pms_block_inventory as bi', 'bi.block_id', '=', 'b.id')->leftJoin('pms_rate_codes as rc', 'rc.id', '=', 'b.rate_code_id')
            ->leftJoin('pms_block_statuses as s', fn ($j) => $j->on('s.property_id', '=', 'b.property_id')->on('s.code', '=', 'b.block_status'))
            ->where('b.property_id', $reservation->property_id)->whereNull('b.deleted_at')->where('b.status', '!=', 'cancelled')
            ->where(fn ($q) => $q->whereNull('b.block_status')->orWhere('s.open_for_pickup', true))
            ->when($blockId, fn ($q) => $q->where('b.id', $blockId))
            ->where('b.start_date', '<=', $from)->where('b.end_date', '>=', $to)
            ->where('bi.room_type_id', $reservation->room_type_id)->where('bi.date', '>=', $from)->where('bi.date', '<', $to)
            ->groupBy('b.id', 'b.code', 'b.name', 'b.status', 'b.start_date', 'b.end_date', 'b.rate_code_id', 'rc.code')
            ->havingRaw('COUNT(*) = ?', [(int) $reservation->arrival_date->diffInDays($reservation->departure_date)])
            ->orderBy('b.start_date')->orderBy('b.code')->limit(100)
            ->selectRaw('b.id, b.code, b.name, b.status, b.start_date, b.end_date, b.rate_code_id, rc.code AS rate_code,
                MIN(CASE WHEN bi.allotted > bi.picked_up + bi.released THEN bi.allotted - bi.picked_up - bi.released ELSE 0 END) AS remaining')->get();
    }

    /**
     * Var olan bireysel rezervasyonu bloğa bağlar (Suite8): oda blok kotasından düşer. Kota yetmezse kaydeder ve uyarır (otel kararı, SORU-36
     * gibi). Fiyat, pazar, acenta değişmez (uses_block_rate = false: sonraki değişiklikte de); yalnız $useRate ile bloğun fiyat kodu ve gece fiyatları gelmemiş gecelere uygulanır (elle fiyatlı
     * gece korunur). Kesin blokta opsiyonlu rezervasyon kesinleşir (HATA-109).
     *
     * @return array{message: string, warnings: list<string>} gerçekte ne olduğunu söyleyen ileti (kotadan düşen gece sayısı) ve kota uyarısı
     */
    public function attach(Reservation $reservation, int $blockId, bool $useRate, ?int $userId, bool $currencyConfirmed = false): array
    {
        return DB::transaction(function () use ($reservation, $blockId, $useRate, $userId, $currencyConfirmed) {
            // Rezervasyon → oda → oda tiplerinin hepsi (kota her tipin müsaitliğini yeniler) → blok
            $this->reservations->lockForWrite($reservation, [], $this->allTypes((int) $reservation->property_id));
            if ($reservation->block_id) {
                throw new ReservationException(__('pms.block.err_in_block'));
            }
            if (! in_array($reservation->status, self::ATTACHABLE, true)) {
                throw new ReservationException(__('pms.block.err_attach_status', ['status' => __('pms.res.statuses.'.$reservation->status)]));
            }
            $block = Block::query()->where('property_id', $reservation->property_id)->lockForUpdate()->find($blockId);
            if (! $block || $this->candidates($reservation, $blockId)->isEmpty()) {   // liste açıldıktan sonra blok ya da rezervasyon değişmiş olabilir
                throw new ReservationException(__('pms.block.err_not_suitable'));
            }
            self::recount($blockId, true);
            $before = self::nightsOf($block, $reservation);
            $reservation->update(['block_id' => $block->id, 'uses_block_rate' => $useRate,
                'group_profile_id' => $reservation->group_profile_id ?: $block->group_profile_id, 'updated_by' => $userId]);
            $confirmed = $block->status === 'definite' ? self::confirmMembers($block, $userId, onlyId: (int) $reservation->id) > 0 : false;
            self::recount($blockId, true);
            // Kota yetmeyen geceler: bu rezervasyonla alınan arttı ama kalan oda yoktu (odayı paylaşan üye yeni oda almaz)
            $bd = self::businessDate((int) $block->property_id)->toDateString();
            $drawn = self::drawn($before, self::nightsOf($block, $reservation));
            $short = array_values(array_filter($drawn['short'], fn ($d) => $d >= $bd));
            $this->availability->rebuild((int) $reservation->property_id, $reservation->arrival_date->toImmutable(), $reservation->departure_date->toImmutable());
            if ($confirmed && ($short || ! $this->deducts($block))) {
                app(BookingRules::class)->assertCapacity($reservation->fresh());   // kesinleşen opsiyon kotadan karşılanmıyor: otelden oda düşer
            }
            if ($useRate) {
                $this->reservations->assertCurrencyChange($reservation, (int) ($block->rate_code_id ?: $reservation->rate_code_id), $currencyConfirmed);
                $this->reservations->useBlockRate($reservation->fresh(), (int) ($block->rate_code_id ?: $reservation->rate_code_id), $userId);
            }
            Audit::record('reservation', (int) $reservation->id, 'block_attached', null, ['block' => $block->code] + ($short ? ['over_quota' => $short] : []),
                null, (int) $reservation->property_id);

            $taken = count($drawn['raised']) - count($drawn['short']);
            $key = match (true) {
                $drawn['raised'] === [] => 'attached_shared',
                $taken === 0 => 'attached_only',
                $taken < $before->count() => 'attached_part',
                default => 'attached',
            };

            return ['message' => __('pms.block.'.$key, ['block' => $block->code, 'n' => $taken, 'total' => $before->count()]),
                'warnings' => $short ? [__('pms.block.attach_over', ['block' => $block->code, 'dates' => self::dateList($short)])] : []];
        }, 3);
    }

    /**
     * Rezervasyonu bloktan çıkarır: oda bloğun kotasına döner (bırakılmış gecede otele), ana hesaba yönlendirmesi kalkar; fiyat değişmez.
     * Kesin blokta oda bloğa geri ayrılacağından otel bir oda daha tutar: overbooking'e düşen gecede yetkili "yine de" ile geçer.
     *
     * @return string gerçekte ne olduğunu söyleyen ileti
     */
    public function detach(Reservation $reservation, ?int $userId): string
    {
        return DB::transaction(function () use ($reservation, $userId) {
            $this->reservations->lockForWrite($reservation, [], $this->allTypes((int) $reservation->property_id));
            if (! $reservation->block_id) {
                throw new ReservationException(__('pms.block.err_no_block'));
            }
            if (in_array($reservation->status, ['cancelled', 'no_show', 'checked_out'], true)) {
                throw new ReservationException(__('pms.err.closed_reservation', ['status' => __('pms.res.statuses.'.$reservation->status)]));
            }
            $block = Block::query()->withTrashed()->lockForUpdate()->findOrFail($reservation->block_id);
            $this->removeRouting($block, [(int) $reservation->id]);
            [$from, $to] = [$reservation->arrival_date->toImmutable(), $reservation->departure_date->toImmutable()];
            $free = fn () => DB::table('pms_inventory_daily')->where('property_id', $reservation->property_id)->where('room_type_id', $reservation->room_type_id)
                ->where('date', '>=', $from->max(self::businessDate((int) $reservation->property_id))->toDateString())->where('date', '<', $to->toDateString())
                ->orderBy('date')->pluck('available', 'date')->mapWithKeys(fn ($n, $d) => [substr((string) $d, 0, 10) => (int) $n]);
            $this->availability->rebuild((int) $reservation->property_id, $from, $to);
            $before = $free();
            $quota = self::nightsOf($block, $reservation);
            $reservation->update(['block_id' => null, 'uses_block_rate' => true, 'updated_by' => $userId]
                + ($block->group_profile_id && (int) $reservation->group_profile_id === (int) $block->group_profile_id ? ['group_profile_id' => null] : []));
            self::recount((int) $block->id);
            $this->availability->rebuild((int) $reservation->property_id, $from, $to);
            $less = $free()->filter(fn ($n, $d) => $n < ($before[$d] ?? $n))->keys();
            if ($less->isNotEmpty()) {
                app(BookingRules::class)->assertCapacity($reservation->fresh(), CarbonImmutable::parse($less->first()), CarbonImmutable::parse($less->last())->addDay());
            }
            Audit::record('reservation', (int) $reservation->id, 'block_detached', ['block' => $block->code], null, null, (int) $reservation->property_id);
            // Kotaya dönen gece: alınan azaldı ve kalan arttı (bırakılmış gecede oda otele döner, aşılmış kotada kalan artmaz)
            $left = fn ($n) => max(0, (int) $n->allotted - (int) $n->picked_up - (int) $n->released);
            $after = self::nightsOf($block, $reservation);
            $key = match (true) {
                $after->every(fn ($n, $d) => (int) $n->picked_up >= (int) $quota[$d]->picked_up) => 'detached_shared',
                $after->every(fn ($n, $d) => $left($n) > $left($quota[$d])) => 'detached',
                default => 'detached_only',
            };

            return __('pms.block.'.$key, ['block' => $block->code]);
        }, 3);
    }

    /** @return list<int> */
    private function allTypes(int $propertyId): array
    {
        return DB::table('pms_room_types')->where('property_id', $propertyId)->where('is_pseudo', false)->whereNull('deleted_at')->pluck('id')->all();
    }

    /** @return Collection<string, object> bloğun, rezervasyonun oda tipindeki geceleri (tarih => kota satırı) */
    private static function nightsOf(Block $block, Reservation $reservation): Collection
    {
        return DB::table('pms_block_inventory')->where('block_id', $block->id)->where('room_type_id', $reservation->room_type_id)
            ->where('date', '>=', $reservation->arrival_date->toDateString())->where('date', '<', $reservation->departure_date->toDateString())
            ->orderBy('date')->get()->keyBy(fn ($r) => substr((string) $r->date, 0, 10));
    }

    /**
     * Seçili rezervasyonlara oda tipinden boş, temiz / kontrol edilmiş ve arızasız odaları sırayla atar.
     *
     * @param  list<int>  $ids
     * @return array{assigned: int, skipped: list<string>}
     */
    public function autoAssign(Block $block, array $ids, ?int $userId): array
    {
        $assigned = 0;
        $skipped = [];
        foreach ($this->members($block, $ids)->whereNull('room_id')->whereIn('status', ['confirmed', 'tentative']) as $reservation) {
            $candidates = Room::query()->where('property_id', $block->property_id)->where('room_type_id', $reservation->room_type_id)
                ->where('is_active', true)->where('is_pseudo', false)->orderByRaw("CASE WHEN fo_status = 'vacant' AND hk_status IN ('clean', 'inspected') THEN 0 ELSE 1 END")
                ->orderBy('number')->get();
            $done = false;
            foreach ($candidates as $room) {
                try {
                    $this->reservations->assignRoom($reservation, $room, $userId);
                    $assigned++;
                    $done = true;
                    break;
                } catch (ReservationException) {
                    continue;   // dolu, çakışan ya da arızalı oda: sıradaki
                }
            }
            if (! $done) {
                $skipped[] = $reservation->confirmation_number;
            }
        }

        return ['assigned' => $assigned, 'skipped' => $skipped];
    }

    /**
     * Gece gece kota (Fidelio Block → Grid): $grid[oda tipi id][Y-m-d] = oda sayısı. Alınan oda sayısının altına inilemez;
     * bırakılmış (released) geceye yeni sayı girilirse bırakma sıfırlanır.
     *
     * @param  array<int|string, array<string, int|string|null>>  $grid
     */
    /**
     * @param  array<int, array<string, mixed>>  $grid  oda tipi => tarih => kota
     * @param  array<int, array<string, mixed>>  $rates  oda tipi => tarih => gece fiyatı (boş = fiyat kodu); yeni alınan / yeniden fiyatlanan gecelere uygulanır
     */
    public function saveInventory(Block $block, array $grid, array $rates = [], ?string $overbookReason = null): int
    {
        return DB::transaction(function () use ($block, $grid, $rates, $overbookReason) {
            AvailabilityService::lockRoomTypes((int) $block->property_id);   // iptal / tarih değişikliği gibi: oda tipi kotadan önce
            $this->recountPickup($block);
            $heldBefore = $this->heldRooms($block);
            $rows = DB::table('pms_block_inventory')->where('block_id', $block->id)->get()->keyBy(fn ($r) => $r->room_type_id.'|'.substr((string) $r->date, 0, 10));
            $changed = 0;
            foreach ($grid as $typeId => $days) {
                foreach ((array) $days as $date => $value) {
                    $row = $rows[$typeId.'|'.$date] ?? null;
                    if (! $row || $value === null || $value === '' || (int) $value === (int) $row->allotted) {
                        continue;
                    }
                    $value = max(0, (int) $value);
                    if ($value < (int) $row->picked_up && $value < (int) $row->allotted) {   // aşılmış kotayı artırmak serbest
                        throw new ReservationException(__('pms.err.block_below_pickup', ['date' => CarbonImmutable::parse($date)->format('d.m.Y'), 'picked' => $row->picked_up]));
                    }
                    DB::table('pms_block_inventory')->where('id', $row->id)->update(['allotted' => $value, 'released' => 0]);
                    $changed++;
                }
            }
            if ($changed) {
                $this->availability->rebuild($block->property_id, $block->start_date->toImmutable(), $block->end_date->toImmutable());
                $this->assertCapacity($block, $heldBefore, $overbookReason);
            }
            // Düşük (b): gece fiyatı (Suite8 block rate per night)
            foreach ($rates as $typeId => $days) {
                foreach ((array) $days as $date => $value) {
                    $row = $rows[$typeId.'|'.$date] ?? null;
                    $new = $value === null || $value === '' ? null : round((float) $value, 2);
                    if ($row && ($row->rate_override === null ? $new !== null : ($new === null || abs((float) $row->rate_override - $new) > 0.004))) {
                        DB::table('pms_block_inventory')->where('id', $row->id)->update(['rate_override' => $new]);
                        $changed++;
                    }
                }
            }

            return $changed;
        });
    }

    /**
     * Opsiyon / bırakma (Fidelio cutoff, release days): gece kapanışında yeni iş gününe göre çalışır.
     *  - Opsiyon (cutoff) tarihi geçmiş bloklarda bugünden sonraki bütün gecelerin alınmamış odaları,
     *  - "bırakma günü" girilmiş bloklarda geceye o kadar gün kalmışsa o gecenin alınmamış odaları
     * bırakılır (released): bloktan düşer, otelin genel müsaitliğine döner. Alınmış odalar etkilenmez.
     *
     * @return array{blocks_released: int, rooms_released: int}
     */
    public function releaseDue(int $propertyId, string $businessDate): array
    {
        $bd = CarbonImmutable::parse($businessDate);
        $blocks = Block::query()->where('property_id', $propertyId)->where('status', '<>', 'cancelled')->where('end_date', '>', $businessDate)
            ->where(fn ($q) => $q->where('cutoff_date', '<', $businessDate)->orWhere('release_days', '>', 0))->get();
        $count = 0;
        $rooms = 0;
        foreach ($blocks as $block) {
            DB::transaction(function () use ($block, $propertyId, $businessDate, $bd, &$count, &$rooms) {
                AvailabilityService::lockRoomTypes($propertyId);   // oda tipi kotadan önce
                $this->recountPickup($block);
                $until = $block->cutoff_date && $block->cutoff_date->toImmutable()->lt($bd) ? $block->end_date->toImmutable() : $bd->addDays((int) $block->release_days);
                $released = (int) DB::table('pms_block_inventory')->where('block_id', $block->id)->where('date', '>=', $businessDate)->where('date', '<=', $until->toDateString())
                    ->whereRaw('allotted > picked_up + released')->sum(DB::raw('allotted - picked_up - released'));
                if ($released > 0) {
                    DB::table('pms_block_inventory')->where('block_id', $block->id)->where('date', '>=', $businessDate)->where('date', '<=', $until->toDateString())
                        ->whereRaw('allotted > picked_up + released')->update(['released' => DB::raw('allotted - picked_up')]);
                    $this->availability->rebuild($propertyId, $bd, $block->end_date->toImmutable());
                    $count++;
                    $rooms += $released;
                }
            });
        }

        return ['blocks_released' => $count, 'rooms_released' => $rooms];
    }

    /**
     * Toplu çıkış: bugün çıkan, içerideki seçili rezervasyonlar. Tekli çıkışın kuralları (HATA-57): çıkış uyarısı ya da elde tutulan
     * güvence depozitosu olan üye onaylanmadan ($confirmed) çıkarılmaz, "held" listesinde iletileriyle döner; çıkan üyenin onaylı kart
     * provizyonları bırakılır.
     *
     * @param  list<int>  $ids
     * @param  array<int, EarlyLateDecision>  $fees  Late Departure Ask: listede gösterilen ücretin kararı (rezervasyon => karar)
     * @return array{checked_out: int, errors: list<string>, held: array<int, string>, fees: array<int, float>}
     */
    public function checkOutMany(Block $block, array $ids, ?int $userId, bool $confirmed = false, array $fees = []): array
    {
        $bd = Property::query()->findOrFail($block->property_id)->current_business_date->toDateString();
        $options = app(ReservationOptionsService::class);
        $count = 0;
        $errors = [];
        $held = [];
        $asked = [];
        foreach ($this->members($block, $ids)->where('status', 'in_house') as $reservation) {
            if ($reservation->departure_date->toDateString() > $bd) {
                $errors[] = $reservation->confirmation_number.': '.__('pms.err.block_not_due');

                continue;
            }
            $messages = $options->messagesFor($reservation, 'check_out');
            if ($deposit = $options->depositHeld($reservation)) {
                $messages[] = __('pms.opt.deposit_held', ['amount' => ReservationOptionsService::formatHeld($deposit)]);
            }
            if ($ask = isset($fees[$reservation->id]) ? null : app(EarlyLateFeeService::class)->question($reservation, 'late_departure')) {
                $messages[] = $this->feeMessage($ask);
                $asked[$reservation->id] = $ask['amount'];
            }
            if ($messages && (! $confirmed || $ask)) {
                $held[$reservation->id] = $this->memberLabel($reservation).': '.implode(' · ', $messages);

                continue;
            }
            $late = 0.0;
            try {
                $this->reservations->postDayUse($reservation, $userId);   // HATA-124: ücret çıkış işleminin dışında yazılır, reddedilse de kalır
                $this->reservations->settleAllowances($reservation, $userId);   // HATA-127: hak alacağı da öyle
                $fee = $fees[$reservation->id] ?? null;
                $late = $this->reservations->postLateDeparture($reservation, $userId, $fee);
                DB::transaction(function () use ($reservation, $userId, $options, $fee) {
                    $this->reservations->checkOut($reservation, $userId, $fee);
                    $options->releaseAuthorizations($reservation);   // tekli çıkıştaki gibi kart ön provizyonları bırakılır
                });
                $count++;
            } catch (EarlyLateFeeException $e) {   // gösterilen tutar bu arada değişti: yeni tutarla yeniden sorulur
                $held[$reservation->id] = $this->memberLabel($reservation).': '.$this->feeMessage($e->quote);
                $asked[$reservation->id] = $e->quote['amount'];
            } catch (ReservationException|PostingException $e) {
                $errors[] = $reservation->confirmation_number.': '.($late > 0 ? __('pms.elf.late_posted_short', ['amount' => number_format($late, 2, ',', '.')]).' ' : '').$e->getMessage();
            }
        }

        return ['checked_out' => $count, 'errors' => $errors, 'held' => $held, 'fees' => $asked];
    }

    /**
     * Toplu giriş: bugün gelen, odası atanmış seçili rezervasyonlar. Giriş uyarısı / girişte gösterilecek notu olan üye onaylanmadan
     * ($confirmed) girilmez, "held" listesinde iletileriyle döner (HATA-57: tekli girişte bu iletiler ekranda gösterilir).
     * HATA-94: kirli odalı üyeler ($canDirty = reservations.dirty_check_in) "held" listesinde onaya düşer, yetkisizde "dirty_skipped".
     *
     * @param  list<int>  $ids
     * @param  array<int, EarlyLateDecision>  $fees  Early Arrival Ask: listede gösterilen ücretin kararı (rezervasyon => karar)
     * @return array{checked_in: int, errors: list<string>, held: array<int, string>, dirty_skipped: list<string>, fees: array<int, float>}
     */
    public function checkInMany(Block $block, array $ids, ?int $userId, bool $confirmed = false, bool $canDirty = false, array $fees = []): array
    {
        $options = app(ReservationOptionsService::class);
        $count = 0;
        $errors = [];
        $held = [];
        $dirtySkipped = [];
        $asked = [];
        foreach ($this->members($block, $ids)->whereIn('status', ['confirmed', 'tentative']) as $reservation) {
            // HATA-94: "uyar" kipinde kirli odalı üye — yetkili kullanıcıya listelenir ve onayla girilir; yetkisizde atlanır ve raporlanır
            $dirtyRoom = $this->reservations->dirtyRoomToConfirm($reservation);
            if ($dirtyRoom !== null && ! $canDirty) {
                $dirtySkipped[] = $this->memberLabel($reservation);

                continue;
            }
            $messages = $confirmed ? [] : $options->messagesFor($reservation, 'check_in');
            if (! $confirmed && $dirtyRoom !== null) {
                $messages[] = __('pms.res.dirty_confirm', ['room' => $dirtyRoom]);
            }
            if ($ask = isset($fees[$reservation->id]) ? null : app(EarlyLateFeeService::class)->question($reservation, 'early_arrival')) {
                $messages[] = $this->feeMessage($ask);
                $asked[$reservation->id] = $ask['amount'];
            }
            if ($messages) {
                $held[$reservation->id] = $this->memberLabel($reservation).': '.implode(' · ', $messages);

                continue;
            }
            try {
                $this->reservations->checkIn($reservation, $userId, $confirmed && $canDirty, $fees[$reservation->id] ?? null);
                $count++;
            } catch (EarlyLateFeeException $e) {
                $held[$reservation->id] = $this->memberLabel($reservation).': '.$this->feeMessage($e->quote);
                $asked[$reservation->id] = $e->quote['amount'];
            } catch (ReservationException $e) {
                $errors[] = $reservation->confirmation_number.': '.$e->getMessage();
            }
        }

        return ['checked_in' => $count, 'errors' => $errors, 'held' => $held, 'dirty_skipped' => $dirtySkipped, 'fees' => $asked];
    }

    /** @param array<string, mixed> $quote */
    private function feeMessage(array $quote): string
    {
        return __('pms.elf.bulk_'.$quote['type'], ['amount' => number_format((float) $quote['amount'], 2, ',', '.').' '.$quote['currency'], 'n' => $quote['hours']]);
    }

    private function memberLabel(Reservation $reservation): string
    {
        return trim($reservation->confirmation_number.' '.($reservation->room?->number ? '('.$reservation->room->number.') ' : '').($reservation->profile?->display_name ?? ''));
    }

    /**
     * Grup ana hesabı (master): yoksa açılır; seçili üyelerin oda ve pansiyon ücretleri gece kapanışında bu hesaba yazılır.
     *
     * @param  list<int>  $ids
     */
    public function routeToMaster(Block $block, array $ids, ?int $userId): Folio
    {
        return DB::transaction(function () use ($block, $ids, $userId) {
            $master = $this->master($block) ?? $this->folios->saveAccount($block->property_id, [
                'type' => 'master', 'name' => mb_substr($block->name, 0, 100), 'payee_profile_id' => $block->profile_id,
                'valid_from' => $block->start_date->toDateString(), 'valid_until' => $block->end_date->toDateString(),
                'notes' => "Blok {$block->code} ana hesabı",
            ], null, $userId);
            if (! $block->master_folio_id) {
                $block->update(['master_folio_id' => $master->id]);
            }
            foreach ($this->members($block, $ids)->whereNotIn('status', ['cancelled', 'no_show', 'checked_out']) as $reservation) {
                DB::table('pms_routing_rules')->updateOrInsert(
                    ['source_reservation_id' => $reservation->id, 'target_type' => 'folio', 'target_folio_id' => $master->id],
                    ['property_id' => $block->property_id, 'transaction_code_id' => null, 'transaction_code_group_id' => null, 'is_active' => true,
                        'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            }

            return $master;
        });
    }

    /** @param list<int> $ids */
    public function removeRouting(Block $block, array $ids): int
    {
        $master = $this->master($block);

        return $master ? DeletedRows::of('block', $block->id, (int) $block->property_id, DB::table('pms_routing_rules')
            ->whereIn('source_reservation_id', $this->members($block, $ids)->pluck('id'))->where('target_folio_id', $master->id)) : 0;
    }

    public function master(Block $block): ?Folio
    {
        return $block->master_folio_id ? Folio::query()->find($block->master_folio_id) : null;
    }

    /** @return Collection<int, Reservation> */
    private function members(Block $block, array $ids): Collection
    {
        return Reservation::query()->where('block_id', $block->id)->whereIn('id', $ids)->orderBy('id')->get();
    }

    private function guestProfile(Block $block, ?string $name, ?int $userId): int
    {
        if ($name === null) {
            $last = $block->name;
            $first = null;
        } elseif (str_contains($name, ',')) {
            [$last, $first] = array_map('trim', explode(',', $name, 2));
        } else {
            $parts = preg_split('/\s+/', $name);
            $last = array_pop($parts);
            $first = implode(' ', $parts) ?: null;
        }
        $last = mb_substr($last, 0, 100);

        return DB::table('pms_profiles')->insertGetId([
            'property_id' => $block->property_id, 'type' => 'individual', 'last_name' => $last, 'first_name' => $first,
            'display_name' => $first ? "{$last}, {$first}" : $last, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function profileType(?int $id): ?string
    {
        return $id ? DB::table('pms_profiles')->where('id', $id)->value('type') : null;
    }

    public static function businessDate(int $propertyId): CarbonImmutable
    {
        return Property::query()->findOrFail($propertyId)->current_business_date->toImmutable();
    }
}
