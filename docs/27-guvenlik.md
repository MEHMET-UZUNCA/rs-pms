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
| G-3 | Orta | Tarama kutusunda okunan MRZ (belge no, ad, doğum tarihi) `pms_scan_inbox.mrz` sütununda düz JSON duruyordu; KVKK anonimleştirmesi taramalardaki MRZ ve tanı metnini silmiyordu | Anonimleştirme bağlı taramaların MRZ, tanı metni ve önerilerini siler. MRZ şifrelemesi otel kararıyla kaldırıldı (§27.9) |
| G-4 | Orta | Kimlik / pasaport numarası arama özeti düz SHA-256 idi; veritabanı sızarsa 11 haneli kimlik numaraları denenerek bulunabilirdi | Özet APP_KEY’e bağlı HMAC-SHA-256; göç var olan özetleri yeniden hesaplar; APP_KEY değişirse `pms:rehash-documents` |
| G-5 | Orta | Web API anahtarlarının bitiş süresi yoktu; sızan anahtar kapatılana kadar sonsuza dek geçerliydi | `pms_api_clients.expires_at`; yeni anahtar varsayılan 365 gün (`--days`, 0 = süresiz), süresi dolan 401; `--list` bitişi gösterir. Kapsam (web / rooms) zaten vardı |
| G-6 | Orta | Oturum çerezinin `Secure` bayrağı yalnız `SESSION_SECURE_COOKIE` girilirse açılıyordu; "Beni hatırla" çerezi Laravel varsayılanı ~400 gün geçerliydi (ortak ön büro bilgisayarı) | `APP_URL` https ise çerez varsayılan Secure; "Beni hatırla" 12 saat (`AUTH_REMEMBER_MINUTES`). HttpOnly ve SameSite=Lax zaten açık |
| G-7 | Düşük | CSP, HSTS ve Permissions-Policy yoktu (X-Frame-Options, nosniff, Referrer-Policy vardı) | HTML sayfalarında CSP (yalnız bu sunucu; satır içi betik nedeniyle `unsafe-inline`, eval yok, object yok, form yalnız bu siteye) — varsayılan **Report-Only**, ihlaller `/csp-report` ile loga; `security.csp_enforce` (`CSP_ENFORCE=true`) ile uygulanır, HTTPS’te HSTS (http’de gönderilmez), her cevapta Permissions-Policy; nginx önerisi docs/15 §15.3 |
| G-8 | Düşük | Özel disk (`storage/app/private`: ekler, kimlik taramaları) için Laravel’in imzalı `/storage/{path}` indirme ve yükleme rotası açıktı (kullanılmıyordu; yalnız APP_KEY ile imzalanan adresle erişilir) | Rota kapalı (`serve => false`); dosyalar yalnız yetki ve tesis denetleyen ekranlardan |
| G-9 | **Yüksek** | Kullanıcı yönetimi izni olan kişi (ör. IT1) kendisinden yetkili kullanıcının (admin / SUP) şifresini sıfırlayıp geçici şifreyle onun adıyla girebiliyor, onu düzenleyip pasif yapabiliyor ya da kilidini açabiliyordu (yalnız rol *atama* sınırlıydı) | Hedef kullanıcının rol izinleri kişininkilerin alt kümesi değilse düzenleme (403), şifre sıfırlama ve kilit açma reddedilir; listede düğmeler o kullanıcıda kapalı. admin / SUP sınırsız |

**Otel kararı — misafir verisi silinmez:** anonimleştirme ekrandan, komuttan ve zamanlayıcıdan kaldırıldı; aşağıdaki notlar o özelliğin
eski hâlini anlatır.

**Otel kararı — kimlik taraması ekleri:** KVKK anonimleştirmesi profilin kimlik / pasaport numarasını, tarama kutusundaki MRZ ve
OCR metnini siler (G-3), ama profile eklenmiş kimlik **taraması dosyalarını** (ekler) silmez. Otel kararı: taramalar silinmez
("kvkk yok bizde silinmeyecek veriler"); otel bir taramanın kaldırılmasını isterse personel eki elle, mevcut ek silme yetkisiyle siler.
Kod değişikliği yok.

## 27.2 Rota → izin matrisi

Her rota ya `permission:` ara katmanıyla, ya web API anahtarı ve kapsamıyla, ya da denetçide (nedeni yazılı izin listesi
`App\Console\Commands\RoutePermissions::ALLOWLIST`) yetki denetler. Tablo `php artisan pms:route-permissions --markdown` ile üretilir;
`php artisan pms:route-permissions` denetimsiz rota varsa hata verir. `RoutePermissionMatrixTest`:

- denetimi olmayan rota yok (yeni rota izinsiz eklenirse test kırılır);
- izin listesindeki her ad gerçekten var;
- giriş ekranı, dil, giriş arka planı, logo ve CSP bildirimi dışında her web rotasında `auth` ve `property` (oturumdaki tesis
  kullanıcınınki mi) var;
- veri değiştiren (GET olmayan) ve yalnız `*.view` izniyle korunan rota yalnız `availability.rebuild` (kullanılabilirlik tablosunu
  yeniden hesaplar, veri değiştirmez) ve `reservations.preferences` (kendi rezervasyon ekranı tercihleri).

Düğmeler: ekranlar işlem düğmesini `@can('permission', ...)` ile gizler; G-1'de kuyruğa alma düğmesi eksikti, düzeltildi. Gizlenmeyen
düğme olsa da sunucu 403 verir (yetki ara katmanda).

Eski Türkçe adreslerin 301 yönlendirmeleri (`LegacyRedirectController`) ve sağlık denetimi `/up` tabloda yok. `/up` (H2-12) kendi denetçisidir (`HealthController`): web ara katman grubu dışında, oturumsuz, düz metin; dış kaynak yüklemez (Laravel'in hazır sayfası CDN'den Tailwind istiyordu, CSP engelliyordu). Veritabanı yanıt verir ve `DiagnosingHealth` dinleyicileri hata atmazsa 200 "OK", yoksa 503 "FAIL"; bakım modunda 503.

