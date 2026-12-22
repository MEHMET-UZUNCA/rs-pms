<?php

namespace App\Domain\Migration\Sync;

/** Fidelio veritabanından satır okuyan kaynak (canlıda ODBC; testte sahte). Kolon adları büyük harf (PROISV). */
interface FidelioSource
{
    /** Varlığın toplam kayıt sayısı (rezervasyonda rezervasyon, gece değil). Ağır sorgu: yalnız ekrandaki *Toplamı say* ile. */
    public function count(string $entity): int;

    /** Hafif bağlantı denemesi (sayım yok): bağlanır ve tek satır okur; olmazsa hata verir. */
    public function ping(): void;

    /**
     * Bir parti, yeniden eskiye (Oracle ROWNUM keyset; docs/06 §6.6). İmleçten (anahtar + kimlik) kesin daha eski en çok $limit kayıt.
     *  - profiles / dated: CREATIONDATE DESC, PROFILE_ID DESC · undated: tarihi boş olanlar, PROFILE_ID DESC.
     *  - reservations / in_house: içerideki misafirlerin bütün gece satırları (sınırsız, otel büyüklüğü kadar) ·
     *    keyed: ARRIVALDATE DESC, RESERVATION_ID DESC ile seçilen $limit rezervasyonun bütün gece satırları.
     *  - postings / keyed: POSTING_DATE DESC, POSTING_ID DESC.
     * $stopAt (Y-m-d) verilirse anahtarı bu tarihten eski kayıt okunmaz.
     *
     * @return iterable<array<string, mixed>>
     */
    public function page(string $entity, string $phase, ?string $afterKey, ?string $afterId, int $limit, ?string $stopAt = null): iterable;

    /**
     * Kimlik listesine göre satırlar: profiles ve identities (PROFILE_ID), reservations ve guests (RESERVATION_ID), balances (POSTING_RES_ID).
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
