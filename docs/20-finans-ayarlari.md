# 20 — Finans ayarları (parti 5)

Suite8 davranışı esas alınır. Bölümler parti 5 ilerledikçe eklenir: vergi muafiyeti, acenta komisyonu, stopaj, voucher, rebate.

## 1. Vergi muafiyeti (Suite8 Tax Exemption) — SORU-13

Karar (SORU-13): Suite8 davranışı. Muaf gelir kodlarına **vergi atılmaz**. Fiyata dahil (inclusive) kodda **brüt aynı kalır**, net = brüt olur.
Vergi hariç kodda tutar vergisiz kaydedilir. Değiştirilebilir "dahil vergi" seçeneği yoktur.

### Ayar ve tanım

- **Genel Ayarlar → Fatura → "Vergi muafiyeti uygulansın"** (`billing.tax_exemption_handling`, varsayılan kapalı).
  - Kapalıyken muafiyet kayıtlara uygulanmaz.
  - Kart, profil ve folyo ekranlarında muafiyet alanı değer yoksa görünmez. Değer varsa pasif (değiştirilemez) olarak görünür.
  - Tanımlar ve bağlar silinmez.
  - **Karar:** ayar kapalıyken açılan rezervasyon da profilin muafiyetini devralır. Suite8'de bağ ayardan bağımsızdır; ayar yalnız
    uygulamayı açar ya da kapatır. Ayar sonradan açılınca bu rezervasyonun bundan sonraki kayıtları muaf olur.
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
  - HATA-81: not ve belge numarası fatura kesildiği anda faturaya yazılır (`pms_invoices.tax_exemptions`, `tax_exemption_number`).
    Kesilmiş belge sonradan değişmez: muafiyet tanımı ya da profil değişse de, fatura iade edilse de yeniden basımda aynı not çıkar.
  - İade faturası asıl faturanın notunu taşır.
  - Bu alanlardan önce kesilmiş faturalar migration'da satırların kayıtlarından doldurulur.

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
    - Aynı kod için tarihleri çakışan iki genel kural (fiyat kodu boş) eklenemez. Aynı kod + aynı fiyat kodu için de çakışma reddedilir.
      Fiyat koduna özel kural genel kuralla çakışabilir (özel olan önce gelir). Boş başlangıç / bitiş açık uç sayılır (HATA-82).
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
  - Yönlendirilen / aktarılan kayıtlar aslının rezervasyonunda sayılır (`origin_reservation_id`), hedef rezervasyonda sayılmaz. Gece
    kapanışının ana folyoya yönlendirdiği oda ücreti de konaklayanın komisyonuna girer (HATA-160; Varsayılan). Suite8 kılavuzu komisyonu
    acentaya bağlı rezervasyonun konaklamasından, kuralın departman kodlarıyla hesaplar; yönlendirme için ayrı bir istisna yazmaz.
  - Kaynak alanı yazılmamış eski yönlendirmeler kapsam dışıdır: hesaplanmış komisyon yeniden hesaplanınca değişmez.
  - Düzeltmeler (ters kayıt) düşer.
  - Oda geliri, işlem kodunun gelir kovası `room` olan gelir kodlarıdır (indirim kodları dahil).
- **Gece başı tutar:** çıkıştaki gece sayısıyla çarpılır. Erken çıkışta gece sayısı kısalır.
- **Para birimi:** tutar otelin ana para birimindedir.

### Kasa → Acenta Komisyonları (`/commissions`, yetki `cashiering.commission`)

| İşlem | Kural |
|---|---|
| Hesapla | Çıkış tarihi dönemindeki (isteğe bağlı acenta) çıkış yapmış acentalı rezervasyonları yeniden hesaplar. Yalnız "hesaplandı" satırlar değişir. İleti "N hesaplandı / M değişti / K silindi" der. Koşul kalmazsa (kod pasif, kural silinmiş, acenta değişmiş): elle değiştirilmiş satır silinmez, hesap tutarı 0 olur ve "koşul yok" diye işaretlenir (koşul geri gelince işaret kalkar; işaretli satırda eski esas, % ve gecelik tutar gösterilmez, "–" yazılır); elle değiştirilmemiş satır silinir ve denetim kaydına `deleted` yazılır (HATA-82) |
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

## 3. Stopaj (vergi kesintisi)

Kamu kurumu ya da firma cari faturayı öderken bir kısmını stopaj (tevkifat) olarak keser ve vergi dairesine kendisi yatırır. Belgeyi
(stopaj makbuzu) sonra otele gönderir. Suite8'de bu, cari tahsilatta ayrı bir ödeme koduyla kapatılır; burada da öyle.

### Tanım

- **Cari hesap kartı** (`/accounts-receivable/{id}/edit`):
  - **Stopaj oranı %:** boşsa öneri yapılmaz.
  - **Stopaj esası:** net / KDV / brüt.
- Esas, açık faturanın açık tutarının faturadaki payıdır. Örneğin net esasta 1.200'lük faturanın (net 1.000 + KDV 200) esası 1.000'dir.
  Faturası olmayan borçta (elle borç) net = brüt, KDV 0 sayılır.
- Ödeme kodu **906 Tax withholding** ilk stopajda kendiliğinden açılır.
  - Tipi ödeme, elle kayıt yok.
  - A/R tahsilat kodu listesinde görünmez, kasa vardiyasına girmez.

### Tahsilat

- Cari hesap ekranındaki tahsilat formunda **Stopaj** ve **Belge no** alanları var.
  - Stopaj alanı hesabın oranıyla önerilir: açık faturaların esası × oran.
  - Esas: PMS faturası olan borçta faturanın net / KDV / brüt oranı. Faturası Logo'da kesilen şehir cari aktarımında (903 ile kapatma,
    `pms_ar_invoices.invoice_id` boş) oran folyonun hizmet kayıtlarının net / KDV toplamından alınır (HATA-83). Folyosuz elle borçta
    net = brüt, KDV 0.
  - Kullanıcı tutarı değiştirebilir ya da silebilir.
- Kayıt:
  - Nakit / banka tahsilatı kasa vardiyasına yazılır.
  - Stopaj tutarı ayrı, kasasız bir tahsilat satırıdır (kod 906). İkisi de aynı faturalara dağıtılır.
  - Stopaj kaydı `pms_tax_withholdings` tablosuna yazılır: oran, esas, tutar, iki tahsilata bağ.
  - Belge no girildiyse durum "belge alındı", girilmediyse "belge bekleniyor" olur.
- **Belge gelince:** hesap ekranının **Stopajlar** listesinde bekleyen satıra belge no ve tarihi girilip "Alındı" denir. Bu adım denetim
  kaydına yazılır.
- **İptal:**
  - Nakit tahsilat ters kayıtla iptal edilince bağlı stopaj satırı da ters kaydedilir ve stopaj "iptal" olur. Faturalar yeniden açılır.
  - Yalnız stopaj satırı iptal edilirse yalnız o geri alınır. Ters kayıt aslı gibi vardiyasızdır; kasa vardiyasına ve vardiya raporuna
    girmez (HATA-84). Genel kural: ters kayıt aslı vardiyalıysa kullanıcının vardiyasına, vardiyasızsa vardiyasız yazılır.
  - İptal edilen stopaja belge girilemez.
