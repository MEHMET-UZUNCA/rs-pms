# 4. Simphony entegrasyonu

Restoran, bar, oda servisi ve minibar satışları **Oracle Simphony**'de yapılır. Outlet'ler (Simphony'deki *Revenue Center*, RVC)
PMS'e buradan gelir. İki ayrı akış vardır:

| Akış | Yön | Ne zaman | Amaç |
|---|---|---|---|
| **1. Oda hesabına yazma** | Simphony → PMS (anlık) | Garson "oda hesabına" ödeme tipini seçtiğinde | Misafirin harcaması folyosuna düşer |
| **2. Günlük satış özeti** | Simphony → PMS (günde bir) | Simphony gün kapanışından sonra | Outlet cirosunun tamamı (nakit, kart dahil) Logo'ya gider, gece kapanışı raporunda görünür |

## 4.1 Bağlantı yöntemi

### Bugünkü durum (otelden alınan bilgi)

- **Simphony 18** sürümü.
- **Kayıtlar (posting)** Fidelio'ya **IFC8 üzerinden** gidiyor.
- **Oda sorguları** Simphony'den Fidelio'ya doğrudan bağlı.

```
Bugün:   Simphony 18 ──(sorgu)──────────────► Fidelio Suite8
         Simphony 18 ──(kayıt)──► IFC8 ─────► Fidelio Suite8

Hedef:   Simphony 18 ──(sorgu + kayıt)──────► RS PMS (Simphony PMS arayüzü dinleyicisi)
```

IFC8, Oracle'ın Opera/Suite8'e özel ara katmanıdır; Simphony tarafında Simphony'nin PMS protokolünü konuşur, Fidelio tarafında FIAS.
RS PMS, **Simphony'nin bugün IFC8 ile konuştuğu protokolü doğrudan konuşan bir TCP sunucusu** açar. Simphony EMC'deki PMS arayüzü
kaydının adresi RS PMS'i gösterecek şekilde değiştirilir; IFC8 devreden çıkar, ek lisans gerekmez.

### Oracle belgelerinden (Simphony 18.2) kesinleşenler

Kaynaklar: *Simphony Property Management System Interface Reference* (F12084, 18.2) ve
*Simphony Enhanced PMS Interface Specifications* (F16307, 2.9 ve sonrası). İkisi de Oracle'ın üçüncü parti PMS yazanlar için yayımladığı belgelerdir.

| Konu | Bilgi |
|---|---|
| Bağlantı | Yalnız TCP/IP. **Simphony istemci, PMS sunucu**: RS PMS bir portu dinler, Simphony bağlanır. Varsayılan port 5009 (Enhanced) — EMC'de ayarlanır |
| Bağlantı sayısı | Her fiziksel Simphony sunucusu (Service Host) için tek kalıcı bağlantı; bütün kasalar bu bağlantıdan gelir |
| Canlılık | Simphony ~5 dakikada bir "ping" gönderir (`SOH <boş kaynak> STX ETX EOT`); PMS aynısını geri gönderir |
| Çerçeve | `SOH <kaynak: kasa no 2/9 hane + arayüz adı 16> STX <veri> ETX [checksum] EOT` — TCP'de checksum yok sayılır |
| Tekrar | Her kasa 01–99 sıra numarası verir; aynı numara + `R` bayrağı gelirse PMS **son cevabını aynen tekrarlar** (çift kayıt olmaz) |
| Zaman aşımı | Simphony tarafında ayarlanabilir (önerilen 30 sn); cevap hedefimiz < 1 sn |

**İki protokol var; hangisinin kullanıldığı EMC'deki arayüz kaydından görülür:**

| | Standart PMS arayüzü (eski MICROS biçimi) | Enhanced PMS arayüzü |
|---|---|---|
| Biçim | Sabit uzunluklu alanlar | Alanlar FS (1Ch) ile ayrılmış, mesaj adlı (`IFC_CHG_PST` …) |
| Oda sorgusu | `1` Inquire: 16/19 karakter giriş → 8 satır × 16 karakter cevap | Oda hesabı isteğiyle birlikte: `IFC_CHG_PST` → `IFC_GST_SEL` misafir listesi |
| Kayıt | `2` Outlet Charge Posting: RVC, çek no, kişi sayısı, garson, ödeme tipi, tutar; **4 satış toplamı**, indirim, 2 servis, **4 vergi** | `IFC_CHG_PST`: **16 satış**, 16 indirim, 14 servis ücreti, 64 vergi kalemi, çek no, garson, RVC, kişi, tarih/saat |
| Cevap | Kabul: metin (fişe basılır) · Ret: `/` ile başlar · Misafir seçtir: `?` + 8 seçenek | `P` kaydedildi / `D` reddedildi / `E` hata + 30 karakter mesaj |
| Fiş dökümü | Yok | `FO_FI_FINAL_TENDER`: çekin metin hali (ürün ürün) — folyoda fiş detayı olarak saklanır |
| Nakit/kart çekler | Yok | **Var:** ödeme tipi arayüze bağlanırsa nakit ve kartla kapanan çekler de ("Non Front-Office") aynı mesajla gelir |

RS PMS **ikisini de** destekleyecek; ayar ekranından seçilir. Rocks Hotel'de kullanılan: **Enhanced** (ISL MF_ENH).

### Rocks Hotel'deki mevcut ayar (EMC → Setup → Interfaces, kayıt #101 "Onburolfc")

| Alan | Değer | Anlamı |
|---|---|---|
| Communication Name / ISL Script | **MF_ENH** | MICROS-Fidelio **Enhanced** PMS arayüzü — mesajlar `IFC_CHG_PST`, `IFC_GST_SEL`, `FO_FI_FINAL_TENDER` |
| Interface Type / Communications Type | 0 – PMS/SIM / **1 – TCP** | |
| TCP Host / Port | **192.168.200.11 : 5010** | IFC8'in dinlediği adres |
| Timeout / Ping Frequency / Encoding | 30 sn / 0 / ASCII | |
| Service Host | 99 – CAPS-ROCKS (192.168.200.9) | Bağlantıyı açan Simphony sunucusu |
| Seçenek 1, 2, 3, 5 | Açık | 19 haneli giriş, arayüz logu, girişsiz sorgu, **9 haneli kasa no** |
| Seçenek 4, 7, 8, 9, 10, 11, 12, 13 | Kapalı | 4 haneli kişi sayısı, mobil MICROS yok, çevrimdışı kayıt yok, ping yok, 3 haneli RVC, 4 haneli çek no, hediye/sadakat kartı yok, otomatik ters kayıt yok |

Seçenek listesi 13'te biter (tam liste alındı). Ping kapalı olduğundan bağlantının canlılığı ping ile değil, gelen mesajlarla izlenir;
otomatik ters kayıt kapalı olduğundan iptal edilen çekler Simphony'den ayrı (eksi tutarlı) kayıt olarak gelir.

**Kasadaki PMS ekranları bir ISL betiğiyle çalışır.** EMC → *Extension Application* → **ONBURO** (DbID 83) içeriği:

| # | Anahtar | Dosya | Ne |
|---|---|---|---|
| 1 | html | — | Kasada misafir listesi / rezervasyon detayı penceresi (HTML) |
| 2 | McrsExtDialogsML | McrsExtDialogsML.dll | Pencereyi açan Simphony eklentisi |
| 3 | **MF_ENH** | **MF_ENH.isl** | Fidelio PMS arayüz betiği — mesajları kuran ve çözen asıl kod |
| 4 | MF_ENH_android | MF_ENH_android.isl | Android kasalar için aynı betik |

HTML penceresinden çıkan cevap biçimi (IFC8'in kasaya döndürdüğü):
- **Misafir listesi:** satırlar `^` ile ayrılır; ilk satır başlıktır (`Room RmT #   Name        Arrive Dep   Rate   Balnc  Agnt/Srce  Group/Comp S`),
  sonraki her satır `rezervasyon_no*sabit genişlikli metin` (ör. `111*315  TTW  Piccard Jean  20/10 28/01 130.00 3271.00 …`). En çok 20 satır gösterilir.
- **Kasiyerin seçimi:** pencere `gst_dtl:<rezervasyon_no>` (Detay), `gst_rsv:<rezervasyon_no>` (Rezervasyon) ya da `close:0` döndürür.
- **Rezervasyon detayı:** `Etiket : değer` satırları `^` ile (Guest Name, Arrival, Departure, Room Type, Time, Room, Adult/Chld, Rate, All Postings, Packages …).

Betik Oracle paketi **ORACLE_Micros_Simphony_Enh_IFC_19.1.4** ile gelir. `MF_ENH.isl` ve `MF_ENH_android.isl` **şifreli** dağıtılır
(okunabilir metin değildir); çözülmeye çalışılmayacak. Mesaj biçimi üç kaynaktan kurulacak: Oracle'ın Enhanced PMS belgesi (F16307),
kasa penceresinin HTML'i ve **gerçek trafik kaydı** (arayüz logu açık: seçenek 2; IFC8 de mesajları loglar).

Paketin ayar dosyası (`CONTENT_EnhIFC_Config`) — Rocks Hotel'deki değerler:

| Ayar | Değer | Anlamı (RS PMS için) |
|---|---|---|
| MAGCARDONLY | 0 | Oda hesabı için manyetik kart şart değil |
| SUPPRESSGSTMSG | 1 | Kayıt sırasında misafir mesajı gösterilmez (cevapta mesaj bayrağı `N`) |
| SUPPRESSNFOREF | 1 | Oda hesabı dışındaki ödemelerde referans gönderilmez |
| REVERSEGST | 1 | Eksi ödemede kişi sayısı da eksi gelir (ters kayıt) |
| FULL_DSVC | 1 | İndirim ve servis ücreti tam kırılımla (16 indirim, 14 servis kalemi) |
| POST_64TAXES | 1 | 64 vergi kalemi gönderilir |
| POSTING_ADD_INFO | 0 | Ek bilgi alanında **servis dönemi** (Serving Period) gelir |
| SendAllDtls | 1 | Oda hesabı dışındaki ödemelerde de **bütün çek detayları** gönderilir |
| POST_ON_FINAL_TMED | 0 | Yalnız arayüze bağlı ödeme tipleri gönderilir (her ödeme değil) |
| RVCNAMELOC / LOCVALIDMIN | 1 / 30 | Locator (misafir yer bilgisi): ilk satır RVC adı, 30 dk geçerli |
| RESTRICTED_POSTING | 0 | Kiosk kısıtlaması yok |

`SendAllDtls=1` önemli: Simphony'de nakit/kart ödeme tipleri de arayüze bağlanırsa bütün çek detayları gelir (bkz. §4.3 yöntem B).

**Doğrudan bağlantı denemesi (aktarımdan önce):** Simphony birden çok arayüz kaydı tutabilir (RVC başına 16 bağlantı numarası). Canlı
#101'e dokunmadan ikinci bir kayıt (#102, RS PMS adresi) açılır; ayrı bir bağlantı numarasına, **ayrı bir test ödeme tipine** ("Oda Hesabı
TEST") ve bir test kasasındaki düğmeye bağlanır. Böylece aynı çek iki sisteme birden gitmez: hangi ödeme tipi seçilirse o arayüze gider.
Bu deneme RS PMS'te folyo kaydı açar; bu yüzden **Fidelio aktarımı başlamadan** yapılır, bitince `scripts/sifirla.sh` (docs/15 §15.14 a),
sonra aktarım başlar. Aktarım başladıktan sonra (paralel dönem dahil) canlı veritabanında doğrudan bağlantı denemesi yapılmaz: RS PMS'te
doğmuş kayıt geçişteki iş günü hizalamasını (`pms:set-business-date`) kalıcı olarak engeller (docs/28 §28.3).

### Simphony EMC'de yapılacak değişiklik (geçiş gecesi)
1. *Setup → Interfaces* → mevcut PMS arayüzü kaydı → *Options*: **TCP Host Name** = RS PMS sunucusunun IP'si, **TCP Port** = RS PMS'te ayarlanan port.
2. Service Host'u yeniden başlat (veritabanı güncellemesi). Geri dönüş: eski IP/port geri yazılır.
3. *RVC Parameters → Interfaces* bağlantı numarası ve *Tender/Media → Interface Options* değişmez (bugünkü ayar kullanılır).
## 4.2 Akış 1 — Oda hesabına yazma

```
Garson: "Oda hesabı" → oda no (ve/veya ad) girer
   │
   ▼
Simphony ──(1) Sorgu: oda 214?──────────────► RS PMS
          ◄─(2) Cevap: Ahmet Yılmaz, giriş 12.05,
                çıkış 15.05, harcama izni var ───┘
   │ Garson misafiri seçer, hesabı kapatır
   ▼
Simphony ──(3) Kayıt: RVC 3, çek 1045, 1.250 TL
                (yiyecek 900, içecek 250, servis 100) ─► RS PMS
                                                         │ doğrula → pms_pos_postings
                                                         │ eşle   → pms_postings (her alt toplam ayrı işlem kodu)
          ◄─(4) Cevap: Kabul / Ret (neden) ──────────────┘
```

### Doğrulama kuralları (sırayla)
1. Mesaj daha önce işlendi mi? (`idempotency_key = rvc + çek no + tutar + zaman`) → işlendiyse ilk cevabı tekrar gönder.
2. Oda var mı, içeride (in_house) rezervasyon var mı?
3. Rezervasyonda `room_charges_allowed = true` mu?
4. Kredi limiti aşılıyor mu? (aşağıda "Kredi limiti")
5. İş günü açık mı? O gün için gece kapanışı çalışıyorsa (HATA-106) çek geçici olarak reddedilir: `N D "Gece kapanisi, tekrar deneyin"`,
   `reject_reason = night_audit_running`; aynı çekin tekrarı (kapanış bitince) yeniden değerlendirilir ve yazılır (docs/07).
6. Paylaşan rezervasyon varsa: hangi misafire yazılacağı Simphony'den gelen seçime göre.

### Kredi limiti (SORU-20 / HATA-90)
- Oda hesabına gelen çek, kasadaki limitle aynı kuralla denetlenir (`CreditLimitService`, docs/20 §6): folyonun limiti → rezervasyonun
  limiti → Genel Ayarlar → Billing → varsayılan kredi limiti. Rezervasyonda / hesapta "Kredi limiti yok" işareti (SORU-21) varsa ya da
  hiçbir limit yoksa çek kabul edilir; rezervasyonda boş limit = varsayılan limit.
- Her satır yönlendirme (routing) hedefine göre denetlenir: ör. çamaşırhane başka bir hesaba yönlendirilmişse o hesabın limiti geçerlidir.
  Hedef pencere (ör. pencere 2) henüz açılmamışsa denetim onu açmaz; çek reddedilirse ya da tekrar oynatmada (dryRun) boş pencere
  oluşmaz, pencereyi yalnız kabul edilen çekin kaydı açar.
  Aynı limit kapsamına düşen satırlar toplanır; yalnız borç artıran toplam denetlenir (iade / indirim çeki reddedilmez).
- Limit aşılırsa çek **reddedilir**: Simphony'ye `N D "Kredi limiti asildi"` döner (IFC alanı ASCII, Türkçe harfsiz). Ret kaydı
  `pms_pos_postings` (`status = rejected`, `reject_reason = credit_limit`); aynı çekin tekrarı aynı metni alır.
- Denetim kaydı: rezervasyona `pos_rejected_credit_limit` (RVC, outlet, çek no, tutar, hedef folyo, limit, kaynak, bakiye, sonrası, aşım).
- Ayar: **Genel Ayarlar → Billing → "Simphony: kredi limiti aşılırsa çeki reddet"** (`billing.pos_reject_over_limit`, varsayılan açık).
  Kapatılırsa limit POS çeklerinde denetlenmez; aşan hesaplar Kasa → Kredi Limiti Aşımları listesinde görünür.
- IFC8 log karşılaştırması (`dryRun`) aynı kuralı uygular.
- Yönlendirme kuralının kendi limit sütunu (`pms_routing_rules.credit_limit`) henüz kullanılmıyor.

### Eşleme
- Simphony çekteki tutarı **alt toplamlara** (yiyecek, içecek, servis ücreti, vergi, bahşiş, indirim) bölerek gönderir.
- `pms_pos_revenue_mappings`: (outlet, alt toplam no) → işlem kodu. Örnek: RVC 3 / 1 → `2010 Restoran Yiyecek`.
- Yönlendirme kuralları (`pms_routing_rules`) uygulanır: "Şirket yalnız odayı öder" ise restoran harcaması misafirin penceresine gider.
- **Paket harcama hakkı (allowance):** rezervasyonun açık hakkı (paket elemanı `is_allowance`, gece kapanışında açılır) çekin eşleşen
  satırlarının netiyle kullanılır; karşılanan kısım eksi `allowance` kaydı, aşan kısım misafire. İptal önce o çekte misafirin ödediği kısmı azaltır, kalanı hakka geri verir (HATA-129, docs/03).
  Kredi limiti denetimi çekin tamamına göre yapılır (hak düşülmeden).

### Ters kayıt
Simphony'de iptal edilen ya da düzeltilen çek, eksi tutarlı yeni kayıt olarak gelir (Fidelio'da olduğu gibi). Folyoya eksi satırlar yazılır;
orijinal satırlar olduğu gibi kalır.

| Durum | Gelen istek | Folyoya yazılan |
|---|---|---|
| Kalem iptali (kapanmış çek yeniden açılıp kalem silinir) | İptal edilen kalem eksi | O kalemin kodu eksi |
| Odaya yazılmış çekin iptali | Bütün satış ve indirim kalemleri ters işaretli | Her satırın tersi; çekin folyodaki toplamı sıfır |
| Error correct ve yeniden yazma | +180, −180, yine +180 | Üç satır, net +180 |
| Bölünmüş ödemenin iptali | Ödenen pay eksi, kalemler eksi | Kalemlere aynı oranla eksi |
| Oda dışı ödemenin iptali (ör. Visa) | Eksi tutar | Sanal hesapta satış eksi, ödeme artı; bakiye 0 |

- **Çıkış sonrası iptal reddedilir — otel kararı (15.12.2026):** çıkış yapmış misafirin çekine gelen iptal "Guest not found" ile reddedilir.
  Kapanmış folyo değişmez. Kasiyer iptali Simphony'de başka bir ödeme tipiyle kapatır, muhasebe elle düzeltir. IFC8 log yolunda Fidelio'nun
  kabul ettiği böyle bir kayıt folyoya yazılmaz, POS kaydında "not_posted:room_not_found" olarak görünür.
- Kişi sayısı iptalde eksi gelebilir (kayıtta saklanır).
- Çekin iş günü tarihi (YYYYMMDD) geçersizse (ör. 20261399) istek "Invalid date" ile reddedilir. POS kaydı `invalid_date` nedeniyle,
  tarihsiz yazılır; folyoya bir şey geçmez. IFC8 log aktarımında geçersiz tarih boş bırakılır.
- Aynı istek aynı anda iki dinleyiciye gelirse (iki süreç) ikincisi hata cevabı almaz: ilk kaydın cevabı ("P") aynen döner, tek kayıt yazılır.
  Böylece kasiyer "hata" görüp çeki başka ödeme tipiyle yeniden kapatmaz. IFC8 logu aynı anda iki kez okunursa da tek kayıt kalır.
- Aynı istek bağlantı kopup yeniden gelirse çift kayıt olmaz. Ancak arada aynı çekte başka bir kayıt (iptal) olduysa, aynı tutarla yeniden
  gelen istek yeni kayıttır.
- IFC8 log yolunda her istek kendi log zamanıyla ayrılır; dosya baştan okunursa çift kayıt olmaz.

**Dövizli gelir kodları (Fidelio "Interface Dept. Code - Currency Links").** Departman kodunda döviz seçiliyse (ör. casino kodları
670–672, 680–682, 690–692 → USD) Simphony'nin gönderdiği tutar o dövizdedir: her satır günün folyo kuruyla (`posting_rate`) otelin para
birimine çevrilir, döviz tutarı ve kur kayıtta (`foreign_amount`, `exchange_rate`) saklanır. Kredi limiti çevrilmiş tutarla denetlenir;
Simphony'ye kendi tutarı döner. O günün kuru yoksa kayıt reddedilir ("USD kuru yok").

## 4.3 Akış 2 — Satışların aktarılması (bütün çekler)

Oda hesabına yazılanlar Akış 1 ile zaten gelir. Nakit, kredi kartı ve diğer ödemelerle kapanan **bütün satışlar** için Oracle'ın sunduğu yollar:

| Yöntem | Ne gelir | Ne zaman | Gerekenler | Değerlendirme |
|---|---|---|---|---|
| **A. Reporting & Analytics BI API** (REST) | Çek çek, ürün ürün (`getGuestChecks`), günlük toplamlar: ödeme tipi, vergi, indirim, servis, ürün, RVC (`get…DailyTotals`), tanımlar (RVC, ürün, ödeme tipi, vergi) | Gün içinde istenen sıklıkta (ör. 15 dk) ve gün sonunda | R&A'da BI API hesabı (kurum kodu, kullanıcı, istemci kimliği), sunucudan R&A adresine erişim | **Önerilen.** Oracle'ın bu iş için yaptığı yol; Simphony kasalarını etkilemez |
| B. Enhanced PMS arayüzü, ödeme tiplerini bağlayarak | Her ödeme anında: satış/indirim/servis/vergi kırılımı + fiş dökümü | Anlık | Nakit/kart ödeme tiplerinin arayüz bağlantısı açılır | Gerçek zamanlı ama **PMS'e bağımlılık yaratır**: arayüz cevap vermezse kasada nakit/kart kapanışı da takılabilir. Ancak Oracle'ın R&A erişimi yoksa |
| C. R&A zamanlanmış rapor (CSV/Excel) | Günlük satış, ödeme tipi, RVC özetleri | Günde bir | R&A'da zamanlanmış rapor + paylaşılan klasör/e-posta | A yoksa geçici yol |
| D. Simphony veritabanından okuma | Her şey | İstenen sıklıkta | Veritabanı kullanıcısı | Oracle desteklemez, sürüm yükseltmede bozulabilir — **kullanılmayacak** |

### Önerilen akış (A)
```
Simphony 18 ──► R&A (Reporting & Analytics) ──(BI API, REST)──► RS PMS: pms:simphony-sync (zamanlanmış görev)
                                                                 ├─ tanımlar: RVC, ödeme tipi, vergi, indirim, servis, ürün grupları
                                                                 ├─ 15 dk'da bir: kapanan çekler (getGuestChecks) → pms_pos_checks / satırlar
                                                                 └─ gün sonu: günlük toplamlar → pms_pos_daily_sales (+ satırlar)
```
- **Mutabakat (gece kapanışında):** R&A'daki "oda hesabı" ödeme toplamı = o gün Akış 1 ile folyolara yazılan toplam. Fark varsa uyarı ve çek listesi.
- **Logo:** oda hesabı **dışındaki** ödemelerle kapanan satışlar outlet ciro fişi olarak gider (oda hesabındakiler folyodan gider; çift kayıt olmaz).
- **Raporlar:** outlet × gün × ödeme tipi cirosu, ürün grubu satışları, kişi başı ortalama — RS PMS'te ve RS ONE'da aynı veriden.

> **Karar gerekli:** Simphony cirosu bugün Logo'ya başka bir yoldan gidiyorsa Akış 2'nin Logo kısmı kapatılır, yalnız rapor ve mutabakat için kullanılır.

## 4.4 Outlet tanımları

- Outlet'ler `pms_outlets`'te tutulur; `simphony_rvc_number` ile eşleşir. Ekran: **Ayarlar → Outlet'ler** (açma, düzenleme, kopyalama,
  silme/pasife alma, sıralama; outlet'e bağlı departman kodlarının seçimi; varsayılan kod).
- Rocks Hotel outlet'leri — Simphony EMC *Revenue Centers* listesinden (RVC no = listedeki "#"; "RVC ID" sütunu 41, 42 … Simphony'nin iç numarasıdır):

  | RVC | Simphony adı | RS PMS | Departman kodları |
  |---|---|---|---|
  | 1 | LA HABANERA | HABE | 395–399, 544–546; banket: 440–442, 500–502, 610–612, 620–622 |
  | 2 | L HIRONDELLE | HIRO | 385–388, 450–452, 543 |
  | 3 | CAFE ROCKS | CAFE | 320–328 |
  | 4 | POOL BAR | POOL | 330–338 |
  | 5 | MINIBAR | MINI | 350–358 |
  | 6 | ROOM SERVICE | RSVC | 340–348 |
  | 7 | BANQUET | BANQ | 370–378 |
  | 8 | SPA CENTER | SPA | 513–515, 526–528, 547–549 |
  | 9 | LAUNDRY | LAUN | 510–512 (çamaşırhane: aşağıya bakın) |
  | 10 | CASINO | CASI | 670–692 |
  | 11 | KUAFOR | KUAF | 640–642 |
  | 12 | CATCH SEAFOOD | CTCH | 650–661 |
  | 13 | ONYX | ONYX | 480–488 |
  | 14 | BYBLOS | BYBL | 700–722 |
  | 15 | ROCKS PATISSERIE | PATI | 820–832 |
  | 16 | SIRALI ET | SIRA | 490–495 |
  | 17 | LYRA | LYRA | 810–818, 117–119 |
  | — | (Simphony'de yok) | DRAG Dragon Rest | 410–411 — elle kayıt |

  > Doğrulanacak: PMS mesajındaki "Revenue Center Number" Oracle belgesine göre RVC numarasıdır ("#"). IFC8 ayarındaki RVC → departman
  > kodu eşlemesiyle teyit edilecek; farklıysa outlet ekranından düzeltilir.
- **Çamaşırhane (HATA-90, otel kararı):** ayrı gelir merkezi; girişler Simphony'den gelir, PMS'te çamaşırhane ekranı yok (B3 iptal; `pms_laundry_*` tabloları kullanılmıyor, docs/eksikler.md).
  - RVC 9 → outlet `LAUN`. Satış kalemi 7 "LAUNDRY" (her outlet'te) → `510 Laundry`; diğer kalemler outlet'in varsayılan kodu 510'a.
    İndirim → `511 DISC Laundry` (Adjustment Dept), iade düzeltmesi `512 REBATE Laundry`. KDV %16 (Fidelio P4556), kodun vergisinden.
  - Varsayılan ürünler (Suite8 Articles, `pms_articles`, ürün grubu `LAU`): `5101 Laundry`, `5102 Dry cleaning`, `5103 Pressing (Ütü)`.
    Hepsi 510 kodunda, fiyat 0 (tutar girilir). Kodlar departman kodundan türetildi (510 + sıra); Fidelio'da kuru temizleme / ütü için
    ayrı departman kodu yok (510–519 dolu). Ayrı kod istenirse boş aralık 503–509 ya da 535–542'dir.
  - Raporlar: Departman toplamları raporunda 510–512 ayrı satır; kayıtlar `outlet_id = LAUN` taşır. Kredi limiti kuralı çamaşırhane
    çeklerine de uygulanır. Billing Instruction `LA Laundry` (510, 511, 512) ile çamaşırhane başka hesaba yönlendirilebilir.
- İlk kurulumda Simphony'deki RVC listesi içe aktarılır, sonra PMS'te işlem kodlarına eşlenir.
- RS ONE'daki SPA ve restoran departmanları da outlet olarak tanımlanır (`source_system = rsone`), böylece tüm harcamalar aynı raporda görünür.

## 4.5 Teknik

- **Yapıldı:** `php artisan pms:simphony-listen` — MF_ENH protokolü (docs/simphony-protokol.md): sürüm, oda sorgusu, rezervasyon ve misafir
  detayı, oda hesabı (misafir seçimi → kayıt → fiş dökümü), oda dışı ödemeler (satış kaydı), tekrar gönderime aynı cevap, bölünmüş ödemede
  oranlama, ping. Satış kalemi → departman kodu eşlemesi `pms_pos_revenue_mappings` tablosundan; eşleme yoksa outlet'in varsayılan kodu,
  indirim için kodun düzeltme kodu (Adjustment Dept). Gerçek TCP bağlantısıyla, logdaki diyalog oynatılarak denendi.
- Eski not: Dinleyici: `php artisan pms:simphony-listen` (Supervisor altında sürekli çalışır). Standart ve Enhanced protokolü konuşur; ping'e
  cevap verir; aynı sıra numarası + `R` gelirse son cevabı tekrarlar. Her mesaj önce `pms_pos_messages`'a ham olarak yazılır, sonra işlenir.
- Bozuk çerçeve dinleyiciyi durdurmaz (denetim 12):
  - Geçersiz UTF-8 ham kayıtta Windows-1254 olarak okunur.
  - Kayıt hatası raporlanır, çerçeve yine cevaplanır.
  - Bir çerçevede beklenmeyen hata olursa o çerçeve atlanır, sonraki işlenir.
- Satış aktarımı: `php artisan pms:simphony-sync` (zamanlanmış görev; BI API).
- Cevap süresi hedefi: < 1 saniye (Simphony'nin zaman aşımı içinde). İşlem tek veritabanı işlemiyle yapılır, Redis kilidi folyo bazında.
- Bağlantı canlılık mesajları (heartbeat) `last_heartbeat_at`'i günceller; 5 dakika gelmezse yönetici ekranında uyarı.
- İzin verilen IP listesi (`allowed_ips`) dışından gelen bağlantı reddedilir.

## 4.6 Otelden istenenler (Simphony)

| # | Ne | Nereden | Ne için |
|---|---|---|---|
| 1 | EMC *Setup → Interfaces* → PMS arayüzü kaydının **General** ve **Options** sekmelerinin ekran görüntüsü | Simphony EMC | Standart mı Enhanced mı; port, zaman aşımı, 2/9 haneli kasa no, 3/5 haneli RVC, 8 haneli çek no, prorate seçenekleri |
| 2 | EMC *RVC Parameters → Interfaces* ve oda hesabı ödeme tipinin (*Tender/Media → Options → Interface Options*) ekran görüntüsü | Simphony EMC | Hangi RVC'ler ve ödeme tipleri PMS'e bağlı |
| 3 | ~~RVC listesi~~ ✓ alındı | EMC *Revenue Centers* | Outlet'lere Simphony RVC no girildi |
| 4 | Satış toplamı (Sales Itemizer) 1–16 ve vergi (Tax) 1–8 tanımları | EMC *Descriptors → Sales Itemizers*, *Tax Rates* | Satış kalemleri alındı (1 YIYECEK … 8 KUAFOR, eşleme docs/simphony-protokol.md §6); vergi kalemi adları bekleniyor |
| 5 | IFC8'in Simphony tarafı ayarı (sürücü, port) | IFC8 yapılandırması | Bugünkü port ve protokolü teyit |
| 6 | Reporting & Analytics erişimi var mı? Varsa BI API hesabı (kurum kodu, API kullanıcısı) | Simphony yetkili servisi | Satış aktarımı (Akış 2) |


## 4.7 Kaynak: IFC8 log klasörü (Fidelio canlıyken)

Ayarlar → **Simphony (POS)** ekranında veri kaynağı seçilir:

| Kaynak | Nasıl çalışır | Ne zaman |
|---|---|---|
| **Simphony'den doğrudan** | Simphony RS PMS'e TCP ile bağlanır (MF_ENH, `pms:simphony-listen`, ayrı cron satırı); oda sorgusunu RS PMS cevaplar, ücreti RS PMS yazar | Fidelio kapatılınca |
| **IFC8 log klasöründen** | Fidelio canlı kalır; IFC8'in yazdığı `M87POS_SPH_IFC1_AA.GG.RTF` dosyaları okunur (`pms:simphony-ifc8-import`, zamanlayıcı her dakika başlatır, dakika boyunca 10 sn'de bir okur). Simphony'ye dokunulmaz | Paralel dönem |
| **Aktarıcı** | Simphony RS PMS'e bağlanır, RS PMS her iletiyi aynen IFC8'e geçirir ve kopyasını alır (§4.8) | Paralel dönem, log klasörü yetmezse |

Ekrandaki durum (Düşük t): **Çalışıyor / Çalışmıyor** dinleyicinin (doğrudan) ya da okuyucunun (log klasörü) "çalışıyorum" kaydından
(`Heartbeat`, `heartbeat.simphony`) gelir; Arka plan servisleri ekranıyla aynı sınır (2 dk). Çek / ileti gelmemesi durum değildir:
dinleyici çalışırken 2 dakikadan uzun süredir ileti yoksa yanında "(N dakikadır çek / ileti gelmedi)" bilgisi yazılır.

Logda okunanlar (Fidelio'nun XML'i, RTF satırı `\par [AA.GG/SS:DD:SS]#0/1 <= <PostRequest …/>`):

- **PostRequest** — Simphony'nin kayıt isteği: `RoomNum` (oda hesabında), `TotalAmount` (kuruş; iptalde eksi), `PaymentMethod` (601 oda, 131 nakit, 231 kart, 403 …),
  `SalesOutlet` (RVC), `CheckNum`, `Covers`, `SubtotalN` / `DiscountN` / `TaxN` (kalem no ile), `UserID` (garson), `WSNum` (kasa), `PostNum`, `Date` (yyaagg), `Time`.
- **PostAnswer** — Fidelio'nun cevabı; aynı kasa (`WSNum`) ve sıra (`PostNum`) ile isteğe bağlanır. `AnswerStat` OK → kabul, NG → ret (`ClearText` nedeni).
  Oda dışı ödemede `RoomNum` Fidelio'nun sanal hesabıdır (9901 POS CASH, 9902 POS). Oda sorgusunun (PostInquiry) cevapları atlanır.
- **GuestCheckdetail** — fiş metni (satır ayracı `\u9689?` = ◙); hemen önceki isteğe eklenir.

Her istek bir kez kaydedilir (`pms_pos_postings`, kaynak `ifc8`): anahtar çek tarihi / saati + kasa + sıra + çek no + ödeme tipi + tutar + log zamanı
(aynı çekte iptal, düzeltme ve bölünmüş ödeme ayrı istektir). IFC8 dosyanın sonuna ekler ama her yazışta son satırın biçim kodlarını ve
kapanış `\par }` satırını yeniden yazar; bu yüzden son log satırı bir sonraki okumaya kalır. Dosya baştan yazılırsa (ilk 4 KB değişirse) baştan okunur.
28.11–01.12.2026 logu ile denendi: 516 istek, 516 kabul, 503 fiş, baştan okumada çift kayıt yok.

**Folyoya da yaz** kapalıyken yalnız satış kaydı tutulur (Fidelio zaten yazıyor). Açılırsa kabul edilen oda hesapları odadaki misafirin
1. folyosuna (birden çok misafir varsa Fidelio'nun cevapladığı soyada göre), diğer ödemeler ödeme tipinin hesabına doğrudan bağlantıdaki
eşlemelerle yazılır; yazılamazsa kayıt kabul kalır, nedeni `not_posted:…` olarak görünür.
Çek satırı isteğiyle birlikte **bekliyor** (`not_posted:pending`) yazılır. Bu işaret folyo kaydıyla aynı işlemde silinir (denetim 7).
Yazma yarıda kalırsa (veritabanı hatası, süreç düştü) satır bekleyen kalır ve sonraki okumada yeniden yazılır. Aynı log yeniden okunduğunda
"çift" sayılıp atlanmaz. Hata raporlanır, okuma durmaz. Ayarlar → Simphony'deki son kayıtlarda nedeniyle görünür.
Gece kapanışı sürerken gelen çek (`not_posted:night_audit_running`, HATA-106) isteğiyle saklanır ve kapanış bittikten sonraki ilk okumada
kendiliğinden folyoya yazılır (aynı idempotency anahtarı: iki kez yazılmaz; Suite8 IFC'nin NE'den sonra bekleyen kayıtları göndermesi gibi). Bekleme
folyo kapısıyla aynı kurala bağlıdır (HATA-128): yalnız otelin şimdiki iş gününü kapatan kapanış bekletir; iş günü ilerledikten sonra kesilen
kapanış ya da takılı kapanış (`stale_allows_postings` açık) çekleri tutmaz.

**Gölge çalışma (paralel dönem).** Fidelio Simphony'ye cevap vermeye devam eder; RS PMS yalnız logu okur. Geçiş Merkezi kipi veri
aktarımı ya da paralel dönemken *Folyoya yaz* açık olsa da çek RS PMS folyosuna **yazılmaz**: asıl folyo Fidelio'dadır, bakiye oradan
aktarılır; yazılsaydı çift olurdu. Çek kabul kalır, nedeni `not_posted:parallel` (ayar ekranında ve Geçiş Merkezi'nde nedeni yazar).
Geçiş tamamlanınca yeni çekler kendiliğinden yazılır; paralelde okunan çekler (o sırada bekleyen kalanlar dahil) sonradan toplu
yazılmaz. Mutabakat (Miscellaneous → Mutabakat, *POS çekleri*) oda başına üç toplamı karşılaştırır (paralel dönemin çekleri RS PMS
folyosuyla karşılaştırılmaz):

- IFC8'de kabul edilen çek;
- RS PMS folyosuna yazılan;
- Fidelio'nun kaydı.

Folyoya yazılamayan çek (oda bulunamadı, açık folyo yok) ayrı satırda görünür. Modül anahtarları Geçiş Merkezi'nde (docs/18).

**Sunucudan klasöre erişim.** IFC8 klasörü Windows'ta `C:\FIDELIO\IFC8\SPH`. RS PMS sunucusu bunu salt okunur paylaşım olarak bağlar (root):

```
mkdir -p /mnt/ifc8/SPH
mount -t cifs //IFC8-SUNUCU/SPH /mnt/ifc8/SPH -o ro,username=pmsread,uid=pms,gid=pms,iocharset=utf8,vers=3.0
```

Kalıcı olması için aynı satır `/etc/fstab`'a (şifre `credentials=/root/.ifc8-cred` dosyasında) yazılır. Ekranda klasör yolu `/mnt/ifc8/SPH`,
dosya kalıbı `M87POS_SPH_IFC*.RTF` girilir; ekran klasörün okunduğunu ve son dosyayı gösterir, **Şimdi oku** zamanlayıcıyı beklemeden okur.

Sağlamlık (gözden geçirildi): günü bitmiş dosyanın (yenisi açılmış, 10 dakikadır yazılmıyor) son satırı da okunur; önceden günün son
çeki "bir sonraki satır"ı bekleyip kaybolabiliyordu. Klasörde hiç log yoksa (paylaşımın bağlantısı düşünce yerinde boş klasör kalır) ekran
ve `pms:health` uyarır.

## 4.8 Aktarıcı: Simphony aynı anda hem Fidelio'ya hem RS PMS'e

Soru: "Simphony'den verileri nasıl doğrudan alırız; hem Fidelio'ya hem bizim sisteme nasıl yazar?"

**Kısa cevap:** Simphony bir ödemeyi tek arayüze gönderir. Çift yazma Simphony'de açılacak bir seçenek değildir; araya giren bir aktarıcı ya da
IFC8 logu ile olur.

| Yol | Ne gelir, ne kadar gecikmeyle | Fidelio'ya / kasaya etkisi, arıza | Otelden gereken | Dayanak ve karar |
|---|---|---|---|---|
| **1. Aktarıcı** (Simphony → RS PMS → IFC8) | Oda sorgusu dışındaki bütün arayüz kayıtları, Fidelio'nun cevabı, fiş; yaklaşık 2 sn | Cevap Fidelio'nundur. Ama RS PMS sunucusu kasa ile Fidelio arasına girer: **sunucu ya da aktarıcı durursa oda hesabı durur** (süreç 2 sn'de kalkar; sunucu kapalıysa EMC'de eski adrese dönülür) | EMC #101'in adresi, Service Host yeniden başlatma, güvenlik duvarı | F16307 s. 1-1: Simphony TCP istemcidir, karşı tarafın adresi / portu ayardır, kopunca yeniden bağlanır. Oracle "aktarıcı" tarif etmez; bizim çözümümüzdür. **Yapıldı, kapalı gelir** |
| **2. IFC8'in ikinci sisteme göndermesi** | — | — | — | E94145 XML POS belgesi, *Client/Server*: arayüz "yalnız tek uygulamayla" konuşur, portta tek istemci. Yayımlanmış IFC8 belgelerinde (XML POS, FIAS 2.25, OPERA IFC8) çoğaltma ayarı yok. **Yok sayılır** |
| **3. Simphony'de ikinci arayüz kaydı** | Yalnız o arayüze bağlı ödeme tipleri | Aynı ödeme iki yere **gitmez**: ödeme tipinde tek *Interface Link* seçilir | #102 kaydı, ayrı ödeme tipi | F12084 s. 3-2 / 3-3 (RVC'de 1–16 bağlantı no, ödeme tipinde biri). **Yalnız deneme için** |
| **4a. R&A BI API** | Bütün çekler, ürün satırlarıyla. Oracle örneği 15 dk'da bir sorar; gecikme süresi yazmaz | Kasaya ve Fidelio'ya etkisi yok. Oda / misafir kabulünü vermez, folyoya yazma yolu değildir | R&A'da BI API hesabı (*Sales and Operations* yetkisi). Oteldeki R&A sürümünün ve lisansının uygunluğu Oracle'a / yetkili servise sorulur | BI API 20.1, *Real-Time Guest Check Transaction Data*. **Ciro için önerilen** (§4.3 A); erişim bekleniyor |
| **4b. Transaction Services (Gen 1)** | Açık ve kapalı çeklerin özeti, ayrıntısı; sorarak. 18.1'den beri `GetChecks` + `IncludeClosedCheck` | Fidelio'ya etkisi yok; sorgular Simphony sunucusuna yük olur. Fidelio'nun cevabını vermez | Ayrı lisans (Simphony Transaction Services, L101379 / L101380) ve API kasası tanımı | F11773 (18.2) s. 3-5, F10217 lisans kılavuzu. **Gerekmez** (R&A olmazsa ikinci seçenek) |
| **4c. Transaction Services Gen 2** | Çekler, REST | — | Simphony 19.2+ ve Oracle bulutunda barındırma | Simphony 19.5 yapılandırma kılavuzu, *Transaction Services*. **18'de yok** |
| **4d. Import/Export API** | Tanımlar | — | — | F12083 (18.2) tanım aktarımı içindir, çek / satış anlatmaz. **Uygun değil** |
| **5a. IFC8 log klasörü** (§4.7) | 1 ile aynı içerik; yaklaşık 10–20 sn | **Hiçbir etkisi yok**; durursa yalnız RS PMS geç alır, sonra kaldığı yerden okur | Klasörün salt okunur paylaşımı | Gerçek log. **Yapılmış, paralel dönem için önerilen** |
| **5b. Ağ kopyası** (port mirroring) | 1 ile aynı baytlar, anlık | Etkisi yok; paket kaçarsa geri istenemez, kayıt sessizce eksilir | Yönetilebilir anahtar, sunucuda ikinci ağ kartı, paket birleştirme yazılımı | Oracle belgesi yok. 5a aynı bilgiyi daha sağlam verir. **Seçilmedi** |
| Simphony veritabanını okuma | — | — | — | Desteklenmez. **Kullanılmaz** |

**Öneri.** Paralel dönemde **IFC8 log klasörü (5a)**: çift yazma bugün bununla olur ve kasaya hiçbir risk eklemez. Aktarıcı (1) iki
durumda açılır: klasör paylaşılamıyorsa ya da 10–20 saniyelik gecikme gerçekten sorunsa. Aktarıcının bir yararı da geçiştir: EMC zaten RS
PMS'i gösterdiğinden geçiş gecesi yalnız kaynak *Doğrudan* yapılır. Bütün ciro için R&A BI API (4a) ayrıca istenir.

### Aktarıcı nasıl çalışır

```
Simphony (192.168.200.9) ──► RS PMS :5010  aktarıcı ──► IFC8 (192.168.200.11:5010) ──► Fidelio
                         ◄── cevap aynen ◄──          ◄──
                                   │ kopya (boru, beklemez)
                                   ▼
                     yazıcı süreç → storage/app/simphony-relay/journal-YYYYAAGG.jsonl → pms:simphony-relay-import → pms_pos_postings
```

- `scripts/simphony-aktarici.php` Laravel'i ve veritabanını hiç yüklemez. Uygulama güncellenirken, bakımdayken, MariaDB kapalıyken aktarır.
- Baytlar değiştirilmeden iletilir; RS PMS hiçbir zaman cevap üretmez. Kopya iletimden **sonra** ayrı yazıcı sürece verilir: disk donsa
  ya da dolsa kasa beklemez. Bekleyen kopya bellekte en çok 16 MB'dır; aşarsa ileti sayılarak atılır ve sağlık ekranında görünür.
- Her Simphony bağlantısına bir IFC8 bağlantısı açılır. **Simphony bağlanmadan IFC8'e bağlanılmaz.** İzin listesinde olmayan adres IFC8'e
  ulaşmadan kapatılır; liste boşsa kimse kabul edilmez.
- IFC8 kapalıysa Simphony'nin bağlantısı kapatılır. Bugünden tek fark: bağlantı önce kurulur, hemen (en geç 5 sn) kapanır; bugün hiç
  kurulmuyor. Simphony'nin kasada göstereceği ileti denemede görülecek.
- Kabul / ret Fidelio'nun cevabındandır. 10 dakika cevap gelmeyen istek **ret, `no_answer`** görünür: Fidelio yazmış olabilir, elle bakılır.
- `R` bayraklı tekrar ikinci kayıt olmaz. Aynı çekte iptal ve yeniden yazma ayrı isteklerdir.
- Kaynak değişince aynı çek iki yoldan okunabilir: çek + kasa + ödeme tipi + tutar + sonuç aynı ve saatler en çok 10 dakika ayrıysa bir
  kez kaydedilir (bire bir eşlenir).
- **Eksik tamamlama:** aktarıcı bir süre kopya alamadıysa EMC eski adrese döndükten sonra kaynak *IFC8 log klasörü* yapılır; log kaldığı
  yerden okunur, yalnız eksik çekler eklenir.
- Folyo ve paralel dönem kuralları §4.7 ile aynıdır (`not_posted:parallel`).
- Kopya dosyaları misafir adı içerir: yalnız uygulama kullanıcısı okur (0600), yedeğe girmez. Öteki loglarla
  aynı süre saklanır (Genel ayarlar → Gece kapanışı → log silme günü, otelde 999; 0 = hiç silinmez); işlenmemiş dosya silinmez.
- Kasa bağlıyken kaynağı / adresi değiştirmek ekranda ayrıca onay ister; Geçiş Merkezi'nden değiştirilemez.
- Ölçüm (geliştirme makinesi, aynı makinede sahte IFC8): eklenen gecikme orta değerde 0,2 ms'nin altında. Gerçek ağda ayrıca bir ağ turu eklenir.

Kurulum, deneme ve geri dönüş: docs/28 §28.9.

Kaynaklar: Oracle Help Center — Simphony PMS Interface Reference 18.2 (F12084), Simphony Enhanced PMS Interface Specifications (F16307),
Reporting and Analytics Business Intelligence API Guide 20.1.
Aktarıcı araştırması: Simphony 18.2 kitaplığı (F12084, F16307, F11773, F12083, F10217), Simphony 19.5 Configuration Guide (Transaction Services),
R&A BI API 20.1, IFC8 belgeleri E94145 (XML POS, FIAS 2.25, OPERA IFC8).
