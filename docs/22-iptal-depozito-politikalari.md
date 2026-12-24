# 22. İptal ve depozito politikaları (Suite8 Cancellation Policy / Deposit Rules) — SORU-19 / 1

Suite8'de fiyat koduna bir iptal politikası ve bir depozito politikası bağlanır. Rezervasyon kaydedilince depozito talepleri açılır;
iptal ekranında ceza hesaplanıp gösterilir ve kullanıcı onaylarsa folyoya yazılır. RS PMS aynı akışı izler.

## Tanım (Ayarlar → İptal ve Depozito Politikaları, `/settings/policies`, yetki `setup.policies`)

- Üç sekme vardır: `?type=cancellation`, `?type=deposit` ve `?type=early_late` (erken geliş / geç ayrılış, aşağıda). Her politikanın kodu ve adı olur; iptal politikasına açıklama da yazılabilir.
- Kurallar politika ekranında eklenir ve silinir. Fiyat koduna, etkinliğe ya da rezervasyona bağlı politika silinmez.
- Fiyat kodu formunda "İptal politikası" ve "Depozito politikası" seçilir (`pms_rate_codes.cancellation_policy_id` / `deposit_policy_id`).
- Rezervasyonun kendi `cancellation_policy_id` alanı doluysa o kullanılır, boşsa fiyat kodununki.
- Tablolar ilk şemadan beri vardı (`pms_cancellation_policies`/`_rules`, `pms_deposit_policies`/`_rules`). Kod tablolarındaki "İptal
  politikaları" girişi yalnız kod ve adı düzenler; kurallar bu ekrandadır.

### İptal kuralı

| Alan | Anlamı |
|---|---|
| Gelişten önce (gün), saat | Son an = geliş − N gün, o saatte. Saat boşsa o günün başıdır (00:00). |
| Ceza | `nights`: ilk N gecenin tutarı. `percent`: konaklama tutarının yüzdesi (en çok 100). `amount`: sabit tutar. |
| No-show da | İşaretliyse kural no-show cezasında da kullanılır. |

- İptal anı = iş günü ve saat. Son anı geçmiş kurallar geçerlidir; birden çok kural geçerliyse son anı en geç olan uygulanır
  (gelişe en yakın kural, genelde en ağırı).
- No-show yalnız "No-show da" işaretli kurallara bakar; onlardan da gelişe en yakın olanı alır.
- Gece tutarı `pms_reservation_nights.amount` değeridir (oda + dahil pansiyon). Bu tutar otel para birimindedir, gece kapanışının
  yazdığı tutarla aynıdır.

### Depozito kuralı

| Alan | Anlamı |
|---|---|
| Son tarih | `on_booking`: iş günü. `days_before_arrival`: geliş − N gün. Geçmişe düşen tarih iş gününe çekilir. |
| Tutar | `nights`: ilk N gecenin tutarı. `percent`: konaklamanın yüzdesi. `amount`: sabit tutar. Para birimi otelinkidir. |

## Depozito talepleri (`DepositPolicyService`)

- `sync()` rezervasyon açılınca ve düzenlenince çağrılır: kart, hızlı rezervasyon, web API, tarih değişikliği ve reinstate.
- Her kural için bir talep açılır (`pms_deposit_requests.deposit_rule_id`).
- Yeniden hesapta yalnız politikadan gelen bekleyen talepler düzeltilir:
  - Ödenmiş talebe dokunulmaz. Kuralın gerektirdiği tutardan ödenmiş kısım (ödenmiş ve kısmi ödenmiş taleplerin `paid_amount` toplamı)
    düşülür, kalan için bekleyen talep açılır ya da güncellenir. Kısmi ödenmiş bekleyen talebin tutarı "ödenen + kalan" olur.
  - Gereken tutar ödenenin altına iner ya da kural kalkarsa kısmi ödenmiş talep silinmez, ödenen kadarıyla "ödendi" kapanır.
  - Elle açılan talebe (kuralı boş) dokunulmaz.
  - Artık gerekmeyen bekleyen talep silinir.
- **Yüzde ve sabit ücretler (Suite8 Add fixed charges to total amount for deposits; varsayılan açık, `deposit_include_fixed_charges`):**
  yüzde kuralı oda tutarı + konaklamanın sabit ücretleri üzerinden hesaplanır. Sabit ücret kaç gece yazılacaksa (bir kez / her gece /
  haftalık, konaklama içinde) o kadar sayılır, adet × tutar, vergi hariç kodda vergi dahil; dövizli ücret ve dövizli oda
  geceleri sözleşme kuruyla çevrilir (kur yoksa bekleyen talep olduğu gibi kalır). Sabit ücret eklenince ve silinince talep yenilenir. "İlk N gece" ve "sabit tutar" kuralları
  değişmez. Sürüm yükseltmede ya da ayar değişince var olan bekleyen talepler toplu değişmez; rezervasyon işlem görünce (tarih, fiyat, sabit
  ücret) yenilenir.
- Değişiklik varsa denetim kaydı `deposit_policy_applied` yazılır. Değişiklik yoksa hiçbir şey yazılmaz.
- Rezervasyon kapanınca (iptal, no-show, çıkış) bekleyen bütün talepler, elle açılmış olanlar da, `cancelled` olur; kısmi ödenmiş olan ödenen
  kadarıyla "ödendi" kapanır.