- Ekstrede stopaj ayrı bir alacak satırı ("Tax withholding") olarak görünür. Ödeme raporunda 906 koduyla "(A/R)" satırıdır.
- Yetki: mevcut `cashiering.ar` (yeni yetki yok).

## 4. Hediye çeki (Suite8 Voucher Management)

### Tanım

- Önce **Ayarlar → Departman kodları** altında ödeme türü **Voucher** olan bir ödeme kodu tanımlanır (ör. 930 Gift voucher).
- **Ayarlar → Hediye Çeki Türleri** (`/settings/voucher-types`, yetki `setup.voucher`):
  - Alanlar: kod, ad, numara öneki, sıradaki numara, ödeme kodu, varsayılan tutar, geçerlilik (gün), etkin.
  - Ödeme kodu yalnız ödeme türü "Voucher" olan etkin kodlardan seçilir.
  - Çeki olan tür silinmez, pasif yapılır.

### Çek kesme (Kasa → Hediye Çekleri, `/vouchers`, yetki `cashiering.voucher`)

- Alanlar: tür, numara, tutar, para birimi, alıcı adı, son geçerlilik, not.
  - Numara boşsa önek + türün kendi sayacı verilir (ör. GV000001, SP000001). Suite8'deki gibi her türün ayrı sayacı vardır
    (`pms_number_sequences.type = voucher_type:{id}`); ilk kullanımda eski ortak `voucher` sayacının kaldığı yerden başlar, böylece
    eski numaralarla çakışmaz. Sayaç tür ekranında **Sıradaki numara** alanından değiştirilir (denetime yazılır); kullanılmış numara atlanır. Elle numara büyük harfe çevrilir ve otelde tekildir.
  - Son geçerlilik boşsa iş günü + türün geçerlilik günü olur. Geçmiş tarih kabul edilmez.
- Çek kesilince yazdırma bağlantısı çıkar (çek belgesi: tutar, alıcı, son geçerlilik).
- **Satış (bedeli tahsil et)** — **Varsayılan (Suite8)** karar; tür bazında **Satış kodu** ayarıyla değiştirilebilir (muhasebe başka bir
  yükümlülük kodu isterse yeni internal kod açılıp türe seçilir, kod değişmez):
  - Çek kesilirken "Bedeli tahsil et" işaretliyse bir passer-by folyosu açılır. Çek tutarı **gelir olmayan yükümlülük koduna** yazılır,
    seçilen ödeme koduyla (nakit / kart / havale) tahsil edilir, folyo sıfır bakiyeyle kapanır. Ödeme kasa vardiyasına girer.
  - Yükümlülük kodu türün **Satış kodu** alanıdır (Ayarlar → Hediye Çeki Türleri). Boşsa **907 Voucher sold** kullanılır; yoksa açılır.
    Listede yalnız etkin internal kodlar çıkar. Sistemin aktarım için ayırdığı kodlar (A/R iç ödeme kodu, varsayılan 993; Fidelio bakiye
    devri kodu, varsayılan 879) listelenmez ve sunucu da reddeder.
    Bu kodun tipi internal'dır: gelir kovası yok, KDV yok, paid-out değil.
  - Gelir, çek konaklamada kullanılınca asıl hizmet koduyla (oda, F&B …) oluşur; çekle alınan ödeme yükümlülüğü kapatır.
  - **Ücretsiz (promosyon) çek** işaretlenince tahsilat yapılmaz; ikisi birlikte seçilemez.
  - Yalnız otelin ana para birimindeki çekin bedeli tahsil edilir. Tahsilat başarısız olursa çek de kesilmez.
  - Satılmış çekin iptali parayı kendiliğinden iade etmez; iade kasada ayrıca yapılır.
  - **907 yükümlülüğünün kapanması:** çekle alınan ödeme (çek ödeme kodu) yükümlülüğü kapatır; muhasebe aktarımında 907 alacak, çek
    ödeme kodu borç tarafında eşleşir. Süresi dolan, iptal edilen ya da kısmen kullanılıp kalanı yanan çekin karşılığı 907'de kalır;
    RS PMS bunu kendiliğinden gelire aktarmaz (Suite8 gibi). Muhasebe dönem sonunda Kasa → Hediye Çekleri listesindeki "süresi doldu" /
    "iptal" / kullanılan − tutar farkına göre elle düzeltir.
- Liste numara ya da alıcı adıyla aranır, duruma göre süzülür: etkin, kullanıldı, süresi doldu, iptal.
- **İptal:** yalnız etkin çekte ve nedenle yapılır, denetim kaydına yazılır.

### Kullanım (folyo ödemesi)

- Folyoda çek türünün ödeme kodu seçilince **Çek no** alanı açılır; numara zorunludur.
- Kontroller:
  - Çek bulunmalı ve seçilen ödeme koduna ait olmalı.
  - Etkin olmalı; son geçerlilik iş gününden önce olmamalı.
  - Ödemenin para birimi çekinkiyle aynı olmalı.
  - Tutar çek tutarını aşmamalı.
- Çek tek kullanımlıktır: ödeme kaydıyla birlikte "kullanıldı" olur; kullanılan tutar, zaman ve kullanıcı saklanır.
  Çekten küçük ödemede kalan tutar yanar (Suite8 gibi).
- Ödeme kaydı ters kayıtla çevrilirse çek yeniden etkin olur. Bu, başka pencereye aktarılmış kopyanın çevrilmesi için de geçerlidir.

## 5. İndirim kodları (Suite8 Rebate)

Rezervasyona bağlanan indirim kodu, rezervasyona harcama yazılırken indirim kaydını kendiliğinden yazar
(ör. konaklamada %10, minibarda kayıt başı 30, havuz girişi 3 kez ücretsiz).

### Tanım (Ayarlar → İndirim Kodları, `/settings/rebate-codes`, yetki `setup.rebate`)

- Kod alanları: kod, ad, etkin. Rezervasyona bağlı ya da indirim kaydı olan kod silinmez, pasif yapılır.
  Pasif kod yeni harcamalara indirim yazmaz.
- Kural alanları:
  - Kapsam: **harcama kodu** ya da **kod grubu**, ikisi birlikte seçilemez. Yalnız gelir (revenue) kodları seçilir.
  - Tür ve değer:
    - **Yüzde**: 0–100 arası.
    - **Kayıt başı tutar**: harcamayı geçmez.
    - **Ücretsiz (adet)**: rezervasyonun ilk N kaydı tamamen indirilir.
  - **İndirim kodu**: indirimin yazılacağı kod. "Otomatik" seçilirse harcama kodunun düzeltme (Adjustment) kodu kullanılır
    (ör. 100 → 102 DISC Room), yoksa harcama kodunun kendisi.
  - Kapsam olarak indirim kodunun kendisi (ya da kuralın indirim kodu) seçilemez. Aynı indirim kodunda aynı harcama kodu / grubu
    için ikinci kural reddedilir.
- Bir harcamaya koda özel kural grup kuralından önce uygulanır. Birden çok kod bağlıysa ilk bağlanan eşleşen kod uygulanır.
  Bir harcamaya tek indirim yazılır.

### Rezervasyona bağlama (kart → Fixed Charges sekmesi → İndirim kodları, yetki `reservations.edit`)

