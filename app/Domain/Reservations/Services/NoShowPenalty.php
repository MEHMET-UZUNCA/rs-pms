<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Models\Posting;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Facades\DB;

/**
 * No-show cezası (SORU-19/8): gece kapanışının çağıracağı tek giriş. Durum değişikliği (no_show) gece kapanışındadır (Geliştirici 2);
 * bu sınıf yalnız cezayı yazar.
 *  - Politika: rezervasyonun ya da fiyat kodunun iptal politikası; yalnız "no-show'da da geçerli" kurallar (CancellationPenaltyService).
 *  - Yazılan tutar hesaplanan tutardır (neden gerekmez); 1. pencereye, ceza departman koduyla, source = no_show_penalty.
 *  - Tekrar çağrı güvenlidir: rezervasyonda çevrilmemiş no-show cezası varsa yeni kayıt atılmaz. Ceza çevrildiyse (elle kaldırıldıysa)
 *    sonraki çağrı yeniden yazar. Rezervasyon satırı kilitlenir; aynı anda iki çağrı tek kayıt atar.
 *  - Ceza yoksa (politika / kural yok, tutar 0) ya da rezervasyon içeride / çıkmış / iptal ise hiçbir şey yazılmaz, null döner.
 */
class NoShowPenalty
{
    public const SKIP_STATUSES = ['in_house', 'checked_out', 'cancelled'];

    public function __construct(private readonly CancellationPenaltyService $penalties) {}

    public function apply(Reservation $reservation, ?int $userId = null): ?Posting
    {
        return DB::transaction(function () use ($reservation, $userId) {
            $r = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if (in_array($r->status, self::SKIP_STATUSES, true) || $this->posted($r)) {
                return null;
            }
            $penalty = $this->penalties->penalty($r, true);
            if (! $penalty || $penalty['amount'] <= 0) {
                return null;
            }

            return $this->penalties->post($r, 'no_show', $penalty['amount'], $penalty['amount'], $userId);
        });
    }

    /** Rezervasyonda geçerli ceza var mı (no-show ya da iptal; HATA-118: aynı rezervasyona ceza iki kez yazılmaz). */
    public function posted(Reservation $reservation): bool
    {
        return $this->penalties->livePostings($reservation)->isNotEmpty();
    }
}
