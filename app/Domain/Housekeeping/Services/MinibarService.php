<?php

namespace App\Domain\Housekeeping\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Services\NumberSequenceService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Kat hizmetlerinde oda oda minibar girişi (B4, Suite8 Minibar Posting). Ücret ürünün (pms_articles) departman koduyla, fiyat × adet
 * olarak yazılır; source = minibar.
 *  - Dolu oda: içerideki misafirin 1. penceresi (oda ücreti izni kapalıysa yazılmaz, santraldeki gibi).
 *  - Bugün çıkış yapmış oda (Suite8 late charge): rezervasyon yeniden açılmaz. Ücret misafir adına açılan "geç ücret" passer-by hesabına
 *    yazılır (ödeyen profil misafir); aynı gün aynı misafirin açık geç ücret hesabı varsa ona eklenir. Ön büro tahsil eder.
 *  - Boş oda: yazılmaz.
 *  - Santral (PBX, FIAS PS/MA) aynı oda, aynı iş günü ve aynı ürün için kayıt yazdıysa kullanıcı onayı istenir (çift kayıt olmasın).
 *  - Aynı form iki kez gönderilirse ikinci kayıt atılmaz (form belirteci + ürün = idempotency anahtarı).
 */
class MinibarService
{
    public function __construct(private readonly PostingService $postings, private readonly FolioService $folios) {}

    /** Minibar listesi: etkin ürünlerden grubu MIN olanlar ya da departman kodu minibar gelir türünde olanlar. */
    public function articles(int $propertyId): Collection
    {
        return DB::table('pms_articles as a')->join('pms_transaction_codes as t', 't.id', '=', 'a.transaction_code_id')
            ->leftJoin('pms_article_groups as g', 'g.id', '=', 'a.article_group_id')
            ->where('a.property_id', $propertyId)->where('a.is_active', true)->where('t.is_active', true)->whereNull('t.deleted_at')
            ->where(fn ($q) => $q->where('g.code', 'MIN')->orWhere('t.revenue_bucket', 'minibar'))
            ->orderBy('a.name')->get(['a.id', 'a.code', 'a.name', 'a.price', 'a.transaction_code_id', 't.code as tc_code']);
    }

    /**
     * Odanın ücretinin nereye yazılacağı.
     *
     * @return array{mode: 'in_house'|'late'|'none', reservation: ?Reservation}
     */
    public function target(int $propertyId, int $roomId, string $businessDate): array
    {
        $inHouse = Reservation::query()->where('property_id', $propertyId)->where('room_id', $roomId)->where('status', 'in_house')->with('profile')->first();
        if ($inHouse) {
            return ['mode' => 'in_house', 'reservation' => $inHouse];
        }
        $departed = Reservation::query()->where('property_id', $propertyId)->where('room_id', $roomId)->where('status', 'checked_out')
            ->where('check_out_business_date', $businessDate)->with('profile')->orderByDesc('checked_out_at')->first();

        return $departed ? ['mode' => 'late', 'reservation' => $departed] : ['mode' => 'none', 'reservation' => null];
    }

    /**
     * Santralden (PBX) aynı oda, aynı iş günü ve aynı ürün için yazılmış kayıtlar.
     *
     * @param  list<int>  $articleIds
     * @return Collection<int, object> ürün id → {code, name, quantity, amount}
     */
    public function pbxDuplicates(int $propertyId, string $roomNumber, string $businessDate, array $articleIds): Collection
    {
        $articles = DB::table('pms_articles')->where('property_id', $propertyId)->whereIn('id', $articleIds)->get(['id', 'code', 'name'])->keyBy('id');
        $calls = DB::table('pms_pbx_calls as c')->join('pms_postings as p', 'p.id', '=', 'c.posting_id')
            ->where('c.property_id', $propertyId)->where('c.room_number', $roomNumber)->where('c.status', 'posted')
            ->where('p.business_date', $businessDate)->whereNull('p.reversed_by_id')->get(['c.raw', 'p.amount']);
        $found = collect();
        foreach ($articles as $id => $a) {
            $hits = $calls->filter(fn ($c) => preg_match('/\|MA'.preg_quote((string) $a->code, '/').'\|/', '|'.$c->raw.'|'));
            if ($hits->isNotEmpty()) {
                $found[$id] = (object) ['code' => $a->code, 'name' => $a->name, 'count' => $hits->count(), 'amount' => round((float) $hits->sum('amount'), 2)];
            }
        }

        return $found;
    }

