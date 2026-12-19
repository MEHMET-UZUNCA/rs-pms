# 5. Logo aktarımı

Resmi muhasebe **Logo**'dadır. RS PMS her iş günü için muhasebe fişlerini üretir ve Logo'ya gönderir.
Kamra'nın ERPNext köprüsündeki model örnek alınmıştır: **iş günü başına tek fiş, kaynağı izlenebilir, iki kez gönderilmez.**

## 5.1 Gönderilen belgeler

| Parti tipi | İçerik | Logo'da |
|---|---|---|
| `daily_revenue` | Günün tüm gelirleri işlem kodu bazında (oda, paket elemanları, Simphony'den gelen oda harcamaları, ekstralar), vergi ayrı satır | Mahsup fişi: Misafir alacakları (B) / Gelir hesapları (A), KDV (A) |
| `collections` | Günün tahsilatları ödeme tipi ve döviz bazında (nakit, kart, havale) | Kasa / banka (B) / Misafir alacakları (A) |
| `ar_invoices` | Folyodan cariye aktarılan faturalar | Cari hesap (B) / Misafir alacakları (A) — Logo cari kodu ile |
| `ar_payments` | Cari tahsilatlar | Kasa/banka (B) / Cari (A) |
| `outlet_sales` | Simphony'de nakit/kart ile kapanan outlet satışları (isteğe bağlı) | Kasa/banka (B) / Outlet gelirleri (A) |
| (depozito) | Alınan avanslar `collections` içinde ayrı hesapta | Alınan sipariş avansları |

## 5.2 Hesap eşlemesi

`pms_logo_account_mappings`: her işlem kodu, vergi, cari hesap, outlet ve defter (guest / deposit / ar) için Logo hesap kodu,
masraf merkezi ve departman. Eşlemesi eksik kalem varsa o günün partisi **hatalı** (`failed`) üretilir ve eksik kalemleri yazar
(fiş dengesiz ya da eksik gitmez). Gece kapanışını da durdurmak isteğe bağlıdır: Genel Ayarlar → Logo "Logo hesap eşlemesi eksikken
gece kapanışını durdur" — **Varsayılan kapalı** (otel kararı bekleniyor; açılırsa iş gününden önceki 90 günde kullanılmış bir kalemin eşlemesi
eksikken kapanış "held" olur).

Ekran: **Ayarlar → Logo Hesap Eşlemesi** (`setup.logo`). Departman kodları (gelir, ödeme, depozito, paid-out; City Ledger kodu hariç —
cariye giden tutar cari fişiyle gider), vergiler, cari hesaplar (eşleme yoksa kartın Logo cari kodu kullanılır) ve defterler:
misafir (`guest`), depozito (`deposit`), elle cari borcun karşı hesabı (`ar_manual`), cari silme gideri (`ar_write_off`). Üstte eksik
eşleme raporu (iş gününden önceki 90 günde kullanılanlar kırmızı ve önde). Hesap planı otelden gelince doldurulur.

## 5.3 Kurallar

- Fiş **borç = alacak** olmadan gönderilmez.
- Aynı (tesis, iş günü, parti tipi) için aktif tek parti olur. Düzeltme gerekirse eski parti `cancelled`, yenisi `replaces_batch_id` ile.
- Gönderim kuyrukta (Redis); başarısızsa artan aralıklarla tekrar denenir, 5 denemeden sonra yönetici uyarısı.
- Her satır kaynağına bağlıdır (`source_type`, `source_id`): Logo'daki bir rakamdan PMS'teki kayda inilebilir.
- Kapanmış iş gününde düzeltme yapılmaz; düzeltme bugünün iş gününde ters kayıtla yapılır ve bugünün fişinde gider.

## 5.4 Bağlantı yöntemi — Logo Tiger 3

