# 10. Raporlar

**İlke:** Fidelio'daki gibi tek bir rapor ekranı (Miscellaneous → Reports, `Ctrl+Shift+R`; tarayıcı bunu "yeniden yükle" olarak alırsa `Alt+Shift+R`), ama yalnız otelin kullandığı raporlar.
Fidelio'nun yüzlerce hazır raporu taşınmaz; aşağıdaki başlangıç seti yapılır, eksik görülen rapor sonra eklenir.

## 10.1 Kaynaklar

| Kaynak | Ne alındı |
|---|---|
| Suite8 Miscellaneous Manual V8.9 — 4 Reports | Ekranın yapısı: rapor bölümleri ve alt bölümler (ağaç), metinle arama, rapor bölümüne git, rapor güvenlik seviyesi, Crystal / HTML / Cube rapor türleri. Hazır raporların listesi kılavuzda yok; otelin Fidelio'sundaki rapor ekranında |
| Suite8 Rooms Management Manual V8.9 | Kat hizmetleri arama sonucu raporu, kat görevlisi (attendant) raporu: oda, oda tipi, durum, kişi sayısı; ileri tarih için de alınabilir |
| Elektraweb yardım — Raporlar, Gün Sonu | Rapor grupları: Durum (anlık), Dağılım analizi (geçmiş yılla karşılaştırma), Doluluk grafikleri, Yönetim raporları (doluluk, detaylı doluluk, özet günlük yönetim raporu); gün sonunda üretilen raporların tarihle geri alınması |
| Elektraweb yardım — Boş Oda Listesi | Süzgeçler: tarih aralığı, oda tipi, özellik, temizlik durumu, kat, manzara; "temiz ve onaylı", "kapalı odalar hariç", "bugün çıkacak dolu odalar hariç" |
| Elektraweb yardım — Kapalı Oda Listesi, HK Oda İşlemleri, Maid Yönetimi, Ön Kasa | Kapalı odalar Geçmiş / Güncel / İptal; uyuşmazlık raporu; kasa: para birimi ve kullanıcı bazında toplamlar, kasa işlemleri detayı |
| Fidelio Reports ekranı (fiyat raporları, 26.11.2026) | C4330, P4473, P4333, P4324, P4329, P4341, P4039, P4326, P4375 → aşağıda "Fiyat" |
| Athena | Bekleniyor (rapor sayfası bağlantısı ya da ekran görüntüsü) |

## 10.0 Durum (27.11.2026)

Rapor ekranı yapıldı: solda yetkiye göre rapor ağacı ve arama (yaz + Enter), sağda süzgeçler, `F10` göster, `Alt+P` yazdır (A4; geniş raporlar
yatay), `Alt+X` Excel için CSV (UTF-8, `;` ayraçlı, virgüllü ondalık). Yetkiler grup başına: `reports.front_office` (fiyat raporları dahil),
`reports.housekeeping`, `reports.occupancy`, `reports.finance`. Aşağıdaki setten yapılanlar:

| Yapıldı | Rapor |
|---|---|
| FO1–FO5 | Arrivals (odası atanmamış süzgeci), Departures (bakiye), In House (bugünkü fiyat, bakiye), No Show / Cancellations, uyruğa göre |
| HK1–HK3 | Free Rooms (tarih aralığında gecesi ve arızası olmayan, yalnız temiz süzgeci, özellikler), Room Status by Floor (bugün çıkacak / gelecek), OOO / OOS |
| OC1, OC3 | Occupancy Forecast (gün gün oda, arızalı, satılan, opsiyon, boş, doluluk, giriş, çıkış, kişi, gelir, ortalama fiyat), Manager Report (gün / ay / yıl başından, geçen yılla) |
| FI1, FI2, FI4–FI7 | Departman kodu toplamları (adet, net, vergi, brüt), günlük gelir (oda / yiyecek / içecek / diğer), kayıt dökümü, kasa raporu (kullanıcı × ödeme kodu × döviz), açık bakiyeler, vergi raporu |
| RT1, RT4 | Fiyat koduna göre rezervasyonlar (oda gecesi, gelir, ortalama), fiyat farkı (elle girilen gece fiyatları) |

**Gece kapanışı arşivi:** kapanışta yönetim raporu, departman kodu toplamları, günlük gelir, kayıt dökümü, kasa raporu, içerideki misafirler,
açık bakiyeler, vergi raporu, no-show listesi, Room & Rate Check ve kalan geliş / çıkış (kontroller geçtiği anki hali) kapanan günün haliyle saklanır (`pms_night_audit_runs.report_pack`). Rapor ekranında solda "Gece kapanışı arşivi"
kutusuna iş günü yazılınca (son 14 gün listeden seçilir) o günün raporları açılır, yazdırılır, CSV alınır; sonradan yapılan düzeltmeler bunları değiştirmez.
A5 ile pakete ayrıca çıkışlar, iptaller / no-show'lar, ertesi günün gelişleri (Suite8 kapanış paketindeki gibi; arşivde "Rapor tarihi" ertesi gün
olarak görünür), oda durumu (kata göre), uyumsuz odalar ve kredi limiti aşımı (A4) girer. Kalan geliş / çıkış, oda durumu ve uyumsuz odalar kontroller geçtiği anda
(no-show, oda ücreti ve gün ilerletme adımlarından önce) alınıp sabitlenir; ötekiler kapanış bitince kapanan günün tarihiyle üretilir.

