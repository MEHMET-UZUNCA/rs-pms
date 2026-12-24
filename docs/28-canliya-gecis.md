# 28. Canlıya geçiş günü (runbook)

Fidelio Suite8'den RS PMS'e geçiş gecesi ve sonraki ilk hafta için adım adım yapılacaklar. Ayrıntılar ilgili bölümlerdedir; burada
yalnız sıra, sorumlu ve bağlantı verilir:

- Sunucu: docs/15.
- Geçiş Merkezi ve kipler: docs/18.
- Fidelio verisi: docs/06.
- Simphony: docs/04.
- Santral / TV (FIAS): docs/16.
- Kimlik tarama: docs/23.
- Logo: docs/05.
- Güvenlik: docs/27.

Rollerin kısaltmaları:

- **IT**: otelin bilgi işlemi / RS PMS kurulumunu yapan.
- **FOM**: ön büro müdürü.
- **Gece**: gece müdürü (night auditor).
- **Muhasebe**: otel muhasebesi.

## 28.1 Geçişten önce (en geç bir gün önce)

Önce otomatik denetimi çalıştırın:

```bash
cd /var/www/rs-pms && sudo -u www-data php artisan pms:golive-check
```

`pms:golive-check` iki parçadır:

1. **`pms:health`'in bütün satırları** (docs/15 §15.12; aynı kod, `App\Support\Health\SystemHealth`):
   - servis sinyalleri: zamanlayıcı, kuyruk, Simphony, santral / TV — etkin olanlar;
   - gece kapanışı;
   - disk boş alanı;
   - veritabanı / dosya yedeği ve ikinci kopya;
   - tarama paylaşımı.
2. **Yalnız geçişe özgü satırlar** (aşağıdaki tablo).

Çıktı:

- Her satırı **TAMAM / UYARI / HATA** olarak basar.
- **HATA** varsa çıkış kodu 1 olur; HATA kalmadan geçilmez.
- **UYARI** geçişi durdurmaz, ama her birine bakılıp karar not edilir.

Geçişe özgü satırlar:

| Denetim | HATA / UYARI | Nerede düzeltilir |
|---|---|---|
| `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` var | HATA | `.env`, docs/15 §15.2 / §15.8 |
| `APP_URL` https, oturum çerezi `Secure` | HATA | docs/15 §15.3, §15.7a (G-6) |
| CSP uygulanıyor mu (`CSP_ENFORCE`) | UYARI | İlk gün Report-Only kalır; §28.6'da karar verilir (docs/27 §27.7) |
| E-posta (`MAIL_MAILER` log / array değil) | HATA | `.env` SMTP; bir onay mektubu gönderip deneyin |
| Ortak önbellek (array değil) | HATA | `CACHE_STORE=redis` ya da `database` |
| Kuyruk `sync` değil | UYARI | `QUEUE_CONNECTION` |
| Yedeğin ikinci yeri (`BACKUP_COPY_PATH`) girilmiş | HATA | docs/15 §15.6. Yedeklerin yaşı ve kopyası `pms:health` satırlarında |
| Simphony arayüzü etkin | HATA | docs/04, Ayarlar → Simphony. Çalışıp çalışmadığı `pms:health`'te |
| Santral / TV arayüzü etkin | UYARI | docs/16, Ayarlar → Arayüzler |
| Kimlik tarama klasörü açık | UYARI | docs/23. Paylaşımın bağlı olup olmadığı `pms:health`'te |
| Rota izin matrisi: yetki denetimsiz rota yok | HATA | `pms:route-permissions` (docs/27 §27.2) |
| Etkin kullanıcı var | HATA | `pms:import-users`, Ayarlar → Kullanıcılar |
| Herkes ilk şifresini değiştirdi | UYARI | Kullanıcı ilk girişte |
| Logo firma / dönem girildi | UYARI | Genel ayarlar → Logo (otel Logo bilgilerini verince; docs/05) |

Elle bakılacaklar:

- [ ] docs/15 §15.8 kontrol listesinin tamamı. Ayrıca bir yedek deneme veritabanına geri yüklendi.
- [ ] Kullanıcılar ve roller (IT + FOM):
  - Her personelin tek kullanıcısı ve doğru rolü var; tesis ataması yapıldı.
  - Kullanıcı yönetimi yalnız SUP / IT1'de (G-9).
  - Ayrılan personelin hesabı pasif.
- [ ] Web API anahtarları (varsa) süreli ve yalnız gereken kapsamla verildi: `pms:api-client --list` (docs/11, G-5).
- [ ] Genel ayarlar otelle birlikte gözden geçirildi; "Varsayılan (Suite8)" kararları docs/24–26'da.
- [ ] Logo (Muhasebe):
  - Hesap eşlemeleri girildi.
  - Yöntem XML.
  - Eksik eşleme gece kapanışını durdurmaz (`block_audit_on_missing_mapping` kapalı); eşlemeler tamamlanınca açılır (docs/05).
  - Logo kullanıcı adı ve şifresi **girilmez**; otel verdiğinde ekrandan, şifreli girilecek.
- [ ] Ekran ve klavye kabul testi otel bilgisayarlarında yapıldı (docs/13).
- [ ] Mutabakat son birkaç gündür temiz: Geçiş Merkezi paralel dönem, docs/18 §5.
- [ ] Geçiş gecesi için Fidelio'dan alınacak listeler hazır. Bunlar geri dönüşte de gerekir:
  - içerideki misafirler ve bakiyeleri;
  - yarının gelişleri;
  - açık cari hesaplar (A/R).

### 28.1a Saat dilimi: bir kerelik çevirme (HATA-142)

> **Canlı sıfırdan kuruluyor (22.12.2026):** canlıda veri yok, kurulum git ile sıfırdan yapılır (docs/15 §15.14). Aşağıdaki çevirme
> (`pms:timezone-shift`) bu durumda **gerekmez**; yalnız saat dilimi tabloları (aşağıda "Sıra" 2. adım) root ile bir kez yüklenir.
> Bölüm, UTC ile çalışmış eski bir veritabanı için kalır.

**Varsayılan (Suite8): her şey otel yerel saatinde.** Uygulama `APP_TIMEZONE` ile çalışır (varsayılan `Europe/Nicosia`, `config/app.php`):

- Ekranlar, uyandırma saati denetimi, santral / TV'ye giden tarih-saat (`DA` / `TI`), raporlar ve zamanlanmış işler bu saattedir.
- Veritabanı oturumu da aynı bölgeye ayarlanır (`App\Support\DbTimezone`). Bunun için MariaDB'ye **saat dilimi tabloları** yüklenmelidir.
  Yüklü değilse oturum o anki sabit farkı (+02:00 / +03:00) kullanır ve yaz / kış geçişinde saatler bir saat kayabilir.
  `pms:health` bu durumda **UYARI** verir ("Saat dilimi" satırı). Tesisin saat dilimi farklıysa da uyarır; uygulama UTC ise HATA verir.
- İş günü (business date) saatten bağımsızdır, gece kapanışı tesis saat dilimini kullanır.