- Kod ve "Uygula" seçilir:
  - **Açık kayıtlara da**: rezervasyonun faturalanmamış, çevrilmemiş, indirimsiz harcamalarına hemen indirim yazılır
    (yalnız açık folyolarda).
  - **Yalnız yeni kayıtlara**: yalnız bağlandıktan sonraki harcamalar indirim alır.
- Aynı kod bir rezervasyona iki kez bağlanmaz. İptal, no-show ve çıkış yapmış rezervasyona bağlanmaz.
- Kodu kaldırmak yazılmış indirimleri silmez; gerekirse indirim kaydı kasada düzeltilir.

### Kayıt

- İndirim, harcamanın düştüğü folyoya (routing sonrası pencere) eksi tutarla yazılır:
  `kind = discount`, `discount_of_id` = harcama, `rebate_code_id` = indirim kodu. İndirim için ayrıca routing uygulanmaz.
- Vergi indirim kodunun kendi vergi tanımıyla hesaplanır. Muafiyet kapsamındaki kodda vergi yazılmaz.
- İndirim kodlarının (is_discount) kendisine, ödemelere ve iç kodlara indirim yazılmaz.
- Harcama ters kayıtla çevrilince faturalanmamış indirimi de çevrilir. Ücretsiz adet indirimi çevrilince hak geri verilir
  (indirim başka pencereye aktarılmış olsa da: hak aktarım zincirinin aslından bulunur).
- Harcama başka pencereye / folyoya **aktarılınca** bağlı indirimi de onunla gider (`PostingService::transfer`): indirim harcamayla
  aynı folyodaysa, çevrilmemiş ve faturalanmamışsa. İndirim ayrıca başka yere aktarılabilir. Bakiyeli çıkışta hesaba aktarımda
  harcamayla taşınan indirim ikinci kez aktarılmaz. Taşınan indirimin kopyası (`discount_of_id`) yeni harcama kopyasına bağlanır;
  indirim sonradan ayrıca aktarılsa da bağ korunur, harcama kopyası ters kayıtla çevrilince indirimi de çevrilir.
  Kopya indirim kodunu (`rebate_code_id`) ve notunu (ücretsiz adet) taşır; raporlar ve "zaten indirimli" iletisi kodu kopyadan okur.
- Bir harcamaya tek indirim (HATA-86): "zaten indirimli" denetimi aktarım zincirini izler. Aktarılan kopya için aslının (ve ara
  kopyaların) indirimi aranır; indirim de aktarıldıysa aktarılan kopyası sayılır. Ters kayıtla çevrilmiş indirim sayılmaz.
  "Hemen" bağlanan kodda atlanan kayıtlar iletide, indirimi gerçekten yazan kodla gösterilir.

### Varsayılan yetkiler (ModuleDefaultsSeeder)

- `setup.rebate`: SUP, IT1, ACC, FOM.
- Rezervasyona bağlama mevcut `reservations.edit` yetkisiyle yapılır.

## 6. Kredi limiti (Suite8 Credit Limit) — SORU-19 / 2

Tek kaynak `App\Domain\Cashiering\Services\CreditLimitService`. Kasadaki kayıt uyarısı, aşım listesi ve gece denetimi A4 raporu
(Geliştirici 2) bu servisi kullanır.

- **Limit çözümü** (`limit(Folio)`), sırayla (SORU-21, Suite8):
  0. Folyoda ya da rezervasyonda **"Kredi limiti yok"** işareti (`credit_limit_unlimited`) varsa limit yoktur (ör. VIP rezervasyonu
     varsayılan limitten muaf). İşaret yalnız `cashiering.credit_limit_edit` yetkisiyle konur.
  1. Folyonun kendi limiti (PM / FA hesabında hesap ekranından girilir).
  2. Rezervasyonun limiti (`pms_reservations.credit_limit`).
  3. **Genel Ayarlar → Fatura → "Varsayılan kredi limiti"** (`billing.default_credit_limit`; ayarda 0 = otelde varsayılan limit yok). Yalnız
     rezervasyona bağlı folyolara uygulanır.
  - Rezervasyonda / hesapta limit alanı **boş = varsayılan limit**; **0 girilirse "Kredi limiti yok" işareti** konur (limit boşalır).
- **Bakiye kapsamı** (`balance`):
  - Folyo limiti yalnız o folyonun bakiyesine bakar.
  - Rezervasyon limiti ve varsayılan limit, rezervasyonun açık bütün pencerelerinin toplamına bakar (Suite8 gibi rezervasyon bazında).
- `exceeds(Folio, ek tutar)`: kayıt limiti aşıyorsa limit, kaynak, bakiye, kayıt sonrası bakiye ve aşım tutarını döner; aşmıyorsa null.
- `overLimit(tesis)`: limiti aşan açık hesaplar. Rezervasyon kapsamlı limitte rezervasyon başına bir satır döner; satırlar aşım tutarına
  göre büyükten küçüğe sıralıdır. Kapsam: içeride ya da onaylı rezervasyonlar ve rezervasyonsuz açık hesaplar.
- **Simphony çekleri (SORU-20 / HATA-90):** oda hesabına gelen çek limiti aşıyorsa **reddedilir**; ayrıntı docs/04 §4.3 "Kredi limiti".
  Aynı servis kullanılır (işaret → folyo → rezervasyon → varsayılan limit). Ayar: Genel Ayarlar → Billing → "Simphony: kredi
  limiti aşılırsa çeki reddet" (`billing.pos_reject_over_limit`, varsayılan açık).

### Limiti kim değiştirir (HATA-91)

- Rezervasyon kartındaki ve finansal hesaptaki (PM / FA) kredi limiti yalnız `cashiering.credit_limit_edit` yetkisiyle değişir
  (varsayılan SUP, IT1, FOM, ACC). Yetkisi olmayan kullanıcıya alan salt okunur görünür; sunucu gönderilen değeri yok sayar.
- Boş bırakılırsa varsayılan limit uygulanır; 0 girilirse ya da "Kredi limiti yok" işaretlenirse rezervasyon / hesap limitsiz olur
  (SORU-21). Pozitif tutar girilince işaret kalkar.
- Her değişiklik denetim kaydına yazılır: `credit_limit_changed` (eski / yeni limit ve işaret; rezervasyon ya da folyo).

### Kasada uyarı ve amir onayı

- Elle kayıt (Kasa → folyo "Kayıt" ve Kasa → Toplu Kayıt) yazılmadan önce `assertWithinLimit` ile denetlenir:
  - Yönlendirme (routing) varsa kaydın gideceği folyo denetlenir.
  - Yalnız borç artıran (artı) tutar denetlenir. İndirim, iade ve ödeme denetlenmez.
  - Toplu kayıtta satırlar tek işlemdedir. Aynı hesaba giden satırlar birlikte sayılır; biri aşarsa hiçbiri yazılmaz.
