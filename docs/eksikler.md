# Eksikler ve bekleyen bilgiler

Bekleyen her şey burada tutulur; bilgi gelince satır "Tamam" olur ve ilgili belgeye/koda işlenir.

## Otelden beklenen bilgiler

| # | Ne | Nereden | Ne için | Durum |
|---|---|---|---|---|
| 1 | Department Code Groups ve Main Groups ekranları (grup adları 15, 16, 20, 30, 40, 50, 55, 60, 75, 80, 90, 95) | Fidelio | Yalnız raporlarda grup başlığı olarak görünür, hesaplamayı etkilemez; raporlara geçince istenecek, şimdilik geçici adlar kalır | Ertelendi |
| 2 | P4556 raporunun diğer sayfaları (VAT 0 %, VAT 1 %, VAT 10 %, VAT 20 %) | Fidelio raporu | Spa, kuaför, VAT Discount, paket kodlarının vergisini teyit | Bekleniyor |
| 3 | Spa (513), Kuaför (640), 560/561 VAT Discount, 781 Package, 798 Deposit Retain kod pencereleri → "Tax" kutusu | Fidelio | Şimdilik %5 verildi, teyit | Bekleniyor |
| 4c | Simphony ödeme tipleri (Tender/Media) listesi — en az 131, 231, 401, 402, 404, 601 | Simphony EMC | Ödeme tipi adları ve türleri | Bekleniyor |
| 7 | Reporting & Analytics BI API erişimi (kurum kodu, API kullanıcısı) | Simphony yetkili servisi | Bütün satışların aktarımı | Bekleniyor |
| 8 | Logo Tiger 3: lisanslar alındı, **LObjects kurulu** (docs/05-logo.md). Aktarım mevcut "portal" yazılımı yerine doğrudan Logo'ya yapılacak. Kalan: (1) **Logo'da aktarım denemesi için test şirketi açılacak** (firma no, dönem no) — ilk aylarda aynı gün hem portalla gerçek şirkete hem RS PMS ile test şirketine aktarılıp mizanlar karşılaştırılacak; (2) Logo REST servisi var mı (yoksa Logo sunucusunda LObjects'i kullanan küçük bir köprü yazılacak); (3) fiş yazma yetkili Logo kullanıcısı (şifre yalnız ekrandan, şifreli); (4) hesap planı dökümü ve portalın hesap eşlemesi (departman kodu → hesap, KDV, döviz). **PMS tarafı hazır (docs/05 §5.5–5.7):** hesap eşleme ekranı ve eksik eşleme raporu, gece kapanışından sonra günlük partiler (durum, yeniden üretim), XML dosyası (biçim Logo'da doğrulanacak), REST / LObjects taslağı (yapılandırılmadı), gece kapanışıyla mutabakat; kimlik bilgisi tutulmuyor | Muhasebe / Logo / M.U | Logo aktarımı | Kısmen |
| 9 | Oda sayısı farkı (YMT 20 / YMF 35 ↔ 21 / 34): otel **1308 = YMT** dedi, kayıt böyle kalır | Otel | Oda tipi sayıları | Tamam |
| 9b | Rezervasyon tipleri, pazar segmentleri, kaynak kodları (Fidelio listeleri) | Fidelio | Kartta seçilen kodlar Fidelio ile aynı olsun (şu an yalnız örnek veride var) | Bekleniyor |
| 10 | Fiyat kodları ve fiyatları: 2027 kodları başlıklarıyla girildi (27COMP, 27IND/A başlıkları tam). Kalan: her kodun Rate sekmesi ve Prices (dönem, oda tipi, kişi fiyatları), 27AGY/A ve 27IND/A'daki %15'in anlamı (bağlı fiyat mı?), CA1/CA2 yaş aralıkları, pansiyon paketlerinin içeriği (Package Link Header: ör. Breakfast PP 17 $, Dinner PP 28 $), 2026 ve diğer kategorilerdeki kodlar | Fidelio Rates | Fiyat hesabı | Kısmen |

## Teyit edilecekler

