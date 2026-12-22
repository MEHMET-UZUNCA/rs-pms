# 16. Arayüzler — santral ve Playroom IPTV

Fidelio'da IFC8 üzerinden çalışan iki arayüz RS PMS'te doğrudan **FIAS** (Fidelio Interface Application Specification) konuşur;
her biri **ayrı servis**, ayrı cron satırı ve ayrı log ile çalışır:

| Arayüz | Servis | Varsayılan port | Log |
|---|---|---|---|
| Santral — LG-Ericsson iPECS eMG800 | `php artisan pms:interface-listen --kind=pbx` | 5020 | `storage/logs/pbx.log` |
| TV — Playroom IPTV | `php artisan pms:interface-listen --kind=tv` | 5021 | `storage/logs/tv.log` |

Ayarlar → **Arayüzler** (yetki `setup.interfaces`: SUP, IT1): her arayüz bir sekme — bağlantı kipi, adres / port, izinli IP'ler,
ücret departman kodu (santral: 400 Telephone; minibar: 356 Other Minibar), check-in / check-out yetkisi, misafir adı gönderilsin mi,
telefondan oda durumu, etkin. Durum (bağlı / değil, son mesaj, bekleyen mesaj), son 30 mesaj ve son 30 ücret; **Bütün odaları yeniden gönder**
ve **Odaya gönder** (yetki, mesaj lambası, rahatsız etmeyin, TV yetkisi). Yetki listeleri Kod tabloları → **Arayüz yetkileri**
(Fidelio Interface Rights: COS HOT 0 / LOC 1 / NAC 2 / NOR 3, mesaj lambası, DND, TV yetkisi — IFC değeri santraldeki sınıf numarasına göre düzeltilir).

**Bağlantı kipi.** *Santral PMS'e bağlanır* (sunucu): servis `0.0.0.0:port` dinler, santralde PMS adresi olarak RS PMS sunucusu ve port yazılır.
*PMS santrale bağlanır* (istemci): adres santralin IP'si; bağlantı koparsa 10 sn'de bir yeniden dener. Bağlantıda `LS` gönderilir, karşı taraf
`LA` gönderince (ya da 5 sn sonra) kuyruktaki mesajlar sırayla gider. Bağlantı yokken olan check-in / check-out'lar kaybolmaz, kuyrukta bekler.

Bir mesaj ancak bütün baytları sokete yazılınca **gönderildi** sayılır (denetim 8).

- Santral okumazsa dinleyici en çok 15 sn bekler. Sonra bağlantıyı kapatır, çünkü yarım çerçeve hattı bozar. O mesaj ve sonrakiler kuyrukta kalır, yeni bağlantıda baştan gider.
- Kopan bir bağlantıdan sonra hat yeniden açılınca bütün odalar bir kez yeniden eşitlenir (`DS`, odalar, `DE`). Kopmadan hemen önce gönderilenlerin santrale ulaşıp ulaşmadığı bilinemez.
- Dinleyici hat açıkken düşüp cron'la yeniden başlarsa da eşitlenir. Santral kendisi `DR` isterse ayrıca eşitlenmez.

Bozuk kayıt dinleyiciyi durdurmaz (denetim 12):

- Santral UTF-8 göndermez. Geçersiz baytlar Windows-1254 (Türkçe) olarak okunur, denetim karakterleri atılır.
- Alanlar sütun boylarına kısaltılır: oda 10, sıra 20, aranan numara 40 karakter.
- Bir kayıt işlenirken hata olursa hata raporlanır ve sonraki kayda geçilir. Eskiden süreç düşüyordu; santral aynı kaydı yeniden gönderince yine düşüyordu.

## IFC8 loglarıyla doğrulama (FIAS_IPN, SERV_PMS1 — 19.11–01.12.2026)

Fidelio IFC8 santrale FIAS ile bağlanıyor; RS PMS aynı kayıtları aynı sırayla ve aynı alanlarla gönderir:

- **Bağlantı:** PMS `LS` gönderir; santral `LD|V#1.01|IFPB|` ve kayıt tanımlarını (`LR|RIGI|FLRNG#GSGNGLSF|`, `RIGO`, `RIGC`, `RIRE`,
  `RIPS`, `RIPA`, `RIWR`, `RIWC`, `RIWA`) gönderir; PMS `LA` ile açar. Santral dakikada bir `LA` gönderir, cevap verilmez. `LE` gelince `LE` dönülür.
  **Santralin LR'de bildirmediği alan gönderilmez** (tanımlar `pms_pbx_interfaces.link_records`'ta).
