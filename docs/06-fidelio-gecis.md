# 6. Fidelio Suite8'den geçiş

Fidelio'da yaklaşık **19 yıllık** veri var. Tamamı yeni sistemin canlı tablolarına doldurulmaz; amaca göre ayrılır.

## 6.1 Veri nereye gider

| Veri | Hedef | Not |
|---|---|---|
| Misafir profilleri | `pms_profiles` + alt tablolar; telefon/e-posta ile tekilleştirme | RS ONE `clients` ile eşleşme (`rsone_client_id`) |
| Şirket, acente, kaynak profilleri | `pms_profiles` (`type`) + `pms_ar_accounts` | Logo cari kodlarıyla eşleştirilir |
| Fiyat kodları, işlem kodları, segment, kaynak kodları | İlgili tanım tabloları | Kodlar korunur (personel alışkanlığı, raporların sürekliliği) |
| Geçiş tarihinden sonraki rezervasyonlar | `pms_reservations` + `pms_reservation_nights` | Oda, fiyat, garanti, notlar, izler |
| İçerideki misafirler (geçiş anı) | `pms_reservations` (in_house) + açılış bakiyesi kaydı | Folyo bakiyesi tek "devir" kaydı olarak (`source = import`) |
| Açık cari bakiyeler | `pms_ar_invoices` (açık kalemler) | Logo ile karşılaştırılarak |
| Alınmış depozitolar | `pms_postings` (`ledger = deposit`) | |
| Geçmiş konaklamalar | `pms_legacy_stays` (salt okunur, RS PMS rezervasyonu değil) | Profil kartında "Konaklama geçmişi" listesinde "Fidelio" etiketiyle (§ Geçmiş konaklamalar) |
| Geçmiş folyolar, faturalar | **Arşiv veritabanı** `rs_pms_archive` (salt okunur) | |
| Konaklama istatistikleri | `pms_profile_stats` (özet) + arşiv | |
| Geçmiş muhasebe | Aktarılmaz | Zaten Logo'da |

## 6.2 Adımlar

1. **Erişim:** Suite8'in Oracle veritabanına salt okunur erişim **mevcut** (otel onayladı). Fidelio geçiş tamamlanana kadar canlı kalır.
2. **Şema çıkarma:** Tablo/kolon listesi ve satır sayıları (`docs/fidelio/` altına konacak). Suite8'in tablo yapısı resmi olarak
   yayınlanmadığı için eşleme tablo içerikleri incelenerek yapılacak; tahmine dayalı eşleme yapılmayacak.
   Daha önce yapılan veri çekme çalışmasının sorguları/çıktıları varsa buraya eklenecek.
3. **Ham kopya:** Gerekli tablolar Oracle'dan MySQL arşiv veritabanına olduğu gibi kopyalanır (`rs_pms_archive.fid_*`).
4. **Eşleme belgesi:** Fidelio tablo/kolon → RS PMS tablo/kolon, kod dönüşümleri, tekilleştirme kuralları.
5. **Deneme aktarımı:** Test sunucusunda; sayım ve tutar karşılaştırması (profil sayısı, gelecek rezervasyon sayısı, açık bakiye toplamı).
6. **Paralel çalışma:** Bir süre iki sistem yan yana; günlük rakamlar karşılaştırılır.
7. **Geçiş gecesi:** Son gece kapanışı Fidelio'da → son farklar aktarılır → RS PMS açılır.

Her aktarım `pms_legacy_import_batches`'e kaydedilir; aktarılan her kayıt `legacy_system = 'fidelio'`, `legacy_id` taşır, tekrar çalıştırmak çift kayıt üretmez.

## 6.3 Kişisel veri

19 yıllık kimlik ve iletişim verisi KKTC kişisel verilerin korunması mevzuatı açısından gözden geçirilmeli:
saklama süresi, aydınlatma metni, pazarlama izni olmayan kayıtların pazarlamada kullanılmaması.
Kimlik numaraları düz tutulur (otel kararı, docs/27 §27.9); arama özeti (HMAC) yanında durur.

## 6.4 Aktarım komutu (`pms:import-fidelio`)

Kaynak: PROISV view'larının CSV dışa aktarımı, bir klasörde, dosya adı view adı (`PRO_ISV_PROFILEINFO.csv`,
`PRO_ISV_RESERVATIONINFO.csv`, `PRO_ISV_MULTIGUEST_LIST.csv`, `PRO_ISV_POSTINGS.csv`). İlk satır kolon adları; ayraç (`;` `,` sekme `|`)
ve kodlama (UTF-8 değilse Windows-1254) kendiliğinden bulunur. Tarih biçimleri `2026-12-01`, `01.12.2026`, Oracle `01-DEC-26`;
tutarlar `1.234,56` ya da `1234.56`. Klasör sunucuda `storage/app/private/fidelio/` altında tutulur, depoya konmaz (kişisel veri).

```bash
php artisan pms:import-fidelio storage/app/private/fidelio/2026-12-01 --dry-run
```
```bash
php artisan pms:import-fidelio storage/app/private/fidelio/2026-12-01
```

| Seçenek | Anlamı |
|---|---|
| `--dry-run` | Her şey yazılır, rapor çıkar, sonra geri alınır (hiçbir şey kalmaz) |
| `--only=profiles,reservations,guests,balances` | Yalnız bu bölümler |
| `--from=2026-12-01` | Kesim tarihi; bundan önce ayrılan rezervasyonlar geçmiştir, aktarılmaz (varsayılan: iş günü) |
| `--with-cancelled` | İleri tarihli iptalleri de aktar (Reinstate için) |
| `--balance-code=879` | Açık bakiye devri departman kodu |
| `--ledgers=0` | Bakiyeye katılan `POSTING_LEDGERSTATUS` değerleri — deneme aktarımında Suite8 bakiyeleriyle karşılaştırılarak kesinleşir |

Ne yapar:

| Bölüm | Kural |
|---|---|
| Profiller | Kategori 1/5/6 → şirket, 2 → acente, 3 → kaynak, 4 → bireysel; NAME1 bireyselde soyad. Birincil adres, e-posta / telefon / cep / faks / web, kimlik belgesi (aynı numara bir kez) ve TC kimlik no. Ülke ve uyruk ISO 2 / ISO 3 / Fidelio kodundan bulunur, dil 3 harften 2 harfe. Durum 0 pasif, 3 sonlandırılmış, 4 birleştirilmiş (hedefi bağlanır) |
| Rezervasyonlar | CALCULATEDSTATUS: 0/1/7 beklenen (RESERVATIONSTATUS 0 → opsiyon), 2/3/4/8 içeride, 10 bekleme listesi, 11 teklif, 12 iptal (`--with-cancelled` ile); 5/6/9 çıkmış ve 13 no-show aktarılmaz (arşiv). Gece satırları gün gün (oda tipi, oda, fiyat kodu, kişi, tutar, elle fiyat, pansiyon); dövizli rezervasyonda fiyat kodu dövizindeki tutar. Onay no = Fidelio rezervasyon no; RS PMS serisi bunun üstünden devam eder. NOOFROOMS > 1 ise oda sayısı kadar rezervasyon, ortak booking. İçerideki misafirin odası dolu yapılır, 1. folyo penceresi açılır |
| Ek misafirler | PRO_ISV_MULTIGUEST_LIST → rezervasyon misafirleri (ana misafir tekrar eklenmez) |
| Açık bakiyeler | Yalnız içerideki misafirler; Fidelio penceresi başına (harcama CDT 1 artı, ödeme CDT 5 eksi) tek devir kaydı, vergisiz, `source = import` |

Kodlar (oda tipi, fiyat kodu, pazar, kaynak, rezervasyon tipi, kanal, VIP) RS PMS'te aynı kodla aranır; farklıysa klasöre `eslesme.json` konur:

```json
{ "rate_codes": { "RACK": "BAR" }, "market_segments": { "IN": "IND" }, "reservation_types": { "6PM": "OPT" }, "countries": { "XX": "CY" } }
```

**Kod genişliği:** Fidelio'nun kod kolonlarının genişliği elimizdeki belgede yok (docs/fidelio yalnız kolon adlarını verir). RS PMS'te
kanal, VIP, pazar, ana pazar ve kaynak kodu 3, rezervasyon tipi 30 karakterdir. Daha uzun Fidelio kodu **kırpılmaz**: alan boş kalır
(kanal / VIP / rezervasyon tipi isteğe bağlıdır, rezervasyon yine gelir; pazar / kaynak zorunludur, rezervasyon hatalı satıra düşer),
eksik kod satırı ve ham kayıt kodu tam tutar. Geçiş Merkezi'nin eksik kodlar listesi bu satırda *Tanımı aç* göstermez (*Hepsini aç* da
atlar: kırpılmış kod başka bir koda bağlanabilirdi); sınırı ve `eslesme.json`'a yazılacak satırı gösterir, ör.
`"channel_codes": { "BOOKINGCOM": "BKG" }`. Kısa kod elle tanımlanır; sonra *Önceki kayıtları yeniden tara* boş alanları doldurur.

Kimlik belgesi türü (`PERSONAL_DOC_TYPE`: PAS, IDC, EHL, KKTC, TC …) tanınmazsa (ör. `XX`) belge yine kimlik kartı (`id_card`) olarak
yazılır, ama sessizce değil: veri farkına "Tanınmayan kod" olarak Fidelio'nun ham koduyla düşer. `eslesme.json`'a
`"document_types": { "XX": "PAS" }` (ya da doğrudan `"passport"`) konunca yeniden okumada belge doğru türe geçer, fark kalkar.

Eşlenmiş kod RS PMS'te yoksa eksik olan eşlenmiş koddur (`RACK → BAR`'da `BAR`): Geçiş Merkezi'nin eksik kod listesi, hata notu, aktarım
raporu ve "Tanımı aç" onu kullanır (açılan tanımın `legacy_id`'si Fidelio kodu `RACK`); ekran ikisini birlikte "RACK → BAR" diye gösterir
(`pms_legacy_missing_codes.source_code`). Veri farkının ham kaydına (`pms_legacy_extras`) ve örneklerine her zaman Fidelio'nun ham
değeri (`RACK`) yazılır; "RACK → BAR" yalnız rapor ve ekrandadır. İki Fidelio kodu aynı RS PMS koduna eşlenirse (RACK → BAR, PUB → BAR)
eksik kod satırı tektir ve son görülen Fidelio kodunu gösterir; açılan tanımın `legacy_id`'si de o koddur. Eşleme yalnız klasörden (CSV)
aktarımda okunur.

Rezervasyon aktarımının sonucundaki oda geliri toplamı (`room_amount`) para birimine göre ayrıdır (`{"TRY": …, "EUP": …}`): yerel ve
döviz rezervasyonların tutarı tek sayıda toplanmaz.

Döviz: otelin ödeme dövizleri EUP ("Pay Euro") ve USP ("Pay US Dollar") RS PMS'te ayrı satırdır (2 hane, Fidelio kimliği `legacy_id`'ye
yazılabilir); EUR / USD'ye çevrilmez. Bankadaki karşılıkları kur kuralında (`source_currency_code` EUR / USD; kur elle, otomatik değil)
durur; dış çıktılar (Logo fişinde `CURR_TRANS`) bu karşılığı kullanır (`App\Support\CurrencyIso`). TRL → TRY gibi eski kod eşlemesi
rezervasyon / folyo aktarımında yapılır.

VIP: Fidelio'da etkin 1–6; pasif 11 ("VIP 11") ve 13 ("VIP 13") eski profil ve rezervasyonlarda kullanıldığı için RS PMS'te pasif satırdır
(aktarımda bulunur, yeni seçimde çıkmaz).

Uzunluk: alanından uzun değer kaydı düşürmez; kolonun uzunluğuna kesilir ve veri farkı raporuna "kesildi" olarak yazılır (görünen ad
dahil, sessiz kısaltma yok). Üyelik kartında kod (3), ad (100), numara (100), IATA (20) ve vergi no (30) kesilirse partinin ayrıntısında
"kart alanı kesildi" sayılır (kart numarası rapora yazılmaz).

Tarih: Fidelio'nun bilinen biçimleri (`2024-05-02 21:14:05`, `02.05.2024`, `02/05/2024`, `02-MAY-24 21.14.05`) okunur. İki haneli yıl
(`01.02.25`, `02-MAY-24`) Oracle'ın kuralıyla çözülür: 00–69 → 20yy, 70–99 → 19yy. Doğum tarihinde (`BIRTHDATE`, KBS `DOGUMTARIHI`) iki
haneli yılın yüzyılı belirsizse (20yy bugünden ileri değilse, ör. `15.03.15`) alan boş kalır; 20yy ilerideyse 19yy'dir (`15.03.80` → 1980).
`24:00` saatli değer o günün tarihidir (`2025-12-31 24:00:00` → 31.12.2025), ham değer korunur. Okunamayan, takvimde olmayan (`31.02.2025`)
ya da günü olmayan (`12:30`, `2025`) tarih bugüne ya da sonraki güne kaydırılmaz: alan boş kalır, ham değer veri farkına "okunamadı" olarak
düşer. Folyo arşivinde bu değerler satırın `extra` kolonunda durur.

Uyruk / ülke: KKTC Fidelio'da `KK`; RS PMS'te ayrı ülke satırı (`KK`, Fidelio kodu `KK`, ISO3 boş; Kıbrıs `CY` değildir). Dil: tek harfli
kodlar (T, E, R, G, F, I → tr, en, ru, de, fr, it), üç harfli kodlar ve geçerli iki harfli kodlar; `eslesme.json` `languages` önce bakılır.
Bulunamayan uyruk / ülke / dil kodu boş bırakılır ve eksik kod olarak raporlanır; kod eklenip kayıt yeniden okununca (personel o alanı
değiştirmediyse) dolar.

Oda tipi, fiyat kodu, pazar, kaynak bulunamazsa rezervasyon aktarılmaz ve hata olarak yazılır; rezervasyon tipi bulunamazsa
garantili / opsiyon varsayılanı kullanılır. Bir rezervasyonun bütün kodları (gece gece fiyat kodu ve pazar, VIP, kanal dahil) yazmadan önce
aranır; eksiklerin hepsi tek turda listeye düşer. Ayarlar → Fidelio aktarımı → *Rezervasyonlar* kartı eksikleri ikiye ayırır: durduran türler
(oda tipi, fiyat, pazar, kaynak, para birimi) kırmızı "aktarılmaz" uyarısında; VIP, kanal ve rezervasyon tipi ayrı, hata olmayan satırda
(rezervasyon gelir; VIP / kanal alanı kod açılınca önceden aktarılmış kayıtlara da yazılır).

**Para birimi (tek eşleme, `App\Domain\Migration\FidelioCurrency`).** Varsayılan (Suite8): Fidelio eski kodları kullanır: **TRL → TRY**
(yerel), **SFR → CHF**, **CDN → CAD**; başka kod aynı kodla aranır. **EUP** ("Pay Euro") ve **USP** ("Pay Dollar") otelin ayrı kurlu para
birimleridir, kendi kodlarıyla ayrı satırdır (EUR / USD'ye çevrilmez; satırları göçle gelir). Eşleme rezervasyonda (`CURRENCY`; yerel değilse
gece tutarı dövizli kolonlardan, kur `EXCHANGERATE` rezervasyonun kendi gece satırından), folyo devrinde (`BASECURRENCY` otelin yerel birimi
olmalı, `POSTING_CURRENCY` denetlenir), `pms:legacy-promote`'ta (para birimi alanı), fiyat CSV'sinde (`pms:import-fidelio-rates`), canlı
eşitlemede (gece fiyatları) ve mutabakatta (yerel birim) aynıdır. **Bilinmeyen kod tahmin edilmez:** rezervasyon aktarılmaz, hata ve eksik
kod listesine yazılır (para birimi tanımlanıp yeniden okunur); devirde o rezervasyon devir almaz: atlanan tutar para birimine göre ayrı
toplamda ve rezervasyon sayısıyla raporlanır (`fidelio_balance_skipped`, `skipped_reservations`; panel, `pms:fidelio-sync --balances`),
"Fidelio = aktarılan" eşitliği atlananı içermez. Mutabakat o rezervasyonu karşılaştırmaz, "devir aktarılmadı" satırında Fidelio tutarını
kendi biriminde gösterir (yerel birimli satırlar otelin koduyla: TRL → TRY); öteki rezervasyonların karşılaştırması sürer. Satıra RS PMS
bakiyesi de yazılır: sıfırsa "devir aktarılmadı", değilse "elle ya da önceki aktarımla girilmiş, tutarı kontrol edin". Birimler farklı
olduğundan sistem eşit demez, satır kendiliğinden kapanmaz (Varsayılan (Suite8)). Önceki aktarımda devri yazılmış rezervasyon sonra birim
uyuşmazlığına düşerse sonuçta ayrıca sayılır (`skipped_posted_before`, panelde "folyoda duruyor: kontrol edin"). Günün hareketlerinde de
aynı kural: yerel birimi tutmayan satır POS / oda geliri karşılaştırmasını durdurmaz, birimiyle ayrı fark satırı olur, kalan karşılaştırılır.
ISO kod isteyen dış çıkışlar (Logo) otelin birimini kur kuralındaki "bankadaki döviz"le yazar (EUP → EUR, USP → USD;
`pms_exchange_rate_rules.source_currency_code`).