- Eski PMS aktarımı ve eşitleme (`BookingRules::exempted()`) politika uygulamaz; talepler kaynaktan gelir.
- Ödeme eşleştirmesi (HATA-87, `DepositService::recompute`): rezervasyon folyolarındaki çevrilmemiş depozito ödemelerinin toplamı
  bekleyen / ödenmiş taleplere en erken son tarihten başlayarak dağıtılır. Talep tutarı kadar ödenmişse "ödendi", azsa "bekliyor" kalır
  ve `paid_amount` ödenen kısmı tutar. Rezervasyonun `deposit_required` alanı kalanların toplamıdır. Talep önce aynı dövizle alınan
  ödemeyle (dövizde döviz tutarıyla) karşılanır — önce bütün talepler kendi dövizindeki ödemeyle (TRY ve EUR talebinde EUR ödeme önce EUR
  talebine, son tarihi daha erken TRY talebi olsa da; 1764) —; kalan kısım, kendi dövizindeki taleplerden artan başka döviz depozitosuyla karşılanır (SORU-26, Varsayılan (Suite8)):
  ödemenin otel para birimi karşılığı (kendi kaydının kuru), talep dövizliyse günün folyo kuruyla talebin dövizine çevrilir. Genel ayarlar →
  Billing → `deposit_request_same_currency_only` (varsayılan kapalı) açılırsa yalnız aynı dövizle ödeme sayılır. Elle "ödendi" işaretlenen talep (ödeme kaydı yok) dağıtıma girmez. Depozito ödemesi çevrilince
  dağıtım yeniden yapılır. Denetim: `deposit_paid` / `deposit_partly_paid`. Eski hatalı kayıtlar migration'da gerçek ödemelerden yeniden hesaplandı.
- HATA-96: kapanmış (iptal, no-show, çıkış yapmış) rezervasyonda talep yeniden "bekliyor" olmaz. Yeniden hesaplamada karşılanmayan talep
  ödenen kısmı varsa o tutarla "ödendi", yoksa `cancelled` olur (iptaldeki kuralla aynı). Bu rezervasyonların `deposit_required` alanı hep
  0, vadesi boştur. Migration `2026_12_21_110000` eski veriyi düzeltir (ödenmiş talepler değişmez; yeniden çalıştırılabilir).

## İptal cezası (`CancellationPenaltyService`)

- Navigatörde iptal penceresi açılınca seçili rezervasyonun cezası yüklenir (`GET /reservations/{id}/cancel-penalty`). Pencerede şunlar görünür:
  - politika ve geçerli kural,
  - ceza tutarı,
  - "Cezayı folyoya yaz" kutusu (varsayılan işaretli).
- Ceza 0 ise (politika yok ya da kural geçerli değil) kutu gösterilmez.
- Kutuyu kaldırmak cezayı sıfırlamakla aynı kurala bağlıdır:
  - Yetkisi olmayan kullanıcıda kutu kilitli ve işaretlidir. Sunucu yetkisizden gelen tutarı ve kutu durumunu yok sayar, hesaplanan cezayı yazar.
  - `reservations.cancel_penalty` yetkisi olan kullanıcı tutarı değiştirebilir, 0 yapabilir ya da kutuyu kaldırabilir. Üçünde de neden zorunludur.
  - Ceza bölümü pencerede yüklenmediyse (`penalty_shown` gelmedi) hesaplanan ceza yazılır.
