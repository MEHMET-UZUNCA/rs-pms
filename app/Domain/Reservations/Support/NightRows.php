<?php

namespace App\Domain\Reservations\Support;

use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * HATA-150: gece satırının Fidelio bağı (legacy_id = DETAIL_ID) ve gece promosyonları iz bırakmadan gitmez. Süren gece yerinde güncellenir
 * (ReservationService::buildNights); gerçekten kalkan gecenin satırı ve promosyonları değişiklik kaydına (row_deleted) yazılarak silinir.
 */
final class NightRows
{
    /**
     * Kalkan geceleri siler. Fidelio bağı ya da promosyonu olan gece promosyonlarıyla birlikte tek kayıtta izlenir; diğerleri (RS PMS'in
     * kendi hesabı) eskisi gibi izsiz silinir.
     *
     * @param  list<int>  $ids
     */
    public static function delete(int $reservationId, int $propertyId, array $ids): void
    {
        if (! $ids) {
            return;
        }
        $nights = fn (): Builder => DB::table('pms_reservation_nights')->where('reservation_id', $reservationId)->whereIn('id', $ids)->orderBy('id');
        $promoted = DB::table('pms_reservation_night_promotions')->whereIn('reservation_night_id', $ids)->pluck('reservation_night_id')->all();
        $traced = $nights()->where(fn ($q) => $q->whereNotNull('legacy_id')->orWhereIn('id', $promoted ?: [0]))->pluck('id')->all();
        if ($traced) {
            DeletedRows::of('reservation', $reservationId, $propertyId,
                DB::table('pms_reservation_night_promotions')->whereIn('reservation_night_id', $traced)->orderBy('id'), $nights()->whereIn('id', $traced));
        }
        $nights()->delete();
    }

    /** Eşitleme süren gecenin Fidelio kimliğini değiştirir (Fidelio geceyi yeniden açmış): eski kimlik değişiklik kaydında kalır. */
    public static function relinked(int $reservationId, int $propertyId, object $night, ?string $legacyId): void
    {
        $row = ['id' => (int) $night->id, 'stay_date' => substr((string) $night->stay_date, 0, 10)];
        Audit::recordOrFail('reservation', $reservationId, 'updated', ['pms_reservation_nights' => [$row + ['legacy_id' => (string) $night->legacy_id]]],
            ['pms_reservation_nights' => [$row + ['legacy_id' => $legacyId]]], null, $propertyId);
    }

    /** RS PMS'in kendi hesapladığı promosyon satırları: kural ve döviz tutarı yok (Fidelio satırı kuralıyla / döviz tutarıyla gelir). */
    public static function ownPromotions(int $promotionId): Builder
    {
        return DB::table('pms_reservation_night_promotions')->where('promotion_id', $promotionId)
            ->whereNull('rule_code')->whereNull('rule_name')->whereNull('rule_type')->whereNull('foreign_amount');
    }
}