Hedef sistem **Logo Tiger 3** (otel teyidi, 01.12.2026; Tiger Plus'tan geçildi). Bütün aktarım Tiger 3'e göre yapılır. Seçenekler (tercih sırasıyla):

| Yöntem | Açıklama | Not |
|---|---|---|
| **1. Logo REST servisi** | Tiger'ın REST katmanı üzerinden fiş ve cari kart gönderimi | Lisansta REST servisi olup olmadığı kontrol edilecek |
| 2. Logo Objects (LObjects) | Windows üzerinde çalışan COM nesneleri; PMS ile Logo arasında küçük bir aktarım servisi gerekir | REST yoksa |
| 3. XML içe aktarma | Tiger'ın mahsup fişi XML biçiminde dosya; muhasebe elle yükler | Geçici ya da yedek yöntem |

PMS tarafındaki tasarım üçünde de aynıdır (`pms_logo_export_*`); yalnız gönderici sınıf değişir.

**Otelin Logo lisansları (Kurulu Lisanslar ekranı, 26.11.2026; ürün anahtarları depoya konmaz):**

| Ürün | Yükleme |
|---|---|
| Tiger Plus Ana Paket | 2015.01.14 |
| Tiger Plus Kullanıcı Art. +10 | 2015.01.14 |
| **Tiger Plus LObjects (1 kullanıcı)** | 2015.01.14 |
| Tiger Plus LEM Paketi (Standart) | 2025.10.02 |
| Tiger 3 — Tiger Plus'tan geçiş (L) | 2025.10.11 |
| Tiger 3 LEM Paketi (bedelsiz) | 2025.10.11 |

Sonuç: Ürün Tiger Plus'tan **Tiger 3**'e geçiyor; **LObjects lisansı var** (1 kullanıcı). Bu yüzden aktarım **LObjects** ile yapılır:
Logo sunucusunda (Windows) küçük bir aktarım servisi LObjects üzerinden fiş ve cari kart yazar, PMS ona fişi gönderir.
Tiger 3'ün REST servisi de LObjects lisansıyla çalışır; kurulum sırasında REST servisi açılabiliyorsa yöntem 1 (REST) kullanılır,
açılamıyorsa yöntem 2. LObjects 1 kullanıcılık olduğundan aktarım tek bağlantıdan, sırayla yapılır.

> **Kalan sorular:**
> - Tiger 3 kurulumu tamamlandı mı, REST servisi (Logo Rest Service) kurulu mu?
> - Firma / dönem numarası, mahsup fişi tipi, şube/bölüm kodları
> - Faturayı PMS mi kesecek, Logo mu? (Tasarımda PMS keser, Logo'ya fiş gider.)
> - Cari kartlar Logo'da mı açılıyor, PMS'ten mi gönderilecek?

## 5.5 PMS tarafı — uygulama (Kısmen: Logo erişimi bekleniyor)

Otel Logo test firmasını, REST erişimini, Logo kullanıcısını ve hesap planını henüz vermedi; bunlara ihtiyaç duymayan kısım hazır.

- **Üretim:** gece kapanışı bittikten sonra kapanan günün dört partisi üretilir (`LogoExportService::afterAudit`; Genel Ayarlar → Logo
  "kapanıştan sonra üret", **Varsayılan açık**). Hata kapanışı bozmaz. Aynı gün ve tür için etkin tek parti: tekrar üretim var olanı
  döndürür (idempotent). `outlet_sales` yapılmadı (Simphony nakit / kart satışları outlet POS'unda; otel isterse eklenir).
- **Parti içerikleri** (satırlar hesap + masraf merkezi + kaynak bazında toplanır, borçlar önce):
  - `daily_revenue`: gelir kodlu kayıtlar — defter (misafir / depozito) **borç brüt**, gelir hesabı **alacak net**, KDV hesabı **alacak**.
  - `collections`: ödeme / depozito / paid-out kayıtları (City Ledger hariç) — kasa / banka borç, defter alacak; döviz ödemede satırda
    döviz, döviz tutarı ve ortalama kur.
  - `ar_invoices`: günün cari satırları — cari borç; karşılığı folyodan aktarımda misafir defteri, elle borçta `ar_manual`, silmede
    `ar_write_off`; cariler arası aktarım kendi içinde dengelenir.
  - `ar_payments`: cari tahsilatlar — kasa / banka borç, cari alacak.
- **Durumlar:** `draft` (hazır) / `exported` (dosyası indirildi ya da gönderildi) / `failed` (eksik eşleme ya da dengesiz fiş; satırsız,
  hata metniyle) / `cancelled` (yeniden üretilen partinin eskisi). Eski `pending` kayıtlar `draft` oldu.
- **Yeniden üretim:** eski parti `cancelled`, yenisi `replaces_batch_id` ile bağlanır, denetim kaydı (`logo_batch` / `regenerated`) yazılır.
  Logo'ya aktarılmış (`exported`) partide ekran "önce Logo'da fişi ters kayıtla kapatın" uyarısı gösterir ve gerekçe ister (en az 3 karakter);
  gerekçe denetim kaydının yeni değerlerine ve notuna yazılır, gerekçesiz istek (servis dahil) reddedilir.
  Hatalı parti (eşleme tamamlandıktan sonra) aktarım yetkisiyle (`cashiering.logo`); hazır ya da aktarılmış parti yalnız
  `cashiering.logo_regenerate` ile (**Varsayılan** SUP / IT1). Logo'ya aktarılmış fişin düzeltmesi Logo'da ters kayıtla yapılır.
- **Ekran:** Kasa → Logo Aktarımı (`cashiering.logo`, Varsayılan SUP / IT1 / ACC): iş günü seçimi (varsayılan son kapanan gün),
  partiler, satırlar, XML indir, gönder (yöntem XML değilse), yeniden üret, mutabakat tablosu. Yalnız kapanmış gün için üretilir.
  Düşük u: **XML indir** (GET) yalnız dosyayı verir, partinin durumunu ve deneme sayısını değiştirmez. XML yönteminde dosya Logo'ya
  içe aktarıldıktan sonra **Aktarıldı işaretle** (POST, CSRF; `logo.send`) partiyi `exported` yapar (deneme +1, aktaran / saat).
  Yanlışlıkla aktarıldı sayılmış parti için ayrı "geri al" yok; aktarılmış parti gerekçeyle yeniden üretilir.
- **Aktarım yöntemi** (strateji arayüzü `App\Domain\Logo\Transport\LogoTransport`; Genel Ayarlar → Logo "Aktarım yöntemi",
  **Varsayılan XML**): `xml` = dosya (§5.6); `rest` / `lobjects` = taslak, "yapılandırılmadı" hatası verir (parti `draft` kalır).
  Kuyruk ve yeniden deneme (§5.3) REST / LObjects yazılınca eklenecek.
- **Kimlik bilgisi yok:** otel verene kadar hiçbir Logo adresi, kullanıcısı ya da şifresi tutulmaz. Sonra adres ve kullanıcı ekrandan,
  şifre şifrelenmiş (Laravel `encrypted`) saklanacak; depoya ya da `.env`'ye konmaz.
- **Genel Ayarlar → Logo:** firma no, dönem no, fiş tipi (Varsayılan 4 = mahsup), iş yeri (division), bölüm (department) — otelin
  Logo'sunda doğrulanacak.

## 5.6 XML dosyası — varsayımlar (otelin Logo'sunda doğrulanacak)

Logo Tiger 3 "Dışarıdan veri aktarımı → XML" mahsup fişi biçimi varsayıldı; test firmasında ilk içe aktarımda doğrulanacak:

- Kök `GL_VOUCHERS`, fiş `GL_VOUCHER DBOP="INS"`; `TYPE` fiş tipi, `NUMBER` `~` (numarayı Logo verir), `DATE` gg.aa.yyyy,
  `DIVISION`, `DEPARTMENT`, `NOTES1` (RS PMS tür tarih #parti), `DOC_NUMBER` `PMS-<parti>`, `TOTAL_DEBIT` / `TOTAL_CREDIT`.
- Satır `TRANSACTIONS/TRANSACTION`: `GL_CODE` hesap, `OHP_CODE` masraf merkezi, `SIGN` 0 borç / 1 alacak, `DEBIT` / `CREDIT`,
  `LINENO`, `DESCRIPTION` (50 karakter; yalnız satırın adı — defter satırının mutabakat anahtarı fişe yazılmaz, `pms_logo_export_lines.source_key`'de
  tutulur); dövizli satırda `CURR_TRANS`, `TC_XRATE`, `TC_AMOUNT`.
- Ondalık ayırıcı nokta, UTF-8. Dosya adı `logo_<firma>_<yyyymmdd>_<tür>_<parti>.xml` (firma içe aktarımda Logo'da seçilir).

## 5.7 Mutabakat

Logo Aktarımı ekranında ve parti üretiminde (`reconciliation` sütunu) partiler gece kapanışıyla karşılaştırılır; fark kırmızı görünür:

| Satır | Gece kapanışı | Partiler |
|---|---|---|
| Gelir brüt / net / KDV | `pms_daily_revenue` (gün kapalıysa) | `daily_revenue` defter borcu / gelir alacağı / KDV alacağı |
| Ödeme, depozito, paid-out | günün ödeme kayıtları (City Ledger hariç) | `collections` kasa / banka satırları |
| City Ledger aktarımı | folyodaki City Ledger kayıtları | `ar_invoices` misafir defteri satırı |
| Cari tahsilat | `pms_ar_payments` | `ar_payments` cari alacağı |
| Misafir / depozito / cari defter hareketi | `pms_ledger_balances` (borç − alacak) | partilerdeki defter / cari satırları |

