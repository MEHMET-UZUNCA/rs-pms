# 20 — Finans ayarları (parti 5)

Suite8 davranışı esas alınır. Bölümler parti 5 ilerledikçe eklenir: vergi muafiyeti, acenta komisyonu, stopaj, voucher, rebate.

## 1. Vergi muafiyeti (Suite8 Tax Exemption) — SORU-13

Karar (SORU-13): Suite8 davranışı. Muaf gelir kodlarına **vergi atılmaz**. Fiyata dahil (inclusive) kodda **brüt aynı kalır**, net = brüt olur.
Vergi hariç kodda tutar vergisiz kaydedilir. Değiştirilebilir "dahil vergi" seçeneği yoktur.

### Ayar ve tanım

- **Genel Ayarlar → Fatura → "Vergi muafiyeti uygulansın"** (`billing.tax_exemption_handling`, varsayılan kapalı).
  - Kapalıyken muafiyet kayıtlara uygulanmaz.
  - Kart, profil ve folyo ekranlarında muafiyet alanı görünmez.
  - Tanımlar ve bağlar silinmez.
- **Ayarlar → Vergi Muafiyetleri** (`/settings/tax-exemptions`, yetki `setup.tax_exemption`).
  - Alanlar: kod, ad, fatura notu (ör. yasal dayanak), etkin.
  - Muaf gelir kodları seçilir; yalnız etkin gelir kodları eklenebilir.
  - Değişiklikler denetim kaydına yazılır (kod kümesi dahil).
  - Profile, rezervasyona, hesaba ya da kayda bağlı muafiyet silinmez; pasif yapılır.
  - Pasif muafiyet yeni seçilemez ve kayıtlara uygulanmaz.

### Bağ ve devralma

| Yer | Alan | Yetki |
|---|---|---|
| Profil (misafir / firma / acenta) | Vergi muafiyeti + muafiyet belge no | `profiles.tax_exemption` |
| Rezervasyon kartı | Vergi muafiyeti (yeni kartta boş = profilden) | `reservations.tax_exemption` |
| Folyo (Billing) | Uygula / kaldır | `cashiering.tax_exemption_apply` |

- **Rezervasyon açılırken:** misafir → firma → acenta sırasıyla etkin muafiyeti olan ilk profilin muafiyeti geçer.
- **Sonradan bağlanan profil:** muafiyeti olmayan rezervasyona sonradan bağlanan profilin muafiyeti de geçer (alan elle değiştirilmediyse).
- **Folyoda uygulama:**
  - Rezervasyon folyosunda rezervasyonun muafiyetini değiştirir; bütün pencereler için geçerlidir.
  - Rezervasyonsuz hesapta (FA) hesabın kendi muafiyetini değiştirir. Hesapta muafiyet yoksa ödeyen (payee) profilinkine bakılır.
- **Profil birleştirme:** kalan profilde muafiyet yoksa birleşen profilin muafiyeti, belge numarasıyla birlikte geçer.

### Kayıt

- Muafiyet yalnız **bundan sonraki kayıtlara** uygulanır. Önceki kayıtlar düzeltilip (ters kayıt) yeniden atılır.
- Kullanılan muafiyet kayıtta tutulur (`pms_postings.tax_exemption_id`).
- Ters kayıt ve aktarım aslının vergi kırılımını ve muafiyetini aynen taşır, muafiyet sonradan kalksa da.
- Gece kapanışı oda ücreti, paket ve POS kayıtları da aynı yoldan geçer (`PostingService`).
- **Fatura:**
  - Muaf kayıt içeren faturaya muafiyet kodu, adı ve fatura notu basılır.
  - Fatura alıcısı profilinde belge numarası varsa o da basılır.
  - İade faturası asıl faturanınkini basar.

### Varsayılan yetkiler (ModuleDefaultsSeeder)

| Yetki | Roller |
|---|---|
| `setup.tax_exemption` | SUP, IT1, ACC |
| `cashiering.tax_exemption_apply` | SUP, IT1, FOM, ACC |
| `profiles.tax_exemption` | SUP, IT1, FOM, ACC, SLM |
| `reservations.tax_exemption` | SUP, IT1, FOM, FOS, ACC |