- Aşımda kayıt reddedilir. İleti limiti, limitin kaynağını, bakiyeyi, kayıt sonrası bakiyeyi ve aşımı gösterir.
- `cashiering.credit_override` yetkisi olan kullanıcıya (SUP, IT1, FOM, ACC) formda "Amir onayı" kutusu ve neden alanı çıkar:
  - Neden zorunludur.
  - Onaylanan kayıt yazılır. Denetim kaydı `credit_limit_override` (folyo) aşım ayrıntısını, kullanıcıyı ve nedeni taşır.
    Yönlendirme hedefi pencere henüz açılmamışsa denetim pencereyi açmaz (red boş pencere bırakmaz); onay kaydı rezervasyona
    (`window` ile) yazılır, pencereyi onaylanan kayıt açar.
  - Yetkisizin gönderdiği onay işareti yok sayılır. Ekranda bir amirin onaylaması gerektiği yazar.
- Gece kapanışının oda ücretleri ve sabit ücretler bu denetime girmez (POS çekleri için yukarıdaki Simphony kuralı). Aşan hesaplar listede görünür.

### Pencere aktarımında uyarı

- Kayıt başka pencereye aktarılırken limit denetimi engellemez. Hedef hesap aktarımdan sonra limiti aşıyorsa (ya da aşımı büyüyorsa)
  ekranda uyarı çıkar: hesap, limit kaynağı, limit, bakiye, aşım. Aynı rezervasyon limiti içindeki aktarım toplamı değiştirmediği için
  yalnız folyo limiti olan pencerede ya da başka hesapta uyarı görülür.

### Kasa → Kredi Limiti Aşımları (`/cashier/credit-limits`, yetki `cashiering.billing`)

- `overLimit` listesi gösterilir: oda, misafir (folyoya bağlantı), onay no, folyo, limit kaynağı, limit, bakiye ve aşım.
- En çok aşan üstte. Sayfanın üstünde varsayılan limit yazar.

## 7. Minibar girişi (B4, Suite8 Minibar / Article Posting)

Kat hizmetlerinde oda oda minibar tüketimi. Masaüstü kat hizmetleri ekranında **Minibar** düğmesi; telefon ekranında her oda kartında
**Minibar** düğmesi (`/housekeeping/minibar?room=…`). Yetki `housekeeping.minibar`: SUP, IT1, FOM, HKS, HKT, HKA.
Kod: `MinibarService`, `MinibarController`.

- Ürünler: **Ayarlar → Kod tabloları → Ürünler (minibar)** (`pms_articles`). Kod, ad, ürün grubu, departman kodu (gelir), fiyat, barkod.
  Departman kodu ve fiyat zorunludur.
  - Minibar listesinde etkin ürünlerden ürün grubu **MIN** olanlar ya da departman kodunun gelir türü minibar olanlar çıkar.
  - Aynı liste santralin minibar kaydında (FIAS `PS` / `MA` ürün kodu) kullanılır (docs/16).
- Kayıt: ürünün departman koduyla, fiyat × adet. Açıklama "Minibar <ürün>", `source = minibar`, referans "MB <oda> <ürün>".
  Rezervasyon denetimine `minibar_posted` yazılır (oda, folyo, tutar, kalemler).
- Hedef:
  - **Dolu oda:** içerideki misafirin 1. penceresi. Rezervasyonda oda ücreti izni kapalıysa yazılmaz (santraldeki gibi).
  - **Bugün çıkış yapmış oda (geç ücret / late charge):** Suite8'deki gibi rezervasyon yeniden açılmaz.
    - Ücret misafir adına açılan bir passer-by hesabına yazılır: ad "Geç ücret <oda> — <misafir>", ödeyen profil misafir.
    - Aynı gün aynı misafir için açık geç ücret hesabı varsa ona eklenir. Ön büro hesabı tahsil edip kapatır.
    - Denetim kaydı `minibar_late_charge`.
    - Çıkışı geri almak (`front_office.undo_checkout`) ayrı bir ön büro işlemidir; minibar girişi bunu yapmaz.
  - **Boş oda** (ya da çıkışı önceki günlerde yapılmış): yazılmaz.
- Santral kaydıyla çakışma: aynı oda, aynı iş günü ve aynı ürün için santralden yazılmış (çevrilmemiş) kayıt varsa giriş durur.
  Ekranda santral kayıtları listelenir; kullanıcı "Kontrol ettim, ayrı tüketim" kutusunu işaretlerse yazılır. Santralde olmayan ürünler
  onay gerektirmez.
- Çift gönderim: form belirteci + ürün kaydın idempotency anahtarıdır. Aynı form ikinci kez gönderilirse yeni kayıt atılmaz.

## 8. Folyo pencere tipleri (Suite8 Billing Window Types) — SORU-19 / 6

Varsayılan (Suite8): otelin ayrı kararı yoksa aşağıdaki dört tip açılır; Ayarlar → Kod tabloları → **Pencere tipleri**'nden değiştirilir.

| Kod | Ad | Pencere | Ödeyen |
|---|---|---|---|
| GST | Misafir | 1 | Misafir |
| CMP | Şirket | 2 | Rezervasyonun şirketi (yoksa misafir) |
| EXT | Ekstra | 3 | Misafir |
| AGT | Acente | 4 | Rezervasyonun acentesi (yoksa misafir) |

- Tablo `pms_window_types`: kod, ad, `window` (varsayılan pencere numarası), `payee` (guest / company / travel_agent).
- Rezervasyon penceresi açılınca (`FolioService::window`, girişte 1. pencere) numarasına göre tipi `pms_folios.window_type_id`'ye bağlanır;
  ödeyen tipten gelir. Açılmış pencerenin ödeyeni sonradan değişmez (tip değişikliği yalnız yeni pencereleri etkiler).
- Migration: tipler her tesise eklenir (aynı kod ya da aynı pencere numarası varsa eklenmez); açık rezervasyon pencerelerine numarasına
  göre tip bağlanır, ödeyenlerine dokunulmaz. Kurulum verisinde `ModuleDefaultsSeeder` aynı varsayılanları ekler.
- Kasa: pencere sekmelerinde ve "pencereye aktar" listesinde tip adı görünür. Rezervasyon kartı → Yönlendirme: hedef pencere tip adıyla
  seçilir (ör. "2. pencere · Şirket"); fatura talimatları (ör. HB = 130, 110, 100) bu pencerelere yönlendirilir.
- Ad dili (düşük m): kod tabloları otelin girdiği adla tek dillidir. Sistemin kurduğu dört tip (GST, CMP, EXT, AGT) adı değiştirilmediyse
  ekranda kullanıcının dilinde görünür (`pms.billing.window_types`: Misafir / Guest, Şirket / Company …); otel adı değiştirirse o ad.

## 9. Ön fatura (Suite8 Advance Bill) — SORU-19 / 4

Varsayılan (Suite8; otel kararı gelene kadar). Kasa → misafir folyosu → **Ön fatura (Advance Bill)** (içerideki misafir; izin
`cashiering.billing` + `cashiering.post`). `AdvanceBillService`.

- Bugünden çıkışa kadar yazılmamış bütün gecelerin oda + pansiyon ücreti **şimdi** yazılır. Hesap gece kapanışıyla aynıdır
  (`NightAuditService::postNight`: yönlendirme, Multiboard pansiyonu, HATA-93 oranlaması, promosyonlu gece fiyatı). Kayıtların kaynağı
  `advance_bill`, iş günü bugündür (gelir bugünün raporuna girer), `stay_date` gecenin tarihidir. Gece "posted" olur; gece kapanışı onu
  bir daha yazmaz. Ücretsiz / house use geceler ön faturaya girmez (gece kapanışı işler). Denetim `advance_bill` (gece sayısı, tutar,
  tarih aralığı). İletideki ve denetimdeki tutar yazılan toplamdır: oda fiyatı + fiyata dahil olmayan pansiyon ve ek paketler (Düşük a).
