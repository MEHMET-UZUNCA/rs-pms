<?php

namespace App\Domain\Migration\Center;

/**
 * Eski PMS kaynağı (Fidelio Suite8 bugün; Opera, Protel, Elektraweb … sonra). Geçiş Merkezi ve canlı eşitleme yalnız bu sözleşmeyi bilir;
 * kaynağa özgü bağlantı, sorgu ve aktarım kuralları bağdaştırıcıda kalır. Yeni kaynak: bu arayüzü uygula, SourceRegistry::PMS'e ekle.
 */
interface PmsSourceAdapter
{
    public function key(): string;

    /** Aktarılan kayıtların legacy_system değeri (ör. fidelio). */
    public function legacySystem(): string;

    /** Eşitlemenin işlemlere yazdığı kaynak adı (ör. fidelio_sync). */
    public function syncSource(): string;

    /** Kaynağın kendi ayar ekranı (bağlantı, dilim aktarımı). */
    public function setupRoute(): ?string;

    /**
     * Ön koşullar ($deep: kaynağa bağlanmayı da dene): her biri ['key' => …, 'ok' => bool|null (null: denetlenemedi), 'detail' => açıklama].
     *
     * @return list<array{key: string, ok: ?bool, detail: string}>
     */
    public function prerequisites(int $propertyId, bool $deep): array;

    /** Profil / rezervasyon dilim aktarımının otomatik çalışması (kaynağın kendi ayarında). @return array{enabled: bool, every_minutes: int} */
    public function transfer(int $propertyId): array;

    public function setTransfer(int $propertyId, bool $enabled, int $everyMinutes, ?int $userId): void;

    /**
     * Canlı eşitleme penceresi: içerideki misafirler, geliş ya da çıkışı dünden N gün sonrasına kadar olanlar, son değişenler.
     * Ortak biçim: ['id' => eski no, 'status' => confirmed|tentative|in_house|checked_out|cancelled|no_show|waitlist|inquiry,
     * 'room' => oda no|null, 'arrival' => Y-m-d, 'departure' => Y-m-d, 'name' => misafir, 'raw' => kaynağın satırları].
     *
     * @return list<array<string, mixed>>
     */
    public function liveReservations(int $propertyId, int $daysAhead): array;

    /**
     * Yeni / değişmiş rezervasyonları kaynağın aktarım kurallarıyla yazar (eksik profiller getirilir).
     *
     * @param  list<array<string, mixed>>  $records  liveReservations() kayıtları; isteğe bağlı 'keep' => [dates|room|pax|rate]: RS PMS'te
     *                                              elle değiştirilmiş, üzerine yazılmayacak alan grupları (docs/18 §3)
     * @return array<string, mixed> aktarım sonucu
     */
    public function import(int $propertyId, array $records, ?int $userId): array;

    /**
     * Mutabakat: rezervasyon başına eski PMS folyo bakiyesi (pencereler toplamı).
     *
     * @param  list<string>  $ids
     * @return array<string, float>
     */
    public function balances(int $propertyId, array $ids): array;

    /**
     * Mutabakat: günün kayıtları — ['dc' => departman kodu, 'room' => oda, 'amount' => tutar, 'check' => POS çek no|null, 'reservation' => eski no|null].
     *
     * @return list<array<string, mixed>>
     */
    public function postings(int $propertyId, string $date): array;

    /** Oda geliri departman kodları (Fidelio DC 100). @return list<string> */
    public function roomRevenueCodes(): array;
}