| Yöntem | Adres | Ad | Yetki |
|---|---|---|---|
| GET | `/` | home | — Ana ekran: kutular izne göre (denetçide) |
| GET | `/accounts-receivable` | ar.index | cashiering.ar |
| POST | `/accounts-receivable` | ar.store | cashiering.ar |
| GET | `/accounts-receivable/new` | ar.create | cashiering.ar |
| GET | `/accounts-receivable/{id}` | ar.show | cashiering.ar |
| PUT | `/accounts-receivable/{id}` | ar.update | cashiering.ar |
| POST | `/accounts-receivable/{id}/allocations/{allocation}/cancel` | ar.allocation.cancel | cashiering.ar |
| POST | `/accounts-receivable/{id}/charges` | ar.charge | cashiering.ar |
| POST | `/accounts-receivable/{id}/credits/{credit}/apply` | ar.credit.apply | cashiering.ar |
| GET | `/accounts-receivable/{id}/edit` | ar.edit | cashiering.ar |
| POST | `/accounts-receivable/{id}/invoices/transfer` | ar.invoices.transfer | cashiering.ar |
| POST | `/accounts-receivable/{id}/invoices/write-off` | ar.invoices.write_off | cashiering.ar + cashiering.ar_write_off |
| POST | `/accounts-receivable/{id}/payments` | ar.payment | cashiering.ar |
| POST | `/accounts-receivable/{id}/payments/{payment}/allocate` | ar.payment.allocate | cashiering.ar |
| POST | `/accounts-receivable/{id}/payments/{payment}/cancel` | ar.payment.reverse | cashiering.ar |
| GET | `/accounts-receivable/{id}/reminder` | ar.reminder | cashiering.ar |
| GET | `/accounts-receivable/{id}/statement` | ar.statement | cashiering.ar |
| POST | `/accounts-receivable/{id}/statement/send` | ar.statement.mail | cashiering.ar |
| POST | `/accounts-receivable/{id}/withholdings/{withholding}/certificate` | ar.withholding.certificate | cashiering.ar |
| GET | `/amenities` | amenities.index | reservations.amenity_deliver |
| POST | `/amenities/{id}` | amenities.update | reservations.amenity_deliver |
| GET | `/api/v1/availability` |  | API anahtarı, kapsam web |
| GET | `/api/v1/rate-codes` |  | API anahtarı, kapsam web |
| POST | `/api/v1/reservations` |  | API anahtarı, kapsam web |
| GET | `/api/v1/reservations/{confirmation}` |  | API anahtarı, kapsam web |
| POST | `/api/v1/reservations/{confirmation}/cancel` |  | API anahtarı, kapsam web |
| GET | `/api/v1/room-types` |  | API anahtarı, kapsam web |
| GET | `/api/v1/rooms/service-flags` |  | API anahtarı, kapsam rooms |
| POST | `/api/v1/rooms/{room}/service-flags` |  | API anahtarı, kapsam rooms |
| DELETE | `/attachments/{attachment}` | attachments.destroy | attachments.manage |
| GET | `/attachments/{attachment}/download` | attachments.download | attachments.view |
| GET | `/attachments/{attachment}/preview` | attachments.preview | attachments.view |
| GET | `/availability` | availability.index | reservations.view |
| POST | `/availability/rebuild` | availability.rebuild | reservations.view |
| GET | `/blocks` | blocks.index | reservations.view |
| POST | `/blocks` | blocks.store | reservations.view + reservations.edit |
| GET | `/blocks/new` | blocks.create | reservations.view + reservations.edit |
| GET | `/blocks/{block}` | blocks.show | reservations.view |
| PUT | `/blocks/{block}` | blocks.update | reservations.view + reservations.edit |
| POST | `/blocks/{block}/bulk` | blocks.bulk | reservations.view + reservations.edit |
| GET | `/blocks/{block}/edit` | blocks.edit | reservations.view + reservations.edit |
| PUT | `/blocks/{block}/inventory` | blocks.inventory | reservations.view + reservations.edit |
| POST | `/blocks/{block}/reservations` | blocks.pick-up | reservations.view + reservations.edit |
| GET | `/cashier` | cashier.index | cashiering.post |
| POST | `/cashier/close` | cashier.close | cashiering.post |
| GET | `/cashier/credit-limits` | cashiering.credit-limits | cashiering.billing |
| GET | `/cashier/deposits/{movement}/receipt` | cashier.deposit.receipt | cashiering.post + reservations.security_deposit |
| POST | `/cashier/exchange` | cashier.exchange | cashiering.post + cashiering.exchange |
| GET | `/cashier/exchange/{exchange}/receipt` | cashier.exchange.receipt | cashiering.post + cashiering.exchange |
| GET | `/cashier/passer-by` | cashiering.passer-by | cashiering.billing + cashiering.post |
| POST | `/cashier/passer-by` | cashiering.passer-by.store | cashiering.billing + cashiering.post |
| GET | `/cashier/postings` | cashiering.posting | cashiering.billing + cashiering.post |
| POST | `/cashier/postings` | cashiering.posting.store | cashiering.billing + cashiering.post |
| GET | `/cashier/shifts/{shift}` | cashier.report | cashiering.post |
| POST | `/cashier/transfers` | cashier.transfer | cashiering.post + cashiering.cash_transfer |
| POST | `/cashier/transfers/{transfer}/cancel` | cashier.transfer.cancel | cashiering.post + cashiering.cash_transfer |
| POST | `/cashier/transfers/{transfer}/receive` | cashier.transfer.receive | cashiering.post + cashiering.cash_transfer |
| GET | `/commissions` | commissions.index | cashiering.commission |
| POST | `/commissions/action` | commissions.action | cashiering.commission |
| POST | `/commissions/calculate` | commissions.calculate | cashiering.commission |
| GET | `/commissions/statement/{agent}` | commissions.statement | cashiering.commission |
| POST | `/commissions/{id}/adjust` | commissions.adjust | cashiering.commission |
| POST | `/csp-report` | csp-report | — Tarayıcının CSP ihlal bildirimi (oturumsuz; IP başına sınır, yalnız log) |
| POST | `/financial-accounts` | accounts.store | cashiering.accounts |
| GET | `/financial-accounts/new` | accounts.create | cashiering.accounts |
| PUT | `/financial-accounts/{folio}` | accounts.update | cashiering.accounts |
| GET | `/financial-accounts/{folio}/edit` | accounts.edit | cashiering.accounts |
| GET | `/folios/account/{folio}` | billing.account | cashiering.billing |
| POST | `/folios/account/{folio}/close` | billing.close-account | cashiering.billing + cashiering.post |
| POST | `/folios/payments` | billing.payment | cashiering.billing + cashiering.post |
| POST | `/folios/postings` | billing.post | cashiering.billing + cashiering.post |
| POST | `/folios/postings/{posting}/adjust` | billing.adjust | cashiering.billing + cashiering.adjust |
| POST | `/folios/postings/{posting}/correct` | billing.correct | cashiering.billing + cashiering.reverse |
| GET | `/folios/postings/{posting}/receipt` | billing.receipt | cashiering.billing |
| POST | `/folios/postings/{posting}/split` | billing.split | cashiering.billing + cashiering.post |
| POST | `/folios/postings/{posting}/transfer` | billing.transfer | cashiering.billing + cashiering.post |
| GET | `/folios/reservations/{reservation}` | billing.reservation | cashiering.billing |
| POST | `/folios/reservations/{reservation}/advance-bill` | billing.advance-bill | cashiering.billing + cashiering.post |
| POST | `/folios/reservations/{reservation}/check-out` | billing.check-out | cashiering.billing + reservations.checkout |
| POST | `/folios/reservations/{reservation}/early-late-fee/{type}` | billing.early-late-fee.post | cashiering.billing + cashiering.post |
| POST | `/folios/{folio}/invoice` | billing.invoice | cashiering.billing + cashiering.post |
| GET | `/folios/{folio}/print` | billing.print | cashiering.billing |
| POST | `/folios/{folio}/tax-exemption` | billing.tax-exemption | cashiering.billing + cashiering.tax_exemption_apply |
| GET | `/front-office/scan-inbox` | scan-inbox.index | attachments.manage + attachments.sensitive |
| POST | `/front-office/scan-inbox/{id}/ignore` | scan-inbox.ignore | attachments.manage + attachments.sensitive |
| POST | `/front-office/scan-inbox/{id}/link` | scan-inbox.link | attachments.manage + attachments.sensitive |
| GET | `/front-office/scan-inbox/{id}/preview` | scan-inbox.preview | attachments.manage + attachments.sensitive |
| POST | `/front-office/scan-inbox/{id}/retry` | scan-inbox.retry | attachments.manage + attachments.sensitive |
| GET | `/house-status` | front-office.house-status | — reservations.view ya da housekeeping.view (denetçide) |
| GET | `/housekeeping` | housekeeping.index | housekeeping.view |
| GET | `/housekeeping/inspect/{room}` | housekeeping.inspect | housekeeping.view + housekeeping.status + housekeeping.inspect |
| POST | `/housekeeping/inspect/{room}` | housekeeping.inspect.store | housekeeping.view + housekeeping.status + housekeeping.inspect |
| GET | `/housekeeping/minibar` | housekeeping.minibar | housekeeping.minibar |
| POST | `/housekeeping/minibar` | housekeeping.minibar.store | housekeeping.minibar |
| GET | `/housekeeping/mobile` | housekeeping.mobile | housekeeping.view |
| POST | `/housekeeping/outages` | housekeeping.outage | housekeeping.view + housekeeping.outage |
| POST | `/housekeeping/outages/{outage}/release` | housekeeping.release | housekeeping.view + housekeeping.outage |
| GET | `/housekeeping/print` | housekeeping.print | housekeeping.view |
| POST | `/housekeeping/service-flags` | housekeeping.service-flags | housekeeping.view + housekeeping.service_flags |
| POST | `/housekeeping/status` | housekeeping.status | housekeeping.view + housekeeping.status |
| GET | `/housekeeping/turndown` | housekeeping.turndown | housekeeping.view |
| POST | `/housekeeping/turndown/{reservation}` | housekeeping.turndown.mark | housekeeping.view + housekeeping.status |
| GET | `/invoices/{invoice}` | invoices.show | cashiering.billing |
| POST | `/invoices/{invoice}/credit` | invoices.credit | cashiering.credit_bill |
| POST | `/invoices/{invoice}/printed` | invoices.printed | cashiering.billing |
| POST | `/locale/{locale}` | locale | — Arayüz dili (giriş ekranında da; yalnız oturum ve kendi kaydı) |
| GET | `/logbook` | logbook.index | front_office.logbook |
| POST | `/logbook` | logbook.store | front_office.logbook |
| POST | `/logbook/read` | logbook.read-all | front_office.logbook |
| DELETE | `/logbook/{id}` | logbook.destroy | front_office.logbook |
| POST | `/logbook/{id}/read` | logbook.read | front_office.logbook |
| GET | `/login` | login | — Giriş ekranı (misafir) |
| POST | `/login` |  | — Giriş (misafir; kullanıcı ve IP başına sınır) |
| GET | `/login/background` | login.background | — Giriş ekranı arka planı (herkese açık resim) |
| GET | `/login/logo` | login.logo | — Otelin logosu (herkese açık resim) |
| GET | `/logo` | logo.index | cashiering.logo |
| POST | `/logo/generate` | logo.generate | cashiering.logo |
| GET | `/logo/{id}/download` | logo.download | cashiering.logo |
| POST | `/logo/{id}/regenerate` | logo.regenerate | cashiering.logo |
| POST | `/logo/{id}/send` | logo.send | cashiering.logo |
| POST | `/logout` | logout | — Çıkış (yalnız oturum) |
| GET | `/lost-found` | lost-found.index | front_office.lost_found |
| POST | `/lost-found/match` | lost-found.match | front_office.lost_found |
| GET | `/lost-found/new/{kind}` | lost-found.create | front_office.lost_found |
| POST | `/lost-found/new/{kind}` | lost-found.store | front_office.lost_found |
| DELETE | `/lost-found/{item}` | lost-found.destroy | front_office.lost_found |
| GET | `/lost-found/{item}` | lost-found.show | front_office.lost_found |
| PUT | `/lost-found/{item}` | lost-found.update | front_office.lost_found |
| POST | `/lost-found/{item}/close` | lost-found.resolve | front_office.lost_found |
| GET | `/lost-found/{item}/edit` | lost-found.edit | front_office.lost_found |
| POST | `/lost-found/{item}/notes` | lost-found.note | front_office.lost_found |
| POST | `/lost-found/{item}/unmatch` | lost-found.unmatch | front_office.lost_found |
| GET | `/luggage` | luggage.index | front_office.luggage |
| POST | `/luggage` | luggage.store | front_office.luggage |
| POST | `/luggage/{id}/release` | luggage.release | front_office.luggage |
| GET | `/meal-counts` | meal-plan.forecast | reservations.view |
| GET | `/night-audit` | night-audit.index | night_audit.view |
| POST | `/night-audit` | night-audit.run | night_audit.view + night_audit.run |
| PUT | `/night-audit/answers` | night-audit.answers | night_audit.view + night_audit.override |
| GET | `/out-of-order-rooms` | rooms.out-of-order | housekeeping.view |
| GET | `/overbooking` | overbooking.index | reservations.view |
| POST | `/overbooking` | overbooking.save | reservations.overbooking |
| GET | `/password` | password.edit | — Kendi şifresini değiştirme (yalnız oturum) |
| PUT | `/password` | password.update | — Kendi şifresini değiştirme (yalnız oturum) |
| GET | `/profiles` | profiles.index | profiles.view |
| GET | `/profiles/new` | profiles.choose | profiles.view + profiles.edit |
| GET | `/profiles/new/{type}` | profiles.create | profiles.view + profiles.edit |
| POST | `/profiles/new/{type}` | profiles.store | profiles.view + profiles.edit |
| GET | `/profiles/search` | profiles.lookup | profiles.view + profiles.edit |
| PUT | `/profiles/{profile}` | profiles.update | profiles.view + profiles.edit |
| GET | `/profiles/{profile}/edit` | profiles.edit | profiles.view + profiles.edit |
| POST | `/profiles/{profile}/extras/{kind}` | profiles.extras.store | profiles.view + profiles.edit |
| POST | `/profiles/{profile}/extras/{kind}/{id}/delete` | profiles.extras.destroy | profiles.view + profiles.edit |
| GET | `/profiles/{profile}/fidelio` | profiles.fidelio | profiles.view + profiles.edit |
| GET | `/profiles/{profile}/fidelio/stays/{legacy}` | profiles.fidelio-stay | profiles.view + profiles.edit |
| GET | `/profiles/{profile}/fidelio/stays/{legacy}/folio` | profiles.fidelio-stay-folio | profiles.view + cashiering.billing |
| GET | `/profiles/{profile}/merge` | profiles.merge-form | profiles.view + profiles.edit + profiles.merge |
| POST | `/profiles/{profile}/merge` | profiles.merge | profiles.view + profiles.edit + profiles.merge |
| GET | `/profiles/{profile}/summary` | profiles.summary | profiles.view |
| GET | `/queue-rooms` | queue.index | reservations.view |
| GET | `/quick-reservation` | reservations.quick | reservations.view |
| GET | `/rate-query` | reservations.rate-query | reservations.view |
| GET | `/reconciliation` | migration.reconciliation | migration.reconcile |
| GET | `/reconciliation/daily` | migration.daily | migration.reconcile |
| GET | `/reconciliation/daily/export` | migration.daily.export | migration.reconcile |
| POST | `/reconciliation/daily/read` | migration.daily.read | migration.reconcile + setup.migration |
| GET | `/registration-cards` | registration-cards.batch | reservations.view |
| GET | `/reports` | reports.index | — Raporlar: liste ve rapor, rapor grubunun izniyle (denetçide) |
| POST | `/reports/saved` | reports.saved.store | — Favori rapor kaydetme: raporun grubunun izni, paylaşmak reports.saved_share (denetçide) |
| DELETE | `/reports/saved/{id}` | reports.saved.destroy | — Favori rapor silme: kendi; paylaşılan reports.saved_share ile (denetçide) |
| GET | `/reports/saved/{id}` | reports.saved.run | — Favori raporu açma: kendi ya da paylaşılan, raporun grubunun izniyle (denetçide) |
| GET | `/requests` | requests.index | front_office.requests |
| POST | `/requests` | requests.store | front_office.requests |
| GET | `/requests/{trace}` | requests.show | front_office.requests |
| POST | `/requests/{trace}/notes` | requests.note | front_office.requests |
| POST | `/requests/{trace}/status` | requests.status | front_office.requests |
| GET | `/reservations` | reservations.navigator | reservations.view |
| POST | `/reservations` | reservations.store | reservations.view + reservations.edit |
| GET | `/reservations/account/{folio}/summary` | reservations.folio-summary | reservations.view |
| GET | `/reservations/negotiated-rates` | reservations.negotiated | reservations.view + reservations.edit |
| GET | `/reservations/new` | reservations.create | reservations.view + reservations.edit |
| POST | `/reservations/preferences` | reservations.preferences | reservations.view |
| GET | `/reservations/profiles` | reservations.profiles | reservations.view + reservations.edit |
| GET | `/reservations/{reservation}` | reservations.edit | reservations.view + reservations.edit |
| PUT | `/reservations/{reservation}` | reservations.update | reservations.view + reservations.edit |
| DELETE | `/reservations/{reservation}/block` | reservations.block.detach | reservations.view + reservations.edit |
| POST | `/reservations/{reservation}/block` | reservations.block.attach | reservations.view + reservations.edit |
| POST | `/reservations/{reservation}/board` | reservations.board | reservations.edit |
| POST | `/reservations/{reservation}/cancel` | reservations.cancel | reservations.view + reservations.edit |
| GET | `/reservations/{reservation}/cancel-penalty` | reservations.cancel-penalty | reservations.edit |
| POST | `/reservations/{reservation}/check-in` | reservations.check-in | reservations.view + reservations.checkin |
| GET | `/reservations/{reservation}/check-in-rooms` | reservations.check-in-rooms | reservations.view + reservations.checkin |
| POST | `/reservations/{reservation}/confirm-waitlist` | reservations.confirm-waitlist | reservations.view + reservations.edit |
| GET | `/reservations/{reservation}/confirmation-letter` | reservations.letter | reservations.view |
| POST | `/reservations/{reservation}/confirmation-letter` | reservations.letter-send | reservations.view + reservations.edit |
| POST | `/reservations/{reservation}/deposits` | reservations.deposits.store | reservations.edit |
| POST | `/reservations/{reservation}/deposits/{deposit}` | reservations.deposits.status | reservations.edit |
| GET | `/reservations/{reservation}/fidelio` | reservations.fidelio | reservations.view + reservations.edit |
| GET | `/reservations/{reservation}/fidelio/folio` | reservations.fidelio-folio | reservations.view + cashiering.billing |
| POST | `/reservations/{reservation}/fixed-charges` | reservations.fixed-charges.store | reservations.edit |
| DELETE | `/reservations/{reservation}/fixed-charges/{charge}` | reservations.fixed-charges.destroy | reservations.edit |
| POST | `/reservations/{reservation}/guests` | reservations.guests.store | reservations.edit |
| DELETE | `/reservations/{reservation}/guests/{guest}` | reservations.guests.destroy | reservations.edit |
| POST | `/reservations/{reservation}/items` | reservations.items.store | reservations.edit |
| DELETE | `/reservations/{reservation}/items/{item}` | reservations.items.destroy | reservations.edit |
| POST | `/reservations/{reservation}/night-prices` | reservations.night-prices | reservations.edit + reservations.rate_override |
| GET | `/reservations/{reservation}/no-show` | reservations.no-show-form | reservations.edit |
| POST | `/reservations/{reservation}/no-show` | reservations.no-show | reservations.edit |
| POST | `/reservations/{reservation}/options/{kind}` | reservations.options.store | reservations.edit |
| POST | `/reservations/{reservation}/options/{kind}/{id}` | reservations.options.update | reservations.edit |
| POST | `/reservations/{reservation}/packages` | reservations.packages.store | reservations.edit |
| DELETE | `/reservations/{reservation}/packages/{package}` | reservations.packages.destroy | reservations.edit |
| GET | `/reservations/{reservation}/proforma` | reservations.proforma | cashiering.billing |
| DELETE | `/reservations/{reservation}/queue` | queue.remove | reservations.view + reservations.checkin |
| POST | `/reservations/{reservation}/queue` | queue.add | reservations.view + reservations.checkin |
| POST | `/reservations/{reservation}/rebates` | reservations.rebates.store | reservations.edit |
| DELETE | `/reservations/{reservation}/rebates/{link}` | reservations.rebates.destroy | reservations.edit |
| GET | `/reservations/{reservation}/registration-card` | reservations.registration-card | reservations.view |
| POST | `/reservations/{reservation}/reinstate` | reservations.reinstate | reservations.view + reservations.edit |
| POST | `/reservations/{reservation}/routing` | reservations.routing.store | reservations.view + reservations.edit |
| DELETE | `/reservations/{reservation}/routing/{rule}` | reservations.routing.destroy | reservations.view + reservations.edit |
| DELETE | `/reservations/{reservation}/share` | reservations.unshare | reservations.view + reservations.edit |
| POST | `/reservations/{reservation}/share` | reservations.share | reservations.view + reservations.edit |
| GET | `/reservations/{reservation}/share-new` | reservations.share-new | reservations.view + reservations.edit |
| POST | `/reservations/{reservation}/share-new` | reservations.share-new.store | reservations.view + reservations.edit |
| POST | `/reservations/{reservation}/share-price` | reservations.share-price | reservations.view + reservations.edit |
| POST | `/reservations/{reservation}/share-role` | reservations.share-role | reservations.view + reservations.edit |
| GET | `/reservations/{reservation}/summary` | reservations.summary | reservations.view |
| GET | `/reservations/{reservation}/undo-check-in` | reservations.undo-check-in-form | reservations.view + reservations.checkin |
| POST | `/reservations/{reservation}/undo-check-in` | reservations.undo-check-in | reservations.view + reservations.checkin |
| POST | `/reservations/{reservation}/undo-check-out` | reservations.undo-check-out | reservations.view + front_office.undo_checkout |
| GET | `/room-discrepancies` | rooms.discrepancies | — housekeeping.view ya da reservations.view (denetçide) |
| POST | `/room-discrepancies/hk-status` | rooms.discrepancies.report | housekeeping.hk_occupancy |
| POST | `/room-discrepancies/note` | rooms.discrepancies.note | — housekeeping.hk_occupancy ya da reservations.edit (denetçide) |
| GET | `/room-history` | rooms.history | — housekeeping.view ya da reservations.view (denetçide) |
| GET | `/room-moves` | room-moves.index | reservations.view |
| POST | `/room-moves/{move}/reason` | room-moves.reason | reservations.edit |
| GET | `/room-rack` | front-office.room-rack | reservations.view |
| POST | `/room-rack/{reservation}/move` | front-office.room-rack.move | reservations.edit |
| GET | `/session` | session.state | — Oturum bekçisi: yalnız kendi kullanıcı no ve form belirteci (oturumsuz da; dakikada 60) |
| GET | `/settings/api-clients` | setup.api-clients.index | setup.api_clients |
| POST | `/settings/api-clients` | setup.api-clients.store | setup.api_clients |
| PUT | `/settings/api-clients/{id}` | setup.api-clients.update | setup.api_clients |
| POST | `/settings/api-clients/{id}/revoke` | setup.api-clients.revoke | setup.api_clients |
| GET | `/settings/audit-log` | setup.audit | setup.audit |
| GET | `/settings/codes/{key?}` | setup.codes | setup.options |
| POST | `/settings/codes/{key}` | setup.codes.store | setup.options |
| DELETE | `/settings/codes/{key}/{id}` | setup.codes.destroy | setup.options |
| PUT | `/settings/codes/{key}/{id}` | setup.codes.update | setup.options |
| GET | `/settings/commission-codes` | setup.commission-codes.index | setup.commission |
| POST | `/settings/commission-codes` | setup.commission-codes.store | setup.commission |
| DELETE | `/settings/commission-codes/{id}` | setup.commission-codes.destroy | setup.commission |
| PUT | `/settings/commission-codes/{id}` | setup.commission-codes.update | setup.commission |
| POST | `/settings/commission-codes/{id}/rules` | setup.commission-codes.rules.store | setup.commission |
| DELETE | `/settings/commission-codes/{id}/rules/{rule}` | setup.commission-codes.rules.destroy | setup.commission |
| GET | `/settings/day-types` | setup.day-types.index | setup.rates |
| POST | `/settings/day-types` | setup.day-types.store | setup.rates |
| POST | `/settings/day-types/calendar` | setup.day-types.calendar | setup.rates |
| DELETE | `/settings/day-types/{id}` | setup.day-types.destroy | setup.rates |
| PUT | `/settings/day-types/{id}` | setup.day-types.update | setup.rates |
| GET | `/settings/department-groups` | setup.groups.index | setup.transaction_codes |
| POST | `/settings/department-groups` | setup.groups.store | setup.transaction_codes |
| DELETE | `/settings/department-groups/{id}` | setup.groups.destroy | setup.transaction_codes |
| PUT | `/settings/department-groups/{id}` | setup.groups.update | setup.transaction_codes |
| GET | `/settings/document-templates` | setup.document-templates.index | setup.document_templates |
| POST | `/settings/document-templates` | setup.document-templates.store | setup.document_templates |
| DELETE | `/settings/document-templates/{id}` | setup.document-templates.destroy | setup.document_templates |
| PUT | `/settings/document-templates/{id}` | setup.document-templates.update | setup.document_templates |
| GET | `/settings/exchange-rates` | setup.exchange.index | setup.exchange_rates |
| POST | `/settings/exchange-rates/fetch` | setup.exchange.fetch | setup.exchange_rates |
| PUT | `/settings/exchange-rates/source` | setup.exchange.source | setup.exchange_rates |
| PUT | `/settings/exchange-rates/{currency}` | setup.exchange.update | setup.exchange_rates |
| GET | `/settings/exchange-rates/{currency}/edit` | setup.exchange.edit | setup.exchange_rates |
| GET | `/settings/fidelio-import` | setup.fidelio-sync | setup.migration |
| POST | `/settings/fidelio-import` | setup.fidelio-sync.save | setup.migration |
| POST | `/settings/fidelio-import/balances` | setup.fidelio-sync.balances | setup.migration |
| POST | `/settings/fidelio-import/completion/{action}` | setup.fidelio-sync.completion | setup.migration |
| GET | `/settings/fidelio-import/connection` | setup.fidelio-sync.connection | setup.migration |
| POST | `/settings/fidelio-import/connection` | setup.fidelio-sync.connection.save | setup.migration |
| POST | `/settings/fidelio-import/entity/{entity}` | setup.fidelio-sync.entity | setup.migration |
| POST | `/settings/fidelio-import/entity/{entity}/{action}` | setup.fidelio-sync.control | setup.migration |
| POST | `/settings/fidelio-import/folio/{action}` | setup.fidelio-sync.folio | setup.migration |
| GET | `/settings/fidelio-import/gaps` | setup.fidelio-sync.gaps | setup.migration |
| GET | `/settings/fidelio-import/gaps/export` | setup.fidelio-sync.gaps.export | setup.migration |
| GET | `/settings/fidelio-import/gaps/orphans/{entity}/{key}` | setup.fidelio-sync.gaps.orphan | setup.migration |
| POST | `/settings/fidelio-import/gaps/{gap}` | setup.fidelio-sync.gaps.decide | setup.migration |
| POST | `/settings/fidelio-import/master/{action}` | setup.fidelio-sync.master | setup.migration |
| POST | `/settings/fidelio-import/test` | setup.fidelio-sync.test | setup.migration |
| POST | `/settings/fidelio-import/trial` | setup.fidelio-sync.trial | setup.migration |
| GET | `/settings/general` | setup.global | setup.options |
| POST | `/settings/general/{tab}` | setup.global.update | setup.options |
| GET | `/settings/inspection-checklists` | setup.inspection-checklists.index | setup.rooms |
| POST | `/settings/inspection-checklists` | setup.inspection-checklists.store | setup.rooms |
| DELETE | `/settings/inspection-checklists/{id}` | setup.inspection-checklists.destroy | setup.rooms |
| PUT | `/settings/inspection-checklists/{id}` | setup.inspection-checklists.update | setup.rooms |
| GET | `/settings/interfaces` | setup.pbx | setup.interfaces |
| POST | `/settings/interfaces/{id}` | setup.pbx.update | setup.interfaces |
| POST | `/settings/interfaces/{id}/room` | setup.pbx.room | setup.interfaces |
| POST | `/settings/interfaces/{id}/sync` | setup.pbx.resync | setup.interfaces |
| GET | `/settings/items` | setup.items.index | setup.options |
| POST | `/settings/items` | setup.items.store | setup.options |
| DELETE | `/settings/items/{item}` | setup.items.destroy | setup.options |
| PUT | `/settings/items/{item}` | setup.items.update | setup.options |
| GET | `/settings/login-screen` | setup.login-screen | setup.options |
| POST | `/settings/login-screen` | setup.login-screen.update | setup.options |
| GET | `/settings/logo` | setup.logo.index | setup.logo |
| POST | `/settings/logo` | setup.logo.save | setup.logo |
| GET | `/settings/migration-center` | setup.migration | setup.migration |
| GET | `/settings/migration-center/changes` | setup.migration.changes | setup.migration |
| POST | `/settings/migration-center/check` | setup.migration.check | setup.migration |
| POST | `/settings/migration-center/missing-codes/backfill` | setup.migration.missing.backfill | setup.migration |
| POST | `/settings/migration-center/missing-codes/open-all` | setup.migration.missing.open-all | setup.migration |
| POST | `/settings/migration-center/missing-codes/{id}` | setup.migration.missing.open | setup.migration |
| POST | `/settings/migration-center/mode` | setup.migration.mode | setup.migration |
| POST | `/settings/migration-center/modules` | setup.migration.modules | setup.migration |
| POST | `/settings/migration-center/negotiated-rates` | setup.migration.negotiated | setup.migration |
| POST | `/settings/migration-center/steps` | setup.migration.step | setup.migration |
| DELETE | `/settings/migration-center/steps/{id}` | setup.migration.step.delete | setup.migration |
| POST | `/settings/migration-center/steps/{id}` | setup.migration.toggle | setup.migration |
| POST | `/settings/migration-center/sync` | setup.migration.live | setup.migration |
| GET | `/settings/occupancy-rates` | setup.occupancy-rates.index | setup.occupancy_rates |
| POST | `/settings/occupancy-rates` | setup.occupancy-rates.store | setup.occupancy_rates |
| DELETE | `/settings/occupancy-rates/{id}` | setup.occupancy-rates.destroy | setup.occupancy_rates |
| PUT | `/settings/occupancy-rates/{id}` | setup.occupancy-rates.update | setup.occupancy_rates |
| GET | `/settings/outlets` | setup.outlets.index | setup.outlets |
| POST | `/settings/outlets` | setup.outlets.store | setup.outlets |
| GET | `/settings/outlets/new` | setup.outlets.create | setup.outlets |
| DELETE | `/settings/outlets/{outlet}` | setup.outlets.destroy | setup.outlets |
| PUT | `/settings/outlets/{outlet}` | setup.outlets.update | setup.outlets |
| GET | `/settings/outlets/{outlet}/copy` | setup.outlets.copy | setup.outlets |
| GET | `/settings/outlets/{outlet}/edit` | setup.outlets.edit | setup.outlets |
| POST | `/settings/outlets/{outlet}/move/{direction}` | setup.outlets.move | setup.outlets |
| GET | `/settings/packages` | setup.packages.index | setup.rates |
| POST | `/settings/packages` | setup.packages.store | setup.rates |
| DELETE | `/settings/packages/{id}` | setup.packages.destroy | setup.rates |
| PUT | `/settings/packages/{id}` | setup.packages.update | setup.rates |
| POST | `/settings/packages/{id}/elements` | setup.packages.elements.store | setup.rates |
| DELETE | `/settings/packages/{id}/elements/{element}` | setup.packages.elements.destroy | setup.rates |
| PUT | `/settings/packages/{id}/elements/{element}` | setup.packages.elements.update | setup.rates |
| GET | `/settings/payment-types` | setup.payment-types.index | setup.transaction_codes |
| PUT | `/settings/payment-types/{id}` | setup.payment-types.update | setup.transaction_codes |
| GET | `/settings/policies` | setup.policies.index | setup.policies |
| POST | `/settings/policies/{type}` | setup.policies.store | setup.policies |
| DELETE | `/settings/policies/{type}/{id}` | setup.policies.destroy | setup.policies |
| PUT | `/settings/policies/{type}/{id}` | setup.policies.update | setup.policies |
| POST | `/settings/policies/{type}/{id}/rules` | setup.policies.rules.store | setup.policies |
| DELETE | `/settings/policies/{type}/{id}/rules/{rule}` | setup.policies.rules.destroy | setup.policies |
| GET | `/settings/promotions` | setup.promotions.index | setup.rates |
| POST | `/settings/promotions` | setup.promotions.store | setup.rates |
| DELETE | `/settings/promotions/{id}` | setup.promotions.destroy | setup.rates |
| PUT | `/settings/promotions/{id}` | setup.promotions.update | setup.rates |
| GET | `/settings/rate-categories` | setup.categories.index | setup.rates |
| POST | `/settings/rate-categories` | setup.categories.store | setup.rates |
| DELETE | `/settings/rate-categories/{id}` | setup.categories.destroy | setup.rates |
| PUT | `/settings/rate-categories/{id}` | setup.categories.update | setup.rates |
| GET | `/settings/rate-codes` | setup.rates.index | setup.rates |
| POST | `/settings/rate-codes` | setup.rates.store | setup.rates |
| GET | `/settings/rate-codes/new` | setup.rates.create | setup.rates |
| DELETE | `/settings/rate-codes/{rate}` | setup.rates.destroy | setup.rates |
| PUT | `/settings/rate-codes/{rate}` | setup.rates.update | setup.rates |
| POST | `/settings/rate-codes/{rate}/copy` | setup.rates.copy | setup.rates |
| POST | `/settings/rate-codes/{rate}/details` | setup.rates.details.store | setup.rates |
| GET | `/settings/rate-codes/{rate}/details/new` | setup.rates.details.create | setup.rates |
| DELETE | `/settings/rate-codes/{rate}/details/{detail}` | setup.rates.details.destroy | setup.rates |
| PUT | `/settings/rate-codes/{rate}/details/{detail}` | setup.rates.details.update | setup.rates |
| GET | `/settings/rate-codes/{rate}/details/{detail}/copy` | setup.rates.details.copy | setup.rates |
| GET | `/settings/rate-codes/{rate}/details/{detail}/edit` | setup.rates.details.edit | setup.rates |
| GET | `/settings/rate-codes/{rate}/edit` | setup.rates.edit | setup.rates |
| GET | `/settings/rate-codes/{rate}/summary` | setup.rates.summary | setup.rates |
| GET | `/settings/rate-guardrails` | setup.rate-guardrails.index | setup.rate_guardrails |
| POST | `/settings/rate-guardrails` | setup.rate-guardrails.store | setup.rate_guardrails |
| DELETE | `/settings/rate-guardrails/{id}` | setup.rate-guardrails.destroy | setup.rate_guardrails |
| PUT | `/settings/rate-guardrails/{id}` | setup.rate-guardrails.update | setup.rate_guardrails |
| GET | `/settings/rate-restrictions` | setup.rate-restrictions.index | setup.rate_restrictions |
| POST | `/settings/rate-restrictions` | setup.rate-restrictions.apply | setup.rate_restrictions |
| GET | `/settings/rebate-codes` | setup.rebate-codes.index | setup.rebate |
| POST | `/settings/rebate-codes` | setup.rebate-codes.store | setup.rebate |
| DELETE | `/settings/rebate-codes/{id}` | setup.rebate-codes.destroy | setup.rebate |
| PUT | `/settings/rebate-codes/{id}` | setup.rebate-codes.update | setup.rebate |
| POST | `/settings/rebate-codes/{id}/rules` | setup.rebate-codes.rules.store | setup.rebate |
| DELETE | `/settings/rebate-codes/{id}/rules/{rule}` | setup.rebate-codes.rules.destroy | setup.rebate |
| GET | `/settings/reservation-options` | setup.options.reservation | setup.options |
| PUT | `/settings/reservation-options` | setup.options.reservation.update | setup.options |
| GET | `/settings/roles` | setup.roles.index | setup.users |
| POST | `/settings/roles` | setup.roles.store | setup.users |
| GET | `/settings/roles/new` | setup.roles.create | setup.users |
| DELETE | `/settings/roles/{role}` | setup.roles.destroy | setup.users |
| PUT | `/settings/roles/{role}` | setup.roles.update | setup.users |
| GET | `/settings/roles/{role}/copy` | setup.roles.copy | setup.users |
| GET | `/settings/roles/{role}/edit` | setup.roles.edit | setup.users |
| GET | `/settings/room-types` | setup.room-types.index | setup.rooms |
| POST | `/settings/room-types` | setup.room-types.store | setup.rooms |
| DELETE | `/settings/room-types/{type}` | setup.room-types.destroy | setup.rooms |
| PUT | `/settings/room-types/{type}` | setup.room-types.update | setup.rooms |
| GET | `/settings/rooms` | setup.rooms.index | setup.rooms |
| POST | `/settings/rooms` | setup.rooms.store | setup.rooms |
| GET | `/settings/rooms/new` | setup.rooms.create | setup.rooms |
| DELETE | `/settings/rooms/{room}` | setup.rooms.destroy | setup.rooms |
| GET | `/settings/rooms/{room}` | setup.rooms.edit | setup.rooms |
| PUT | `/settings/rooms/{room}` | setup.rooms.update | setup.rooms |
| GET | `/settings/scan-inbox` | setup.scan-inbox | setup.options |
| POST | `/settings/scan-inbox` | setup.scan-inbox.update | setup.options |
| POST | `/settings/scan-inbox/test` | setup.scan-inbox.test | setup.options |
| GET | `/settings/scheduled-tasks` | setup.tasks.index | setup.options |
| POST | `/settings/scheduled-tasks` | setup.tasks.store | setup.options |
| GET | `/settings/scheduled-tasks/new` | setup.tasks.create | setup.options |
| DELETE | `/settings/scheduled-tasks/{id}` | setup.tasks.destroy | setup.options |
| PUT | `/settings/scheduled-tasks/{id}` | setup.tasks.update | setup.options |
| GET | `/settings/scheduled-tasks/{id}/edit` | setup.tasks.edit | setup.options |
| POST | `/settings/scheduled-tasks/{id}/run` | setup.tasks.execute | setup.options |
| GET | `/settings/scheduled-tasks/{id}/runs/{run}/{file}` | setup.tasks.download | setup.options |
| GET | `/settings/seasons` | setup.seasons.index | setup.rates |
| POST | `/settings/seasons` | setup.seasons.store | setup.rates |
| DELETE | `/settings/seasons/{id}` | setup.seasons.destroy | setup.rates |
| PUT | `/settings/seasons/{id}` | setup.seasons.update | setup.rates |
| POST | `/settings/seasons/{id}/dates` | setup.seasons.dates.store | setup.rates |
| DELETE | `/settings/seasons/{id}/dates/{range}` | setup.seasons.dates.destroy | setup.rates |
| GET | `/settings/services` | setup.services | setup.options |
| GET | `/settings/simphony` | setup.simphony | setup.interfaces |
| POST | `/settings/simphony` | setup.simphony.update | setup.interfaces |
| POST | `/settings/simphony/read` | setup.simphony.read | setup.interfaces |
| GET | `/settings/tax-exemptions` | setup.tax-exemptions.index | setup.tax_exemption |
| POST | `/settings/tax-exemptions` | setup.tax-exemptions.store | setup.tax_exemption |
| DELETE | `/settings/tax-exemptions/{id}` | setup.tax-exemptions.destroy | setup.tax_exemption |
| PUT | `/settings/tax-exemptions/{id}` | setup.tax-exemptions.update | setup.tax_exemption |
| GET | `/settings/taxes` | setup.taxes.index | setup.transaction_codes |
| POST | `/settings/taxes` | setup.taxes.store | setup.transaction_codes |
| DELETE | `/settings/taxes/{id}` | setup.taxes.destroy | setup.transaction_codes |
| PUT | `/settings/taxes/{id}` | setup.taxes.update | setup.transaction_codes |
| GET | `/settings/transaction-codes` | setup.transaction-codes.index | setup.transaction_codes |
| POST | `/settings/transaction-codes` | setup.transaction-codes.store | setup.transaction_codes |
| GET | `/settings/transaction-codes/new` | setup.transaction-codes.create | setup.transaction_codes |
| DELETE | `/settings/transaction-codes/{code}` | setup.transaction-codes.destroy | setup.transaction_codes |
| PUT | `/settings/transaction-codes/{code}` | setup.transaction-codes.update | setup.transaction_codes |
| GET | `/settings/transaction-codes/{code}/copy` | setup.transaction-codes.copy | setup.transaction_codes |
| GET | `/settings/transaction-codes/{code}/edit` | setup.transaction-codes.edit | setup.transaction_codes |
| POST | `/settings/transaction-codes/{code}/move/{direction}` | setup.transaction-codes.move | setup.transaction_codes |
| GET | `/settings/users` | setup.users.index | setup.users |
| POST | `/settings/users` | setup.users.store | setup.users |
| GET | `/settings/users/new` | setup.users.create | setup.users |
| PUT | `/settings/users/{user}` | setup.users.update | setup.users |
| GET | `/settings/users/{user}/edit` | setup.users.edit | setup.users |
| POST | `/settings/users/{user}/password` | setup.users.password | setup.users |
| POST | `/settings/users/{user}/unlock` | setup.users.unlock | setup.users + setup.users.unlock |
| GET | `/settings/voucher-types` | setup.voucher-types.index | setup.voucher |
| POST | `/settings/voucher-types` | setup.voucher-types.store | setup.voucher |
| DELETE | `/settings/voucher-types/{id}` | setup.voucher-types.destroy | setup.voucher |
| PUT | `/settings/voucher-types/{id}` | setup.voucher-types.update | setup.voucher |
| GET | `/shortcuts` | shortcuts | — Kısayol listesi (statik) |
| GET | `/statistics/budget` | statistics.budget | statistics.budget |
| POST | `/statistics/budget/days` | statistics.budget.days | statistics.budget |
| POST | `/statistics/budget/month` | statistics.budget.month | statistics.budget |
| GET | `/statistics/manual` | statistics.manual | statistics.manual |
| POST | `/statistics/manual` | statistics.manual.store | statistics.manual |
| GET | `/turnaway` | turnaways.index | reservations.view |
| POST | `/turnaway` | turnaways.store | reservations.edit |
| DELETE | `/turnaway/{id}` | turnaways.destroy | reservations.edit |
| GET | `/vouchers` | vouchers.index | cashiering.voucher |
| POST | `/vouchers` | vouchers.store | cashiering.voucher |
| POST | `/vouchers/{id}/cancel` | vouchers.cancel | cashiering.voucher |
| GET | `/vouchers/{id}/print` | vouchers.print | cashiering.voucher |
| GET | `/waitlist` | waitlist.index | reservations.view |
| PUT | `/waitlist/{reservation}` | waitlist.update | reservations.edit |
| GET | `/wake-up` | wake-up.index | reservations.view |
| POST | `/wake-up` | wake-up.store | front_office.requests |
| POST | `/wake-up/{id}/cancel` | wake-up.cancel | front_office.requests |
| GET | `/{type}/{id}/attachments` | attachments.index | attachments.view |
| POST | `/{type}/{id}/attachments` | attachments.store | attachments.manage |

