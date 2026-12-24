# 26. Suite8 uyum kontrolü (ön büro / finans)

Bu bölüm Rezervasyon, Profiller, Fiyatlar ve paketler, Kasa, Cari hesaplar (A/R) ve Arayüzler (Simphony, santral / FIAS, Logo) modüllerinin
Suite8 davranışıyla karşılaştırmasıdır (Geliştirici 1, 18.12.2026). docs/24'teki finans kontrolünün devamıdır: orada bakılan folyo, split /
transfer, döviz, kasa kapanışı ve raporlar burada tekrarlanmaz. Oda / HK tarafı docs/25'te. Her satırda Suite8'deki davranış, RS PMS'teki önceki
durum ve yapılan iş yer alır. Otel kararı gereken yerlerde Suite8 varsayılanı uygulandı ve ayarla değiştirilebilir bırakıldı; bunlar
"Varsayılan (Suite8)" diye işaretlidir.

## Düzeltilenler

| Konu | Suite8 | Önceki durum | Şimdi |
|---|---|---|---|
| Do Not Move | Rezervasyonda "Do not move" işaretliyse oda değiştirilemez | `is_room_locked` alanı vardı ama hiçbir yerde kullanılmıyordu | Kartta "Oda değiştirilmez"; Room Rack, oda değişimi ve kart odayı değiştiremez / kaldıramaz (docs/07). Kartta işaret aynı kayıtta kaldırılıp oda değiştirilebilir; işaretleme oda değişikliğinden sonra uygulanır |
| Copy Reservation | Rezervasyondan aynı misafir ve kodlarla yeni rezervasyon | Yoktu; her şey yeniden girilir | Kartta "Kopyala": misafir, oda tipi, fiyat kodu, kişi, kodlar, firma / acenta, garanti; oda ve notlar kopyalanmaz |
| Profil istatistiği | Profilde konaklama, gece, gelir, iptal, no-show | `pms_profile_stats` tablosu vardı ama doldurulmuyordu; yalnız konaklama listesi | Profil özetinde anlık hesaplanır (`ProfileStatistics`); şirket / acentada bağlı rezervasyonlar |
| Konaklama geçmişinde oda geliri (H2-6) | Geçmiş / çıkış yapmış konaklamada kaydedilmiş oda geliri, gelecekte planlanan | Geçmiş listesi planlanan tutarı (`total_room_amount`), istatistik satırı kaydedileni gösteriyordu | Varsayılan (Suite8): içeride, çıkış yapmış ve no-show konaklamada kaydedilmiş oda geliri (istatistik satırıyla aynı sorgu, `ProfileStatistics::withRoomRevenue`), gelecek konaklamada planlanan tutar (soluk, ipucu "Planlanan") |
| Profil bağlantı seçicisi (H2-7) | Bağlantı türünün kabul ettiği profiller listelenir | "Çalıştığı firma" / "Rezervasyon yapan" türünde kişi profilleri öneriliyor, kayıtta reddediliyordu | Varsayılan (Suite8): seçici bağlantı türünü arama isteğine ekler; firma isteyen türde kişi profilleri (birey, rezervasyon yapan, ilgili kişi) önerilmez. Kayıt ve seçici aynı kural (`ProfileExtrasService::excludedTypes`); tür değişince seçim temizlenir |
| Profil kopya araması | Ad ve soyadla da aday gösterir | Yalnız belge, doğum tarihi ve iletişimle | Ad + soyad (harf / aksan duyarsız); şirket / acente / kaynak / grupta şirket adı. Rezervasyon kartı, refakatçi ve Profiller → Yeni aynı servisi kullanır (H2-2); düzenlemede ad ölçütü sorulmaz. Varsayılan (Suite8): açık; `profile.duplicate_search_name_only` (SORU-29) |
| Birleştirilmiş profil | Düşen profil salt okunur, yaşayan profile götürür | Açılıp düzenlenebiliyordu | Düşük w. Varsayılan (Suite8): kart salt okunur, uyarı şeridinde yaşayan profile bağlantı; kaydet / ek / anonimleştir 403; rezervasyon, blok, cari, folyo ödeyicisi, kasa hareketinde seçilemez (422). Blok formu, hesap (FA) ödeyici ve cari listelerinde görünmez; kaydın profili birleştirilmişse seçili kalır, yaşayan profil adıyla belirtilir (`ProfileOptions`, QA br) |
| "Bugün iptal edilenler" | Bugün iş günüdür | Takvim günüyle (gece yarısıyla kapanış arası kayboluyordu) | Düşük z. Varsayılan (Suite8): Rezervasyon Navigatörü iptal görünümü iş günü penceresiyle (önceki gece kapanışının bitişinden şimdiye; kapanış yoksa iş gününün başından). Ortak kural: `BusinessDayWindow::start` |
| Telefon biçimi | Numara karşılaştırması biçimden bağımsız | "0555…" ile "+90555…" farklı sayılıyordu | Ülke koduyla normalize; Varsayılan 90, `profile.phone_country_code` |
| Günübirlik çıkış | Ücret çıkıştan önce yazılır, çıkış reddedilse de kalır | Reddedilen çıkışla ücret de geri alınıyordu | Çıkıştan önce ve ayrı yazılır; iletide ödenecek tutar, bakiye eksiyse iade edilecek tutar (HATA-124, düşük o) |
| "Credit" paket hakkı çıkışta | Kullanılmayan hak alacağı yazılır, iade edilir | Alacak reddedilen çıkışla geri alınıyor, misafir çıkamıyordu | Çıkıştan önce ayrı yazılır; iletide iade tutarı (HATA-127) |
| Simphony iptali ve paket hakkı | Çek bazında netleştirme: iptal önce misafirin payını azaltır | İptal önce hakkı geri veriyordu | Çek bazında; önce misafir payı, kalanı hakka (HATA-129) |
| Depozito talepleri (iki döviz) | Aynı dövizle ödeme önce kendi dövizindeki talebe | EUR ödeme son tarihi önce gelen TRY talebine gidiyordu | İki geçiş: önce aynı döviz, sonra artan başka döviz (SORU-26) |
| Depozito iadesi | İade, o dövizde tutulan depozitoyla sınırlı | Sınır toplam tutardı | Döviz bazında sınır |
| Cari ekstre yaşlandırması | Yaşlandırma toplamı = ekstre kapanışı | Eşlenmemiş tahsilat yoktu, iş gününe göreydi | Dönem sonuna göre, eşlenmemiş tahsilat ayrı kova, toplam satırı |
| KVKK anonimleştirme (kaldırıldı: otel kararı, misafir verisi silinmez) | Arayüz kayıtlarında misafir adı kalmaz | Simphony'nin "oda/SOYAD" biçimi kalıyordu | Misafirin kendi odası ve tarih aralığındaki çeklerde soyad maskelenir |
| Logo fişi | Fiş açıklaması kullanıcı metni | Defter satırında iç anahtar "[deposit] …" fişe gidiyordu | Anahtar satır tablosunda (`source_key`) |
| Logo "son 90 gün" | Otelin iş günü | Sunucu saati | İş günü |
| Logo yeniden üretim | Aktarılmış fiş önce Logo'da ters kayıtla kapatılır | Uyarı ve gerekçe yoktu | Aktarılmış partide uyarı, gerekçe zorunlu, denetim kaydında |