Kayıtta tutarsız görünen, otelde Fidelio'ya bakılıp doğrulanacak bilgiler. Doğrulanınca satır "Alınanlar"a taşınır.

| # | Ne | Şu anki kayıt | Nereden bakılır |
|---|---|---|---|
| T1 | 2404 tipi ESF (French) ama açıklaması "Twin"; 2405 tipi EST (Twin) ama açıklaması "French" — yer değiştirmiş olabilir | 2404 ESF, 2405 EST (Fidelio'daki gibi) | Fidelio Rooms → 2404, 2405 ya da odaya bakarak |
| T2 | KKTC Merkez Bankası kur adresi geliştirme ortamından açılmıyor | Varsayılan kaynak KKTC Merkez Bankası (otel kararı) | Otel sunucusunda `php artisan pms:fetch-exchange-rates` denemesi |
| T3 | Simphony satış kalemi → departman kodu eşlemesi kalem adlarından kuruldu (3 alkollü → BVRG, 4 diğer → outlet Other, 5 → 470, 6 → 513, 7 → 510, 8 → 640). Fidelio IFC8 ayarı (SPH.XML / IFC8 Configuration → Sales) ile karşılaştırılmalı | docs/simphony-protokol.md §6 | IFC8 ekranı ya da ilk gün Fidelio ile yan yana kayıt |

Çözülenler: fatura yeri — anlık (bireysel) müşteriler PMS'ten, cari hesaplar (şirket / acenta / City Ledger) Logo'dan (otel teyidi); 1308 = YMT (otel teyidi), oda durumu kuralları (Ayarlar → Rezervasyon seçenekleri → Oda durumu; otelin Fidelio değerleri, aşağıda).

## Alınanlar

| Ne | Nereye işlendi |
|---|---|
| Department Codes listesi (277 kod) | database/data/fidelio/department-codes.tsv |
| Tax Details, Tax Definition | Seeder (VAT0–VAT20), docs/fidelio/eslesme.md §16 |
| 100 Room / 107 Room Supplement kod pencereleri | Tarihli vergi, Adjustment Dept, grup adı "Room Revenue" |
| P4556 VAT 5 % ve VAT 16 % sayfaları | 510 Laundry, 520 Transfer %16; oda/pansiyon/outlet %5 doğrulandı |
| Simphony RVC listesi (17 RVC) | Outlet'ler, docs/04-simphony.md §4.4 |
| Simphony Sales Itemizers 1–8 (YIYECEK, ICECEK, ALK.ICECEK, DIGER, TOBACCO, SPA, LAUNDRY, KUAFOR) | Seeder satış kalemi eşlemesi, docs/simphony-protokol.md §6 |
| Simphony Interfaces #101 General / Options / Service Host | docs/04-simphony.md §4.1 — Enhanced protokol (ISL MF_ENH), TCP 192.168.200.11:5010 |
| ORACLE_Micros_Simphony_Enh_IFC_19.1.4 paketi (ayar dosyası; ISL'ler şifreli) | docs/04-simphony.md §4.1 |
| RVC numarası teyidi | Simphony mesajında SalesOutlet = EMC "#" (15 = Rocks Patisserie) |
| PROISV kayıtları 24.11.2026 | Satış kalemi 1/2 → FOOD/BVRG, ödeme tipi → sanal oda + ödeme kodu (docs/simphony-protokol.md §8) |
| IFC8 ayar dosyası SPH.XML | docs/simphony-protokol.md §7 (parolalar depoya konmadı) |
| IFC8 logu M87POS_SPH_IFC1 (26–27.06) ve canlı IFC8 ekranı | docs/simphony-protokol.md — protokolün tamamı |
| Fidelio Room Sections, Room Types, Rooms, Room Features | database/data/fidelio/room-types.tsv, rooms.tsv, room-features.tsv — 10 tip, 155 aktif oda, özellikler odalara bağlı |
| Fidelio User Groups (15 grup) | Roller; yetkiler başlangıç önerisi (seeder) |
| Fidelio Housekeeping kodları (9) | pms_hk_status_codes: INS, CL, DI, TU (durum), DND, NL, SO, NS, DBL (işaret) |
| Fidelio Answers for Automatic Night Audit | Gece kapanışı kontrolleri ve Stop / Continue cevapları (NightAuditAnswers), hepsi Stop |
| Fidelio Confirmation Letter (EN, TR) | Onay mektubu (Alt+L), lang/en/letter.php, lang/tr/letter.php |
| Oda blokları teyidi | 1xxx = A BLOK, 2xxx = B BLOK — otel onayladı |
| Fidelio kullanıcı listesi (tamamı) | 26 kullanıcı (pms:import-users) |
| Interfaces #101 Options 12–13 (tam liste) | docs/04-simphony.md §4.1 |
| Extension Application ONBURO + misafir penceresi HTML'i | docs/04-simphony.md §4.1 — misafir listesi ve detay cevap biçimi |

## Kullanıcılar

- 26 Fidelio kullanıcısı `php artisan pms:import-users <dosya>` ile açılır (rastgele geçici şifre, rol, ilk girişte şifre değiştirme zorunlu).
  Kullanıcı listesi ve şifre dosyası depoya konmaz (storage/app/private). Arayüz hesapları, PROTEL, Guest.Selfupdate ve TEST1 açılmadı.
- Rol yetkileri başlangıç önerisidir; Ayarlar → Kullanıcılar / Roller ekranından otelle birlikte gözden geçirilecek.

## Dil

- Servis hata mesajları dil dosyasında (pms.err); arayüz diline göre gelir. Simphony protokol hataları yalnız loga yazılır, Türkçe kaldı.
- İngilizce terimlerin Fidelio ekranlarıyla birebir aynılığı personelle bir kez gözden geçirilecek (farklı görülen terim lang/en/pms.php'de düzeltilir).

## Kat hizmetleri

- OOO / OOS sebepleri: Kod tabloları → Room Status Reasons ekranı var (B7), başlangıçta yalnız "OOO" ve "OOS" kodlu; otel kendi listesini ekrandan ekler.
- Oda durumu (otelin Fidelio Global Settings → Reservation 1 değerleri, kullanıcı talimatı 24.12.2026; önceki "yalnız check-out'ta" teyidi
  kalktı): girişten sonra **Dirty**, gece kapanışında dolu oda **Dirty**, çıkıştan sonra **Dirty**, no-show'da değişmez; oda değişiminde eski
  oda Dirty. İçeride misafiri olan odaya (paylaşımın ikinci girişi) kirli oda sorulmaz. Ayarlar → Rezervasyon seçenekleri → Oda durumu'ndan
  değişir; canlıda kayıtlı ayar migration'la bir kez bu değerlere getirildi (denetim kaydıyla).
- Oda servis işaretleri MUR / DND (Parti 7): kat durumundan bağımsız, geçmişli; Clean / Inspected MUR'u, check-out ve oda değişimi
  ikisini de kaldırır. Oda otomasyonu / KNX için API hazır (docs/11 §11.6); otelin KNX adres planı ve ağ geçidi (Node-RED / KNX IP)
  gelince eşleme yapılacak. PMS'ten panele anlık bildirim (webhook) "Bekliyor"da.
- Uyuşmazlıklar (EKSIK-20): skip = ön büro dolu / kat boş, sleep = ön büro boş / kat dolu (Suite8 / Opera tanımı; görev metninde ters
  yazılmıştı, SORU-17 ile teyit edildi). Ekranda açıklama satırı ve süzgeç / rozet ipuçları bu tanımı gösterir.
- Kat görevlisi görev dağıtımı ekranı yapılmayacak (otel kararı: Attendants alınmayacak).

## Döviz kurları

- KKTC Merkez Bankası (mb.gov.ct.tr/kur/gunluk.xml) geliştirme ortamından erişilemedi (yurt dışı IP'lere kapalı görünüyor); otel sunucusunda denenecek. Okuyucu Türkçe etiketleri (Sembol, Birim, Doviz_Alis, Efektif_Satis …) tanıyor; gerçek dosyadan bir örnek alınınca test eklenecek. Varsayılan kaynak KKTC Merkez Bankası'dır (otel kararı). Çekilemezse başka kaynağa kendiliğinden geçilmez: son kur geçerli kalır, `pms:health` HATA verir, Ayarlar → Döviz kurları uyarır; kur elle girilir ya da kaynak ekrandan değiştirilir.
- EUP / USP: EUR / USD satış kurunun 2 ondalığa yuvarlanmışı, kural hazır (docs/06 §6.9). UST ve STR sabit kurludur; anlamları ve RS PMS'te gerekip gerekmedikleri otelden bekleniyor.
- Sunucuda zamanlayıcı için cron gerekli: `* * * * * cd /var/www/rs-pms && php artisan schedule:run`.

## Onay mektubu

- Şablondaki üç yazım düzeltmesi ("Reservation Number", "Booked By", "Giriş Saati") otel tarafından onaylandı.
- Yazı tipleri şablondaki gibi (Century Gothic, Century, Calibri, Times New Roman); Windows'ta birebir görünür, bu yazı tipleri olmayan bilgisayarda en yakın yazı tipi kullanılır.
- E-postayla gönderme yapıldı; SMTP bilgilerini otel sunucudaki .env'e girecek (MAIL_HOST, MAIL_PORT, MAIL_SCHEME, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS). Girilene kadar "Send by e-mail" kapalı.

## Kayıt kartı (EKSIK-68, Suite8 Registration Card)

- Rezervasyon kartında **Kayıt kartı** düğmesi tek kartı basar. **Ön büro → Kayıt Kartları** (`/registration-cards`) bir günün
  (varsayılan iş günü) beklenen gelişlerini (durum confirmed) oda numarası, sonra ada göre sırayla, her kart ayrı A4 sayfada basar.
  Yetki `reservations.view`.
- Kartın üst kısmı sabittir:
  - Konaklama: onay no, geliş / ayrılış ve gece sayısı, oda ve tip, kişi, fiyat kodu, firma / acenta.
  - Misafir: soyadı, adı, doğum tarihi / yeri, uyruk, ilk kimlik belgesi, adres, telefon, e-posta, beraberindekiler.
  - İmza yerleri: misafir ve resepsiyon.
- Kimlik belge numarası (ana misafir ve beraberindekiler) SORU-30, Varsayılan (Suite8): tam basılır (polis formu). Genel ayarlar →
  Kayıt kartı `mask_document_no` açılırsa yalnız son 4 hane. Ekrandaki rezervasyon kartında numara her zaman son 4 haneyle.
- Alt metin **Ayarlar → Belge Şablonları** (yetki `setup.document_templates`: SUP, IT1, FOM) altındaki kayıt kartı şablonundan gelir:
  - Düz metindir, satır sonları korunur, HTML işlenmez.
  - Yer tutucular: `{guest_name}`, `{room}`, `{arrival_date}`, `{departure_date}`, `{hotel}` … (tam liste ekranda).
  - Dil seçimi: misafir dilinin varsayılan şablonu → o dilin ilk şablonu → Türkçe şablon → yerleşik metin.
    Adreste `?lang=en` verilirse bütün kartlar o dilde basılır.
  - Standart metin (varsayılan, otel değiştirebilir): beyan; **ödeme sorumluluğu** (ayrılışta ödeme, firma / acenta ödemezse misafir
    sorumlu, kredi kartından provizyon ve tahsilat izni); **otel kuralları** (çıkış 12:00, geç çıkış ücretli, kasaya bırakılmayan
    değerli eşya, hasar sorumluluğu); **kişisel veriler** (işleme amacı, saklama, yalnız yetkili kurumlarla paylaşım, başvuru hakları).
    `ModuleDefaultsSeeder::soru19` her otel için TR "Standart" ve EN "Standard" varsayılan şablonunu açar; o dilde kayıt kartı şablonu
    varsa dokunmaz (otelin düzenlediği metin korunur). Şablon silinirse aynı metin yerleşik metin olarak (`pms.regc.default_body`) basılır.
    Metin KKTC mevzuatına göre otel / hukuk tarafından gözden geçirilmelidir.
  - Dil başına tek varsayılan şablon olur.
- Her basım belge geçmişine (`pms_documents`) yazılır.
- Otelin kendi kayıt kartı metni gelince şablona girilecek; şimdilik yerleşik metin kullanılıyor.

## Menü kapsamı (otelin kullandıkları, 26.11.2026)

- Reservation / Front Desk: New Financial Account (yapıldı), Lost & Found (yapıldı), Queue Rooms (yapıldı), Traces (Misafir istekleri; rezervasyon kartından da açılır), Room Blocking (oda atama kartta, oda planında ve blokta toplu), Group / Block, Waitlist ve Quick Reservation (yapıldı). **Messages + Locator kullanılmayacak** (otel kararı); Simphony kasası mesaj sorduğunda "mesaj yok" cevabı alır. **Kapı kilidi arayüzü şimdilik yapılmayacak** (otel kararı, SORU-25); kartlar kilit üreticisinin yazılımında basılır.
- Lost & Found eşya grupları ve ortak alanlar başlangıç listesi; otelin kendi listesi gelirse değiştirilecek (şimdilik pms_reason_codes: lost_found_group, public_place).
- Rooms Management: House Status, Out of Order listesi, Room History, Housekeeping alt durum çubuğu (yapıldı). Fidelio'daki kullanıcı tanımlı kayıtlı aramalar yerine sabit süzgeçler (Alt+1–8) var; gerekirse eklenecek. **Attendants ve Maintenance alınmayacak.**
- Diğer Financial Account grupları (PM Accounts dışında) otelden bekleniyor.

## Yapılacak ekranlar ve işler (sırayla)

Genel kontrol listesi: **docs/14-genel-kontrol.md**. Eski listedeki ekranlar yapıldı: Fidelio aktarımı (docs/06), yedekleme ve sunucu kurulumu
(docs/15), raporlar (docs/10), değişiklik kaydı, Reinstate / Undo Check-in, depozito takibi, web API anahtarları ekranı (H2-11, docs/11 §11.1).
Kalan işler otelden ya da Logo / Simphony tarafından bilgi bekliyor (yukarıdaki "Otelden beklenen bilgiler" ve "Teyit edilecekler").

Yapılanlar (özet): rezervasyon kartının 10 sekmesi, Simphony dinleyicisi, folyo (8 pencere, routing, fatura, döviz, kasa), vergiler, oda planı
(sürükle-bırak, hızlı kayıt), gece kapanışı, multiboard, bloklar / gruplar, müsaitlik, overbooking, misafir istekleri, profil birleştirme, web API.

## Ekranı olmayan tablolar — parti planı (14.12.2026)

Kullanıcı kararı: hepsi yapılacak, gerekmeyecek olanlar bekletilecek.

| Parti | İçerik | Durum |
|---|---|---|
| 1 | Logbook, Turnaway, Luggage | ✅ |
| — | Geçiş Merkezi, paralel dönem eşitlemesi, mutabakat (docs/18) | ✅ |
| 2 | Döviz bozdurma, kasa devri / para çekme (kasa kapanışına bağlı) — docs/19 | ✅ |
| 3 | Rezervasyon ekleri: kart provizyonu, güvence depozitosu, giriş/çıkış uyarıları, notlar, özel istekler, amenity, transfer | ✅ |
| 4 | Profil ekleri: tercihler, ilişkiler, üyelikler, anlaşmalı fiyatlar, pazarlama kodları — docs/07 §7.3 | ✅ |
| 5 | Finans ayarları: acenta komisyonu, vergi muafiyeti / stopaj, depozito ve iptal kuralları, voucher, rebate kodları | ✅ Komisyonlar (`/commissions`, ekstre) ve Komisyon kodları (`/settings/commission-codes`); Vergi muafiyetleri (`/settings/tax-exemptions`), stopaj cari hesapta (tahsilatta stopaj, stopaj belgesi); İptal ve depozito politikaları (`/settings/policies`, docs/22); Voucher (`/vouchers`, basım) ve Voucher tipleri (`/settings/voucher-types`); Rebate kodları (`/settings/rebate-codes`) — docs/20 |
| 6 | Fiyat ekleri: promosyonlar, doluluğa göre fiyat, guardrail, gün tipleri ve takvim, kısıtlar | ✅ Promosyonlar (`/settings/promotions`), Doluluğa göre fiyat (`/settings/occupancy-rates`, ayar Genel ayarlar → Fiyat), Fiyat sınırları (`/settings/rate-guardrails`) — docs/22; Gün tipleri ve takvim (`/settings/day-types`); Fiyat kısıtlamaları (`/settings/rate-restrictions`) — docs/21 |
| 7 | Odalar ve yönetim: bağlantılı odalar, oda uyuşmazlıkları, çamaşırhane, kontrol listeleri, bütçe, elle istatistik, kayıtlı raporlar, onay istekleri | kısmen: SORU-7, MUR / DND (+ API), uyuşmazlıklar (EKSIK-20) ✅; OOO / OOS sebepleri (B7), Inspected kontrol listesi (B5; zorunluluk ayarı, Varsayılan (Suite8): isteğe bağlı), bağlantılı odalar (B6) ✅; çamaşırhane (Simphony'den, otel kararı) ve onay istekleri (Suite8'de karşılığı yok) karar verildi, ekran yok (aşağıda "Karar verilenler"). bütçe (`/statistics/budget`), elle istatistik (`/statistics/manual`) ve kayıtlı raporlar (`/reports/saved`) ✅ — docs/10 §10.5–10.7 |

**Bekliyor** (şimdilik yapılmayacak):

- MICE / etkinlik ve fonksiyon alanı tabloları.
- Kanal yöneticisi.
- Logo.
- Webhook / outbox / external_refs.
- Kapı kilidi (key_cards): **Kapı kilidi arayüzü şimdilik yapılmayacak (otel kararı, SORU-25).** Canlıya bu arayüz olmadan geçilir;
  kartlar bugünkü gibi kilit üreticisinin kendi yazılımında basılır.
- Simphony BI satış satırları.
- Görevli atamaları ve servis istekleri: otel "alınmayacak" dedi.
- Medya, bildirimler, ön check-in, ödeme bağlantıları.
- guest_registrations: otelle konuşulacak.

**Karar verilenler** (tablo duruyor, ekranı yapılmayacak):

- Onay istekleri (`pms_approval_requests`, Kamra `allowance_request`): **Suite8'de karşılığı yok, kullanılmayacak.** Suite8'de amir onayı
  kuyruğu yoktur; yetki sınırını aşan işlem, o işlemin yetkisi olan kullanıcıyla (amir) yerinde yapılır ve nedeni yazılır. RS PMS bunu
  zaten aynı biçimde yapar: yetki + zorunlu neden + denetim kaydı (fiyat sınırı onayı `reservations.guardrail_override`, kredi limiti
  aşımı `cashiering.credit_override`, elle fiyat / gece fiyatı nedeni, iptal cezası `reservations.cancel_penalty`, kasa düzeltmeleri).
  Tablo boş kalır; hiçbir ekran ya da servis yazmaz.
- Çamaşırhane (`pms_laundry_rates`, `pms_laundry_orders`, `pms_laundry_order_items`): **otel kararı — çamaşırhane Simphony'den kaydedilen
  gelir merkezidir, PMS'te çamaşırhane ekranı yok** (HATA-90, B3 iptal). Eşleme (docs/04 §Çamaşırhane): RVC 9 → outlet `LAUN`
  (varsayılan 510, 510–512), her Simphony outlet'inde satış kalemi 7 "LAUNDRY" → `510 Laundry`, indirim → `511`, iade düzeltmesi `512`;
  varsayılan ürünler 5101–5103. Test: SimphonyProtocolTest (çamaşırhane çeki 510'a, eşleme tam).