- Fatura kasa ekranından her zamanki gibi kesilir (ön fatura = bu kayıtların faturası). Proforma (bilgi faturası, docs/22) ayrıdır: mali
  belge değildir, kayıt yazmaz.
- **Erken çıkış** (kartta çıkış tarihi öne çekilir): kalınmayacak gecelerin ön fatura kayıtları geri alınır.
  - Faturalanmamış kayıt ters kayıtla çevrilir (bağlı indirim de, docs/20 §5); aktarılmışsa hedef folyodaki kopyası çevrilir.
  - Faturalanmış kayıt değiştirilemez: aynı departman koduyla eksi **düzeltme** satırı (`kind = adjustment`, kaynak `advance_bill`) yazılır;
    kesilmiş fatura değişmez, düzeltme sonraki faturada / iade faturasında (Credit Bill) görünür.
  - Kısmi düzeltilmiş (Adjust) kayıt **neti kadar** geri alınır (FD-8): faturasızsa düzeltmeler ve kayıt çevrilir, faturalıysa kalan net
    tutar kadar düzeltme satırı yazılır (vergi ve döviz aslıyla orantılı). Düzeltme satırı kayda bağlıdır: gece yeniden ön faturalanıp yine
    çözülürse eski kayıt ikinci kez geri verilmez.
  - Gecenin paket satırıyla açılan **harcama hakkı** da kalkar (FD-7, `AllowanceService::revoke`, durum `revoked`): kullanılmayan kısım için
    yazılmış alacak geri alınır, kullanılmış kısım harcamanın koduyla misafire yazılır. Paket satırı folyoda elle düzeltilince de aynısı olur.
  - Folyoda oluşan alacak kasadan iade edilir. Denetim `advance_bill_released` (gece, çevrilen, düzeltilen tutar).
  - Mali kayıtlar değişmez ve geceye bağlı kalır: gece silinmez, **iptal** edilir; aynı tarih yeniden konaklamaya girerse (uzatma) o
    satır yeniden kullanılır ve gece kapanışı ya da yeni ön fatura onu yazar.
- Doğrudan erken check-out: ön faturalı gece varsa ve geri alınca folyo bakiyesi sıfır değilse çıkış durur, "önce kartta çıkış tarihini
  bugüne çekin, folyoyu kapatın (alacak varsa iade), sonra çıkış yapın" der (çıkış ödeme istemeden alacağı kapatamaz).
- Çıkışın geri alınması (Reinstate Departed Guest) iptal edilen geceleri açar; o geceler gece kapanışıyla yazılır.
- **Ön faturadan sonra fiyat değişikliği:** kartta kişi sayısı, fiyat kodu, oda tipi ya da elle fiyat değişirse yazılmış (ön faturalı)
  gecelerin tutarı değişmez (mali kayıt); yalnız yazılmamış geceler yeniden fiyatlanır. Kayıt iletisi "N gece ön faturalı; tutar
  değişmedi, gerekirse düzeltme yapın" uyarısını ekler; fark kasadan düzeltme (Adjust) ya da ek kayıtla işlenir.
- **İptal (geri alınmış) gece sayılmaz (HATA-102):** etkin rezervasyonda kalan "cancelled" gece doluluk, müsaitlik (envanter), oda
  ataması, raporlar, panolar, pansiyon tahmini ve ceza hesabına girmez; geri alınırken odası boşaltılır. Gece satırı okuyan her sorgu
  `status <> 'cancelled'` koşulu (`Reservation::activeNights()`, `ReservationNight::active()`) taşır; `tests/Unit/ActiveNightsGuardTest`
  koşulsuz yeni sorguyu yakalar (bilinçli istisna `nights:all` notuyla). Eski veride geçiş `2026_12_21_220000_hata102_released_nights_inventory`
  odaları boşaltır ve envanteri yeniden hesaplar.
- **Ters kayıtlı gece silinmez (HATA-101):** gece yeniden kurulurken (tarih, kişi, fiyat kodu değişikliği; iptalden geri alma) mali
  kaydı bağlı gece silinmez, iptal edilir ve aynı tarih yeniden kullanılır (`ReservationService::dropNights`). Kısalt → uzat ve çıkışı
  geri alma sonrası kart düzenlenebilir.

## 10. Aktarım (Suite8 Transfer)

Kasa ekranında **Transfer** (Alt+T, yetki `cashiering.post`): seçili satır ve işaret kutusuyla işaretlenen kayıtlar aynı anda aktarılır.
Hedef: aynı rezervasyonun penceresi ya da "Aktarım hedefi" ile başka hesap:

- **Oda no:** odadaki içerideki rezervasyonun 1. penceresi. Odada birden çok içerideki rezervasyon varsa onay no istenir.
- **Onay no:** içerideki rezervasyonun 1. penceresi.
- **FA no:** açık finansal hesap (PM / passer-by / grup ana hesabı); "no post" işaretli hesaba aktarılmaz.

Finansal hesabın ekranından da aynı şekilde aktarılır (pencere seçimi yok). Kaynakta ters kayıt, hedefte ilk sahip bilgisiyle yeni kayıt
yazılır; bağlı indirim harcamayla taşınır (§5). Hedef kredi limitini aşarsa aktarım yapılır, uyarı gösterilir. Her aktarım kaynağın
denetim kaydına yazılır (`postings_transferred`: hedef folyo, kayıtlar, adet, tutar). Faturalanmış ya da çevrilmiş kayıt aktarılmaz.

## 11. Bölme (Suite8 Split)

Kasa ekranında **Böl** (Alt+B, yetki `cashiering.post`): seçili harcama ya da paid-out kaydı ikiye bölünür.

- **Tutar:** ilk parçanın tutarı yazılır (virgüllü girilebilir); kalan ikinci parça olur.
- **Yüzde:** ilk parça tutarın yüzdesi (0–100 arası, uçlar hariç).
- **Adet:** adedi 1'den büyük kayıtta ilk parçanın adedi (tam sayı, adetten küçük); tutar adetle orantılıdır.

Asıl kayıt `split` türünde ters kayıtla kapanır, aynı kod ve aynı pencereye iki parça yazılır. Vergi oranı korunur: ilk parçanın vergisi
aslının vergi satırlarından oranla hesaplanır, ikinci parça kalanı alır; böylece tutar, net, vergi ve vergi satırları toplamı aslına
kuruşu kuruşuna eşittir. Döviz tutarı, kaynak, açıklama, gece, satış noktası, segment, paket, ilk sahip bilgileri parçalara geçer. Bağlı
indirim (§5) aynı oranla bölünür ve her parçası kendi harcama parçasına bağlanır. Faturalanmış, çevrilmiş ya da ters kayıt bölünmez.
Bölünen parçalar Transfer (§10) ile başka pencereye / hesaba aktarılabilir. Denetim kaydı `posting_split` (tür, değer, parçalar, tutarlar).