- Ceza iptal anında sunucuda yeniden hesaplanır; istemciden gelen hesaba güvenilmez.
- İptal ve ceza kaydı tek işlemde yapılır: kayıt atılamazsa (kod yok, folyo kapalı) rezervasyon da iptal edilmez.
- Kayıt 1. pencereye gider:
  - Departman kodu Rezervasyon seçenekleri → Politikalar (Genel ayarlar → Billing'de de aynı alan) → "İptal / no-show cezası departman
    kodu" (`billing.penalty_transaction_code`, varsayılan 105). Kod yoksa ilk etkin no-show kodu kullanılır.
  - Seçilebilir kod tek kuralla (`GlobalSettings::codeRule`): etkin, silinmemiş, ödeme / depozito kodu olmayan departman kodu. Liste, sunucu
    doğrulaması ve ceza kaydı aynı kuralı kullanır; uygun olmayan kod listede yoktur, gönderilirse reddedilir. Kayıtlı değer uygun değilse
    ekranda seçili ve uyarılı görünür (sessizce başka kod seçili görünmez). Depozitodan mahsup kodu (`deposit_applied_code`, 905) aynı
    kuralla: etkin ödeme / depozito kodu; iç ödeme departmanı (`ar.internal_payment_department`, 993) ödeme ya da iç (internal) kodu.
  - Kayıt kaynağı `cancellation_penalty` olur. Routing ve indirim kodu uygulanmaz.
- Denetim kayıtları:
  - `cancellation_penalty`: tutar ve kayıt no. Değiştirildiyse hesaplanan tutar ve neden de yazılır.
  - `cancellation_penalty_skipped`: yetkili kullanıcı kutuyu kaldırdıysa. Eski değer hesaplanan tutardır; yeni değerde tutar 0 ve
    kullanıcı adı, notta neden yazılır (kayıt ayrıca user_id taşır). Kutu işaretli kalıp tutar 0 girilirse de kayıt yazılmaz, bu
    denetim kaydı yazılır.
- Web API iptali (`POST /api/v1/reservations/{confirmation}/cancel`) cezayı hesaplar ve her zaman yazar (kutu yok, neden yok).
- **Ceza iki kez yazılmaz (HATA-118):** rezervasyonda geçerli (çevrilmemiş; aktarıldıysa aktarım zinciri boyunca izlenen) iptal ya da no-show
  cezası varsa yeni ceza yazılmaz, denetim kaydı `cancellation_penalty_exists` / `no_show_penalty_exists` (`livePostings`).
- **Geri almada ceza (HATA-118, Varsayılan (Suite8)):** folyoda geçerli ceza olan iptal / no-show rezervasyon geri alınırken önce sorulur
  (navigatörde sarı bant): "Cezayı geri al" varsayılan işaretli; düzeltme nedeni ya da açıklama zorunlu; yetki `cashiering.reverse`.
  Yetkisi olmayan kullanıcıya seçenek gösterilmez, ceza folyoda kalır. Geri alma, düzeltme (ters) kaydıdır; denetim kaydı
  `penalty_reversed_on_reinstate`. Ceza bırakıldıysa sonraki iptal yeni ceza yazmaz.
- **Geri almada iptal numarası:** rezervasyonun iptal numarası temizlenir (yeniden iptalde yeni numara alır); eski numara durum
  geçmişinde geri alma satırının notunda kalır, kartta "Durum geçmişi"nde "(iptal no …)" görünür. Yer yoksa overbooking yetkilisine
  "Yine de kaydet" çıkar.
  Kayıt notu `via api`, denetimde `via: api`. Yanıtta `penalty_amount` döner (docs/11). Kanal (OTA) cezası kanal sözleşmesine göre
  ayrıca işlenir.

## Elle no-show (`ManualNoShow`)

- Navigatörde ve rezervasyon kartında "No-show" (`Alt+H`; `GET` / `POST /reservations/{id}/no-show`, yetki iptaldeki gibi `reservations.edit`).
  Yalnız kesin / opsiyon ve gelişi iş günü ya da öncesi olan rezervasyonda. Gelişi ileride olanda pencere sebebi yazar, onaylanamaz.
- Ücreti her seferinde personel seçer; seçim yapılmadan onaylanamaz:
  - **Yüzde** (0–100, en çok iki ondalık): ilk gecenin ya da toplam konaklamanın yüzdesi. Esas, gece kapanışının yazacağı tutardır
    (`ProformaService::nightTotals`: oda, pansiyon, ek paket, vergi dahil). Dövizli gece kendi gününün kuruyla çevrilir; kur yoksa o esas
    seçilemez. Ücretsiz (complimentary) ve önceden faturalanmış geceler esasa girmez.
  - **Tutar:** otel para biriminde, vergi dahil.
  - **Ücretsiz.**
- Politika (no-show'da da geçerli kural) varsa tutarı dolu gelir. Farklı ücrette neden zorunludur ve `reservations.cancel_penalty` yetkisi aranır;
  yetkisi olmayanda politika tutarı yazılır. Politika yoksa not isteğe bağlıdır. Garantisiz rezervasyona politika uygulanmaz (kapanıştaki kural):
  "Ücretsiz" önerilir, istenirse ücret yazılır.
- Sunucu ücreti kilit altında yeniden hesaplar. Pencere açıldıktan sonra tutar değiştiyse işlem reddedilir; ekrandaki tutar folyodaki tutardır.
- Tek işlemde: durum, geceler, oda (seçeneklerdeki "no-show sonrası oda durumu"), müsaitlik, blok kotası, bekleyen depozito talebi, folyo kaydı
  (1. pencere, no-show kodu, `source = no_show_penalty`; yöntem, yüzde ve esas notta) ve denetim kaydı `manual_no_show`.
- Karar `pms_reservations.no_show_fee_method` sütunundadır: `percent`, `amount`, `free`, `policy` (yetkisizde politika tutarı), `kept` (geri alınan
  rezervasyondan kalan ceza folyoda; ikinci ceza yazılmaz). Dolu olan rezervasyona gece kapanışı ceza yazmaz; ücret sonradan çevrilse de. Kapanışın
  kendi no-show'larında boştur.
- Alınmış depozito iptaldeki gibi folyoda kalır, ücret bakiyeden düşer; kalan, folyodan iade edilir. Folyo ve ödeme açık kalır.
- Geri alma iptaldekiyle aynıdır (yukarıda): ceza sorulur, karar silinir. Gece kapanışı çalışırken ya da no-show adımından sonra yarıdayken elle
  no-show yapılmaz. Canlı eşitleme elle no-show'u ezmez.

## No-show cezası

- Gece denetiminden çağrılacak tek giriş: `NoShowPenalty::apply($reservation, ?$userId): ?Posting` (SORU-19 / 8).
  Durum değişikliği (no_show) gece denetimindedir (Geliştirici 2); bu sınıf yalnız cezayı yazar.
- Hesap: `CancellationPenaltyService::penalty($reservation, noShow: true)`, yani yalnız "no-show'da da geçerli" kurallar. Yazma
  `post($reservation, 'no_show', tutar, tutar)` ile yapılır: hesaplanan tutar, neden gerekmez, 1. pencere, `source = no_show_penalty`.
  Denetim kaydı `no_show_penalty`.
- Tekrar çağrı güvenlidir:
  - Rezervasyonda geçerli no-show cezası varsa yeni kayıt atılmaz. Başka pencereye / hesaba aktarılan ceza aktarım zinciri boyunca
    izlenir ve geçerli sayılır.
  - Düzeltmeyle (ters kayıt) kaldırılmış ceza geçersizdir; sonraki çağrı yeniden yazar.
  - Rezervasyon satırı kilitlenir, aynı anda iki çağrı tek kayıt atar.
- Politika / kural yoksa, tutar 0 ise ya da rezervasyon içeride, çıkmış veya iptal ise hiçbir şey yazılmaz ve null döner.
- Gece kapanışı (Geliştirici 2): no-show adımı rezervasyonları no_show'a çevirdikten sonra o günün **bütün** no-show'ları için
  `apply($r, kapanışı yapan kullanıcı)` çağırır (yarıda kalıp devam eden kapanışta önceden çevrilenler de kapsanır; çift ceza yazılmaz).
  Adım sonucu `penalties`, `penalty_total`. Yalnız Politikalar → No show = **Automatic** iken (`policies.no_show_action`, aşağıda);
  otelin ayarı **Do nothing**: gece kapanışı ceza yazmaz. Eski `billing.night_audit_no_show_penalty` ayarı kalktı (tek ayar). Yazılan
  ceza No Show Report'ta (FO6) "Ceza" sütununda.
- SORU-22: gece kapanışı cezayı yalnız **garantili** rezervasyon tipine (`pms_reservation_types.is_guaranteed`, Suite8 guaranteed) yazar —
  Varsayılan (Suite8). Garantisizlere de yazılması için Genel Ayarlar → Kasa → "No-show cezası garantisiz rezervasyon tiplerine de yazılır"
  (`billing.no_show_penalty_non_guaranteed`, varsayılan kapalı). Atlananlar adım sonucunda `penalty_not_guaranteed`.

## Politikaların uygulanışı (Suite8 Policies 6, `PolicyActions`)

Rezervasyon seçenekleri → Politikalar (`GlobalSettings` grubu `policies`; Setup.txt 18349–18400). Otelin Fidelio ayarı (ekran görüntüsü
24.12.2026) varsayılandır; göç `2026_12_31_150000_hotel_policy_settings` canlıda önceden kaydedilmiş değeri de buna getirir (değişen
her ayar denetim kaydında, kaynak `migration`; yeniden çalışırsa bir şey yazmaz).

| Ayar | Seçenekler | Otelin değeri | Etkisi |
|---|---|---|---|
| `deposit_action` | none / automatic | automatic | none: politika depozito talebi açmaz, var olan talepler değişmez |
| `deposit_disable_existing` | açık / kapalı | kapalı | açık: politika yalnız yeni kayıtta uygulanır; var olan rezervasyonun tarih / fiyat kodu değişikliğinde talepler olduğu gibi kalır |
| `cancellation_action` | none / ask / automatic | ask | aşağıda |
| `cancellation_text` | metin (60) | Cancellation Amount | iptal cezası kaydının metni; boş = "İptal cezası &lt;onay no&gt;" |
| `no_show_action` | none / automatic | none | automatic: gece kapanışı no-show cezasını yazar; none: yazmaz |
| `no_show_text` | metin (60) | No Show amount | no-show cezası kaydının metni (gece kapanışı ve elle no-show); boş = "No-show cezası &lt;onay no&gt;" |

- İptal **Do nothing**: iptal penceresinde ceza bölümü "etkin değil" der, ceza yazılmaz (yetkili kişinin girdiği tutar da yok sayılır).
- İptal **Ask**: ceza hesaplanır ve pencerede "… folyoya yazılsın mı?" diye sorulur; kutu herkese açıktır, kaldırmak neden istemez,
  denetim kaydı `cancellation_penalty_declined`. Tutarı değiştirmek yine `reservations.cancel_penalty` yetkisi ve neden ister.
- İptal **Automatic**: önceki davranış — kutu yetkisizde kilitli; sıfırlamak / değiştirmek yetki ve neden ister.
- **Varsayılan:** Web API iptalinde soracak kişi yoktur: Ask, Automatic gibi uygulanır (Do nothing ise ceza yok).
- Ceza departman kodu `billing.penalty_transaction_code` (105) aynen; elle no-show'da ücreti personel belirler (aynen).
- Early Arrival / Late Departure (Policies 6'nın diğer iki satırı): aşağıdaki bölüm; otelin ayarı ikisinde de Do nothing.

## Erken geliş / geç ayrılış ücreti (Suite8 Early Arrival / Late Departure, `EarlyLateFeeService`)

Dayanak: How To Manual V8.9 s. 167–174 (metin 4633–4835; kural ve pencere ekran görüntüleri s. 169 ve 173), sürüm notu 8.9.4.0 (TT 18695,
19345; metin 1060–1107), 8.9.4.3 (haklar; metin 816–820), Setup Manual (metin 18349–18385 ve 23571–23711). **[K]** = kılavuzda yazılı,
**[S]** = kılavuz söylemiyor, bizim seçimimiz.

**Ayar** (Rezervasyon seçenekleri → Politikalar, `GlobalSettings` grubu `early_late`; iki tür için ayrı ayrı):

| Ayar | Değer | Varsayılan (otelin değeri) |
|---|---|---|
| `early_arrival_action` / `late_departure_action` | none / ask / automatic [K] | none (Do nothing) |
| `early_arrival_buffer` / `late_departure_buffer` | dakika, 0–1439 [K] | 0 |
| `early_arrival_code` / `late_departure_code` | gelir departman kodu [K] | boş: otelin kodu bilinmiyor. Kod seçilmeden Ask / Automatic kaydedilmez [S] |
| `early_arrival_text` / `late_departure_text` | metin (60); boş = "Early Arrival / Late Departure (n hrs.)" [K: boş = varsayılan metin] | boş |

**Politika** (Ayarlar → İptal ve Depozito Politikaları → Erken geliş / geç ayrılış): kod, ad, açıklama, *Default* (bireysel) ve *Group Default*
(grup) [K]; her birinden bir tane olur. Kullanılan: rezervasyonunki (kart) → fiyat kodununki → varsayılan. Blok ya da grup profili olan
rezervasyon grup sayılır [S]. Kuralsız politika bağlamak o rezervasyonu / fiyat kodunu ücretten muaf tutar.

| Kural | Suite8 Hourly Fee sütunu | Anlamı |
|---|---|---|
| Saatlik ücret (`hours`) | `h` | tam o saat sayısının toplam ücreti (2 saat = 20) |
| Varsayılan saatlik ücret (`default_hourly`) | `dh` | saat başına ücret; türde bir tane |
| Düz ücret (`flat`) | boş | saatten bağımsız ücret |

Tutar türleri iptal / depozito ile aynıdır: sabit tutar, konaklama yüzdesi (*En çok gün* ilk N geceyle sınırlar), gece. Sabit tutar otel para
birimindedir, vergi dahildir; dövizli geceler iptal cezasındaki kurla çevrilir.

**Süre:** gerçek giriş ↔ Default Check In Time, gerçek çıkış ↔ Default Check Out Time [K]; günübirlikte günübirlik saatleri [S].
- Tampon içinde ücret yoktur: çıkış 12:00, tampon 15 dk, 12:10 → ücret yok [K].
- Tampon aşılınca saatler **tamponun bitiminden** sayılır ve **başlayan saat tam sayılır** [S]: 12:16–13:15 = 1 saat, 13:16 = 2, 15:00 = 3.
  Gerekçe: kılavuzun örneğinde 2 saat 45 dakika 3 saattir; tampon düşülmezse 12:16 ile 13:01 arası 45 dakikada iki saat dolardı. Dolan dakika
  aşağı yuvarlanır (12:15:40 = 15 dakika).
- Saat gerçek takvim saatidir: gece yarısından sonra, gün kapanmadan gelen misafir erken gelmiş sayılmaz [S]. İş günü takvimden bir günden
  fazla ayrıysa iş gününün tarihi kullanılır (kapanış yapılmamış günler ücrete dönmez) [S].

**Tutar** [S: kılavuz yalnız örnek gösterir]: o saatin kuralı → yoksa saat × varsayılan saatlik ücret → o da yoksa altındaki en yüksek saat kuralı
(altında kural yoksa ücret yok) → saatli kural hiç yoksa düz ücret.

**Girişte / çıkışta:**
- *Do nothing*: sorulmaz, yazılmaz. *Automatic*: hesaplanan ücret sormadan yazılır. *Ask*: "Do you want to post … fee?" penceresi; karar
  verilmeden giriş / çıkış yapılmaz.
- Pencere [K]: Calculated Amount, Based on hours, Select other hours, New Amount, + Available flat fees, N × default hourly fee, ücret geçmişi.
  Pencere açıkken tutar değiştiyse yazılmaz, yeni tutarla yeniden sorulur.
- Haklar [K]: `reservations.early_late_overwrite` (Allow overwrite calculated amount; saat / tutar değişince neden zorunlu [S]) ve
  `reservations.early_late_cancel` (Allow cancel posting; atlama denetim kaydında). İkisi de yoksa ücret hesaplandığı gibi yazılmak zorundadır [K];
  sunucu yetkisizin gönderdiği değişikliği yok sayar.
- Ücret misafirin 1. penceresine yazılır (yönlendirme ve indirim uygulanmaz) [K: misafirin faturasında görünür]. Kaynak `early_arrival_fee` /
  `late_departure_fee`; satır `pms_early_late_fees`'te.
- Geç ayrılış ücreti çıkıştan önce ayrı işlemde yazılır (günübirlik ücreti gibi): bakiye yüzünden reddedilen çıkışta folyoda kalır, ikinci denemede
  yeniden yazılmaz. Erken geliş ücreti girişle aynı işlemdedir; kod yoksa / kapalıysa giriş de yapılmaz.
- Kuru girilmemiş gece varsa ücret kendiliğinden yazılmaz, uyarı verilir [S].

**Elle** (folyo → C/O Options → Early Arrival / Late Departure; `cashiering.post`): Do nothing iken de çalışır, geçmişi (Post Time, For Hours, Post
Amount, Type EA / LD) gösterir [K]. Erken geliş ücreti geliş gününün tamamında yazılır [K], süre gerçek giriş saatindendir. Aynı türden geçerli ücret
varken ikincisi değiştirme hakkı ve neden ister [S]. Çıkmış misafirde yalnız geçmiş görünür.

**Uç durumlar** [S]:
- *Çift ücret:* aynı türden geçerli ücret varsa girişte / çıkışta yenisi yazılmaz; kayıt anahtarı ve satır kilidi çift tıklamayı tutar.
- *Paylaşılan oda:* aynı gün gelen / çıkan paylaşanlardan birine yazılır; ötekinde uyarı verilir, gerekirse elle yazılır.
- *Oda değişimi:* süreyi ve tutarı etkilemez.
- *Blok toplu giriş / çıkış:* Automatic yazar. Ask'ta ücretli üyeler onay listesine düşer; onayla gösterilen tutarlar yazılır, atlama hakkı olan
  kutuyu kaldırabilir. Listede görünmemiş ya da değişmiş tutar yazılmaz, yeniden sorulur.
- *Girişi geri alma:* erken geliş ücreti girişle birlikte çevrilir (pencerede yazar). Aktarılmış, bölünmüş ya da faturalı ücret geri almayı önceki
  gibi engeller. *Çıkışı geri alma:* geç ayrılış ücreti folyoda kalır (uyarı), sonraki çıkışta yeniden yazılmaz.
- *Fidelio eşitlemesi:* `SyncContext` içinde sorulmaz, yazılmaz.
- *Web API ve hızlı çıkış:* API'de giriş / çıkış ucu, RS PMS'te ayrı bir hızlı çıkış ekranı yoktur. Servisi doğrudan çağıran kod Ask'ta
  `EarlyLateFeeException` alır.

## Varsayılan yetkiler (ModuleDefaultsSeeder)

- `setup.policies`: SUP, IT1, FOM, SLM.
- `reservations.cancel_penalty`: SUP, IT1, FOM.
- `reservations.early_late_overwrite`, `reservations.early_late_cancel`: SUP, IT1, FOM.
- Hesaplanan cezayı yazmak `reservations.edit` ile olur (iptal yetkisi).

## Gece bazlı fiyat değişikliği (SORU-19 / 7)

- Rezervasyon kartı → Gece fiyatları sekmesi (Alt+5). `reservations.rate_override` yetkisi olan kullanıcıya (varsayılan SUP, FOM, FOS,
  REA) henüz yazılmamış (expected) gecelerin tutarı düzenlenebilir görünür.
- Kayıt `POST /reservations/{id}/night-prices`. Neden kodu zorunludur (`rate_override` kategorisi). Varsayılan kodlar NEG, UPG, COMP,
  MGR ve OTH'dir; Kod tablolarından değiştirilir.
- Değişen gece elle fiyat olur (`is_overridden`, `manual_amount`). Neden `override_reason_code_id` alanında saklanır. Net tutar gecenin
  departman kodunun vergisiyle yeniden hesaplanır. Pansiyon payı değişmez. Rezervasyonun `total_room_amount` toplamı güncellenir.
- Yazılmış (posted) gece değiştirilemez. Tutarı değişmeyen gece atlanır.
- Denetim kaydı `night_price_changed`: eski ve yeni tutar tarih başına, neden kodu ve kullanıcı.
- Gece kapanışı her gecenin kendi satırındaki tutarı yazar (`NightAuditService`). Değişiklik yalnız o geceye yansır.
- Tarih değişikliği, oda tipi / fiyat kodu değişikliği ve reinstate gibi yeniden kurulumlarda elle fiyat ve nedeni korunur.
- HATA-92 (Suite8 davranışı): tarih değişikliğinde (uzatma, kaydırma, kısaltma) yalnız elle değiştirilmiş gece korunur. Diğer ve yeni
  geceler fiyat kodundan gelir. Örnek: 3 × 2.500, orta gece 1.000; 1 gece uzatma = 2.500 + 1.000 + 2.500 + 2.500 = 8.500.
  - Sabit fiyat uzatması (SORU-2: yeni geceler son elle fiyatla) yalnız konaklamanın bütün geceleri elle fiyatlıysa ve en az birinin
    kaynağı (`override_source`) kart elle fiyatı (`card`), eski PMS (`legacy`) ya da önceki sabit uzatma (`fixed`) ise olur. Neden koduna
    bakılmaz (HATA-95'ten beri kart fiyatı da nedenlidir). Gece fiyatı sekmesi (`night`) ve Multiboard farkı (`board`) tetiklemez.
    Uzayan geceler `fixed` kaynaklıdır ve son kart gecesinin nedenini taşır.
  - Eski hatanın izi `php artisan pms:check-night-overrides --dry-run` (isteğe bağlı `--property=`) ile listelenir: gelmemiş, elle
    fiyatlı, kaynağı `legacy` (HATA-95 öncesi nedensiz kayıtlar migration ile `legacy` oldu), nedeni boş ve `night_price_changed`
    denetiminde yer almayan geceler; rezervasyonun elle fiyatsız ya da `night` / `board` kaynaklı en az bir gecesi olmalı. Bütün geceleri
    kart / eski PMS fiyatlı rezervasyonlar (olağan sabit fiyat) listelenmez. Komut yalnız rapor verir, kayıt değiştirmez; düzeltme Gece
    fiyatları sekmesinden yapılır.
- HATA-95 kart elle fiyatı ("Gece başı elle fiyat"): yalnız `reservations.rate_override` yetkisiyle ve zorunlu neden koduyla (`rate_override`
  kategorisi) girilir. Yetkisi olmayana alan görünmez; sunucu yetkisiz değeri reddeder (değer gecelerin tutarını değiştirmiyorsa sessizce
  yok sayar). Bütün gelmemiş geceler kart fiyatı olur (`override_source = card`) ve kart nedeni her geceye yazılır. Denetim kaydı
  `manual_price_set`: eski gece tutarları, yeni tutar, neden ve yeni geceler. Fiyat sınırı (SORU-19/3d) kart fiyatına da uygulanır.
- HATA-93 (otel kararı: engellenir): gece fiyatı sekmesinde ve kart elle fiyatında tutar, gecenin fiyata dahil pansiyon payının
  (`package_included_amount`, ör. HB 2 kişi 2 × (400 + 900) = 2.600) altına inemez. İleti: "… gecesinin fiyatı fiyata dahil pansiyon
  payından (2.600,00) düşük olamaz." Tam pay kadar fiyat olur (oda payı 0). Fiyata dahil olmayan pansiyon denetlenmez.
  - HATA-100: pansiyon payını sonradan büyüten her işlem (kişi sayısı, çocuk, oda tipi / fiyat kodu değişikliğiyle yeniden fiyatlama,
    fiyat ayarlanmadan Multiboard pansiyon değişikliği) elle fiyatlı gecede (gece sekmesi, sabit fiyat, eski PMS fiyatı) yeni pay gece
    fiyatını aşıyorsa durur. İleti tarih, gece fiyatı ve yeni payı listeler: "… önce gece fiyatını düzeltin: 01.12.2026 gece 3.000,00,
    yeni pay 3.900,00". Pay artmıyorsa (ör. eski veride zaten pay altı gece, tarih değişikliği) engellenmez. Eşitleme (eski PMS ana
    kaynak) yolu etkilenmez.
  - HATA-103: Multiboard pansiyon değişikliği yazılmamış gecenin pansiyon değerini ve fiyata dahil payını (`package_amount`,
    `package_included_amount`) yeni pansiyonla yeniden hesaplar; gece fiyatı denetimi (HATA-93) ve sonraki işlemler yeni payla çalışır
    (ör. BB 900 → HB 1.200 sonrası gece fiyatı 1.200'ün altına girilemez).
  - Eski veriden gelen ya da sonradan pansiyonu büyütülen (Multiboard) pay altı gecede misafirin borcu gece fiyatını geçmez: gece
    kapanışı oda kodunu 0 yazar, pansiyon kalemlerini gece fiyatına sığacak oranda küçültür (oran = gece fiyatı / pansiyon payı; kuruş
    farkı son kaleme). Yazılan toplam = gece fiyatı. Örnek: gece 2.000, HB payı 2.600 (800 + 1.800) → 0 + 615,38 + 1.384,62.
    Uyarı loglanır ve rezervasyona `room_charge_clamped` denetimi düşer (gece fiyatı, pansiyon payı, oran, küçültülen kalemler).
- Depozito politikası talepleri yeni toplama göre yeniden hesaplanır.

## Gün tipleri ve takvimi (SORU-19 / 3a)

- Ayarlar → Fiyat yönetimi → Gün Tipleri (`/settings/day-types?year=2027`, yetki `setup.rates`). Suite8 Day Types / Day Types Calendar karşılığıdır.
- Gün tipi: kod (en çok 10), ad, renk. Tablo `pms_day_types`. Takvimde bir tarihe en çok bir gün tipi düşer (`pms_day_type_calendar`,
  UQ property_id + date).
- Takvime yazma: başlangıç / bitiş tarihi, hafta günleri ve gün tipi (`POST /settings/day-types/calendar`). Aralıktaki seçili günlerde
  eski gün tipinin yerine yazılır. Gün tipi boş bırakılırsa o günler temizlenir. Tek seferde en çok 731 gün yazılır.
  Yıl görünümünde güne tıklamak başlangıç, ikinci tıklama bitiş tarihini doldurur (Shift+tıklama yalnız bitiş).
- Fiyat kodu detay satırında "Gün tipi" seçilebilir (`pms_rate_amounts.day_type_id`). Satır yalnız takvimde o gün tipine düşen
  tarihlerde geçerlidir ve aynı tarihte gün tipsiz satırdan önce gelir (`RateCalculator::findRow`: belirli oda > gün tipi > oda tipi >
  dar aralık > son eklenen).
- Takvim ya da gün tipi değişikliği mevcut rezervasyonların gecelerini yeniden fiyatlamaz. Yeni fiyat, yeni rezervasyonda ya da
  rezervasyon yeniden fiyatlandığında (tarih, oda tipi, fiyat kodu değişikliği) kullanılır.
- Fiyat satırında kullanılan gün tipi silinmez. Kullanılmayan gün tipi takvim günleriyle birlikte silinir.
- Denetim kaydı (`property` üzerinde): `day_type_calendar` (aralık, hafta günleri, gün tipi, gün sayısı) ve `day_type_deleted`.

## Fiyat sınırı / guardrail (SORU-19 / 3d)

- Ayarlar → Fiyat yönetimi → Fiyat Sınırları (`/settings/rate-guardrails`, yetki `setup.rate_guardrails`: SUP, IT1, FOM, SLM).
  Kamra `rate_guardrail` karşılığıdır. Satır: fiyat kodu (boş = otel para birimindeki bütün fiyat kodları), oda tipi (boş = hepsi),
  alt sınır, üst sınır (en az biri; ikisi de doluysa üst ≥ alt; yalnız üst sınır da olur, HATA-138), hafta günleri, etkin. Ekle / değiştir / sil denetim kaydına yazılır (`rate_guardrail`).
- Yalnız elle fiyat denetlenir:
  - Rezervasyon kartında "elle fiyat" girildiğinde (yeni ve değişiklik); yazılmamış bütün gecelerin tutarı.
  - Gece bazlı fiyat değişikliğinde değişen geceler (SORU-19 / 7).
  - Fiyat kodundan hesaplanan fiyat, içe aktarma, senkron ve web API denetlenmez.
- Satır seçimi (`RateGuardrailService::rule`): o tarihin hafta gününü tutan etkin satırlardan en belirgini. Sıra: fiyat kodu + oda tipi >
  fiyat kodu > oda tipi > genel; eşitlikte son eklenen. Fiyat kodlu satırın tutarları o fiyat kodunun para birimindedir. Genel satır
  yabancı para birimli fiyat koduna uygulanmaz.
- Sınır dışı gece varsa kayıt reddedilir ve işlem geri alınır. İleti ilk sınır dışı geceyi ve sınır dışı gece sayısını söyler.
- Amir onayı: `reservations.guardrail_override` yetkisi (SUP, IT1, FOM) olan kullanıcıya formda "Amir onayı" kutusu ve neden alanı çıkar.
  Neden zorunludur. Yetkisizin işareti yok sayılır. Onay rezervasyon denetim kaydına yazılır: `rate_guardrail_override` (sınır dışı
  geceler, tutar, alt / üst sınır, satır; not = neden).

## Doluluğa göre fiyat (parti 6, Suite8 occupancy based rates)

- Ayarlar → Fiyat yönetimi → Doluluğa Göre Fiyat (`/settings/occupancy-rates`, yetki `setup.occupancy_rates`: SUP, IT1, FOM, SLM).
  Tablo `pms_occupancy_rate_rules` (Kamra `hurdle_rate`). Satır: fiyat kodu (zorunlu), oda tipi (boş = hepsi), doluluk tabanı (otel /
  oda tipi), eşik %, eylem, tutar / yüzde, hedef fiyat kodu, etkin. Ekle / değiştir / sil denetim kaydına yazılır (`occupancy_rate_rule`).
- Eylemler: `amount` gece fiyatına tutar ekler, `percent` yüzde ekler (eksi değer indirim), `rate_code` hedef fiyat kodunun (fiyat
  seviyesi) aynı gece fiyatını alır. Hedef fiyat kodu aynı para biriminde olmalıdır.
- Doluluk (`OccupancyRateService::occupancy`): (kesin satılan + kesin blok kalanı) / (fiziksel oda − arızalı oda) × 100, müsaitlik
  tablosundan (`pms_inventory_daily`); otel tabanında bütün oda tiplerinin toplamı. Satır yoksa doluluk 0.
- Seçim: kuralın fiyat kodu ve oda tipi tutan, doluluğu eşiğe ulaşmış etkin satırlardan en yüksek eşik; eşitse oda tipine özel olan;
  eşitse son eklenen.
- Uygulama: `RateCalculator::quote` istenen fiyat kodunun bulunan gece fiyatına uygular (türetilmiş kodun üst kodu ya da hedef fiyat
  kodu ayrıca kurala girmez). Fiyat sorgulama, hızlı rezervasyon, rezervasyon kartı ve web API aynı hesabı kullanır. Fiyat sorgulamada
  hücrede `*` ve ipucunda, hızlı rezervasyonda satırda "Doluluğa göre fiyat uygulandı" yazar.
- Fiyat sınırı gözetilir: kural fiyatı üst sınırın üstüne / alt sınırın altına taşımaz; temel fiyat zaten sınırın dışındaysa ondan öteye
  götürmez.
- Ayar Genel ayarlar → Fiyat (`occupancy_rate_mode`). **Varsayılan (Suite8):** `booking` — kural fiyat hesaplanırken uygulanır ve
  rezervasyonun gecelerinde sabit kalır; doluluk sonradan değişse de fiyat, yeniden hesaplanmadıkça (fiyat kodu / oda tipi / kişi
  değişikliği, yeni gece) değişmez. `off`: kurallar uygulanmaz.

## Promosyonlar (SORU-19 / 3b)

Varsayılan (Suite8 Promotions; otel kararı gelene kadar). Ayarlar → Promosyonlar (`/settings/promotions`, yetki `setup.rates`).
Tanım `pms_promotions` (Fidelio PROMOTIONS göçüyle de dolar); geçerli fiyat kodları `pms_promotion_rate_codes` (boş = bütün fiyat kodları).

| Alan | Anlam |
|---|---|
| Kod / ad / promosyon kodu | 3 harfli kod (büyük harfe çevrilir), açıklama, dış kanalda kullanılan kod (bilgi) |
| Tür | `percent` gece fiyatının yüzdesi (en çok 100), `amount` gece başına tutar, `free_nights` konaklamanın son N gecesi ücretsiz |
| Konaklama aralığı | Yalnız bu aralıktaki geceler indirilir (boş = sınırsız). Tarihler tarih kutusundan (ISO) ya da gg.aa.yyyy; çözülemeyen değer reddedilir (Düşük r) |
| Satış aralığı | Promosyon rezervasyona bağlanırken iş günü bu aralıkta olmalı |
| En az gece | Konaklama daha kısaysa bağlanamaz; sonradan kısalırsa indirim uygulanmaz |
| En çok kullanım | Bağlanınca `times_used` artar, kaldırılınca / değişince azalır; sınır dolunca bağlanamaz |

Uygulama (`PromotionService`, `ReservationService::buildNights`):

- Rezervasyon kartında "Promosyon" seçilir (`pms_reservations.promotion_id`). Değişince gelmemiş geceler yeniden fiyatlanır
  (fiyat kodu / oda tipi / kişi sayısı gibi). Denetim kaydı `promotion_changed`.
- İndirim yalnız fiyat kodundan gelen gecelere uygulanır: kart elle fiyatı, gece bazlı fiyat değişikliği ya da sabit fiyatlı gece indirilmez.
- Gece fiyatı fiyata dahil pansiyon payının altına inmez (oda payı en az 0, HATA-93); bu yüzden ücretsiz gecede pansiyonlu fiyat
  kodunda pansiyon payı ücretlenir.
- Gece başına indirim `pms_reservation_night_promotions`'a yazılır (gece silinince silinir); gecenin `amount`'u indirimli tutardır,
  gece kapanışı bunu yazar.
- Fidelio'dan gelen gece promosyonu satırları (`legacy_system` dolu) bilgidir: gece fiyatını
  ve toplamı değiştirmez, yeniden fiyatlamada kalır; yalnız RS PMS'in kendi satırı yenilenir (HATA-150).
- Fiyat kodu değişip promosyon yeni fiyat kodunda geçerli değilse promosyon bağlı kalır, indirim uygulanmaz.
- Silme yumuşak silmedir (etkinlik kapanır); önceden indirilmiş geceler değişmez.

## Ekler / Linked Documents (SORU-19 / 5)

Rezervasyon kartı ve profil formunda **Ekler (N)** düğmesi (`/reservations/{id}/attachments`, `/profiles/{id}/attachments`).
Kod: `AttachmentService`, `AttachmentController`.

- Saklama:
  - Dosya yalnız `local` diskte (`storage/app/private/attachments/{tesis}/{yıl}/{ay}/{uuid}.{uzantı}`) durur. Genel klasörden hiç verilmez.
  - Diskteki ad rastgeledir (uuid). Özgün ad yalnız veritabanında, temizlenmiş olarak (yol, tırnak, denetim karakteri atılır) tutulur.
- Kabul edilen türler: PDF, JPG / JPEG, PNG, HEIC / HEIF, DOCX, XLSX. En çok 10 MB.
  - Tür dosya içeriğinden belirlenir (finfo + dosya imzası). İstemcinin bildirdiği MIME dikkate alınmaz.
  - Uzantı içerikle uyuşmalıdır (ör. PNG içerikli `.pdf` reddedilir).
  - SVG, HTML ve makrolu Office dosyası (vbaProject, macroEnabled) kabul edilmez.
- Verme: yalnız denetleyiciden.
  - **İndir** her zaman `Content-Disposition: attachment`. **Önizleme** yalnız PDF, JPG ve PNG için `inline`, diğerleri yine indirilir.
  - Her yanıtta `X-Content-Type-Options: nosniff` ve `Cache-Control: private, no-store` vardır. Resimlerde ayrıca kısıtlı CSP gönderilir.
- Yetkiler (ModuleDefaultsSeeder):
  - `attachments.view`: listeyi görme ve indirme. SUP, IT1, FOM, FOS, FOA, REA, ACC.
  - `attachments.manage`: ekleme ve silme. SUP, IT1, FOM, FOS, FOA, REA.
  - `attachments.sensitive`: **Kimlik / pasaport** türündeki ekleri görme ve ekleme. SUP, IT1, FOM, FOS.
    - Yetkisiz kullanıcı bu ekleri listede görmez (yalnız "N ek gösterilmiyor" yazar). Doğrudan adresle 403 alır.
    - Kimlik ekinin her görüntülenmesi denetime yazılır: `attachment_viewed`.
- Başka tesisin eki ya da rezervasyonu 404 döner. Silinmiş ek de 404 döner.
- Silme soft delete'tir: `deleted_at` ve `deleted_by` dolar, dosya diskte kalır. Denetim kayıtları `attachment_added` ve `attachment_deleted`.
- KVKK / saklama: **otel kararı: ekler silinmez.** Hiçbir ek (kimlik / pasaport dahil) otomatik ya da süre dolunca diskten
  silinmez. Elle silme soft delete'tir, dosya diskte kalır. İlk sürümdeki "Kimlik eki saklama (gün)" ayarı ve `pms:purge-attachments`
  komutu kaldırıldı; kayıtlı ayar değeri migration `2026_12_20_160000_drop_identity_attachment_retention` ile silinir.
  `purged_at` sütunu kullanılmıyor.

## Bilgi faturası / proforma (SORU-19 / 9)

Suite8 Information Invoice. Rezervasyon kartında **Proforma** düğmesi (`/reservations/{id}/proforma`, yetki `cashiering.billing`).
Kod: `ProformaService`, `ProformaController`.

- Mali belge değildir. Fatura serisinden numara almaz, `pms_invoices`'a yazılmaz. Başlıkta "Proforma — mali değeri yoktur" yazar.
- İçerik:
  - Yazılmış kayıtlar: rezervasyonun bütün pencerelerindeki misafir defteri kayıtları (çevrilmiş ve ters kayıtlar hariç).
  - Alınan depozito: depozito defterinde kalan tutar (girişte misafir defterine aktarılmamış olan).
  - Beklenen: henüz yazılmamış geceler (gecenin tutarı, fiyat kodunun oda kodu) ve gelecek gecelere düşen sabit ücretler
    (iş günü ≤ tarih < çıkış, son yazılan tarihten sonra). Ücretsiz ve house use geceler yazılmaz. İptal / no-show / çıkış yapmış
    rezervasyonda beklenen satır yoktur.
  - Toplamlar: yazılmış harcamalar, beklenen harcamalar, ödemeler ve depozito, tahmini bakiye (temel para birimi).
- Dil: `?lang=` ya da misafirin dili. Alt metin **Ayarlar → Belge Şablonları** altında "Bilgi faturası (proforma)" türünden gelir
  (kayıt kartıyla aynı `{alan}` yer tutucuları). Şablon yoksa alt metin boştur.
- Her basım `pms_documents`'a yazılır (type = information_folio, channel = print).
- Genel ayar **Faturalama → Proforma fatura** (`proforma_invoice`, varsayılan açık) kapalıysa düğme görünmez ve sayfa 404 döner.
