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

## 2. Acenta komisyonu (Suite8 Travel Agent Commission)

### Tanım

- **Ayarlar → Komisyon Kodları** (`/settings/commission-codes`, yetki `setup.commission`).
  - Kod alanları: kod, ad, para birimi, etkin.
  - Kural alanları: esas, yüzde ve / veya gece başı tutar, isteğe bağlı fiyat kodu, geçerlilik.
    - Esas: oda geliri net, oda geliri brüt ya da toplam gelir net.
    - Yüzde ve gece başı tutar birlikte verilirse toplanır.
  - Kural seçimi:
    - Rezervasyonun fiyat koduna özel kural, genel kuraldan önce gelir.
    - Çıkış tarihinde geçerli kural uygulanır.
  - Acenta profiline ya da komisyon satırına bağlı kod silinmez; pasif yapılır.
- **Acenta profili** (firma / acenta formu): "Komisyon kodu" alanı.
  - Kod yoksa ya da kodun uyan kuralı yoksa profildeki **komisyon %** oda net geliri üzerinden uygulanır.
  - Bu satırlar tesisin `PCT` koduyla kaydedilir; kod yoksa açılır.
  - Profil birleştirmede kod boşsa birleşen profilinki geçer.

### Hesap

- Acentalı rezervasyonun komisyonu **çıkışta kendiliğinden** hesaplanır. Hesap hatası çıkışı durdurmaz; ekrandan yeniden hesaplanır.
- Rezervasyon + acenta başına tek komisyon satırı olur (tekil indeks). Çıkıştaki hesap ile dönem hesabı aynı anda çalışırsa ikinci ekleme
  yok sayılır, var olan satır güncellenir (elle tutar ve onaylı satır korunur).
- **Esas tutar:** rezervasyonun gerçekleşen kayıtlarıdır.
  - Yönlendirilen / aktarılan kayıtlar aslının rezervasyonunda sayılır (`origin_reservation_id`).
  - Düzeltmeler (ters kayıt) düşer.
  - Oda geliri, işlem kodunun gelir kovası `room` olan gelir kodlarıdır (indirim kodları dahil).
- **Gece başı tutar:** çıkıştaki gece sayısıyla çarpılır. Erken çıkışta gece sayısı kısalır.
- **Para birimi:** tutar otelin ana para birimindedir.

### Kasa → Acenta Komisyonları (`/commissions`, yetki `cashiering.commission`)

| İşlem | Kural |
|---|---|
| Hesapla | Çıkış tarihi dönemindeki (isteğe bağlı acenta) çıkış yapmış acentalı rezervasyonları yeniden hesaplar. Yalnız "hesaplandı" satırlar değişir; acenta değiştiyse eski acentanın onaysız satırı düşer |
| Elle tutar | Yalnız "hesaplandı" satırda, neden zorunlu; yeniden hesap elle tutarı korur (hesap tutarı ayrıca görünür), denetim kaydına yazılır |
| Onayla | hesaplandı → onaylandı |
| Ödendi işaretle | onaylandı → ödendi; ödeme referansı (EFT / çek no) zorunlu |
| İptal et | hesaplandı / onaylandı → iptal |
| Yeniden aç | onaylandı / iptal → hesaplandı |
| Komisyon ekstresi (Alt+P) | Acenta seçiliyken dönemdeki iptal olmayan satırlar; voucher (dış referans), esas, yüzde, tutar, durum ve ödeme referansı |

- Ödenen satır değişmez.
- Durum geçişleri denetim kaydına yazılır.

Varsayılan yetkiler:

| Yetki | Roller |
|---|---|
| `setup.commission` | SUP, IT1, ACC |
| `cashiering.commission` | SUP, IT1, FOM, ACC |