Bağlantılar (düşük q): kullanıcının açamayacağı ekrana bağlantı verilmez. `<x-route-link :href="…">` hedef adresin rotasındaki `permission:`
ara katmanlarını (bu tablo) oturumdaki kullanıcı için denetler (`App\Support\RouteAccess`); geçmezse metin bağlantısız (`data-no-access`)
yazılır. Ana ekran, değişiklik kaydı, ayar ağacı ve karta / folyoya bağlantı veren listeler (uyandırma, blok üyeleri ve ana folyo, oda
değişiklikleri, emanet bagaj, komisyonlar, kredi limitleri, yoldan geçen hesaplar, Fidelio aktarım değişiklikleri) bunu kullanır; oda planı
sağ tık menüsünde "Kart" yalnız `reservations.edit` izniyle çıkar. LinkPermissionTest muhasebe kullanıcısıyla (ACC) ana ekranı, değişiklik
kaydını, açabildiği bütün ayar ekranlarını, uyandırma, blok, oda değişikliği, kredi limiti ve oda planı ekranlarını gezip 403 veren
bağlantı olmadığını denetler.

## 27.3 Nesne erişimi (IDOR)

- Tesis kapsamı: global sorgu kapsamı yok; adreste kimlik alan (`{reservation}`, `{profile}`, `{folio}` …) her denetçi kaydın
  `property_id`'sini oturumdaki tesisle karşılaştırır (`own()` / `authorizeProperty()` / `abort_unless`). Bütün `{param}` rotaları tarandı,
  denetimsiz olan yok. Roller (`pms_roles`) bilerek bütün tesislerde ortak (rol düzenleme ekranında uyarı var).
