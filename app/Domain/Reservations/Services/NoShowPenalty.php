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

    /**
     * Rezervasyonda geçerli no-show cezası var mı? Başka pencereye / hesaba aktarılan ceza aktarım zinciri boyunca izlenir (aktarımda
     * kaynak kayıt ters kayıtla kapanır, kopyanın source alanı boştur); düzeltmeyle (adjustment) çevrilmiş ceza geçersizdir.
     */
    public function posted(Reservation $reservation): bool
    {
        $ids = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $reservation->id)
            ->where('p.source', CancellationPenaltyService::SOURCES['no_show'])->where('p.amount', '>', 0)->whereNull('p.reversal_of_id')->pluck('p.id');
        foreach ($ids as $id) {
            if ($this->live((int) $id)) {
                return true;
            }
        }

        return false;
    }

    private function live(int $id, int $depth = 0): bool
    {
        $row = DB::table('pms_postings')->where('id', $id)->first(['id', 'reversed_by_id']);
        if (! $row || $depth > 20) {
            return false;
        }
        if (! $row->reversed_by_id) {
            return true;
        }
        if (DB::table('pms_postings')->where('id', $row->reversed_by_id)->value('kind') !== 'transfer') {
            return false;
        }
        $copy = DB::table('pms_postings')->where('transfer_from_id', $row->id)->value('id');

        return $copy ? $this->live((int) $copy, $depth + 1) : false;
    }
}