- **Check-in:** `GI|RN1317|G#433037|GSN|GNALKAN...RAIF|GLEA|` ardından `RE|RN1317|CS3|`. Ad Fidelio biçiminde `SOYAD...AD` (büyük harf, Türkçe karaktersiz), dil her misafir için `EA`.
- **Check-out:** `RE|RN1203|CS0|` ardından `GO|RN1203|G#432816|GSN|`. Paylaşımlı odada (share) biri çıkarken odada içerideki başka
  misafir kaldıysa hat kapanmaz: yalnız `GO|…|GSY|`; son çıkan `RE|CS0` ile kapatır. Check-in geri almada da aynı.
- **Çıkışı geri alma (Reinstate Departed Guest):** aynı iş gününde, izin `front_office.undo_checkout` (SUP, FOM, FOS); oda hâlâ boş
  olmalı. Misafir yeniden içeride, çıkışta kapanan folyolar açılır; arayüzlere yeniden `GI` + `RE|CS3`. Navigator → Çıkış yapmış → Alt+Y.
  Erken çıkışsa asıl çıkış tarihi (bugünden sonraysa) geri gelir: iptal edilen geceler eski fiyat ve durumuyla açılır, müsaitlik
  yeniden hesaplanır, overbooking sınırı uygulanır (dolu ise uyarı; `reservations.overbooking` yetkilisi "Yine de kaydet" ile onaylar).
  Ekranda "Çıkış tarihi 20.12 olarak geri yüklendi". Asıl tarih bugün ya da geçmişse çıkış bugün kalır (SORU-11).
- **Oda değişimi:** `GC|G#…|GN…|GL…|RN1209|GSN|RO2213|` ardından `RE|RN1209|CS3|`, `RE|RN2213|CS0|`. Eski odada başka içerideki misafir
  kaldıysa (takas partneri ya da share) eski odaya `RE|CS0` gitmez (HATA-52).
- **Eşitleme:** `DS`, her oda (dolu: `GI …|SF|` + `RE|CS3|MLN|DNN|`, boş: `RE|CS0|MLN|DNN|` + `GO|RN…|GSN|SF|`), `DE`. Mesaj lambası / DND `Y` / `N`.
- **Sanal odalar:** 9000–9062, 9400, 9401, 9500, 9901–9903 gibi numaralı rezervasyonsuz hesaplar (Fidelio PM hesapları: OTOPARK CASH, POS…)
  santralde de açılır (`GI` + `RE|CS3|`) ve hesap kapanınca kapanır.
- 12 günlük logda santralden ücret (`PS`), oda durumu (`RE|RS`) ya da uyandırma kaydı gelmedi; desteklenir ama otelde kullanılmıyor olabilir.

## PMS → santral / TV

| Olay | FIAS | İçerik |
|---|---|---|
| Check-in | `GI` | RN oda, G# rezervasyon, GN ad, GF ön ad, GT unvan, GL dil, GA / GD geliş / çıkış, GS paylaşım, GV VIP, CS hat yetkisi (santral) / TV yetkisi (TV) |
| Check-out, check-in geri alma | `GO` + `RE` | Oda boşalır; check-out yetkisi (santralde HOT: yalnız otel içi) |
| Oda değişimi | `GC` | Yeni oda RN, eski oda RO |
| Ad / dil değişikliği (içerideyken) | `GC` | |
| Rezervasyon kartında telefon yetkisi | `RE` CS | Rezervasyona özel hat yetkisi (boşsa arayüzün check-in yetkisi) |
| Odaya gönder | `RE` CS / ML / DN / TV | Hat açma / kapama, mesaj lambası, rahatsız etmeyin |
| Uyandırma (Front Office → Uyandırma) | `WR` / `WC` | Kur / iptal (yalnız santral) |
| Yeniden eşitleme (ekrandan ya da santral `DR` isteyince) | `DS`, her dolu oda için `GI`, `DE` | |
| Gece kapanışı başladı / bitti | `NS` / `NE` | DA, TI. Kapanış "running" olunca `NS`; tamamlanınca, kontrolde durunca (`held`) ya da hata alınca `NE` |

### Gece kapanışı bildirimi (NS / NE)

Suite8 / IFC8 gibi gece kapanışı arayüzlere bildirilir: kapanış iş gününü "running" yaptığı veritabanı işleminde kuyruğa `NS|DA…|TI…|`
(Night Audit Start), kapanış "running"den çıkınca — tamamlandı, kontrolde durdu (`held`) ya da bir adımda hata aldı (`failed`) — `NE|DA…|TI…|`
(Night Audit End) yazılır. Arada santral / TV'nin gönderdiği ücret (`PS`) `PA AS=NA` ile geri çevrilir (HATA-106) ve aynı `P#` NE'den sonra
yeniden gelince yazılır; arayüz NS–NE arasında ücretleri kendi tamponunda tutabilir. Takılı kalan kapanışta (HATA-112) NE gitmez; devralan
kapanış yeniden NS ve bitince NE gönderir. Bağlantı yokken iki kayıt da kuyrukta bekler, sırayla gider. Paralel dönemde (Geçiş Merkezi)
diğer mesajlar gibi `suppressed` saklanır.