- `SetCurrentProperty` oturumdaki tesisi kullanıcının `pms_user_properties` kayıtlarıyla doğrular; başka tesise geçiş elle yapılamaz.
- İstek gövdesindeki kimlikler (oda, fiyat kodu, ödeme kodu, profil …) tesis kapsamlı `Rule::exists(...)->where('property_id', …)`
  ya da `Rule::in(<tesisin listesi>)` ile doğrulanır.
- Kullanıcı yönetimi: kişi kendisinden yetkili kullanıcıya dokunamaz (G-9).

## 27.4 Girdiler

- Toplu atama: modeller `$guarded = ['id']`; denetçiler yalnız `validate()` / `validated()` çıktısını ya da tek tek alanları yazar,
  `$request->all()` modele verilmez. Kullanıcı modeli `#[Fillable]` ile sınırlı (rol, kilit alanları dışarıda).
- Ham SQL: `DB::raw` / `whereRaw` / `selectRaw` içinde yalnız sabitler ve sütun adları; kullanıcı değeri hep bağlı parametre (`?`).
- Dosya yükleme: ekler `AttachmentService` (uzantı listesi, `finfo` MIME + dosya imzası, 10 MB, UUID dosya adı, `storage/app/private`
  dışına yol yok); önizleme `nosniff` + sıkı CSP + `sandbox`. Kimlik taramaları ağ klasöründen yalnız resim / PDF, aynı denetimle.
  Giriş arka plan resmi `image|mimes` ile. Zamanlanmış iş indirmesi yalnız kayıtlı yolu verir (adresten yol alınmaz). Özel disk
  `/storage/{path}` ile yayımlanmaz (G-8).
