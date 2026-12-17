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
| Geçmiş konaklamalar, folyolar, faturalar | **Arşiv veritabanı** `rs_pms_archive` (salt okunur) | Misafir kartında "geçmiş konaklamalar" arşivden okunur |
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
Kimlik numaraları arşivde de şifreli tutulur.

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
| Profiller | Kategori 1/5/6 → şirket, 2 → acente, 3 → kaynak, 4 → bireysel; NAME1 bireyselde soyad. Birincil adres, e-posta / telefon / cep / faks / web, kimlik belgesi (şifreli, aynı numara bir kez) ve TC kimlik no. Ülke ve uyruk ISO 2 / ISO 3 / Fidelio kodundan bulunur, dil 3 harften 2 harfe. Durum 0 pasif, 3 sonlandırılmış, 4 birleştirilmiş (hedefi bağlanır) |
| Rezervasyonlar | CALCULATEDSTATUS: 0/1/7 beklenen (RESERVATIONSTATUS 0 → opsiyon), 2/3/4/8 içeride, 10 bekleme listesi, 11 teklif, 12 iptal (`--with-cancelled` ile); 5/6/9 çıkmış ve 13 no-show aktarılmaz (arşiv). Gece satırları gün gün (oda tipi, oda, fiyat kodu, kişi, tutar, elle fiyat, pansiyon); dövizli rezervasyonda fiyat kodu dövizindeki tutar. Onay no = Fidelio rezervasyon no; RS PMS serisi bunun üstünden devam eder. NOOFROOMS > 1 ise oda sayısı kadar rezervasyon, ortak booking. İçerideki misafirin odası dolu yapılır, 1. folyo penceresi açılır |
| Ek misafirler | PRO_ISV_MULTIGUEST_LIST → rezervasyon misafirleri (ana misafir tekrar eklenmez) |
| Açık bakiyeler | Yalnız içerideki misafirler; Fidelio penceresi başına (harcama CDT 1 artı, ödeme CDT 5 eksi) tek devir kaydı, vergisiz, `source = import` |

Kodlar (oda tipi, fiyat kodu, pazar, kaynak, rezervasyon tipi, kanal, VIP) RS PMS'te aynı kodla aranır; farklıysa klasöre `eslesme.json` konur:

```json
{ "rate_codes": { "RACK": "BAR" }, "market_segments": { "IN": "IND" }, "reservation_types": { "6PM": "OPT" }, "countries": { "XX": "CY" } }
```

Oda tipi, fiyat kodu, pazar, kaynak bulunamazsa rezervasyon aktarılmaz ve hata olarak yazılır; rezervasyon tipi bulunamazsa
garantili / opsiyon varsayılanı kullanılır. Rapor (`storage/app/private/imports/fidelio-….txt`, kişisel veri yok): bölüm bölüm okunan / yeni /
güncellenen / atlanan / hatalı sayıları, duruma göre rezervasyon sayısı, gece sayısı ve oda geliri toplamı, Fidelio bakiye toplamı ile aktarılan
bakiye toplamı, RS PMS'te bulunmayan kodlar (kaç kayıtta), ilk 50 hata. Her bölüm `pms_legacy_import_batches`'e, hatalar `pms_legacy_import_errors`'a yazılır.

Tekrar çalıştırmak güvenlidir: profil ve rezervasyon `legacy_id` ile güncellenir, bakiye kaydı bir kez yazılır. RS PMS'te işlem görmüş
(aktarım dışında folyo kaydı olan) rezervasyonun üzerine yazılmaz. Deneme aktarımında rapor rakamları Suite8'in gelen / içeride / bakiye
raporlarıyla karşılaştırılır (6.2 adım 5). PROISV'de olmayanlar (depozitolar, cari açık kalemler, izler, bloklar) geçiş gecesi ayrı devralınır.

## 6.5 Fiyatlar (rezervasyon gecelerinden)

Suite8'in fiyat tabloları bu kullanıcıya açık değil (yalnız PRO_* görünümleri). Fiyat yapısı rezervasyon gecelerinden çıkarılır:

```sql
SELECT RATECODE, ROOMTYPE, NOOFADULTS, CHILDREN, CURRENCY,
       TO_CHAR(DETAIL_DATE, 'YYYY-MM-DD') AS GECE,
       TO_CHAR(RATECODEAMOUNT, 'FM9999999990.00') AS TUTAR,
       COUNT(*) AS ADET,
       TO_CHAR(FOREIGNRATECODEAMOUNT, 'FM9999999990.00') AS TUTAR_DOVIZ
FROM V8LIVE.PRO_ISV_RESERVATIONINFO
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

CSV yerine doğrudan Fidelio veritabanından (Oracle, ODBC ile, yalnız okuma) aktarılır. Kurallar 6.4'tekiyle aynıdır; aynı kayıt tekrar
gelirse güncellenir, çift kayıt olmaz. RS PMS'te işlem görmüş rezervasyonun üzerine yazılmaz.

| Sıra | Ne | Kaynak (V8LIVE.…) | Dilim |
|---|---|---|---|
| 1 | Profiller (tür, ad, adres, iletişim, şifreli kimlik, birleştirme hedefi) + TC kimlik no ve uyruk | PRO_ISV_PROFILEINFO, PRO_GIYKIMBIL | Oluşturulma tarihi (`CREATIONDATE`); sonda tarihi boş olanlar |
| 2 | Rezervasyonlar + gecelik satırlar + ek misafirler | PRO_ISV_RESERVATIONINFO, PRO_ISV_MULTIGUEST_LIST | Başta içerideki misafirler (`CALCULATEDSTATUS` 2, 3, 4, 8; geliş tarihi ne olursa olsun), sonra geliş tarihi (`ARRIVALDATE`) — yalnız iş gününden sonra ayrılanlar |
| 3 | Açık bakiyeler (pencere başına tek devir kaydı) | PRO_ISV_POSTINGS | Dilim yok: geçiş gecesi tek sefer |

- **Plan:** varlık, başlangıç ve bitiş ayı seçilir; her ay iki dilim (1–15, 16–ay sonu), eskiden yeniye. Rezervasyonlar profil dilimleri bitmeden başlamaz.
  Plan yeniden kurulunca tamamlanan dilimler korunur, bekleyen ve hatalı olanlar yeniden sıralanır.
- **Rezervasyon dilimi:** dilimdeki rezervasyonların misafir / şirket / acenta profili ya da ek misafir profili RS PMS'te yoksa (profil dilimleri
  bittikten sonra açılmışsa) önce o profiller kimlikle getirilir. İleri tarihli iptaller ayara bağlı (varsayılan alınmaz); çıkmış ve no-show aktarılmaz.
  Ayrıntı sütununda ek misafir, getirilen profil, gece sayısı, atlanma nedenleri ve RS PMS'te olmayan kodlar görünür.
- **Suite8 alışkanlıkları** (otelin Node-RED gelir raporundaki sorgudan):
  - Bireysel profilde ad çoğunlukla `NAME3`'tedir, `NAME2` boştur. `NAME2` boşsa ad `NAME3`'ten alınır; doluysa `NAME3` ikinci ad olur.
  - TC kimlik no ve uyruk `PRO_GIYKIMBIL`'den gelir: profil başına en son geliş (`GELISTARIHI2`). Her profil ve rezervasyon diliminden sonra okunur.
    11 haneli TC kimlik no şifreli belge olarak eklenir. Uyruk yalnız profilde boşsa yazılır.
    View okunamazsa aktarım durmaz; dilim ayrıntısına not düşülür.
  - İptal: `RESERVATIONSTATUS = 3` ya da durum metninde (`CALCULATEDSTATUSTEXT`) CANCEL geçmesi.
  - No-show: durum metninde NOSHOW, NO SHOW ya da NO-SHOW geçmesi; no-show aktarılmaz.
  - Ücretsiz (complimentary) ve house use: `CH` boşsa `CHTEXT` metninden tanınır.
  - Bakiyede pencere `POSTING_FA_ID`'den alınır. `CDT` kolonu yoksa 900 ve üstü ödeme kodları alacak sayılır.
  - Bağlantıda Oracle oturumunun tarih biçimi sabitlenir (`YYYY-MM-DD HH24:MI:SS`), ondalık ayırıcı nokta olur.
  - **Kesim günü:** Fidelio'nun son kapanan günü, gün sonunda ertesi gün yazılan oda ücretinin (DC 100) en büyük tarihidir.
    Son 7 gün sabit `SYSDATE` sınırıyla okunur. Rezervasyonlarda bu günün ertesinden önce ayrılanlar alınmaz.
    Bu gün okunamazsa RS PMS iş günü kullanılır. Okunan gün ekranda gösterilir.
- **Çalışma:** *Otomatik aktar* açıkken zamanlayıcı (`pms:fidelio-sync`, her dakika) ayarlanan aralıkla (varsayılan 5 dakika) bir dilim aktarır;
  ekrandan *Sıradaki dilimi aktar* hemen çalıştırır. Dilim tek işlemde yazılır: hata olursa geri alınır ve tekrar denenir; aynı dilim 3 kez
  başarısız olursa otomatik çalışma durur (sonraki dilime geçilmez), ekrandan *Tekrar dene*. Satır hataları dilimi durdurmaz (sayısı tabloda,
  ayrıntısı `pms_legacy_import_errors`'ta).
- **Paralel dönem ve geçiş:** Fidelio canlıyken rezervasyonlar değişir. Geçişten önce *Hepsini yeniden aktar* tamamlanan dilimleri yeniden
  bekletir; sırayla tekrar aktarılır (var olanlar güncellenir). Geçiş gecesi, Fidelio'nun son gece kapanışından sonra: rezervasyonlar son kez,
  ardından *Açık bakiyeleri aktar* (ya da `php artisan pms:fidelio-sync --balances`). Devir kodu ekrandan (varsayılan 879); devredilmiş pencere ikinci kez yazılmaz.
- **Bağlantı:** ekranda DSN (ör. `FIDELIO`) ya da bağlantı dizesi, kullanıcı, şifre (şifreli saklanır, ekranda gösterilmez), şema, karakter kümesi.
  *Bağlantıyı dene* profil sayısını gösterir. Fidelio'da yalnız PROISV view'larını okuyabilen bir kullanıcı önerilir.

Sunucuda bir kez (root; Oracle sürümü Fidelio veritabanına göre):

```
dnf install -y unixODBC
dnf install -y oracle-instantclient-basic oracle-instantclient-odbc   # Oracle'ın yum deposundan ya da indirilen RPM'lerle
/usr/lib/oracle/*/client64/bin/odbc_update_ini.sh / /usr/lib/oracle/*/client64/lib
```

PHP'de `pdo_odbc` eklentisi açılır (CWP PHP seçicisinde *pdo_odbc*; kendi derlenen PHP'de `--with-pdo-odbc=unixODBC,/usr`). `/etc/odbc.ini`:

```
[FIDELIO]
Driver     = Oracle 19 ODBC driver
ServerName = //FIDELIO-DB:1521/FIDELIO
```

Ekranda DSN `FIDELIO` yazılır; eklenti yoksa ekran üstte uyarı gösterir.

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