    /**
     * Girişi yazar.
     *
     * @param  array<int, int>  $quantities  ürün id → adet (0 olanlar atlanır)
     * @return array{postings: int, amount: float, folio: Folio, mode: string}
     */
    public function post(int $propertyId, int $roomId, array $quantities, string $token, ?int $userId): array
    {
        $room = DB::table('pms_rooms')->where('property_id', $propertyId)->where('id', $roomId)->first(['id', 'number']) ?? throw new RuntimeException(__('pms.minibar.err_room'));
        $bd = (string) DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date');
        $bd = substr($bd, 0, 10);
        $articles = $this->articles($propertyId)->keyBy('id');
        $lines = collect($quantities)->map(fn ($q) => (int) $q)->filter(fn ($q, $id) => $q > 0 && $articles->has($id));
        if ($lines->isEmpty()) {
            throw new RuntimeException(__('pms.minibar.err_empty'));
        }
        ['mode' => $mode, 'reservation' => $reservation] = $this->target($propertyId, $roomId, $bd);
        if ($mode === 'none') {
            throw new RuntimeException(__('pms.minibar.err_vacant', ['room' => $room->number]));
        }
        if ($mode === 'in_house' && ! $reservation->room_charges_allowed) {
            throw new RuntimeException(__('pms.minibar.err_no_post', ['room' => $room->number]));
        }

        return DB::transaction(function () use ($propertyId, $room, $bd, $articles, $lines, $mode, $reservation, $token, $userId) {
            $folio = $mode === 'in_house'
                ? (Folio::query()->where('reservation_id', $reservation->id)->where('window', 1)->where('status', 'open')->first() ?? $this->folios->window($reservation, 1))
                : $this->lateFolio($propertyId, $reservation, $room->number, $bd, $userId);
            $count = 0;
            $total = 0.0;
            foreach ($lines as $id => $qty) {
                $a = $articles[$id];
                try {
                    $posting = $this->postings->charge($folio, TransactionCode::query()->findOrFail($a->transaction_code_id), (float) $a->price, (float) $qty,
                        'Minibar '.$a->name, ['source' => 'minibar', 'posted_by' => $userId, 'reference' => mb_substr('MB '.$room->number.' '.$a->code, 0, 50),
                            'idempotency_key' => 'minibar:'.$token.':'.$id]);
                } catch (PostingException $e) {
                    throw new RuntimeException($e->getMessage(), 0, $e);
                }
                if ($posting->wasRecentlyCreated) {
                    $count++;
                    $total += (float) $posting->amount;
                }
            }
            if ($count > 0) {
                Audit::record('reservation', (int) $reservation->id, $mode === 'late' ? 'minibar_late_charge' : 'minibar_posted', null,
                    ['room' => $room->number, 'folio' => $folio->folio_number, 'amount' => round($total, 2),
                        'items' => $lines->map(fn ($q, $id) => $articles[$id]->code.' x'.$q)->values()->all()], null, $propertyId);
            }

            return ['postings' => $count, 'amount' => round($total, 2), 'folio' => $folio, 'mode' => $mode];
        });
    }

    /** Çıkış yapmış misafirin geç ücret (late charge) hesabı: aynı gün açık olanı kullanılır, yoksa passer-by açılır. */
    private function lateFolio(int $propertyId, Reservation $reservation, string $roomNumber, string $bd, ?int $userId): Folio
    {
        $existing = Folio::query()->where('property_id', $propertyId)->where('type', 'passer_by')->where('status', 'open')
            ->where('payee_profile_id', $reservation->profile_id)->where('opened_business_date', $bd)->where('notes', 'late_charge:'.$reservation->id)->first();
        if ($existing) {
            return $existing;
        }

        return Folio::create([
            'property_id' => $propertyId, 'folio_number' => app(NumberSequenceService::class)->next($propertyId, 'folio'), 'type' => 'passer_by', 'window' => 1,
            'status' => 'open', 'name' => mb_substr(__('pms.minibar.late_name', ['room' => $roomNumber, 'guest' => (string) $reservation->profile?->display_name]), 0, 100),
            'notes' => 'late_charge:'.$reservation->id, 'payee_profile_id' => $reservation->profile_id,
            'valid_from' => $bd, 'valid_until' => $bd, 'actual_from' => $bd, 'opened_business_date' => $bd, 'opened_by' => $userId,
        ]);
    }
}