- XSS: Blade `{{ }}` kaçışlı; `{!! !!}` yalnız `e()` ile kaçışlanmış ya da sunucuda üretilmiş HTML'de. JavaScript `innerHTML` yalnız
  sunucunun ürettiği HTML parçasını koyar.
- CSRF: `web` grubunda Laravel varsayılanı, bütün POST / PUT / DELETE formlarında `@csrf`. Tek istisna `/csp-report` (tarayıcı belirteçsiz
  gönderir; yalnız loga yazar, IP başına dakikada 30). Laravel 13'te web grubundaki sınıf `PreventRequestForgery`'dir; rota onu
  çıkarır (HATA-134: `ValidateCsrfToken` çıkarmak işe yaramıyor, rapor hep 419 alıyordu). Test gerçek CSRF ara katmanıyla çalışır.

## 27.5 Oturum ve kimlik doğrulama

- Giriş sınırı: kullanıcı adı başına dakikada 5, IP başına 5 dakikada 30 deneme; ayrıca rota `throttle:20,1`. Ayarlanabilir kilitlenme
  (`login_lockout_attempts`, varsayılan 5; kilidi *Kilidi aç* izniyle açılır). Bilinmeyen / pasif / kilitli kullanıcıda da şifre
  denetlenir, mesaj aynı (G-2).
