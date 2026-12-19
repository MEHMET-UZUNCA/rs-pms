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
  - Anonimleştirme yetkisi (`profiles.anonymize`) yalnız SUP / IT1'de.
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

**Varsayılan (Suite8): her şey otel yerel saatinde.** Uygulama `APP_TIMEZONE` ile çalışır (varsayılan `Europe/Nicosia`, `config/app.php`):

- Ekranlar, uyandırma saati denetimi, santral / TV'ye giden tarih-saat (`DA` / `TI`), raporlar ve zamanlanmış işler bu saattedir.
- Veritabanı oturumu da aynı bölgeye ayarlanır (`App\Support\DbTimezone`). Bunun için MariaDB'ye **saat dilimi tabloları** yüklenmelidir.
  Yüklü değilse oturum o anki sabit farkı (+02:00 / +03:00) kullanır ve yaz / kış geçişinde saatler bir saat kayabilir.
  `pms:health` bu durumda **UYARI** verir ("Saat dilimi" satırı). Tesisin saat dilimi farklıysa da uyarır; uygulama UTC ise HATA verir.
- İş günü (business date) saatten bağımsızdır, gece kapanışı tesis saat dilimini kullanır.

UAT ya da canlıdan önce, uygulama daha önce UTC ile çalıştıysa, bir kez yapılır:

1. **Yedek:** `php artisan pms:backup`.
2. **Saat dilimi tabloları:** `mariadb-tzinfo-to-sql /usr/share/zoneinfo | mariadb -u root mysql`.
   Sonra `SELECT CONVERT_TZ('2026-07-01 09:00','UTC','Europe/Nicosia');` sorgusu `2026-07-01 12:00:00` vermelidir.
   Sunucunun varsayılanı UTC kalır (`@@global.time_zone`; `default_time_zone` değiştirilmez).
3. **`.env`:** `APP_TIMEZONE=Europe/Nicosia`. Sonra `php artisan config:cache` çalıştırılır ve servisler (kuyruk, dinleyiciler) yeniden başlatılır.
4. **Deneme:** `php artisan pms:timezone-shift --from=UTC --dry-run`. Tablo / sütun / satır sayılarını ve bir yaz-kış örneğini basar, hiçbir şey yazmaz.
5. **Çevirme:** `php artisan pms:timezone-shift --from=UTC`.
   - Sunucunun varsayılanı UTC ise eski kayıtlar zaten doğru andır; MariaDB TIMESTAMP'i içeride UTC saklar ve yeni oturum yerel okur.
     Bu durumda yalnız kullanıcının yerel saat olarak girdiği sütunlar aynı metinle yeniden yazılır:
     uyandırma, santral çağrı saati, transfer, etkinlik / menü / görev saatleri, HK görev son saati.
   - Sunucu başka bir dilimdeyse anlar satır satır çevrilir (yaz / kış doğru).
     Mali kayıt koruması olan tablolar (folyo hareketleri vb.) değiştirilemez; bunlar uyarıyla atlanır ve oluşturma saatleri UTC kalır.
   - Denetim kaydının JSON eski / yeni değerleri çevrilmez.
   - İkinci kez çalışmaz (`pms_settings` `timezone_shift`; gerekirse `--force`).
   - Saat dilimi tabloları yoksa reddeder (`--allow-offset-session` yalnız deneme ortamı için).
6. **Doğrulama:** `pms:health` "Saat dilimi" TAMAM. Bilinen bir kaydın saati (rezervasyon değişiklik geçmişi, uyandırma listesi) otel saatiyle aynı.

## 28.2 Geçiş gecesi — sıra

Geçiş Merkezi → *Geçiş gecesi kontrol listesi* (docs/18 §6) aynı sırayı tutar. Her adım orada işaretlenir; kimin, ne zaman işaretlediği
kaydedilir. Sıra:

| # | Adım | Kim | Not |
|---|---|---|---|
| 1 | **Yedek:** `php artisan pms:backup` (RS PMS) ve Fidelio veritabanının yedeği | IT | Geri dönüşün başlangıç noktası (§28.5) |
| 2 | **Fidelio'da son gece kapanışı** | Gece | Fidelio'nun son iş günü kapanır. Kapanış raporları (trial balance, in-house, A/R) basılıp saklanır |
| 3 | **Dondurma:** Fidelio'ya yeni kayıt girilmez | FOM | Fidelio kullanıcıları yalnız okuma. Bu andan sonra her işlem RS PMS'te. Simphony çekleri bu arada IFC8'de kuyruğa girer ya da kısa süre elle tutulur |
| 4 | **Veri aktarımı** — *yer tutucu* | IT | Son rezervasyon eşitlemesi, açık bakiyeler, A/R. Ayrıntılar §28.3 |
| 5 | **Mutabakat temiz** | FOM + Muhasebe | İçerideki misafirler, odalar, folyo bakiyeleri Fidelio listeleriyle aynı (docs/18 §5). Fark varsa burada düzeltilir; geçilmez |
| 6 | **Arayüzler RS PMS'e** | IT | §28.4 |
| 7 | **Kip: Geçiş tamamlandı** | IT | Geçiş Merkezi. Eşitleme durur, santral / TV / e-posta canlı (docs/18 §2) |
| 8 | **`pms:golive-check`** yeniden | IT | HATA yok |
| 9 | **RS PMS'te ilk gece kapanışı** | Gece | Ertesi gece, normal saatte. Raporları Fidelio'nun son kapanışıyla karşılaştırılır (oda geliri, doluluk) |

## 28.3 Veri aktarımı (yer tutucu)

Fidelio'dan günlük veri aktarımı **ayrı ve daha sonraki bir aşamadır**. Bu aşamayı kullanıcı yönetir: kapsamı, zamanlaması ve hangi
verinin hangi gün aktarılacağı o aşamada belirlenip buraya yazılacak.

Bugün bilinen araçlar:

- **Tanımlar ve geçmiş:** `pms:import-fidelio` ve Ayarlar → Fidelio aktarımı (docs/06 §6.4–6.6).
- **Profil ve rezervasyon:** Geçiş Merkezi veri aktarımı ve canlı eşitleme (docs/18 §1–3).
- **Geçiş gecesi:** kontrol listesindeki "Son rezervasyon eşitlemesi" ve "Açık bakiyelerin aktarımı" adımları (docs/18 §6).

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
