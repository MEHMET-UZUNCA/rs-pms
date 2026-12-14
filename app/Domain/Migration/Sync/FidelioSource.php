<?php

namespace App\Domain\Migration\Sync;

/** Fidelio veritabanından satır okuyan kaynak (canlıda ODBC; testte sahte). Kolon adları büyük harf (PROISV). */
interface FidelioSource
{
    /** Bağlantıyı dener; varlığın toplam kayıt sayısı. */
    public function count(string $entity): int;

    /**
     * Dilimin satırları.
     *  - profiles: oluşturulma tarihi [from, to); ikisi null ise tarihi boş olanlar.
     *  - reservations: geliş tarihi [from, to) ve kesimden (cutoff) sonra ayrılan ya da içeride olanlar; ikisi null ise yalnız içeridekiler.
     *
     * @return iterable<array<string, mixed>>
     */
    public function rows(string $entity, ?string $from, ?string $to, ?string $cutoff = null): iterable;

    /**
     * Kimlik listesine göre satırlar: profiles ve identities (PROFILE_ID), guests (RESERVATION_ID), balances (POSTING_RES_ID).
     *
     * @param  list<string>  $ids
     * @return iterable<array<string, mixed>>
     */
    public function rowsByIds(string $entity, array $ids): iterable;

    /**
     * Canlı eşitleme penceresi (Geçiş Merkezi): içerideki misafirler + geliş ya da çıkışı dünden $daysAhead gün sonrasına kadar olanlar
     * + son $changedMinutes dakikada değişenler. Gece başına bir satır.
     *
     * @return iterable<array<string, mixed>>
     */
    public function live(int $daysAhead, int $changedMinutes): iterable;

    /**
     * Mutabakat: günün kayıtları (PRO_ISV_POSTINGS, POSTING_DATE = gün).
     *
     * @return iterable<array<string, mixed>>
     */
    public function postingsOn(string $date): iterable;

    /** Fidelio'nun son kapanan günü (Y-m-d; gün sonu kuralıyla), bulunamazsa null. */
    public function closedDate(): ?string;
}
