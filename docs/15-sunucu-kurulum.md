# 15. Sunucu kurulumu, yedekleme ve işletim

Otel sunucusunda (iç ağ) RS PMS'in canlıda çalışması için gerekenler. Örnekler Ubuntu 24.04 LTS içindir; yol `/var/www/rs-pms`.

## 15.1 Gerekenler

| Bileşen | Sürüm / not |
|---|---|
| PHP | 8.3; eklentiler: `bcmath ctype curl dom fileinfo gd intl mbstring mysql opcache pdo_mysql redis xml zip` |
| Veritabanı | MySQL 8 ya da MariaDB 10.11+ (utf8mb4) |
| Redis | 7 (oturum, önbellek, kuyruk) |
| Web | Nginx + PHP-FPM |
| Node | 20 LTS (yalnız `npm run build` için) |
| Composer | 2 |
| Diğer | `mysqldump` / `mariadb-dump`, `gzip`, `supervisor` |
| Fidelio bağlantısı | Java 17 JDK (`dnf install -y java-17-openjdk-devel`, root) + `bash scripts/fidelio-surucu.sh` (pms): Oracle JDBC thin sürücüsü (ojdbc8 19.x + orai18n, SHA-256 doğrulanır) ve JDBC köprüsü. PHP'ye Oracle / ODBC eklentisi gerekmez; Instant Client kurulmaz (docs/06 §6.6) |

```bash
sudo apt install nginx mariadb-server redis-server supervisor php8.3-fpm php8.3-{bcmath,curl,gd,intl,mbstring,mysql,opcache,redis,xml,zip} composer nodejs npm
```

Kimlik / pasaport tarama kutusu için (MRZ okuma, ağ klasörünün fstab ile bağlanması: docs/23):

```bash
sudo apt install tesseract-ocr poppler-utils imagemagick
```

## 15.2 İlk kurulum

```bash
sudo mkdir -p /var/www/rs-pms && sudo chown $USER:www-data /var/www/rs-pms
```
```bash
git clone https://github.com/MEHMET-UZUNCA/rs-pms.git /var/www/rs-pms
```
```bash
cd /var/www/rs-pms && composer install --no-dev --optimize-autoloader
```
```bash
cp .env.example .env && php artisan key:generate
```