Paralel dönemde (Geçiş Merkezi veri aktarımı / paralel kipi) santral ve TV ücreti (`PS`) RS PMS folyosuna yazılmaz: asıl folyo eski
PMS'tedir. Kayıt `pms_pbx_calls`'ta `rejected` / `parallel_period` olarak tutulur, arayüze `PA AS=NG` döner. Geçiş tamamlanınca ücretler
kendiliğinden yazılır; paralelde gelen kayıt (aynı `P#`) sonradan yazılmaz.

Genel Ayarlar → Gece kapanışı → **Gece kapanışı başı / sonu arayüzlere bildirilir** (`night_audit.interface_signal`):

| Değer | Davranış |
|---|---|
| `declared` — **Varsayılan (Suite8)** | Yalnız bağlantıda `LR|RINS|…` / `LR|RINE|…` ile bu kayıtları isteyen arayüze (FIAS: PMS, arayüzün istemediği kayıt tipini göndermez). Otelin iPECS loglarında NS / NE LR'si yok: santrale gitmez. |
| `always` | Her etkin arayüze (LR'si bilinmeyen ya da LR göndermeyen eski sürücü için) |
| `off` | Gönderilmez |

Simphony (MF_ENH) protokolünde gece kapanışı kaydı yok; Simphony'ye geçici ret metni gider (docs/04).

## Santral / TV → PMS

| FIAS | Anlamı | PMS |
|---|---|---|
| `PS` | Görüşme ücreti (TA kuruş, DD numara, DU süre, P# sıra) | Misafirin 1. penceresine telefon koduyla yazılır ("Tel 0533… 02:15"); cevap `PA` AS=OK; oda boşsa UR, oda hesabına yazma kapalıysa NG, gece kapanışı çalışıyorsa NA (HATA-106; geçici — aynı P# sonra yeniden gelince yazılır). Aynı P# ikinci kez yazılmaz |
| `PS` PT=M / MA | Oda telefonundan minibar (MA ürün, M# adet) | Ürün tanımlıysa (pms_articles) kendi kodu ve fiyatı, değilse minibar kodu. Kat hizmetleri minibar girişi aynı gün aynı ürün için bu kaydı görünce onay ister (docs/20 §7) |
| `PS` (TV) | Ücretli içerik | TV ücret koduyla |
| `RE` RS | Kat görevlisi telefondan kod tuşladı | 1–2 Dirty, 3–4 Clean, 5–6 Inspected (kat hizmetleri kaydı tutulur) |
| `RE` DN | Misafir telefondan rahatsız etmeyin | Kat hizmetlerinde DND işareti açılır / kapanır |
| `WR` / `WC` | Misafir telefondan uyandırma kurdu / iptal etti | Uyandırma listesine "Oda telefonu" kaynağıyla |
| `WA` | Santral aradı (AS=OK cevaplandı, diğer cevapsız) | Uyandırma Cevaplandı / Cevapsız |
| `DR` | Eşitleme isteği | `DS` / `GI` … / `DE` |

## Kurulumdan önce otelden / santralciden

1. iPECS eMG800'ün PMS arayüzü protokolü: FIAS mı (IFC8'in kullandığı sürücü adı), TCP mi seri mi; IP ve port, kim kime bağlanıyor.
2. Santraldeki sınıf numaraları (COS) — Fidelio'daki HOT / LOC / NAC / NOR'un IFC değerleri; oda durumu kodları (RS) santralde nasıl.
3. Playroom'un PMS arayüzü (FIAS sürümü, port), TV yetkileri (Fidelio Interface Rights → Playroom IPTV ekranı) ve ücretli içerik kodu.
4. Kapı kartı yetkilendirme kapı kilidi sisteminin işidir (santral değil); hangi kilit sistemi kullanılıyor?

Test: `tests/Feature/Pbx/PbxTest.php` (FIAS biçimi, check-in / check-out / oda değişimi kuyruğu, ücret, minibar, oda durumu, DND, uyandırma, Playroom, ekran),
`tests/Feature/Pbx/NightAuditSignalTest.php` (gece kapanışı NS / NE, ayar, kontrolde duran kapanışta NE, kapanış sırasında AS=NA).