- Şifre: en az 8 karakter, harf ve rakam; eskisinden farklı; ilk girişte ve sıfırlamadan sonra değiştirme zorunlu.
- Oturum: `SESSION_LIFETIME` (varsayılan 120 dk boşta kalma), çerez `HttpOnly`, `SameSite=Lax`, HTTPS'te `Secure` (G-6); "Beni hatırla"
  12 saat (`AUTH_REMEMBER_MINUTES`).
- Oturum bekçisi (`resources/js/session.js`, ana düzeni kullanan bütün ekranlar): süre dolmadan 2 dk önce uyarır ve uzatır; dolunca sayfa
  örtülür, aynı kullanıcı şifresiyle yerinde giriş yapar ve form kaldığı yerden sürer. Form içeriği hiçbir yere yazılmaz (yalnız açık
  sayfada durur); `localStorage`'da yalnız kullanıcı no ve son istek zamanı vardır. Başka kullanıcı giriş yaptıysa sayfa açılmaz. Geri tuşunda
  içerik, sunucu oturumu onaylayana kadar görünmez. "Beni hatırla" açıksa süre dolunca oturum kendiliğinden sürer.
  Örtü ekrandaki içeriği gizler, tarayıcının geliştirici araçlarına karşı koruma değildir.
- Bekçi çalışmadıysa (`App\Support\Http\SessionNotice`): giriş ekranı "değişiklik KAYDEDİLMEDİ" der, girişten sonra aynı sayfaya dönülür;
  eskimiş form belirteci (419) boş hata sayfası yerine ileti verir. Gönderilen form sunucuda saklanmaz.