`.env` canlı değerleri (parolalar yalnız sunucuda; depoya, sohbete, e-postaya yazılmaz):

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://pms.rocks.local
APP_LOCALE=en
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_DATABASE=rs_pms
DB_USERNAME=rs_pms
DB_PASSWORD=...
SESSION_DRIVER=redis
SESSION_LIFETIME=30          # ortak ön büro bilgisayarları: 30 dk boşta kalan oturum kapanır (otel karar verir)
SESSION_SECURE_COOKIE=true   # oturum çerezi yalnız HTTPS (APP_URL https ise zaten varsayılan; G-6)
AUTH_REMEMBER_MINUTES=720    # "Beni hatırla" süresi, dk (varsayılan 12 saat; G-6)
CSP_ENFORCE=false            # CSP önce yalnız raporlanır (Report-Only); ekranlar denenip ihlal logu temizse true (G-7)
QUEUE_CONNECTION=redis
CACHE_STORE=redis
LOG_CHANNEL=daily            # günlük log dosyası, 14 gün saklanır (LOG_DAILY_DAYS)
MAIL_...                     # onay mektubu için SMTP
BACKUP_PATH=/var/backups/rs-pms
BACKUP_COPY_PATH=/mnt/yedek/rs-pms   # ikinci disk ya da ağ paylaşımı
BACKUP_KEEP_DAYS=30
```

```bash
php artisan migrate --force && php artisan db:seed --class=RocksHotelReferenceSeeder --force
```
```bash
npm ci && npm run build
```
```bash
php artisan pms:create-user MU "M.U" kullanici@ornek.com --role=admin
```
```bash
php artisan optimize && sudo chown -R www-data:www-data storage bootstrap/cache
```

## 15.3 Nginx (HTTPS)

İç ağda da HTTPS kullanılır (şifreler ve misafir bilgileri ağda açık gitmez). Otelin iç sertifikası ya da kendi imzalı sertifika.

```
server {
    listen 443 ssl http2;
    server_name pms.rocks.local;
    ssl_certificate     /etc/ssl/rocks/pms.crt;
    ssl_certificate_key /etc/ssl/rocks/pms.key;
    root /var/www/rs-pms/public;
    index index.php;
    client_max_body_size 20m;
    add_header X-Frame-Options SAMEORIGIN always;
    add_header X-Content-Type-Options nosniff always;
    add_header Strict-Transport-Security "max-age=31536000" always;   # statik dosyalar için de (uygulama PHP cevaplarına kendisi koyar)
    server_tokens off;                                               # nginx sürümü gizli
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ { include snippets/fastcgi-php.conf; fastcgi_pass unix:/run/php/php8.3-fpm.sock; }
    location ~ /\.(?!well-known) { deny all; }
}
server { listen 80; server_name pms.rocks.local; return 301 https://$host$request_uri; }
```

Güvenlik başlıkları (docs/27 G-7). Uygulama PHP cevaplarına kendisi koyar (`App\Http\Middleware\SecurityHeaders`); nginx'te yalnız yukarıdaki
satırlar (statik dosyalar için) gerekir, CSP nginx'e **eklenmez** (iki CSP başlığı birlikte en sıkısını uygular, PDF önizleme bozulur).

| Başlık | Değer | Not |
|---|---|---|
| `Content-Security-Policy` | `default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'` | Yalnız HTML sayfalarında. Ekranlarda satır içi betik (onsubmit / onclick) olduğu için `'unsafe-inline'`; dış kaynak (CDN, font) yok. Ek önizlemesi kendi sıkı CSP'sini koyar, PDF'e CSP konmaz. **Varsayılan `Content-Security-Policy-Report-Only`** (+ `report-uri /csp-report`): tarayıcı hiçbir şeyi engellemez, ihlali bildirir, uygulama `laravel.log`'a `CSP ihlali` (sayfa, kural, engellenen adres; sorgu dizesi atılır) yazar. Canlıda bir süre log izlenir, ihlal yoksa `.env` `CSP_ENFORCE=true` + `php artisan config:cache` ile uygulanır |
| `Strict-Transport-Security` | `max-age=31536000` | Yalnız HTTPS isteğinde. İç alan adı (`.local`) olduğu için `includeSubDomains` / `preload` yok |
| `X-Frame-Options` | `SAMEORIGIN` | CSP `frame-ancestors 'self'` ile aynı |
| `X-Content-Type-Options` | `nosniff` | |
| `Referrer-Policy` | `same-origin` | |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=(), payment=(), usb=()` | Tarayıcıdan kamera / mikrofon kullanılmaz (kimlik tarama ağ klasöründen, docs/23) |

Çerezler: oturum çerezi `HttpOnly`, `SameSite=Lax`, `APP_URL` https ise `Secure` (G-6). TLS: yalnız TLS 1.2 / 1.3
(`ssl_protocols TLSv1.2 TLSv1.3;`, Ubuntu 24.04 nginx varsayılanı).

## 15.4 Zamanlanmış işler (cron)

```bash
echo '* * * * * www-data cd /var/www/rs-pms && php artisan schedule:run >> /dev/null 2>&1' | sudo tee /etc/cron.d/rs-pms
```

| Ne | Ne zaman |
|---|---|
| Döviz kurları (`pms:fetch-exchange-rates`) | 09:05 ve 15:40 (İstanbul) |
| Fidelio günlük toplamları ve kurları (`pms:fidelio-daily --scheduled`) | 02:00–05:59 arası 10 dakikada bir denenir, gecede bir kez okur (Lefkoşa; docs/06 §6.9) |
| Veritabanı yedeği (`pms:backup`) | 04:15 (ekler ve taramalar da, `--files`) ve 08 / 12 / 16 / 20:00 (Lefkoşa) |

Misafir verisi silinmez (otel kararı): anonimleştirme düğmesi, komutu, aylık görevi ve saklama süresi ayarı yoktur.

Gece kapanışı otomatik değildir; gece müdürü Miscellaneous → Night Audit'ten çalıştırır.

## 15.5 Sürekli çalışan işlemler (Supervisor)

Simphony dinleyicisi (TCP 5010) ve kuyruk işçisi sürekli çalışmalı; düşerse Supervisor yeniden başlatır.

`/etc/supervisor/conf.d/rs-pms.conf`:

```
[program:rs-pms-simphony]
command=php /var/www/rs-pms/artisan pms:simphony-listen --max-messages=20000 --max-memory=128
user=www-data
autostart=true
autorestart=true
startretries=100
stopwaitsecs=10
stdout_logfile=/var/www/rs-pms/storage/logs/simphony.log
stdout_logfile_maxbytes=20MB
redirect_stderr=true

[program:rs-pms-queue]
command=php /var/www/rs-pms/artisan queue:work --sleep=3 --tries=3 --max-time=3600
user=www-data
autostart=true
autorestart=true
stdout_logfile=/var/www/rs-pms/storage/logs/queue.log
stdout_logfile_maxbytes=20MB
redirect_stderr=true
```

```bash
sudo supervisorctl reread && sudo supervisorctl update && sudo supervisorctl status
```

Dinleyici `--max-messages` mesajdan ya da `--max-memory` MB bellekten sonra iki mesaj arasında temiz çıkar (EKSIK-75); `autorestart=true`
onu hemen yeniden başlatır, Simphony bağlantıyı kendisi yeniden kurar. Supervisor yoksa systemd birimi: `scripts/rs-pms-simphony.service`
(`Restart=always`; kurulum dosyanın başında). `--max-memory` başlangıç belleğinden düşük verilirse dinleyici ilk mesajdan önce çıkıp
sürekli yeniden başlardı: sınır en az başlangıç + 16 MB'a yükseltilir ve bir uyarı yazılır.

**Simphony aktarıcısı** (yalnız Ayarlar → Simphony'de kaynak *Aktarıcı* seçilirse; docs/04 §4.8, kurulum docs/28 §28.9) ayrı servistir:
systemd birimi `scripts/rs-pms-simphony-aktarici.service`. `guncelle.sh`, `geri-yukle.sh` ve `sifirla.sh` onu durdurmaz: kasa bağlantısı
kesilmez, kopya dosyada birikir. Kodu değiştiyse `pms:health` sakin saatte yeniden başlatılmasını ister.

Güvenlik duvarı: 5010 numaralı port yalnız Simphony sunucusuna (192.168.200.9) açılır; 443 yalnız otel ağına.

```bash
sudo ufw allow from 192.168.200.11 to any port 5010 proto tcp && sudo ufw allow from 192.168.200.0/24 to any port 443 proto tcp
```

## 15.6 Yedekleme ve geri yükleme

`pms:backup` veritabanının tutarlı bir dökümünü alır: `--single-transaction` ile, tablo kilitlemeden. Dökümü gzip'ler, `BACKUP_PATH`'e
yazar ve `BACKUP_COPY_PATH`'e kopyalar. `BACKUP_KEEP_DAYS`'ten eski yedekleri **iki yerde de** siler.

Denetim 19:

- Kopya alınamazsa (paylaşım bağlı değil, disk dolu, boyut tutmuyor) komut hata verir. Yerel yedek kalır. `scripts/guncelle.sh` bu durumda durur (`--yedeksiz` ile bilerek geçilir).
- Zamanlanmış yedekler `--keep` vermez; süre yalnız `BACKUP_KEEP_DAYS`'ten gelir.

Değerler `config/backup.php` üzerinden okunur; `.env` değişince `php artisan optimize` (yapılandırma önbelleği) yeniden çalıştırılır.

Yedek yalnız mysqldump'ın kendi çıkış kodu 0 ise ve dökümün son satırı `-- Dump completed …` ise başarılı sayılır (denetim 1); bağlantı
yarıda koparsa dosya silinir ve komut hata verir. `scripts/geri-yukle.sh` de bu satırı görmeden hiçbir tabloyu silmez.

Sunucunun `my.cnf`'inde `[mysqldump] skip-comments` ya da `compact` olabilir; o zaman bu satır yazılmaz. `pms:backup` bu yüzden
`--skip-compact --comments` verir, komut satırı `my.cnf`'i ezer. MariaDB 10.11'de yalnız `--comments` yetmedi.

`geri-yukle.sh` yorumsuz alınmış eski ya da dış bir dökümü de reddetmez:

- Dökümün başında `-- MariaDB dump` varsa ama sonunda bu satır yoksa döküm yarıda kesilmiştir; reddedilir.
- Yorumsuz dökümün son satırı oturum ayarını geri alan `/*!… SET … */;` ise döküm tam sayılır.
- `--compact` dökümde döküm yalnız `--sonu-denetlenmeden` ile, bilerek yüklenir.

Yedek dosyaları ve ikinci kopyaları `0640` izinle yazılır (yalnız sahip ve grup okur; tam veritabanı dökümü ve kimlik taramaları), yedek
klasörleri `0750`. Bu düzeltmeden önce alınmış kopyalar `0644` olabilir; bir kez düzeltin:

```bash
sudo chmod 0640 /mnt/yedek/rs-pms/rs-pms_* && sudo chmod 0750 /mnt/yedek/rs-pms   # BACKUP_COPY_PATH
```

`--files` ile `storage/app/private` da aynı zaman damgasıyla `rs-pms_files_{zaman}.tar.gz` olarak yedeklenir. Bu klasörde misafir
ekleri, kimlik / pasaport taramaları ve aktarım dosyaları durur; geçici `tmp` klasörü yedeğe girmez.

Zamanlayıcı şu yedekleri kendisi alır:

- Her gece 04:15: veritabanı ve dosyalar (`--files`).
- 08 / 12 / 16 / 20:00: yalnız veritabanı.

Elle tam yedek almak için:

```bash
cd /var/www/rs-pms && sudo -u www-data bash scripts/yedek.sh
```

Betiklerde kimlik bilgisi yoktur. Veritabanı bağlantısı ve yedek klasörleri `.env`'den okunur (`DB_*`, `BACKUP_PATH`,
`BACKUP_COPY_PATH`, `BACKUP_KEEP_DAYS`). Parola komut satırına yazılmaz; yalnız sahibinin okuyabildiği geçici bir seçenek dosyasına
yazılır ve iş bitince silinir.

Gün içi kayıp riskini dakikalara indirmek için MySQL / MariaDB ikili günlüğü (binlog) açılır —
`/etc/mysql/mariadb.conf.d/60-rspms.cnf`:

```
[mysqld]
log_bin = /var/log/mysql/mysql-bin
binlog_format = ROW
expire_logs_days = 7
```

Yedeklerin bir kopyası mutlaka sunucunun dışında olmalıdır (`BACKUP_COPY_PATH`: ikinci disk ya da ağ paylaşımı). Yedeğin işe
yaradığı **ayda bir** denenir (§15.11).

**Gerçek geri dönüş (felaket):**

```bash
cd /var/www/rs-pms && sudo -u www-data bash scripts/geri-yukle.sh --canli \
  --db /var/backups/rs-pms/rs-pms_mysql_2026-12-01_041500.sql.gz --dosyalar /var/backups/rs-pms/rs-pms_files_2026-12-01_041500.tar.gz
```

Betik sırasıyla şunları yapar:

1. Onay ister: "GERI YUKLE" yazılır.
2. Siteyi bakım moduna alır.
3. Simphony / santral / TV dinleyicilerini, kuyruk işçisini ve dakikalık arka plan işlerini (IFC8 logu, Fidelio / canlı eşitleme, tarama
   klasörü, zamanlanmış görevler) durdurur; cron'un kilit dosyalarını (`~/.simphony.lock`, `.pbx.lock`, `.tv.lock`, `.queue.lock`; başka
   klasörse `RS_PMS_LOCK_DIR`) betik bitene kadar kendisi tutar, cron bunları yeniden başlatamaz (denetim 11). Supervisor / systemd
   kullanılıyorsa ve servis yeniden başlarsa betik veritabanına dokunmadan durur: önce `sudo supervisorctl stop rs-pms-simphony rs-pms-queue`.
4. Şimdiki durumun yedeğini alır (`pms:backup --files`; servisler durmuşken, sonradan gelen Simphony çeki kaybolmaz). Yanlış yedek
   seçilirse buradan geri dönülür.
5. Veritabanını boşaltır ve yedeği yükler.
6. `storage/app/private`'ı yedekteki ile değiştirir. Eski klasör `private.onceki-{zaman}` adıyla kalır; kontrol ettikten sonra silin.
7. `migrate --force` ve önbellek temizliği yapar.
8. Doğrular (§15.11'deki sayılar ve ek dosyaları), sonra siteyi açar. Betik çıkınca kilitler bırakılır; cron servisleri bir dakika içinde başlatır.

Bir adım hata verirse site bakım modunda kalır. Sonra:

- Gerekirse binlog'dan yedek saatinden arıza anına kadar olanlar uygulanır (`mysqlbinlog --start-datetime=…`).
- `php artisan pms:health` çalıştırılır (§15.12).
- Arka plan işleri yeniden başlatılır (§15.5).

## 15.7 Güncelleme

```bash
cd /var/www/rs-pms && php artisan pms:backup && php artisan down
```
```bash
git pull && composer install --no-dev --optimize-autoloader
```
```bash
php artisan migrate --force && php artisan db:seed --class=RocksHotelReferenceSeeder --force
```
```bash
npm ci && npm run build && php artisan optimize:clear && php artisan optimize
```
```bash
sudo supervisorctl restart rs-pms-simphony rs-pms-queue && php artisan up
```

Gece kapanışı sırasında ya da Simphony yoğunken (yemek saatleri) güncelleme yapılmaz.

**`scripts/guncelle.sh` hata davranışı (denetim 10):** yedek alınamazsa hiçbir şey yapmadan durur, site açık kalır; bilerek yedeksiz
güncellemek için `bash scripts/guncelle.sh --yedeksiz`. Göçten önceki bir adım (pull, paketler) hata verirse veritabanı değişmemiştir, site
eski ekranlarla yeniden açılır. Göç başladıktan sonraki hatada site **bakım modunda kalır** (yarım şemayla açılmaz): sebep giderilip betik
yeniden çalıştırılır. MariaDB DDL'i geri almadığı için DDL içeren göçler yeniden çalıştırılabilir yazılır (var olan sütun / dizin / tablo
atlanır; ör. `2026_12_16_130000_single_open_cashier_shift`, `2026_12_18_200000_room_service_flags_and_hk_reports`).

**Günlük ve "YARIDA KALDI" kutusu:** betiğin bütün çıktısı ekrana ve `storage/logs/guncelleme-YYYYAAGG-SSDDss.log`'a yazılır (dosya `0600`;
betik `.env`'i ya da parolaları yazmaz). Bir adım hata verirse (Ctrl+C ya da sonlandırma da) en sonda kutu içinde yazar:

| Satır | Ne |
|---|---|
| Duran adım | Yedek, Bakım modu, Kod (git pull), PHP paketleri, Veritabanı, Tanımlar, Ekranlar, Önbellek, Saat dilimi kesimi, Site açılıyor |
| Adımın komutu | Elle denemek için (ör. `npm ci --no-audit --no-fund && RAYON_NUM_THREADS=1 UV_THREADPOOL_SIZE=1 npm run build`) |
| Site | AÇIK (hiçbir şey değişmedi) · AÇILDI (göçten önce; veritabanı değişmedi) · BAKIM MODUNDA (503; göç başladı) |
| Yapılacak | Sebebi giderip `bash scripts/guncelle.sh`; göç başladıysa göçler kaldığı yerden sürer, gerekirse yedekten dönüş §15.6 |

Hata mesajı kutunun hemen üstündedir; SSH koptuysa günlükten okunur. SSH bağlantısının kopması güncellemeyi durdurmaz (betik `SIGHUP`'ı yok
sayar, günlüğe yazmayı sürdürür). Site bakımda kaldıysa `php artisan pms:health` **Bakım modu** satırında HATA verir, son günlüğü ve komutu yazar.

**Betik git pull'dan sonra kendini yeniden başlatır** (`--cekildi`, iç kullanım): kalan adımlar çekilen yeni betikten çalışır, aynı günlüğe
yazar. Betiğin gövdesi tek işlevdir; bash onu baştan okur, `git pull` dosyayı değiştirse de çalışan betik bozulmaz. Bu sürüme eski betikle
güncellenirken (git dosyayı yenisiyle değiştirir, eskisi okunmaya devam eder) eski betik kendi adımlarını bitirir; günlük ve kutu bir
sonraki güncellemeden başlar.

**Tanım seeder'ı (`RocksHotelReferenceSeeder`) her güncellemede çalışır ve yalnız eksik olanı ekler** (denetim 2): otelin ekrandan değiştirdiği
oda tipi, oda (tip, sigara, etkinlik, özellikler), outlet ve eşlemeleri, departman kodu (ad, grup, gelir kovası, ödeme türü, vergi), döviz, tesis
adı ve rol adı korunur. Yetki rollere (admin dahil) yalnız sisteme ilk kez eklendiğinde verilir; otelin rolden kaldırdığı yetki geri gelmez
(`ModuleDefaultsSeeder` de aynı kural). Eski seed değerlerinin tek seferlik düzeltmeleri `pms_settings.reference.legacy_fixes` ile bir kez yapılır.

Güncellemeden sonra `composer audit` çalıştırılır; uyarı varsa aynı ana sürümde paket güncellemesi istenir (docs/27 §27.8).

**Büyük dizin ekleyen göçler.** `2026_12_16_100000_performance_indexes` iki dizin ekler (müsaitlik: `pms_reservation_nights`
oda tipi + gün; Manager raporu / gece kapanışı: `pms_postings` kapsayan dizin). MariaDB'de çevrimiçi eklenir
(`ALGORITHM=INPLACE, LOCK=NONE`): tablolar okunur ve yazılır durumda kalır, kilit beklenmez. Ölçüm: 1 milyon folyo kaydı ve
240 bin gece satırında toplam ~12 sn. Daha büyük veride süre kayıt sayısıyla doğrusal artar (10 milyon kayıtta birkaç dakika);
yine de gece kapanışı dışında ve sakin saatte çalıştırın. Dizin ekleme sırasında diskte tablo boyutu kadar geçici alan gerekir.
`2026_12_24_100000_card_and_home_performance` iki dizin daha ekler: `pms_reservation_nights` oda + gün (rezervasyon kartındaki
uygun oda listesi) ve `pms_profiles` için sanal `birth_mmdd` sütunu (ay·100+gün, saklanmaz) + otel + `birth_mmdd` dizini (ana sayfa
doğum günleri). Gece dizini çevrimiçi; sanal sütun MariaDB'de anlık eklenir, dizini 150 bin profilde <1 sn. Ölçüm (QA boyutu: 60 bin
rezervasyon, 150 bin profil, 1 milyon folyo kaydı; 10 eşzamanlı kullanıcı, 60 sn): p95 ana sayfa 1.117 → 873 ms, kart 850 → 759 ms,
folyo 884 → 778 ms; tek istekte ana sayfa ~150 → 57 ms, kart ~115 → 52 ms. Geri alma MariaDB 1553 kuralına uygun.
`2026_12_24_110000_room_rack_index` Room Rack için `pms_reservations` (property_id, status, departure_date, arrival_date, room_id)
dizinini çevrimiçi ekler (60 bin rezervasyonda ~0,2 sn); Room Rack çubuk döngüsü de tarihi bir kez ayrıştırır. Room Rack tek istekte
~375 → ~100 ms. İki değişiklikle aynı yük testinde p95: ana sayfa 1.117 → 384, kart 850 → 367, folyo 884 → 360, Room Rack 1.519 → 479,
bütün istekler 1.030 → 381 ms (4 çekirdek, 4 PHP işçisi; yük altındaki gecikmenin çoğu kuyruk: Room Rack işçileri tutuyordu).

## 15.7a Oturum ve giriş güvenliği

- Yetkiler istek başına bir kez okunur (`App\Support\PermissionSet`, istek özniteliğinde): sayfadaki her `@can` ayrı sorgu değildir.
  Rol / izin değişikliği ve tesisten çıkarma bir sonraki istekte geçerlidir (HATA-40, HATA-49).
- Açık oturum her istekte denetlenir: kullanıcı pasif yapılır, kilitlenir, hiçbir tesise yetkisi kalmaz ya da şifresi (kendisi ya da
  yönetici) değişirse oturum kapanır ve giriş ekranı "Oturumunuz kapandı" der. Kendi şifresini değiştiren kişinin o oturumu açık kalır,
  diğer bilgisayarlardaki oturumları kapanır; "Beni hatırla" anahtarları da geçersiz olur.
- Giriş sınırı kullanıcıya bağlıdır (kullanıcı adı, e-posta, büyük/küçük harf aynı sayaç): dakikada 5 hatalı deneme. IP başına
  5 dakikada 30 hatalı deneme üst sınırı vardır.
- Hesap kilidi (Suite8 gibi): art arda N hatalı şifrede hesap kilitlenir (Global Settings → Hotel "Hatalı girişte kullanıcı kilidi",
  varsayılan 5, 0 = kapalı; kullanıcının ilk tesisinin ayarı). Kilitli, pasif ya da yanlış şifre aynı mesajı verir. Kilidi
  Ayarlar → Kullanıcılar → *Kilidi aç* (Alt+K, izin `setup.users.unlock`) açar; kilitlenme ve açılma değişiklik kaydına yazılır.
- Rol atama / rol izinleri: kişi yalnız kendi rolündeki izinlerin alt kümesini atayabilir, kendinde olmayan izni ekleyip kaldıramaz
  (admin ve SUP hariç). Roller bütün tesislerde ortaktır.
- Kişi rolünde kendisinde olmayan izin bulunan kullanıcıyı düzenleyemez, şifresini sıfırlayamaz, kilidini açamaz (G-9; admin ve SUP hariç);
  listede o kullanıcıda bu düğmeler çalışmaz.
- Bütün cevaplarda `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, `Permissions-Policy`;
  HTML sayfalarında CSP (varsayılan yalnız rapor, `CSP_ENFORCE=true` ile uygulanır), HTTPS'te HSTS (§15.3, docs/27).

## 15.8 Kontrol listesi (canlıya geçmeden)

Önce `php artisan pms:golive-check` (HATA kalmamalı): `pms:health`'in bütün satırlarını (§15.12) ve geçişe özgü denetimleri
(.env, CSP, arayüz kayıtları, rota izin matrisi, kullanıcılar, Logo) birlikte basar. Geçiş gecesinin sırası, geri dönüş ve ilk hafta: docs/28.
Canlıdan sonra her gün ve izleme cron'unda `pms:health` kullanılır.

- [ ] `APP_DEBUG=false` (açıkken hata ekranları dosya yolu / sorgu gösterir; `scripts/guncelle.sh` `APP_ENV=production` ile
      `APP_DEBUG=true` görürse büyük UYARI basar), `APP_ENV=production`, HTTPS çalışıyor
- [ ] Cron çalışıyor (`php artisan schedule:list`)
- [ ] Supervisor: Simphony dinleyicisi ve kuyruk `RUNNING`; Simphony'den oda sorgusu deneniyor
- [ ] İlk tam yedek (`scripts/yedek.sh`) alındı, ikinci yere kopyalandı, §15.11'deki geri yükleme denemesi yapıldı
- [ ] `php artisan pms:health` HATA vermiyor ve izleme cron'u kuruldu (§15.12)
- [ ] Kullanıcılar açıldı (`pms:import-users`), herkes ilk girişte şifresini değiştirdi
- [ ] Önbellek ortak: `CACHE_STORE=redis` ya da `database` (`array` olursa giriş sınırı, hesap kilidi ve API sınırı çalışmaz;
      Geçiş Merkezi → Ön koşullar "Ortak önbellek" ✓)
- [ ] SMTP denendi (onay mektubu)
- [ ] Rezervasyon seçenekleri, web kodları, overbooking sınırları otelle girildi
- [ ] Ekran ve klavye kabul testi (docs/13) otel bilgisayarlarında çalıştırıldı

## 15.9 CentOS Web Panel (CWP) üzerinde, `pms` hesabının altına kurulum

Canlıya ilk kurulum için sıralı, denenmiş adımlar: §15.14 (Sıfırdan kurulum). Bu bölüm CWP'ye özgü ayrıntıları ve güncellemeyi anlatır.

Otel sunucusunda CWP var ve `pms` adlı hesap açıldı. Kurulum bu hesabın evine (`/home/pms`) yapılır; root yalnız iki üç iş için gerekir
(aşağıda **root** diye işaretli). Redis ve Supervisor kullanılmaz: oturum, önbellek ve kuyruk veritabanında; sürekli çalışan işlemler cron + `flock` ile.

**Panelde (CWP yönetici):**
1. User Accounts → `pms` → **Shell access: bash** (jailed değil; git ve composer için).
2. PHP **8.3** (PHP-FPM Selector ya da PHP Switcher) ve eklentileri: `bcmath intl mbstring gd zip pdo_mysql opcache fileinfo`. Hesabın PHP sürümü 8.3 seçilir.
3. **root**: `git` ve `mysqldump` kurulu olmalı (`dnf install -y git`).

**Panelde (pms kullanıcısı) → MySQL Manager:** veritabanı `rspms` ve kullanıcı `rspms` oluşturulur. CWP önek ekler: ad **`pms_rspms`**, kullanıcı **`pms_rspms`**.

**SSH ile `pms` olarak:**

```bash
php -v
```
8.3 değilse CLI için tam yol kullanılır (ör. `/opt/alt/php-fpm83/usr/bin/php`); aşağıda `php` yazan yerlere o yol konur.

```bash
cd ~ && curl -sS https://getcomposer.org/installer | php && mkdir -p ~/bin && mv composer.phar ~/bin/composer
```
```bash
curl -o- https://raw.githubusercontent.com/nvm-sh/nvm/v0.40.1/install.sh | bash && source ~/.bashrc && nvm install 20
```
```bash
ssh-keygen -t ed25519 -C "rs-pms sunucu" -f ~/.ssh/id_ed25519 -N "" && cat ~/.ssh/id_ed25519.pub
```
Çıkan satır GitHub → rs-pms → Settings → Deploy keys'e eklenir (yazma izni verilmez).

```bash
git clone git@github.com:MEHMET-UZUNCA/rs-pms.git ~/rs-pms && cd ~/rs-pms && ~/bin/composer install --no-dev --optimize-autoloader
```
```bash
cp .env.example .env && chmod 600 .env && php artisan key:generate && nano .env
```
`.env`'de: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=...`, `DB_DATABASE=pms_rspms`, `DB_USERNAME=pms_rspms`, `DB_PASSWORD=...`,
`SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`, `LOG_CHANNEL=daily`, `BACKUP_PATH=/home/pms/yedek`.

```bash
php artisan migrate --force && php artisan db:seed --class=RocksHotelReferenceSeeder --force && npm ci && npm run build
```
```bash
php artisan pms:create-user MU "M.U" kullanici@ornek.com --role=admin && php artisan optimize
```

**Site kökü:** Laravel'in açılan klasörü `public`'tir. `public_html` boşsa yerine bağlantı konur (`rmdir` yalnız boş klasörü siler;
doluysa durur, önce içine bakılır):
```bash
rmdir ~/public_html && ln -s ~/rs-pms/public ~/public_html
```
Panelden alan adı / SSL (AutoSSL ya da otelin sertifikası) ayarlanır; `public/.htaccess` Apache yönlendirmesini yapar.

**Ekran derlemesi:** CWP hesaplarında iş parçacığı sınırı olduğu için `npm run build` "The global thread pool has not been initialized … Resource temporarily
unavailable" hatasıyla ya da çıkış kodu 134 ile düşebilir. Elle: `RAYON_NUM_THREADS=1 TOKIO_WORKER_THREADS=1 ROLLDOWN_WORKER_THREADS=1
ROLLDOWN_MAX_BLOCKING_THREADS=1 UV_THREADPOOL_SIZE=1 NODE_OPTIONS=--v8-pool-size=1 npm run build`. `scripts/guncelle.sh` bunu kendisi yapar:
önce sürekli işçileri durdurur, tek iş parçacığıyla derler, olmazsa 20 sn arayla üç kez dener.

**Zamanlanmış ve sürekli işler (`crontab -e`, pms kullanıcısı):** satırların güncel hali ve her servisin çalışıp çalışmadığı uygulamada
Ayarlar → **Cron / Arka plan servisleri** sayfasındadır (kopyala düğmeli).
```
* * * * * cd /home/pms/rs-pms && php artisan schedule:run >> /dev/null 2>&1
* * * * * cd /home/pms/rs-pms && flock -n /home/pms/.simphony.lock php artisan pms:simphony-listen >> storage/logs/simphony.log 2>&1
* * * * * cd /home/pms/rs-pms && flock -n /home/pms/.pbx.lock php artisan pms:interface-listen --kind=pbx >> storage/logs/pbx.log 2>&1
* * * * * cd /home/pms/rs-pms && flock -n /home/pms/.tv.lock php artisan pms:interface-listen --kind=tv >> storage/logs/tv.log 2>&1
* * * * * cd /home/pms/rs-pms && flock -n /home/pms/.queue.lock php artisan queue:work database --sleep=3 --tries=3 --max-time=3600 >> storage/logs/queue.log 2>&1
```
`flock -n`: dinleyici çalışıyorsa bir şey yapmaz; düşmüşse en geç bir dakikada yeniden başlatır (Supervisor yerine). Santral (`--kind=pbx`) ve
Playroom IPTV (`--kind=tv`) ayrı servislerdir, ayrı kilit dosyası ve logla çalışır; arayüz Ayarlar → Arayüzler'den kapalıysa sessizce çıkar (docs/16-arayuzler.md).

`schedule:run`'ın işleri aynı işin üst üste binmesini kilitle önler (denetim 14). Fidelio aktarımının ekrandan istenen işleri de bu
zamanlayıcıyla çalışır; cron yoksa ekran "Zamanlayıcı çalışmadı" uyarısı gösterir. Ayrı süreçlerin PHP'si gerekirse `.env`'de
`PMS_PHP_BINARY=/usr/bin/php8.3` ile verilir (docs/06 §6.6).

- Kilit, işin en uzun çalışmasından biraz uzun sürer: dakikalık zamanlanmış görevler 15 dk, IFC8 okuma 5 dk, döviz kuru 30 dk, yedek 60–120 dk (`routes/console.php`).
- Laravel'in varsayılanı 24 saattir; sunucu yeniden başlarsa ya da süreç öldürülürse iş bir gün dururdu. Artık kilit en geç bu sürede kendiliğinden düşer.

**root — güvenlik duvarı (CSF):** Simphony dinleyicisinin portu yalnız Simphony sunucusuna açılır; `/etc/csf/csf.allow`'a
`tcp|in|d=5010|s=192.168.200.9` (Simphony sunucusu CAPS-ROCKS; 192.168.200.11 IFC8'dir) eklenip `csf -r`.

**Güncelleme (tek komut):** `scripts/guncelle.sh` — yedek, bakım modu, pull, paketler, migration, seeder, derleme, Fidelio köprüsü (kuruluysa ve kaynak değiştiyse yeniden derlenir; derlenemezse yalnız uyarı, docs/06 §6.6), önbellek, arka plan işleri.
```bash
su -s /bin/bash - pms
```
```bash
cd /home/pms/rs-pms && bash scripts/guncelle.sh
```
Elle yapmak isterseniz:
```bash
cd ~/rs-pms && php artisan pms:backup && php artisan down && git pull && ~/bin/composer install --no-dev --optimize-autoloader
```
```bash
php artisan migrate --force && php artisan db:seed --class=RocksHotelReferenceSeeder --force && npm ci && npm run build && php artisan optimize:clear && php artisan optimize && php artisan up
```
```bash
pkill -f "pms:simphony-listen"; pkill -f "pms:interface-listen"; pkill -f "queue:work"
```
(son satır: cron bir dakika içinde yeni kodla yeniden başlatır)

## 15.10 Otel ölçeğinde hacim ölçümü (`pms:seed-volume`)

Gece kapanışı ve rapor süreleri otel ölçeğinde bir veriyle ölçülür. `pms:seed-volume` yalnız geliştirme / deneme içindir:
`APP_ENV=production` iken hiçbir şey yazmadan çıkar. Ayrıca bir kez hacim verisi yazılmış veritabanına ikinci kez yazmaz.
**Ayrı bir veritabanında** çalıştırın, canlı ya da ortak geliştirme veritabanında değil.

```bash
mysql -u root -e "CREATE DATABASE rs_pms_hacim CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```
```bash
DB_DATABASE=rs_pms_hacim php artisan migrate:fresh --seed && DB_DATABASE=rs_pms_hacim php artisan pms:seed-volume
```

Varsayılanlar (seçeneklerle değişir):

- `--rooms=300`: oda sayısı; eksik odalar `V001…` olarak eklenir.
- `--in-house=250`: konaklayan misafir sayısı.
- `--days=365`: geçmiş gün sayısı. Bu günler için folyo kayıtları, gece satırları, kapanmış günler, günlük ve oda tipi istatistikleri ile
  A/R faturaları ve ödemeleri yazılır.
- `--future=1500`: gelecek rezervasyon sayısı.
- `--arrivals=20`: bugün gelecek misafir sayısı.

Komut iş gününü dün yapar. Böylece ilk gece kapanışı hemen çalıştırılabilir. Komut sonunda `pms:ledger-backfill` ve müsaitlik yeniden
hesabını da çalıştırır. Yazma süresi yaklaşık 47 sn'dir.

Ölçüm Aralık 2026'da MariaDB 10.11 üzerinde, tek bir geliştirme makinesinde yapıldı. Veri:

- 306 oda, 250 konaklayan misafir
- 33,6 bin rezervasyon, 103 bin gece satırı
- 219 bin folyo kaydı
- 8,3 bin A/R faturası, 7,2 bin A/R ödemesi

| İş | Önce | Sonra |
|---|---|---|
| Gece kapanışı (tamamı) | 11,5 sn, 12.435 sorgu | 6,9 sn, 6.856 sorgu |
| Folyo kilidinin açık kaldığı süre (checks → advance_date) | ~3 sn | ~3 sn |
| Gece kapanışı rapor paketi | 3,5 sn | 1,4 sn |
| — Manager raporu | 1,43 sn | 0,58 sn |
| — Kredi limiti raporu | 0,90 sn, 5.251 sorgu | 0,06 sn, 2 sorgu |
| — Trial Balance | 0,34 sn | 0,11 sn |
| İstatistik geçmişi (`pms:statistics-backfill`, 365 gün) | 30,7 sn | 17,7 sn |

Hedef iki dakikanın altıydı; tam gece kapanışı bu hedefin çok altında kalıyor.

Folyo kilidi yalnız kapanan günün çalışan kapanışı boyunca tutulur: checks adımından advance_date adımına kadar. En uzun adım oda
ücretleridir (~2 sn). İş günü ilerledikten sonra (new_day adımı, rapor paketi) yeni günün kayıtları açıktır.

Yapılan düzeltmeler:

- **Ayarların okunması:** Gece kapanışı boyunca genel ayarlar grup başına bir kez okunur (`GlobalSettings::remember`). Kapanış içinde
  ayar kaydedilirse bellek tazelenir.
- **Kredi limiti:** Kredi limiti raporu ve gece kapanışı denetimi, rezervasyonun limitini folyo sorgusuyla birlikte alır. Eskiden folyo
  başına ayrı bir sorgu atılıyordu.
- **Manager raporu:** Gelir sorgusu artık folyo / rezervasyon birleştirmesi yapmaz. Günübirlik (day use) oda geliri ayrı ve küçük bir
  sorguyla alınır.
- **Boyut istatistikleri:** Satırlar 200'lük paketlerle yazılır.
- **Yeni dizinler** (`2026_12_23_110000_posting_ledger_index`):
  - `pms_postings (property_id, ledger, business_date, amount)`: defter bakiyeleri içindir. Bu sorgu 0,39 sn'den 0,10 sn'ye indi.
  - `pms_reservation_status_logs (business_date, to_status)`: günün iptalleri içindir.
  - MariaDB'de çevrimiçi eklenir (`ALGORITHM=INPLACE, LOCK=NONE`).
  - Geri alma (down) MariaDB'de güvenlidir: dizin bir yabancı anahtarın tek dizini ise önce yerine tek sütunlu bir dizin eklenir.

A/R yaşlandırma raporu hesap başına sorgu atar (0,46 sn, 361 sorgu). Bu ölçekte kabul edilebilir; hesap sayısı binleri bulursa
toplu sorguya çevrilir.

## 15.11 Geri yükleme denemesi (ayda bir)

Amaç, yedekten gerçekten dönülebildiğini kanıtlamaktır. Deneme canlı veritabanına ve canlı dosyalara dokunmaz. Yaklaşık 1–2 dakika
sürer: 220 bin folyo kaydı olan bir veritabanı 30 sn'de yüklenir.

1. Deneme veritabanını bir kez, root ile oluşturun ve PMS kullanıcısına yetki verin:

   ```bash
   sudo mysql -e "CREATE DATABASE rs_pms_deneme CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL ON rs_pms_deneme.* TO 'rs_pms'@'localhost'"
   ```

2. En son gece yedeğini, tercihen **ikinci kopyadan** (`BACKUP_COPY_PATH`) seçip yükleyin:

   ```bash
   cd /var/www/rs-pms && sudo -u www-data bash scripts/geri-yukle.sh --hedef-db rs_pms_deneme \
     --db /mnt/yedek/rs-pms_mysql_2026-12-01_041500.sql.gz --dosyalar /mnt/yedek/rs-pms_files_2026-12-01_041500.tar.gz
   ```

   Betik şunları yapar:

   - Yedekleri sınar (`gzip -t`, `tar -t`).
   - `rs_pms_deneme`'nin içini boşaltıp yedeği yükler.
   - Dosyaları geçici bir klasöre açar (`--dosya-hedef` ile değişir). Canlı `storage` klasörüne açmayı reddeder.
   - Bir doğrulama tablosu basar.

3. Doğrulama tablosunu yedeğin alındığı günle karşılaştırın:
   - **Rezervasyon / folyo kaydı sayısı:** canlıdaki sayıya yakın olmalı. Yedekten sonra girilenler kadar az olabilir.
   - **İş günü:** yedek gecesinin kapanıştan sonraki iş günü olmalı.
   - **Son gece kapanışı:** önceki gecenin kapanışı olmalı ve `completed` görünmeli.
   - **Son folyo kaydı:** yedek saatine yakın olmalı.
   - **Ek dosyası (bulunan / kayıt):** iki sayı eşit olmalı. Eksik dosya varsa betik ilk 10'unu yazar ve 3 koduyla çıkar.
4. İsteğe bağlı: deneme veritabanına bir uygulama bağlayıp bir rezervasyonu ve folyosunu ekranda açın. Uygulamanın bir kopyası
   `DB_DATABASE=rs_pms_deneme` ile çalıştırılır; canlı `.env` değiştirilmez.
5. Temizleyin. Betik son satırda temizleme komutunu yazar: `DROP DATABASE rs_pms_deneme` ve geçici klasörün silinmesi. Denemenin
   tarihini, kullanılan yedeği ve sonucu (sayılar) BT günlüğüne yazın.

Deneme başarısızsa canlı yedekleme bozuktur. Aynı gün düzeltilir; önce `pms:health` çıktısındaki "Yedek" satırlarına bakın.

## 15.12 Sağlık denetimi (`pms:health`)

```bash
cd /var/www/rs-pms && php artisan pms:health
```

Komut bir tablo basar (TAMAM / UYARI / HATA). `--json` ile izleme araçları için JSON verir. HATA varsa çıkış kodu 1'dir; yalnız
UYARI varsa 0'dır. Denetimler `App\Support\Health\SystemHealth`'tedir; `pms:golive-check` (docs/28) aynı satırları basar, üstüne
geçişe özgü denetimleri ekler. Yedek yolları `config/backup.php`'den okunur (§15.6).

| Denetim | HATA ne zaman |
|---|---|
| Bakım modu | Site bakımda (`php artisan down`): herkes 503 görür. Son `storage/logs/guncelleme-*.log` ve komut yazılır: güncelleme yarıda kaldıysa `bash scripts/guncelle.sh`, bilerek kapatıldıysa `php artisan up` (§15.7). |
| Servis: scheduler / queue | Zamanlayıcının son sinyali 3 dk'dan, kuyruk işçisinin sinyali 12 dk'dan eski. Sınırlar Ayarlar → Arka plan servisleri ekranıyla aynıdır. Kuyruk işçisi çalışıyor ama başka bağlantıyı dinliyorsa (`.env` `QUEUE_CONNECTION=redis`, crontab `queue:work database`) "hiç sinyal yok" yerine nedeni ve çözümü: crontab satırını `queue:work redis` yapın, `pkill -u pms -f queue:work`. İşçi hiç yoksa crontab'daki satır sorulur. |
| Simphony aktarıcı | Yalnız aktarıcı kullanılıyorsa. HATA: süreç durmuş (durum dosyası 60 sn'den eski), port açılamamış, IFC8'e bağlanılamıyor, ayar ile kaynak uyuşmuyor. UYARI: Simphony bağlı değil, kopyalanamayan / okunamayan ileti var, kopya birikmiş (1 MB üstü), yeni sürüm kurulu ama eskisi çalışıyor. IFC8'e yoklama bağlantısı açılmaz |
| Servis: simphony / interface-pbx / interface-tv | Arayüz açık ve son sinyal 2 dk'dan eski. Kapalı arayüz denetlenmez. Santral / TV dinleyicisi çalışıyor ama hat açık değilse (`link_status`) **UYARI**: karşı tarafın en son görüldüğü an ve kuyruktaki mesaj sayısı yazılır. İstemci kipindeki dinleyici bağlanmayı beklerken de sinyal verir (denetim 21). |
| Gece kapanışı (tesis) | Kapanış takılı (süreç yok ya da `stale_minutes` boyunca sinyal yok), yarıda kalmış (iş günü ilerledi, `new_day` bitmedi; HATA-128) ya da hata vermiş. Ya da iş günü otel saatiyle sabah `night_audit.health_due_hour`'da hâlâ açık. Paralel dönemde (Geçiş Merkezi, RS PMS'te kapanış kapalı) geride kalan iş günü hata değil bilgidir: "paralel dönem: RS …, Fidelio açık günü …" (docs/28 §28.3). |
| Döviz kurları (tesis) | Otomatik çekim 09:30'dan (İstanbul) sonra bugün, öncesinde dünden beri başarılı olmamış. Çekim başarılı ama daha önce kuru olan bir dövizin iş günü kuru yoksa **UYARI**. Kaynak *Elle* ise yalnız iş gününün eksik kurları **UYARI** olur. |
| Disk | `storage`, `BACKUP_PATH` ya da `BACKUP_COPY_PATH`'te boş alan `--min-free-gb` (varsayılan 5 GB) altında; iki katının altı UYARI. Klasör yoksa da HATA. |
| Yedek | Son veritabanı yedeği 26 saatten eski; ikinci kopya klasörü yok ya da içindeki son kopya 26 saatten eski. Dosya yedeği 50 saatten eskiyse UYARI. |
| Tarama klasörü (tesis) | Ayarı açıkken klasör yok ya da okunamıyor. Ya da klasör bir ağ paylaşımı (cifs / nfs) olarak bağlı değil: paylaşım düşünce `/mnt/scan-inbox` sunucu diskinde boş bir klasör olarak kalır. Ya da son tarama hata verdi (docs/23). |

Gece kapanışı saati otel ayarıdır: Ayarlar → Genel ayarlar → Night Audit → `health_due_hour`. Varsayılan (Suite8): 6, yani gece
kapanışı sabah 06:00'ya kadar bitmiş olmalı. Gece müdürü kapanışı daha geç yapıyorsa otel bu saati yükseltir.

İzleme: 15 dakikada bir çalıştırılır; HATA olursa e-posta gönderilir (sunucuda `mail` kurulu olmalı):

```bash
echo '*/15 * * * * www-data cd /var/www/rs-pms && php artisan pms:health > /tmp/rs-pms-health.txt 2>&1 || mail -s "RS PMS sağlık HATA" it@otel.local < /tmp/rs-pms-health.txt' | sudo tee /etc/cron.d/rs-pms-health
```

Zabbix / Nagios kullanılıyorsa aynı komut `--json` ile çağrılır ve çıkış kodu izlenir.


## 15.13 Tarayıcı duman testi (`npm run e2e`)

Her sürüm adayından önce ve büyük birleştirmeden sonra çalıştırılır. Uygulamayı gerçek bir tarayıcıda (Playwright, sunucuda önceden kurulu
chromium; kurulum adımı yok) baştan sona dolaşır. Süre yaklaşık 30 saniye, sınır 5 dakika. CSP canlıda uygulanmadan (`CSP_ENFORCE=true`, docs/27) önceki kapıdır: test sunucusu
varsayılan olarak CSP uygulanırken çalışır (`E2E_CSP_ENFORCE`, varsayılan 1); her ihlal adımı kırar.

```bash
npm run e2e                      # bütün akışlar
E2E_ONLY=night npm run e2e       # yalnız adında "night" geçen akış (giriş her zaman çalışır)
E2E_HEADED=1 npm run e2e         # pencere açık (masaüstünde)
E2E_CSP_ENFORCE=0 npm run e2e    # CSP yalnız rapor kipinde (canlının bugünkü hâli)
```

- **Veri:** her çalıştırmada geçici klasörde yeni bir SQLite veritabanı açılır, `migrate:fresh` ve `Database\Seeders\E2eSeeder` ile
  doldurulur (Rocks Hotel tanımları, örnek rezervasyonlar, iş günü dün; BAR fiyatı, günübirlik misafir, harcama hakkı paketi, Turndown
  açık, Logo eşlemeleri). E2eSeeder canlı ortamda (`APP_ENV=production`) çalışmaz.
- **Gerçek kimlik bilgisi yok:** test kullanıcısı `E2E`, şifresi `E2E_PASSWORD`'den, yoksa her çalıştırmada rastgele. Canlı `.env`,
  canlı veritabanı ve config önbelleği kullanılmaz (APP_CONFIG_CACHE geçici klasöre yönlenir). Uygulama PHP'nin yerleşik sunucusuyla
  `127.0.0.1:8765`'te başlar (`E2E_PORT`); port doluysa test başlamaz. Ekran dosyaları eskiyse önce `npm run build` çalışır.
- **Akışlar** (`tests/e2e/flows/`, sırayla): giriş (yanlış şifre reddi); fiyat sorgusu → rezervasyon kartı → kaydet; check-in; kayıt ve
  ödeme; folyo yazdırma; çıkış; günübirlik çıkış (oda ücreti çıkışta yazılır); harcama hakkı alacaklı çıkış; Room Rack süzgeçleri (oda
  tipi, HK durumu, yalnız boş, dönem değişince süzgeç korunur); kat hizmeti durumu Dirty → Clean; Turndown listesi; kasa kapatma; gece
  kapanışı (amir onaylarıyla; SORU-31 uzatması dahil); kapanış rapor paketinin bütün raporları; Logo partisi indirme; kartta refakatçi
  (çocuk, yaş); yeni profil; A/R hesabı ve ekstresi; kullanıcı listesi; genel
  ayarların bütün sekmeleri ve gece kapanışı sekmesinin değiştirilmeden kaydı.
- **Her sayfada denetlenen:** belge yanıtı 200 (ya da yönlendirme), hiçbir istek 5xx değil, tarayıcı konsolunda hata ve sayfa
  (JavaScript) hatası yok, ekranda hata iletisi yok. CSP: herhangi bir konsol iletisinde "Content Security Policy" geçerse (uygulama
  kipinde engellenen, rapor kipinde yalnız bildirilen ihlal) ya da `/csp-report`'a istek giderse adım kırılır.
- **Sonuç:** her adım `OK` / `HATA` satırı; sonunda adım ve sayfa sayısı. Hata olursa çıkış kodu 1, ekran görüntüsü
  `storage/logs/e2e/` altına, sunucunun son satırları ekrana yazılır. `E2E_KEEP=1` geçici klasörü (veritabanı) silmez, `E2E_VERBOSE=1`
  Playwright ayrıntısını yazar.
- **Yeni akış:** `tests/e2e/flows/NN-ad.mjs` dosyası `export default { async 'adım adı'(t) { … } }` verir (adımlar yazıldığı sırayla
  çalışır); `t.goto`, `t.clickNav`, `t.submit`, `t.see`, `t.ok`, `t.assert` yardımcıları `tests/e2e/lib/smoke.mjs`'tedir.

## 15.14 Sıfırdan kurulum (canlı, CWP)

Canlı sunucuda henüz veri yok; RS PMS git ile sıfırdan kurulur, Fidelio aktarımı ancak bundan sonra başlar. Bu yüzden saat dilimi
çevirmesi (`pms:timezone-shift`, docs/28 §28.1a) **gerekmez**: yeni kurulum baştan otel saatiyle yazar. Göçün yazdığı kesim kaydı
(`timezone_shift.cutover`) zararsızdır; `pms:timezone-shift --dry-run` "0 satır" der, hiçbir yerde uyarı üretmez.

İki yol var:

- **(b) Yeni klasöre tam kurulum** (aşağıdaki adımlar): sunucuda RS PMS hiç yoksa.
- **(a) Yalnız veritabanını sıfırlama** (`scripts/sifirla.sh`, en altta): klasör, `.env` ve dosyalar dururken veritabanı baştan kurulur.

Adımlar 22.12.2026'da ayrı bir klasörde ve ayrı bir MariaDB veritabanında baştan sona denendi. Veritabanı kullanıcısının yetkisi canlıdaki
gibi yalnız kendi veritabanıydı; `APP_ENV=production`, root olmayan hesap kullanıldı. Sonuçlar bölümün sonunda.

### Root (bir kez)

**Panelde (CWP yönetici):**

1. User Accounts → `pms` → **Shell access: bash** (jailed değil).
2. PHP **8.3** ve eklentileri: `bcmath intl mbstring gd zip pdo_mysql opcache fileinfo`. Hesabın PHP sürümü 8.3 seçilir.

**SSH ile root:**

```bash
dnf install -y git && mysqldump --version
```
```bash
mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb -u root mysql
```
```bash
mariadb -u root -e "SELECT CONVERT_TZ('2026-07-01 09:00','UTC','Europe/Nicosia')"
```
Son komut `2026-07-01 12:00:00` vermelidir. Saat dilimi tabloları olmadan veritabanı oturumu sabit farkla çalışır, yaz / kış geçişinde
saatler bir saat kayar; `pms:health` "Saat dilimi" satırında UYARI verir. Sunucunun varsayılan saat dilimi değiştirilmez.

Güvenlik duvarı (CSF): `/etc/csf/csf.allow`'a `tcp|in|d=5010|s=192.168.200.9` (Simphony sunucusu), sonra `csf -r`.

**Panelde (pms kullanıcısı) → MySQL Manager:** veritabanı `rspms` ve kullanıcı `rspms`. CWP önek ekler: **`pms_rspms`** / **`pms_rspms`**.
Kullanıcının yetkisi yalnız bu veritabanıdır; ek yetki (PROCESS, SUPER) gerekmez. Yedek `--no-tablespaces` ile alınır, görünümler ve
tetikleyiciler bu yetkiyle oluşturulur.

### pms kullanıcısı

```bash
su -s /bin/bash - pms
```
```bash
php -v
```
8.3 değilse aşağıda `php` yazan yerlere CLI'nin tam yolu konur (ör. `/opt/alt/php-fpm83/usr/bin/php`).

```bash
cd ~ && curl -sS https://getcomposer.org/installer | php && mkdir -p ~/bin && mv composer.phar ~/bin/composer
```
```bash
curl -o- https://raw.githubusercontent.com/nvm-sh/nvm/v0.40.1/install.sh | bash && source ~/.bashrc && nvm install 20
```
```bash
ssh-keygen -t ed25519 -C "rs-pms sunucu" -f ~/.ssh/id_ed25519 -N "" && cat ~/.ssh/id_ed25519.pub
```
Çıkan satır GitHub → rs-pms → Settings → Deploy keys'e eklenir (yazma izni verilmez).

```bash
git clone git@github.com:MEHMET-UZUNCA/rs-pms.git ~/rs-pms && cd ~/rs-pms
```
```bash
~/bin/composer install --no-dev --optimize-autoloader --no-interaction
```
```bash
cp .env.example .env && chmod 600 .env && php artisan key:generate && nano .env
```

`.env` değerleri (parola yalnız sunucuda; depoya, sohbete, e-postaya yazılmaz). `APP_TIMEZONE=Europe/Nicosia` olduğu gibi kalır:

```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://pms.rocks.local
DB_DATABASE=pms_rspms
DB_USERNAME=pms_rspms
DB_PASSWORD=...
SESSION_DRIVER=database
SESSION_LIFETIME=30
CACHE_STORE=database
QUEUE_CONNECTION=database
LOG_CHANNEL=daily
BACKUP_PATH=/home/pms/yedek
BACKUP_COPY_PATH=/mnt/yedek/rs-pms
MAIL_HOST=...                 # onay mektubu (SMTP); boşsa "E-postayla gönder" kapalı
```

`QUEUE_CONNECTION=database` olmalıdır: crontab'daki işçi `queue:work database`'i dinler. İkisi uyuşmazsa (ör. `.env`'de `redis`, crontab'da
`database`) işler hiç alınmaz: Ayarlar → Arka plan servisleri kırmızı kutuyla, `pms:health` "Servis: queue" satırında HATA ile söyler
(işçi her döngüde dinlediği bağlantıyı kaydeder) ve doğru satırı verir; ekrandaki crontab satırı `QUEUE_CONNECTION`'ın bağlantısını kullanır. `APP_KEY` bir kez üretilir ve değişmez
(değişirse şifrelenmiş alanlar ve oturumlar okunamaz); `.env` yalnız sahibinin okuyabildiği `0600` iznindedir.

```bash
php artisan migrate --force && php artisan db:seed --class=RocksHotelReferenceSeeder --force
```
```bash
RAYON_NUM_THREADS=2 npm ci && RAYON_NUM_THREADS=2 npm run build
```
```bash
php artisan pms:create-user MU "M.U" kullanici@ornek.com --role=admin
```
Şifre sorulur (en az 8 karakter); komut satırına yazılmaz. Diğer kullanıcılar sonra `pms:import-users` ya da Ayarlar → Kullanıcılar'dan.

```bash
php artisan optimize && bash scripts/yedek.sh
```
İlk tam yedek; `BACKUP_PATH` klasörünü kendisi açar (`0750`), dosyalar `0640`.

```bash
rmdir ~/public_html && ln -s ~/rs-pms/public ~/public_html
```
`rmdir` yalnız boş klasörü siler; `public_html` doluysa durur, içine bakılır. Alan adı ve SSL panelden.

```bash
crontab -e
```
§15.9'daki beş satır eklenir (zamanlayıcı, Simphony, santral, TV, kuyruk). Güncel hâli uygulamada Ayarlar → Cron / Arka plan servisleri.

### Kurulumdan sonra denetim

```bash
cd ~/rs-pms && php artisan pms:real-records && php artisan schedule:list
```
"Gerçek kayıt yok." (tanımlar sayılmaz) ve zamanlanmış işlerin listesi.

```bash
php artisan pms:health
```
Cron başladıktan sonra (kuyruğun kalp atışı 5 dakikada bir) "sorun yok" vermelidir: saat dilimi otel saati, zamanlayıcı ve kuyruk TAMAM,
gece kapanışı "iş günü …; hiç kapanış yok", yedek TAMAM.

```bash
php artisan pms:golive-check
```
Kurulumdan hemen sonra beklenen HATA / UYARI'lar otelin gireceği bilgilerdir: `BACKUP_COPY_PATH`, Simphony / santral / TV arayüz
kayıtları, kullanıcılar, Logo firma / dönem, tarama klasörü, CSP (önce yalnız rapor). Geçişten önce bunlar kapanır (§15.8, docs/28).

Tarayıcıda: giriş, ana sayfa ve menüdeki ekranlar açılmalı. Miscellaneous → Night Audit'te ön kontrol boş gelir. Gece kapanışı ancak iş
gününden sonraki gece yarısından sonra çalışır ("may not go beyond today").

### İlk iş günü nasıl belirlenir

- Tanım seeder'ı tesisi ilk kez açarken iş günü (`pms_properties.current_business_date`) **o anki otel tarihidir** (`Europe/Nicosia`).
  Kurulum ya da sıfırlama (a) hangi gün yapıldıysa ilk iş günü odur; seeder sonraki çalışmalarda (güncelleme) iş gününe dokunmaz.
- İş günü yalnız gece kapanışıyla birer gün ilerler. Kapanış iş gününü bugünün ilerisine götürmez (bugünün iş günü ancak gece yarısından
  sonra kapanır); iş günü bugünden gerideyse kapanışlar art arda yapılarak bugüne getirilir. Ekranda iş gününü değiştiren bir alan yoktur.
- İlk gece kapanışı (ilk iş günü kapanınca) `pms_business_dates`'e ilk satırı yazar; o zamana kadar tablo boştur.
- Fidelio'dan geçişte RS PMS'in iş günü, Fidelio'nun açık iş günüyle (son kapanış + 1) aynı olmalıdır. Kurulum geçiş gününden önce
  yapılır ve aktarım günler sürer; iş günü bu sürede kurulum gününde kalır. Geçiş gecesi `php artisan pms:set-business-date YYYY-AA-GG`
  ile bir kez eşitlenir (bakım modunda, yalnız hiç gece kapanışı yapılmamış ve RS PMS'te doğmuş kayıt yokken): docs/28 §28.2 adım 4a,
  §28.3 "İş günü hizalama". Bunun için sıfırlama (a) **yapılmaz**.
- Sıra: Simphony doğrudan bağlantı denemesi ve folyo kaydı / ödeme / kasa vardiyası açan her eğitim **Fidelio aktarımı başlamadan**
  yapılır; bitince sıfırlama (a), sonra aktarım. Aktarım başladıktan sonra canlı veritabanında böyle deneme yapılmaz: RS PMS'te doğmuş
  kayıt `pms:set-business-date`'i kalıcı olarak engeller (docs/28 §28.3).

### (a) Veritabanını sıfırlama: `scripts/sifirla.sh`

Klasör, kod ve `.env` dururken yalnız veritabanını baştan kurar.

```bash
cd ~/rs-pms && bash scripts/sifirla.sh --yonetici MU --ad "M.U" --eposta kullanici@ornek.com
```

**Korunur:**

- `.env`: `APP_KEY` ve veritabanı parolası.
- `storage/app/private`: ekler, taramalar, parola / personel dosyaları.
- Kod ve derlenmiş ekranlar.

**Silinir:** veritabanındaki her şey (tablolar, görünümler, tetikleyiciler), kullanıcılar, ayarlar ve ekrandan değiştirilen tanımlar dahil.
Demo veri yazılmaz.

Betik sırasıyla şunları yapar:

1. **Gerçek kayıt denetimi** (`pms:real-records`): rezervasyon, folyo kaydı, fatura, cari fatura, profil ve gece kapanışı sayıları.
   - Kayıt **varsa** sayılar gösterilir ve betik durur. Devam için `KAYITLARI SIL` yazılmalıdır; `--evet` bunu geçmez.
   - Kayıt yoksa `SIFIRLA` onayı istenir; `--evet` bu onayı atlar.
2. Bakım modu.
3. Servisler durur (Simphony / santral / TV dinleyicileri, kuyruk, dakikalık işler) ve cron kilitleri betik bitene kadar tutulur
   (`scripts/geri-yukle.sh` ile aynı). Supervisor kullanılıyorsa önce `sudo supervisorctl stop rs-pms-simphony rs-pms-queue`.
4. **Yedek:** `pms:backup --files`, servisler durmuşken. Alınamazsa betik durur, veritabanına dokunulmaz, site açılır.
5. Veritabanı boşaltılır (`db:wipe --drop-views`), sonra `migrate` ve `RocksHotelReferenceSeeder` çalışır.
6. İlk yönetici açılır: `pms:create-user … --role=admin`, şifre sorulur.
7. `optimize:clear` ve `optimize`, sonra site açılır. Kilitler bırakılır; cron servisleri bir dakika içinde başlatır.

Boşaltmadan sonraki bir adım hata verirse site **bakım modunda kalır**. Ekranda az önce alınan yedeğin geri yükleme komutu yazar
(`bash scripts/geri-yukle.sh --canli --db … --dosyalar …`). Betik yeniden de çalıştırılabilir.

### Prova sonuçları (22.12.2026, 75da021)

- **(b) Tam kurulum:**
  - Ayrı klasör, root olmayan hesap, yalnız kendi veritabanında yetkili kullanıcı, `APP_ENV=production`.
  - Göçler, tanımlar, ekran derlemesi, ilk yönetici, `optimize` ve ilk yedek (`--files` dahil, PROCESS yetkisi olmadan) çalıştı.
  - `pms:health` sorun yok. Saat dilimi: uygulama ve veritabanı oturumu `Europe/Nicosia`.
  - Roller ve izinler tam: 18 rol, 86 izin; admin ve SUP bütün izinlerde. Kodda kullanılan her izin veritabanında var. IFC
    (Fidelio Interface Group) bilerek izinsiz.
  - Girişten sonra parametresiz bütün GET ekranları (178) 200 ya da yönlendirme verdi. İki 404 tasarım gereği: giriş görseli
    yüklenmemiş, Turndown kapalı. `laravel.log` boş kaldı.
  - Gece kapanışı ön kontrolü boş. Zamanlayıcı (`schedule:run`, 16 iş) ve kuyruk (`queue:work database`) kalp atışı TAMAM.
- **(a) Sıfırlama:**
  - Bir profil (gerçek kayıt) ve ekrandan değiştirilmiş bir oda tipiyle denendi. Betik sayıları gösterip durdu; `KAYITLARI SIL` ile devam etti.
  - Çalışan kuyruk işçisi durduruldu, yedek alındı, 13 görünüm ve 10 tetikleyici yeniden kuruldu, yönetici açıldı.
  - `.env` ve `APP_KEY` aynı kaldı. `storage/app/private`'taki dosya yerinde ve yedekte.
  - Profil silindi, oda tipi tanım değerine döndü; giriş ve ekranlar yine 200. Süre ~40 sn.
- **Düzeltilen:**
  - Kuyruğun kalp atışı sabit `database` bağlantısına konuyordu. Redis'li kurulumda (§15.2 / §15.5) iş hiç alınmıyor, `pms:health`
    kuyruğu hep "durmuş" sayıyordu. Artık uygulamanın kuyruğuna (`QUEUE_CONNECTION`) konur.
  - §15.9'daki `ls -A ~/public_html && rm -rf …` satırı klasör doluyken de siliyordu; `rmdir` ile değiştirildi.
  - `.env` için `chmod 600` ve root'un saat dilimi tabloları adımı eklendi.