Ek olarak yapıldı (28.11.2026): OC2 Geçmiş ve tahmin (geçmiş günler folyo kayıtlarından, gelecek rezervasyondan; doluluk, ADR, RevPAR), FI3 Oda bazında
gelir, RT2 Bireysel / grup tahmini, RT3 Acente / şirket / grup özeti, RT6 Rezervasyon fiyat değişiklikleri (değişiklik kaydından), RT7 İçeridekilerin fiyat dağılımı,
RT8 İndirim raporu, RT9 Oda tipine göre bloklar. HK4 için Rooms Management → Room History ekranı kullanılır. Toplam 26 rapor. Gelir rakamları folyo kayıtlarından nettir (vergisiz); satılan oda gece satırlarından (iptal ve günübirlik hariç).

## 10.2 Başlangıç rapor seti

Her rapor: ekranda görme, yazdırma / PDF, Excel (CSV). Tarih girişi Fidelio gibi (t, +1, 25.11).

### Ön Büro (Front Office)
| # | Rapor | İçerik | Süzgeç |
|---|---|---|---|
| FO1 | Arrivals | Gelecek misafirler: oda, ad, gece, oda tipi, kişi, fiyat kodu ve tutar, acenta/şirket, not | Tarih, oda tipi, acenta, odası atanmamış |
| FO2 | Departures | Çıkacak misafirler ve folyo bakiyesi | Tarih |
| FO3 | In House Guests | İçerideki misafirler oda sırasıyla: ad, uyruk, kişi, giriş-çıkış, fiyat, bakiye. Geçmiş tarih girilirse o gecenin kaydından (çıkmış misafir dahil; oda, kişi, fiyat gecenin) — HATA-71. İş gününden sonraki tarih girilirse **beklenen** liste (HATA-157): o gece konaklaması beklenen rezervasyonlar gece satırlarından (iptal / no-show yok, günübirlik yok, opsiyon "· Opsiyon" işaretiyle — doluluk tahminiyle aynı kural); başlıkta ve parametre satırında "Beklenen" | Tarih, blok, kat, uyruk |
| FO4 | No Show / Cancellations | Günün no-show ve iptalleri, sebep, kullanıcı | Tarih aralığı |
| FO6 | No Show Report | Gelişi seçili günde olup no-show olanlar: rez. no, ad, geliş-çıkış, gece, oda tipi, kişi, fiyat kodu, rezervasyon tipi (garanti), acenta / şirket, gece kapanışının yazdığı no-show cezası (çevrilmemiş), folyo bakiyesi (depozito eksi, ceza artı), oda geliri. Gece kapanışı paketinde saklanır (A1) | Tarih |
| FO7 | Pending Arrivals / Departures | Kalan geliş / çıkış: o gün gelmesi beklenip gelmemiş (kesin / opsiyon) ve çıkması gerekip hâlâ içeride olan rezervasyonlar; tür, oda, ad, tarihler, oda tipi, kişi, fiyat kodu, acenta / şirket, durum, bakiye. Gece kapanışında kontroller geçtiği anki haliyle (no-show adımından önce) pakete girer, sonra değişmez (A2). İş gününden sonraki tarih (HATA-157): yalnız o günün beklenen gelişleri ve o gün çıkması beklenenler (içeride ya da henüz gelmemiş); bugünün geciken çıkışları oraya yazılmaz; başlıkta "Beklenen" | Tarih |
| FO8 | Room & Rate Check | O gece konaklayan (içeride / çıkmış) rezervasyonların gece satırlarından dikkat isteyenler: fiyat 0 (ücretsiz / HU değilken), fiyat kodu yok, elle fiyat, ücretsiz (comp), otel kullanımı (HU). Ücretsiz / HU SORU-5 bayraklarıyla (gece işareti ya da fiyat kodunun Complimentary tipi). Sorunsuz geceler listelenmez. Gece kapanışı paketinde (A3) | Tarih, oda tipi |
| FO9 | Oluşturma tarihine göre rezervasyonlar (numarasız; kaynak yok) | Günün aldığı rezervasyonlar (`reservations_created`): kaydın oluşturulma zamanı aralıkta (takvim günü; sonradan iptal edilen de durumuyla) — oluşturma saati, onay no, misafir, geliş, çıkış, gece, oda tipi, fiyat kodu, durum, acenta / şirket, kaydeden, oda tutarı (otel para birimi; iptal geceler hariç). İptal / no-show kaydın tutarı gelire ve gece toplamına girmez, ayrı "İptal / no-show tutarı (gelire girmez)" sütununda ve toplamında yazar. Toplam: rezervasyon, gece, gelir, iptal / no-show tutarı. Varsayılan tek gün (iş günü) | Tarih aralığı |
| FO10 | Bekleme listesi (numarasız) | Reservation → Waitlist ekranının raporu (`waitlist`): aynı sıra (geliş, öncelik 1–9, öncelik boş en sonda, kayıt sırası) ve aynı boş oda (kalıştaki en az boş oda, müsaitlik tablosundan) — geliş, çıkış, gece, misafir, onay no, acenta / şirket, oda tipi, kişi, fiyat kodu, öncelik, neden (bekleme listesi neden kodu), boş | Geliş tarihi aralığı, oda tipi |
| FO5 | Guest list by nationality | Uyruğa göre içerideki misafir ve kişi sayısı | Tarih |