## Uyumlu bulunanlar

- **Rezervasyon durumları.** Opsiyon, kesin, bekleme listesi (waitlist; gelişi geçince gece kapanışı iptal eder), inquiry, iptal / reinstate, no-show,
  giriş ve çıkışı geri alma (aynı iş günü), walk-in, günübirlik, complimentary / house use, pseudo oda. docs/24 §10.
- **Paylaşım (share) ve yönlendirme (routing).** Paylaşan rezervasyonlar aynı odada; yönlendirme kuralı işlem koduna göre başka pencereye,
  odaya ya da finansal hesaba. Sabit ücretler gece kapanışında.
- **Uyarılar ve izler.** Giriş / çıkış uyarıları ilk denemede gösterilir, "yine de" ile geçilir; izler (traces) ve doğum günü izi; turnaway, logbook,
  emanet, uyandırma (santrale WR / WC).
- **Bloklar.** Allotment, pickup, bırakma tarihi, blok çıkışı; bloktan oda düşürme.
- **Depozito ve iptal politikaları.** Talepler, kısmi ödeme, döviz bazında karşılama, girişte depozito defterinden misafir defterine aktarım, iptal
  cezası, no-show cezası yalnız garantiliye (Varsayılan (Suite8)). docs/22.
- **Profiller.** Bireysel, şirket, acenta, kaynak, grup; birleştirme (istatistik ve bağlantılar taşınır), kara liste uyarısı (rezervasyonu engellemez),
  VIP, tercihler, ilişkiler, üyelikler, anlaşmalı fiyatlar, belge no ile arama.
