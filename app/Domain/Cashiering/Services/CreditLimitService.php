<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Models\Folio;
use App\Support\GlobalSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Folyo kredi limiti (Suite8 Credit Limit) — tek kaynak: kasada kayıt uyarısı, aşım listesi ve gece denetimi raporu (A4) bunu kullanır.
 *  - Limit çözümü: folyonun kendi limiti → rezervasyonun limiti → Genel Ayarlar → Fatura → "Varsayılan kredi limiti" (0 / boş = limit yok).
 *  - Bakiye kapsamı limitin kaynağına göre: folyo limiti yalnız o folyonun bakiyesine; rezervasyon limiti ve varsayılan limit rezervasyonun
 *    açık bütün pencerelerinin toplamına (Suite8: rezervasyon bazında) uygulanır. Rezervasyonsuz hesapta (PM / FA) yalnız folyonun kendi limiti.
 *  - Bakiye: folyonun misafir defteri dahil bütün kayıtları (depozito aktarılmış ödemeler alacak olarak düşer).
 */
class CreditLimitService
{
    /** @return array{limit: float, source: string}|null source: folio / reservation / default */
    public function limit(Folio $folio): ?array
    {
        if ($folio->credit_limit !== null && (float) $folio->credit_limit > 0) {
            return ['limit' => (float) $folio->credit_limit, 'source' => 'folio'];
        }
        if ($folio->reservation_id) {
            $reservationLimit = DB::table('pms_reservations')->where('id', $folio->reservation_id)->value('credit_limit');
            if ($reservationLimit !== null && (float) $reservationLimit > 0) {
                return ['limit' => (float) $reservationLimit, 'source' => 'reservation'];
            }
        }
        if (! $folio->reservation_id) {
            return null;   // rezervasyonsuz hesapta (PM / FA / passer-by) yalnız kendi limiti
        }
        $default = (float) GlobalSettings::value((int) $folio->property_id, 'billing', 'default_credit_limit');

        return $default > 0 ? ['limit' => $default, 'source' => 'default'] : null;
    }

    /** Limitin uygulandığı bakiye (folyo limiti → folyo; diğerleri → rezervasyonun açık folyoları). */
    public function balance(Folio $folio, ?string $source = null): float
    {
        $source ??= $this->limit($folio)['source'] ?? 'folio';
        if ($source === 'folio' || ! $folio->reservation_id) {
            return round((float) DB::table('pms_folios')->where('id', $folio->id)->value('balance'), 2);
        }

        return round((float) DB::table('pms_folios')->where('reservation_id', $folio->reservation_id)->where('status', 'open')->sum('balance'), 2);
    }

    /**
     * $additional tutarında kayıt limiti aşar mı? Aşarsa ayrıntı, aşmazsa (ya da limit yoksa) null.
     *
     * @return array{limit: float, source: string, balance: float, after: float, over: float}|null
     */
    public function exceeds(Folio $folio, float $additional = 0.0): ?array
    {
        $limit = $this->limit($folio);
        if (! $limit) {
            return null;
        }
        $balance = $this->balance($folio, $limit['source']);
        $after = round($balance + $additional, 2);

        return $after > $limit['limit'] + 0.005 ? $limit + ['balance' => $balance, 'after' => $after, 'over' => round($after - $limit['limit'], 2)] : null;
    }

    /**
     * Limiti aşan açık hesaplar (kasa listesi, gece denetimi A4 raporu). Rezervasyon kapsamlı limit rezervasyon başına bir satır verir.
     *
     * @return Collection<int, object{folio_id: int, folio_number: string, reservation_id: ?int, confirmation_number: ?string, guest: ?string, room: ?string, limit: float, source: string, balance: float, over: float}>
     */
    public function overLimit(int $propertyId): Collection
    {
        $folios = Folio::query()->where('pms_folios.property_id', $propertyId)->where('pms_folios.status', 'open')
            ->leftJoin('pms_reservations as r', 'r.id', '=', 'pms_folios.reservation_id')
            ->where(fn ($q) => $q->whereNull('pms_folios.reservation_id')->orWhereIn('r.status', ['in_house', 'confirmed']))
            ->orderBy('pms_folios.reservation_id')->orderBy('pms_folios.window')->get(['pms_folios.*']);
        $seen = [];
        $rows = collect();
        foreach ($folios as $folio) {
            $limit = $this->limit($folio);
            if (! $limit) {
                continue;
            }
            $key = $limit['source'] === 'folio' || ! $folio->reservation_id ? 'f'.$folio->id : 'r'.$folio->reservation_id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $balance = $this->balance($folio, $limit['source']);
            if ($balance <= $limit['limit'] + 0.005) {
                continue;
            }
            $res = $folio->reservation_id ? DB::table('pms_reservations as r')->leftJoin('pms_profiles as p', 'p.id', '=', 'r.profile_id')
                ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->where('r.id', $folio->reservation_id)->first(['r.confirmation_number', 'p.display_name', 'rm.number']) : null;
            $rows->push((object) [
                'folio_id' => (int) $folio->id, 'folio_number' => (string) $folio->folio_number, 'reservation_id' => $folio->reservation_id ? (int) $folio->reservation_id : null,
                'confirmation_number' => $res?->confirmation_number, 'guest' => $res?->display_name ?? $folio->name ?? null, 'room' => $res?->number,
                'limit' => $limit['limit'], 'source' => $limit['source'], 'balance' => $balance, 'over' => round($balance - $limit['limit'], 2),
            ]);
        }

        return $rows->sortByDesc('over')->values();
    }
}