Uygulama daha önce UTC ile çalıştıysa (HATA-142'den önceki kod), eski kayıtların saatleri bir kez çevrilir. Bu sırada iki durum olabilir:

- **Yeni kod henüz canlıda değil:** bütün kayıtlar eski (UTC).
- **Yeni kod canlıda çalışmış:** veritabanı karışıktır. Eski satırlar UTC, sonrakiler otel saatiyle yazılmıştır.

İkisini ayıran **kesim anıdır** (cut-over): yeni kodun yazmaya başladığı an. Komut yalnız bundan **önce** yazılan satırları çevirir.

**Kesim nereden gelir** (öncelik sırasıyla):

1. `--before="YYYY-MM-DD SS:DD"` seçeneği. Otel saatiyle yazılır; sonuna `Z` eklenirse UTC kabul edilir.
2. Yarım kalan çevirmenin kesimi.
3. Güncellemenin kaydettiği an (`pms_settings` `timezone_shift.cutover`, bir kez kaydedilir). Bu anı `scripts/guncelle.sh` kaydeder:
   eski dinleyiciler ve kuyruk durdurulduktan hemen sonra, site açılmadan. O anda UTC yazan eski süreçler durmuştur. Yerel saatle yazan
   bir şey de henüz başlamamıştır: site bakımdadır, zamanlayıcı bakım modunda iş çalıştırmaz.
   - **Güncellemeden önce elle `git pull` yapılması kesimi bozmaz.** Canlıda yapılandırma önbelleklidir (`php artisan optimize`).
     Çekilen yeni kod da eski önbellekteki `app.timezone` (UTC) ile çalışır ve UTC yazar. Yerel saat ancak betiğin önbellek adımından
     sonra başlar.
   - Önbellek yoksa yeni kod çekildiği an yerel yazmaya başlar. Kod betikten önce çekildiyse betik kesim olarak o anı verir (`git reflog`).
   - Betiğin `composer install` adımı önbelleği siler. O andan sonra yerel saatle yazanlar yalnız göç ve tanım seeder'ıdır, çünkü site
     bakımdadır. Bu güncellemede eklenen yeni tanım satırlarının `created_at`'i kesimden önce kalır ve çevirmede kayar (zararsız).
   - Güncellemeyi canlıdaki **eski** betik yaparsa (yalnız `bash scripts/guncelle.sh`), göç `2026_12_27_120000` göç anını yedek kesim
     olarak kaydeder. Eski dinleyicilerin göçten betiğin sonuna kadar (ekran derlemesi dahil birkaç dakika) yazdıkları satırlar kesimden
     sonra görünür ve çevrilmez.
   - Bu yüzden bu güncellemede önerilen komut **`git pull && bash scripts/guncelle.sh`**: yeni betik çalışır ve kesim kesin olur.
   - Yeni kod kesimden önce yerel saatle yazmışsa kayıt yapılmaz; yerel farklı kalp atışı bunu gösterir.
4. Hiçbiri yoksa komut **karışık veri işareti** arar ve bulursa durur, `--before` ister. İşaretler:
   - kalp atışlarının (`heartbeat.*`, zamanlayıcı her dakika yazar) yerel farkla yazılmış olması;
   - eski oturumla okununca UTC'ye göre gelecekte kalan `created_at`.

   İşaret yoksa bütün satırlar eski sayılır.

**Satır kararı** satırın yazma saatine göre verilir: `updated_at`, yoksa `created_at`.

- Kesimden önce yazılmış satırın bütün saatleri çevrilir.
- Kesimden sonra değişmiş satırda yalnız kesimden önceki `created_at` çevrilir; diğer sütunlara dokunulmaz.
- Yazma saati sütunu olmayan tablo tahmin edilmez. Denemede **"karar yok"** olarak listelenir, çevrilmez ve gerekirse elle bakılır.

**Kesim anını bulmak** (yeni kod canlıdaysa):

- `git reflog` ya da `storage/logs` içindeki güncelleme saati, `fb3bd38` veya sonrasının alındığı an.
- Emin olunamıyorsa, güncellemenin başladığı an. Bakım modu süresince yeni kayıt yazılmaz.
- Deneme çıktısındaki "Kesimden sonra" sayısı, kesimden sonra yazıldığı için çevrilmeyecek satırları gösterir.

**Sıra:**

1. **Yedek:** `php artisan pms:backup`.
2. **Saat dilimi tabloları:** `mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb -u root mysql`.
   - Sonra `SELECT CONVERT_TZ('2026-07-01 09:00','UTC','Europe/Nicosia');` sorgusu `2026-07-01 12:00:00` vermelidir.
   - Sunucunun varsayılanı UTC kalır (`@@global.time_zone`; `default_time_zone` değiştirilmez).
3. **`.env`:** `APP_TIMEZONE=Europe/Nicosia` (varsayılan), sonra `php artisan config:cache`.
4. **Deneme**, otel çalışırken de yapılabilir:

   ```
   php artisan pms:timezone-shift --from=UTC --dry-run [--before="2026-12-20 03:10"]
   ```

   - Yalnız okur (SELECT); hiçbir şey yazmaz.
   - Tablo tablo gösterir: çevrilen ve yerel saat sütunları, taşınacak satır, kesimden sonraki (dokunulmayan) satır, yalnız `created_at`'i çevrilecek satır, yazma saati boş ya da karar yok.
   - Her tablodan en çok iki örnek basar: yalnız kayıt numarası ve saat (eski metin → yeni), kişisel veri yok.
5. **Bakım ve servisler:** `php artisan down`, sonra dinleyiciler, kuyruk ve dakikalık işler durdurulur. `scripts/geri-yukle.sh`'taki gibi cron kilitleri tutulur ya da cron kısa süre kapatılır (docs/15 §15.6, §15.9).
   - Komut bakım modu yoksa ya da bu proje klasöründen çalışan bir servis görürse (`pms:simphony-listen`, `pms:interface-listen`, `queue:work`, …) **çalışmaz**.
6. **Çevirme:** `php artisan pms:timezone-shift --from=UTC [--before="…"]`.
   - Sunucunun varsayılanı UTC ise eski kayıtlar zaten doğru andır: MariaDB TIMESTAMP'i içeride UTC saklar, yeni oturum yerel okur. Bu durumda yalnız kullanıcının yerel saat olarak girdiği sütunlar aynı metinle yeniden yazılır: uyandırma, santral çağrı saati, transfer, etkinlik / menü / görev saatleri, HK görev son saati.
   - Sunucu başka bir dilimdeyse anlar satır satır çevrilir (yaz / kış doğru).
   - Mali kayıt koruması olan tablolar (folyo hareketleri vb.) değiştirilemez. Bunlar uyarıyla atlanır ve oluşturma saatleri UTC kalır.
   - Denetim kaydının JSON eski / yeni değerleri çevrilmez.
   - **İlerleme:** tablo ve son kayıt numarası, her 500 satırlık dilimle **aynı işlemde** `pms_settings` `timezone_shift.progress`'e yazılır.
     - Yarıda kalırsa (elektrik, hata) komut yeniden çalıştırılır. Kaldığı yerden sürer; çevrilmiş satır ikinci kez kaymaz.
     - Başka bir kesimle devam etmeyi reddeder.
   - Bitince `timezone_shift` işareti yazılır (kesim, satır sayısı, atlanan ve karar verilemeyen tablolar). **İkinci kez çalışmaz.** Geri almak gerekirse 1. adımdaki yedekten dönülür.
   - Saat dilimi tabloları yoksa reddeder (`--allow-offset-session` yalnız deneme ortamı için).
7. **Servisler ve açılış:** `php artisan up`. Cron kilitleri bırakılınca servisler bir dakika içinde başlar.
8. **Doğrulama:** `pms:health` "Saat dilimi" satırı TAMAM olmalı. Bilinen bir kaydın saati (rezervasyon değişiklik geçmişi, uyandırma listesi) otel saatiyle aynı olmalı.

## 28.2 Geçiş gecesi — sıra

Geçiş Merkezi → *Geçiş gecesi kontrol listesi* (docs/18 §6) aynı sırayı tutar. Her adım orada işaretlenir; kimin, ne zaman işaretlediği
kaydedilir. Sıra:

| # | Adım | Kim | Not |
|---|---|---|---|
| 1 | **Yedek:** `php artisan pms:backup` (RS PMS) ve Fidelio veritabanının yedeği | IT | Geri dönüşün başlangıç noktası (§28.5) |
| 2 | **Fidelio'da son gece kapanışı** | Gece | Fidelio'nun son iş günü kapanır. Kapanış raporları (trial balance, in-house, A/R) basılıp saklanır |
| 3 | **Dondurma:** Fidelio'ya yeni kayıt girilmez | FOM | Fidelio kullanıcıları yalnız okuma. Bu andan sonra her işlem RS PMS'te. Simphony çekleri bu arada IFC8'de kuyruğa girer ya da kısa süre elle tutulur |
| 4 | **Veri aktarımı** — *yer tutucu* | IT | Son rezervasyon eşitlemesi, açık bakiyeler, A/R. Ayrıntılar §28.3 |
| 4a | **İş günü hizalama:** `php artisan down`, `php artisan pms:set-business-date <Fidelio'nun açık günü> --dry-run`, sonra `--dry-run`'sız (onay), `php artisan up` | IT | RS PMS iş günü = Fidelio'nun son kapanışı + 1. RS PMS'te ilk kayıttan (folyo kaydı, fatura, kasa vardiyası) ÖNCE yapılır; sonra komut reddeder. Ayrıntılar §28.3 "İş günü hizalama" |
| 4b | **Bloklar elle açılır:** Fidelio aktarımı blok açmaz, blok üyesi rezervasyonları bloğa bağlamadan getirir | Rezervasyon | Blok önce **opsiyon (TEN)** durumunda, bütün oda sayısıyla açılır (opsiyon müsaitlikten düşmez). Sonra üyeler bağlanır; fiyatları değişmez: blok kartında **Fidelio grubundan bağla** (Fidelio grup adı `GROUPNAME` seçilir, bloğun tarihleri içindeki bağlanmamış üyeler listelenir, seçilenler bağlanır; kendiliğinden bağlama yok) ya da üyenin kartında *Blok* satırından **Bloğa bağla** (kart Fidelio grubunu gösterir). Hepsi bağlanınca blok kesine (DEF) çevrilir. Üyeler bağlanmadan kesin blok bütün sayıyla açılırsa aynı odalar iki kez düşer; bağladıkça düzelir |
| 5 | **Mutabakat temiz** | FOM + Muhasebe | İçerideki misafirler, odalar, folyo bakiyeleri Fidelio listeleriyle aynı (docs/18 §5). Fark varsa burada düzeltilir; geçilmez |
| 6 | **Arayüzler RS PMS'e** | IT | §28.4 |
| 7 | **Kip: Geçiş tamamlandı** | IT | Geçiş Merkezi. Eşitleme durur, santral / TV / e-posta canlı (docs/18 §2) |
| 8 | **`pms:golive-check`** yeniden | IT | HATA yok |
| 9 | **RS PMS'te ilk gece kapanışı** | Gece | Ertesi gece, normal saatte. Raporları Fidelio'nun son kapanışıyla karşılaştırılır (oda geliri, doluluk) |

## 28.3 Veri aktarımı (yer tutucu) ve iş günü hizalama

Fidelio'dan günlük veri aktarımı **ayrı ve daha sonraki bir aşamadır**. Bu aşamayı kullanıcı yönetir: kapsamı, zamanlaması ve hangi
verinin hangi gün aktarılacağı o aşamada belirlenip buraya yazılacak.

Bugün bilinen araçlar:

- **Bağlantı:** Fidelio veritabanı Oracle 19c; RS PMS Oracle JDBC thin sürücüsüyle bağlanır (root: `dnf install -y java-17-openjdk-devel`;
  pms: `bash scripts/fidelio-surucu.sh`). Ayarlar → Fidelio aktarımı → Bağlantı → *Bağlantıyı dene*; Geçiş Merkezi → *Kurulacak
  bileşenler* bütün satırlarda "kurulu" (docs/06 §6.6).
- **Tanımlar ve geçmiş:** `pms:import-fidelio` ve Ayarlar → Fidelio aktarımı (docs/06 §6.4–6.6).
- **Profil ve rezervasyon:** Geçiş Merkezi veri aktarımı ve canlı eşitleme (docs/18 §1–3).
- **Geçiş gecesi:** kontrol listesindeki "Son rezervasyon eşitlemesi" ve "Açık bakiyelerin aktarımı" adımları (docs/18 §6).

### İş günü hizalama: `pms:set-business-date`

**Sıra kuralı: denemeler aktarımdan önce.** Simphony doğrudan bağlantı denemesi ve RS PMS'te folyo kaydı, ödeme ya da kasa vardiyası
açan her eğitim **Fidelio aktarımı başlamadan** yapılır. Bitince `scripts/sifirla.sh` (docs/15 §15.14 a), sonra aktarım başlar.
Aktarım başladıktan sonra canlı veritabanında böyle bir deneme yapılmaz: RS PMS'te doğmuş tek bir kayıt `pms:set-business-date`'i
kalıcı olarak engeller (aktarım günler sürdüğü için o noktada sıfırlama yapılmaz). Paralel dönemde personel yalnız rezervasyon
işlemlerini dener (giriş, çıkış, oda, iptal); folyoya kayıt, ödeme ve kasa vardiyası yoktur.

Aktarım günler sürer; RS PMS'in iş günü bu sürede kurulum gününde kalır (gece kapanışı yapılmaz). Geçiş gecesi, Fidelio'nun son gece
kapanışından (§28.2 adım 2) ve son aktarımdan (adım 4) sonra RS PMS iş günü **Fidelio'nun açık iş gününe (son kapanan gün + 1)** bir
kez eşitlenir (adım 4a). Boş gece kapanışı çalıştırılmaz: her biri o günün kapanış raporunu, istatistiğini ve oda ücretlerini üretirdi.
Varsayılan (Suite8): yeni bir otelde iş günü kurulumda bir kez verilir, sonra yalnız gece kapanışıyla ilerler. Kurulumdan sonra yeniden
sıfırlama (docs/15 §15.14 a) **yapılmaz**.

```bash
php artisan down
php artisan pms:set-business-date 2027-01-15 --dry-run   # eski → yeni, engeller, etkilenen rezervasyonlar
php artisan pms:set-business-date 2027-01-15             # onay ister
php artisan up
```

Komut yalnız şu durumda çalışır (yoksa nedeniyle reddeder, zorlama seçeneği yoktur):

- RS PMS **hiç gece kapanışı yapmamış** (`pms_night_audit_runs` boş, `pms_business_dates`'te kapanmış gün yok). Bir kez kapanış
  yapıldıysa iş günü yalnız kapanışla ilerler.
- RS PMS'te **doğmuş** mali kayıt yok. Aktarımla gelen kayıt engel değildir; ayrım var olan alanlardan yapılır, belirsizse ret:

  | Kayıt | Aktarımla gelmiş sayılır | RS PMS'te doğmuş / belirsiz (ret) |
  |---|---|---|
  | Folyo kaydı (`pms_postings`) | `source = import` **ve** `legacy_id` dolu (Fidelio bakiye aktarımı) | Başka her kaynak (elle, Simphony, santral, gece kapanışı …), `legacy_id`'siz import |
  | Fatura (`pms_invoices`), cari fatura (`pms_ar_invoices`) | `legacy_id` dolu | `legacy_id` boş |
  | Cari tahsilat (`pms_ar_payments`), kasa vardiyası (`pms_cashier_shifts`) | — (eski kimlik alanı yok) | Her kayıt |

- Tarih otelin bugününden ileri değil (gece kapanışıyla aynı kural: Fidelio gece yarısından önce kapandıysa gece yarısını bekleyin).
  Geri alınırken yeni günden sonraki iş gününe yazılmış folyo kaydı / fatura varsa ret.
- Bakım modu (`--dry-run` istemez). Komut gece kapanışı kilidini (`pms:night-audit:{id}`) ve otel satırını kilitler, engelleri kilit
  altında yeniden sayar. Birden çok tesis varsa `--property=KOD`.

Gösterilenler: eski → yeni tarih; yeni günde gelen kesin / opsiyon (giriş yapmazlarsa ilk kapanışta no-show olur); içerideki misafir;
çıkışı yeni günden önce olan içerideki (ilk kapanışı "çıkış yapılmamış" diye durdurur: düzeltin); **gelişi geçmiş kesin / opsiyon**
(gece kapanışı gelişi kapanan güne kadar olan bütün kesin / opsiyonları no-show yapar: bunlar ilk kapanışta no-show olur, **cezasız**,
çünkü no-show cezası yalnız kapanan günün gelişlerine yazılır. Fidelio'da giriş yapmış ya da iptal edilmişlerse önce durumlarını eşitleyin). Geçiş Merkezi kipi hâlâ paralel / eşitlemeyse uyarır. Değişiklik denetim kaydına yazılır
(`pms_audit_logs`, işlem `business_date_set`, kaynak `console`, eski ve yeni tarih).

Tarihe bağlı türetilenler (hepsi tarandı):

| Türetilen | Komut | Neden |
|---|---|---|
| `pms_properties.current_business_date` | Yeni tarih | Asıl iş |
| `pms_business_dates` | Yeni gün `open` yazılır; atlanan günler yazılmaz | Kapanmış gün yalnız gece kapanışıyla yazılır; atlanan günleri Fidelio kapattı. Folyo kaydı yalnız iş gününün `closed` satırına bakar |
| Müsaitlik (`pms_inventory_daily`) | Eski / yeni günün küçüğünden pencere sonuna (`availability_forecast_days`) yeniden kurulur | Pencere her gece kapanışta bir gün kayar; ekran GET'te hesaplamaz (EKSIK-47) |
| Biten arıza (OOO / OOS), odanın hizmet durumu | Yeni güne kadar bitenler kapanır, odalar eşitlenir | Gece kapanışının "yeni gün" adımıyla aynı |
| Blok bırakma (opsiyon / bırakma günü) | Yeni güne göre bırakılır | Aynı |
| İstatistik (`pms_daily_statistics`, gelir, boyut), defter bakiyesi, kapanış raporları | Yenilenmez | Kapanan gün için üretilir; atlanan günlerin kaydı Fidelio'dadır. İlk kapanışta defter açılışı, önceki satır yoksa yeni günden önceki kayıtların toplamıdır: aktarılan bakiyeler açılışa girer |
| Sıra numaraları (`pms_number_sequences`) | Değişmez | Yıl, numara alındığı andaki iş gününden okunur; RS PMS henüz fatura kesmedi (fatura serisi zaten yıllık sıfırlanmaz) |
| Kur (`pms_exchange_rates`) | Çekilmez (ağ) | O günün kuru yoksa son kur kullanılır; `php artisan up` sonrası `php artisan pms:fetch-exchange-rates` ya da zamanlanmış çekim |
| İş günü penceresi (`BusinessDayWindow`) | — | Tamamlanmış kapanış yokken pencere iş gününün 00:00'ından başlar: kendiliğinden doğru |
| Aktarılan kayıtların tarihleri (giriş iş günü, durum kayıtları, opsiyon / depozito tarihleri) | Değişmez | Fidelio'daki tarihlerdir |

Geçiş Merkezi kontrol listesinde (docs/18 §6) ayrı adımdır: **İş günü eşit** (açık bakiyelerden sonra, mutabakattan önce). Adımın
yanında RS PMS iş günü ve eski PMS'in açık günü yazar; ikisi aynıysa yeşildir.

Komut paralel dönemde de gerektiğinde yeniden çalıştırılabilir (aynı koşullarla); iş günü kendiliğinden izlenmez.

### Paralel dönemde iş günü

Paralel / eşitleme kipinde Fidelio asıl sistemdir ve RS PMS'in iş günü kurulum gününde kalır (RS PMS'te gece kapanışı varsayılan
kapalı). Etkileri:

- **Canlı eşitleme** (`LiveSyncService`): giriş eşitlemesi iş günü kuralını atlar (sorun yok). Çıkışta çıkış iş günü, çıkış tarihi
  bugünden ileri değilse eski PMS'inkidir; değilse RS iş günüdür, folyo kapanış günü ve durum kayıtları RS'in geride kalan gününü taşır
  (yalnız kayıt tarihi, engel değil). Canlı eşitlemenin Fidelio sorguları `SYSDATE`'e bağlıdır, RS iş gününe değil.
- **Aktarım kesim günü**: Fidelio'nun kapanan günü okunabildikçe ondan alınır; okunamazsa RS iş günü kullanılır (daha çok geçmiş
  rezervasyon gelir, zararsız).
- **İçerideki misafir aktarımı** (Fidelio dilim aktarımı, ilk geçiş): geliş aralığı RS iş gününden 60 gün geri ile 2 gün ileridir. RS
  iş günü geride kaldıkça son günlerde gelen içerideki misafirler bu geçişe girmez (olağan kimlik pencereleriyle gelirler, ama ilk
  geçişin amacı olan "önce içeridekiler" bozulur).
- **Tarih denetimleri ve ekranlar**: "bugün" iş günüdür (gelişler, giriş, opsiyon kesinleştirme, geri alma, fiyat kuralları, raporların
  varsayılan günü). RS iş günü gerideyse bu ekranlar eski günü gösterir; paralel dönemde RS'te elle iş yapılmadığı sürece engel değildir.
- **İçerideki misafir aktarımının** referans günü Fidelio'nun açık günü olacak (Yazılımcı 1).
- **`pms:health`**: paralel dönemde (RS PMS'te kapanış kapalıyken) gece kapanışı satırı hata değil bilgidir: "paralel dönem: RS
  2026-12-01, Fidelio açık günü 2026-12-06" (Fidelio'nun günü aktarımın son okuduğu kapanış + 1; okunmadıysa "bilinmiyor"). Takılı /
  yarıda kalmış / hatalı kapanış yine HATA'dır. Geçiş tamamlanınca bugünkü kural (sabah hâlâ açıksa HATA) geçerlidir.
- **RS PMS'te gece kapanışı paralel dönemde varsayılan kapalıdır** (Geçiş Merkezi → Modüller → *RS PMS'te gece kapanışı*). Ekran
  kapat düğmesini kapatır ve nedenini yazar; servis aynı iletiyle reddeder (ekran, ileride eklenecek zamanlayıcı ya da komut aynı
  denetimden geçer: `NightAuditService::blockedReason`). Anahtar açıkça açılırsa çalışır; ama bir kez çalıştırılırsa `pms:set-business-date`
  artık çalışmaz ve kapanış oda ücretlerini RS folyolarına da yazar. Geçiş tamamlanınca anahtar yok sayılır.
- **Arayüz ücretleri RS folyosuna yazılmaz**: IFC8 log *Folyoya yaz* (açık olsa da), santral ve TV ücretleri. Asıl folyo Fidelio'dadır,
  bakiye oradan aktarılır; yazılsaydı çift olurdu (ve `pms:set-business-date` bu kayıtlar yüzünden reddederdi). Geçiş tamamlanınca
  kendiliğinden yazılır; paralelde okunan çekler sonradan toplu yazılmaz. Simphony doğrudan bağlantısı değişmedi: denemesi
  aktarımdan önce yapılır (yukarıdaki sıra kuralı, docs/04 §4.1); aktarım başladıktan sonra doğrudan bağlantıyla deneme yapılmaz.

## 28.4 Arayüzlerin RS PMS'e çevrilmesi

| Arayüz | Yapılacak | Doğrulama | Ayrıntı |
|---|---|---|---|
| **Simphony** | EMC → *Setup → Interfaces* → #101 → TCP Host / Port = RS PMS sunucusu, Service Host yeniden başlatılır. Ayarlar → Simphony'de kaynak *Doğrudan* (IFC8 log değil) | Bir kasada oda sorgusu ve küçük bir oda hesabı çeki → folyoda görünür; ters kayıt | docs/04 §4.1 "geçiş gecesi" |
| **Santral (FIAS)** | iPECS'in PMS bağlantısı RS PMS'e (IP / port); Ayarlar → Arayüzler → Santral etkin | Bir odada giriş → santralde sınıf açılır; test araması → ücret folyoya | docs/16 |
| **TV — Playroom (FIAS)** | Aynı biçimde Playroom'un PMS adresi | Bir odada TV ekranında misafir adı | docs/16 |
| **Dolu odaları yeniden gönder** | Kontrol listesinde "Arayüzler canlı" işaretlenince çıkan düğme | Santral / TV'de bütün dolu odalar açık | docs/18 §6 |
| **Kimlik tarayıcı** | Tarayıcının kayıt klasörü değişmez; Ayarlar → Tarama klasörü açık | Bir kimlik tarayın → Eşleşmeyen taramalar ya da profil | docs/23 |
| **Kapı kilidi** | Yok: **kapı kilidi arayüzü şimdilik yapılmayacak (otel kararı, SORU-25)**. Kartlar bugünkü gibi kilit üreticisinin kendi yazılımında basılır | — (`pms:golive-check` bu arayüzü sormaz) | docs/eksikler.md |

## 28.5 Geri dönüş planı

**Karar noktası:** geçiş gecesinin sabahı, ilk çıkışlardan önce (öneri 07:00). Karar FOM + IT'nindir.

Geri dönülecek durumlar:

- mutabakat (adım 5) kapanmıyor;
- Simphony oda hesabı çalışmıyor;
- RS PMS'e erişilemiyor.

Karar noktasından sonra geri dönmek, RS PMS'te yapılan işlemlerin Fidelio'ya elle girilmesi demektir. Bu yüzden sonraki günlerde yalnız
kritik bir arızada geri dönülür.

1. **Arayüzleri Fidelio'ya geri çevirin.**
   - Simphony EMC'de #101'in TCP Host / Port'una eski IFC8 adresi yazılır, Service Host yeniden başlatılır (docs/04 §4.1).
   - Santral ve TV'nin PMS adresi IFC8'e döner.
2. **Fidelio'yu açın.** Dondurma kaldırılır; Fidelio son kapanışın (adım 2) durumundadır.
3. **RS PMS'te geçişten sonra yapılanları Fidelio'ya girin.**
   - RS PMS'te girişler, çıkışlar, oda değişimleri ve folyo kayıtları (Raporlar: kasiyer / kayıt listeleri) geçiş anından itibaren listelenir.
   - Fidelio'ya elle girilir. Simphony çekleri IFC8 kuyruğundan Fidelio'ya akar.
4. **RS PMS'i geri alın.**
   - Kip yeniden *Paralel dönem* yapılır: eşitleme açılır; arayüzler ve e-posta susar.
   - Gerekirse adım 1'deki yedek geri yüklenir (docs/15 §15.6).
5. **Nedeni kaydedin.** Sorun, karar ve saat günlüğe yazılır; yeni geçiş tarihi düzeltmeden sonra belirlenir.

Fidelio en az 30 gün kurulu ve okunabilir kalır: kapatılmaz, silinmez. Geçmiş sorgular ve A/R ekstreleri gerekebilir.

## 28.6 İlk hafta

| Ne zaman | Kontrol | Kim |
|---|---|---|
| Her sabah | `pms:health` HATA yok (izleme cron'u her 15 dakikada da çalıştırır, docs/15 §15.12). Ayarlar → Servisler: hepsi çalışıyor | IT |
| Her sabah | Gece kapanışı tamamlandı; raporlar basıldı; oda geliri ve doluluk makul (ilk gün Fidelio'nun son günüyle karşılaştırılır) | Gece + FOM |
| Her sabah | Simphony: dünün oda hesabı çekleri folyolarda. Reddedilen çek yok ya da açıklandı | FOM |
| Her sabah | Santral ücretleri folyolarda; TV / santral bağlantısı kopmamış (Ayarlar → Arayüzler) | IT |
| Her sabah | Yedek alındı ve ikinci kopyası var (`ls $BACKUP_COPY_PATH`) | IT |
| Her gün | `storage/logs/laravel.log`: hata (ERROR) ve **CSP ihlali** satırları. `php artisan queue:failed` boş | IT |
| Her gün | Eşleşmeyen kimlik taramaları temizlendi (docs/23) | Ön büro |
| Her gün | Logo partileri üretildi; muhasebe XML'i Logo'ya aldı ya da bekletti (docs/05 §5.7) | Muhasebe |
| Her gün | Personelden gelen sorunlar tek listede; hata / soru ayrılır | FOM |
| 3. gün | A/R açık bakiyeleri Fidelio'nun son kapanış raporuyla tutuyor | Muhasebe |
| 7. gün | CSP: hafta boyunca ihlal yoksa ve uçtan uca testler `CSP_ENFORCE=true` ile temizse `.env` `CSP_ENFORCE=true`, `php artisan optimize` (docs/27 §27.7) | IT |
| 7. gün | Geri dönüşe gerek kalmadıysa Fidelio salt okunur arşiv olarak kalır (30 gün); kullanıcı hesapları kapatılır | IT + FOM |

## 28.7 2. yayın: rezervasyon ve folyo aktarımının ilk günü

2. yayın, Fidelio'dan **rezervasyonları** (gece satırlarıyla), **ek misafirleri** ve geçiş gecesinde **açık bakiyeleri** getirir; paralel
dönemde canlı eşitleme ve mutabakat bunların üstünde çalışır. 1. yayın (profil aktarımı) çalışır durumda olmalıdır. Prova:
`tests/Feature/Migration/ReleaseTwoRehearsalTest.php` (sıfırdan kurulmuş MariaDB'de profil → rezervasyon → devir → canlı eşitleme →
mutabakat, iki kez; toplamlar değişmez). Ölçekli prova: `tests/Feature/Migration/MigrationRehearsalScaleTest.php` bu bölümün ve §28.8'in
sırasını ekrandan (düğme ve kart metinleriyle) yürütür: profiller (Oracle kopması, Duraklat → bakım → ölen parti → Sürdür, sonradan eklenen
profil) → Tamamlama → eksik kodlar (Hepsini aç, elle oda tipi / kanal) → rezervasyonlar (çok odalı, paylaşımlı, grup, dövizli, iptal /
no-show, içeride, geç konaklama) → *Yeniden başlat* → folyo arşivi → paralel dönem canlı eşitleme → geçiş gecesi (7.1–7.4, devir, ikinci
devir 0). Her adımda toplamlar kaynakla karşılaştırılır. Varsayılan 600 profil / 160 rezervasyon; ölçek `PMS_PROVA_PROFILES=20000
PMS_PROVA_RESERVATIONS=3000` (MariaDB'de çalıştırın: SQLite yabancı anahtarlara dizin açmaz, kolon genişliğini denetlemez),
`PMS_PROVA_DUMP=klasör` ekran metinlerini, `PMS_PROVA_TRACE=dosya` komut sürelerini ve en pahalı sorguları yazar.

### Başlamadan önce (IT + FOM)

| # | Adım | Ne beklenir | Ne olursa durulur |
|---|---|---|---|
| 1 | `bash scripts/guncelle.sh` | Migration'lar biter; Fidelio köprüsü "kaynakla aynı" ya da yeniden derlendi | Güncelleme hata verdi |
| 2 | Ayarlar → Fidelio aktarımı → Bağlantı → *Bağlantıyı dene* | Yeşil; köprü cevabında `tz` UTC | Bağlantı yok |
| 3 | Para birimleri: TRY, EUR, USD, EUP, USP, CHF, CAD tanımlı; kur kuralında EUP → EUR, USP → USD | Ayarlar → Döviz | Fidelio'nun kullandığı bir birim eksik (bilinmeyen birimli rezervasyon aktarılmaz) |
| 4 | Geçiş Merkezi → Ön koşullar → **Eksik kodlar** | Profil aktarımının gördüğü eksikler; fiyat / kaynak / pazar / VIP için *Hepsini aç*. Önceden aktarılmış kayıtların VIP / kanal alanı ham kayıttan kendiliğinden dolar (bölümde "tamamlanıyor / tamamlandı" satırı, docs/06) | Eksik **oda tipi** var (elle tanımlanır; tanımlanmadan o tipteki rezervasyonlar gelmez) |
| 5 | Fidelio'da paylaşım denetimi (SQL, okuma; 22.12.2026'da yapıldı, sonuç temiz): son 90 günün gece satırlarında `COUNT(SHARENUMBER)` ve oda-gece başına kayıt sayısı. SHARENUMBER gece başınadır (oda-gecesi kimliği), aynı numara o gecenin ortak kayıtlarında | Numara yalnız gerçek ortak odaların gecelerinde (22.12: 8323 satırda 12, 6 numara). Numarasız aynı oda-gecede birden çok kayıt yalnız günübirlikte ("Day use history") | Konaklayan iki misafir numarasız aynı oda-gecede: liste geliştiriciye; canlı eşitleme sonra geleni "oda dolu" diye bekletir (docs/06) |

### İlk gün (aktarım açık, gölge kip)

| # | Adım | Ne beklenir | Ne olursa durulur |
|---|---|---|---|
| 6 | Ayarlar → Fidelio aktarımı → Rezervasyonlar → *Başlat* | Önce içerideki misafirler, sonra en yeni gelişten eskiye. Parti 500 (en çok 1000); 1000 rezervasyonun yazımı ~8 sn (docs/06). Profil aktarımı bitmeden *Başlat* görünmez; güncelleme aktarımı kendiliğinden başlatmaz | Kart "duraklatıldı" (3 hata üst üste) |
| 7 | Her partiden sonra kartın ayrıntısı ve *Hatalar* | Hatalı satırlar yalnız eksik kod ("… RS PMS'te yok"); çıkmış, no-show ve hiç aktarılmamış iptaller atlanır (sayaçta "atlandı") | Eksik kod dışında hata: para birimi bilinmiyor, BASECURRENCY TRL değil, oda dolu, uzunluk aşımı. Neden düzeltilmeden devam edilmez |
| 8 | Eksik kodlar yeniden: yeni fiyat / kaynak kodları *Hepsini aç*, sonra Rezervasyonlar → *Yeniden başlat* | Önceden hatalı olanlar gelir; gelen kayıtlar değişmez (yeni = önceki hatalı sayısı) | Yeniden başlatmada "yeni" sayısı hatalı sayısından büyük (çift kayıt şüphesi) |
| 9 | Ön büro: 5 içerideki, 5 gelecek rezervasyon kartı Fidelio ekranıyla yan yana; kartta *Fidelio kaydı* | Oda, tarih, kişi / çocuk (CA1–CA3 ve kategorisiz), fiyat kodu, gece tutarı ve para birimi (EUR / EUP dövizinde) aynı; çok odalı rezervasyon oda başına ayrı kayıt | Tutar ya da para birimi farklı |
| 10 | Miscellaneous → **Mutabakat** (bugün) | İçerideki misafirler ve günün hareketlerinde fark yok | İçeride "yalnız Fidelio'da" / "farklı oda". Paralel döneme geçilmez |

### Paralel dönem ve geçiş gecesi

| # | Adım | Ne beklenir | Ne olursa durulur |
|---|---|---|---|
| 11 | Geçiş Merkezi → kip *Paralel dönem*; canlı eşitleme açık | Fidelio'daki yeni kayıt, uzatma, giriş, çıkış, iptal ve oda değişimi birkaç dakikada RS PMS'te; değişiklik günlüğünde "uygulandı" | Günlükte "başarısız" satırı (ör. oda dolu) çözülmeden kalıyor |
| 12 | Her sabah Mutabakat | İçerideki, hareketler, bakiye bölümleri temiz; eşitleme sorunları boş | Bakiye farkı ya da açıklanamayan içerideki farkı |
| 13 | Geçiş gecesi (rezervasyon aktarımı **bitmiş** olmalı, yoksa düğme kapalıdır): *Açık bakiyelerin aktarımı* (Ayarlar → Fidelio aktarımı → *Açık bakiyeler (geçiş gecesi)*) | Sonuçta "Fidelio bakiyesi" = "aktarılan bakiye"; pencere başına tek devir kaydı (879, vergisiz); EUP / USP ödemeleri yerel tutarla | İki toplam farklı, `mismatch` ya da `failed` > 0. §28.2 adım 5 (mutabakat) temiz olmadan kip değiştirilmez |
| 14 | Bakiye aktarımı ikinci kez (yanlışlıkla da olsa) | "Yazılan 0"; folyo bakiyeleri değişmez | Yeni devir kaydı yazıldı |

## 28.8 2. yayın aktarım yönergesi (otelde adım adım)

Bu bölüm §28.7'yi tamamlar: 2. yayın kurulduktan sonra Fidelio'daki **bütün** verinin hangi sırayla alınacağını, her adımda panelde
(Ayarlar → Fidelio aktarımı) ne görüleceğini, tahmini süreyi, disk ihtiyacını ve sorun çıkarsa ne yapılacağını verir. Ayrıntılı kurallar
docs/06 §6.6 (profil / rezervasyon imleci), §6.10 (tamamlama), §6.11 (folyo arşivi). Bütün okumalar Fidelio'da yalnız `SELECT`'tir;
aynı anda Fidelio'ya tek sorgu gider (bütün imleçler aynı aktarım kilidini paylaşır).

**Ön koşul:** 2. yayın kurulu olmalı. Bu sürümde *Hazırlanıyor* kilidi yoktur, yerine sıra vardır: *Rezervasyonlar* profil aktarımı bitince,
*Folyo arşivi* rezervasyon aktarımı bitince, *Açık bakiyeler* yalnız geçiş gecesi açılır. Güncelleme bunların hiçbirini başlatmaz.
Profillerin **bir kez** bitmesi yeter: sonradan *Profiller → En yeniden başla* rezervasyonları ve *Yenileri al* turunu durdurmaz. İlk tur
bitmeden (ya da sıfırlanmış veritabanında, docs/15 §15.14 a) sıra yine kapalıdır. *Deneme partisi* ve *Toplamı say* profiller bitmeden de
çalışır, hiçbir kayıt yazmaz. "Bir kez bitti" bilgisi bu sürümle tutulmaya başlar: güncellemeden önce bitip sonra *En yeniden başla*
yapılmış profil turu kanıtsız açılmaz (yarım aktarılmış otelde sırayı yanlışlıkla açmamak için). O durumda kart sırayı kapalı gösterir;
*Profiller* turunu sonuna dek bitirin, biter bitmez *Rezervasyonlar* açılır. Otelde aktarım bu sürümden önce başlamadığı için ilk kurulumda
bu durum doğmaz.

**Sıra (özet):** 0 sayım ve disk → 1 güncelleme (profiller sürerken) → 2 profillerin bitmesi → 3 tamamlama (profiller) → 4 rezervasyonlar →
5 tamamlama sürer (rezervasyonları bekler; promosyon, sanal numara, geçmiş konaklamalar, geçmiş envanter) → 6 folyo arşivi → paralel dönem → 7 geçiş gecesi: yenileri al, açık
bakiyeler, son turlar.

> **Panelde sıra:** *Açık bakiyeler (geçiş gecesi)* kartı en alttadır ve düğmesi yalnız geçiş gecesi koşullarında açıktır (7.3); değilse
> kartta nedeni yazar. Düğme adları: hiç çalışmamış kart *Başlat*, elle duraklatılmış kart *Sürdür*, üst üste hatayla duran kart *Tekrar dene*.

### Adım 0 — Sayım ve disk (IT, bir gece önce)

Fidelio'da salt okunur kullanıcıyla (`RSPMS_READ`), SQL Developer ya da sqlplus'ta, **gece** çalıştırılır. Bunlar view'ın tamamını
sayar; panel bu sorguları göndermez (sınır koruması, §6.6). Sonuçlar bir kâğıda / bilete yazılır; süre ve disk hesabı bunlardan yapılır.

```sql
SELECT COUNT(*) FROM PROISV.PRO_ISV_PROFILEINFO;                                   -- P: profil
SELECT COUNT(DISTINCT RESERVATION_ID), COUNT(*) FROM PROISV.PRO_ISV_RESERVATIONINFO; -- R: rezervasyon, gece satırı
SELECT COUNT(*) FROM PROISV.PRO_ISV_POSTINGS;                                      -- H: folyo hareketi
SELECT COUNT(*),
       SUM(CASE WHEN NVL(RESERVATION_ID, 0) <= 0 AND NVL(FA_ID, 0) <= 0 THEN 1 ELSE 0 END)
  FROM PROISV.PRO_ISV_RESERVATIONREVENUE;                                          -- G: gelir satırı, sahipsiz olanı
SELECT COUNT(*) FROM PROISV.PRO_GIYKIMBIL;
SELECT COUNT(*) FROM PROISV.PRO_ISV_IND_FAM_LINKS;
SELECT COUNT(*) FROM PROISV.PRO_ISV_MEMBERCARDINFO;
SELECT COUNT(*) FROM PROISV.PRO_ISV_PROMOTIONS;
SELECT COUNT(*) FROM PROISV.PRO_ISV_VIRTUALNUMBERS;
SELECT COUNT(*), MIN(DDATE) FROM PROISV.PRO_ISV_DAILY_ROOMBED_RMTYP;               -- envanterin en eski günü
SELECT COUNT(*), MIN(DDATE) FROM PROISV.PRO_ISV_OOOROOMBEDS_ROOMTYPE;
-- Arşivin durmaması için iki sınır (5000'i aşarsa geliştiriciye bildirilir, docs/06 §6.11):
SELECT MAX(N) FROM (SELECT TRUNC(DDATE), COUNT(*) N FROM PROISV.PRO_ISV_RESERVATIONREVENUE
                     WHERE NVL(RESERVATION_ID, 0) <= 0 AND NVL(FA_ID, 0) <= 0 GROUP BY TRUNC(DDATE));
SELECT MAX(N) FROM (SELECT TRUNC(DDATE), COUNT(*) N FROM PROISV.PRO_ISV_DAILY_ROOMBED_RMTYP GROUP BY TRUNC(DDATE));
```

**Disk (RS PMS sunucusu, MariaDB):**

| Tablo | Satır başına (veri + dizin) | Hesap |
|---|---|---|
| `pms_legacy_postings` | ~450 bayt (ölçüldü, §6.11) | H × 450 B (1 milyon ≈ 430 MB) |
| `pms_legacy_revenue` | ~550 bayt (ölçüldü, kolonlar dolu tahmini) | G × 550 B (1 milyon ≈ 550 MB) |
| profil, rezervasyon, ham kayıt, veri farkı | ölçülmedi | ilk 10 000 kayıttan sonra aşağıdaki sorguyla ölçülüp P / R ile oranlanır |

```sql
SELECT TABLE_NAME, TABLE_ROWS, ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576) AS MB
  FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
 ORDER BY DATA_LENGTH + INDEX_LENGTH DESC LIMIT 15;
```

Boş disk en az **(hesaplanan toplam) × 2** olmalı: güncelleme betiği her çalışmada önce yedek alır (`pms:backup`), yedek veritabanı kadar yer
tutar. Yer yetmiyorsa aktarıma başlamadan açılır (`df -h`).

### Adım 1 — Güncelleme (profil aktarımı sürerken)

| # | Adım | Panelde ne görülür | Sorun olursa |
|---|---|---|---|
| 1.1 | **Profiller → Duraklat** | Kart *Duraklatıldı*; "Son parti" satırı *Tamam* (süren parti biter, yarıda kesilmez) | Kart *Çalışıyor*da kalıyorsa son partinin bitmesi beklenir (en çok 15 dk, kesin sınır); 30 dk sonra yarıda kalmış sayılır |
| 1.2 | `bash scripts/guncelle.sh` | Yedek, bakım kipi, göçler (folyo arşivi tabloları, gece kimliği dizini çevrimiçi), derleme, köprü | Betik hata verirse veritabanı değişmez, site açılır; çıktı geliştiriciye. Bakım kipinde zamanlayıcı yeni parti başlatmaz |
| 1.3 | Bağlantı → *Bağlantıyı dene* | Yeşil, köprü "kaynakla aynı" | Kırmızı: §6.6 bilinen hatalar |
| 1.4 | **Profiller → Sürdür** (elle duraklatılmış kart; hatayla durmuşsa düğmenin adı *Tekrar dene*) | Kart *Çalışıyor*; sıradaki parti saati; *Rezervasyonlar* kartında *Hazırlanıyor* yerine "Rezervasyon aktarımı, profil aktarımı bitince başlatılabilir" yazar | *Hazırlanıyor* duruyorsa yanlış sürüm kurulmuştur: güncelleme yinelenmez, geliştiriciye. Kartta "Sırada (… beri): aktarım kilidi başka bir işte" yazıyorsa hata değildir: güncelleme sırasında ölen partinin kilidi en geç 20 dk'da düşer, parti kendiliğinden başlar (Son partiler'de "yarım kaldı" satırı; kayıt kaybı yok) |

### Adım 2 — Profillerin bitmesi

- **Panel:** *Profiller* kartında aktarılan / kalan, yüzde, saatlik hız, tahmini bitiş; son 20 parti tablosu.
- **Süre:** 5 dakikada 1000 profil → **P / 1000 × 5 dk** (317 bin profil ≈ 26 saat). Saat penceresi konduysa daha uzun.
- **Sorun:** *Hata* / *Yarım kaldı* satırı → kartın son hatası okunur; 3 hatada kart duraklar, neden giderilip *Tekrar dene*. Eksik kodlar
  Geçiş Merkezi → Ön koşullar → *Eksik kodlar*'da.

### Adım 3 — Tamamlama (profiller)

- **Ne zaman:** profil kartı *Bitti* olunca. **Tamamlama → Başlat.** (Daha önce başlatılırsa yalnız o ana dek gelen profilleri gezer;
  sonradan gelen profiller için tamamlama bittikten sonra yeniden *Başlat*.) Profiller bitince tamamlama kendiliğinden rezervasyon
  aşamasına geçer ve rezervasyon aktarımı bitene dek orada bekler (adım 5); *Bitti* demez.
- **Panel:** *Tamamlama* kartında aşama *profiller*, gezilen / toplam profil, doldurulan alan, TC, bağ, kart sayıları.
- **Süre:** dakikada en çok 1000 profil → **P / 1000 dk** (317 bin ≈ 5,5 saat). Profil partisiyle aynı kilidi paylaşır.
- **Sorun:** üç okuma hatasında duraklar; view yoksa kartta not ("… view'ı yok, atlandı"). Neden giderilip *Tekrar dene*.

### Adım 4 — Rezervasyonlar

- **Önce:** §28.7 adım 1–5 (para birimleri, eksik kodlar, paylaşım denetimi).
- **Rezervasyonlar → Başlat.** İlk parti içerideki misafirlerdir, sonra kimlik pencereleriyle en yeniden eskiye.
- **Panel:** aktarılan / atlanan / hatalı, pencere süresi, tahmini bitiş; *Hatalar*.
- **Süre:** parti 500'den başlar, en çok 1000; aralık Geçiş Merkezi'ndeki aktarım aralığı (varsayılan 5 dk). Saatte 6 000–12 000 rezervasyon →
  **R / 6 000 … R / 12 000 saat** (100 bin rezervasyon ≈ 8–17 saat). Profil partisiyle sırayla çalışır (en uzun bekleyen önce).
- **Sorun:** §28.7 adım 7–8 (eksik kod → *Hepsini aç* → *Yeniden başlat*).

### Adım 5 — Tamamlama sürer (promosyon, sanal numara, geçmiş konaklamalar, geçmiş envanter)

- **Ne zaman:** basılacak düğme yok. Adım 3'te başlatılan tamamlama rezervasyon aşamasında aktarılan rezervasyonları gezer; işlenecek
  rezervasyon kalmayınca kartta **"Rezervasyonlar bekleniyor"** yazar ve durumu *Çalışıyor* kalır. Bu arada gelen rezervasyonlar işlenir.
  Rezervasyon kartı *Bitti* olunca (ya da bittikten sonra *Yenileri al* turunda) kendiliğinden sonraki aşamalara geçer. Beklerken
  zamanlayıcı istek açmaz. Tamamlama bu sırada *Bitti* görünüyorsa (ör. eski bir turdan) **Tamamlama → Başlat**: profilleri yeniden gezer.
- **Aşamalar:** *profiller* → *rezervasyonlar* → *rezervasyona alınmamış geçmiş konaklamalar* (`history`) → *geçmiş oda / OOO envanteri*.
  - *Rezervasyonlar:* gezilen / toplam, promosyon ve sanal numara sayısı. Yeni promosyon kodları RS PMS'te **pasif** açılır (Ayarlar →
    Promosyonlar'da görülür; yeni rezervasyona uygulanmaz). Gece promosyonu kural başına ayrı satırdır.
  - *Geçmiş konaklamalar:* Fidelio'da ham kaydı olup RS PMS'e rezervasyon olarak alınmamış konaklamaların (çıkmış, iptal, gelmedi)
    gece promosyonları ve sanal numaraları **yalnız ham kayda** yazılır (RS PMS'te rezervasyon / gece yok; profil kartındaki *Fidelio
    kaydı* ekranında görülür). Rezervasyon aktarımı bitmeden bu aşamaya geçilmez: geçmeseydi henüz gelmemiş rezervasyon geçmiş sayılırdı.
  - *Envanter:* RS PMS'in ilk kendi gününden geriye 31 günlük dilimler, Fidelio'nun en eski gününe (`MIN(DDATE)`, turda bir kez okunur)
    kadar; arada boş aylar (kapalı sezon) atlanır. Önceki turun yazdığı gün Fidelio'daki düzeltmeyle güncellenir, RS PMS'in kendi satırı
    korunur. En eski gün okunamazsa üst üste 12 boş dilimde ya da 1990'da biter.
- **Süre:** rezervasyonlar dakikada 1000 → **R / 1000 dk**; geçmiş konaklamalar dakikada en çok 1000 (parti en çok 2 000 gece) →
  **H / 1000 dk** (H: adım 0'daki rezervasyon sayısı − RS PMS'e alınan); envanter dakikada 31 gün → **yıl × 12 dk** (adım 0'daki
  `MIN(DDATE)`'ten).
- **Sorun:** üç okuma hatasında duraklar (*Tekrar dene*). Kimliği ya da günü boş satır kaybolmaz, ham kayıtta `bos:` anahtarıyla ve veri
  farkında "okunamadı" olarak durur. Geçmiş günlerin istatistiği sonra `php artisan pms:statistics-backfill` ile hesaplanır.

### Adım 6 — Folyo arşivi

- **Ne zaman:** rezervasyon kartı *Bitti* iken **Folyo arşivi → Başlat** (öncesinde düğme kapalıdır, kartta "rezervasyon aktarımı bitince").
  Bittikten sonraki *Yenileri al* arşivi durdurmaz; rezervasyonlar *Yeniden başlat* ile baştan alınırsa arşiv duraklar (hata sayılmaz), rezervasyon bitince
  *Sürdür*.
- **Panel:** hareket / gelir satırı sayısı, dört aşamanın yüzdesi (hareketler, rezervasyon geliri, hesap geliri, sahipsiz gelir),
  *Fidelio'da artık yok* sayısı, son çalıştırmanın satır / süre / dakikalık hızı, notlar.
- **Süre:** zamanlayıcı her dakika ~40 sn art arda pencere okur. Panelde dakikalık hız görülünce: **(H + G) / dakikalık hız**. Pencere başına
  2–5 sn ile 1 milyon hareket 1–2 saat; hız dakikada 4 000'in altındaysa *Duraklat*, `--batch` büyütülerek *Sürdür*
  (`php artisan pms:fidelio-folio --resume --batch=2000`).
- **Disk:** adım 0 hesabı; ilerlerken `information_schema` sorgusuyla izlenir.
- **Sorun:**
  - 3 hata → *Duraklatıldı*, son hata kartta. "pencere bitmeden kesildi": süreç öldü ya da süre sınırına takıldı; *Tekrar dene*.
  - "… gününde 5000'den çok sahipsiz gelir satırı": geliştiriciye (adım 0'daki sınır sorgusu).
  - "… view'ı boş döndü" / "aralık boş döndü": Fidelio yetkisi / şema denetlenir; arşiv işaretlenmedi, veri kaybı yok. Not hangi
    aşamada olduğunu yazar; bittikten sonraki *Başlat* önceki turun notlarını siler.
  - Rezervasyonlar baştan alınınca arşivin duraklaması hata değildir: istek listesinde *Bitti*, kartta tek satır neden; rezervasyon bitince *Sürdür*.
  - Arşiv profil / rezervasyon partisine ve canlı eşitlemeye yol verir; o işler sürerken arşiv bekler (beklenen davranış).

### Yavaş Fidelio view'ı: önerilen ayarlar ve süre

Otel ölçümü: `PRO_ISV_RESERVATIONREVENUE` sorgu başına **~53 sn** (62–100 kimlikte aynı; 1000'de ölçülmedi, 1000 profillik aralık sorgusu 70 sn'de bitmemişti, durduruldu); `PRO_ISV_PROFILEINFO` penceresi ~1,3 sn,
`PRO_GIYKIMBIL` 0,5 sn, `PRO_ISV_MEMBERCARDINFO` 29 ms. Kesin parti sınırı 900 sn, okuma bütçesi 450 sn (kesin sınırın yarısı), JDBC sorgu
zaman aşımı 300 sn (53 sn'lik sorguya yeter). Bütçe dolunca parti / pencere güvenle bölünür; kayıtlı ayar, imleç ve sayaçlar değişmez.

| İş | Önerilen ayar | Yavaş view'a giden sorgu | Bir parti / pencere | Süre tahmini |
|---|---|---|---|---|
| Profiller | parti 100, uyarlama kapalı, aralık 1 dk, yavaş parti sınırı 900 (canlıdaki) | profil başına konaklama özeti (100'de bir sorgu, değişmedi) | ~1 dk | P / 100 dk |
| Rezervasyonlar | parti 500, **uyarlama kapalı** (yavaş parti sınırı kapalıyken partiyi küçültmez), aralık 5 dk | yalnız geç konaklamalar: ⌈geç / 100⌉, partide en çok 8 | geç konaklamasız parti birkaç sn; özetli parti en çok ~7,5 dk | R / 500 × 5 dk + ⌈G / 100⌉ × 53 sn (G: profil kesiminden sonra çıkış yapmış konaklama) |
| Tamamlama | parti 1000 (varsayılan) | yok (özet view'ını okumaz) | profil aşaması 3 view × 10 sorgu, ölçümle ~5 sn (bağ, promosyon, sanal numara view'ları ölçülmedi) | P / 1000 dk + R / 1000 dk + geçmiş + envanter (adım 5) |
| Folyo arşivi | `--batch=700` | gelir aşamalarında pencere başına 1 + ⌈pencere / 100⌉ | 700 kimlik: 8 sorgu ≈ 7 dk (bütçe içinde) | hareketler: adım 6; gelir: ⌈K / 700⌉ × 7 dk (K: gelir kimliği) |

- **Rezervasyon örneği:** 100 bin rezervasyon, 500'lük parti, 5 dk aralık → ~17 saat. Profil aktarımı 5 gün sürdüyse ve günde ~100 çıkış
  varsa G ≈ 500: ilk partilerde ~5 özet sorgusu (~4,5 dk) eklenir. 1000'lik partide G ≥ 800 olursa parti bütçede bölünür (8 sorgu), kalan
  rezervasyonlar sonraki partide gelir.
- **Folyo arşivi örneği:** 150 bin rezervasyon geliri kimliği → 215 pencere × 7 dk ≈ **25 saat**; rezervasyonsuz hesap geliri kimliği için aynı
  hesap. 1000'lik pencere 11 sorgu ≈ 9,7 dk sürer, bütçeyi aşar: arşiv pencereyi kendisi ~700'e indirir (birkaç pencerede). Hareket
  view'ı (`PRO_ISV_POSTINGS`) ölçülmedi; yavaşsa aynı kural uygulanır.
- **Ne izlenir:** son 20 parti tablosunda rezervasyon partisinin süresi (450 sn'nin üstünde kalıcıysa geliştiriciye), kartta *Yarım kaldı*
  (900 sn) satırı olmamalı; folyo arşivinde son çalıştırmanın süresi ve dakikalık hızı.
- **Öneri (geliştirme, ölçümden sonra):** sorgu süresi 62–100 kimlikte aynı (1000'de ölçülmedi, 70 sn'de bitmemişti). Kimlik listesini
  büyütmenin (100 yerine 1000) ya da özeti tarih (`DDATE`) penceresiyle okumanın ne kazandıracağı ölçülürse belli olur; Oracle'ın `IN` listesi sınırı 1000. Önce otelde 1000'lik listeyle
  bir sorgunun süresi ölçülmeli.

### Paralel dönem

§28.7 adım 11–12. Profil ve rezervasyon imleçleri *Bitti*'dedir; yeni kayıtlar canlı eşitlemeyle gelir. Gerekirse rezervasyonlarda
*Yenileri al*. Tamamlama ve folyo arşivi bitmiş kalır. Tamamlamanın geçtiği aşamadan sonra gelen kayıtlar (eksik kod açılıp *Yeniden
başlat*, *Yenileri al*, canlı eşitlemenin yeni rezervasyonu) o turda işlenmez: kart *Bitti* derken "… profil ve … rezervasyon geldi" satırını
gösterir; bunlar adım 7.4'te (ya da hemen istenirse **Tamamlama → Başlat** ile) işlenir. Veri kaybı değildir, bekler.

### Adım 7 — Geçiş gecesi (Fidelio kapandıktan sonra, bu sırayla)

| # | Adım | Panelde ne görülür | Sorun olursa |
|---|---|---|---|
| 7.1 | Profiller ve Rezervasyonlar → *Yenileri al* | Kart *Çalışıyor*, sonra *Bitti*; yeni = son kayıtlar | Hatalı satır: §28.7 adım 7 |
| 7.2 | Miscellaneous → Mutabakat | İçerideki ve hareketler temiz | Temiz değilse 7.3'e geçilmez (§28.2). Aktarımdan önce çıkmış bugünkü çıkışlar bilgi satırıdır ("aktarılmaz, folyo arşivinde"), fark değil |
| 7.3 | Önce Geçiş Merkezi → kontrol listesinde *Eski PMS'te son gece kapanışı* ve *Son rezervasyon eşitlemesi* işaretlenir; sonra **Açık bakiyeler → Açık bakiyeleri aktar** (yalnız bir kez) | Düğme açık; sonra "Fidelio bakiyesi" = "aktarılan bakiye"; pencere başına bir devir kaydı | Düğme kapalıysa kartta nedeni yazar: kip *Veri aktarımı* / *Paralel dönem* değil, rezervasyon aktarımı bitmemiş (7.1 sürüyor), ya da iki işaret yok / 12 saatten eski (eski provadan kalan işaret sayılmaz; geri alınıp yeniden işaretlenir). Sırada beklerken koşul bozulursa iş çalışmaz, nedeni istek listesinde görünür. §28.7 adım 13–14 |
| 7.4 | **Folyo arşivi → Başlat** (son tur) ve **Tamamlama → Başlat** | Arşiv baştan gezer, satırlar güncellenir, çift kayıt yok; Fidelio'dan kalkanlar *Fidelio'da artık yok* | Kapanışı beklemez: canlıya geçtikten sonraki günlerde de sürebilir (RS PMS folyosuna, gün sonuna karışmaz) |
| 7.5 | İş günü eşitlendikten sonra (`pms:set-business-date`, §28.3) **Rezervasyon → Müsaitlik → Yeniden hesapla** (Alt+R): paralel dönemin ilk gününden bugüne, 31 günlük parçalar hâlinde (başlangıç tarihi + *31 gün*, sonra sonraki 31 gün) | Her parçadan sonra "Müsaitlik yeniden hesaplandı"; paralel dönemde çıkmış misafirlerin kalınan geceleri artık satış (HATA-153: RS iş günü gerideyken çıkışta, RS iş gününden sonraki gece satış sayılmamıştı) | Fidelio tamamlamasının yazdığı geçmiş günlerin (RS PMS'in ilk kendi gününden önce) oda / OOO / OOS sayısı korunur, yalnız satış ve blok yeniden hesaplanır. Parça atlanırsa o aralık yeniden hesaplanır; işlem tekrarlanabilir, veri silmez |

### Bu yönerge yazılırken bulunanlar (panel)

1. ~~*Açık bakiyeler* kartı tamamlama ve folyo arşivinin üstündeydi, düğmesi her zaman açıktı.~~ Düzeltildi: kart en altta; düğme, adres,
   istek kuyruğu (sıraya girerken ve çalışırken) ve `pms:fidelio-sync --balances` yalnız geçiş gecesi koşullarında açık (7.3), değilse
   nedeni yazılır.
2. ~~Tamamlamanın rezervasyon aşaması rezervasyon aktarımını beklemiyordu, erken *Bitti* diyordu.~~ Düzeltildi: aktarım bitene dek
   "Rezervasyonlar bekleniyor"da kalır, bitince kendiliğinden sürer (adım 5).
3. Folyo arşivi rezervasyonlarda *Yenileri al* basılınca duraklıyordu: düzeltildi (bitmiş imlecin yenileri alması arşivi durdurmaz).
4. ~~Elle duraklatılan kartın sürdürme düğmesi de *Tekrar dene* yazıyordu.~~ Düzeltildi: elle duraklatılan kart *Sürdür*, üst üste hatayla
   duran kart *Tekrar dene* (profil, rezervasyon, tamamlama, folyo arşivi).
5. ~~Tamamlamanın envanteri ilk boş 31 günlük dilimde bitiyordu.~~ Düzeltildi (proisv-tam): Fidelio'nun en eski gününe kadar gider.
6. ~~Geçiş provası (20 000 profil, 3 000 rezervasyon): tamamlama bittikten sonra gelen rezervasyonlar işlenmiyor, kart yine "Bitti · 137 /
   145" diyordu.~~ Düzeltildi: kart kaç kaydın sonradan geldiğini ve ne zaman işleneceğini yazar (paralel dönem paragrafı).
7. ~~Rezervasyonlar kartı yalnız eksik VIP / kanal kodu varken de kırmızı "bu kodlu rezervasyonlar aktarılmaz" diyordu.~~ Düzeltildi:
   durdurmayan türler ayrı bilgi satırında.
8. ~~Güncelleme sırasında parti süreci ölünce (sunucu yeniden başladı) *Sürdür*'den sonra kart "Çalışıyor · sonraki parti …" deyip kilit
   düşene dek (en çok 20 dk) hiçbir şey yapmıyordu, nedeni yazmıyordu.~~ Düzeltildi: 3 dk'dan uzun bekleyen kartta "Sırada" satırı (adım 1.4).
9. ~~Mutabakat (7.2) aktarımdan önce Fidelio'da çıkmış bugünkü konaklamayı "RS PMS'te yok" farkı sayıyordu; bilerek aktarılmadığı için fark
   hiç kapanmıyor, 7.2 temiz olmuyordu.~~ Düzeltildi: bilgi satırı. İçerideyken RS PMS'te olmayan misafir yine farktır.

## 28.9 Simphony aktarıcısı (isteğe bağlı; docs/04 §4.8)

Paralel dönemde önerilen yol IFC8 log klasörüdür (§4.7). Aktarıcı yalnız otel kararıyla açılır: kasa ile Fidelio arasına RS PMS sunucusu girer.
RS PMS sunucusu IFC8 bilgisayarıyla (192.168.200.11) aynı ağdadır; güvenlik duvarı ve erişim henüz denenmedi.

> **Canlı IFC8 portuna (192.168.200.11:5010) deneme bağlantısı açmayın** (telnet, `nc`, port tarama, izleme yazılımı). Oracle belgesi
> (E94145 XML POS, *Client/Server*): bir portta tek istemci olur, yeni istemci bağlanınca arayüz **eskisini kapatır**, yeniden kurulması
> birkaç saniye sürebilir. O belge IFC8'in XML POS sürücüsünü anlatır; otelin M87 sürücüsü için ayrı belge yok, aynı davrandığı varsayılır.
> Yani tek bir yoklama kasaların bağlantısını düşürebilir. RS PMS de bu porta yoklama yapmaz.

### A. Önce kasaya dokunmayan yol (canlı saatte yapılabilir)

1. RS PMS sunucusundan yalnız: `ping -c 3 192.168.200.11` ve dosya paylaşımı portu `timeout 3 bash -c '</dev/tcp/192.168.200.11/445' && echo açık`.
2. IFC8 klasörü salt okunur bağlanır (docs/04 §4.7), Ayarlar → Simphony → *IFC8 log klasöründen*, *Folyoya yaz* kapalı.
3. Birkaç gün Mutabakat → *POS çekleri* izlenir. Yeterliyse burada durulur; aktarıcı gerekmez.

### B. Hazırlık (kasaya etkisi yok)

1. **Port:** RS PMS sunucusunda gelen TCP **5010**, güvenlik duvarında **yalnız 192.168.200.9** (Simphony sunucusu CAPS-ROCKS). CSF:
   `/etc/csf/csf.allow`'a `tcp|in|d=5010|s=192.168.200.9`, sonra `csf -r`; 5010 genel açık portlar (`TCP_IN`) listesinde olmamalı. Giden:
   RS PMS → 192.168.200.11:5010 (çıkış kısıtlıysa `tcp|out|d=5010|d=192.168.200.11`). IFC8 bilgisayarının Windows güvenlik duvarı RS PMS
   sunucusundan 5010'a izin vermeli; kural eklenir, bağlanarak denenmez.
2. **Servis (root):** `scripts/rs-pms-simphony-aktarici.service` (kurulum dosyanın başında; CWP'de `User=pms`, yol `/home/pms/rs-pms`).
   systemd yoksa Ayarlar → Cron / Arka plan servisleri'ndeki satır; o zaman ölen süreç en geç bir dakikada kalkar, bu yüzden systemd tercih edilir.
3. Bugünkü EMC değerlerinin ekran görüntüsü alınır: #101 → TCP Host **192.168.200.11**, Port **5010**.

### C. Test ödeme tipiyle deneme (Fidelio'ya hiç gitmez)

Deneme #102'nin ucuna gerçek IFC8 **konmaz**: #102 aktarıcıdan geçip aynı IFC8 portuna bağlanırsa #101'in canlı bağlantısını düşürür.

1. RS PMS sunucusunda sahte IFC8: `php scripts/simphony-sahte-ifc8.php --port=5099` (her kaydı "TEST - KAYIT YOK" ile reddeder, yalnız 127.0.0.1).
2. Ayarlar → Simphony → *Aktarıcı*: dinleme 0.0.0.0:5010, izinli 192.168.200.9, IFC8 adresi **127.0.0.1**, port **5099**, Etkin. Bu sırada
   log klasörü okunmaz; dönünce kaldığı yerden okur.
3. EMC: yeni arayüz #102 (MF_ENH, #101'in seçenekleriyle; TCP Host RS PMS sunucusu, Port 5010), bir test RVC'sinde boş bağlantı no, ayrı
   "TEST" ödeme tipi ve düğmesi. Service Host sakin saatte yeniden başlatılır (bütün kasaların PMS bağlantısı kısa süre kesilir).
4. Test kasasında ödeme "TEST - KAYIT YOK" ile reddedilir; RS PMS'te Son çekler'de aynı çek **Ret** görünür. Bozuk Türkçe harf, tutar,
   RVC ve kasa no kontrol edilir. Çek silinir / iptal edilir.
5. Sahte IFC8 durdurulup yeniden denenir: kasanın verdiği bağlantı hatası not edilir.
6. **#102 EMC'den kaldırılır**, Service Host yeniden başlatılır. Ekranda *Simphony bağlı değil* görülmeden D'ye geçilmez.

### D. Gerçek geçiş (sakin saat; FOM ve IT kasada)

1. Ayarlar → Simphony: IFC8 adresi **192.168.200.11**, port **5010**. Aktarıcı bu anda IFC8'e bağlanmaz; ilk bağlantı Simphony'den gelince olur.
2. EMC → *Setup → Interfaces* → #101 → TCP Host = RS PMS sunucusu, Port 5010 → Service Host yeniden başlatılır.
3. Kontrol: oda sorgusu; küçük bir oda hesabı ve iptali; nakit çek; olmayan oda (ret). Dördü Fidelio'da da RS PMS *Son çekler*'de de görünür.
4. `php artisan pms:health` → *Simphony aktarıcı* TAMAM. İlk gün Mutabakat → *POS çekleri* bakılır.
5. Sorun olursa beklemeden geri dönülür (E). Kasa 30 sn zaman aşımı bekler; ikinci denemede de gelmiyorsa dönülür.

### E. Geri dönüş (eski adrese)

1. EMC → #101 → TCP Host **192.168.200.11**, Port **5010** → Service Host yeniden başlatılır. RS PMS sunucusu kapalı olsa da yapılabilir.
2. Kasada oda sorgusu denenir.
3. **Sonra** Ayarlar → Simphony → kaynak *IFC8 log klasöründen* (onay kutusu ekranda yalnız bağlantı hâlâ açıksa çıkar). Sıra önemlidir: önce
   RS PMS kapatılırsa kasa Fidelio'suz kalır. Log kaldığı yerden okunur, aktarıcının kaydettikleri ikinci kez girmez.

### F. İşletme

- `guncelle.sh` aktarıcıyı durdurmaz. `pms:health` "yeni sürüm kurulu" derse sakin saatte `systemctl restart rs-pms-simphony-aktarici`
  (cron ile: `pkill -f simphony-aktarici.php`, en geç bir dakikada kalkar); Simphony yeniden bağlanır.
- RS PMS sunucusu bakıma alınacaksa (yeniden başlatma, ağ) önce E yapılır.
- Geri yükleme ya da sıfırlama veritabanındaki kaynağı değiştirebilir; aktarıcı kendi ayar dosyasıyla sürer, `pms:health` uyuşmazlığı HATA gösterir.
- **RS PMS'e geçiş gecesi** (§28.4): EMC zaten RS PMS'i gösterdiğinden yalnız Ayarlar → Simphony'de kaynak *Simphony'den doğrudan* yapılır (onay
  kutusuyla) ve `pms:simphony-listen` servisi açık olur. Aynı port 5010'dur; Simphony yeniden bağlanır.