**Paylaşımlı oda (SHARENUMBER):** Fidelio numarayı konaklamaya değil **geceye** verir (oda-gecesi kimliği; canlı veri 22.12.2026, 90 gün:
8323 gece satırının 12'sinde dolu, 6 farklı numara; iki ortak konaklamanın her gecesi ayrı numara, o gecenin iki kaydında aynı).
- Rezervasyonun bütün gecelerindeki numaralar okunur; herhangi bir numarası ortak olanlar aynı paylaşım grubudur (geliş günleri farklı
  olsa da). Numara → grup eşlemesi `pms_legacy_share_numbers`'ta: sonraki partide gelen ilk gelenin grubuna katılır, zincirde (A–B, B–C)
  gruplar en küçük grupta birleşir. Dilim kilidi (lockSlice) gelen numaraların gruplarının bütün üyelerini baştan kilitler.
- Grup numarası ayrı aralıkta: 9 000 000 000 + ilk numara. RS PMS'te elle kurulan grup en küçük rezervasyon id'sini alır; aynı sayı olsa
  ilgisiz rezervasyonlar birleşirdi.
- RS PMS'te elle kurulan ya da çözülen paylaşım (Rezervasyon → Paylaş / Paylaşımdan çıkar, denetim kaydı) aktarımda ve canlı eşitlemede
  ezilmez (ManualChanges "share").
- Müsaitlik gece gecedir: paylaşım yalnız bazı gecelerdeyse (biri erken çıkar, geç gelir) ortak gecede tek oda, kalan gecelerde kendi odası.
- **SHARENUMBER'sız aynı oda / aynı gece:** canlı veride hepsi günübirlik ("Day use history": günübirlik + konaklayan ya da birden çok
  günübirlik). Canlı eşitleme günübirliği oda dolu saymaz (gelen günübirlik de, içerideki günübirlik de); giriş Fidelio'da yapılmıştır.
  Konaklayan iki misafir numarasız aynı odadaysa: parti aktarımı ikisini de yazar (engellemez) ama sessiz geçmez: partinin sonucunda
  uyarı ve sayı (`double_booked`, panelde "aynı oda / aynı gece iki konaklayan"), Mutabakat'ta "Aynı odada iki konaklayan" bölümü (oda,
  geceler, iki onay numarası; `DoubleOccupancy`). Yalnız gelecek ve içerideki konaklayan + konaklayan uyarıdır; günübirlik + konaklayan,
  ortak paylaşım grubu, geçmiş ya da iptal gece uyarı değildir (Varsayılan (Suite8)). Canlı eşitleme sonra gelen yeni içerideki misafiri
  "oda dolu" diye bekletir, beklenenin girişini işlemez: sonuç hata değil `waiting` ("oda bekliyor"); her turda yeniden denenir, kayıt
  başına tek satırın sayacı artar (×n), hata sayacı şişmez; Geçiş Merkezi'nde "N kayıt odanın boşalmasını bekliyor"
  (son başarılı turda bekleyen rezervasyonlar, her biri bir kez; Değişiklik kaydı özeti de aynı sayı), oda boşalınca
  kendiliğinden işlenir, kayıt kaybolmaz. Günübirlik istisnası (`checkInLocked`) yalnız eşitleme bağlamında (SyncContext) geçerlidir:
  ekran, blok girişi ve öteki girişler dolu odaya giriş yapamaz.

Eksik kod hatası kodla birlikte yazılır ("rate_codes DAV CASINO RS PMS'te yok"; önceden kod "'…'" diye maskeleniyordu).

**"Seçilmedi" yer tutucuları:** `CHANNELCODE` " No Channel Code" ve `GUARANTEECODE` "Not selected" kod değildir: boş sayılır, eksik kod
listesine girmez (rezervasyon tipi varsayılana düşer).

**Eksik kodlar (Geçiş Merkezi → Ön koşullar → Eksik kodlar).** Aktarımın gördüğü ama RS PMS'te olmayan kodlar `pms_legacy_missing_codes`'a
yazılır (tür, kod, Fidelio açıklaması varsa — pazarda `MARKETCODE_LONG`, oda tipinde `ROOMTYPE_LONGDESC` —, görülme sayısı, son görülme).
Fiyat, kaynak, pazar ve VIP kodu **Tanımı aç** / **Hepsini aç** ile açılır (Varsayılan (Suite8)): ad Fidelio açıklaması, yoksa kod;
`legacy_id` kod; "Fidelio'dan açıldı" işareti (`legacy_opened_at`); denetim izi (`legacy_opened`, açan kişi). Oda tipi, kanal, rezervasyon
tipi ve para birimi elle tanımlanır (listede "Elle tanımlanır"). Açılan **fiyat kodu** yeni satışa kapalıdır (pasif, herkese açık değil;
personelin tarih değişikliği yetkili onayı ister) ve fiyatsızdır (tutar satırı yok): rezervasyonun gece tutarı Fidelio'dan gelir ve gece
"eski PMS fiyatı" olarak yazılır, fiyat motoru yeniden hesaplamaz (uzatmada yeni gece aynı tutarla). Kodun para birimi ilk görüldüğü
rezervasyonunki. Eksik kod varken Fidelio aktarımı ekranında rezervasyon kartının üstünde açık uyarı durur (bu kodlu rezervasyonlar
aktarılmaz). Otelin bilinen eksikleri: fiyat 27AGY/B, 27IND/B, MEUR, DAV CASINO, 26PROM, AGYNY26, INDNY26, 26BOOKING, IHLAMUR, BRIANKATZ,
DAVOY, 26COMP, 26HUSE, BB TRY, 26AGY; kaynak AGT, CAS, INT; VIP 16, 15, 12, 14 (canlı, profil aktarımında).

**Önceden aktarılmış kayıtların tamamlanması** (`LegacyCodeBackfill`, `pms:fidelio-code-backfill`). Zorunlu olmayan kod (profilde VIP;
rezervasyonda VIP ve kanal) eksikken kayıt yazılır, alan boş kalır; Fidelio değeri ham kayıtta durur (`pms_legacy_raw_records`, `VIPCODE`,
`CHANNELCODE`; profil sorgusu `SELECT *`). Kod sonradan açılınca ya da elle tanımlanınca (Ayarlar → Kod tabloları) bu alanlar Fidelio'ya
gitmeden ham kayıttan doldurulur; kayıt yeniden okunmayı beklemez. Zorunlu kodu (oda tipi, fiyat, pazar, kaynak) eksik rezervasyon zaten
yazılmaz, aktarım yeniden dener; rezervasyon tipi boşsa varsayılan tip yazıldığı için tamamlanmaz.
- **Tetik:** türün tablosunda artık var olan ama tamamlamanın henüz işlemediği eksik kod satırı (açılış yolundan bağımsız: *Tanımı aç*,
  *Hepsini aç*, elle tanım, bu düzeltmeden önce açılmış kod). *Tanımı aç* turu hemen başlatır, öteki yollar zamanlayıcıda bir dakika içinde.
  Yeni kod gelince tur baştan başlar (geçilmiş kayıtlar da); tur bitince kodlar işlendi sayılır. Ekranda *Önceki kayıtları yeniden tara*
  (ya da `--restart`) bütün çözülmüş kodlarla baştan tarar.
- **Yalnız boş alan, alan bazında koruma:** profilin VIP'ini personel değiştirmiş ya da boşaltmışsa, profil anonimse ya da RS PMS'te
  birleştirilmişse yazılmaz; başka alanı (ör. telefonu) elle değişmiş profilin boş VIP'i yazılır (elle yazılan hiçbir şey ezilmez, aktarımın
  o profildeki elle değişiklik koruması aynı kalır); rezervasyon RS PMS'te işlem görmüş (aktarım dışı folyo kaydı), durumu elle değişmiş ya da alanı elle değiştirilmişse (boşaltılmışsa)
  yazılmaz. Bunlar "korundu" sayılır. Yazılan her kayıt için denetim izi (`updated`, eski değer boş, kaynak `fidelio_import`): aktarımın
  "RS PMS'te elle değişti" kuralını tetiklemez. Kod çevirisi: eksik kod satırı Fidelio kodunu (`source_code`) RS PMS koduna çeviriyorsa
  (`eslesme.json`) o kullanılır.
- **Parti parti, kilitle:** zamanlayıcı her dakika (10 sn geç), aktarım kilidi alınabilirse ve sırası gelmiş aktarım partisi ya da sırada
  istek yoksa ~15 sn boyunca 500'lük kimlik partileri işler (önce profiller, sonra rezervasyonlar; kimlik sırasıyla, dizinli okuma, ham kayıt
  anahtarla). Web isteğinde tarama yok. Aktarımın imleci, sayaçları ve ayarları değişmez; aktarım partisiyle aynı anda yazmaz (parti
  başında okunan kod listesi eski kalıp doldurulan alanı ezemez). 217 bin profil ≈ 435 parti; partide ~0,5 sn ile dakikada ~30 parti, yaklaşık 15–30 dk (otelde ölçülmedi). Kod, tur sürerken
  açılan partide okunan eski kod listesiyle boş yazılırsa da tur aktarım partisinden sonra çalıştığı için doldurulur.
  Durum `pms_settings` (`fidelio_code_backfill`): tur, aşama, konum, doldurulan / korunan sayısı; Eksik kodlar bölümünde bir satır.
- **Sırada (hata değil):** aktarım partileri kilidi tutuyorsa (ör. 1 dakikalık aralıkla ~55 sn süren profil partileri) tamamlama kilidi
  alamaz ya da yol verir; ekranda "Sırada (…'den beri): aktarımın boşluğunu bekliyor, hata değil" yazar (`waiting_since`), her dakika yeniden
  denenir ve en geç aktarım bitince tamamlanır. Bir parti işlenince satır yeniden "tamamlanıyor" olur.

Rapor (`storage/app/private/imports/fidelio-….txt`, kişisel veri yok): bölüm bölüm okunan / yeni /
güncellenen / atlanan / hatalı sayıları, duruma göre rezervasyon sayısı, gece sayısı ve oda geliri toplamı, Fidelio bakiye toplamı ile aktarılan
bakiye toplamı, RS PMS'te bulunmayan kodlar (kaç kayıtta), ilk 50 hata. Her bölüm `pms_legacy_import_batches`'e, hatalar `pms_legacy_import_errors`'a yazılır.