- **Fiyatlar.** Türetilmiş fiyat kodları, kısıtlar (min / max kalış, CTA / CTD; docs/21), gün tipleri, promosyon, doluluğa göre fiyat, guardrail,
  elle fiyat nedenli, gece gece fiyat, Multiboard (pansiyon farkı fiyata yansıtılabilir).
- **Paketler ve harcama hakkı (allowance).** Gece kapanışında hak, Simphony çekinden düşme, kullanılmayan hakkın kapanışı (`forfeit` Varsayılan
  (Suite8) / `credit`), çıkışta kapanış.
- **Kasa.** Pencereler, ön fatura (advance bill), kart ön provizyonu ve çıkışta bırakma, bakiyeyi cari hesaba aktarma, kredi limiti. docs/24 §1–5.
- **Cari hesaplar.** Şehir hesabı, tahsilat dağıtımı ve geri alma, silme, hesaplar arası aktarım, ekstre, hatırlatma, geçmiş tarihli yaşlandırma.
  docs/17, docs/24 §6.
- **Simphony (IFC8).** Oda / ad sorgusu, oda hesabına yazma, kredi limiti, "no post", iptal, indirim, servis, bahşiş, çek tekrarında çift yazmama,
  gece kapanışı sırasında gelen çekin sonra yazılması. docs/04.
- **Santral / TV (FIAS).** GI / GO / GC, PS (konuşma ücreti), RE (telefondan oda durumu), uyandırma WR / WC / WA, DND, mesaj lambası ve hat yetkisi
  (elle), DR ile yeniden eşitleme, NS / NE. docs/16.

## Bilinçli farklar

- **Çok odalı tek rezervasyon.** Suite8'de tek kayıtta oda sayısı olabilir; RS PMS'te her oda ayrı rezervasyon (blok ve pickup ile). docs/24 §10.
- **Profil istatistiği tablosu.** Suite8 istatistiği gece kapanışında toplar; RS PMS anlık hesaplar, `pms_profile_stats` yalnız birleştirmede taşınır.

## Büyük işler (koordinatöre)

1. **Fiyat sorgusu (Rate Query) — yapıldı.** Rezervasyon → Fiyat Sorgulama (`/rate-query`): geliş, gece ve kişi için fiyat kodu × oda tipi
   ızgarası; konaklama toplamı, tip başına en az boş oda, kısıtlar (satış dönemi, en az / en çok gece, günlük kapalı / CTA / CTD); hücreden
   dolu rezervasyon kartı. Fiyat hesabı kartla aynı (`RateCalculator`, türetilmiş kodlar dahil). docs/07 §7.3.
2. **Beraberindeki misafirler (accompanying guests) — yapıldı.** Kart → Profiller: var olan kişi profili ya da yeni profil (ad, uyruk, doğum
   tarihi, kimlik), rol (beraberinde / çocuk ve yaş), çıkarma. Sicil kartında kimlikle, içerideki misafirler raporunda ana
   misafirin yanında, Simphony ad sorgusunda ve PROISV kimlik bildirimi listesinde görünür; giriş / çıkış zamanları kişilere de yazılır. docs/03.
   SORU-30, Varsayılan (Suite8): basılı kayıt kartı / polis formunda ana misafirin ve refakatçilerin belge numarası tam basılır
   (Genel ayarlar → Kayıt kartı `registration_card.mask_document_no`, varsayılan kapalı; açılırsa yalnız son 4 hane); ekrandaki rezervasyon
   kartında numara her zaman maskeli.
   SORU-30, Varsayılan (Suite8): adla yeni refakatçi eklenirken yeni profildeki kopya araması çalışır (belge no, soyad + ad + doğum tarihi;
   `profile.duplicate_search_name_only` açıksa soyad + ad da); adaylar kartta listelenir — *Var olanı kullan* ya da *Yine de kaydet*.
3. **Misafir mesajları (Messages) — yapılmayacak.** Otel kararı: kullanılmayacak (docs/eksikler, Messages + Locator). Simphony mesaj / yer
   sorgusuna "bulunamadı" cevabı verilir; mesaj lambası yalnız elle (hat yetkileri).
4. **Simphony satış aktarımı (Akış 2) — açılış kapsamı dışında.** Simphony yalnız oda hesabına yazar (Akış 1); bütün çeklerin aktarımı
   Reporting & Analytics API erişimi gelince ele alınır (eksikler 7). docs/04 §4.3.
5. **Logo gönderimi — otel bilgisi bekleniyor.** PMS tarafı hazır (gönderim taslak); REST / LObjects köprüsü, test şirketi ve hesap planı otelden bekleniyor (eksikler 8). docs/05.