### Odalar ve Kat Hizmetleri (Rooms / Housekeeping)
| # | Rapor | İçerik | Süzgeç |
|---|---|---|---|
| HK1 | Free Rooms | Tarih aralığında boş odalar: oda, tip, kat, özellikler, temizlik durumu | Tarih aralığı, oda tipi, kat, özellik, yalnız temiz, OOO hariç |
| HK2 | Room Status by Floor | Kat kat bütün odalar: tip, FO/HK durumu, işaret, misafir, bugün giriş/çıkış, kişi — kat görevlisi listesi | Blok, kat, durum, tarih (ileri tarih de) |
| HK3 | Out of Order / Out of Service | Kapalı odalar: dönem, sebep, açıklama, giren kullanıcı | Güncel / geçmiş |
| HK4 | Room Status History | Odanın durum değişiklikleri (kim, ne zaman) | Oda, tarih aralığı |
| HK5 | Discrepant Rooms | İş gününün skip / sleep / kişi sayısı uyuşmazlıkları: oda, tip, kat, ön büro ve kat durumu, kişi sayıları, misafir, giren, kontrol notu (EKSIK-20; ekran `/room-discrepancies`) | İş günü |
| HK6 | Kat hizmetleri arama sonucu (Suite8 4415 HSK Rooms per Search) | Kat Hizmetleri ekranında **Yazdır** (`Alt+P`, `/housekeeping/print`): ekrandaki arama (durum süzgeci, blok, kat) aynı satırlarla: oda, tip, kat, ön büro ve kat durumu, işaret (MUR / DND, kat işareti), OOO / OOS dönemi, misafir, kişi, bugün (çıkacak, gelecek, kuyrukta). Parametre satırında süzgeç; rapor ağacında değildir (Suite8'de de ekranın yazdır düğmesi) | Ekrandaki süzgeç |

### Doluluk (Occupancy)
| # | Rapor | İçerik | Süzgeç |
|---|---|---|---|
| OC1 | Occupancy Forecast | Gün gün: toplam oda, dolu, OOO, boş, doluluk %, giriş, çıkış, kişi; oda tipine göre kırılım | Tarih aralığı (ileri) |
| OC2 | History & Forecast | Geçmiş günler kapanış istatistiğinden (doluluk, ADR, RevPAR, oda geliri), gelecek günler rezervasyondan | Tarih aralığı |
| OC3 | Manager Report | Gün / ay başından / yıl başından: doluluk, satılan oda (bunun ücretsiz / otel kullanımı), ADR, RevPAR, oda ve toplam gelir; geçen yılla karşılaştırma. SORU-5: "ADR" = oda geliri / ücretli oda (ücretsiz ve otel kullanımı — gece işareti ya da fiyat kodunun Complimentary tipi — hariç); "ADR ücretsiz / HU dahil" ayrı satır; doluluk bu odaları dolu sayar. Günübirlik (day use, Low e): "Günübirlik oda" ve "bunun günübirlik oda geliri" ayrı satır; günübirlik oda satılan odaya ve doluluğa girmez, geliri oda gelirinde ve RevPAR'da kalır ama **ADR'ye girmez** (iki ADR satırında da pay günübirlik geliri düşülmüş oda geliri, payda geceleme odası — Suite8 gibi). Günübirlik geliri: oda grubu kodlarından günübirlik rezervasyon folyosuna yazılanlar | Tarih |

### Finans (Cashiering)
| # | Rapor | İçerik | Süzgeç |
|---|---|---|---|
| FI1 | Department Code Totals (C4700) | Departman kodu bazında adet, net, vergi, brüt, grup ara toplamları | Tarih aralığı, kod grubu |
| FI15 | P4556 Department code totals by not yet printed invoices (daily) with tax group | `department_totals_tax`: günün gelir kayıtları departman koduna göre, kodun **vergi grubunda** (Ayarlar → Departman kodlarındaki vergiler; birden çok vergili kod "KDV 10 + Konaklama vergisi" grubunda, vergisiz kod "Vergi grubu yok" en sonda) gruplu: kod, açıklama, adet, miktar, net, vergi, brüt; grup başına ara toplam, genel toplam gelir toplamı. Seçim "Faturası basılmamış" (varsayılan): henüz faturaya girmemiş kayıtlar (`invoice_id` boş; iptal edilen faturanın kayıtları yeniden açıktır); "Tüm kayıtlar": bütün gelir kayıtları | Tarih, seçim |
| FI16 | Vadesi gelen depozitolar (numarasız) | `deposits_due`: vadesi seçilen günde ya da önce olan, tam ödenmemiş bekleyen depozito istekleri (açık rezervasyonlar: kesin, opsiyon, bekleme, içeride) — para birimi, vade, gecikme günü, onay no, misafir, acenta / şirket, geliş, durum, istenen, ödenen, kalan. Para birimine göre gruplu, ara toplam; genel toplam tek para biriminde, karışıkta para birimi başına not. Navigator "Depozito" hızlı süzgecinin tutarlı, basılabilir hali | Tarih |
| FI2 | Daily Revenue | Gün gün gelir (oda, yiyecek, içecek, diğer), toplam | Tarih aralığı |
| FI3 | Revenue by Room | Oda bazında: her oda için gün gün oda geliri ve ekstra harcamalar | Tarih aralığı, oda tipi, kat |
| FI4 | Posting Journal | Günün bütün kayıtları: saat, oda/hesap, kod, tutar, kaynak (dil dosyasından: Gece kapanışı, İptal cezası, Ön fatura, Giriş … — `pms.reports.posting_sources`; tanımsız kaynak ham yazılır), kullanıcı, düzeltmeler | Tarih, kullanıcı, kod |
| FI5 | Cashier Report | Ödemeler: ödeme şekli ve para birimi bazında toplam, kullanıcı bazında kasa | Tarih, kullanıcı |
| FI6 | Guest Ledger / Open Balances | İçerideki misafirlerin ve hesapların (FA) bakiyeleri | Tarih |
| FI7 | Tax Report | KDV oranına göre matrah ve vergi | Tarih aralığı |
| FI9 | Trial Balance (defter dengesi) | Suite8 Trial Balance: seçilen gün için misafir defteri (açılış, gelir, paid-out, diğer, depozito aktarımı, ödemeler, cari hesaba aktarım, kapanış), depozito defteri (açılış, alınan, girişte aktarılan, kapanış), cari (A/R) defteri (açılış, faturalar / borçlar, tahsilatlar, kapanış). Açılış o güne kadarki bütün kayıtların toplamı. İş günü seçilirse misafir + depozito kapanışı folyo bakiyeleri toplamıyla karşılaştırılır (fark 0 olmalı). Gece kapanışı her defterin gün bakiyesini (açılış, borç, alacak, kapanış) `pms_ledger_balances`'e yazar; kayıtlı günde açılış / kapanış oradan alınır, hareketler kayıtlardan — tutmazsa "gece kapanışı bakiyesiyle fark" satırı çıkar. Geçmiş günler: `php artisan pms:ledger-backfill [--from= --to= --property= --overwrite]`; geçişte bir kez migration (2026_12_21_190000) `--overwrite` ile çalıştırır, ilerleme log'a yazılır. Gece kapanışı paketinde | Tarih |
| FI10 | Düzeltmeler (Adjustment Report) | Suite8 Adjustment Report: aralıktaki kısmi düzeltmeler (Adjust) ve ters kayıtlar — tarih, oda / hesap, folyo, kod, açıklama, tür, düzeltilen kaydın tutarı, düzeltme tutarı, neden kodu, not, kullanıcı. Aktarımla taşınan düzeltme kopyası sayılmaz. Gece kapanışı paketinde | Tarih aralığı, kullanıcı |
| FI11 | Depozito defteri (Deposit Ledger) | Suite8 Deposit Ledger: gün sonunda depozito defterinde bakiyesi olan ya da o gün hareketi olan rezervasyonlar / hesaplar — onay no, misafir, oda, geliş, durum, folyo, alınan, girişte aktarılan, günün hareketi, bakiye. Toplam bakiye Trial Balance depozito kapanışının eksisiyle aynı (defter alacak tutar). Gece kapanışı paketinde | Tarih |
| FI12 | Fatura listesi (Invoice Journal) | Suite8 Invoice Journal: aralıkta kesilen faturalar ve iade faturaları (proforma hariç) — tarih, numara (iade faturasında ← asıl fatura no), tür, durum (kesildi / iptal), oda / hesap, folyo, faturalanan, net, vergi, toplam, para birimi, kesen. Gece kapanışı paketinde | Tarih aralığı, kullanıcı |
| FI8 | Credit Limit Report | Kredi limitini aşan açık hesaplar, en çok aşan önce: oda, ad, rez. no, folyo, limitin kaynağı (folyo / rezervasyon / Genel Ayarlar varsayılanı), limit, bakiye, aşım. Limit ve bakiye kapsamı `CreditLimitService`'ten (kasadaki uyarı ve aşım listesiyle aynı). Gece kapanışı paketinde, oda ücretleri yazıldıktan sonraki haliyle (A4) | — |
| FI13 | A/R Aging 30 (4610 alfabetik, 4609 hesap türüne göre) | Cari hesap başına açık bakiye: vadesi gelmemiş, 1–30, 31–60, 61–90, 90+, dağıtılmamış tahsilat, toplam, kredi limiti. Geçmiş tarih seçilirse o günkü hal. 4609 hesap türüne göre gruplu (tür başına ara toplam; türsüz hesaplar sonda). 4610 gece kapanışı paketinde | Tarih |
| FI14 | Basit komisyon (Suite8 4589 Simple Commission) | Acentaya göre gruplu: onay no, misafir, giriş, çıkış, gece, oda, komisyon %, komisyon esası, komisyon, durum; acenta başına esas, komisyon ve oda gecesi ara toplamı, en altta genel toplam. Kaynak acenta komisyonları (Komisyonlar ekranı, çıkışta hesaplanan; elle değiştirilen tutar yazılır), iptal edilen satır hariç. Suite8'de rapor şirket / kaynak için de alınır; bizde komisyon yalnız acentada. Suite8 istatistik dosyasından (SHIS) çalışır, bizde komisyon satırından | Çıkış tarihi aralığı |

### Fiyat (Rates) — Fidelio'da kullanılan raporlardan (26.11.2026)
| # | Fidelio raporu | RS PMS karşılığı | Veri |
|---|---|---|---|
| RT1 | C4330 Reservations by rate code (daily), alphabetic | Fiyat koduna göre rezervasyonlar (gün gün) | Gece fiyat satırları (`pms_reservation_nights`) |
| RT2 | P4473 / C4473 Forecast occupancy and price (date period), Individual/Group | Doluluk ve ortalama fiyat tahmini, bireysel / grup ayrımı | Gece satırları + bloklar |
| RT3 | P4333 Reservations summary info for A/C/G by Arrival / by Departure date period | Acenta / şirket / grup bazında giriş ya da çıkış tarihine göre özet. Seçim: Geliş tarihi (varsayılan) / Çıkış tarihi | Rezervasyon + profil bağlantıları |
| RT4 | P4324 Rate Discrepancy (In House today / date period / creation date) | Fiyat farkı: gece fiyatı fiyat kodundaki fiyattan farklı olanlar. Seçim: Konaklama tarihi aralığı (varsayılan), İçeridekiler (bugün: içerideki rezervasyonların iş günü gecesi), Oluşturma tarihi (rezervasyonu aralıkta oluşturulanların bütün elle fiyatlı geceleri) | Elle fiyat (`is_rate_overridden`, `manual_amount`) ile hesaplanan fiyat karşılaştırması |
| RT5 | P4329 Rate Discrepancy Detailed (In house / Arrival / Departure) | Fiyat farkı ayrıntılı (`rate_discrepancy_detailed`): aralıktaki elle fiyatlı geceler rezervasyona göre gruplu (oda · misafir · onay no); gece gece fiyat kodunun o geceki fiyatı (fiyat tablosundan, fiyat oda tipi ve kişi / çocuk kategorisiyle), yazılan fiyat, fark, para birimi, elle fiyatın kaynağı (kart, gece fiyatı, Multiboard, sabit fiyat uzatması, eski PMS) ve neden; rezervasyon başına ara toplam. Kod o gece fiyat vermiyorsa kod fiyatı ve fark boş. Genel toplam: tek para biriminde kod fiyatı, fiyat ve fark toplamı (ve para birimi); karışık para biriminde toplam boş, para birimi başına toplamlar raporun altında not; iki para birimli rezervasyonun ara toplamı da boş (farklı para birimleri toplanmaz). Kod fiyatı, fiyat ve fark toplamları (genel ve ara) aynı gecelerden,
  yalnız kod fiyatı olan gecelerden gelir; böylece Fiyat − Kod fiyatı = Fark. Dışarıda kalan varsa altta "Kod fiyatı olmayan n gece toplama girmedi". **Seçim** (Suite8 In house / Arrival / Departure): Konaklama tarihi aralığı (varsayılan; gecesi aralıkta), İçeridekiler (şu an içerideki rezervasyonların bütün elle fiyatlı geceleri; tarih kullanılmaz), Geliş tarihi / Çıkış tarihi (gelişi / çıkışı aralıktaki rezervasyonların bütün elle fiyatlı geceleri) | Gece satırları + `RateCalculator` |
| RT6 | P4341 Reservation Rate Changes | Rezervasyonda fiyat değişiklikleri (kim, ne zaman, eski / yeni) | Fiyat değişikliği kaydı gerekiyor (`pms_reservation_rate_changes` — eklenecek) |
| RT7 | P4039 Guest in House (date period) Rate Distribution | İçerideki misafirlerin fiyat kodu / fiyat dağılımı. Tarih aralığı (varsayılan tek gün: iş günü, gece kapanışı paketiyle aynı): iş gününden önceki geceler o gece konaklayanlar (içeride / çıkmış), iş günü şu an içeridekiler, sonraki geceler beklenenler (kesin, içeride, opsiyon; günübirlik hariç, alt başlıkta "beklenen" notu); birden çok gecede oda sütunu oda gecesidir | Gece satırları |
| RT8 | P4326 Discount Report for A/C/S (date period) | Acenta / şirket / kaynak bazında indirimler | İndirim kayıtları |
| RT9 | P4375 Blocks by Room Type and Rate Room Type | Blokların oda tipi ve fiyat oda tipi kırılımı: blok, ad, durum, cut-off tarihi, oda tipi, aralıktaki ayrılan / alınan (pick-up) / bırakılan / kalan oda gecesi. Blok pick-up raporu budur (ayrıca yapılmadı) | Bloklar (blok ekranı gelince) |

| RT10 | Statistics by Market / Source | Pazar segmenti ve kaynak koduna göre: rezervasyon, oda gecesi, pay %, kişi, gelir (gece fiyatı, rezervasyon dövizinde), ortalama fiyat. Kapsam RT1 ile aynı | Gece satırları + rezervasyonun segmenti / kaynağı |

Not: Fidelio'daki "A/C/G" acenta / şirket / grup, "A/C/S" acenta / şirket / kaynak demektir.

## 10.3 Ekran

- Sol: rapor ağacı (Front Office, Rooms / Housekeeping, Occupancy, Cashiering); üstte metinle arama.
- Sağ: seçili raporun süzgeçleri, `F10` göster, yazdır / PDF, Excel.
- Yetki: her rapor grubu için ayrı yetki (ör. finans raporları yalnız muhasebe ve yönetim).
- SORU-34, Varsayılan (Suite8): kat hizmetleri kullanıcıları (HKS amir, HKT kat amiri tablet, HKA oda görevlisi) yalnız **Odalar / Kat
  Hizmetleri** rapor grubunu görür (boş odalar, oda durumu, OOO / OOS, uyuşmazlıklar); geliş / ayrılış listeleri ön büro grubunda, finans
  raporları kapalı. Yetkisi olmayan bir raporun adresi açılırsa 403.
- Gece kapanışında üretilen günün raporları (`report_pack`) tarihle geri açılır; sonradan değişmez.
- **Rapor numarası (§10.6):** Suite8'de numara rapor adının başındadır ("730900 Confirmation …", dosya `FCR_PMS_<no>_<ad>`; Suite8 How To
  Manual 8.9, Appendix C). Ağaçta, başlıkta, zamanlanmış görevlerde ve e-posta konusunda numara önde ("P4001 İçerideki misafirler");
  aramaya numara yazılabilir ("4001"). Arama iki dilde (Türkçe ekranda "in house" da bulur), Türkçe ek farkı toleranslı. Ekrandan yazdırılan
  numaralı rapor (4415) ağaçta kendi grubunda "→ ekrandan yazdırılır" satırıyla görünür ve ekrana götürür (yazdırma yetkisi varsa). CSV adı `rapor-<no>-<anahtar>-<tarih>-<saat>.csv` (Suite8: rapor adı + tarih + saat).