Tekrar çalıştırmak güvenlidir: profil ve rezervasyon `legacy_id` ile güncellenir, bakiye kaydı bir kez yazılır. RS PMS'te işlem görmüş
(aktarım dışında folyo kaydı olan) rezervasyonun üzerine yazılmaz.
- **Bakiye yeniden çalışınca:** pencerenin devir kaydı varsa yeniden yazılmaz. Fidelio'daki bakiye değiştiyse fark yazılmaz,
  "bakiye değişti" hatası düşer (folyodaki ve Fidelio'daki tutar) ve elle düzeltilir. Rapordaki aktarılan bakiye folyodaki gerçek tutardır.
- **Çok odalı rezervasyon (X, X-2, X-3):** durum hepsine yazılır. Oda sayısı düşerse fazla kardeşler (X-k, k > oda sayısı) iptal edilir.
- **İptal:** iptaller varsayılan aktarılmaz; ama daha önce aktarılmış rezervasyon Fidelio'da iptal edildiyse iptal işlenir (kardeşleriyle).
- **Envanter:** tarih değişince hem eski hem yeni aralık yeniden sayılır (eski geceler satılmış kalmaz). Deneme aktarımında rapor rakamları Suite8'in gelen / içeride / bakiye
raporlarıyla karşılaştırılır (6.2 adım 5). PROISV'de olmayanlar (depozitolar, cari açık kalemler, izler, bloklar) geçiş gecesi ayrı devralınır.

## 6.5 Fiyatlar (rezervasyon gecelerinden)

Suite8'in fiyat tabloları bu kullanıcıya açık değil (yalnız PRO_* görünümleri). Fiyat yapısı rezervasyon gecelerinden çıkarılır:

```sql
SELECT RATECODE, ROOMTYPE, NOOFADULTS, CHILDREN, CURRENCY,
       TO_CHAR(DETAIL_DATE, 'YYYY-MM-DD') AS GECE,
       TO_CHAR(RATECODEAMOUNT, 'FM9999999990.00') AS TUTAR,
       COUNT(*) AS ADET,
       TO_CHAR(FOREIGNRATECODEAMOUNT, 'FM9999999990.00') AS TUTAR_DOVIZ
FROM PROISV.PRO_ISV_RESERVATIONINFO
WHERE DETAIL_DATE >= DATE '2026-01-01' AND DETAIL_DATE < DATE '2027-01-01'
  AND RATECODE IS NOT NULL AND RATECODEAMOUNT > 0
  AND RESERVATIONSTATUS NOT IN (12, 13)
GROUP BY RATECODE, ROOMTYPE, NOOFADULTS, CHILDREN, CURRENCY, DETAIL_DATE, RATECODEAMOUNT, FOREIGNRATECODEAMOUNT
ORDER BY RATECODE, ROOMTYPE, NOOFADULTS, DETAIL_DATE;
```

`php artisan pms:import-fidelio-rates fiyat-2026.csv --to-year=2027 --map=26IND:27IND --increase=10 --round=50 --dry-run` (dosya
`storage/app/private/imports/` altında): her fiyat kodu × oda tipi × yetişkin sayısı için gecenin en çok kullanılan tutarı; hafta içi ve Cuma–Cumartesi
ayrı; aynı fiyatın sürdüğü günler sezon; hedef yıl 1 Ocak – 31 Aralık eksiksiz (ilk gözlemden önce ilk fiyat, son gözlemden sonra son fiyat); bir gün
tipinde görülmeyen kişi sayısı diğerinden hafta sonu / hafta içi oranıyla. Çocuklu geceler ve 0 tutarlı (protokol, ev kullanımı, kanal) kodlar alınmaz.
Dövize bağlı kodlar (para birimi USP / EUP: TL tutarı her gün kurla değişir) dövizli tutarla (TUTAR_DOVIZ) ve USD / EUR fiyat kodu olarak alınır.
`--codes` yalnız kod listesini (para birimi, gece sayısı) gösterir — eşleme buna göre yapılır; `--exclude` istenmeyen kodları dışarıda bırakır.
Başlık satırı olmadan yapıştırılmış (sekmeli) Oracle çıktısı da okunur (kolonlar sorgudaki sırayla).
`--dry-run` tabloyu gösterir; `--replace` kodun o tarihlerdeki eski tutarlarını siler. Yeni kod başlıkları açılır (Ayarlar → Fiyat kodları'ndan tamamlanır).

**Türetilmiş kodlar (Suite8 derived rate).** Suite8'in fiyat tabloları açık olmadığı için ana kod ilişkisi doğrudan okunamaz:

- `--suggest-derived`: aynı para birimindeki kodların aynı oda tipi / gün tipi / kişi sayısı ve çakışan tarihlerdeki fiyatları
  karşılaştırılır. Bir kod diğerinin sabit yüzdesi ya da sabit fazlası / eksiğiyse öneri listelenir (en az 3 karşılaştırma, kodun
  satırlarının %80'i kapsanmalı; tolerans 1 TL ya da `--round` adımı). Üst kod gözlemi çok olandır; eşitse alfabetik önce gelen.
- `--derive=ALT:ÜST:DEĞER[%][:YUVARLAMA]` elle verir (ör. `--derive=27NRF:27BAR:-10%`, `--derive=27HB:27BB:+500`,
  `--derive=27NRF:27BAR:-10%:10`). Değerler Suite8'teki fiyat kodu ekranından kontrol edilmelidir.
- `--derive-suggested` önerileri de uygular; aynı kod için elle verilen kural önce gelir.

Türetilen koda üst kod, yüzde / tutar ve yuvarlama (1 / 5 / 10) yazılır, üst kodun oda tipleri bağlanır; kendi tutar satırları
yazılmaz (`--replace` ile o aralıktaki eskileri silinir), fiyat `RateCalculator`'da üst koddan hesaplanır. Üst kod yoksa, para birimi
farklıysa ya da döngü kurulacaksa kural atlanır, uyarı verilir.


## 6.6 Veritabanından aktarım (Ayarlar → Fidelio aktarımı)

> Geçişin kipi, modülleri, paralel dönem eşitlemesi, mutabakat ve geçiş gecesi listesi **Setup → Geçiş Merkezi**'nde: docs/18-gecis-merkezi.md (§6.7).

CSV yerine doğrudan Fidelio veritabanından (Oracle 19c, Oracle'ın resmî JDBC thin sürücüsüyle, yalnız okuma; seçenek ODBC) aktarılır. Kurallar 6.4'tekiyle aynıdır; aynı kayıt tekrar
gelirse güncellenir, çift kayıt olmaz. RS PMS'te işlem görmüş rezervasyonun üzerine yazılmaz.

| Sıra | Ne | Kaynak (PROISV.…) | Sıra (yeniden eskiye) |
|---|---|---|---|
| 1 | Profiller (tür, ad, adres, iletişim, kimlik, birleştirme hedefi) + TC kimlik no ve uyruk | PRO_ISV_PROFILEINFO, PRO_GIYKIMBIL | Kimlik penceresi: `PROFILE_ID` büyükten küçüğe (tarih penceresi seçilirse `CREATIONDATE DESC`, sonra tarihi boşlar) |
| 2 | Rezervasyonlar + gecelik satırlar + ek misafirler | PRO_ISV_RESERVATIONINFO, PRO_ISV_MULTIGUEST_LIST | Önce içerideki misafirler (`CALCULATEDSTATUS` 2, 3, 4, 8), kimlik sırasıyla sayfalı; sonra `RESERVATION_ID` penceresi (ya da `ARRIVALDATE` penceresi) |
| 3 | Açık bakiyeler (pencere başına tek devir kaydı) | PRO_ISV_POSTINGS | Parti yok: geçiş gecesi tek sefer |

**Parti aktarımı.** Fidelio veritabanı yavaş ve yüklüdür. Bu yüzden her varlık küçük partilerle, en yeni kayıttan en eskiye doğru aktarılır
(otelin kararı: profil 5 dakikada bir 1000 kayıt; rezervasyon ve folyo 500'den, en çok 1000). Personelin en çok baktığı yeni kayıtlar önce gelir.

- **İmleç:** varlık başına bir satır (`pms_fidelio_sync_cursors`). Satırda şunlar tutulur:
  - adım (`phase`: `in_house`, `id`, `dated`, `undated`), sıradaki pencerenin üstü (`last_id`), ulaşılan en eski tarih (`last_key`);
  - strateji, başlangıç kimliği / tabanı, pencere genişliği ya da tarih penceresi, son pencere süresi;
  - sayaçlar (okunan, yeni, güncellenen, atlanan, hatalı, parti sayısı);
  - son parti zamanı ve süresi, art arda hata sayısı, son hata, not ve tahmini toplam.
- **Pencere (Oracle 19c; sorgular sürümden bağımsız ROWNUM ile):** view'ın tamamı hiçbir zaman sıralanmaz. Canlıda `PRO_ISV_PROFILEINFO`'nun tamamını `ORDER BY` ile sıralayan
  sorgu 1 satır için ~20 sn sürdü; `PROFILE_ID > X − 200 AND PROFILE_ID <= X` 0,8 sn. Bu yüzden her parti önce küçük bir pencere süzer,
  sıralama yalnız pencerenin içinde yapılır, dış sorgu `ROWNUM <= n` ile keser. Strateji varlık başına seçilir:
  - **Kimlik aralığı** (varsayılan, otel kararı): `… WHERE PROFILE_ID < :üst AND PROFILE_ID >= :üst − :genişlik ORDER BY PROFILE_ID DESC) WHERE ROWNUM <= 100`.
    - Başlangıç en büyük kimliktir (`SELECT MAX(PROFILE_ID)`, birincil anahtar indeksinden; canlıda 217594). Bir kez okunur, imlece
      yazılır (`start_id`); ekrandaki *Başlangıç ID* ile elle de girilebilir. *En yeniden başla* başlangıcı da
      siler (elle girilmiş başlangıç ID / tarihi dahil) ve gerçekten en yeni kayıttan başlar: en büyük kimlik yeniden okunur. Alan boşaltılıp
      kaydedilirse de aynısı olur.
    - Parti dolarsa sıradaki pencerenin üstü okunan en küçük kimliktir; dolmazsa pencerenin altına geçilir. Kimlik 1'e inince *Bitti*.
      "Dolu" pencere sorgusunun döndürdüğü satır sayısıyla anlaşılır (ROWNUM tavanına değdi mi), ayrık kimlik sayısıyla değil: view aynı
      kimliği birden çok satırla döndürse de pencerenin geri kalanı atlanmaz.
    - Genişlik başlangıçta 200 (100'lük parti için). Pencere yarıdan az kayıt getirirse (kimlik boşlukları) ikiye katlanır (en çok 100.000);
      dolu gelirse görülen sıklığa iner (partinin kapladığı kimlik aralığının iki katı: yoğun bölgede Oracle geniş aralığı taramaz, parti
      yine büyüyebilir); pencere okuması hedef süreyi aşarsa yarıya iner (en az 50).
    - Tarihi boş profiller de aynı pencerede gelir; ayrı adım yok. *En eski tarih* verilirse daha eski tarihli profiller pencerede süzülür.
  - **Tarih penceresi** (seçenek): `CREATIONDATE >= :başlangıç AND CREATIONDATE < :bitiş` (varsayılan 7 gün), pencere içinde
    `(CREATIONDATE, PROFILE_ID)` keyset. Pencere bitince geriye kayar; az kayıtta gün sayısı ikiye katlanır (en çok 366), yavaşsa yarıya iner,
    dolu gelirse görülen sıklığa iner (pencere üstünden okunan en eski kayda kadarki günlerin iki katı; pencere başı imlecin gerisine düşmez).
    İlk pencerenin üstü *Başlangıç tarihi* (boşsa yarın; rezervasyonda 3 yıl sonrası). *En eski tarihe* ya da 1990'a inince tarihi boş
    profiller kimlik penceresiyle okunur.
  - Rezervasyon gece başına satırdır: pencere `GROUP BY RESERVATION_ID` ile rezervasyon kimliklerini seçer, geceleri sonra kimlikle okunur.
  - **İçerideki misafirler** (rezervasyonun ilk geçişi): durum kolonunun (`CALCULATEDSTATUS IN (2, 3, 4, 8)`) kullanılabilir indeksi
    olmayabilir; tek başına her sayfada view'ın tamamını tarar. Bu yüzden yanına seçici bir geliş aralığı eklenir: referans günden
    *İçeridekiler: son kaç günün gelişleri* (varsayılan 60) gün öncesinden yarına dek. Referans gün Fidelio'nun son kapanan günü + 1'dir
    (paralel dönemde RS iş günü geride kalır, son günlerde gelen içerideki misafir dışarıda kalmasın); okunamazsa RS iş günü ile otelin
    bugününden ileri olanı. Kimlik listesi ilk partide **bir kez** okunur,
    imleçte tutulur (`in_house_ids`); partiler bu listeden yürür, geceler kimlik listesiyle okunur.
    - Daha önce gelmiş uzun konaklamalar kaybolmaz: kimlik pencereleri bütün rezervasyonları zaten getirir, yalnız daha sonra.
    - Liste okuma süresi pencere süresi olarak ekrandadır. Yavaşsa yönetici *İçeridekileri atla* ile geçişi atlar; kimlik pencereleri sürer.
    - Rezervasyon ve kayıt (`RESERVATION_ID`, `POSTING_ID`) view'larındaki `MAX` ve kimlik aralığı süreleri henüz ölçülmedi (otelden bekleniyor);
      bunlar kanıtlanmış hızlı sayılmaz. Pencere süresi ekranda izlenir.
  - Alt okumalar (kimlik bildirimi, ek misafir, eksik profil, bakiye, gece satırları) yalnız partinin kimliklerini okur:
    `… WHERE PROFILE_ID IN (…en çok 100…) AND ROWNUM <= kimlik × satır`. Oracle'da `ORDER BY` yoktur; sıra PHP'de verilir.
    Tavana değilirse veri sessizce kesilmez, hata verilir (parti küçülüp yeniden denenir).
  - Anahtar ve kimlik metne gömülmeden önce biçimce denetlenir (tarih `Y-m-d H:i:s`, kimlik yalnız rakam).
- **Sınırsız sorgu koruması:** Fidelio'ya giden her satır sorgusunda bir pencere süzgeci (kimlik aralığı, tarih aralığı, kimlik listesi,
  ya da `SYSDATE`'ten geriye pencere), `WHERE` ve `ROWNUM <= n` olmalı. Durum süzgeci tek başına pencere sayılmaz (indekssiz tarama). Yoksa sorgu gönderilmeden reddedilir; ADAY 1'deki
  bütün view'ı sıralayan sorgu da reddedilir. İstisnalar bilinçlidir ve tek değer döner: `MAX(kimlik)` (başlangıç, bir kez) ve elle
  *Toplamı say* (`COUNT`, onaylı). *Bağlantıyı dene* sayım yapmaz: `SELECT 1 FROM DUAL WHERE ROWNUM <= 1` ve profil view'ından tek satır.
- **Aktarım sürerken açılan kayıtlar:** başlangıçtaki en büyük kimlikten sonra Fidelio'da açılan profiller ilk geçişte gelmez. Basit yol:
  varlık *Bitti* olunca (yalnız o zaman; servis de denetler) *Yenileri al* önceki başlangıcı taban yapar, en büyük kimliği yeniden okur ve yalnız aradaki kimlikleri aktarır.
  Geçiş gecesine dek değişen kayıtları canlı eşitleme (Geçiş Merkezi, §6.7) ve geçiş gecesinin son *Yenileri al* turu getirir.
- **Canlı eşitlemenin Fidelio sorguları** sık çalışır. Tek bir `OR` süzgeci (içeride OR geliş OR çıkış OR değişen) indeks kullanamaz ve her
  turda view'ı tarar; bu yüzden dört ayrı sorgu, her biri kendi aralığıyla: içeridekiler (geliş son 60 gün), dün–N gün gelişler,
  dün–N gün çıkışlar, son dakikalarda değişenler (`LASTUPDATETIME`). Kimlikler PHP'de birleşir; her sorgu 5000 rezervasyonla tavanlı.
- **Toplam:** her partide `COUNT(*)` sorulmaz. *Toplamı say* (onaylı) varlığın toplamını bir kez sayar ve saklar.
  Rezervasyonda sayılan rezervasyondur (`COUNT(DISTINCT RESERVATION_ID)`), gece değil.
- **Zamanlayıcı** (`pms:fidelio-sync`, her dakika) şu koşullarda çalışır: *Otomatik aktar* açık ve Geçiş Merkezi gölge kipte olmalı.
  - Vadesi gelen varlıklardan **en uzun süredir bekleyenin** bir partisini aktarır (Varsayılan (Suite8) değil, RS PMS kararı: adil sıra).
    Bekleme = şimdi − (son partinin başı + aralık); hiç çalışmamış varlık en çok beklemiş sayılır; eşitlikte profil önce. Önceden sıra
    hep profil önceydi: profil partisi aralığından uzun sürünce (5 dk'da 1000 profil) her dakika yine profil vadeli olur, rezervasyon ve
    folyo aç kalırdı. Bağımlılık sırayla değil aktarımın kendisiyle korunur: profili henüz gelmemiş rezervasyon profilini Fidelio'dan
    kimliğiyle okur (ayrıntıda "profil getirildi"), sonraki profil partisi aynı profili ikinci kez açmaz (test: FidelioSyncTest).
  - Sırası gelmek için varlık *Çalışıyor* olmalı, aralığı dolmuş olmalı ve saat penceresinin içinde olunmalı.
  - Aynı anda tek parti çalışır (kilit `fidelio-sync:<tesis>`). Başka parti sürüyorsa tur boş geçer. Canlı eşitleme (Geçiş Merkezi)
    aynı kilidi kullanır: parti sürerken eşitleme turu atlanır ("parti sürüyor"), sonraki turda yapılır; ikisi aynı profili iki kez açamaz.
  - İmleç sürümü (`version`): en yeniden başlatma, *Yenileri al*, içeridekileri atla, başlangıç kimliği / tarihi, strateji ve içeride gün
    sayısı değişikliği sürümü artırır. Parti bitince imleci yalnız başladığı sürüm duruyorsa yazar; parti sürerken ekrandan yapılan konum
    değişikliği kazanır (parti imleci ilerletmez, okuduğu kayıtlar yazılmış olur, notta yazar).
  - Profilde (tesis, eski sistem, eski kimlik) tekildir (`pms_profiles_legacy_unique`). Yine de yarışta aynı profil açılmışsa aktarım var
    olan satırı günceller. Göç öncesi var olan tekrarlar silinmez, birleştirilmez: en eskisi bağlı kalır, diğerleri `fidelio_dup` sistemine
    `<eski kimlik>#<profil id>` ile ayrılır (3 ve daha çok kopyada da her biri tekil) ve raporlanır (pms_settings `legacy_duplicate_profiles`;
    yeniden çalıştırmada önceki rapor ezilmez, eklenir). Ekran personel Profiller'den birleştirene dek uyarır. Göç geri alınırsa
    ayrılanlar eski sistem / kimliğe döner.
  - 30 dakikadan uzun süren parti yarıda kalmış sayılır ve sonraki turda yeniden denenir.
- **Varlık ayarları** (hepsi ekrandan; komut satırı gerekmez):
  - uyarlanır parti büyüklüğü açık / kapalı (varsayılan açık);
  - başlangıç büyüklüğü: profil 1000 (en büyük 1000: kendiliğinden büyümez, yavaşlarsa küçülür ve 1000'e geri büyür), rezervasyon ve
    folyo 500 (en büyük 1000); artış adımı 10, en küçük 20 (mutlak sınırlar 5–5000). Ölçüm (geliştirme makinesi, MariaDB, aralık 2026):
    1000 gerçekçi rezervasyon (1–7 gece, toplam ~4000 gece; TL ve EUR, gece gece fiyat kodu / pazar değişimi, ham kayıt dahil) tek
    partide **~8 sn** yazılır, yeniden okuma (güncelleme, 2 × 500) ~7,5 sn; SQLite'ta ~4 sn. 1000'lik parti yavaş parti sınırının (60 sn)
    çok altında kalır;
  - hedef süre (varsayılan 20 sn): **Fidelio okuma süresiyle** (ana satırlar ve alt okumalar; yazma hariç) karşılaştırılır, yazma
    uzun sürse de Fidelio'ya yük olmadığı için parti küçülmez. Yavaş parti sınırı (varsayılan 60 sn, hedeften büyük olmalı; yalnız
    uyarlama açıkken) toplam süreyle (okuma + yazma) karşılaştırılır ve kesin sınırın (900 sn) altında kalır;
  - aralık tek yerden: Geçiş Merkezi'ndeki aktarım aralığı (varsayılan 5 dk) bütün varlıklara yazılır; en kısa aralık profilde 5 dk
    (aralık kısalmaz), öteki varlıklarda 2 dk. Aralık partinin **başından** sayılır: aralıktan uzun süren parti sürerken ikincisi
    başlamaz (kilit), bitince sıradaki dakikada başlar;
  - pencere stratejisi (kimlik aralığı / tarih penceresi), *Başlangıç ID*, kimlik penceresi genişliği (yeni imleçte en az 2 × parti;
    başlangıç / en büyük parti değişince uyar, elle verilen genişlik korunur), *Başlangıç tarihi*, tarih penceresi (7 gün);
  - en eski tarih (daha eskisi okunmaz);
  - saat penceresi (ör. yalnız gece 22:00–07:00).
- **Uyarlanır parti büyüklüğü** (Varsayılan (Suite8), otel kararı: düşük başla, ölçülen hıza göre büyü). Her partiden sonra:
  - dolu (parti büyüklüğü kadar kayıt gelen) ve hedef süreden kısa parti: büyüklük adım kadar artar (100 → 110 → 120 …), en büyüğe dek;
    okuma hedefin yarısından kısaysa ikiye katlanır (rezervasyonda 500 → 1000 tek partide; ölçüm: 1000 rezervasyon ~8 sn). Başlangıç
    büyüklüğünün altına küçülmüş parti başlangıca dek her seferinde ikiye katlanır (250 → 500 → 1000);
  - hedef süreyi aşan parti: ×0,75;
  - yavaş parti sınırını aşan parti: yarıya;
  - hata: yarıdaki dilim geri alınır, önceki dilimler kalır, imleç ilerlemez (yeniden çalıştırmak güvenli). İlk hatada aynı büyüklükle yeniden denenir, ikincide yarıya,
    üçüncüde varlık duraklar (uyarlama kapalıyken de);
  - büyüklük hiçbir zaman en küçüğün altına inmez. Eksik parti (veri bitti) büyütmez.
  - Büyüklük en büyükteyken art arda 3 hızlı dolu partide aralık bir dakika kısalır (en kısa aralığa dek).
  - Her değişiklik ekrana ve günlüğe not düşer ("Parti boyu 1000 → 750 (toplam 31 sn, Fidelio okuma 24 sn)"). Şimdiki büyüklük ve yön (↑ / ↓ / =) ekrandadır.
  - Uyarlama kapalıyken büyüklük başlangıç değerinde sabittir: başarılı parti süre yüzünden küçülmez (yavaş parti sınırı yalnız uyarlamada
    geçerlidir; canlıda yavaş view yüzünden 500'lük parti 62'ye inmişti); yalnız tekrarlayan hata (ikinci hatada) koruma için yarıya indirir.
  - *En yeniden başla* büyüklüğü başlangıca döndürür.
- **Ana anahtarlar:** ekranın üstünde *Otomatik aktarımı aç / kapat* ve *Tümünü duraklat*.
  Otomatik açık ama Geçiş Merkezi gölge kipte değilse ekran uyarır (zamanlayıcı çalışmaz).
- **Yetki:** Ayarlar menüsünde "Veri aktarımı (Fidelio)", `setup.migration` (Geçiş Merkezi yetkisi: yönetici, SUP, IT1).
  Zamanlayıcı cron'dadır (`guncelle.sh`); DSN kurulduktan sonra komut satırında yapılacak bir şey yoktur.
- **Yavaşlık ve kesin süre sınırı:** JDBC köprüsü sorgu zaman aşımını kendisi uygular (aşağıda); seçenek ODBC'de `pdo_odbc` uygulamaz
  (`PDO::ATTR_TIMEOUT` bu sürücüde etkisizdir). İki durumda da Fidelio okuyan her iş kendi PHP sürecinde çalışır
  (`pms:fidelio-batch` zamanlayıcının partisi ve `--next`; `pms:fidelio-request` ekrandan istenenler):
  - **Web isteği Fidelio okumaz, süreç başlatmaz.** *Şimdi bir parti aktar*, *Deneme partisi*, *Bağlantıyı dene*, *Toplamı say*,
    *Açık bakiyeleri aktar* ve Geçiş Merkezi'nin *Şimdi eşitle*'si yalnız istek kaydı bırakır (`pms_fidelio_sync_requests`). Dakikalık
    zamanlayıcı (`pms:fidelio-sync`, CLI) sıradaki istekleri sırayla (turda en çok 45 sn başlatır) ayrı süreçte çalıştırır. Ekranda
    *İstekler* listesi: sırada / çalışıyor / bitti (sonuç) / hata (metin) / süresi doldu. Tür (ve varlık) başına tek açık istek vardır:
    benzersiz anahtar (`open_key`, bitince boşalır) eşzamanlı tıklamalarda da ikinci satırı engeller. Sırada 60 dakikadan uzun bekleyen
    istek (zamanlayıcı yokken birikmiş) çalıştırılmaz, "süresi doldu" olur.
  - Zamanlayıcı her dakika nabız yazar (`heartbeat_at`); 3 dakikadır yoksa ekran uyarır: istekler sırada bekler.
  - Canlı eşitlemenin zamanlayıcı turu (`pms:migration-live`) ve `--balances` da aynı yoldan (ayrı süreç, kilit, kesin sınır) çalışır.
  - Çocuk sürecin PHP'si `config/services.php` → `fidelio_sync.php_binary` (`.env`: `PMS_PHP_BINARY`); boşsa `PhpExecutableFinder`
    (PHP-FPM altında `PHP_BINARY` CLI değildir).
  - Kesin sınır 900 sn (`FidelioSyncService::HARD_SECONDS`). Süreç bu sürede bitmezse durdurulur (SIGTERM, sonra SIGKILL); açık
    veritabanı işlemi (yarıdaki dilim) geri alınır, önceki dilimler kalır, imleç ilerlemez. Hata sayılır, sıradaki parti yarıya iner, 3 hatada varlık durur.
  - Sıfırdan farklı her çıkış (çökme, bellek, sinyal) da aynı hatadır: sayaç, yarıya, üçte duraklama, ekranda "Ayrı süreç N çıkış
    koduyla bitti"; imleç "çalışıyor"da kalmaz. Dışarıdan sinyalle öldürülen süreç (OOM, `kill -9`) 128 + sinyal kodu sayılır
    (kill -9 → 137); imleç ve istek hemen kapanır, sınırı beklemez. Partinin kendi hatası çocukta imlece yazılır, süreç 0 ile biter (iki kez sayılmaz).
  - Kilit (`fidelio-sync:<tesis>`) üst süreçte alınır; süresi her yerde sınırdan uzundur (`LOCK_SECONDS` = 900 + 300 sn). Çocuk süreç kilidi sahip anahtarıyla
    devralır, kendisi almaz ve bırakmaz; üst süreç çocuk bitince bırakır. Üst süreç düşerse çocuk süreç sınırdan 60 sn sonra kendini
    sonlandırır (SIGALRM), kilit o ana dek tutulur. Böylece süreç yaşadıkça başka parti ya da canlı eşitleme başlamaz.
  - Takılı kalmış imleç (süreç bile kalmadıysa) 30 dakika sonra yarıda kalmış sayılır.
- **İsteğe bağlı, Fidelio yöneticisi için (Oracle tarafında sınır):** aktarım kullanıcısına sorgu başına kaynak sınırı konabilir; sınırı
  aşan sorgu Oracle'da kesilir (ORA-02393 / ORA-02394), parti hata sayılıp küçülür. Fidelio'nun kendi kullanıcılarına dokunulmaz.
  `RESOURCE_LIMIT` açık olmalıdır. Örnek (değerler yüke göre; CPU_PER_CALL saniyenin yüzde biri cinsindendir):

  ```
  ALTER SYSTEM SET RESOURCE_LIMIT = TRUE SCOPE = BOTH;
  CREATE PROFILE RSPMS_READ LIMIT CPU_PER_CALL 6000 LOGICAL_READS_PER_CALL 2000000;   -- 60 sn CPU, 2 milyon blok okuma
  ALTER USER RSPMS_RO PROFILE RSPMS_READ;   -- RSPMS_RO: RS PMS'in bağlandığı salt okunur kullanıcı (adı örnek)
  ```
- **Hata:** parti önce bütünüyle okunur, sonra yazılır. Bütün Oracle okumaları (ana satırlar, eksik profiller, kimlik bildirimi, bağ, kart,
  ek misafir, konaklama özeti, bakiye) hiçbir RS PMS yazma işlemi açık değilken yapılır: yavaş Fidelio sorgusu sürerken onay numarası,
  müsaitlik (`pms_inventory_daily`) ve oda satırları kilitli kalmaz, resepsiyon rezervasyon açabilir. Okuma koparsa hiçbir şey yazılmaz
  ve imleç ilerlemez. Yazma 25 kayıtlık (rezervasyonda 25 rezervasyonluk) kısa işlemlerle yapılır; bir dilim hata verirse önceki dilimler
  kalır ama imleç ilerlemez, parti yeniden denenir ve aynı kayıtlar güncellenir (çift kayıt, çift sayım yok). Yazmadan önce
  partinin kimlikleri ve RS PMS'te zaten olanları imleçte tutulur (`pending`; çocuk süreç öldürülse de kalır): yeniden denemede yarım
  denemenin açtığı kayıtlar "yeni" sayılır, "güncellenen" sayacı şişmez. Veri farkı sayaçları kayıt başına bir kez sayar. Canlı eşitleme ve
  içerideki misafirler de aynı yoldan yazar.
  **Kilit sırası:** 25 kayıtlık dilim, yazacağı bütün satırları baştan ve tek sırayla kilitler: rezervasyonlar (paylaşım grupları ve oda
  kardeşleriyle) → odalar (şimdiki ve Fidelio'daki hedef) → oda tipleri → profiller, her adımda id sırasıyla. Ekran da rezervasyon → oda →
  oda tipi sırasıyla kilitler; aynı anda çalışan ekran işlemi dilim bitene dek bekler, kilitlenme (1213) almaz. Onay numarası serisi
  dilimden önce, içerideki misafirin ilk folyosu dilimden sonra, ayrı kısa işlemlerde yazılır (seri satırı dilim boyunca kilitli kalmaz).
  Profil dilimleri (profil, kimlik bildirimi, bağ, kart, özet) ilgili profilleri id sırasıyla kilitler; profil birleştirme ve
  profil birleştirme de önce rezervasyonları, sonra profilleri id sırasıyla kilitler. Anonimlik denetimi her adımda kilitten sonradır:
  anonim profile alan, belge, bağ, kart ve ham kayıt yazılmaz.
  Her kayıtta denetim kilitten sonra, yazma denetimden sonradır (profilde profil → adres → iletişim → belge → iz; kart ve bağ kendi adımlarında): korunacak alanlar (elle değişen gruplar) ve durum kararı kilitten sonra yeniden bulunur; canlı eşitlemenin
  okumadan önce hesapladığı liste bunun üstüne eklenir, yerine geçmez. Oracle okuması sürerken personelin değiştirdiği kişi sayısı, yaptığı
  iptal ya da kaydettiği adres ezilmez. Canlı eşitlemenin giriş / çıkış / iptal / no-show, oda ve çıkış tarihi uygulamaları da işlemin
  içinde kilitle yeniden bakar; bu arada elle değişmişse geri alınır, "elle korundu" yazılır. Kilit bekleme / kilitlenme (1205 / 1213)
  kayıt hatası sayılmaz, parti yeniden denenir. Ekrandan profil kaydı da profil satırını önce kilitler.
  Hata metinleri (aktarım hata kaydı, imlecin son hatası, istek sonucu, canlı eşitleme notu, günlük) kişisel veri taşımaz: sorgu
  hatasında SQLSTATE, sürücü kodu, tablo ve kolon adı ile eski kimlik yazılır, SQL ve bağlı değerler yazılmaz; diğer hatalarda tırnak
  içindeki değerler (kesme işaretli adlar dahil), e-posta ve uzun numaralar "…" olur. Windows-1254 gelen metin UTF-8'e çevrilir; ileti boşsa
  genel metin yazılır, istek yine "hata" olur. (Önceki sürümün anonimleştirmede hata kaydı temizliği kaldırıldı; misafir verisi silinmez.)
  Art arda 3 hatada varlık *Hatalar nedeniyle duraklatıldı* olur; *Tekrar dene* sürdürür. Satır hataları partiyi durdurmaz:
  sayıları ekranda, ayrıntıları `pms_legacy_import_errors`'tadır. Kilit beklemesi aşımı (1205) ve kilitlenme (1213) satır hatası
  sayılmaz: anlık çakışmadır, parti (canlı eşitlemede tur) geri alınır, imleç ilerlemez ve parti hata sayılıp yeniden denenir.
- **Yeniden aktarım:** aynı kayıt tekrar gelirse güncellenir, çift kayıt olmaz. *En yeniden başla* imleci ve sayaçları sıfırlar.
  RS PMS'te işlem görmüş kayıtların üzerine yazılmaz; sayıları ayrıntıda "changed_in_rs_pms" olarak görünür.
  - Rezervasyon: RS PMS'te işlem görmüş rezervasyon.
  - Profil: personelin düzenlediği profil (değişiklik kaydı elle) ya da Fidelio'da değil RS PMS'te birleştirilmiş profil.
- **Profil partisi:** birleştirme hedefi ve ana kişi çoğu kez daha eski bir profildir. Partide yoksa önce kimlikle getirilir, bağlantı kopmaz.
- **Profil ayrıntısı** (her partide, yalnız partinin kimlikleriyle). Bir alt okuma (kimlik bildirimi, bağ, kart, ek misafir, konaklama
  geçmişi) hata verirse ya da satır tavanına değerse bütün parti geri alınır ve yeniden denenir (yukarıdaki hata kuralı). Tavanda kimlik
  listesi ikiye bölünüp okunur; tek profil tavanı aşarsa (çok bağlı acenta, çok gelişli misafir) bağları, kartları ve kimlik
  bildirimleri (`GELISTARIHI2`, `YDET_ID` sırasıyla) anahtar sırasıyla 200'lük sayfalarla okunur; hiçbir satır kesilmez. Sayfa NULL'a dayanıklıdır: Oracle boş metni NULL saydığı için sıra
  `NVL(TO_CHAR(anahtar), CHR(1))` ile, sayfa ROWNUM aralığıyla (`… ROWNUM AS PAGE_RN … WHERE ROWNUM <= üst) WHERE PAGE_RN > alt`; OFFSET
  kullanılmaz) alınır; boş değerli ya da eş anahtarlı satırlar sayfa sınırında kaybolmaz. Yalnız view yokluğu (ORA-00942: kurulmamış ya da izin verilmemiş) geçilir:
  ekranın üstünde kalıcı uyarı olur, izin verilince profiller en yeniden başlatılır.
  - `PRO_ISV_PROFILEINFO`: 52 kolonun 48'i alana yazılır (docs/fidelio/kolon-kolon.md). Yazılmayan 4 kolon türetilir:
    `GUESTFULLNAME_BYFIRST` (ad sırasıyla tam ad), `STATE_LONGDESC`, `COUNTRY_LONGDESC`, `NATION_LONGDESC` (kod tablolarından).
  - `PRO_GIYKIMBIL`: TC kimlik no ve uyruk (profil başına en son geliş).
  - `PRO_ISV_IND_FAM_LINKS` → `pms_profile_relations`. Bağlı profil RS PMS'te yoksa önce kimlikle getirilir. `LINK_TYPE` metinden tanınır
    (eş, çocuk, asistan, rezervasyonu yapan, çalışan); tanınmayan Varsayılan (Suite8) "aile". Firma bağı (çalışan, rezervasyonu yapan)
    yalnız firma / acenta profiline kurulur, kişi ↔ kişi bağı aile olur. Ham değerler parti ayrıntısında sayılır.
  - `PRO_ISV_MEMBERCARDINFO` → `pms_profile_memberships`. `CARDROLE` 1 A/R no, 2 IATA, 3 vergi no, 4 sadakat, 5 firma no.
    Kart tipi `SHORTDESC` (3 harf) ile bulunur, yoksa açılır. IATA ve vergi no profilde boşsa oraya da yazılır. Aynı tipte aynı numara
    başka profildeyse eklenmez, "kart başka profilde" sayılır.
  - Konaklama / gelir geçmişi: `PRO_ISV_RESERVATIONREVENUE` profil başına tek satıra özetlenir (konaklama, gece, ilk / son, oda geliri,
    diğer gelir; brüt). Yalnız kesim gününden önce ayrılanlar: bunlar rezervasyon olarak aktarılmaz, sonrakiler RS PMS'te sayılır, çift sayım
    olmaz. Kesim günü aktarım başına bir kez okunur ve profiller imlecinde durur (`stats_cutoff`; Fidelio gün sonu yapsa da aktarım boyunca
    kaymaz, *En yeniden başla* yeniden okutur). Kesimden önce ayrılmış ama RS PMS'e aktarılmış (aktarıldığında içeride ya da gelecekte olan)
    konaklamalar aynı özet sorgusuyla yalnız onlar için okunup Fidelio özetinden düşülür.
  - **Aynı kesim (rezervasyon geçişi de):** rezervasyon partileri, içerideki misafirler ve canlı eşitleme de bu donmuş kesimi kullanır
    (ayrılışı kesimden önce olan alınmaz). Kesimden sonra ayrılıp rezervasyon geçişine gelene dek Fidelio'da çıkış yapmış (durum 5, 6, 9)
    ve RS PMS'te olmayan konaklamalar kaybolmaz: rezervasyon başına özet (`PRO_ISV_RESERVATIONREVENUE`, `stayStats`)
    `pms_legacy_late_stays`'e yazılır ve profilin özetine eklenir. Kesim *En yeniden başla* ile ileri alınırsa bu satırlardan yeni kesimden
    önce ayrılanlar artık Fidelio özetinin içindedir, ayrıca sayılmaz. Çift sayım yok, yeniden aktarım aynı satırı günceller. Konaklama
    sonradan RS PMS'e rezervasyon olarak gelirse geç satır düşer ve özet yeniden kurulur; özet yeniden okunsa da RS PMS'te olan
    rezervasyonun geç satırı sayılmaz (RS PMS'te bir kez sayılır).
  - **Yavaş özet view'ı (okuma bütçesi):** `PRO_ISV_RESERVATIONREVENUE` otelde sorgu başına ~53 sn sürer (62–100 kimlikte
    aynı; 1000'de ölçülmedi, 70 sn'de bitmemişti). Rezervasyon partisi geç konaklamaları 100'er kimlikle, imleç sırasıyla (kimlik aşamasında büyükten küçüğe, tarih aşamasında
    geliş + kimlik yeniden eskiye) partinin başında okur: bir partide en çok ⌈geç konaklama / 100⌉ sorgu. Partinin başından 450 sn
    (kesin sınırın yarısı) dolmuşsa ya da sıradaki sorgu (en yavaş sorgu kadar sürerse) bunu aşacaksa yeni sorgu başlatılmaz; parti okunan
    yerde bölünür: özeti okunmamış ilk konaklamanın rezervasyonu ve imleçte ondan sonrakiler bu partide yazılmaz, imleç yalnız yazılanların
    ardına ilerler (parti dolu sayılır), kalanlar sonraki partide okunur. İlk sorgu her zaman gider (parti hep ilerler). Böylece parti 900
    sn'de öldürülüp aynı büyüklükle yeniden denenmez, hiçbir konaklama atlanmaz ya da iki kez okunmaz, kayıtlı parti büyüklüğü değişmez.
    53 sn'lik sorguda bir parti en çok 8 özet sorgusu (~7 dk) gönderir. İçerideki misafir partisinde geç konaklama olmaz (durum 2, 3, 4, 8).
  - **Birleştirilmiş profil:** RS PMS'te (ya da Fidelio'da) başka profile birleştirilmiş profilin kimlik bildirimi, bağları, kartları,
    rezervasyonları ve ek misafirlikleri kalan profile yazılır (`merged_into_id` zinciri). Konaklama özeti kaynak profil başına
    `pms_legacy_profile_stats`'ta durur; kalan profilin `pms_profile_stats` satırı kendisine birleşen bütün kaynakların toplamıdır, birleşmiş
    profilde satır kalmaz. Yeniden aktarım toplamı değiştirmez. RS PMS'teki birleştirme (ProfileMergeService) kaynak başına izleri
    (`pms_legacy_profile_stats`, `pms_legacy_late_stays`, `pms_legacy_child_marks`) taşımaz, kaynak profilde bırakır: tek profilin özeti
    yeniden gelse de toplam düşmez. `pms_profiles`'a bağlanan her tablo birleştirmede ya özel (`SPECIAL`) ya genel taşıma (`MOVE`)
    listesindedir; listede olmayan yeni tablo testte yakalanır. `pms_profile_stats`'a yazılır (yeniden aktarımda üzerine); profil istatistiği bunu RS PMS'teki konaklamalara ekler.
    İptal ve no-show sayısı gelir view'ında yok, geçmiş için 0 (rezervasyon geçmişi adımıyla gelecek).
  - Ekranda profiller satırında toplam: bağ, üyelik kartı, kimlik belgesi, konaklama geçmişi olan profil.
  - **RS PMS'teki değişiklik korunur** (alt kayıtlar): adres, her iletişim türü (e-posta, telefon, cep, faks, web), kimlik belgeleri,
    üyelik kartları ve bağlar için aktarım, yazdığı hâlin özetini `pms_legacy_child_marks`'ta tutar. Yeniden aktarımda RS PMS'teki hâl
    özetle tutmuyorsa (personel düzenledi, ekledi ya da sildi; tarama, birleştirme ya da API değiştirdi) o tür yazılmaz, silinen bağ /
    kart geri gelmez; dokunulmamış türler Fidelio'dan güncellenir. Fidelio'da boş olan tür de izlenir (sonradan RS PMS'te eklenen korunur).
    Profil kartının kendisi ayrıca değişiklik kaydıyla korunur (elle düzenlenmiş profil hiç yazılmaz). Elle sayılan iz
    kullanıcılı olandır; 1. yayının (bdf18bdb) aktarımdan kalan kullanıcısız `manual` izi profili korumaz, Fidelio güncellemesi sürer.
  - **İzsiz profil** (izden önce aktarılmış): ilk aktarım değilse ve türün izi yoksa RS PMS'teki değer Fidelio'nunkiyle karşılaştırılır.
    Aynıysa iz benimsenir (sonraki Fidelio değişikliği gelir). Farklıysa RS PMS değeri korunur, iz konmaz ve veri farkı raporuna
    "RS PMS korundu" (`kept_rs_pms`) yazılır; partide "korunan" ve `kept_unmarked` sayılır. İzsiz profilde RS PMS'te olmayan bağ / kart /
    TC kimlik geri eklenmez (silinmiş olabilir), sayılır; varsa iz benimsenir.
  - **Anonimleştirilmiş profil (KVKK) hiçbir yoldan yeniden dolmaz** (`pms_profiles.anonymized_at`): parti, canlı eşitleme ve eksik
    profil getirme profili atlar ("anonimleştirilmiş" sayılır); kimlik bildirimi, bağ ve kart okumaları ona yazmaz, bağ kurmaz;
    rezervasyonda rezervasyonu yapan adı boş kalır; tarama aday göstermez, belge eklenmez. Konaklama geçmişi özeti (kişisel olmayan
    sayı ve tutar) yazılır.
- **Rezervasyon partisi:**
  - Misafir, şirket, acenta ya da ek misafir profili RS PMS'te yoksa önce o profiller kimlikle getirilir.
  - İleri tarihli iptaller ayara bağlıdır (varsayılan alınmaz). No-show alınmaz.
  - Kesim gününden önce ayrılmış konaklamalar rezervasyon olarak yazılmaz: ham kaydı ve salt okunur geçmiş satırı yazılır (aşağıda).
  - Personelin işi ezilmez (canlı eşitlemeyle aynı kural, `ManualChanges`): elle değişen tarih, oda, kişi sayısı ve fiyat korunur;
    elle kesinleşen opsiyonun durumu kalır; elle iptal / giriş / çıkış / no-show yapılmış rezervasyona hiç dokunulmaz. RS PMS'te
    hareket görmüş (aktarım dışı kayıt) rezervasyon da yazılmaz.
- **Ekranda, varlık başına:**
  - durum, adım ve ulaşılan en eski tarih;
  - pencere: strateji, başlangıç ID, sıradaki pencerenin üstü, genişlik (ya da tarih penceresi ve gün sayısı);
  - son pencerenin okuma süresi ve ortalaması (ms);
  - aktarılan / tahmini toplam ve sayaçlar;
  - son parti (zaman, kayıt, süre), not ve hata;
  - ayarlarla saatte kaç kayıt, ölçülen hız ve tahmini bitiş.

  Tahmini bitiş şöyle hesaplanır: saatte = parti × 60 / aralık × pencere saati / 24; kalan = tahmini toplam − okunan.
  Toplam sayılmadıysa kalan kimliklerden tahmin edilir (sayım yok): kalan kimlik × şimdiye dek taranan aralığın doluluk oranı.
  Alt sınır yalnız *Yenileri al* turunda bilinir (önceki turun başı); yoksa kalan kimlikler 0'a kadar sayılır ve sayı **üst sınırdır**:
  kart "en çok … (tahmini)", yüzde "≥", bitiş "en geç" der. Fidelio numaraları yüksekten başlıyorsa (ör. 100001) gerçek kalan çok daha
  azdır; en düşük numaranın altında kalan birkaç pencere boş döner (genişlik her boş pencerede ikiye katlanır). En düşük numara Fidelio'dan
  okunmaz: view'da `MIN` tam tarama olur, canlı aktarımın yükünü artırır. Kesin sayı için *Toplamı say*.
  Düğmeler: *Başlat*, *Duraklat*, *Tekrar dene*, *Şimdi bir parti aktar*, *Toplamı say*, *En yeniden başla*, *Yenileri al* (bitince).
- **Suite8 alışkanlıkları** (otelin Node-RED gelir raporundaki sorgudan):
  - Bireysel profilde ad çoğunlukla `NAME3`'tedir, `NAME2` boştur. `NAME2` boşsa ad `NAME3`'ten alınır; doluysa `NAME3` ikinci ad olur.
  - TC kimlik no ve uyruk `PRO_GIYKIMBIL`'den gelir: profil başına en son geliş (`GELISTARIHI2`). Her profil ve rezervasyon partisinden sonra okunur.
    11 haneli TC kimlik no belge olarak eklenir. Uyruk yalnız profilde boşsa yazılır.
    View okunamazsa aktarım durmaz; parti ayrıntısına not düşülür.
  - İptal: `RESERVATIONSTATUS = 3` ya da durum metninde (`CALCULATEDSTATUSTEXT`) CANCEL geçmesi.
  - No-show: durum metninde NOSHOW, NO SHOW ya da NO-SHOW geçmesi; no-show aktarılmaz.
  - Ücretsiz (complimentary) ve house use: `CH` boşsa `CHTEXT` metninden tanınır.
  - Bakiyede pencere `POSTING_FA_ID`'den alınır. `CDT` kolonu yoksa 900 ve üstü ödeme kodları alacak sayılır.
  - Bağlantıda Oracle oturumunun tarih biçimi sabitlenir (`YYYY-MM-DD HH24:MI:SS`), ondalık ayırıcı nokta olur.
  - **Kesim günü:** Fidelio'nun son kapanan günü, gün sonunda ertesi gün yazılan oda ücretinin (DC 100) en büyük tarihidir.
    Son 7 gün sabit `SYSDATE` sınırıyla okunur. Aktarımın kesimi (profillerde ve rezervasyonlarda aynı, `stats_cutoff`) ilk okunduğunda
    donar; rezervasyonlarda ondan önce ayrılanlar alınmaz. Son kapanan gün her partide yeniden okunup ekranda gösterilir.
    Bu gün okunamazsa RS PMS iş günü kullanılır. Okunan gün ekranda gösterilir.
- **Paralel dönem ve geçiş:** Fidelio canlıyken rezervasyonlar değişir. Değişenleri Geçiş Merkezi'nin canlı eşitlemesi taşır (§6.7).
  - Geçiş gecesi, Fidelio'nun son gece kapanışından sonra *Açık bakiyeleri aktar* (ya da `php artisan pms:fidelio-sync --balances`) çalıştırılır.
  - Devir kodu ekrandan seçilir (varsayılan 879). Devredilmiş pencere ikinci kez yazılmaz.
  - **Kapı** (`FidelioBalancesGate`): düğme, adres, istek kuyruğu (sıraya girerken ve çalışırken) ve `--balances` yalnız şu koşullarda
    açıktır; değilse kartta (komutta, istekte) nedeni yazılır: kip *Veri aktarımı* ya da *Paralel dönem*; rezervasyon aktarımı hazırlık
    listesinde değil; rezervasyon aktarımı bir kez sonuna dek bitti (*Bitti* ya da sonradan *Yenileri al*); Geçiş Merkezi kontrol listesinde
    *Eski PMS'te son gece kapanışı* ve *Son rezervasyon eşitlemesi* son 12 saatte işaretli (eski provanın işareti kapıyı açmaz). Kart
    panelin en altındadır (docs/28 §28.8, 7.3).
- **Bağlantı:** ekranda şunlar girilir: DSN (ör. `FIDELIO`) ya da bağlantı dizesi, kullanıcı, şifre, şema ve karakter kümesi.
  - Şifre yalnız bu ekrandan girilir; şifreli saklanır ve ekranda gösterilmez. Depoda ve dosyalarda şifre yoktur.
  - Fidelio'da yalnız PROISV view'larını okuyabilen bir kullanıcı önerilir.
- **Komut:**
  - `php artisan pms:fidelio-sync` zamanlayıcı turunu çalıştırır.
  - `--next [--entity=profiles|reservations]` ayarları beklemeden bir parti aktarır.
  - `--balances` açık bakiyeleri aktarır.
- ADAY 1'in tarih sıralı imleci kimlik penceresiyle sürdürülemez; geçiş (`2026_12_27_120000`) imleci en büyük kimlikten yeniden başlatır.
- Eski yarım aylık dilim planı (`pms_fidelio_sync_chunks`) kaldırıldı. Ters yöne çevrilemediği için durumu taşınmadı.
  Yeniden aktarım çift kayıt üretmediğinden profiller en yeniden yeniden başlar.

### Operatör kılavuzu (kısa)

1. Sunucuya bağlantı sürücüsünü kurun (aşağıda, *Bağlantı sürücüsü*). Geçiş Merkezi → Ön koşullar → *Kurulacak bileşenler*'de bütün
   satırlar "kurulu" olmalı.
2. **Ayarlar → Fidelio aktarımı → Bağlantı:** sunucu, port (1521), service name / SID, kullanıcı, şifre, şema (`PROISV`) girilir;
   *Kaydet*, sonra *Bağlantıyı dene*. Sonuç: bağlandı + sürüm, Türkçe harf doğru / bozuk, en büyük profil no, en yeni 1000 profilin
   okunma süresi (canlı ölçüm: 1000 profil × 52 kolon 1358 ms). Sayım yapılmaz (Fidelio yorulmasın); toplam gerekirse *Toplamı say* ile bir kez sayılır.
   *Deneme partisi* en yeni 100 profili gerçek aktarım yolundan (profil, kimlik, bağ, kart, istatistik) geçirir ve hepsini geri alır:
   okunan, yeni, güncellenen, korunan (profil ya da alt kaydı RS PMS'te değişmiş), kesilen (alan uzunluğunu aşan) ve hatalı sayısı ile
   ilk hatalar gösterilir. Kayıt, imleç, veri farkı ya da aktarım kaydı kalmaz. Aktarım ya da canlı eşitleme sürerken çalışmaz (aynı kilit).
3. **Profiller → Başlat**, üstte *Otomatik aktarımı aç*. Geçiş Merkezi *Veri aktarımı* kipinde olmalıdır.
   İlk partiyi beklemeden görmek için *Şimdi bir parti aktar*.
4. **İlk gün sırası: deneme 100 → sonuç kontrolü → 1000 ile başlat.** *Deneme partisi* (100 profil, iz bırakmaz) sonucu temizse
   *Başlat*; profil 1000'er, 5 dakikada bir gider. Fidelio okuması yavaşlarsa parti küçülür, sonra 1000'e geri büyür.
   Profil kartında: parti büyüklüğü, aktarılan / kalan, yüzde çubuğu, sıradaki parti saati, saatlik hız ve tahmini bitiş; altında
   son 20 parti (saat, kimlik aralığı, okunan, yeni, güncellenen, hatalı, Fidelio okuma sn, toplam sn, sonuç; `pms_fidelio_sync_batches`,
   varlık başına son 500 satır tutulur). Sonuç *Tamam*, *Hata* (parti hata verdi) ya da *Yarım kaldı* (süreç öldürüldü, kesin sınır
   aşıldı ya da takılı kaldı). Hata veren / yarım kalan partide okunan ve yeni, o denemenin gerçekten yaptığıdır (yazma izinden: okunan
   kimlikler ve o denemede açılan kayıtlar; güncellenen ayırt edilemez, 0); kartın "Son parti" satırı da sonucu ve yazılan kayıt sayısını
   gösterir (önceki partinin sayısı kalmaz). Sıra zorunludur: profil aktarımı bitmeden rezervasyon, rezervasyon
   aktarımı bitmeden *Açık bakiyeler* başlatılamaz (panel, `--next`, `--balances`; zamanlayıcı da çalıştırmaz). Profilin bir kez bitmesi
   yeter (`first_done_at`): sonradan *Yenileri al* ya da *En yeniden başla* rezervasyonu durdurmaz. Rezervasyonda *En yeniden başla* ise folyo
   arşivini ve açık bakiyeyi yeniden bitene dek kapatır. *Deneme partisi* ve *Toplamı say* sıra beklemez, hiçbir kayıt yazmaz. Hiçbiri kendiliğinden başlamaz, güncelleme de başlatmaz.
5. **Sınır koyun.** Fidelio kullanıcıları gündüz yavaşlık hissederse *En büyük parti*yi düşürün ya da saat penceresini gece yapın.
   Gece daha hızlı gitsin isterseniz *En büyük parti*yi artırın (ör. 1000–2000).
6. Profiller **bitince** **Rezervasyonlar → Başlat.** İlk parti içerideki misafirlerdir.
   Pencere süresi ekranda; pencere yavaşsa kendisi daralır. Kimlik penceresi yerine tarih penceresi gerekirse *Pencere* ayarından seçilir.
   Bitince *Yenileri al* aktarım sürerken açılan kayıtları getirir.
7. Hata olursa son hata ekranda görünür; 3 hatada varlık durur. Bağlantıyı düzeltip *Tekrar dene*.

**Bağlantı sürücüsü (JDBC köprüsü; varsayılan).** Fidelio veritabanı **Oracle 19c**'dir (19.0.0.0.0; canlı sunucuda denendi, önceki
"10.2" bilgisi yanlıştı). PHP'ye Oracle eklentisi derlenmez (sunucudaki PHP başka sitelerle ortak): bağlantıyı Oracle'ın resmî JDBC thin
sürücüsüyle küçük bir Java köprüsü kurar (`resources/fidelio/FidelioBridge.java`, tek dosya). Instant Client, unixODBC, `odbc.ini` ve
`NLS_LANG` gerekmez: thin sürücü karakter kümesini kendisi çevirir (Türkçe için `orai18n` jar'ı yanında olur).

Kurulum (bir kez):

```
dnf install -y java-17-openjdk-devel        # root: tek root adımı (JDK: javac köprüyü derler)
bash scripts/fidelio-surucu.sh              # pms kullanıcısıyla, proje klasöründe
```

Betik Maven Central'dan sürümü ve SHA-256'sı sabit **ojdbc8 19.33.0.0 + orai18n 19.33.0.0** indirir, doğrular, sürücü klasörüne koyar
(varsayılan `storage/app/fidelio`, `.env`'de `PMS_FIDELIO_DRIVER_DIR`; proje klasörünün içinde, depoya girmez) ve köprüyü derler
(yanına kaynağın SHA-256'sı yazılır: kaynak değişince ekran "eski" der). `scripts/guncelle.sh` her güncellemede
`bash scripts/fidelio-surucu.sh --derle` çalıştırır: sürücü kuruluysa ve köprü kaynağı değiştiyse köprü indirme olmadan yeniden derlenir;
sürücü kurulu değilse ya da kaynak aynıysa hiçbir şey yapmaz; derlenemezse güncelleme durmaz, uyarı verir. Sonunda köprü sürücüyü yükleyip
denenir (bağlanmaz). `scripts/sifirla.sh` yalnız veritabanını boşaltır, sürücü klasörüne dokunmaz (bağlantı ayarları veritabanında
olduğundan sıfırlamadan sonra yeniden girilir); `scripts/geri-yukle.sh` yalnız `storage/app/private`'ı değiştirir, yedekler sürücü
klasörünü almaz (betikle yeniden kurulur). Yedek: canlıda **ojdbc6 11.2.0.4 + orai18n 11.2.0.4** ile de bağlanıldı; 19.x sorun çıkarırsa
`bash scripts/fidelio-surucu.sh --ojdbc6` (geri dönüş için seçeneksiz yeniden çalıştırılır). `--check` yalnız denetler. Java
`PATH`'te değilse `.env`'de `PMS_JAVA_BINARY`.

Köprünün kuralları:

- PHP CLI alt süreci olarak başlar; bağlantı bilgisi ve sorgular stdin'den JSON satırı, sonuç stdout'tan satır satır JSON (kolon adları
  büyük harf; değerler metin: tarih `YYYY-MM-DD HH:MM:SS` saat dilimi kaymadan, ondalık nokta, null null; CLOB / LONG metin).
- JVM **UTC**'de başlar (`-Duser.timezone=UTC`): sürücü bağlanırken JVM'in saat dilimi adını Oracle'a oturum saat dilimi olarak yollar;
  19c'nin tanımadığı bir ad (sunucunun bölge ayarından) `ORA-01882` verir, UTC her sürümde tanınır. Tarihler UTC takvimle dönüşümsüz
  okunduğundan değerler JVM'in saat diliminden etkilenmez (test: Berlin'de olmayan 2024-03-31 02:30 iki durumda da aynen gelir).
- **Şifre** yalnız stdin'den gider: komut satırında, ortamda, günlükte, hata metninde yoktur. Köprünün ortamı yalnız `PATH` ve dildir
  (uygulamanın gizli ortam değişkenleri geçmez). Hata iletisinde tırnak içindeki değerler ve uzun sayılar "…" olur; ORA kodu ayrı alandadır.
- Bağlantı salt okunur (`setReadOnly`, autocommit kapalı, her sorgudan sonra rollback); yalnız tek bir `SELECT` çalışır (`;`, `FOR UPDATE`
  reddedilir). Tarih / ondalık biçimi (`ALTER SESSION SET NLS_…`) köprünün içinde verilir. SQL üretimi, `assertBounded` ve satır tavanları
  aynen `OdbcFidelioSource`'ta; köprü yalnız "sorguyu çalıştır" taşıyıcısıdır (`Connection\FidelioTransport`: `JdbcTransport` varsayılan,
  `OdbcTransport` seçenek).
- **Sorgu zaman aşımı** (`PMS_FIDELIO_QUERY_TIMEOUT`, varsayılan 300 sn) sürücüye verilir ve köprünün bekçisi süre dolunca sorguyu iptal
  eder; 10 sn içinde dönmezse köprü kapanır, PHP ayrıca 20 sn sonra öldürür. Satırlar 500'lük paketlerle okunur (`PMS_FIDELIO_FETCH_SIZE`).
- stdin kapanınca ya da üst süreç ölünce (kill -9 dahil) köprü kendini hemen sonlandırır; artık süreç kalmaz.
- Sunucu / port / ad biçimi ekranda ve köprüde sıkı denetlenir (sunucu yalnız harf, rakam, nokta, tire; JDBC URL'sine enjeksiyon olmaz).
  *Ad biçimi* otomatikse önce service name (`@//sunucu:port/ad`) denenir; ORA-12514 / 12505 gelirse SID biçimi (`@sunucu:port:ad`).

Bilinen hatalar ekranda açıklamasıyla (EN / TR) çıkar: ORA-12514 (service name tanınmıyor), ORA-12505 (SID tanınmıyor), ORA-01017
(kullanıcı / şifre yanlış), ORA-28000 (kullanıcı kilitli), ORA-00942 (view yok ya da izin yok), ORA-12541 ve ağ hatası (sunucuya
ulaşılamıyor), zaman aşımı.

**Kurulacak bileşenler (Geçiş Merkezi → Ön koşullar).** Satırlar: Java 17 (JDK), Oracle sürücüsü (ojdbc + orai18n, doğrulanmış SHA),
bağlantı köprüsü (derlenmiş, kaynakla aynı sürüm), zamanlayıcı nabzı, Fidelio bağlantısı (son deneme sonucu ve saati); ODBC yalnız ODBC
seçiliyse. Her satırda durum (kurulu / eksik / eski / hata), sürüm ve eksikse sunucuda çalıştırılacak komut (kopyala düğmesi) ile
kullanıcısı (root ya da pms). Panel hiçbir şey kurmaz. Durum CLI'den gelir: *Şimdi denetle* istek bırakır, zamanlayıcı ayrı süreçte
denetler ve sonucu yazar (web havuzunda exec kapalı olabilir; ekran web sürecinin PHP'sine / PATH'ine bakmaz). Zamanlayıcı çalışmıyorsa
liste bunu ilk satırda söyler. Ekranda tam dosya yolu ve şifre yoktur. `pms:health` aynı parçaları (bağlanmadan) doğrudan denetler.

**Seçenek: ODBC.** *Bağlantı sürücüsü* ODBC seçilirse eski yol kullanılır: unixODBC + Oracle ODBC sürücüsü + `pdo_odbc`, DSN
`/etc/odbc.ini`'de, Türkçe için süreçlerin ortamında `NLS_LANG=AMERICAN_AMERICA.AL32UTF8`. 19c için 19.x istemcisi kullanılır. Yalnız
JDBC kurulamazsa önerilir.

## 6.7 Paralel dönem (Fidelio canlıyken RS PMS gölgede)

Otel Fidelio'yu kapatmadan RS PMS'i dener. Simphony → IFC8 → Fidelio yoluna dokunulmaz. Ayrıntı ve genel sıra: **docs/18-gecis-merkezi.md**.

- **Kip:** Geçiş Merkezi → *Paralel dönem*. Fidelio aktarımı kurulu tesiste varsayılan budur. Üst çubukta "Paralel dönem" işareti görünür.
- **Hareketler:** canlı eşitleme (`pms:migration-live`, varsayılan 10 dakikada bir) Fidelio'daki hareketleri RS PMS'e işler: giriş, çıkış,
  oda değişimi, iptal, no-show ve çıkış tarihi.
  - Okunan pencere: `CALCULATEDSTATUS` 2, 3, 4, 8 içeridekiler; dünden N gün sonrasına kadar geliş / çıkış; son değişenler (`LASTUPDATETIME`).
  - Eşitlemeyle çıkışta ödeme istenmez. Folyo bakiyesi kapatılmaz; folyo `closed_source = fidelio_sync` işaretiyle kapanır.
  - Personel RS PMS'te elle giriş, çıkış, oda değişimi ya da iptal yaptıysa RS PMS kazanır. Fark mutabakata düşer.
- **POS çekleri:** IFC8 logu okunur (docs/04 §4.7). *Folyoya yaz* açıksa çekler RS PMS folyolarına da yazılır.
- **Sessizlik:** santral, TV, kapı kilidi ve misafir e-postası sessizdir (her biri ayrı anahtar). Gece kapanışı RS PMS'te yapılabilir
  (oda gelirini karşılaştırmak için); eşitlemeye bağlı değildir.
- **Mutabakat:** her sabah *Miscellaneous → Mutabakat* okunur ya da e-postayla gelir.


## 6.8 Veri farkı (Ayarlar → Fidelio aktarımı → Veri farkı)

Aktarılan her profil ve rezervasyonda Fidelio'da dolu olup RS PMS'te kaybolan veri sayılır. Amaç: canlıya geçmeden "hangi bilgi
gelmiyor?" sorusunu veriyle yanıtlamak.

- **Türler:**
  - *Saklanmıyor:* importer'ın o kayıtta hiç okumadığı dolu kolon. Açıklama kolonları (`*_LONGDESC`, `*_SHORTDESC`, `*_DESC`) ve
    türetilen ad kolonları sayılmaz (kod tablosundan / addan gelir).
  - *Kesildi:* alan uzunluğunu aşan değer. Tek merkezde (`FidelioImporter::fit`) profil, adres, iletişim, rezervasyon ve
    booking satırındaki her metin kolonun gerçek uzunluğuna (MariaDB `information_schema`) kesilir; uzun değer profili ya da
    rezervasyonu düşürmez. Kaynak Fidelio kolonu bilinmiyorsa satır `tablo.kolon` adıyla görünür.
  - *Tanınmayan kod:* RS PMS kod tablolarında olmayan kod (kolon adı yerine kod türü yazılır: `countries`, `rate_codes`…).
  - *Okunamadı:* `…DATE` kolonunda tarihe çevrilemeyen değer.
  - *Birden çok değer:* e-postada iki `@`, telefon / faksta `;`, `,` ya da ` / `.
  - *Fidelio'da yeni kolon / Fidelio'dan kalkan kolon:* view'ın kolon listesi ilk görüldüğünde saklanır, sonra değişirse uyarı.
- **Sayım:** kayıt başına bir kez. Kaydın fark listesi `pms_legacy_extras.issues`'ta durur; yeniden aktarımda sayaç yalnız farkla
  değişir (çift sayım yok). Değer Fidelio'da düzelirse sayaç düşer, ham değer silinir. "Görülen kayıt" (`seen`) her kayıt için bir kez
  artar: yeni kayıtta da, rapordan önce aktarılmış olup yeniden aktarılanda da; farksız kaydın da boş iz satırı kalır, ikinci kez sayılmaz.
- **Ham değer:** kayıt başına `pms_legacy_extras.data` (kolon → Fidelio'daki değer, kesilmeden). Kişisel veri içerebilir: ekran ve CSV
  yalnız geçiş yetkisiyle açılır. Kişisel veri olabilecek kolonun (ad, iletişim, kimlik, adres, doğum, not …; `LegacyGapRecorder::personal`)
  örneği ekranın üst grubunda, ana tabloda ve CSV'de gösterilmez ("kişisel veri olabilir, gösterilmez"); yalnız gösterimdir, saklanan örnek
  ve ham kayıt değişmez. Öteki kolonların örnekleri maskesizdir (kolonun ne taşıdığını görmek için). Kart numarası: 13-19 haneli
  (boşluk / tire ayraçlı olabilir) ve Luhn denetiminden geçen rakam dizisi saklanmadan önce maskelenir, son 4 hane kalır
  (üyelik kartı numaraları hariç). CSV'de `=`, `+`, `-`, `@` ile başlayan hücre `'` ile başlar (formül enjeksiyonu).
  KVKK: anonimleştirilmiş profilin rezervasyonlarında fark yine sayılır ama ham değer (BOOKER, misafir adı …) ne kayda ne örneklere yazılır.
  Anonimleştirme kaldırıldı (kullanıcı kararı: misafir verisi hiçbir yoldan silinmez); önceki sürümde anonimleştirilmiş profile ve
  rezervasyonlarına ham değer yine yazılmaz. Otomatik silme yoktur.
- **Ham kayıt (bütün satır):** veri farkından ayrı olarak her profilin Fidelio'dan okunan bütün satırı `pms_legacy_raw_records`'ta düz
  JSON durur (`App\Domain\Migration\LegacyRawRecords`; varlıktan bağımsız, rezervasyon da kullanır). Biçim `{"view", "common", "rows"}`:
  tek satırlı kayıtta (profil, 52 kolon) dolu kolonlar `common`'da; çok satırlıda (rezervasyon geceleri) her satırda aynı olanlar bir kez
  `common`'da, değişenler gece sırasıyla `rows`'ta. Boş değer yazılmaz; kart numarasına benzeyen değer (13–19 hane, Luhn) maskelenir.
  Rezervasyonda (`entity` reservations, view PRO_ISV_RESERVATIONINFO, `legacy_id` ana RESERVATION_ID) satırlar gece satırlarıdır: fiyat
  kodu / pazar / tutar gibi gece gece değişenler `rows`'ta; eksik kod ya da başka hata yüzünden yazılamayan rezervasyonun da ham kaydı
  tutulur (neden geçmediği görülür). Misafiri anonim profil olan rezervasyonun ham kaydı yazılmaz.
  **RS PMS'e alınmayan rezervasyonlar** (kesimden önce ayrılmış, çıkmış 5/6/9, no-show 13, alınmayan iptal) de okunur ve yalnız ham
  kaydı gece satırlarıyla yazılır: parti en yeniden en eskiye ilerler, Fidelio bunlar için yeniden okunmaz. Rezervasyon listesine,
  geceye, müsaitliğe, istatistiğe girmez; partinin sonucunda `raw_only` sayılır. Ham kayıt misafirin Fidelio profil numarasını da
  tutar (`profile_legacy_id`). Ölçüm (1000 geçmiş
  rezervasyon, ortalama 4 gece, kolonların ~%60'ı dolu): ~2,5 KB / rezervasyon, tablo MariaDB'de ~3,8 MB; yazım MariaDB ~1,7–2 sn,
  SQLite ~0,4 sn.
  Her okumada güncellenir, kayıt RS PMS'teki değişiklik yüzünden yazılmasa da; veri farkı sayaçlarını etkilemez. Deneme partisi iz bırakmaz.
- **Fidelio birleştirmesi (MERGEDTO_PROFILE_ID → `merged_into_id`):** sonraki okumada boşalır ya da değişirse bağ kaldırılır / yeni hedefe
  geçer, profil özetleri ayrılır. Yalnız kaynağı kesin bağda: önceki ham kayıttaki MERGEDTO bugünkü bağın hedefidir ve birleştirme RS PMS'te
  yapılmamıştır (`merged_at` ham kayıttaki MERGETIME'a eşit ya da boş, değişiklik kaydında RS PMS birleştirmesi yok). Ötekine dokunulmaz;
  var olan bağın üstüne de yazılmaz.
- **Geçmiş konaklamalar (`pms_legacy_stays`, salt okunur):** RS PMS'e alınmayan çıkmış (5 / 6 / 9), no-show (13) ve iptal (12)
  rezervasyonların sorgulanabilir özeti: Fidelio no (= onay no), CRS no, profil, geliş / ayrılış, gece, oda, oda tipi, fiyat kodu,
  yetişkin / çocuk, tutar + para birimi, acenta / şirket, durum. Ham kayıtla aynı partide yazılır (sonuçta `history`); bu sürümden önce
  aktarılmış ham kayıtlar için `php artisan pms:legacy-stays` Fidelio'ya bağlanmadan ham kayıtlardan kurar (yeniden çalıştırmak güvenli).
  - RS PMS rezervasyonu değildir: `pms_reservations` / gece / folyo yazılmaz; doluluk, müsaitlik, istatistik, kasa, gece kapanışı ve
    Simphony ad araması görmez. Profil istatistik satırı Fidelio toplamlarını zaten `pms_profile_stats`'tan alır: buradan toplanmaz.
  - Durum aktarımla aynı kuraldan (`FidelioImporter::statusCalc`): durum metninde NO SHOW → no-show; RESERVATIONSTATUS 3 ya da
    metinde CANCEL → iptal; yoksa CALCULATEDSTATUS.
  - Tutar: gece tutarları toplamı (elle tutar önce) × oda sayısı (NOOFROOMS; çok odalı konaklama tek satır, kartta "3 oda"),
    rezervasyonun para biriminde (yerel değilse dövizli kolonlar); iptal / no-show satırında tutar ve gece gösterilmez, konaklama
    sayılmaz (Varsayılan (Suite8)).
  - **Geçmiş kayıt hiçbir yoldan silinmez** (kullanıcı kararı; anonimleştirme yok). Rezervasyon başına tek görünen misafir satırı:
    Fidelio'da misafir (PROFILE_ID) değişirse eski misafirin satırı `replaced` olur, kartlarda görünmez (misafir geri dönerse yeniden görünür).
  - Aynı Fidelio rezervasyonu RS PMS'te varsa (ör. içeride aktarılıp eşitlemeyle çıkış yapmış) RS PMS kaydı kazanır: satır yazılmaz,
    önceden yazılmışsa listede gösterilmez.
  - Ek misafir (PRO_ISV_MULTIGUEST_LIST) geçmiş konaklamada kendi profiline `accompanying` satırı alır; paylaşan misafir zaten kendi
    rezervasyonuyla gelir. Ek misafir satırları rezervasyon başına ham kayıtta (`guests`) durur; `pms:legacy-stays` önce misafir
    satırlarını, sonra bu ham kayıtlardan ek misafir satırlarını kurar (anonimleştirilmiş profile yazılmaz). Bu sürümden önce okunmuş ek
    misafirlerin ham kaydı yoktur: ek misafir aktarımının bir turu ham kaydı yazar.
  - Profil kartı (yetki kartınki): RS PMS konaklamalarıyla tek liste, en yeni önce, 20'şer sayfa; Fidelio satırı etiketli, onay no
    "Fidelio kaydı" ekranını açar (yalnız o profilin satırı). Şirket / acenta kartında Fidelio şirket / acenta numarasıyla misafir
    satırları; grup / kaynak profilinde kaynakta bilgi yok.
  - RS PMS birleştirmesinde kalan profile taşınır (asıl misafir ile ek misafiri birleşirse iki satır da kalır, kartta misafir satırı görünür). Fidelio'daki
    birleştirme (merged_into_id) satırı taşımaz: kart ona birleştirilmiş profillerin satırlarını okuma anında bulur. Aktarım birleşik
    profilin satırını kalan profile yazar; Fidelio birleştirmeyi geri alır ya da hedefini değiştirirse (`unlinkFidelioMerge`) satır
    profile döner, yeni hedefin kartında okuma anında görünür. RS PMS'te açılmış şirket / acentaya birleştirilen Fidelio şirketi / acentasının numaralarıyla da aranır.
  - Ham kaydı olmayan satırda "Fidelio kaydı" bağlantısı gösterilmez. Aktarım anonim işaretli profilin geçmişini yazmaz (önceki sürüm).
  - Kartta RS PMS konaklamasının altında o konaklamanın trace / misafir istekleri (`pms_traces`), özel istekleri
    (`pms_reservation_special_requests`) ve notları (açıklama, iç not, rezervasyon notları) görünür: misafir yeniden geldiğinde geçmiş
    istekleri görülür. Fidelio'nun trace / tercih görünümleri henüz bilinmiyor; Fidelio satırında yok, aktarımı tahminle yazılmadı.
  - Ölçüm (1000 geçmiş rezervasyon, 1–7 gece, TL / EUR, 200 profil): ham kayıt + geçmiş satırı birlikte MariaDB ~1,6 sn, SQLite
    ~0,6 sn; `pms:legacy-stays` 1000 kayıt MariaDB ~1,5 sn; tablo ~96 KB; kart sayfası ~3 ms.
- **"Fidelio kaydı" ekranı (profil ve rezervasyon kartı → *Fidelio kaydı* düğmesi, salt okunur):** ham kayıttaki her kolon, değeri,
  RS PMS karşılığı (`App\Domain\Migration\FidelioColumns`, docs/fidelio/kolon-kolon.md'nin kopyası; eşitliğini test denetler) ve
  **Kullanılmıyor** işareti (aktarımın o kayıtta okumadığı dolu kolon — veri farkı kaydı — ya da belgede "Kullanılmaz"). Belgede olmayan
  kolon "Fidelio'da yeni kolon" diye görünür. Aynı kimlikle saklanan bütün view'lar ayrı bölümdür (`LegacyRawRecordView::ENTITIES`): profilde
  `identities` / `links` / `cards`, rezervasyonda `guests`; ham kaydı olmayanın bölümü çıkmaz. İngilizce ekranda karşılık açıklamaları
  İngilizcedir (`FidelioColumns::EN`; yeni açıklamanın İngilizcesini test ister). Rezervasyonda ortak kolonlar bir tabloda, gece gece değişenler gece başına satırda; çok
  odalı rezervasyonun her odası ana RESERVATION_ID'nin kaydını gösterir. Yetki kartınki (`profiles.edit` / `reservations.edit`); kart
  numaraları maskeli kalır; anonim profilde ve misafiri anonim rezervasyonda düğme yok, adres 404.
- **"Fidelio kaydı"nda gece promosyonları ve sanal numaralar (SORU-43):** rezervasyon ekranında ve profil kartı → geçmiş konaklama
  satırında (`/profiles/{id}/fidelio/stays/{no}`) bölümlerin sonunda. *Gece promosyonları* rezervasyon ham kaydının gecelerinin
  (`DETAIL_ID` = `RESDETAIL_ID`) `PRO_ISV_PROMOTIONS` satırlarıdır, gece sırasıyla tek tabloda; RS PMS'te gecesi olan satırda durum yazılır:
  *Sayılıyor* (Fidelio satırı toplama ve PROISV view'ına giriyor), *Bilgi* (gecede RS PMS'in kendi promosyon satırı var, o sayılıyor),
  *Fidelio'da artık yok* (`removed_at`). Geçmiş konaklamada (RS PMS'te gecesi yok) durum sütunu çıkmaz. *Sanal dahili numaralar*
  ana RESERVATION_ID'nin `PRO_ISV_VIRTUALNUMBERS` ham kaydıdır. Kolon karşılıkları kolon-kolon belgesinden (`FidelioColumns`).
- **Ekranın üstü — "Fidelio'da dolu, RS PMS'te kullanılmıyor":** türü *Saklanmıyor* olan kolonlar, kolon başına kaç kayıtta dolu ve
  doluluk (karar süzgecinden bağımsız, bütün resim). Kişisel veri olabilecek kolonda (ad, iletişim, kimlik, adres, doğum, serbest not,
  kullanıcı adı; `LegacyGapRecorder::personal`) örnek gösterilmez ("kişisel veri olabilir").
- **Ekran:** kolon, tür, kayıt sayısı, doluluk (kayıt / görülen kayıt), en uzun değer, en çok 3 örnek, ilk / son görülme.
  Tür süzgeci, "Gerek yok" denenleri gizleme, CSV indir (`;` ayraçlı, Excel için BOM'lu).
- **Alan açılsın mı?** Her satırda karar: *Evet, alan açılsın* / *Gerek yok* / karar yok. Karar yalnız rapor içindir; alanı geliştirici açar.

### Operatör için

1. Profil ve rezervasyon aktarımı ilerlerken *Veri farkı* sekmesini açın; en çok kayıtta görülen satırlardan başlayın.
2. Her satır için örneklere bakın: bilgi otelde kullanılıyorsa *Evet, alan açılsın*, kullanılmıyorsa *Gerek yok* seçin.
3. CSV'yi indirip kararla birlikte geliştiriciye iletin.
4. Alan açıldıktan sonra saklanan ham değerler taşınır (yalnız boş alanlar dolar, RS PMS'te girilmiş değer ezilmez; yeniden çalıştırmak güvenli):
   `php artisan pms:legacy-promote --field=occupation --from=PROFESSION --entity=profiles --dry-run` ile sayın, sonra `--dry-run` olmadan
   çalıştırın. Çok odalı rezervasyonda kardeşlerin (X-2, X-3) hepsine yazılır. Kimlik, bağ ve durum kolonlarına yazılmaz.
   Tarih ve sayı kolonuna değer çevrilerek yazılır; kolondan uzun ya da türü uymayan değer atlanır, sayılır ve kayıt kimliğiyle
   listelenir (komut yarıda durmaz).
5. *Fidelio'da yeni kolon* uyarısı Fidelio sürüm / view değişikliği demektir: geliştiriciye bildirin.

## 6.9 Günlük toplamlar, kurlar ve oda tipi tanımları (V8LIVE)

Kaynak `V8LIVE` şemasıdır; bağlantı ayarı *Fidelio aktarımı* ile aynıdır, kullanıcının bu view'larda okuma yetkisi olmalıdır. Okumayı ekrandaki
düğme (Mutabakat → Günlük doluluk; yetki `setup.migration`) ya da `php artisan pms:fidelio-daily` başlatır. İkisi de §6.6'daki istek sırasından,
ayrı süreçte ve aktarım kilidi altında çalışır.

- **Gece okuması:** 02:00–05:59 arasında (Lefkoşa) gecede bir kez, son 31 gün ve 365 gün ileri. Geçmişi okumaz; geçmişin tamamı yalnız düğme ya da
  komutla gelir. Çalışma koşulu: Geçiş Merkezi kipi *veri aktarımı* ya da *paralel dönem*, Fidelio bağlantısı girilmiş ve *Fidelio günlük
  toplamları ve kurları* modülü açık (varsayılan açık). Süre yetmezse on dakika sonraki tur sürdürür; bir gecede üç hatadan sonra bırakılır.
- **Kilit süresi:** bir tur aktarım kilidini en çok 180 saniye tutar; sınırda süreç sonlandırılır (açık işlem geri alınır) ve sonraki tur dilimi
  yarıya indirir. Okuma hızlıysa dilim yeniden 31 güne çıkar.
- **Tanım tablosu okunamazsa** (`PRO_ISV_ZCUR`, `YCAT`, `YCAD`) günlük toplamlar yine gelir. Hata Günlük doluluk ekranında, istek sonucunda ve Geçiş
  Merkezi'nde ayrı görünür. `PRO_ISV_ZCUR` yoksa kurlar ham durur, sonraki başarılı turda yazılır.

- **Günlük toplam deposu** (`pms_fidelio_daily_totals`): tarih × view × (oda tipi ya da döviz) tek satır. Bütün kolonlar ham haliyle JSON'da,
  sık kullanılanlar ayrı sütunda. Yeniden okuma aynı satırı günceller. RS PMS istatistikleri bu tabloyu okumaz.
- **Pencere:** 31 günlük dilimler. Önce bir ay öncesinden 365 gün ileriye, sonra geçmişe; oda sayısı gelmeyen ilk dilimde geçmiş biter. Bir
  tur 120 saniyeyi aşacaksa yeni dilime başlamaz, konum saklanır, sonraki tur sürer. Komut geçmiş bitene kadar turları kendisi yineler ve arada
  65 saniye bekler. *Bu aralığı oku* / `--from --to` en çok 93 günü yeniden okur. Bir view hata verirse o dilimden hiçbir şey yazılmaz.
- **Kurlar** → `pms_exchange_rates` (`day` / `month` / `year`, kaynak `fidelio`):
  - Elle ya da bankadan girilmiş kur ezilmez.
  - Gün kuru yalnız RS PMS'in o dövizdeki **kendi son kurundan önceki** günlere yazılır. Böylece bugünün geçerli kuru Fidelio'dan gelmez. Kendi
    kuru hiç olmayan dövizde gün kuru yazılmaz ("henüz kur yok"); ilk kur girilince sonraki turda geçmiş dolar.
  - Yazmadan önce en yakın günün kuruyla karşılaştırılır; ters ya da %20-25'ten uzaksa o döviz yazılmaz, raporlanır.
  - Eşleme `ZCUR_ISO3` iledir. EUP / USP kendi satırına, UST / STR hiçbirine yazılır. Tam 1 kur "girilmemiş" sayılır.
  - `pms_currencies.legacy_id` yalnız boşsa dolar. Dövizlerin durumu Günlük doluluk ekranının altında listelenir.
- **Oda tipi ve sınıfı** (`YCAT`, `YCAD`): `legacy_id` ile, boşsa kodla eşlenir. Otelin RS PMS'teki değeri ezilmez; fark hem ekranda hem §6.8 veri
  farkında ("RS PMS korundu") görünür. Eksik oda **tipi** açılmaz, bildirilir; eksik oda **sınıfı** açılır. `min_persons`, `not_sold_alone`,
  `is_suite` yalnız bilgidir. Sütunu olmayan kolonlar `pms_legacy_extras`'ta (`room_types`, `room_classes`, `currencies`) ham durur.

### Otel kurunun yuvarlanması (EUP / USP)

Ayarlar → Döviz kurları → kural: kaynak kur → oran (%) → **yuvarlama (ondalık)**. Üç otel kuruna da uygulanır; boşsa yuvarlanmaz. Doğrudan elle
girilen otel kuru yuvarlanmaz (banka kuru elle girilirse otel kuru kuralla hesaplanır ve yuvarlanır). Kurulum değerleri: EUP kaynağı EUR, USP
kaynağı USD, döviz satış, oran 0, 2 ondalık; var olan kural ezilmez, kural para birimi satırı açıksa oluşur. 1. yayında elle
ve yuvarlamasız açılmış EUP / USP kuralını `2026_12_29_120000` göçü bu değerlere çevirir; personelin değiştirdiği kurala dokunmaz. Fidelio KKTC Merkez Bankası satış
kurunu kullandığından varsayılan kaynak **KKTC Merkez Bankası**'dır (`https://mb.gov.ct.tr/kur/gunluk.xml`); ekrandan seçilmiş kaynak korunur.

## 6.10 Profile bağlı view'lar ve tamamlama imleci

Profil partisi kimlik bildirimini (`PRO_GIYKIMBIL`), profil bağlarını (`PRO_ISV_IND_FAM_LINKS`) ve kartları (`PRO_ISV_MEMBERCARDINFO`) profil
kimliğiyle okur (§6.6). Bu üç view'ın her satırı, bütün kolonlarıyla, profil başına ham kayıtta durur (`pms_legacy_raw_records`, entity
`identities` / `links` / `cards`). Okunmayan dolu kolon ya da yeni kolon §6.8 veri farkında görünür. Kart view'ı maskelenmez (kart numarası
değil, üyelik numarasıdır); diğer view'larda kart numarası maskelidir. Bağ satırındaki bağlı profilin adı ve durumu (`LP_NAME1`,
`LP_FORMATTEDNAME`, `LP_ACTIVE_STATUS`) da ham kayıtta durur; RS PMS'te türetildiği için fark sayılmaz.

**Kimlik bildirimi RS PMS'te yalnız boş olanı doldurur**, dolu değerin üstüne yazmaz:

- Profil: baba / ana adı, doğum yeri ve tarihi (`DOGUMTARIHI2`, yoksa `DOGUMTARIHI`), cinsiyet (`CINSIYET` E / K), medeni hal (`MEDENIHALI`
  E evli / B bekâr; dul / boşanmış kodu tahmin edilmez, gerçek kod veri farkında "tanınmayan kod" olarak görülünce eşlenir. Fidelio değeri
  ham kayıtta aynen durur), meslek (`ISI`). Profilin en yeni bildirimi kullanılır.
- TC kimlik belgesi: seri no (`KIMLIKSERINO`) ve nüfus kaydı (il, ilçe, mahalle, cilt, aile sıra, sıra no, HES kodu) belge boşsa.
- İkamet adresi: profilin hiç adresi yoksa ev adresi (`line1`). Telefon ve cep: o tür hiç yoksa. Alt kayıt izi (`pms_legacy_child_marks`)
  RS PMS'te değişmişse (personel sildiyse) eklenmez.
- Araç plakası: bildirimin gecesinin (`YDET_ID` → `pms_reservation_nights.legacy_id`) rezervasyonunda plaka boşsa; her bildirim satırı kendi gecesine.
- Belge türü (`KIMLIKBELGESITURU`) yazılmaz, ham kayıtta kalır.

**Rezervasyona ve güne bağlı view'lar** (her satır bütün kolonlarıyla ham kayıtta ve veri farkında):

- `PRO_ISV_PROMOTIONS` (gece başına, `RESDETAIL_ID` = gecenin `legacy_id`'si) → `pms_reservation_night_promotions` (gecenin tutarları olduğu
  gibi; gece fiyatı ve folyo değişmez). Promosyon önce Fidelio kodunun tamamıyla (`legacy_id`), sonra RS PMS'in aynı kodlu promosyonuyla
  bulunur (dokunulmaz); yoksa **pasif** ve değeri 0 açılır (yeni rezervasyona uygulanmaz). Kod kesilmez (20 karakter); ayrı Fidelio kodları
  birleşmez. Gecede aynı promosyonun her kuralı ayrı satırdır: kural kodu, adı ve türü gece satırında aynen saklanır (türün eşlemesi
  doğrulanmadığından veri farkında "Eşleme doğrulanacak"). Gece satırının anahtarı promosyon + kural kodudur (harfe duyarlı; kuralın adı
  ya da türü Fidelio'da değişirse aynı satır güncellenir; kod yoksa promosyon + ad + tür); aynı kural iki kez gelirse tutarlar toplanır,
  hiçbir tutar kaybolmaz. Gecenin okuması başarılıyken Fidelio'da artık olmayan (kuralı kalkmış, kodu ya da kodsuz kuralın adı / türü
  değişmiş, gecenin hiç satırı kalmamış) aktarım satırı silinmez: "Fidelio'da artık yok" (`removed_at`) işaretlenir, toplama ve PROISV
  view'ına girmez; geri gelirse işaret kalkar. **RS PMS satırı önce gelir:** RS PMS'te yeniden fiyatlanan gecede iki satır birlikte kalır
  (Fidelio satırı işaretlenmez, silinmez); gecede RS PMS'in kendi geçerli satırı (`legacy_system` boş) varsa gece toplamı ve PROISV view'ı yalnız
  onu sayar, Fidelio satırı bilgi olarak "Fidelio kaydı"nda görünür; yoksa Fidelio satırı sayılır. Folyo ve gece fiyatı değişmez. **Bilinen istisna (otelin cevabı bekleniyor):** RS PMS geceyi
  promosyonsuz yeniden fiyatladıysa gecede RS PMS satırı olmaz ve Fidelio indirimi sayılmaya devam eder (gece tutarı artık RS PMS'in
  promosyonsuz fiyatı); Fidelio gece fiyatının indirimli olup olmadığı netleşince ele alınacak. Elle girilen satıra dokunulmaz
  (eşleşmeye de girmez: aynı promosyonun RS PMS satırı ezilmez, Fidelio satırı ayrı yazılır); view tümden boş dönerse ya da okunamazsa işaretlenmez;
  gecenin bir satırı eşlenemezse o gece işaretlenmez. Tek gecenin satırları tavanı aşarsa anahtar sırasıyla (`PROM_SHORTDESC`, `RULE_SHORTDESC`, `LOCAL_AMOUNT`)
  sayfalanır.
- **Gece satırı yerinde kalır (HATA-150):** RS PMS'te kişi sayısı, fiyat kodu, oda tipi, promosyon, elle fiyat ya da tarih değişince tarihi
  süren gecenin satırı güncellenir: id, `legacy_id` (DETAIL_ID) ve Fidelio gece promosyonları (`legacy_system`, `removed_at` dahil) kalır,
  fiyat yeni hesaptan gelir; yalnız RS PMS'in kendi promosyon satırı (`legacy_system` boş) yenilenir. Fidelio
  promosyon tutarı yeni hesaba **girmez** (bilgi satırıdır). Konaklamadan kalkan (kısaltma, geri alınan rezervasyonun geçmiş gecesi,
  eşitlemede Fidelio'nun kaldırdığı) gece, promosyonlarıyla değişiklik kaydına yazılarak silinir (`row_deleted`); eşitleme gecenin
  DETAIL_ID'sini değiştirirse eskisi değişiklik kaydında kalır (`updated`). Kod: `ReservationService::dropNights / discardNights`, `NightRows`.
- Kimliği ya da günü boş satır kaybolmaz: içeriğiyle ham kayda yazılır (anahtar `bos:` + satır içeriğinin özeti; yeniden okununca aynı
  kayıt), veri farkında "Okunamadı". Veri farkı ekranının altındaki **Kimliksiz satırlar** listesi (gece promosyonu, sanal numara, günlük
  oda / OOO) her satırı "Fidelio kaydı" ekranında bütün kolonlarıyla açar (`setup.fidelio-sync.gaps.orphan`, geçiş yetkisi; anahtar biçimi
  `bos:` + 16 onaltılık hane, başkası 404).
- `PRO_ISV_VIRTUALNUMBERS` → `pms_virtual_numbers` (tesiste tekil) ve atama (rezervasyon + numara başına bir; `ISINUSE` 1 kullanımda).
- `PRO_ISV_DAILY_ROOMBED_RMTYP` (oda) ve `PRO_ISV_OOOROOMBEDS_ROOMTYPE` (OOO / OOS oda) → `pms_inventory_daily` (`physical_rooms`,
  `out_of_order`, `out_of_service`). Yalnız **RS PMS'in ilk kendi gününden** (ilk gece kapanışının iş günü, yoksa iş günü) önceki ve o oda
  tipinde RS PMS satırı olmayan günler yazılır: iş günü ve sonrası, müsaitlik ve RS PMS'in kapattığı günün istatistiği değişmez. Tamamlamanın
  yazdığı satır (`legacy_system` = fidelio) yeniden okumada Fidelio'daki düzeltmeyle güncellenir; RS PMS'in satırına dokunulmaz.
  `available` = oda − OOO, eksiye düşmez. Müsaitliğin yeniden hesabı (rezervasyon aktarımının sonu, tarih değişikliği, blok, müsaitlik
  ekranı) bu günlerin oda / OOO / OOS sayısını bugünkü oda tablosuyla ezmez; satış ve blok kolonları eskisi gibi hesaplanır. Koruma
  yalnız RS PMS'in ilk kendi gününden önceki günlerdedir: o gün ve sonrası, işaret kalmış olsa da, bugünkü oda tablosundan hesaplanır. Geçmiş günün
  istatistiği bu envanterden `pms:statistics-backfill` ile hesaplanır (yatak = oda × oda tipinin yatağı). Fidelio'nun yatak sayıları
  (`NOOFBEDS`, `OOOBEDS`, `OOSBEDS`) ham kayıtta kalır; hesaplanandan farklıysa veri farkında "RS PMS hesabından farklı". RS PMS'te
  bulunmayan oda tipi "tanınmayan kod".

**Tamamlama imleci** (Ayarlar → Fidelio aktarımı → *Tamamlama*; `php artisan pms:fidelio-complete`): daha önce aktarılmış profillere ve
rezervasyonlara, onları yeniden okumadan yalnız bu view'ları okuyarak ekler. Dört aşama sırayla:

1. Profiller: RS PMS profilleri id sırasıyla, partide en çok 1000 (10–1000, `--batch`); kimlik bildirimi, bağ, kart. Dakikada bir partiyle
   317 bin profil ~5,5 saatte gezilir (200'lük partiyle ~26 saat). Alt view dilimi bütün profil eşlemesini okumaz, yalnız dilimin profillerini.
2. Rezervasyonlar: aktarılmış rezervasyonlar id sırasıyla; gecelerinin promosyonları ve sanal numaraları.
   Rezervasyon aktarımı bitmeden aşama bitmez: gelenleri işler, sonra "Rezervasyonlar bekleniyor"da kalır (durum *Çalışıyor*; zamanlayıcı
   yeni rezervasyon yokken istek açmaz) ve aktarım bitince (ya da bittikten sonraki *Yenileri al* turunda) kendiliğinden 3. aşamaya geçer.
   Geçmeseydi henüz aktarılmamış rezervasyon 3. aşamada geçmiş konaklama sayılırdı.
3. Geçmiş konaklamalar: rezervasyon ham kaydı olup RS PMS'te rezervasyonu olmayan Fidelio konaklamaları (geçmiş konaklama listesinin
   kaynağı); gecelerinin (ham kayıttaki `DETAIL_ID`) promosyonları ve sanal numaraları okunur, ham kayda ve veri farkına yazılır.
4. Envanter: RS PMS'in ilk kendi gününden geriye 31 günlük dilimler, Fidelio'nun en eski gününe kadar (iki view'ın `MIN(DDATE)`'i turda bir
   kez okunur; kapalı sezon gibi boş aylar geçilir, bir partide en çok 12 boş dilim). En eski gün sorgusu desteklenmiyorsa (ORA-00904 /
   00932 / 01031) art arda 12 boş dilimde ya da 1990-01-01'de biter; geçici hata (zaman aşımı vb.) parti hatasıdır, sonraki partide yeniden
   denenir (üç ardışık hatada imleç duraklar). Biten envanter sonraki *Başlat*'ta yeniden okunmaz (*Baştan* okur).
   View'lardan biri okunamıyorsa (ORA-00942) aşama o turda atlanır ("atlandı" notu), konum ilerlemez ve "bitti" yazılmaz; izin verilince
   *Başlat* envanteri yeniden okur.

- Rezervasyon partisi gece bütçesiyle de sınırlıdır (en çok 2000 gece; tek rezervasyon bütçeyi aşsa da okunur): parti ~20 promosyon + ~10
  rezervasyon sorgusu yapar, canlı eşitleme kilidi uzun beklemez. Promosyon ve sanal numara yazımı rezervasyonları ortak sırayla (id,
  paylaşım grubu, oda) kilitler, sonra geceleri id sırasıyla.

- Konum `pms_settings` (`fidelio_completion`) içindedir. *Başlat* bittikten sonra yeni aktarılan profil ve rezervasyonlarla kaldığı yerden sürer.
- *Başlat* / *Duraklat* / *Sürdür* / *Baştan* (`--start`, `--pause`, `--resume`, `--restart`). Zamanlayıcı her dakika, imleç çalışıyorsa bir
  parti çalıştırır. Parti §6.6'daki istek sırasından (`complete`), ayrı süreçte ve aktarım kilidi altında koşar; aktarım partisi sürerken bekler.
- Önce view'lar okunur, sonra kısa işlemlerle (25 profil, 100 gece / rezervasyon) yazılır. Okuma hata verirse hiçbir şey yazılmaz, konum ilerlemez; üç hatadan sonra
  imleç duraklar. Süreç parti bitmeden sonlanırsa (çökme, süre sınırı, bellek) bu da hata sayılır: parti başlamadan önce durum satırına
  işaret yazılır, sonraki parti işareti görünce hata sayacını artırır; üçüncüde imleç duraklar (aynı parti her dakika sonsuz denenmez).
  View yoksa (ORA-00942) o bilgi atlanır ve kartta not olarak görünür.
- **Yavaş view (süre bütçesi):** yarıda kalan partiden sonra o aşamanın partisi yarıya iner; 450 sn'yi (aktarımın okuma bütçesi, kesin
  sınırın yarısı) aşan partiden sonra orantılı küçülür (100 kimlikten, yani bir sorgudan aşağı değil: yavaş view'da sorgu süresi 62–100
  kimlikte aynı, 1000'de ölçülmedi, 70 sn'de bitmemişti; 100'ün altına küçülmek süre kazandırmaz); bütçenin yarısında biten partiden sonra ikiye katlanarak ekrandaki partiye döner.
  Üst sınır aşama başına durum satırında (`cap`) durur; ekrandaki / kayıtlı parti büyüklüğü, konum ve sayaçlar değişmez. Tamamlama
  `PRO_ISV_RESERVATIONREVENUE`'yu okumaz; otel ölçümünde kimlik bildirimi 0,5 sn, kartlar 29 ms (100 kimlik): 1000'lik parti sınırın çok altında.
- Tekrar çalışınca çift kayıt olmaz: bağ ve kart tekildir, alanlar yalnız boşsa dolar, ham kayıt profil başına tek satırdır. *Baştan* hiçbir kaydı
  silmez ve bütün aşamaları yeniden çalıştırır (profiller, rezervasyonlar, geçmiş konaklamalar, envanter en eski güne dek). Profilde yalnız
  boş alan dolar, eksik bağ / kart eklenir (elle girilen değer ezilmez); gece promosyonu, sanal numara ve tamamlamanın yazdığı envanter günü
  Fidelio'nun son hâline güncellenir (RS PMS ekranında düzenlenmezler); RS PMS'in kendi envanter günü korunur. Denetim (başlat, duraklat, baştan, parti büyüklüğü) ayar satırının kilidi altında yazılır; parti sonu
  durumu kilit altında yeniden okur, yalnız kendi ilerlemesini yazar. Parti sürerken *Baştan* basılırsa (tur numarası değişir) o partinin
  ilerlemesi yazılmaz, eski konum geri gelmez.
- Kilit sırası ekranlarla ortaktır (rezervasyon → oda → oda tipi → profil): kimlik bildirimi dilimi plakasını yazacağı rezervasyonları
  profillerden önce kilitler. Rezervasyonlar gece kimliğiyle (`pms_reservation_nights.legacy_id`, dizin `pms_res_nights_legacy_idx`) tek
  sorguda bulunur. Dizin yeniden çalıştırılabilir göçle, MariaDB'de çevrimiçi (`ALGORITHM=INPLACE, LOCK=NONE`) eklenir; yerel ölçüm:
  1 milyon gecede 1,3 sn (EXPLAIN: type=ref, dizin kullanılıyor; önce type=ALL).

## 6.11 Folyo arşivi (PRO_ISV_POSTINGS, PRO_ISV_RESERVATIONREVENUE)

Fidelio'nun **bütün** folyo hareketleri ve gece başına geliri, view'ların bütün kolonlarıyla, salt okunur iki arşiv tablosuna yazılır
(kullanıcı isteği: PROISV'deki bütün veri alınır). Bu geçmiş hareketler RS PMS'in canlı folyosuna (`pms_postings`, `pms_folios`), defterine,
gün sonuna, istatistiğine (`pms_daily_revenue`, `pms_daily_statistics`) ve Logo'ya **karışmaz**: arşivi yalnız bu imleç yazar, yalnız profil
kartındaki *Folyo hareketleri* listesi okur. Açık bakiye devri (`balances`, §6.6) ve rezervasyon / profil imleçleri ayrıdır, değişmez.

| Tablo | Kaynak | Satır | Tekil anahtar |
|---|---|---|---|
| `pms_legacy_postings` | `PRO_ISV_POSTINGS` (45 kolon) | hareket başına | `property_id, posting_id` |
| `pms_legacy_revenue` | `PRO_ISV_RESERVATIONREVENUE` (86 kolon) | view satırı (rezervasyon, rezervasyonsuz hesap ya da sahipsiz) | `property_id, row_key` |

- **Tipli kolon, JSON değil.** Her view kolonu kendi tipinde bir tablo kolonudur; adı Fidelio kolonunun küçük harflisidir (`POSTING_SUMUPAMOUNT`
  → `posting_sumupamount`). Tipler: kimlik `bigint`, sayı `int`, tutar `decimal(18,4)`, miktar `decimal(14,3)`, kur `decimal(18,8)`, tarih,
  tarih-saat, metin (kolona göre 10–1000 karakter). Bütün `*_ID` değerleri **Fidelio** kimliğidir; RS PMS tablolarına yabancı anahtar yoktur.
- **Hiçbir değer kaybolmaz:** tipe uymayan (sayı olmayan kimlik, okunamayan ya da takvimde olmayan tarih, ölçeği aşan ondalık) ya da kolon boyunu aşan değer, ve view'a
  sonradan eklenmiş kolon, satırın `extra` kolonunda ham (maskeli) değeriyle durur; yeni kolon panelde not olarak görünür.
- **Kart numarası maskeli:** bütün metin kolonlarında 13–19 haneli, Luhn'a uyan değer `••••1111` biçimine çevrilir (§6.8 ile aynı kural).
- **Gelir satırı anahtarı:** `sahip | DETAIL_ID | DDATE | özet`. Sahip `RESERVATION_ID`; rezervasyonsuz hesapta `F` + `FA_ID`; ikisi de
  yoksa `-`. Özet satırın bütün view kolonlarının (tipli değer ve tipe uymayan ham değer; sonradan eklenen kolon hariç) SHA-256'sının ilk 16
  hanesidir. Bütünüyle aynı satırlar okuma sırasıyla `#2`, `#3` … alır. Anahtar, bir sahibin okunan bütün satırlarıyla birlikte belirlenir
  (yazma dilimlerine bölünmeden önce): değişmeyen satır her okumada aynı anahtarda kalır, değişen satır yeni anahtarla yazılır.
- **Silinmez, ayrılır:** yeniden okuma satırı günceller. Bütünüyle okunan aralıkta (hareketlerde kimlik aralığı; gelirde sahiplerin bütün
  satırları ya da tarih penceresi; aşama başında en büyük kimliğin üstü) bu okumada gelmeyen satır silinmez, `removed_at` ile
  *Fidelio'da artık yok* işaretlenir (`read_run`: satırın son okunduğu pencere). İşaretli satır profil kartında ayrı listede durur; listeye ve
  toplamlara girmez. Satır yeniden gelirse işaret kalkar. Panelde *Fidelio'da artık yok* sayısı görünür.
- **Toptan işaretleme yok:** arşivde satırı olan bir aralık bütünüyle boş dönerse ya da view'ın `MAX`'ı boş dönerse (yetki / şema / geçici
  okuma sorunu olabilir) hiçbir satır işaretlenmez; kartta not çıkar (*aralık boş döndü* / *view boş döndü*). Yalnız satır gelen aralıklarda
  ve en büyük kimliğin üstünde işaretlenir.
- **Kimlik 0:** `RESERVATION_ID` ya da `FA_ID` 0 (ya da negatif) sahipsiz sayılır (`NVL(…, 0) <= 0`): rezervasyonu 0, hesabı dolu satır
  hesap gelirine; ikisi de boş / 0 olan sahipsiz gelire düşer.

**İmleç** (Ayarlar → Fidelio aktarımı → *Folyo arşivi*; `php artisan pms:fidelio-folio`): konum `pms_settings` (`fidelio_folio_archive`).

- Dört aşama sırayla: folyo hareketleri (`POSTING_ID`), rezervasyon geliri (`RESERVATION_ID`), rezervasyonsuz hesap geliri (`FA_ID`, yalnız
  `RESERVATION_ID IS NULL`), **sahipsiz gelir** (ne rezervasyonu ne hesabı olan satırlar, `DDATE` pencereleri). Kimlik aşamaları en büyük
  kimlikten (bir kez `MAX`) aşağı iner; yalnız `SELECT`, pencere süzgeci ve `ROWNUM` tavanı (§6.6 sınır koruması). Gelirde pencere önce
  kimlikleri seçer (`GROUP BY`), satırlar sonra kimlik listesiyle okunur: bir rezervasyonun bütün geceleri aynı pencerede gelir. Tek kimliğin
  satırları tavanı aşarsa (çok uzun açık hesap) satırlar view'ın **bütün kolonlarıyla** sıralanıp 200'lük sayfalarla okunur (sıra
  kolonları eşit olup başka kolonu farklı satır sayfa sınırında yer değiştiremez; bütünüyle aynı satırlar birbirinin yerine geçer, sayı
  değişmez); arşiv durmaz.
- Sahipsiz gelir: önce ileri tarihli satırlar (yarından 2100'e tek pencere), sonra yarından 1990'a tarih pencereleri (ilk 31 gün; yarıdan az satırda iki katı, en çok 366 gün). Pencere parti tavanına
  değerse yazılmaz, gün sayısı yarıya iner; tek günde tavan aşılırsa 5000'lik partiyle okunur, o da aşılırsa hata (veri kesilmez, üç
  denemede duraklar). Son pencere 1990'dan eski ve tarihsiz sahipsiz satırları okur (turda bir kez).
- Pencere başına en çok 1000 (50–5000, `--batch`) hareket ya da gelir kimliği. **Yavaş view:** kimlik aşamalarında (hareket, rezervasyon
  geliri, hesap geliri) pencere 450 sn'yi (aktarımın okuma bütçesi, kesin sınırın yarısı) aşarsa o aşamanın penceresi orantılı küçülür (100
  kimlikten aşağı değil), bütçenin yarısında biten pencereden sonra ikiye katlanarak `--batch` değerine döner; yarıda kalan (öldürülen)
  pencereden sonra yarıya iner. Üst sınır durumda (`cap`) aşama başına durur; kayıtlı parti (`batch`), konum ve sayaçlar değişmez. Gelir
  penceresi 1 sayfa sorgusu + 100 kimlikte bir satır sorgusudur: otelde sorgu başına ~53 sn ile 1000 kimlik ≈ 11 sorgu ≈ 9,7 dk. Pencere genişliği aktarım imleciyle aynı kurala uyar: dolu
  pencerede sonraki üst sınır okunan en küçük kimliktir ve genişlik görülen sıklığa (okunan aralığın iki katı) iner; yarıdan az satırlı
  pencerede genişlik ikiye katlanır (en çok 5 milyon).
- *Başlat* / *Duraklat* / *Sürdür* / *Baştan* (`--start`, `--pause`, `--resume`, `--restart`). Bittikten sonra *Başlat* bütün view'ları
  yeniden gezer (geçiş gecesi son tur); satırlar güncellenir, çift kayıt olmaz. Zamanlayıcı her dakika, imleç çalışıyorsa §6.6 istek
  sırasından (`folio`) ayrı süreçte ve aktarım kilidi altında bir çalıştırma başlatır: yaklaşık 40 saniyelik süre bütçesi dolana dek art
  arda pencere okur (istek turu 45 sn). Fidelio'ya aynı anda tek sorgu gider. **Yol verme:** zamanlayıcıdan 10 sn geç başlar (aynı
  dakikada başlayan profil / rezervasyon partisi ve canlı eşitleme kilidi önce alır); her pencereden önce sırası gelmiş aktarım imleci ya da
  sırada bekleyen başka istek (canlı eşitleme, ekran) varsa durur, kilidi bırakır. Kart son çalıştırmanın satır sayısını, süresini ve dakikalık
  hızını gösterir (satır okumayan çalıştırma da günceller); yüzdeler ekranın dilinde (Türkçede `%12,5`). Bittikten sonraki *Başlat* önceki
  turun notlarını, son hatasını ve tur sayaçlarını siler. `pms:fidelio-folio` çıktısı arşivdeki gerçek hareket / gelir satırı sayısını yazar;
  aktarım kilidi meşgulse iş çalışmaz, çıktı "istek sırada" der. Okumadan yol veren çalıştırmanın çıktısı "bu çalıştırmada 0 satır" ve "yol
  verdi" der (önceki turun sayısı basılmaz); kartın son çalıştırma satırı okuyan son çalıştırmada kalır. *İstekler* listesinde arşiv ve
  tamamlama satırı o çalıştırmada okunan satırı ve aşamayı gösterir.
- **Süre tahmini:** bir pencere (1000 hareket) Fidelio'dan okunup yazılırken asıl süre okumadır. Dakikada 40 sn çalışmayla, pencere 2 sn
  sürerse dakikada yaklaşık 20 000, 5 sn sürerse 8 000 hareket: 1 milyon hareket 1–2 saatte (hedef ≤ 4 saat; pencere 9 sn'yi aşarsa hedef
  tutmaz, panelin hızı izlenir, `--batch` büyütülebilir). Eski kural (dakikada bir pencere) 1 milyon satırı en az 17 saatte bitirirdi.
  Gelir view'ı yavaşsa (otel: sorgu başına ~53 sn) gelir aşamaları bu tahmine uymaz: süre ≈ ⌈kimlik / pencere⌉ × (1 + ⌈pencere / 100⌉) × 53 sn
  (öneri ve örnek: §28.8 *Yavaş Fidelio view'ı*).
- **Eşzamanlılık:** ekrandan *Baştan* sürüm numarasını artırır; süren pencere bitince sürüm değiştiyse kendi konumunu yazmaz (yeni konum ve
  parti büyüklüğü kalır). Durum satır kilidiyle (`lockForUpdate`) okunup yazılır.
- **Başlatma koşulları:** rezervasyon imleci bitmiş (`done`) olmalı; bitmeden ya da sonradan baştan alınırsa imleç okumaz, duraklar ve kartta
  nedenini gösterir. Bu duraklama hata değildir: hata sayacı artmaz, son hata yazılmaz, istek listesinde istek *Bitti* görünür, neden kartta tek
  satırdır; koşul gelince *Sürdür*. Bittikten sonra *Yenileri al* (paralel dönem, geçiş gecesi) arşivi durdurmaz.
- Okuma önce (yazma işlemi açık değilken), yazma sonra pencere başına bir işlemle (upsert 200'lük dilimlerle). Pencere başlamadan hata
  sayacı artırılır ve başlangıç anı yazılır: süreç çöker ya da süre sınırına takılırsa pencere hata sayılmış kalır, sonraki çalıştırma
  *pencere bitmeden kesildi* notunu gösterir. Biten pencere sayacı sıfırlar. Okuma hatasında konum ilerlemez; üç hatada (kesilme dahil) imleç
  okumadan duraklar. View yoksa (ORA-00942) o aşama atlanır, kartta not. Notlar view başına bir kez çıkar ve aşamaların adını söyler
  (gelir view'ı yoksa tek not: "Aşama: rezervasyon geliri, hesap geliri, sahipsiz gelir — … yok").

**Ölçüm** (MariaDB 10.11, 100 000 hareket + 100 000 gelir satırı, uydurma veri): yazma 34 sn (yaklaşık 6 000 satır/sn; asıl sınır Fidelio'nun
okuma hızıdır), rezervasyon başına liste sorgusu 1 ms. Hareket satırı ortalama 315 bayt veri + 135 bayt dizin; gelir satırı (test verisinde
kolonların yarısı boş) 272 + 155 bayt. **1 milyon satır tahmini:** `pms_legacy_postings` yaklaşık 300 MB veri + 130 MB dizin (≈ 430 MB);
`pms_legacy_revenue` dolu kolonlarla yaklaşık 400 MB veri + 150 MB dizin (≈ 550 MB). Dizinler yalnız okuma yollarına: rezervasyon
(`posting_res_id, posting_window_id` / `reservation_id, ddate`), hesap (`posting_fa_id` / `fa_id`) ve iş günü (`posting_date` / `ddate`).

**Görüntü:** profil kartındaki *Konaklama geçmişi*nde arşivde hareketi ya da gece geliri olan Fidelio konaklamasının yanında *Folyo hareketleri*
bağlantısı durur (`profiles.fidelio-stay-folio`; satır o profilin listesinde olmalı). RS PMS'e alınmış Fidelio rezervasyonunda aynı liste
rezervasyon kartı → *Fidelio kaydı* ekranının başlığındaki *Folyo hareketleri* bağlantısıyla açılır (`reservations.fidelio-folio`; çok odalı
rezervasyonun her odasında ana `RESERVATION_ID`'ninki; arşivde satırı yoksa bağlantı yok). Fidelio kaydı ekranı düzenleme yetkisi istediği için
bağlantı Rezervasyon Navigatörü'nün alt özetinde (*Folyolar* satırı) de durur; yalnız `cashiering.billing` olana görünür. Yetki rota başınadır: profil yolunda
`profiles.view` + `cashiering.billing`, rezervasyon yolunda `reservations.view` + `cashiering.billing` (birinin görme yetkisi ötekinin yolunu
açmaz); düzenleme yetkisi gerekmez, biri eksikse 403. Misafiri anonim kayıtta 404. Sayfa
salt okunurdur: pencere, iş günü, giriş anı, departman kodu ve açıklaması, adet (ondalığı varsa görünür), tutar (otel para birimi), döviz tutarı, oda, kasiyer, not
(kart numarası maskeli); altında gece başına gelir (fiyat, oda brüt / net, yiyecek-içecek, diğer). RS PMS folyosu, kasası ve istatistiğiyle
bağı yoktur; sayfa hiçbir şey yazmaz. *Fidelio'da artık yok* işaretli satırlar en altta ayrı, soluk listede, fark edildiği anla durur.