## 12. Kısmi düzeltme (Suite8 Adjust)

Kasa ekranında **Kısmi düzelt** (Alt+J, ayrı yetki `cashiering.adjust`; varsayılan SUP, IT1, FOM, FOS, ACC, AUD): seçili harcama ya da
paid-out kaydının bir kısmı düzeltilir. Düzeltme tutarı ve **düzeltme nedeni zorunludur**; not isteğe bağlı, nedende "not zorunlu"
işaretliyse zorunlu.

- Aynı kod ve aynı pencereye eksi kayıt (`kind adjustment`) yazılır, düzelttiği kayda `adjustment_of_id` ile bağlanır; asıl kayıt
  çevrilmez. Vergi aslının vergi satırlarından oranla hesaplanır (oran korunur).
- Düzeltmeler toplamı kaydın tutarını aşamaz; kayıt başka pencereye / hesaba aktarıldıysa sınır aktarım zinciri boyunca sayılır.
- Kayıt aktarılınca düzeltmeleri de (hangi pencerede olurlarsa olsunlar) onunla birlikte gider: hedefte net tutar kalır; vergi, döviz ve neden
  aynen taşınır. Düzeltmelerden biri faturalıysa kayıt aktarılmaz: önce o fatura iptal edilir.
- Kısmi düzeltmesi olan kayıt ters çevrilmez ve bölünmez: önce düzeltmeler çevrilir (düzeltme kaydı Düzeltme ile çevrilebilir).
- Faturalı, çevrilmiş ya da ters kayıt düzeltilmez; bağlı indirim (§5) değişmez.
- Ters kayıtta (Düzeltme, Alt+R) da neden seçilebilir (isteğe bağlı).
- Neden kodları: Kod tabloları → Neden kodları, kategori **Düzeltme** (`correction`). Varsayılan (Suite8): PRICE fiyat hatası, POST
  hatalı kayıt, COMP şikâyet telafisi, GOOD jest, OTHER diğer.
- Denetim kaydı `posting_adjusted`. Rapor: Raporlar → Kasa / Finans → **Düzeltmeler** (docs/10 FI10), gece kapanışı paketinde.

## 13. Döviz folyo, fatura ve kur farkı (Suite8 folio currency / Exchange Difference)

- **Döviz fiyatlı gece:** fiyat kodunun dövizi otel para biriminden farklıysa gecenin tutarı o dövizdedir. Gece kapanışı (ve ön fatura)
  tutarı rezervasyonun **sözleşme kuruyla** (§14; sözleşme gününün fiyat kodu kuru, Ratecode Rate; boşsa folyo kuru) otel para birimine
  çevirir; kayıt döviz tutarını ve kuru taşır, gece kullanılan kuru saklar. Kur hiç girilmemişse kapanış oda ücreti adımından önce durur (hiçbir oda ücreti
  yazılmaz); kur girilip kapanış yeniden çalıştırılır. Pansiyon satırları da aynı kurla çevrilir.
- **Kur farkı (kod 550):** dövizle ödeme sonrası folyonun bütün açık kayıtları aynı dövizde yazılmışsa, döviz bakiyesi sıfırlandığı hâlde
  otel para birimi bakiyesi kalıyorsa fark tesisin kur farkı koduyla (`exchange_diff_transaction_code_id`, Rocks: 550, vergisiz)
  otomatik yazılır (`kind = exchange_difference`, döviz tutarı 0, routing ve rebate uygulanmaz). Kod tanımlı değilse yazılmaz.
  Varsayılan (Suite8): otomatik.
- **Folyo dövizde:** Folyo ekranında "Dövizde bas" — tutarların yanında döviz karşılığı (aynı dövizde yazılmış kaydın kendi döviz tutarı,
  diğerleri günün folyo kuruyla), döviz bakiyesi ve kur satırı. Varsayılan seçim rezervasyonun dövizi.
- **Fatura dövizde:** fatura penceresinde "Basım dövizi". Tutarlar (KDV, A/R, raporlar) otel para biriminde kalır; fatura basım dövizini
  ve **kesildiği günün folyo kurunu** saklar (`pms_invoices.print_currency_code`, `print_exchange_rate`), basımda satırların ve toplamın
  döviz karşılığı ile "Kur: 1 EUR = … TRY (tarih)" yazılır. Folyo basımı gibi, basım dövizinde yazılmış kaydın satırı **kendi döviz
  tutarını** gösterir (100 EUR gece 100,00 EUR; fatura günü kuruyla yeniden çevrilmez), diğer satırlar fatura kuruyla; döviz toplamı
  satırların toplamıdır (HATA-121). **Kur farkı (550) faturaya girmez** (satış değildir, yalnız folyoda kalır); faturadaki "Ödenen" kur
  farkı düşülerek yazılır, toplam ile ödenen tutarlı kalır. Varsayılan (Suite8). Kur sonradan değişse de fatura kendi kuruyla basılır; iade faturası aslının
  dövizini ve kurunu taşır. Varsayılan (Suite8): otel para birimi; döviz fiyatlı rezervasyonda rezervasyonun dövizi önerilir.

## 14. Yönlendirme kuralı (Suite8 Routing / Billing Instruction) — FD-2

Tek kural `PostingService::routedFolio`: elle kayıt, Simphony, gece kapanışı, ön fatura ve günübirlik çıkış aynı yerden sorar.

- Kural yalnız kapsadığı kodu taşır: departman kodu, kod grubu ya da fatura talimatının kodları (`*` = hepsi). Birden çok kural uyarsa en son
  eklenen geçerlidir. Kodu olmayan fatura talimatı hiçbir kaydı taşımaz.
- Gece satırlarında (oda, pansiyon, ek paket) her satır kendi koduyla ve **gecenin tarihine** göre yönlenir. Hedef pencere, başka rezervasyon
  ya da finansal hesap olabilir.
- Kapsamı boş kural (kod, grup ve talimat yok — grup ana hesabı) yalnız gece satırlarının tamamını taşır; ekstralar misafirde kalır.
- Hedef hesap kapalıysa kural atlanır, kayıt misafirin 1. penceresinde kalır.
- Paketin harcama hakkı her durumda gecenin misafirine açılır (FD-15); kullanılmayan `credit` hakkın alacağı ücretin yazıldığı folyoya gider.

## 15. Vergi hariç departman kodu (FD-9)

Departman kodunda "Tutar vergi dahil girilir" kapalıysa girilen fiyat vergisizdir: folyoya **net + vergi** yazılır (önceden yalnız net yazılıyor,
vergi hiç tahsil edilmiyordu). Folyo bakiyesi, fatura toplamı, günlük gelir ve vergi raporu aynı toplamı verir; kredi limiti de vergili tutarla
denetlenir. Elle kayıt, gece ücreti, paket, sabit ücret, minibar ve santral ücreti bu kurala uyar; döviz tutarı aynı oranda büyür. Muaf folyoda
vergi eklenmez.

Tutarı zaten vergili toplam olan kayıtlarda (`amount_is_gross`) vergi içinden ayrılır, tutar değişmez: Simphony çeki, indirim (Rebate), harcama
hakkı kayıtları, hediye çeki satışı, güvence depozitosu kesintisi, kur farkı, Fidelio devir bakiyesi. Önceden yazılmış kayıtlar değişmez.