- **Basılı düzen:** üstte logo ve otel adı (Suite8 `SP_HOTELNAME`), sağda numara · rapor adı ve tarih / aralık; altında **parametre satırı**
  (raporun süzgeçleri: tarih, oda tipi, kullanıcı, işaretler; "Tümü" de yazılır); altta otel, basım zamanı ve yazdıran (`SP_PRINTUSER`),
  sağ alt köşede **Sayfa n / m** (CSS `@page` kenar kutusu; Chrome'da denendi). Suite8 kılavuzları sütun düzenini anlatmaz
  (Crystal / RTF şablonunun içindedir); rapor başına düzen otelin örnek çıktısından alınır.
- **Gruplu düzen** (Suite8 komisyon raporundaki gibi grup başlığı, ayrıntı satırları, grup toplamı, Miscellaneous Manual s.105; zebra satırlar
  Software Description s.83): grup kolonu ayrıntıdan çıkar, grubun başına "Kolon: değer" satırı, altına **Ara toplam** (grupta hiç değeri olmayan kolon boş kalır, 0 yazılmaz), en altta genel toplam.
  Gruplu raporlar: departman kodu toplamları (türe göre: gelir, ödeme, paid-out, depozito …; genel toplam yine gelir toplamı), kasa raporu
  (kasiyere göre; döviz tutarı karışık para biriminde olduğundan ara toplama girmez, ana para birimi tutarı girer), fiyat koduna göre
  (para birimine göre; gelir yalnız para birimi içinde toplanır), cari yaşlandırma türe göre (4609), basit komisyon (acentaya göre, 4589).
  Gelişler ve içeridekiler oda sırasıyla düz kalır (resepsiyonun okuma sırası; Suite8 P4001 / P4002 şablonu elimizde yok).
  CSV düzdür (Suite8 "yalnız veri" Excel çıktısı gibi): grup kolonu yerinde, ara toplam satırı yok.
- **Grup kaydın kimliğine göredir, ada göre değil (HATA-156):** satırda gizli grup anahtarı (acenta / profil no, kullanıcı, hesap türü,
  rezervasyon, departman türü) vardır; aynı adlı iki acenta iki ayrı grup olur, başlıklarına "· Profil 123" eklenir. Profil üzerinden toplayan
  düz raporlarda da (P4333 acenta / şirket özeti, P4326 indirimler) satır profil başınadır, adı tekrar eden profilin yanında profil no yazılır.
  Gizli anahtar CSV'ye girmez; anahtarı olmayan eski gece kapanışı paketleri görünen ada göre gruplanır (bozulmaz). Segment / kaynak ve
  fiyat kodu raporları koda göre toplar (kod tesiste tekil); kasa raporu kullanıcı kimliğine göre.

## 10.6 Rapor numaraları (Fidelio)

Kural: numara yalnız otelin Fidelio ekranından (zamanlanmış görevler §10.x, fiyat raporları §10.1) ya da Suite8 resmî kılavuzundan alınır;
uydurulmaz, bilinmeyenin numarası yoktur (`ReportCatalog::FIDELIO`). Otelin numaralarındaki C / P harfinin anlamı kılavuzlarda yok.

| Rapor | Anahtar | Fidelio no | Kaynak |
|---|---|---|---|
| Gelecek misafirler (FO1) | arrivals | P4002 | Otel, zamanlanmış görevler |
| İçerideki misafirler (FO3) | in_house | P4001 | Otel, zamanlanmış görevler |
| No-show / iptaller (FO4) | cancellations | C4506 | Otel, zamanlanmış görevler |
| Uyruğa göre (FO5) | nationality | P4707 | Otel, zamanlanmış görevler |
| Boş odalar (HK1) | free_rooms | C4401 | Otel, zamanlanmış görevler |
| Yönetici raporu (OC3) | manager | C8900 / P4706 | Otel, zamanlanmış görevler (iki sürümün farkı bilinmiyor) |
| Departman kodu toplamları (FI1) | department_totals | C4700 | Otel, zamanlanmış görevler |
| Günlük gelir (FI2) | daily_revenue | P4520 | Otel, zamanlanmış görevler |
| Kasa raporu (FI5) | cashier | C4504 | Otel, zamanlanmış görevler |
| RT1–RT9 | by_rate_code, forecast_segment, acg_summary, rate_discrepancy, rate_discrepancy_detailed, rate_changes, rate_distribution, discounts, blocks_by_type | C4330, P4473 / C4473, P4333, P4324, P4329, P4341, P4039, P4326, P4375 | Otel, fiyat raporları (26.11.2026) |
| Cari yaşlandırma 30, alfabetik | ar_aging | 4610 | Suite8 Cashier Manual s.289 (`FCR_PMS_4610_AR_AGING_REPORT_30_ALPHA`): 30 günlük dönemler, hesaplar alfabetik |
| Cari yaşlandırma 30, hesap türüne göre | ar_aging_by_type | 4609 | Suite8 Cashier Manual s.289 (`FCR_PMS_4609_AR_AGING_REPORT_30_BY_TYPE`): aynı dönemler, türe göre gruplu, tür başına toplam |
| Basit komisyon (FI14) | commission | 4589 | Suite8 Miscellaneous Manual s.103–105 (`FCR_PMS_4589_SIMPLE_COMMISS`): acenta / kaynak / şirket adı, rezervasyonlar, acenta başına toplam |
| Kat hizmetleri arama sonucu (HK6) | housekeeping_search | 4415 | Suite8 Rooms Management Manual s.39, Setup Manual s.416 (`FCR_PMS_4415_HSK_ROOMS_PER_SEARCH`): Housekeeping ekranındaki aramanın yazdırılması |
| P4556 faturası basılmamış departman toplamları, vergi grubuyla (FI15) | department_totals_tax | P4556 | Otel, docs/fidelio/eslesme.md (25.11.2026) |

Bağlanmayanlar: C4514 "cari bakiyeler" (yaşlandırma mı bakiye listesi mi belli değil).

Kaynağı olmayan raporlar numarasızdır (numara uydurulmaz): oluşturma tarihine göre rezervasyonlar (FO9), bekleme listesi (FO10), vadesi
gelen depozitolar (FI16).

**Seçim kipi:** bazı raporlarda süzgeç satırında "Seçim" listesi vardır (RT3 P4333, RT4 P4324, RT5 P4329, FI15 P4556). İlk kip
varsayılandır; gece kapanışı paketi ve zamanlanmış görevler varsayılan kiple çalışır, eski çıktı değişmez. Seçilen kip basılı raporun
parametre satırında yazar, favori raporda saklanır; bilinmeyen değer varsayılana düşer.

Suite8 kılavuzunda numarasıyla geçen standart raporlar (kullanıcı kararı: içeriği uyan aynı numarayla eklenir):
- **4609 / 4610** A/R Aging 30 by type / alpha → bağlandı (yukarıda). Suite8'deki "eski hesaplar dahil" ve "bakiyesi 0 hesaplar dahil"
  parametreleri bizde sabit: silinmiş ve bakiyesi 0 hesap listelenmez. A/R Aging 15 (15 günlük dönem) yok.
- **4501** Trial Balance Sep VAT → **bağlanmadı.** Kılavuza göre (How To Manual s.193) İsrail'e özel denge raporu: KDV'yi yalnız kapanış
  günü faturası basılmış kayıtlar için ayrı hesaplar, özel Oracle görünümleri ve gece kapanışı yordamı ister. Bizim defter dengesi (FI9)
  standart Trial Balance'tır (misafir / depozito / cari defterleri); içerik uymaz, standart raporun numarası kılavuzda yok.
- **4420** HSK Rooms per Attendant → otelde kat görevlisi (attendant) ataması kullanılmıyor; eklenmedi.

## 10.4 Otelden beklenen

- Fidelio'da en çok kullanılan raporların adı ve Binary Name'i (Reports ekranından) — başlangıç setinde olmayan rapor varsa eklenir.
- Athena rapor sayfası (bağlantı ya da ekran görüntüsü).

## 10.x Zamanlanmış görevler (Fidelio Scheduled tasks)

Ayarlar → **Zamanlanmış görevler** (yetki `setup.options`): rapor, rapor tarihi (iş günü, bugün, yarın, dün, ay başı, son kapanan gün), dönem
raporlarında gün sayısı, biçim (Excel için CSV, yazdırma sayfası HTML ya da ikisi), gönderim (e-posta: alıcılar, konu, metin; ya da sunucuda dosya:
`storage/app/private/scheduled/YYYY-MM-DD/`), ritim (her gün saat, haftanın günleri, ayın günü ya da **gece kapanışından sonra** — kapanış biter
bitmez kapanan günle). Liste: son / sonraki çalışma, durum; **Şimdi çalıştır**, **Kopyala**, çalışma kayıtları ve üretilen dosyaları indirme.
Zamanlayıcı her dakika `pms:scheduled-tasks` çalıştırır (sunucuda `schedule:run` cron satırı yeterli). E-posta sunucudaki SMTP ayarıyla (.env) gider.

Varsayılan görevler Fidelio listesinden: C4401 boş odalar 08:00 / 12:00 / 16:00 / 23:59 ve P4001 içerideki misafirler 08:00 (e-posta, kapalı —
SMTP ayarı yapılınca açılır); kapanıştan sonra dosya: C4504 ödeme / kasiyer, C4506 iptaller, C4514 cari bakiyeler, C4700 departman toplamları,
C8900 / P4706 yönetici raporu, P4001 içeridekiler, P4002 gelişler, P4520 günlük gelir, P4707 uyruk.


## 10.5 Bütçe (Suite8 Budget)

Diğer → **Bütçe** (`/statistics/budget`, yetki `statistics.budget`: SUP, IT1, FOM, GMH, ACC). Veri `pms_budgets`'ta günlük satırlar
(`dimension = total`); yeni tablo gerekmedi.

- **Girilen göstergeler:** satılan oda, oda geliri, yiyecek-içecek geliri, diğer gelir (net, ana para birimi). Doluluk, ADR, RevPAR ve
  toplam gelir bunlardan hesaplanır. Gelir kırılımı Manager raporundaki departman grubu ayrımıyla aynı: oda (`revenue_bucket = room`),
  yiyecek-içecek (food, beverage, breakfast, lunch, dinner, minibar), diğer (geri kalan gelir kodları).
- **Yıl görünümü:** 12 ay için bütçe / gerçekleşen / geçen yıl (satılan oda ve toplam gelirde), doluluk, ADR, gelir kırılımı ve toplam
  gelir fark %. Ay adına tıklayınca ay görünümü açılır.
- **Ay görünümü:** ay toplamı girilip **Günlere dağıt** ile günlere bölünür; günler tabloda tek tek değiştirilir (F10 kaydet). Her günün
  yanında gerçekleşen. Boş alan o değeri siler. Her değişiklik değişiklik kaydına (`budget`) yazılır.
- **Varsayılan (Suite8):** aylık bütçe günlere **eşit** dağıtılır; oda sayısında kalan ilk günlere birer birer, tutarda kuruş farkı son güne.
  Gün gün farklı bütçe isteyen otel günleri ay görünümünde düzeltir.
- **Varsayılan (Suite8):** doluluk ve RevPAR bütçesi **fiziksel oda sayısına** (etkin, sözde olmayan oda × gün) göre hesaplanır; arızalı
  (OOO) oda düşülmez. Gerçekleşen doluluk Manager raporundaki gibi OOO düşülerek hesaplanır.
- Bir günün satılan oda bütçesi 0 ile oda sayısı arasında tam sayı, tutarlar 0 ya da üstü olmalı.
- **Manager raporu:** bütçe girilmiş yılda **Gün / Ay / Yıl bütçe** kolonları gerçekleşenin yanına gelir (oda, doluluk, ADR, RevPAR, gelirler;
  kişi ve ücretsiz oda gibi bütçesi olmayan satırlar boş). O yıl hiç bütçe yoksa rapor eski kolonlarıyla kalır. Gece kapanışı arşivindeki
  Manager raporu bütçe kolonlarıyla saklanır.
- **Bütçe / Gerçekleşen raporu** (Doluluk grubu, `budget_actual`, yetki `reports.occupancy`): seçilen aralık için gerçekleşen, bütçe,
  fark, fark %, geçen yıl ve geçen yıla göre %. Varsayılan aralık ay başından iş gününe. Gerçekleşen Manager raporuyla aynı hesaptır
  (`ReportBuilder::periodStats`): bütçe ekranı, Manager raporu ve bu rapor aynı rakamı gösterir.

## 10.6 Manuel istatistikler (Suite8 Manual Statistics)

Diğer → **Manuel İstatistikler** (`/statistics/manual`, yetki `statistics.manual`: SUP, IT1, FOM, FOS, AUD, GMH, ACC). Veri
`pms_manual_statistics` (iş günü, kod, ad, değer, giren); yeni tablo gerekmedi.

- **Sayaç kodları:** Ayarlar → Kod tabloları → **Manuel istatistik kodları** (`pms_reason_codes`, kategori `manual_statistic`). Varsayılan:
  BFC kahvaltı kuver, LUC öğle kuver, DIC akşam kuver, SPA spa misafiri; otel ekler / değiştirir. Kullanılmış kod silinmez, pasif yapılır;
  pasif koda o gün değer girilmişse o günün ekranında yine görünür. Değer kod ve adıyla saklanır.
- **Ekran:** iş günü seçilir (varsayılan bugünün iş günü); her sayaç için değer, geçen yıl aynı gün ve ay başından toplam. Boş alan değeri
  siler. Ondalık girilebilir (1.250,5 / 7,5).
- **Kilit, Varsayılan (Suite8):** açık iş gününe `statistics.manual` ile girilir. Gece kapanışı günü kapatınca (tarih < iş günü) değişiklik
  yalnız `statistics.manual_closed` yetkisiyle (SUP, IT1, FOM, ACC); diğer kullanıcılar değerleri görür ama değiştiremez. Gelecek güne
  giriş yapılmaz. Her ekleme / değişiklik / silme değişiklik kaydına (`manual_statistic`) yazılır.
- **Manager raporu:** değer girilmiş sayaçlar raporun sonunda "Manuel istatistikler" başlığı altında gün / ay / yıl ve geçen yıl
  toplamlarıyla. Tam sayı olan sayaç (kuver) tam sayı, ondalıklı olan iki haneli gösterilir.

## 10.7 Favori raporlar (saved reports)

Rapor ekranında (`/reports`) bir rapor açılınca **☆ Favorilere kaydet**: ad, isteğe bağlı **Sabit tarih** ve (yetkiyle) **Bütün kullanıcılarla
paylaş**. Kayıt `pms_saved_reports` (rapor anahtarı `dataset`, süzgeçler `filters` JSON); yeni tablo gerekmedi. Favoriler rapor ağacının en
üstünde **Favoriler** altında; tıklayınca rapor süzgeçleriyle açılır ve gösterilir (tek tık). Açık favoride **Favoriyi sil**.

- **Tarihler, Varsayılan (Suite8):** iş gününe göre kaydedilir (ör. "iş günü +1", "iş günü … +13") ve her açılışta o günün iş gününe göre
  hesaplanır; "yarının gelişleri" her gün doğru gün açılır. **Sabit tarih** işaretlenirse girilen tarihler aynen kalır.
- Saklanan süzgeçler: tarih / aralık, oda tipi, kullanıcı, odası atanmamış, yalnız temiz (raporda olanlar).
- **Yetki:** favori, raporun grubunun yetkisiyle kaydedilir ve açılır; yetkisi olmayan raporun favorisi (paylaşılan olsa da) listede
  görünmez. Paylaşmak ve paylaşılanı silmek `reports.saved_share` (SUP, IT1, FOM, GMH, ACC); herkes kendi favorisini siler. Başkasının
  özel favorisi görünmez.
- Gece kapanışı rapor paketine favori eklemek bu partide yok (paket sabit listeyle: `ReportCatalog::NIGHT_AUDIT_PACK`).

## Dövizli fiyatlar (FD-10, FD-11)

Gelir toplayan raporlarda dövizli gece fiyatı **otel para birimine çevrilir**: yazılmış gecede kaydın kuru, diğer gecelerde rezervasyonun
sözleşme kuru (docs/20 §14: sözleşme gününün fiyat kodu kuru; Fidelio'dan aktarılmış gecenin kendi kuru; sözleşmesizde gecenin tarihindeki
kur), o yoksa folyo kuru — gece kapanışıyla aynı kural (`ContractExchangeRate::nightSql`). Occupancy
Forecast, History & Forecast, bireysel / grup tahmini, acente özeti, iptal ve no-show raporları; House Status ortalamaları, oda geçmişi ve
profil geçmişindeki planlanan gelir de böyledir. Kuru hiç girilmemiş dövizdeki tutar toplama girmez (1:1 sayılmaz); raporun altında not çıkar
(CSV'de son satır). Fiyat koduna / segmente göre istatistikler döviz sütunuyla ayrı satırda kalır.

Proforma, gece kapanışının yazacağı satırları gösterir: dövizli gece çevrilmiş tutarla (döviz tutarı parantezde), ayrıca ücretlendirilen
pansiyon ve ek paketler kendi satırında. İptal / no-show cezası ve depozito politikası da dövizli geceyi çevirerek hesaplanır; kur yoksa ceza
metninde yazar, yeni depozito isteği açılmaz, bekleyen istek değişmez.
