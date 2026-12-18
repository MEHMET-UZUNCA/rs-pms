# 27. Güvenlik incelemesi (canlıya geçiş öncesi)

Bu bölüm canlıya geçmeden önce yapılan uygulama güvenliği incelemesidir: izin matrisi, nesne erişimi (IDOR), girdiler (toplu atama, ham
SQL, dosya yükleme, XSS), oturum ve kimlik doğrulama, gizli bilgiler, HTTP başlıkları. Bulunan her sorun ayrı committe, testiyle
düzeltildi. Sunucu tarafı başlık önerileri docs/15 §15.3'te.

## 27.1 Bulgular

Önem: **Yüksek** (yetkisiz veri / işlem), **Orta** (koşula bağlı sızıntı ya da sertleştirme eksiği), **Düşük** (savunma derinliği).

| # | Önem | Bulgu | Düzeltme |
|---|---|---|---|
| G-1 | Düşük | Kuyruğa alma / çıkarma (Queue Rooms) yalnız `reservations.view` istiyordu; görüntüleme yetkilisi rezervasyonu kuyruğa alabiliyordu | `reservations.checkin` gerekir; düğmeler yetkisize görünmez |
| G-2 | Düşük | Girişte bilinmeyen, pasif ya da kilitli kullanıcıda şifre özeti denetlenmiyordu; cevap süresinden kullanıcı adının varlığı / durumu anlaşılabiliyordu | Şifre her durumda bcrypt ile denetlenir (bilinmeyende sahte özet) |
| G-3 | Orta | Tarama kutusunda okunan MRZ (belge no, ad, doğum tarihi) `pms_scan_inbox.mrz` sütununda düz JSON duruyordu; KVKK anonimleştirmesi taramalardaki MRZ ve tanı metnini silmiyordu | MRZ APP_KEY ile şifreli (göç eski kayıtları şifreler, sütun metin); anonimleştirme bağlı taramaların MRZ, tanı metni ve önerilerini siler |
| G-4 | Orta | Kimlik / pasaport numarası arama özeti düz SHA-256 idi; veritabanı sızarsa 11 haneli kimlik numaraları denenerek bulunabilirdi | Özet APP_KEY’e bağlı HMAC-SHA-256; göç var olan özetleri yeniden hesaplar; APP_KEY değişirse `pms:rehash-documents` |
| G-5 | Orta | Web API anahtarlarının bitiş süresi yoktu; sızan anahtar kapatılana kadar sonsuza dek geçerliydi | `pms_api_clients.expires_at`; yeni anahtar varsayılan 365 gün (`--days`, 0 = süresiz), süresi dolan 401; `--list` bitişi gösterir. Kapsam (web / rooms) zaten vardı |
| G-6 | Orta | Oturum çerezinin `Secure` bayrağı yalnız `SESSION_SECURE_COOKIE` girilirse açılıyordu; "Beni hatırla" çerezi Laravel varsayılanı ~400 gün geçerliydi (ortak ön büro bilgisayarı) | `APP_URL` https ise çerez varsayılan Secure; "Beni hatırla" 12 saat (`AUTH_REMEMBER_MINUTES`). HttpOnly ve SameSite=Lax zaten açık |
| G-7 | Düşük | CSP, HSTS ve Permissions-Policy yoktu (X-Frame-Options, nosniff, Referrer-Policy vardı) | HTML sayfalarında CSP (yalnız bu sunucu; satır içi betik nedeniyle `unsafe-inline`, eval yok, object yok, form yalnız bu siteye) — varsayılan **Report-Only**, ihlaller `/csp-report` ile loga; `security.csp_enforce` (`CSP_ENFORCE=true`) ile uygulanır, HTTPS’te HSTS (http’de gönderilmez), her cevapta Permissions-Policy; nginx önerisi docs/15 §15.3 |
| G-8 | Düşük | Özel disk (`storage/app/private`: ekler, kimlik taramaları) için Laravel’in imzalı `/storage/{path}` indirme ve yükleme rotası açıktı (kullanılmıyordu; yalnız APP_KEY ile imzalanan adresle erişilir) | Rota kapalı (`serve => false`); dosyalar yalnız yetki ve tesis denetleyen ekranlardan |
| G-9 | **Yüksek** | Kullanıcı yönetimi izni olan kişi (ör. IT1) kendisinden yetkili kullanıcının (admin / SUP) şifresini sıfırlayıp geçici şifreyle onun adıyla girebiliyor, onu düzenleyip pasif yapabiliyor ya da kilidini açabiliyordu (yalnız rol *atama* sınırlıydı) | Hedef kullanıcının rol izinleri kişininkilerin alt kümesi değilse düzenleme (403), şifre sıfırlama ve kilit açma reddedilir; listede düğmeler o kullanıcıda kapalı. admin / SUP sınırsız |
