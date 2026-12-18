<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\CreditLimitException;
use App\Domain\Cashiering\Models\Folio;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Folyo kredi limiti (Suite8 Credit Limit) — tek kaynak: kasada kayıt uyarısı, aşım listesi ve gece denetimi raporu (A4) bunu kullanır.
 *  - Limit çözümü (SORU-21, Suite8): folyoda ya da rezervasyonda "Kredi limiti yok" işareti varsa limitsiz; yoksa folyonun kendi limiti →
 *    rezervasyonun limiti → Genel Ayarlar → Fatura → "Varsayılan kredi limiti" (varsayılan 0 = otelde limit denetimi yok). Folyo /
 *    rezervasyonda boş limit = varsayılan limit; 0 girilirse "limit yok" işareti olur.
 *  - Bakiye kapsamı limitin kaynağına göre: folyo limiti yalnız o folyonun bakiyesine; rezervasyon limiti ve varsayılan limit rezervasyonun
 *    açık bütün pencerelerinin toplamına (Suite8: rezervasyon bazında) uygulanır. Rezervasyonsuz hesapta (PM / FA) yalnız folyonun kendi limiti.
 *  - Bakiye: folyonun misafir defteri dahil bütün kayıtları (depozito aktarılmış ödemeler alacak olarak düşer).
 */
class CreditLimitService
{
    /** @return array{limit: float, source: string}|null source: folio / reservation / default */
    public function limit(Folio $folio, ?object $reservation = null): ?array
    {
        // $reservation: rezervasyonun credit_limit / credit_limit_unlimited alanları önceden okunmuşsa (liste: folyo başına sorgu yok)
        $reservation ??= $folio->reservation_id
            ? DB::table('pms_reservations')->where('id', $folio->reservation_id)->first(['credit_limit', 'credit_limit_unlimited']) : null;
        if ($folio->credit_limit_unlimited || ($folio->reservation_id && $reservation?->credit_limit_unlimited)) {
            return null;   // SORU-21: bu hesap / rezervasyon varsayılan limitten muaf
        }
        if ($folio->credit_limit !== null && (float) $folio->credit_limit > 0) {
            return ['limit' => (float) $folio->credit_limit, 'source' => 'folio'];
        }
        if ($folio->reservation_id) {
            $reservationLimit = $reservation?->credit_limit;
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

    /**
     * SORU-21: ekrandan gelen limit + "limit yok" işareti → [limit, işaret]. Boş = varsayılan (null, false); 0 ya da işaret = limitsiz
     * (null, true); pozitif tutar = o limit (işaret kalkar).
     *
     * @return array{0: float|null, 1: bool}
     */
    public static function normalizeInput(mixed $limit, bool $unlimited): array
    {
        $amount = $limit !== null && $limit !== '' ? round((float) $limit, 2) : null;
        if ($unlimited || ($amount !== null && $amount <= 0)) {
            return [null, true];
        }

        return [$amount, false];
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
     * Elle kayıttan önce denetim (kasa folyosu, hızlı kayıt): kayıt limiti aşıyorsa CreditLimitException. Amir onayı ($override: yetkili
     * kullanıcının nedeni) varsa kayıt yapılır ve denetim kaydına "credit_limit_override" yazılır. Yalnız borç artıran tutar denetlenir.
     *
     * @return array<string, mixed>|null aşım ayrıntısı (onayla geçildiyse) ya da null
     */
    public function assertWithinLimit(Folio $folio, float $amount, ?string $overrideReason = null, ?int $userId = null): ?array
    {
        if ($amount <= 0) {
            return null;
        }
        $over = $this->exceeds($folio, $amount);
        if (! $over) {
            return null;
        }
        if (trim((string) $overrideReason) === '') {
            throw new CreditLimitException(__('pms.credit.exceeded', ['limit' => self::money($over['limit']), 'balance' => self::money($over['balance']),
                'after' => self::money($over['after']), 'over' => self::money($over['over']), 'source' => __('pms.credit.sources.'.$over['source'])]), $over);
        }
        // açılmamış yönlendirme penceresi (routedFolio open: false) kaydedilmemiştir: onay rezervasyona yazılır
        Audit::record($folio->exists ? 'folio' : 'reservation', (int) ($folio->exists ? $folio->id : $folio->reservation_id), 'credit_limit_override', null,
            $over + ['amount' => round($amount, 2), 'user_id' => $userId] + ($folio->exists ? [] : ['window' => (int) $folio->window]),
            trim((string) $overrideReason), (int) $folio->property_id);

        return $over;
    }

    /**
     * Ekrandan gelen amir onayı: "credit_override" işaretli ve kullanıcının cashiering.credit_override yetkisi varsa neden (zorunlu);
     * yetkisizin işareti yok sayılır (null → limit aşımı reddedilir).
     */
    public static function overrideReason(Request $request): ?string
    {
        if (! $request->boolean('credit_override') || ! Gate::allows('permission', 'cashiering.credit_override')) {
            return null;
        }
        $reason = trim((string) $request->input('credit_reason'));
        if ($reason === '') {
            throw ValidationException::withMessages(['credit_reason' => __('pms.credit.err_reason')]);
        }

        return mb_substr($reason, 0, 200);
    }

    private static function money(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }

    /**
     * Limiti aşan açık hesaplar (kasa listesi, gece denetimi A4 raporu). Rezervasyon kapsamlı limit rezervasyon başına bir satır verir.
     *
     * @return Collection<int, object{folio_id: int, folio_number: string, reservation_id: ?int, confirmation_number: ?string, guest: ?string, room: ?string, limit: float, source: string, balance: float, over: float}>
     */
    public function overLimit(int $propertyId): Collection
    {
        return GlobalSettings::remember(fn () => $this->collectOverLimit($propertyId));   // varsayılan limit bir kez okunur
    }

    private function collectOverLimit(int $propertyId): Collection
    {
        $folios = Folio::query()->where('pms_folios.property_id', $propertyId)->where('pms_folios.status', 'open')
            ->leftJoin('pms_reservations as r', 'r.id', '=', 'pms_folios.reservation_id')
            ->where(fn ($q) => $q->whereNull('pms_folios.reservation_id')->orWhereIn('r.status', ['in_house', 'confirmed']))
            ->orderBy('pms_folios.reservation_id')->orderBy('pms_folios.window')
            ->get(['pms_folios.*', 'r.credit_limit as res_credit_limit', 'r.credit_limit_unlimited as res_credit_limit_unlimited']);
        $seen = [];
        $rows = collect();
        foreach ($folios as $folio) {
            // performans: rezervasyonun limit alanları folyo sorgusundan (folyo başına iki sorgu yerine)
            $limit = $this->limit($folio, (object) ['credit_limit' => $folio->res_credit_limit, 'credit_limit_unlimited' => $folio->res_credit_limit_unlimited]);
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