## 16. Kapalı departman kodları, ikinci fatura, hesap kapatma (FD-12, FD-14, FD-16)

- **Kapalı bayrakları** (departman kodu kartı) yalnız listede değil sunucuda da uygulanır: *Ödemelerde* folyo tahsilatı, cari tahsilat ve
  hediye çeki satışı; *Cari hesapta* cari tahsilat; *Folyoda* elle masraf; *Ön kayıtta* henüz giriş yapmamış rezervasyonun folyosuna elle masraf ve
  tahsilat. Otomatik kayıtları (gece kapanışı, POS) etkilemez.
- **İkinci fatura:** folyonun ödemeleri önce daha önce kesilmiş (iade edilmemiş) faturalara sayılır; yeni faturanın "ödenen" tutarı kalandır.
- **Hesap kapatma ve çıkış:** folyo kilitlenir, bakiye kilit altında yeniden okunur; o sırada yazılan masraf kapalı folyoda kalmaz.
- **Aktarılan / bölünen kayıt izlenir:** ön fatura çözülürken ve iptal / no-show cezası aranırken kaydın bugünkü hali kullanılır — aktarılmış
  kopya ve bölünmüş parçalar, her sırayla (`Posting::lineage`).
- **Ücreti yazılmamış geceler** (gece kapanışı kontrolü) rezervasyon numarası, gece ve elle yazılacak tutarla yazar: "30.11.2026: 4.100,00 TRY
  (100,00 EUR)"; kapanışın kaydında da kalır. Ücretsiz ve house use geceler listelenmez. Tutar oda, pansiyon ve ek paketlerin vergi dahil toplamıdır.
  Fidelio'dan gelen rezervasyonun geçişten önceki (RS PMS'in ilk kendi günü, `FidelioCompletion::firstOwnDay`) geceleri listelenmez:
  ücretini Fidelio yazdı, bakiye 879 ile devredildi (SORU-46). Kaç gecenin bu nedenle atlandığı kontrolün altında yazar. RS PMS'in kendi
  rezervasyonları ve geçişten sonraki geceler eskisi gibi listelenir.

## 14. Sözleşme kuru ve kur yenileme (Suite8 Reservation 2 → Exchange rates)

Kaynak: Setup.txt 25230–25290 (fiyat kodu), 17280–17345 (Genel ayarlar → Reservation 2, "default values"). Kod: `ContractExchangeRate`.
Kılavuz kapsamı "rates, packages and fixed charges": dövizli fiyat kodu gecesi, paket elemanının kendi dövizi ve dövizli sabit ücret bu kuralla
çevrilir.

**Tek kural.** Gece kapanışı, proforma / ön fatura, paket çevrimi, iptal / no-show cezası, depozito talebi, ödeme provizyonu önerisi,
gelir raporları (ReportBuilder), tahmin ve günlük doluluk, House Status, oda yönetimi ve profil istatistikleri aynı kuralı kullanır
(PHP: `ContractExchangeRate::rate`, SQL: `nightSql` / `stayRateSql`). Bir gecenin kuru:

1. Yazılmış gece: saklanan kuru. Geçmiş asla değişmez.
2. Rezervasyonda sözleşme günü yok ve gecenin aktarılmış kuru var (Fidelio `EXCHANGERATE`): o kur; uydurulmaz. Geceler arasında Fidelio'da
   kur değişmişse her gece kendi kuruyla (veri bunu zaten gösterir). Gecenin kendi kuru yoksa (RS PMS'te uzatılan, öne alınan, yeniden
   kurulan ya da fiyatı değişen gece) aynı dövizde rezervasyonun bu geceden önceki son kurlu gecesinin, o da yoksa sonraki ilk kurlu
   gecesinin kuru: Suite8'de kur rezervasyonundur. İçerideki ve gelmemiş rezervasyonda aynı. Yöntem **No contracted rate** ise aktarılmış
   kur da kullanılmaz (kılavuz: "does not look at contracted exchange rates on the reservation"), gecenin gününün kuru geçerlidir.
3. Değilse sözleşme gününün fiyat kodu kuru (o gün yoksa öncesindeki son kur). Sözleşme günü yoksa gecenin gününün kuru.
   **Varsayılan:** sözleşme gününde ya da öncesinde hiç kur girilmemişse gecenin gününün kuru.