- Web API: `Authorization: Bearer` anahtarı veritabanında yalnız SHA-256 özeti; kapsam (`web`, `rooms`) rota başına; okuma / yazma
  ayrı sayaç (istemci başına); anahtarın bitiş tarihi (G-5).

## 27.6 Gizli bilgiler

- Loglarda kart numarası, kimlik numarası, şifre yok (log çağrıları tarandı). CSP bildirimi adreslerin sorgu dizesini atar.
- Şifreli alanlar (`Crypt::encryptString`, APP_KEY): Fidelio ODBC şifresi, SMTP / Logo / arayüz şifreleri ve API anahtarları.
  Kimlik / pasaport numarası ve tarama MRZ'si otel kararıyla düz (§27.9). Belge araması HMAC özetiyle (G-4).
  Kartta yalnız son 4 hane ve ödeme sağlayıcısının belirteci; kart numarası saklanmaz.
- Eski değişiklik kayıtları *Genel ayarlar → Kayıt günlüğünü sil (gün sonra)* süresi (varsayılan 999 gün) dolunca silinir. Silinen satırın
  verisini taşıyan kayıtlar (silme, profil birleştirme, toplu yazımda ezilen takvim günleri) bundan muaftır, süresiz kalır: verinin tek kopyasıdır.
  Silinen kimlik belgesinin numarası da burada düz durur; *Değişiklik kaydı* ekranını yalnız `setup.audit` yetkisi açar. Parola, kart ve anahtar yazılmaz (docs/03).
- Logo: otel bilgileri verene kadar hiçbir kimlik bilgisi yok; girilecek şifre ekrandan, şifreli saklanacak.
- `.gitignore`: `.env`, `/phpunit*.local.xml`, `storage/app/private`.
- APP_KEY değişirse: şifreli alanlar okunamaz; belge özetleri `php artisan pms:rehash-documents` ile yenilenir (docs/03).

## 27.7 HTTP başlıkları

Uygulama `SecurityHeaders` ara katmanıyla koyar (docs/15 §15.3 tablo ve nginx satırları): X-Frame-Options, nosniff, Referrer-Policy,
Permissions-Policy her cevapta; CSP HTML sayfalarında; HSTS yalnız HTTPS isteğinde (yerel http sabitlenmez).

CSP varsayılan **Report-Only**: ekranlarda satır içi betik / `onclick` / yazdırma görünümleri var ve PHPUnit testleri tarayıcıda
engellenen betiği görmez. Bu yüzden tarayıcı bir şeyi engellemez, yalnız `/csp-report`'a bildirir (`laravel.log`, `CSP ihlali`).
Uygulamaya geçiş:

1. Canlıda Report-Only ile bir süre çalışılır, log izlenir.
2. Uçtan uca testler (tests/e2e) `CSP_ENFORCE=true` ile çalıştırılır; tarayıcı konsolunda CSP hatası olmamalı.
3. İkisi de temizse `.env` `CSP_ENFORCE=true`, `php artisan config:cache`.

## Sistem rolleri (admin, SUP)

- `admin` ve `SUP` rolleri sınırsızdır; yetki sınırı bunları koddan tanır (`UserAdminService::SYSTEM_ROLES`, harf farkına bakmaz).
- Kodları değişmez, silinmezler; başka rol bu kodları alamaz. Adları düzenlenebilir; izinlerini yalnız sınırsız (admin / SUP) kullanıcı değiştirir.
  Ötekilere rol ekranı salt okunurdur (kutular kapalı, Kaydet yok); kullanıcı formunda veremeyecekleri rol kapalı görünür. Sunucu ayrıca denetler.
- Sınırsız rolü yalnız sınırsız kullanıcı verir; izin satırları azaltılmış olması bunu değiştirmez.
- Kullanıcı yönetme sınırı hedefin **bütün tesislerdeki** rollerine bakar (hesap ve şifre ortaktır).

## Profil birleştirme yetkisi (SORU-48, Varsayılan (Suite8))

- Birleştirme geri alınamaz ve rezervasyon, folyo, fatura bağlarını taşır; `profiles.edit` yetmez, ayrı `profiles.merge` yetkisi gerekir. Yetki ilk
  eklendiğinde SUP, IT1, FOM (ve admin) ile adı "Reservation(s) Manager" / "Rezervasyon Müdürü" olan role verilir; FOS, FOA, FOG, REA, SLM'de yoktur.
  Otel, Roller ekranından değiştirir (güncelleme otelin kaldırdığını geri vermez).
- İki profilden birinin cari (A/R) hesabı varsa ayrıca `cashiering.ar` gerekir; ekranda düğme yerine neden yazar, sunucu ayrıca denetler.
- Onay penceresi birleşecek profilden taşınacak kayıtları sayar (rezervasyon, folyo, fatura, cari hesap, blok, belge …).

## 27.8 Bağımlılıklar ve vekil sunucu (TrustProxies)

**Bağımlılık güvenlik uyarıları (22.12.2026).** `composer audit` kilitli sürümlerde 10 pakette 51 uyarı buldu (yüksek: guzzle,
laravel/framework, symfony/http-foundation, http-kernel, mime). Aynı ana sürüm içinde güncellendi, `composer.json` kısıtı değişmedi:
laravel/framework 13.43.0 → 13.48.0, guzzlehttp/guzzle 8.6.0 → 8.8.1 (psr7 3.7.0), symfony/* 7.4.22–23 → 7.4.26–27,
league/commonmark 2.10.7 → 2.11.1, nesbot/carbon 3.15.1 → 3.16.1 (bağımlılıklarıyla: monolog 3.14.0, league/uri 7.10.1, polyfill 1.44.1).
Sonra `composer audit`: 0 uyarı. Kilit dosyası PHP 8.3 ile kurulur (`composer check-platform-reqs --lock --no-dev` temiz;
`composer install --no-dev --optimize-autoloader` scripts/guncelle.sh gibi denendi).

Bize dokunan davranış değişiklikleri (değişiklik günlükleri okundu):

- Doğrulama: `distinct` tutarlı karşılaştırma, `numeric` girdisi gt/lt/multiple_of ve decimal cast'te aynı biçimde normalleşir (çok büyük
  üslü sayı reddedilir), `not_in` sayısal olarak eşit değeri ("01", "1.0") ve listede eleman içeren diziyi artık reddeder (bizde iki yerde
  `Rule::notIn`: kasa hareketi döviz kodu, işlem kodu grubu üst grubu; ikisinde de sıkılaşma doğru yönde). Tarih karşılaştırma kurallarında
  tarih olmayan değer TypeError yerine doğrulama hatası verir.
- URL / istek: Symfony `Forwarded` başlığı tam ayrıştırılamazsa vekil güvenilmez; boş `_method` reddedilir (formlarımızda yok);
  `UriSigner` PHP'nin farklı okuduğu parametreleri reddeder; yönlendirmede sorgu dizgisi hedef sunucuyu seçemez.
- Oturum: davranış değişikliği yok (`PdoSessionHandler` düzeltmesi yalnız PostgreSQL'de).
- Posta: SMTP verisinde satır sonu CRLF ve satır başı nokta ikilenir; `Address` tırnaksız özel karakterli adresi reddeder. Bizde
  adresler önce doğrulanır (`email` kuralı / `FILTER_VALIDATE_EMAIL`), zamanlanmış rapor gönderimi hatayı yakalayıp çalıştırma kaydına yazar.
- Carbon: yerel biçim düzeltmeleri (en_ISO `L`, bazı dillerde gün adı), `toDatePeriod()` bitiş gününü içerir, `isoFormat` GG/gg.
  Biz `translatedFormat` / `format` ve `CarbonPeriod::create` kullanıyoruz; tr / en biçimleri değişmedi.

**TrustProxies — Varsayılan (Suite8 kurulumu: tek sunucu).** Canlı sunucu Nginx + PHP-FPM (docs/15 §15.1, §15.3); önünde yük dengeleyici
ya da ters vekil yok. Uygulamada `trustProxies()` çağrısı ve `trustedproxy` ayarı yok, Laravel varsayılanı **hiçbir vekile güvenmez**:
`X-Forwarded-For/Host/Proto` yok sayılır, istemci IP'si `REMOTE_ADDR`'dir (giriş sınırı ve değişiklik kaydı bu IP'yi kullanır). `'*'`
kullanılmaz. Otel ileride önüne vekil koyarsa yalnız o vekilin IP'si `bootstrap/app.php` içinde `$middleware->trustProxies(at: ['10.0.0.5'])`
ile verilir. Test: `SecurityHardeningTest::test_forwarded_headers_are_not_trusted`. (Laravel 13.45 `'*'` için "her adrese güven" davranışını geri aldı; `'*'` yine yalnız çağıran adrese güvenir.)

## 27.9 Otel kararı: veriler şifresiz

Otel kararı: misafir ve profil verisi veritabanında **şifresiz** durur (raporlar, Fidelio karşılaştırması ve yedekten okunabilirlik için).
Koruma veritabanı erişimiyle (kullanıcı, ağ, yedek şifrelemesi) ve ekran izinleriyle sağlanır.

- **Düz tutulan kolonlar:** `pms_profile_identities.document_number` (kimlik / pasaport no), `pms_scan_inbox.mrz` (tarama MRZ'si, G-3
  şifrelemesi kaldırıldı). Diğer misafir alanları (ad, adres, iletişim, doğum tarihi) zaten düzdü.
- **Şifreli kalanlar:** kullanıcı şifre özetleri (bcrypt), Fidelio ODBC / SMTP / Logo / arayüz şifreleri, API anahtarları, APP_KEY.
  Kart saklama değişmedi: yalnız maskeli numara ve sağlayıcı belirteci.
- **Arama özeti kalır:** `document_number_hash` (HMAC, G-4) eşleştirme ve tekrar profil bulmada kullanılır.
- **Göç (`2026_12_27_150000_plain_guest_data`):** şifreli değerleri yerinde çözer. APP_KEY değişmiş olduğu için çözülemeyen satır olduğu
  gibi kalır, boşaltılmaz; sayılır ve `pms_settings` → `plain_data_report` (tablo → satır kimlikleri) ile log uyarısına yazılır.
  Yarıda kesilirse yeniden çalıştırmak güvenli (düz değere dokunulmaz). Geri alma (`migrate:rollback`) yeniden şifreler.
- **Okunamayan numara:** `App\Support\PlainData::read` her iki biçimi okur. Çözülemeyen numara profil ekranında, ek misafir listesinde
  ve kayıt kartında "okunamadı" yazar (boş basılmaz). Profil kaydedilirken boş bırakılan numara okunamayan kaydı silmez, ezmez;
  satır ✕ ile kaldırılırsa silinir, yeni numara yazılırsa değişir. Fidelio aktarımı ya da tarama aynı türde yeni numara getirirse
  okunamayan kaydın yerine yazılır. Eski anahtar bulunursa
  `.env`'e geçici olarak `APP_PREVIOUS_KEYS` eklenip göç yeniden çalıştırılır.
- KVKK anonimleştirmesi değişmedi: belgeler silinir, taramaların MRZ'si boşaltılır.
