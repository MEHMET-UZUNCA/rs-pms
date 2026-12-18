<?php

namespace App\Domain\Reservations\Support;

/**
 * Paylaşımlı oda (share) istatistik kuralı — HATA-139, Suite8: paylaşılan oda bir satılan oda sayılır, kişiler ayrı ayrı sayılır.
 * Bir gece satırı odayı sayar, ancak aynı share grubunda daha küçük numaralı (birincil paylaşan) bir rezervasyonun o tarihte iptal
 * olmayan gecesi yoksa. Gece kapanışı istatistiği (DailyStatistics, DimensionStatistics), pms:statistics-backfill ve raporlar
 * (ReportBuilder) aynı kuralı kullanır. Boyut (segment, kaynak, fiyat kodu …) satırlarında oda birincil paylaşanın boyutuna yazılır.
 */
final class ShareRoom
{
    /** Bu durumlardaki rezervasyonun gecesi birincil paylaşan sayılır (ReportBuilder ile aynı). */
    public const PRIMARY_STATUSES = "'confirmed', 'in_house', 'checked_out', 'tentative'";

    /** SQL koşulu: $night takma adlı gece satırı odayı sayar mı (birincil paylaşan ya da paylaşımsız). */
    public static function primaryNight(string $night): string
    {
        return "NOT EXISTS (SELECT 1 FROM pms_reservations rs_self JOIN pms_reservations rs_prev ON rs_prev.share_group_id = rs_self.share_group_id AND rs_prev.id < rs_self.id
            JOIN pms_reservation_nights ns_prev ON ns_prev.reservation_id = rs_prev.id WHERE rs_self.id = {$night}.reservation_id AND ns_prev.stay_date = {$night}.stay_date
            AND ns_prev.status <> 'cancelled' AND rs_prev.status IN (".self::PRIMARY_STATUSES.'))';
    }

    /** 1 / 0: gece satırı odayı sayıyorsa 1. */
    public static function primaryFlag(string $night): string
    {
        return '(CASE WHEN '.self::primaryNight($night).' THEN 1 ELSE 0 END)';
    }
}