Sözleşme kuru o günün kurudur, ayrı bir tutar olarak saklanmaz: geçmiş günün kuru gece kapanışından sonra değişmez; günün kuru kapanışa
dek düzeltilirse sözleşmesi bugün olan rezervasyonlar düzeltilmiş kuru kullanır (kılavuz: "refresh ... each time an exchange rate is
changed"). Bütün dövizler (gecenin dövizi, paket elemanının dövizi) aynı günün kuruyla çevrilir.

**Paket elemanının dövizi fiyat kodununkinden farklıysa** (`ContractExchangeRate::elementRate`; dahil ve ek paket): sözleşme gününün kuru.
Fidelio'dan aktarılmış içerideki misafirde sözleşme günü yoktur ve aktarılan kur yalnız gecenin dövizinindir; elemanın dövizi giriş
gününün kuruyla çevrilir. Fiyatı otel parasında, paketi dövizli kayıtta da yenileme yöntemi çalışır.

**Ayarlar (sıra: rezervasyon > fiyat kodu > genel ayar).**

| Düzey | Girişte yenile | Yöntem / değer / gün |
|---|---|---|
| Rezervasyon seçenekleri → Kur (`GlobalSettings` grubu `exchange`) | `refresh_at_check_in` — yeni fiyat kodunun varsayılanı | `refresh_method`, `refresh_value`, `refresh_day` |
| Fiyat kodu (Ayarlar → Fiyat kodları → Döviz kuru) | `refresh_exchange_at_checkin` | `fx_refresh_method` (boş = genel ayar), `fx_refresh_value`, `fx_refresh_day` |
| Rezervasyon kartı → Gece fiyatları → Döviz kuru (yetki `reservations.rate_override`, denetim `fx_refresh_changed`) | `fx_refresh_at_check_in` (boş = fiyat kodu) | `fx_refresh_method` (boş = fiyat kodu / genel ayar) … |

Otelin Fidelio ayarı (24.12.2026): girişte yenile **açık**, yöntem **Not automatic**. Göç `2026_12_31_160000_contract_exchange_rate`
canlıda kaydedilmiş genel ayarı buna getirir (denetim kaydı, kaynak `migration`).

Yöntemler (gece kapanışı, oda ücretinden önce; o gecenin ücreti yeni kurla — **Varsayılan**): Not automatic (yenilenmez), Monthly
(girişin ayın günü, ay kısaysa ayın son günü), Day of month (VALUE; ay kısaysa son gün), Day of week (DAY, ISO 1 = pazartesi), X days
after arrival (**Varsayılan:** girişten her VALUE günde bir; kılavuz yalnız "VALUE gün" der), No contracted rate (sözleşme yok: her gece
kendi gününün kuru — eski RS PMS davranışı). "First change in month" Suite8'de de uygulanmamış, alınmadı. Yöntem günü giriş günü değildir.
Değer / gün yönteme uymuyorsa (ör. Day of month için 0) yenileme olmaz; üç ekran da (Rezervasyon seçenekleri → Kur, fiyat kodu, kart)
1–31 / 1–365 / 1–7 ister, yönteme ait olmayan değer boşaltılır.

**Sözleşme günü (`pms_reservations.fx_contract_date`) yaşam döngüsü.**

- Kayıtta iş günü. Girişten önce (proforma, depozito, ceza, tahmin) rezervasyonun kayıt günü kuru: sürüm notu 8.9.5.0, TT 18069, kurun
  kayıtta rezervasyona yazıldığını ve giriş günü yenilendiğini örnekle anlatır.
- Girişte: yenile açıksa giriş günü (denetim `fx_contract_refreshed`). Kapalıysa kayıttaki kalır; sözleşme yoksa ve aktarılmış kur da
  yoksa giriş günü (iptal edilmiş, proforma "cancelled" gecede kalmış kur aktarılmış kur sayılmaz). Fidelio eşitlemesiyle gelen girişte
  dokunulmaz.
- **Varsayılan:** girişin geri alınması günü değiştirmez (yeniden girişte ayara göre yeniden yenilenir); konaklama içinde döviz ya da fiyat
  kodu değişince gün aynı kalır, yeni dövizin o günkü kuru kullanılır.
- Göçte: RS PMS'te açılmış içerideki rezervasyonun günü girişinin iş günü; gelmemiş olanınki boş (girişte yazılır, o güne dek günün kuru);
  Fidelio'dan aktarılmış rezervasyonda boş (aktarılmış kur korunur).

**Dövizli sabit ücret** (`pms_fixed_charges.currency_code`, boş = otel para birimi; Reservations.txt 2811, kur türü Cashier.txt 6075). Tutar ×
adet, `ContractExchangeRate::chargeRate` ile çevrilir: paket elemanıyla aynı kur; aktarılmış rezervasyonda ücret gecenin dövizindeyse gecenin
aktarılmış kuru. Gece kapanışı, proforma, karttaki ek ücretler, yüzdeli depozito, provizyon önerisi ve paylaşım kopyası aynı hesabı
(`FixedChargeService::amounts`) kullanır. Folyoya otel parası yazılır; döviz tutarı ve kur kayıttadır, folyo ve faturada görünür. Yazılmış
gecenin kuru değişmez. Kur yoksa gece kapanışı hiçbir ücret yazmadan durur, proforma dövizi not eder. Uzatılan gecelerde kur aynıdır. RS PMS'te
bloğa ya da toplu eklenen sabit ücret yoktur. Fidelio aktarımı: PROISV görünümlerinde sabit ücret **yok** (docs/fidelio/eslesme.md §10).

**Fiyat kodunun dövizi değişince sor** (`ask_currency_change`, Rezervasyon seçenekleri → Kur; Setup 17334–17344). Kılavuz varsayılan yazmaz: kapalı.
Açıkken kartta ya da blok fiyatıyla bloğa bağlarken fiyat kodu başka dövizli koda geçerse sorulur. Evet: yeni kod uygulanır, sözleşme günü
aynı kalır. Hayır: hiçbir şey kaydedilmez, kart eski kodla döner. Kılavuzun "Answer No aborts rate change operation" alt seçeneği hep açık gibidir:
RS PMS'te rezervasyonun dövizi her zaman fiyat kodununkidir.

**Farklı dövizli paylaşım.** Girişte yalnız kur yenilenir; bölünmüş payların döviz tutarı yeniden hesaplanmaz. Kılavuzda yenileme yalnız kuru
değiştirir ve indirim, fiyat her rezervasyonun kendisindedir (Reservations.txt 7561–7960). 100 EUR'luk oda 40 / 32 kurla 50 EUR + 62,50 USD
bölündüyse, giriş günü kurları 50 / 45 olunca paylar 2.500,00 + 2.812,50 TRY yazılır: TRY toplamı her payın kendi kuruyla değişir. Yeniden
bölmek için kartta *Fiyat bölüşülür* yeniden uygulanır. Kartın "iki kez yazılıyor" uyarısındaki toplam otel parasındadır (kılavuz 7711).

**Kılavuzla karşılaştırma (24.12.2026).** Yer: kılavuz metninin satırı.

| Konu | Kılavuz | RS PMS | Fark |
|---|---|---|---|
| Girişten önceki kur | Sürüm notu 8.9.5.0, TT 18069: kayıttaki kur, giriş günü yenilenir | `fx_contract_date` = kayıt iş günü, girişte giriş günü | Yok |
| Not automatic | Setup 25237–25241: giriş gününün fiyat kodu kuru konaklama boyunca | Aynı; uzatılan gece de | Yok |
| Monthly / Day of month / Day of week | Setup 25242–25260 | `refreshDue` | Yok |
| X days after arrival | "VALUE gün"; bir kez mi, her VALUE günde bir mi yazmıyor | Her VALUE günde bir | Varsayılan |
| First change in month | Suite8'de de uygulanmamış | Yok | Yok |
| No contracted rate | Setup 25261, 17319: rezervasyondaki kura bakılmaz | Günün kuru | **Düzeltildi:** aktarılmış gece kuru kullanılıyordu |
| Kapsam: fiyat, paket, sabit ücret | Setup 17278 | Fiyat, paket, sabit ücret | **Düzeltildi:** aktarılmış misafirde ve otel parası fiyatta dövizli paket; sabit ücrete döviz |
| Ayar sırası | Rezervasyon > fiyat kodu > genel | Aynı | Yok |
| Kur türü | Setup 2034, Quick Keys 3029: Rate Code Rate | `ratecode_rate`, yoksa folyo kuru | Yok |
| Elle yenileme | Düğme anlatılmıyor; rezervasyonda yöntem / gün değişir | Kartta aynı alanlar | Yok |
| Sabit yerel tutar seçenekleri (Constant local amount…, Increase total foreign price…) | TT 18069: iki seçenek | Seçenek yok; otel parasındaki paket hep kesin tutarıyla (iki seçenek de açık gibi) | Otelin seçimi bilinmiyor |
| Lock exchange rate after group split | Setup 17329–17333 | Yok | Bizde yok |
| Ask if new rate code has different currency | Setup 17334 | `ask_currency_change`, hazır değer kapalı | Yok |
| Adults must match: Allow saving / deny check in ve diğer alt seçenekler | Setup 17381 | Yok | Bizde yok |
| Enable monthly exchange rates | Setup 2010, 11785 | Yok | Bizde yok |
| Konaklama içinde fiyat değişikliği, uzatma | "throughout the stay" dışında yazmıyor | Aynı sözleşme günü | Varsayılan |
| İptal cezası, depozito, proforma, onay mektubu | Hangi kur olduğu yazmıyor | Sözleşme kuru | Varsayılan |

Test: `ContractExchangeRateTest` (el hesabı: 100 EUR × 40 = 4.000,00 TRY; günün kuru 44 ile 4.400,00 olurdu), `ForeignPackageContractRateTest`
(EUR fiyat, USD paket; farklı dövizli paylaşım), `ImportedForeignStayTest` (aktarım → kapanış → uzatma → çıkış),
`FixedChargeCurrencyTest`, `CurrencyChangeQuestionTest`.
