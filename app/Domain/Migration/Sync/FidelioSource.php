<?php

namespace App\Domain\Migration\Sync;

/** Fidelio veritabanından satır okuyan kaynak (canlıda ODBC; testte sahte). Kolon adları büyük harf (PROISV). */
interface FidelioSource
{
    /** Varlığın toplam kayıt sayısı (rezervasyonda rezervasyon, gece değil). Ağır sorgu: yalnız ekrandaki *Toplamı say* ile. */
    public function count(string $entity): int;

    /**
     * Hafif bağlantı denemesi (sayım yok): bağlanır ve tek satır okur; olmazsa hata verir. Türkçe karakter denemesi döner:
     * TR = Oracle'da UNISTR ile üretilen "şğİçöüı"nın PHP'ye geliş hâli, CS = veritabanı karakter kümesi (NLS_LANG denetimi).
     *
     * @return array{TR: ?string, CS: ?string}
     */
    public function ping(): array;

    /**
     * Bir pencere, yeniden eskiye (docs/06 §6.6). View'ın tamamı sıralanmaz: önce pencere süzülür, sıralama yalnız pencerenin içinde,
     * en çok $limit kayıt (rezervasyonda rezervasyon; geceleri bütünüyle).
     *  - ['strategy' => 'id', 'upper' => üst (hariç), 'span' => genişlik, 'floor' => ?taban (hariç), 'null_dates' => bool, 'stop_at' => ?Y-m-d]:
     *    kimlik aralığı, kimlik büyükten küçüğe.
     *  - ['strategy' => 'date', 'from' => Y-m-d, 'to' => Y-m-d (hariç), 'key' => ?Y-m-d H:i:s, 'id' => ?kimlik]: tarih penceresi,
     *    (tarih, kimlik) büyükten küçüğe, pencere içinde keyset.
     *
     * @param  array<string, mixed>  $window
     * @return iterable<array<string, mixed>>
     */
    public function page(string $entity, array $window, int $limit): iterable;

    /**
     * Son page() çağrısında pencere sorgusunun döndürdüğü satır sayısı (ROWNUM tavanıyla karşılaştırılır). "Dolu" buna göre anlaşılır,
     * ayrık kimlik sayısına göre değil: aynı kimliğin birden çok satırı pencereyi doldurduğunda geri kalan kimlikler atlanmasın.
     */
    public function windowRows(): int;

    /**
     * Profil başına Fidelio konaklama / gelir özeti (kimlik listesiyle): PROFILE_ID, STAYS, NIGHTS, FIRST_STAY, LAST_STAY, ROOM_REVENUE,
     * OTHER_REVENUE; yalnız $before'dan önce ayrılanlar. $exclude'daki rezervasyonlar (RS PMS'te olanlar) özetten düşülür (çift sayım yok).
     *
     * @param  list<string>  $ids
     * @param  list<string>  $exclude  RESERVATION_ID
     * @return list<array<string, mixed>>
     */
    public function profileStats(array $ids, string $before, array $exclude = []): array;

    /**
     * Rezervasyon başına konaklama özeti (PRO_ISV_RESERVATIONREVENUE): RESERVATION_ID, PROFILE_ID, NIGHTS, FIRST_STAY, LAST_STAY,
     * ROOM_REVENUE, OTHER_REVENUE. İstatistik kesiminden sonra Fidelio'da çıkış yapmış, RS PMS'e gelmemiş konaklamalar için (inceleme Y8).
     *
     * @param  list<string>  $reservationIds
     * @return list<array<string, mixed>>
     */
    public function stayStats(array $reservationIds): array;

    /** En büyük kimlik (kimlik penceresinin başlangıcı); view boşsa null. */
    public function maxId(string $entity): ?string;

    /**
     * İçerideki misafirlerin rezervasyon kimlikleri (büyükten küçüğe), bir kez okunur: durum süzgeci + iş gününden $days gün öncesinden
     * yarına dek geliş aralığı. Daha önce gelenler olağan kimlik pencereleriyle aktarılır.
     *
     * @return list<string>
     */
    public function inHouseIds(int $days, string $businessDate): array;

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

    /**
     * Gün aralığıyla okunan view'ın (OdbcFidelioSource::BY_DATE: room_beds, ooo_beds) [from, to) satırları.
     *
     * @return iterable<array<string, mixed>>
     */
    public function rowsByDate(string $entity, string $from, string $to): iterable;

    /** Günlük view'ın $before'dan önceki en eski günü (YYYY-MM-DD) ya da satır yoksa null. Envanter geçmişinin sınırı (tek sorgu). */
    public function oldestDate(string $entity, string $before): ?string;

    /** Fidelio'nun son kapanan günü (Y-m-d; gün sonu kuralıyla), bulunamazsa null. */
    public function closedDate(): ?string;
}
