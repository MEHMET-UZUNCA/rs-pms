# 3. Veritabanı tasarımı

MySQL 8, InnoDB, `utf8mb4_unicode_ci`. Tüm iş tabloları **`pms_`** önekiyle (RS ONE ile birleşmede çakışma olmasın diye).
Laravel'in kendi tabloları (`users`, `jobs`, `cache`, `sessions`, `failed_jobs`, `personal_access_tokens`) öneksiz kalır.

## 3.0 Ortak kurallar

| Kural | Açıklama |
|---|---|
| Birincil anahtar | `id BIGINT UNSIGNED AUTO_INCREMENT` |
| Zaman | `created_at`, `updated_at` (`TIMESTAMP`); tanım tablolarında `deleted_at` (yumuşak silme) |
| Kim yaptı | `created_by`, `updated_by` → `users.id` (gerektiği tablolarda) |
| Tesis | İş tablolarında `property_id` → `pms_properties.id`, sorgularda her zaman ilk filtre |
| Para | `DECIMAL(14,2)`, kur `DECIMAL(18,8)`, oran `DECIMAL(8,4)`; para birimi `CHAR(3)` |
| Tarih | Konaklama ve iş günü `DATE`; anlık olaylar `TIMESTAMP` |
| Durum alanları | `VARCHAR(20)` + uygulamada PHP enum (MySQL `ENUM` kullanılmaz; yeni değer eklemek migration gerektirmesin) |
| Mali tablolar | `pms_postings`, `pms_posting_taxes`, `pms_invoices`, `pms_invoice_lines`, `pms_ar_*`, `pms_logo_export_*`: **silme yok, değiştirme yok**; yalnız ters kayıt |
| Dış kaynaklı kayıt | `idempotency_key VARCHAR(100) UNIQUE NULL` |
| Eski sistem | Fidelio'dan aktarılan her kayıtta `legacy_system VARCHAR(20)`, `legacy_id VARCHAR(50)` + birleşik indeks. Zorunlu tablolar: profiller, rezervasyonlar, gecelik satırlar, folyolar, kayıtlar, işlem kodları, fiyat kodları, oda tipleri, odalar, para birimleri, cari hesaplar, bloklar |
| Kişisel veri | Kimlik no düz (otel kararı, docs/27 §27.9), kart bilgisi yalnız maskeli + belirteç; aranacak alanların yanında `*_hash` (APP_KEY'e bağlı HMAC-SHA-256 — Güvenlik G-4; APP_KEY değişirse `pms:rehash-documents`) |

> **Fidelio uyumu:** Bu tasarım, otelin Suite8 veritabanındaki view'lar (`V8LIVE.PRO_*`) ve canlı departman kodlarıyla karşılaştırılarak düzenlendi.
> Fidelio karşılığı olan alanlar `‹F: …›` ile işaretlidir. Ayrıntılı eşleme: [fidelio/eslesme.md](fidelio/eslesme.md).

Aşağıda tablolar **modül modül** verilmiştir. Gösterim: `kolon  TİP  [boş olabilir?]  — açıklama`.
`FK` yabancı anahtar, `UQ` benzersiz, `IX` indeks.

---

## A. Çekirdek

### pms_properties — Tesisler
```
id
code                 VARCHAR(10)   UQ        — Kısa kod (RCK)
name                 VARCHAR(150)
legal_name           VARCHAR(200)  null      — Fatura üzerindeki ünvan
tax_office           VARCHAR(100)  null
tax_number           VARCHAR(30)   null
address              VARCHAR(500)  null
city                 VARCHAR(100)  null
country_code         CHAR(2)                 — CY / TR
phone, email, website VARCHAR      null
timezone             VARCHAR(50)             — Asia/Nicosia
base_currency        CHAR(3)                 — Tesis ana para birimi (TRY)
check_in_time        TIME                    — Standart giriş saati
check_out_time       TIME
current_business_date DATE                   — Açık iş günü (gece kapanışı ilerletir)
night_audit_time     TIME          null      — Otomatik kapanış saati (boşsa yalnız elle)
exchange_diff_transaction_code_id FK null    — Kur farkı kodu ‹F: 550 Kur Farki›
star_rating          TINYINT       null
rsone_business_id    BIGINT        null      — RS ONE businesses.id
is_active            BOOLEAN
timestamps, deleted_at
```

### users (Laravel) — Kullanıcılar
```
id, name, email UQ, password, phone null, locale (tr), is_active,
last_login_at null, rsone_user_id null, remember_token, timestamps
```

### pms_roles / pms_permissions / pms_role_permissions / pms_user_properties — Yetki
```
pms_roles:            id, code UQ (front_office, cashier, night_auditor, housekeeping, revenue, accounting, manager, admin), name
pms_permissions:      id, code UQ (folio.post, folio.reverse, folio.transfer, rate.override, reservation.cancel,
                      night_audit.run, cashier.close, ar.allocate, room.move, profile.merge, ...), name, group
pms_role_permissions: role_id FK, permission_id FK                         UQ(role_id, permission_id)
pms_user_properties:  id, user_id FK, property_id FK, role_id FK,
                      max_discount_pct DECIMAL(5,2) null, max_reversal_amount DECIMAL(14,2) null   — kişi bazlı sınır
                                                                            UQ(user_id, property_id, role_id)
```

### pms_settings — Ayarlar
```
id, property_id null (null = genel), key VARCHAR(100), value JSON, updated_by, timestamps   UQ(property_id, key)
```

### pms_business_dates — İş günleri
```
id
property_id          FK
business_date        DATE                    UQ(property_id, business_date)
status               VARCHAR(20)             — open / closing / closed
opened_at            TIMESTAMP
closed_at            TIMESTAMP     null
closed_by            FK users      null
night_audit_run_id   FK            null
```

### pms_currencies / pms_exchange_rates — Döviz
```
pms_currencies:      code CHAR(3) PK (ISO3), short_code VARCHAR(3) ‹F: ZCUR_SHORTDESC›, name, symbol,
                     decimals TINYINT ‹F: ZCUR_DECDIGITS›, is_active, sort ‹F: ZCUR_DISPLORDER›,
                     rate_period VARCHAR(10) — daily / monthly ‹F: ZCUR_MONTHLY›, legacy_id ‹F: ZCUR_ID›
pms_exchange_rates:  id, property_id FK, currency_code FK, business_date DATE ‹F: WDAT_DATE›,
                     rate_type VARCHAR(10) — day / month / year ‹F: EXCH_RATE_DAY/MONTH/YEAR›,
                     buy_rate, sell_rate, posting_rate DECIMAL(18,8)  — folyoda kullanılan kur,
                     exchange_fee_pct DECIMAL(5,2) null — Döviz bozdurma komisyonu ‹F: Exchange Rate Fee›,
                     max_exchange_amount DECIMAL(14,2) null — Tek işlemde azami bozdurma,
                     source VARCHAR(20) (manual / central_bank / fidelio), created_by, timestamps
                     UQ(property_id, currency_code, business_date, rate_type)
pms_exchange_rate_rules: base varsayılan forex_sell; round_decimals TINYINT null — otel kurunun ondalığı (kur × oran'dan sonra; boş = yuvarlama yok)
```

### pms_taxes — Vergiler
```
id, property_id FK, code VARCHAR(10), name,
calc_type            VARCHAR(20)             — percent / per_night / per_person_night
rate                 DECIMAL(8,4)  null      — Yüzde
amount               DECIMAL(14,2) null      — Sabit tutar (konaklama vergisi gibi)
is_inclusive         BOOLEAN                 — Fiyata dahil mi
logo_tax_code        VARCHAR(20)   null
valid_from, valid_to DATE          null
timestamps, deleted_at                       UQ(property_id, code)
```
> KKTC'deki güncel KDV ve konaklama vergisi oranları kurulumda girilecek; tasarım oranı sabitlemez.

### pms_number_sequences — Numara serileri
```
id, property_id FK,
type                 VARCHAR(30)             — invoice / credit_note / proforma / receipt / confirmation / folio / ar_invoice / cancellation
prefix               VARCHAR(10)   null
next_number          BIGINT
padding              TINYINT
reset_yearly         BOOLEAN
current_year         SMALLINT      null      UQ(property_id, type)
```
Numara alma: `SELECT … FOR UPDATE` ile, aynı işlem içinde; boşluk bırakmaz.
**Fatura (`invoice`) ve iade faturası (`credit_note`) serileri hiçbir zaman yıllık sıfırlanmaz** (SORU-10, otel kararı): `reset_yearly`
bu tiplerde yok sayılır; göç `2026_12_16_120000` işareti kapatır ve sayacı kesilmiş en büyük numaradan devam ettirir. Diğer seriler ayara göre
sıfırlanabilir (yıl iş gününden, HATA-39).

### pms_reason_codes — Gerekçe kodları
```
id, property_id FK,
category             VARCHAR(30)             — cancel / no_show / room_move / rate_override / posting_reversal /
                                               discount / outage / waive / complimentary / early_departure
code VARCHAR(10), name, requires_note BOOLEAN, is_active                UQ(property_id, category, code)
```

### pms_countries — Ülkeler
```
code CHAR(2) PK, iso3 CHAR(3), fidelio_code VARCHAR(3) ‹F: COUNTRY/NATION›, name_tr, name_en, nationality_tr,
kbs_code VARCHAR(10) null ‹F: UYRUK_KODU›, phone_prefix, legacy_id ‹F: XCOU_ID›
```

### pms_audit_logs — Denetim kaydı
```
id, property_id null, user_id null,
auditable_type VARCHAR(100), auditable_id BIGINT,
action               VARCHAR(30)             — created / updated / deleted / row_deleted / status_changed / reversed / printed / exported
old_values, new_values JSON null
source               VARCHAR(30) null        — manual / fidelio_import (toplu Fidelio aktarımı) / fidelio_sync (canlı eşitleme)
reason_code_id FK null, note VARCHAR(500) null,
business_date DATE null, ip VARCHAR(45), user_agent VARCHAR(255), created_at
IX(auditable_type, auditable_id), IX(property_id, created_at)
```

**Kaynak:** Fidelio aktarımının (`FidelioImporter`, dilim ve CSV) yazdığı kayıt `fidelio_import`, canlı eşitlemeninki `fidelio_sync` kaynaklıdır;
personel işlemi `manual`. Kaynağı `Audit::withSource` verir ve eşitleme kurallarını (`SyncContext`) gevşetmez. Kullanıcısız kayıtta
değişiklik kaydı ekranı kullanıcı yerine kaynağı yazar (*Fidelio aktarımı*); elle değişiklik araması (`ManualChanges`) yalnız `manual` kaydı sayar.

**Silinen satırın izi (`App\Support\Audit\DeletedRows`):** ekrandan silinen veri "silindi" kolonu taşımaz; silinmeden önce satırın bütün
kolonları `old_values`'a yazılır. Okuma (kilitli), iz ve silme tek işlemdedir; iz yazılamazsa silme de geri alınır (`Audit::recordOrFail`; öteki
kayıtlarda `Audit::record` asıl işlemi durdurmaz).

| İşlem | Ne zaman | `old_values` |
|---|---|---|
| `row_deleted` | var olan kaydın alt satırı (rezervasyonun notu, profilin adresi, bloğun kota gecesi …); tür ve no üst kaydındır | `{"tablo": [satır, …]}` |
| `deleted` | kaydın kendisi (oda, paket, politika, kayıp eşya …) | kaydın kolonları düz + alt satırlar `"tablo": [satır, …]` + bağı boşalan kayıtların no'ları |
| `updated`, `day_type_calendar`, `day_type_deleted`, `rate_restriction` / `overbooking` kaydı | toplu yazılan takvim | ezilen ve silinen günler `{"tablo": [satır, …]}` |
| `merged` (profil birleştirme, kalan profilde) | kalan profilde aynısı olduğu için silinen iletişim, belge, tercih, üyelik …; iki profil arasındaki bağlantı; toplanmadan önceki istatistikler | düşen profilin no'su ve adı + `"tablo": [satır, …]` |

- `Audit::SECRET` kolonları (parola, erişim anahtarı, garanti kartının token, marka, son dört hane, son kullanma, ad alanları) ize yazılmaz.
- Yeni bir silme eklenirken `DB::table(...)->delete()` yerine `DeletedRows::of` (alt satır) ya da `DeletedRows::record` (kaydın kendisi) kullanılır;
  veritabanının CASCADE ile sileceği alt tablolar da sorgu olarak, üst kayıttan önce verilir.
- `row_deleted` profili "RS PMS'te değişmiş" saymaz: Fidelio'dan yeniden okuma eskisi gibi sürer.
- Hesapla yeniden üretilen satırlar (konaklama geceleri, gün sonu istatistiği, eşitleme partisi) bu kuralın dışındadır. Silinen veriyi taşıyan
  kayıtlar (yukarıdaki işlemler) `delete_logs_after_days` temizliğinden muaftır (`DeletedRows::except`), süresiz kalır; öteki kayıtlar süresi dolunca silinir.
  Yeni bir silme işlemi adı eklenirse `DeletedRows::ACTIONS`'a da eklenir.

---

## B. Oda envanteri

### pms_buildings / pms_floors
```
pms_buildings: id, property_id FK, code, name, sort, timestamps, deleted_at          UQ(property_id, code)
pms_floors:    id, property_id FK, building_id FK null, code, name, sort, timestamps UQ(property_id, building_id, code)
```

### pms_room_classes — Oda sınıfları / otel segmenti (Standart, Suit, Villa) ‹F: YCAD›
```
id, property_id FK, code VARCHAR(10) ‹F: HOTELSEGMENT›, name ‹F: YCAD_LONGDESC›, sort, legacy_id ‹F: YCAD_ID›,
timestamps, deleted_at                                                               UQ(property_id, code)
```

### pms_room_types — Oda tipleri
```
id
property_id          FK
room_class_id        FK            null
code                 VARCHAR(10)             UQ(property_id, code) — DBL, TRP, SUI ‹F: YCAT_SHORTDESC›
name                 VARCHAR(100)                                     ‹F: YCAT_LONGDESC›
short_name           VARCHAR(30)   null
description          TEXT          null
default_adults       TINYINT                 — Fiyatın baz aldığı kişi sayısı
max_adults           TINYINT
max_children         TINYINT
max_occupancy        TINYINT
max_extra_beds       TINYINT
bed_type             VARCHAR(30)   null
size_m2              DECIMAL(6,2)  null
view                 VARCHAR(50)   null
color                CHAR(7)       null      — Oda planında renk
is_pseudo            BOOLEAN                 — Sanal (PM) oda tipi; satılmaz, envantere girmez ‹F: YCAT_NOTINAVL›
beds                 TINYINT                 — Oda başı yatak (yatak bazlı istatistik) ‹F: NOOFBEDS›
legacy_id            VARCHAR(50)   null      ‹F: YCAT_ID›
min_persons          SMALLINT      null      — Bilgi; davranışa etkisi yok ‹F: YCAT_MINNOOFPERSONS›
not_sold_alone       BOOLEAN       null      — Bilgi ‹F: YCAT_DONTSELLALONE›
is_suite             BOOLEAN       null      — Bilgi ‹F: YCAT_SUITE›
is_bookable_online   BOOLEAN
sort                 SMALLINT
is_active            BOOLEAN
timestamps, deleted_at
```

### pms_rooms — Odalar
```
id
property_id          FK
room_type_id         FK
building_id          FK            null
floor_id             FK            null
hk_section_id        FK            null      — Kat hizmetleri bölümü
number               VARCHAR(10)             UQ(property_id, number)
name                 VARCHAR(100)  null
description          VARCHAR(500)  null
max_occupancy        TINYINT       null      — Odaya özel sınır (boşsa tipten)
hk_credits           DECIMAL(4,1)            — Temizlik puanı (görev dağıtımı)
is_pseudo            BOOLEAN                 — PM / master / house odası
is_smoking           BOOLEAN
is_accessible        BOOLEAN
fo_status            VARCHAR(20)             — vacant / occupied        (önbellek, rezervasyondan türetilir)
hk_status            VARCHAR(20)             — clean / dirty / inspected / pickup
service_status       VARCHAR(20)             — in_service / out_of_order / out_of_service
current_reservation_id FK          null      — Şu an içerideki rezervasyon (önbellek)
hk_status_changed_at TIMESTAMP     null
hk_flag              VARCHAR(10)   null      — Fidelio kat işareti (NL / SO / NS / DBL); DND servis işaretine taşındı
service_flag         VARCHAR(5)    null      — Oda servis işareti (Suite8 MUR / DND): mur / dnd; kat durumundan bağımsız, en çok bir
service_flag_at      TIMESTAMP     null      — İşaretin son değiştiği an
service_flag_by      FK pms_users  null      — Değiştiren kullanıcı (API / sistemde boş)
service_flag_source  VARCHAR(20)   null      — user / api / interface / system
service_flag_source_name VARCHAR(100) null   — API istemcisinin / arayüzün adı
hk_reported_status   VARCHAR(10)   null      — Kat hizmetinin gördüğü (Discrepant Rooms): occupied / vacant
hk_reported_persons  TINYINT       null      — Kat hizmetinin saydığı kişi (dolu odada)
hk_reported_date     DATE          null      — Bildirimin iş günü (başka günün bildirimi uyuşmazlık üretmez)
hk_reported_at, hk_reported_by               — Ne zaman / kim girdi
sort                 SMALLINT
is_active            BOOLEAN
timestamps, deleted_at
IX(property_id, room_type_id), IX(property_id, hk_status)
```

### pms_room_features / pms_room_feature_room — Oda özellikleri
```
pms_room_features:     id, property_id FK, code, name (Deniz manzarası, Balkon, Küvet...)
pms_room_feature_room: room_id FK, room_feature_id FK      PK(room_id, room_feature_id)
```

### pms_room_connections — Bağlantılı odalar (QloApps)
```
id, room_id FK, connected_room_id FK, created_at          UQ(room_id, connected_room_id)  — iki yönlü kaydedilir
                                                          — B6: Ayarlar → Odalar oda kartında tanımlanır (RoomConnections)
```

### pms_room_outages — Arızalı / kullanım dışı odalar
```
id, property_id FK, room_id FK,
type                 VARCHAR(5)              — ooo (envanterden düşer) / oos (satılabilir, uyarı)
date_from            DATE
date_to              DATE                    — Hariç (çıkış mantığı)
reason_code_id       FK
note                 VARCHAR(500)  null
return_hk_status     VARCHAR(20)             — Bitince oda durumu (dirty / clean)
rsone_task_id        BIGINT        null      — RS ONE teknik servis kaydı
released_at, released_by           null
created_by, timestamps
IX(property_id, date_from, date_to)
```

### pms_media — Görseller
```
id, property_id FK, mediable_type, mediable_id, path, category, caption null, sort, timestamps
```

---

## C. Kodlar (Fidelio mantığı)

```
pms_market_groups:     id, property_id, code, name, sort                                  — Fidelio Main Market: AGENCY, CASINO, CORPORATE, INDIVIDUAL, FOREIGN MARKET, Other, HOUSE & COMP (App\Support\Defaults\MarketCodes)
pms_market_segments:   id, property_id, market_group_id FK, code VARCHAR(3), name, is_active, sort ‹F: MARKETCODE›
pms_source_codes:      id, property_id, code VARCHAR(3), name                              ‹F: SOURCECODE›
pms_channel_codes:     id, property_id, code VARCHAR(3), name,
                       type VARCHAR(20) — direct / phone / web / ota / gds / agency / walk_in / rsone ‹F: CHANNELCODE›
pms_reservation_types: id, property_id, code, name,
                       deducts_inventory BOOLEAN  — Envanterden düşer mi (opsiyon/kesin)
                       is_guaranteed BOOLEAN, requires_deposit BOOLEAN,
                       release_hour TIME null     — 18:00 rezervasyonu gibi
pms_vip_levels:        id, property_id, code VARCHAR(3), name, color                     ‹F: VIPCODE›
pms_special_requests:  id, property_id, category VARCHAR(30), code, name                  — Tercih ve istek listesi
```
Hepsinde: `timestamps, deleted_at`, `UQ(property_id, code)`.

---

## D. Profiller

### pms_profiles — Misafir, şirket, acente, kaynak, grup
```
id
property_id          FK            null      — null: tüm tesislerde ortak (zincir)
type                 VARCHAR(20)             — individual / company / travel_agent / source / group / vendor /
                                               meeting_planner / contact ‹F: PROFILE_INTERNALCATEGORY 1–6›
status               VARCHAR(20)             — active / inactive / terminated / merged / blacklisted ‹F: ACTIVE_STATUS›
title                VARCHAR(20)   null
salutation           VARCHAR(30)   null      — Adres hitabı ‹F: ADDRESSGREETING›
letter_greeting      VARCHAR(60)   null      — Mektup hitabı ‹F: LETTERGREETING›
first_name           VARCHAR(100)  null
middle_name          VARCHAR(100)  null
last_name            VARCHAR(100)  null      ‹F: NAME1 (bireysel)›
company_name         VARCHAR(200)  null      — Şirket / acente / grup adı
display_name         VARCHAR(250)            — Aramada kullanılan birleşik ad
gender               VARCHAR(10)   null
birth_date           DATE          null
birth_place          VARCHAR(100)  null
father_name          VARCHAR(60)   null      ‹F: BABAADI›
mother_name          VARCHAR(60)   null      ‹F: ANAADI›
marital_status       VARCHAR(20)   null      ‹F: MEDENIHALI›
occupation           VARCHAR(100)  null      ‹F: ISI›
nationality_code     CHAR(2)       null
language_code        CHAR(2)       null
vip_level_id         FK            null
tax_office           VARCHAR(100)  null
tax_number           VARCHAR(30)   null      — Şirket/acente vergi no
iata_code            VARCHAR(20)   null      — Acente
commission_pct       DECIMAL(5,2)  null      — Acente komisyonu
ar_account_id        FK            null      — Cari hesabı (şirket/acente)
default_rate_code_id FK            null
default_market_segment_id FK       null
default_source_code_id    FK       null
blacklist_reason     VARCHAR(500)  null
marketing_consent    BOOLEAN
marketing_consent_at TIMESTAMP     null
marketing_consent_source VARCHAR(30) null    — check_in / web / phone / rsone
photo_path           VARCHAR(500)  null
privacy_notice_at    TIMESTAMP     null      — Aydınlatma metni onayı
rsone_client_id      BIGINT        null      — RS ONE clients.id
merged_into_id       FK self       null      — Birleştirilen mükerrer kayıt ‹F: MERGEDTO_PROFILE_ID›
anonymized_at        TIMESTAMP     null      — KVKK anonimleştirme zamanı: aktarım, eşitleme, tarama, belge ekleme bir daha doldurmaz
merged_at            TIMESTAMP     null      ‹F: MERGETIME›
primary_contact_profile_id FK self null      — Şirketin ana irtibat kişisi ‹F: PRIMARY_CONTACT_ID›
wedding_date         DATE          null      ‹F: WEDDINGDAY›
no_mailing           BOOLEAN                 — Posta gönderilmez ‹F: NOMAILING›
no_emailing          BOOLEAN                 — E-posta gönderilmez ‹F: NOEMAILING›
store_private_data   BOOLEAN                 — Kişisel veri saklama izni ‹F: STOREPRIVATEDATA›
origin_hotel_name    VARCHAR(200)  null      — Profilin açıldığı otel ‹F: ORIGINATED_HOTEL_NAME›
origin_hotel_legacy_id VARCHAR(50) null      ‹F: ORIGINATED_HOTEL_ID›
legacy_global_id     VARCHAR(50)   null      — Fidelio merkezi profil no ‹F: PROFILE_GLOBALID›
legacy_created_by, legacy_updated_by VARCHAR(100) null — Fidelio kullanıcı adı
legacy_system, legacy_id           null
created_by, updated_by, timestamps, deleted_at
IX(property_id, type, display_name), IX(last_name, first_name), IX(tax_number), IX(rsone_client_id), IX(legacy_system, legacy_id)
FULLTEXT(display_name)
```

### Profil alt tabloları
```
pms_profile_addresses:      id, profile_id FK, type (home/business/billing), line1, line2 null, line3 null,
                            district null, city null, state null, postal_code null, country_code, is_primary
                            ‹F: STREET1–3, CITY, ZIPCODE, STATE_*, COUNTRY›
pms_profile_communications: id, profile_id FK, type (mobile/phone/email/fax/web), value,
                            value_normalized  — E.164 telefon / küçük harf e-posta (RS ONE eşleşmesi)
                            is_primary, marketing_allowed                          IX(value_normalized)
pms_profile_identities:     id, profile_id FK, document_type (kktc_id/tc_id/passport/id_card/driving_license),
                            document_number (düz, docs/27 §27.9), document_number_hash, serial_number null ‹F: KIMLIKSERINO›,
                            issuing_country, issue_place null,
                            registry JSON null  — Nüfus kaydı: il, ilçe, mahalle, cilt, aile sıra, sıra no ‹F: NUFUS*›
                            issue_date null, expiry_date null, file_path null (şifreli depolama),
                            verified_at null, verified_by null                     IX(document_number_hash)
                            (profil aramasında kimlik / pasaport no tam eşleşmeyle bu özetten aranır — EKSIK-51)
pms_profile_relations:      id, profile_id FK, related_profile_id FK, relation (employee_of/booker_for/family/spouse/child/assistant)
                            ‹F: PRO_ISV_IND_FAM_LINKS›
pms_profile_preferences:    id, profile_id FK, special_request_id FK, note null
pms_membership_types:       id, property_id, code VARCHAR(3) ‹F: SHORTDESC›, name ‹F: LONGDESC›,
                            role (ar_number/iata/vat/loyalty/corporate_id/other) ‹F: CARDROLE›
pms_profile_memberships:    id, profile_id FK, membership_type_id FK, number ‹F: CARDVALUE›, level null, valid_until null
pms_profile_negotiated_rates: id, profile_id FK, property_id FK, rate_code_id FK, valid_from null, valid_to null
                            (tarihler aynı kod için çakışamaz; "yalnız anlaşmalı" fiyat kodu rezervasyonda misafir / firma / acenta / kaynak anlaşmasıyla denetlenir — Parti 4)
pms_note_categories:        id, property_id, code, name, area (general/front_office/housekeeping/accounting/sales) ‹F: Note Categories›
pms_notes:                  id, property_id, notable_type, notable_id (profil / rezervasyon / blok / folyo / cari),
                            note_category_id FK, note TEXT, is_internal, show_on_check_in, created_by, timestamps
pms_profile_stats:          profile_id PK, first_stay_date, last_stay_date, stays, nights, room_revenue,
                            other_revenue, total_revenue, cancellations, no_shows, updated_at
                            — Gece kapanışında güncellenir; Fidelio geçmişi de buraya toplanır
```

---

## E. Fiyat ve müsaitlik

### pms_seasons / pms_season_dates
```
pms_seasons:      id, property_id, code, name, color, sort
pms_season_dates: id, season_id FK, date_from DATE, date_to DATE                     IX(date_from, date_to)
```

### pms_rate_categories — Fiyat kategorileri (BAR, Kurumsal, Acente, Paket)
```
id, property_id, code, name, sort
```

### pms_rate_codes — Fiyat kodları
```
id
property_id          FK
rate_category_id     FK            null
code                 VARCHAR(20)             UQ(property_id, code)
name                 VARCHAR(100)
description          TEXT          null
currency_code        CHAR(3)
package_id           FK            null      — Pansiyon (BB, HB, FB, AI)
package_nights       SMALLINT      null      — Sabit süreli paket (ör. 7 gece tatil paketi)
is_tax_inclusive     BOOLEAN
is_public            BOOLEAN                 — Çevrimiçi satışta görünür
is_negotiated        BOOLEAN                 — Yalnız anlaşmalı profillere
parent_rate_code_id  FK self       null      — Türetilmiş fiyat
derive_type          VARCHAR(10)   null      — percent / amount
derive_value         DECIMAL(14,2) null      — −10 (%10 indirim) gibi
rounding             VARCHAR(10)   null      — none / 1 / 5 / 10
room_transaction_code_id FK                  — Oda geliri işlem kodu
default_market_segment_id, default_source_code_id FK null
cancellation_policy_id, deposit_policy_id      FK null
early_late_policy_id BIGINT        null      — erken geliş / geç ayrılış politikası (dizinsiz)
min_los, max_los     SMALLINT      null
valid_from, valid_to DATE          null
is_active, sort, timestamps, deleted_at
```

### pms_rate_code_room_types — Fiyat kodunun sattığı oda tipleri
```
rate_code_id FK, room_type_id FK                                           PK(rate_code_id, room_type_id)
```

### pms_rate_amounts — Fiyat tablosu
```
id
rate_code_id         FK
room_type_id         FK
day_type_id          FK            null      — Gün tipine özel fiyat (hafta sonu, etkinlik günü) ‹F: Day Types›
date_from, date_to   DATE                    — Dahil
weekdays             TINYINT                 — Bit maskesi: Pzt=1 … Paz=64; 127 = her gün
price_1, price_2, price_3, price_4  DECIMAL(14,2) null — 1..4 yetişkin fiyatı (oda başı)
extra_adult          DECIMAL(14,2) null
child_band_1, child_band_2, child_band_3  DECIMAL(14,2) null — Yaş bandına göre çocuk fiyatı
extra_bed            DECIMAL(14,2) null
created_by, timestamps
IX(rate_code_id, room_type_id, date_from, date_to)
```
Çözüm kuralı: Tarihi kapsayan, haftanın gününe uyan **en dar** aralık; eşitse **en son eklenen**.
Türetilmiş fiyat kodunda tablo boşsa üst koddan hesaplanır.

### pms_child_age_bands
```
id, property_id, band TINYINT (1-3), age_from TINYINT, age_to TINYINT, name     UQ(property_id, band)
```
**Çocuk dağılımı** (`ChildCategories`, `Reservation::childBands()`): CA1–CA3 bu tablodan, Other CA (`child_other`; Türkçe arayüzde "Diğer çocuk") hiçbir kategoriye girmeyen çocuk.
Fidelio aktarımı da aynı kuralla yazar: `CHILDREN` kategorilerin toplamından büyükse fark Other CA'dır, toplam kategorilerin toplamıdır.
`children` dördünün toplamıdır ve geceye de yazılır. Kategorisi yazılmamış çocuk (toplam > kategoriler: eski kayıt, aktarım) Other CA sayılır.
- Fiyat: CA1–CA3 fiyat satırındaki kendi tutarıyla; dağılım değişince geceler yeniden fiyatlanır. Other CA'nın fiyat kodunda alanı yoktur, oda ücreti 0'dır.
  Kategoride "Free of charge" açıksa o kategorideki çocuk kişi sayısına girer ama ücretlenmez (`RateCalculator::freeBands`; yeni kayıt, kart,
  hızlı rezervasyon, fiyat sorgusu, Web API ve dolayısıyla no-show esası). Fiyat satırında o kategoriye tutar girilmişse ekranda
  "ücretsiz kategori, uygulanmaz" ipucu çıkar. Aktarılmış (Fidelio) gece tutarları yeniden fiyatlanmadığından değişmez.
  Kişi sayısına (kapasite, kahvaltı, raporlar) ve çocuk başına paket tutarlarına bütün çocuklar girer.
- Ekran: pasif kategori yalnız doluysa görünür. Doğum tarihi olan misafir / refakatçiden geliş tarihindeki yaşla, doğum tarihi yoksa
  refakatçiye elle yazılan yaşla (`pms_reservation_guests.age`) dağılım önerilir (18 ve üstü yetişkin; 18'den küçük ve kategorisi yoksa Other CA; yaşı
  bilinmeyen çocuklar yerinde kalır); "Uygula" alanları doldurur, kayıt F10 iledir.
- Yalnız `children` gönderen istek: sayı değişmediyse dağılım korunur, değiştiyse hepsi CA1.

### pms_packages / pms_package_elements — Pansiyon ve ek paketler
```
pms_packages:         id, property_id, code (BB/HB/FB/AI/SPA1), name,
                      type (board/addon), posting_rhythm (every_night/arrival/departure/once),
                      is_included_in_rate BOOLEAN   — Oda fiyatının içinden mi ayrılır
                      timestamps, deleted_at
pms_package_elements: id, package_id FK, transaction_code_id FK  — Kahvaltı geliri gibi
                      calc (per_room/per_person/per_adult/per_child), amount_adult, amount_child,
                      currency_code null            — Tutarların para birimi (Suite8 Packages → Currency, HATA-159); boş: fiyatın dövizi (eski elemanlar)
                      is_allowance BOOLEAN          — Hak; Simphony'de kullanıldıkça düşülür
                      outlet_id FK null             — Hakkın kullanılabileceği outlet (boşsa elemanın kodu)
                      allowance_unused              — forfeit (otelde kalır, Varsayılan (Suite8)) / credit (misafire alacak)
pms_reservation_allowances: id, property_id, reservation_id, folio_id, package_id, package_element_id, transaction_code_id, outlet_id,
                      posting_id UQ (hakkı veren gece kaydı), stay_date, amount, used, unused_action, status (open/settled/revoked),
                      settled_amount, settled_posting_id, settled_at
```
Gece kapanışında paketli oda ücreti: *oda geliri = gecelik fiyat − paket elemanları*; her eleman kendi işlem koduna ayrı kayıt.

**Yazma ritmi ve ek paketler (HATA-115, `PackagePosting`):** paket yalnız ritim gecesinde yazılır — `every_night` her gece, `arrival`
geliş gecesi, `departure` son gece (çıkıştan önceki gece; günübirlikte tek gece), `once` paket döneminin ilk gecesi (o paket
rezervasyona bir kez yazılmışsa tekrar yazılmaz). Ritim dışı gecede pansiyon payı 0'dır, gece fiyatının tamamı oda geliridir.
Fiyata dahil (`is_included_in_rate`) paket oda ücretinden düşülür; dahil olmayan paket ritim gecesinde ayrıca ücretlendirilir.
Ek paketler (`pms_reservation_packages`) rezervasyon kartının Packages sekmesinden (Alt+4) eklenir / kaldırılır: dönem konaklama
geceleri içinde, tutar adet × eleman tutarı; `amount_override` girilirse adet × elle tutar, paketin ilk elemanının koduna tek satır.
Kaldırılan ek paketin yazılmış geceleri folyoda kalır.

**Paket elemanının para birimi (HATA-159; Suite8 Setup Manual 8.9, Packages → Currency "currency in which the package should be posted"):**
yeni eleman otelin para birimindedir. Fiyat başka dövizdeyse tutar rezervasyonun sözleşme kuru gününün fiyat kodu kuruyla (`ContractExchangeRate`, docs/20 §14) çevrilir:
100 EUR gece, 500 TRY kahvaltı, kur 37 → 500 kahvaltı + 3.200 oda (toplam 3.700, döviz toplamı 100 EUR aynı). Eleman otel parasındaki kesin
tutarıyla, oda kalanla yazılır (`PackagePosting::baseAmounts`; gece kapanışı, ön fatura, proforma). Kur yoksa kapanış hiçbir oda ücreti yazmadan durur.
- **Var olan elemanlar:** `currency_code` boş kalır, anlamı değişmez (tutar fiyatın dövizinde). Ayarlar → Paketler, dövizli fiyat kodunda ya da
  yazılmamış dövizli gecede kullanılanları listeler; otel elemanda para birimini seçince yalnız yazılmamış geceler buna uyar. Yazılmış gece, folyo
  ve fatura değişmez. Fidelio'dan aktarılan gecenin `amount` / `package_amount` alanlarına dokunulmaz.
- **Uyarı:** dahil paket fiyata eşit ya da üstündeyse (oda geliri 0) kurulum ekranı fiyat kodunu (1 ve 2 yetişkin, `PackageRateCheck`), rezervasyon
  kaydı ve kartı geceleri gösterir (`PackagePosting::warnings`); kayıt engellenmez.

**Harcama hakkı (Suite8 allowance, `AllowanceService`):** `is_allowance` elemanı gece kapanışında normal paket satırı olarak (gelir
elemanın koduna) yazılır ve rezervasyona bir hak açılır (`pms_reservation_allowances`). Hak gecenin ertesi iş gününde kullanılır:
Simphony'den odaya yazılan çekin eşleşen satırları (eleman bir outlet'e bağlıysa o outlet'in bütün satırları, değilse elemanın
koduyla aynı kodlu satırlar) **netiyle** haktan düşer; karşılanan kısım aynı folyoya, çekin kodlarından biriyle eksi `kind = allowance`
kaydı olarak yazılır, aşan kısım misafire normal kalır. İndirim satırı çekin netini azaltır; çek iptali (eksi net) önce o çekte misafirin ödediği
kısmı azaltır, kalanı kullanılmış hakka geri verir (HATA-129, Suite8 çek bazında netleştirme; misafir payı = çekin önceki eşleşen satırları +
o çekteki hak kayıtları). Birden çok açık hak varsa en eski gece önce kullanılır, taşan kısım sonrakine geçer. Kullanılmayan kısım sonraki gece kapanışında
(oda ücretlerinden önce) ve çıkışta kapanır: `forfeit` kayıt yazmaz (gelir zaten yazılı; denetim `allowance_forfeited`), `credit`
misafire aynı kodla eksi kayıt (denetim `allowance_credited`). HATA-127: çıkışta alacak, kasa ve blok çıkışında çıkış işleminden önce ve
ayrı yazılır (`ReservationService::settleAllowances`); bakiye yüzünden reddedilen çıkış alacağı geri almaz, iletide misafire iade
edilecek tutar görünür; yeniden deneme ikinci alacak yazmaz (kapanan hak yeniden kapanmaz). İade yapılınca çıkış tamamlanır.
Ön faturalanan (advance bill) gecenin hakkı o gece gelmeden kullanılmaz. Elle (Simphony dışı) yazılan harcamalar haktan düşmez.

### pms_rate_restrictions — Günlük kısıtlar
```
id, property_id, rate_code_id FK null, room_type_id FK null, date DATE,
is_closed, closed_to_arrival, closed_to_departure BOOLEAN,
min_los, max_los, min_advance_days, max_advance_days SMALLINT null, updated_by, timestamps
UQ(property_id, rate_code_id, room_type_id, date)
```
Parti 6'da kullanılmaya başlandı (`RateRestrictionService`, docs/21). Ek indeks: `(property_id, date)`. Boş kapsamlı (NULL) satırlar benzersiz
indeksle engellenmediği için toplu giriş aynı kapsamda tek satır bırakır.

### pms_inventory_daily — Günlük müsaitlik (önbellek tablosu)
```
id, property_id, room_type_id FK, date DATE,
physical_rooms       SMALLINT                — Aktif oda sayısı
out_of_order         SMALLINT
sold_definite        SMALLINT                — Envanterden düşen rezervasyonlar (kesin / içeride; iş gününden önceki günlerde çıkış
                                               yapmış misafirin çıkış tarihinden önceki, iptal olmayan gecesi de — HATA-153; no-show sayılmaz.
                                               Bilinçli: iş günü ve sonrasında çıkmış misafirin gecesi sayılmaz; paralel dönemde RS iş günü
                                               Fidelio'nun gerisindeyken çıkış yapılırsa RS iş gününden sonraki kalınmış gece de satış sayılmaz)
sold_tentative       SMALLINT                — Opsiyonlar (envanterden düşmeyen)
block_remaining_definite  SMALLINT           — Kesin blokta kalan ‹F: DEFBLOCKS›
block_remaining_tentative SMALLINT           — Opsiyon blokta kalan ‹F: TENTBLOCKS›
overbooking_limit    SMALLINT
out_of_service       SMALLINT                — Bilgi (envanterden düşmez) ‹F: OOSROOMS›
available            SMALLINT                — physical − ooo − definite − block_remaining_definite
legacy_system        VARCHAR(20) null        — 'fidelio': geçmiş günü Fidelio tamamlama imleci yazdı (yeniden okumada güncellenir;
                                               müsaitlik yeniden hesabı RS PMS'in ilk kendi gününden önce oda / OOO / OOS sayısını
                                               korur, yalnız satış / blok kolonlarını yazar)
updated_at
UQ(property_id, room_type_id, date)
```
Rezervasyon/blok/arıza her değiştiğinde aynı işlem içinde güncellenir; Rezervasyon → Müsaitlik ekranındaki *Yeniden hesapla* (Alt+R) gösterilen aralığı kaynak tablolardan yeniden hesaplar (Fidelio tamamlamasının yazdığı geçmiş günün oda / OOO / OOS sayısı korunur, yalnız satış ve blok kolonları yeniden yazılır).

### pms_cancellation_policies / pms_deposit_policies
```
pms_cancellation_policies:      id, property_id, code, name, description
pms_cancellation_policy_rules:  id, policy_id FK, days_before_arrival SMALLINT, hour TIME null,
                                penalty_type (nights/percent/amount), penalty_value, applies_to_no_show BOOLEAN
pms_deposit_policies:           id, property_id, code, name
pms_deposit_policy_rules:       id, policy_id FK, due_type (on_booking/days_before_arrival), due_days,
                                amount_type (percent/nights/amount), amount_value
```

### pms_early_late_policies / pms_early_late_fees (docs/22)
```
pms_early_late_policies:        id, property_id, code, name, description, is_default, is_group_default, deleted_at   UQ(property_id, code)
pms_early_late_policy_rules:    id, policy_id FK, rule_type (early_arrival/late_departure), fee_basis (hours/default_hourly/flat), hours null,
                                amount_type (amount/percent/nights), amount_value, max_nights null
pms_early_late_fees:            id, property_id, reservation_id FK, type, posting_id FK, hours, amount, computed_hours, computed_amount,
                                policy_id, reason, posted_by, created_at      — ücret geçmişi (Fee history)
```

---

### pms_promotions / pms_reservation_night_promotions — Promosyonlar ‹F: PRO_ISV_PROMOTIONS›
```
pms_promotions:                   id, property_id, code VARCHAR(20), name,
                                  promo_code VARCHAR(30) null — Çevrimiçi indirim kodu, max_uses null, times_used,
                                  rule_code VARCHAR(20), rule_name, legacy_id (Fidelio kodunun tamamı),
                                  rule_type (free_nights/percent/amount)  — Suite8: 1 Aksiyon (gün indirimi), 2 Erken rezervasyon (%)
                                  value DECIMAL(14,2), stay_from, stay_to, booking_from, booking_to DATE null,
                                  min_nights SMALLINT null, is_active, timestamps, deleted_at
pms_reservation_night_promotions: id, reservation_night_id FK, promotion_id FK,
                                  amount DECIMAL(14,2), foreign_amount DECIMAL(14,2) null,
                                  rule_code VARCHAR(20) / rule_name / rule_type null — Fidelio satırında gecenin kuralı (kural başına ayrı satır)
                                  legacy_system VARCHAR(20) null — 'fidelio': tamamlama imleci yazdı (elle girilen satırda null)
                                  removed_at TIMESTAMP null — Fidelio'da artık yok (silinmez, toplama ve PROISV view'ına girmez; geri gelirse null)
                                  Paralel dönem: gecede RS PMS'in kendi satırı (legacy_system null) varsa gece toplamı ve
                                  pro_isv_promotions yalnız onu sayar; Fidelio satırı bilgi olarak "Fidelio kaydı"nda kalır. Yoksa Fidelio satırı sayılır
```

### pms_rebate_codes / pms_rebate_code_rules / pms_reservation_rebates — İndirim kuralları ‹F: ZRDF, Rebate›
Suite8'de *rebate*, rezervasyona bağlanan ve kayıt atılırken otomatik uygulanan indirim kuralıdır
(ör. konaklamada %10, yiyecek-içecekte %8, havuz girişi 3 kez ücretsiz).
```
pms_rebate_codes:       id, property_id, code VARCHAR(10) ‹F: ZRDF_SHORTDESC›, name ‹F: ZRDF_LONGDESC›,
                        barcode_prefix null, is_active, legacy_id, timestamps, deleted_at
pms_rebate_code_rules:  id, rebate_code_id FK, transaction_code_id FK null, transaction_code_group_id FK null,
                        type (percent/amount/free_count), value DECIMAL(14,2), max_count SMALLINT null,
                        discount_transaction_code_id FK null  — İndirimin yazılacağı kod (DISC …)
pms_reservation_rebates: id, reservation_id FK, rebate_code_id FK, apply_from (now/future_only),
                        used_count SMALLINT, created_by, timestamps
```
Uygulama: `RebateService` (parti 5) — harcama yazılınca `PostingService::charge` çağırır; ayrıntı docs/20 §5. `used_count`: ücretsiz adet
kuralında kullanılan hak (ters kayıtla geri verilir). Şema değişmedi.

## F. Rezervasyon

### pms_bookings — Çok odalı rezervasyon başlığı ‹F: PARTY›
```
id, property_id, booking_number UQ, name VARCHAR(60) null ‹F: PARTY_LONGDESC›, legacy_id ‹F: PARTY_ID›, booker_profile_id FK null, booker_name, booker_phone, booker_email,
source_code_id FK null, channel, external_reference null, notes TEXT null, created_by, timestamps
```

### pms_reservations — Rezervasyonlar (oda başına bir kayıt)
```
id
property_id          FK
booking_id           FK            null
confirmation_number  VARCHAR(20)             UQ(property_id, confirmation_number)
external_reference   VARCHAR(100)  null      — Acente voucher / OTA no ‹F: CRSRESNR›
web_reference        VARCHAR(100)  null      — Web sitesinin numarası (WEB:…), tesiste tekil: eşzamanlı tekrar istek ikinci rezervasyon açamaz
status               VARCHAR(20)             — inquiry / tentative / confirmed / waitlist / in_house /
                                               checked_out / cancelled / no_show
                                               ‹F: RESERVATIONSTATUS + CALCULATEDSTATUS 0–13›
reservation_type_id  FK
-- Kişiler
profile_id           FK                      — Ana misafir
company_profile_id   FK            null
agent_profile_id     FK            null
source_profile_id    FK            null
group_profile_id     FK            null
block_id             FK            null      — Allotman / grup bloğu
uses_block_rate      BOOLEAN def true        — Üye blok gece fiyatında mı; "Blok fiyatını uygula" işaretlenmeden bağlananda false
share_group_id       BIGINT        null      — Aynı odayı paylaşan rezervasyonlar ‹F: SHARENUMBER›
share_rate_mode      VARCHAR(10)   null      — Paylaşım fiyatı seçimi: boş = kendi fiyatı, split = bölüşülür, full = tam fiyat burada, zero = 0 (SORU-49)
share_rate_together  BOOLEAN def false        — Paylaşım fiyatı odadaki toplam kişiye göre hesaplandı (SORU-50; seçim yapıldığı andaki ayar)
share_role           VARCHAR(10)   null      — Paylaşım türü: boş = bağımsız (independent), master = asıl, slave = bağlı
booker_name          VARCHAR(150)  null      ‹F: BOOKER›
-- Tarih
arrival_date         DATE
departure_date       DATE
original_departure_date DATE                — İlk planlanan çıkış (erken çıkış/uzatma raporu) ‹F: ORIGINAL_DEPARTUREDATE›
planned_departure_date DATE          null      — Çıkış anındaki planlanan çıkış; çıkışı geri alma ve erken çıkış sayısı buna bakar (içerideyken boş)
nights               SMALLINT
sale_date            DATE          null      — Satış tarihi ‹F: SALEDATE›
eta, etd             TIME          null
checked_in_at, checked_out_at       TIMESTAMP null
checked_in_by, checked_out_by       FK users null
room_assigned_by     FK users      null
room_assigned_at     TIMESTAMP     null
check_in_business_date, check_out_business_date DATE null
option_date          DATE          null      — Opsiyon bitişi (tentative)
-- Oda
room_type_id         FK                      — Rezerve edilen tip
charge_room_type_id  FK                      — Ücretlendirilen tip (upgrade'de farklı)
room_id              FK            null
is_room_locked       BOOLEAN                 — Oda değiştirilemez
adults               TINYINT                 ‹F: NOOFADULTS›
children             TINYINT                 — Ücretli çocuk toplamı ‹F: CHILDREN›
free_children        TINYINT                 ‹F: FREECHILD›
child_band_1, child_band_2, child_band_3 TINYINT — Yaş bandına göre çocuk ‹F: CA1, CA2, CA3›
child_other          TINYINT                 ‹F: OTHERCA›
infants, extra_beds  TINYINT
child_ages           JSON          null
-- Fiyat
rate_code_id         FK
currency_code        CHAR(3)
is_rate_overridden   BOOLEAN
total_room_amount    DECIMAL(14,2)           — Önbellek (gecelik satırların toplamı)
total_package_amount DECIMAL(14,2)
is_complimentary, is_house_use BOOLEAN
-- Pazar
market_segment_id    FK
source_code_id       FK
channel_code_id      FK            null      ‹F: CHANNELCODE›
vip_level_id         FK            null
-- Garanti / ödeme
guarantee_type       VARCHAR(20)             — none / card / deposit / company / agent
payment_token_id     FK            null
deposit_required     DECIMAL(14,2)
deposit_due_date     DATE          null
room_charges_allowed BOOLEAN                 — Oda hesabına harcama (Simphony/RS ONE) yazılabilir mi
credit_limit         DECIMAL(14,2) null
payment_instructions VARCHAR(500)  null      ‹F: BILLINGINFO›
pos_discount_code    VARCHAR(30)   null      — Simphony'de misafire otomatik indirim ‹F: POSDISCOUNT›
-- İptal / no-show
cancellation_policy_id FK          null
early_late_policy_id BIGINT        null      — boş = fiyat kodununki, yoksa varsayılan (dizinsiz)
cancelled_at         TIMESTAMP     null
cancelled_by         FK            null
cancel_reason_code_id FK           null
cancellation_number  VARCHAR(20)   null
no_show_at           TIMESTAMP     null
no_show_fee_method   VARCHAR(10)   null      — Elle no-show'da ücret kararı (percent / amount / free / policy / kept); doluysa gece kapanışı ceza yazmaz (docs/22)
waitlist_priority    SMALLINT      null      — Bekleme listesi önceliği: 1 (en önce) – 9, boş = en sonda
waitlist_reason_code_id BIGINT     null      — Bekleme nedeni (pms_reason_codes, category = waitlist; yabancı anahtarsız, dizinsiz)
-- Diğer
is_walk_in, is_day_use BOOLEAN
queued_at            TIMESTAMP     null      — Oda bekleyen misafir (Queue Rooms)
billing_instruction_code_id FK     null      ‹F: Billing Instruction Codes›
vehicle_plate        VARCHAR(30)   null      ‹F: ARACPLAKANO›
guest_comments       TEXT          null      ‹F: REMARKS›
internal_notes       TEXT          null
legacy_system, legacy_id           null      ‹F: RESERVATION_ID›
legacy_created_by, legacy_updated_by VARCHAR(100) null
created_by, updated_by, timestamps
IX(property_id, arrival_date), IX(property_id, departure_date), IX(property_id, status),
IX(room_id, arrival_date), IX(profile_id), IX(block_id), IX(company_profile_id), IX(agent_profile_id)
```

### pms_reservation_nights — Gecelik satırlar (fiyat, tip, oda)
```
id
reservation_id       FK
property_id          FK
stay_date            DATE                    UQ(reservation_id, stay_date)
room_type_id         FK                      ‹F: ROOMTYPE›
charge_room_type_id  FK                      — Ücretlendirilen tip ‹F: RATEROOMTYPE›
room_id              FK            null      — Konaklama içinde oda değişirse geceye göre ‹F: ROOMNUMBER›
rate_code_id         FK                      ‹F: RATECODE›
adults, children, free_children, child_band_1, child_band_2, child_band_3, child_other TINYINT
amount               DECIMAL(14,2)           — Brüt gece fiyatı (paket dahil) ‹F: RATECODEAMOUNT›
net_amount           DECIMAL(14,2)           — Vergisiz ‹F: NETRATECODEAMOUNT›
package_amount       DECIMAL(14,2)           ‹F: PACKAGEAMOUNT›
package_foreign_amount DECIMAL(14,2) null   ‹F: PACKAGEFOREIGNAMOUNT›
package_included_amount DECIMAL(14,2)        — Fiyata dahil paket kısmı ‹F: PACKAGEAMOUNT_INCLUDED›
package_included_foreign_amount DECIMAL(14,2) null ‹F: PACKAGEFOREIGNAMOUNT_INCLUDED›
manual_amount        DECIMAL(14,2) null      — Elle girilen fiyat ‹F: RATEMANUAL›
manual_foreign_amount DECIMAL(14,2) null     ‹F: FOREIGNRATEMANUAL›
currency_code        CHAR(3)                 ‹F: CURRENCY›
exchange_rate        DECIMAL(18,8) null      ‹F: EXCHANGERATE›
foreign_amount       DECIMAL(14,2) null      ‹F: FOREIGNRATECODEAMOUNT›
foreign_net_amount   DECIMAL(14,2) null      ‹F: FOREIGNNETRATECODEAMOUNT›
is_complimentary, is_house_use BOOLEAN       ‹F: CH›
is_overridden        BOOLEAN
override_reason_code_id FK         null
override_source      VARCHAR(10) null       — HATA-95: card (kart elle fiyatı) / night (gece fiyatı sekmesi) / board (Multiboard farkı) / fixed (sabit fiyat uzatması) / legacy (eski PMS, aktarım, eski nedensiz kayıt)
market_segment_id    FK
status               VARCHAR(20)             — expected / posted / cancelled
posted_posting_id    FK            null      — Gece kapanışında oluşan kayıt
legacy_id            VARCHAR(50)   null      ‹F: DETAIL_ID›
IX(property_id, stay_date)
```
Fiyat, müsaitlik ve istatistik bu tablodan okunur (OCA/pms `reservation_line`, Kamra `reservation_night_rate`).

**Oda çakışması (HATA-114, Suite8):** odası atanmış rezervasyonun (içerideki dahil, ön faturalı ya da değil) tarihi uzatılır / kaydırılırsa
yeni gecelerde oda başka (paylaşım dışı) etkin rezervasyonda mı denetlenir; öyleyse işlem "Oda X, tarih gecesi başka rezervasyonda (no)"
iletisiyle reddedilir — önce bu ya da diğer rezervasyonun odası değiştirilir. Eski PMS eşitlemesi (kaynak ana) denetlenmez.

**Rezervasyon ve oda kuralları (denetim, Geliştirici 4).** Kurallar `ReservationService` içindedir; kart, Room Rack, blok ve API aynı denetimden geçer.

- **Kilit sırası:** rezervasyon(lar; paylaşım grubu dahil) → oda(lar) → oda tipi (`AvailabilityService`) → blok kotası / geceler → vardiya → folyo
  → otel satırı, her adımda id sırasıyla. Oda değiştirmeyen yollar (folyo kaydı, fatura, sabit ücret, paket) yalnız rezervasyonu kilitler:
  `ReservationLock::rows`. Folyo kaydı kilitlenmede en çok üç kez baştan denenir (`PostingService::ATTEMPTS`).
  `ReservationService::lockForWrite` işlemin başında çağrılır; `RoomLock::rooms` yalnız oda kilitler. Oda atama ve arıza (OOO) kaydı aynı oda
  satırını kilitler, ikisi birden aynı geceye yazılamaz. Yeni bir yazma yolu bu sırayı bozmamalıdır (deadlock).
- **Geçmiş tarih:** geliş iş gününden önce olamaz (yeni kayıt ve geliş değişikliği). İçerideki misafirin çıkışı iş gününden önce olamaz, bugün
  olabilir. Yalnız eski PMS eşitlemesi `allowPast: true` ile muaftır; toplu aktarım satırları doğrudan yazar. Gelişi geçmiş eski kayıt
  gelişi değişmeden düzenlenebilir.
- **Arızalı oda:** uzatılan gecede oda OOO ise işlem reddedilir (gece kapanışının bir gece uzatması dahil: kapanış durur, oda değiştirilir ya da
  arıza kaldırılır).
- **Çıkışı geri alma:** `planned_departure_date` geri gelir, iptal edilen geceler odasıyla açılır. Oda başka rezervasyona verilmiş ya da
  arızalıysa geri alınamaz. Erken çıkışta toplam yalnız kalınan geceleri içerir.
- **Girişi geri alma:** rezervasyon girişten önceki durumuna (kesin / opsiyon) döner. Oda, seçilen kat durumunu alır (`UndoRoomStatus`);
  hazır değer `pms_room_status_logs`'taki son `check_in` satırının `from_value`'su. Satırın saati odanın `hk_status_changed_at`'i ve
  rezervasyonun `checked_in_at`'iyle (paylaşımda, bu misafir içerideyken girişi geri alınan ilk paylaşanınkiyle) aynı değilse durum sonradan
  değişmiştir, bugünkü durum kalır. Değişiklik `undo_check_in` kaynağıyla günlüğe, `undo_check_in_room_status` olarak değişiklik kaydına
  yazılır. Odada içeride başka misafir varsa ve eşitlemede değişmez.
- **Paylaşım:** farklı odalarda içerideki misafirler paylaşamaz. Paylaşımdan ayrılan bir oda daha tutar: müsaitlik denetlenir, yetkili "yine de"
  ile geçer. Paylaşımlı oda Kat Hizmetleri, House Status ve Room Rack özetinde bir oda sayılır.
- **Paylaşım fiyatı (SORU-49) — Varsayılan (Suite8, Reservation Manual 8.9, Display Shares):** varsayılan her kaydın kendi fiyatıdır; paylaşma
  hiçbir fiyatı değiştirmez. `share_rate_mode` seçilirse: *split* (Spread Price) kaydın kendi hesaplanan fiyatı ÷ o gece odayı paylaşan kayıt
  sayısı; *full* / *zero* (Full Price) bir kayıt tam fiyatını öder, diğerleri 0. Kural `App\Domain\Reservations\Support\ShareRate`, hesap
  `buildNights` içinde:
  - Yalnız odanın gerçekten paylaşıldığı gecelere uygulanır; odada tek kalınan gece tam fiyattır. Artan kuruşlar küçük numaralı kayda yazılır.
  - Kişi sayısı, fiyat kodu ya da oda tipi değişince pay yeniden hesaplanır. Promosyon paydan sonra düşülür. Fiyata dahil pansiyon payı gece
    tutarını aşamaz (0 fiyatlı kayıtta 0).
  - Uzama, kısalma, erken çıkış, iptal, no-show ve geri almada diğer paylaşanların yalnız **değişen** geceleri yenilenir; ayrılmada iki taraf
    da kendi fiyatına döner. Tam fiyatı ödeyen odada yoksa kalanların küçük numaralısı öder.
  - Yazılmış, iş gününden önceki ve elle fiyatlı geceye dokunulmaz. Değişen tutarlar `share_price_changed` denetim kaydındadır.
  - Fidelio'dan aktarılan paylaşımda (`pms_legacy_share_numbers`) seçim yapılamaz; gece tutarları Fidelio'daki gibi kalır. RS PMS'te yapılan
    seçim elle fiyat değişikliği sayılır, paralel dönemde eşitleme ezmez.
  - **Toplam kişiye göre fiyat (SORU-50) — Varsayılan (Suite8, *Calculate Share Price Together*, Reservation Manual s. 110–112): kapalı.** Ayarlar →
    Rezervasyon seçenekleri (`calculate_share_price_together`). Açıkken odanın fiyatı odadaki toplam kişinin (yetişkin + çocuk + ek yatak)
    fiyatıdır: *split* bunu kişi başına böler, kayıt kendi kişi sayısı kadarını öder (3 kişi 200 → 2 kişilik kayıt 133,33, 1 kişilik 66,67);
    *full*'de ödeyen kayıt tamamını öder. Ücretsiz çocuk kategorisi pay ödemez. Her kayıt kendi fiyat kodu, oda tipi ve döviziyle hesaplanır.
    Dahil pansiyon yine kaydın kendi kişileriyledir (paket iki kez sayılmaz). Kişi sayısı değişince diğer paylaşanların payı da yenilenir;
    ayar kapalıyken pay kaydın kendi fiyatından olduğu için diğerleri değişmez. Ayar seçim yapılırken okunur ve grupta kalır
    (`share_rate_together`): sonradan değiştirmek var olan paylaşımı yeniden hesaplamaz, kartta *Fiyatı uygula* ile yenilenir. "Her kayıt
    kendi fiyatı" seçimi ayardan etkilenmez.
  - **Çift fiyatı eşit bölmek — Varsayılan (Suite8, Reservation Manual s. 233, 240–241):** bir kayda 2, öbürüne **0 yetişkin**, sonra *split*.
    Paylaşımdaki 0 yetişkinli kaydın hesap fiyatı 0'dır (yalnız çocuk kategorisi / ek yatak tutarı; blok gece fiyatı ona yazılmaz). *split*'te payını
    odayı ödeyen yetişkinli kayıtların fiyatından alır: 2 + 0 yetişkin, çift fiyat 150 → 75 + 75. Ödeyen birden çoksa fiyatlarının ortalaması
    bölünür, 0 yetişkinlinin çocuk tutarı odaya eklenir; 0 yetişkinli kayıt eklenince oda toplamı değişmez. *full* 0 yetişkinli kayıtta
    seçilirse odanın fiyatını o öder. Ödeyenin kişi sayısı, fiyat kodu ya da blok fiyatı değişince öbürünün payı yenilenir
    (`ReservationService::shareBase`). Ödeyenlerin gecesi elle fiyatlıysa *split* seçilirken girilen toplam eşit bölünür (200 → 100 + 100) ve elle
    fiyat olarak kalır; yeniden uygulamak toplamı değiştirmez. Yetişkinli kayıtlar arasında (2 + 1 gibi) kural değişmedi: her kaydın
    kendi fiyatı ÷ kayıt sayısı. *Calculate Share Price Together* açıkken 0 kişilik kayıt 0 öder, oda toplamı yine aynıdır.
  - **0 yetişkin yalnız paylaşımda** ve odada en az bir yetişkinli açık kayıt varken girilir; tek başına kalacaksa paylaşımdan çıkarma reddedilir.
    Öbür kayıt iptal olur, kısalır ya da çıkarsa yetişkinsiz (0 fiyatlı) geceler için uyarı verilir. Doluluk (oda 1), kişi, geceleme, kahvaltı ve kişi
    başına paket gecenin kişi alanından gelir: 2 + 0 = 2 kişi. Oda başına (flat) paket Suite8'deki gibi her kayda ayrı yazılır.
- **Bağımsız ve Master / Slave paylaşım — Varsayılan (Suite8, s. 233–243): bağımsız.** Var olan ve Fidelio'dan aktarılan paylaşımlar bağımsızdır.
  Paylaştırırken *Asıl kayıt bu olsun* işaretlenirse o kayıt `master`, diğerleri `slave` olur; master / slave gruba sonradan katılan slave olur.
  - Slave'in bütün harcamaları (gece kapanışı dahil) master'ın 1. penceresine gider: `pms_routing_rules.is_share` talimatı kendiliğinden
    kurulur. Elle girilen talimat önce gelir. Master çıkmış ya da iptalse harcama slave'de kalır. Yazılmış kayıtlar taşınmaz.
  - Geliş / çıkış değişikliği sorulmadan bütün paylaşanlara uygulanır (değişen uç aynı tarih olur; içeridekinin gelişi değişmez). Eşitleme ve
    gece kapanışının otomatik uzatması uygulatmaz.
  - Giriş ayrıdır; birinin girişinden sonra odadaki diğerlerinin girişi sorulur. Çıkış ve iptal her kayıtta ayrıdır.
  - Kartta *Asıl kayıt yap* / *Bağımsız paylaşım* ile iki yöne çevrilir. Master ayrılırsa ya da tek kayıt kalırsa bağımsıza döner.
- **Yeni rezervasyonla paylaş (Suite8 Share with new reservation, s. 234; `ReservationService::shareWithNew`):** asıl kaydın kopyası başka misafirle
  açılır ve aynı işlemde paylaştırılır; bir adım olmazsa (yeni profil dahil) hiçbiri yazılmaz.
  - Kopyalanır: tarih (içeridekinde bugünden çıkışa), oda, oda tipi, fiyat oda tipi, fiyat kodu, durum (içerideki → kesin), opsiyon tarihi, blok,
    rezervasyon tipi, pazar / kaynak / kanal, firma / acenta / kaynak / grup profili, garanti türü, oda hesabına yazma izni.
    Kılavuz yalnız "a copy of the original reservation is created" der (Reservations.txt 7605), alan listesi vermez; bu yüzden ücretsiz / otel
    kullanımı ve kur yenileme ayarı da kopyalanır.
  - Ekranda işaretli gelir (yalnız asıl kayıtta olanlar): elle fiyat, promosyon, paketler (gecelerin pansiyonu dahil), sabit ücretler. Bunlar iki
    kayıtta da ücretlenir. Paket ve sabit ücret kalan gecelere kısalır; geçmişte bir kez yazılmış olan (once, arrival) geçmez. Elle fiyat 0
    yetişkinli kopyaya (fiyat 0, kılavuz 7585) ve paylaşım fiyatı seçilmiş odaya geçmez, `reservations.rate_override` ister. Promosyon yeni
    kayıttaki gibi denetlenir ve sayılır; uymuyorsa kayıt açılmaz, işareti kaldırılır. Çocuk ve ek yatak işaretsiz gelir (kişi iki kez sayılmasın).
  - Kopyalanmaz: kredi kartı ve notlar (kılavuzun Add On istisnası, Reservations.txt 3938–3942), depozito, kredi limiti, ek misafir.
    Fiyat kodunun depozito politikası varsa her yeni kayıttaki gibi kendi tutarından talep açar.
  - Kopya paylaşım grubunda doğar: overbooking, blok kotası ve müsaitlik ikinci oda saymaz; dolu ya da fazla satılmış gecede de açılır. Fiyat kodunun
    satış kuralları yeniden denetlenmez (oda o kodla zaten satılmıştır). Bekleme listesindeki kayıt da kopyalanır; günübirlik kayıt kopyalanmaz.
  - Dövizli kayıtta kopyanın sözleşme kuru her yeni kayıttaki gibi kayıt gününün kurudur ve kendi girişinde yenilenir; içerideki asıl kaydın kuru değişmez.
    Bölüşülen fiyat dövizde bölünür (100 EUR → 50 + 50), her pay kendi kaydının kuruyla yazılır. Paylaşanların dövizi farklıysa fiyat iki kaydın kendi
    sözleşme kurlarıyla çevrilir (`ContractExchangeRate`), günün kuruyla değil.
  - Çift tıklama: ekran, açıldığı andaki paylaşım grubunu gönderir; asıl kayıt kilitliyken grup değişmişse aynı kullanıcının aynı misafirle açtığı
    kayda dönülür, başka değişiklikte ekran yeniden açtırılır.
  - **Dahil paketle birlikte (HATA-159):** her kayıt kendi kahvaltısını payından öder; pay kahvaltının altındaysa kahvaltı paya oranlanır (HATA-93),
    sıfır fiyatlı kayıtta paket satırı ve oranlama kaydı yazılmaz (paket, tam ödeyenin kendi kişi sayısıyladır). Elle fiyatın alt sınırı paketin
    gerçek değeridir, kırpılmış pay değil. Pay gecenin dövizinde kuruşu kuruşuna bölünür; otel parasına her folyo kendi tutarıyla çevrilir
    (kesirli kurda folyoların toplamı tek odanın karşılığından en çok paylaşan başına yarım kuruş ayrılabilir).
- **Gece kapanışında no-show:** gelişi kapanan gün **ya da daha önce** olan kesin / opsiyon rezervasyon. Oda, geceler, blok kotası ve bekleyen
  depozito talebi birlikte kapanır. No-show cezası yalnız gelişi kapanan gün olana yazılır. İptal / no-show cezasında gösterilen, elle
  yazılan ve denetim kaydına geçen tutar vergi dahildir ve folyoya aynen yazılır (gece tutarları vergi dahildir: ceza kodu "vergi hariç" olsa da vergi ikinci kez eklenmez, tutar net + KDV olarak ayrışır; HATA-145.
  Gece kapanışının no-show cezası, Web API iptali, iptal penceresi ve elle ceza aynı yoldan; sabit tutarlı kuralda tutar vergi dahildir). Gelişi geçmiş no-show raporlarda (No-Show Report,
  günlük istatistik) kapanan günde değil, **kendi geliş tarihinde** görünür. Adım sürerken iptal edilen ya da giriş yapan rezervasyon atlanır.
- **Pazar segmenti** kartta değişince gelmemiş gecelere de geçer; yazılmış geceler değişmez.
- **Her gün tekrarlanan ikram** gün başına teslim edilir: `pms_reservation_amenity_deliveries` (ikram + gün tekil). İptal kalan günleri kapatır.

### Rezervasyon alt tabloları
```
pms_reservation_guests:     id, reservation_id FK, profile_id FK, role (primary/sharer/accompanying/child) ‹F: MULTIGUEST›,
                            age TINYINT null, checked_in_at null, checked_out_at null
                            — Kimlik bildirimi her kişi için ayrı
                            — Kartta Profiller (Alt+3) → Beraberindeki misafirler: ekle (var olan kişi profili ya da yeni profil: ad, uyruk, doğum
                              tarihi, kimlik — numara `pms_profile_identities`), çıkar (emniyet bildirimi varsa engellenir); rol accompanying / child
                              ve yaş. İçerideki rezervasyona eklenen kişi girişli; giriş / çıkış ve geri alınmaları zamanları günceller
                              (`ReservationGuestService::stamp`). Sicil kartı, içerideki misafirler raporu, Simphony ad sorgusu, PROISV listeleri.
pms_reservation_packages:   id, reservation_id FK, package_id FK, quantity, date_from, date_to, amount_override null,
                            currency_code null (elle tutarın para birimi; boş: gecenin dövizi)
pms_reservation_status_logs: id, reservation_id FK, from_status, to_status, reason_code_id null, note null,
                            business_date, user_id, created_at
pms_reservation_room_moves: id, reservation_id FK, from_room_id, to_room_id, business_date,
                            reason_code_id, rate_changed BOOLEAN, user_id, created_at
pms_fixed_charges:          id, reservation_id FK, transaction_code_id FK, description, quantity, amount, currency_code (boş = otel parası),
                            frequency (once/daily/weekly/arrival/departure), date_from, date_to,
                            folio_window TINYINT, last_posted_date null
pms_deposit_requests:       id, reservation_id FK, deposit_rule_id FK null (pms_deposit_policy_rules, SET NULL),
                            due_date, amount, paid_amount (HATA-87: ödenen kısım; ödendi = paid_amount ≥ amount),
                            currency_code, status (pending/paid/cancelled), paid_posting_id FK null (son ödeme)
                            — deposit_rule_id dolu = depozito politikasından açıldı (SORU-19, docs/22); boş = elle
pms_payment_tokens:         id, profile_id FK null, reservation_id FK null, provider, token (şifreli),
                            brand, last4 CHAR(4), expiry_month, expiry_year, holder_name
                            — Kart numarası ve CVV ASLA saklanmaz
```

### pms_traces — İzler (departmanlara tarihli not/görev)
```
id, property_id, traceable_type, traceable_id,
department (front_office/housekeeping/concierge/fnb/accounting/spa/maintenance),
trace_date DATE, trace_time TIME null, message VARCHAR(1000),
is_resolved, resolved_by null, resolved_at null, created_by, timestamps
IX(property_id, department, trace_date, is_resolved)
```

### pms_alerts — Uyarılar (girişte/çıkışta açılır)
```
id, alertable_type, alertable_id, area (check_in/check_out/reservation/any), message, is_active, created_by, timestamps
```

### pms_blocks / pms_block_inventory — Grup ve allotman
```
pms_blocks:          id, property_id, code UQ ‹F: BLOCK_NAME›, name, type (allotment/group), legacy_id ‹F: BLOCK_ID›,
                     status (inquiry/tentative/definite/cancelled),
                     profile_id FK (acente/şirket), group_profile_id FK null,
                     start_date, end_date, release_days SMALLINT, cutoff_date DATE null,
                     rate_code_id FK, market_segment_id FK, source_code_id FK,
                     deducts_inventory BOOLEAN, rooming_list_due DATE null, contract_number null,
                     master_reservation_id FK null — Grup ana rezervasyonu (ortak masraflar), attrition_pct DECIMAL(5,2) null —
                     cezasız düşülebilecek oda oranı, deposit_due_date DATE null,
                     nationality_code CHAR(2) null — grubun uyruğu (Groups Nationality Handling; yabancı anahtarsız, dizinsiz),
                     include_in_meal_plan BOOLEAN default false — öğün planına ekle (Add to mealplan),
                     notes TEXT null, created_by, timestamps, deleted_at
pms_block_inventory: id, block_id FK, room_type_id FK, date DATE,
                     allotted SMALLINT, picked_up SMALLINT (önbellek), released SMALLINT,
                     rate_override DECIMAL(14,2) null                  UQ(block_id, room_type_id, date)
```

Kurallar (Suite8 davranışı):
- **Alınan (picked_up)** üyenin her değişikliğinde hemen yeniden sayılır: iptal, no-show, tarih değişikliği / kısaltma, oda tipi değişikliği,
  geri alma (reinstate), erken çıkış, paylaşım. Odayı paylaşan üyeler **bir oda** sayılır; dolu kotada paylaşımdan ayrılma reddedilir. Bırakılan oda **bloğa döner**, genel müsaitliğe değil (kalan kota artar).
- **Blok ekranı alanları:** isim listesi son tarihi (rooming_list_due; geçmişse kırmızı), depozito son tarihi (deposit_due_date),
  attrition % (cezasız düşülebilecek oda oranı, 0–100; şimdilik bilgi amaçlı). Gece gece kotada **gece fiyatı** (rate_override):
  doluysa üyenin o gecesi fiyat kodu yerine bu fiyatla yazılır (elle fiyat sayılmaz, promosyon uygulanmaz); boş = fiyat kodu.
  Değiştirilen gece fiyatı yeni alınan ya da yeniden fiyatlanan gecelere uygulanır, var olan üyelerin gecelerini kendiliğinden değiştirmez.
- **Kapasite (otel kararı):** müsaitlikten düşen kesin blokta bir gecede bir oda tipi için tutulan oda (kota − bırakılan), otelin satılabilir odasını
  (`available` + overbooking sınırı, bloğun kendi odası hariç) aşarsa `reservations.overbooking` yetkisi olan gerekçe yazarak onaylar
  (`pms_audit_logs`: block / `overbooking_approved`, geceler + gerekçe); yetkisi olmayan ya da gerekçesiz kayıt reddedilir. Yeni blok, kesine çevirme,
  tarih / sayı düzenleme ve gece gece kota aynı denetimden geçer; oda tipi kilidi altında, müsaitlik yenilendikten sonra. Yalnız iş gününden sonraki
  ve bu kayıtta artan geceler denetlenir (onaylı aşım yeniden sorulmaz). Opsiyon blokta yalnız uyarı. Kesin bloktan alımda oda zaten ayrılmıştır:
  kapasite yeniden denetlenmez, kalan kota denetlenir.
- **Blok durumu yalnız elle değişir — Varsayılan (Suite8):** grup girişi / çıkışı durumu değiştirmez (kılavuz: *Change Status*). Yeni blok yalnız
  `pms_block_statuses.can_start` açık durumla başlar (*Can Start?*; başlangıçta DEF kapalı, Kod tabloları'ndan açılır). İkisi de ekranda yazar.
- **Kotadan alım** blok satırı kilitlenerek yapılır; kalan kilit altında sayılır, eşzamanlı iki alım kotayı aşamaz.
- **Alınan kotayı aşamaz (HATA-107, Varsayılan (Suite8): reddedilir):** kotayı alınanın altına indirmek (başlık ya da gece gece),
  kotadan yeni alım, üyenin oda tipini dolu kotaya taşımak ve paylaşımdan ayrılan üyenin ikinci odası iletiyle reddedilir; işlem geri
  alınır. Aşılmış kota artırılabilir. Kalan hesapları (müsaitlik, blok özeti, bırakma) eski veride alınan > kota olsa da eksiye düşmez (MariaDB unsigned).
- **Üyenin geri alınması kotayı aşarsa uyarır, kaydeder (2.1, SORU-42 kuralı, tek yer `ReservationService::recountStay` →
  `BlockService::recountStay`):** iptal ya da no-show üyeyi geri almak (reinstate: dönen bütün geceler "eklenen" sayılır) ve erken çıkışı
  aynı gün geri almak (geri gelen geceler) reddedilmez. Eklenen gecede kota yetmezse alınan kotayı aşar, gece blok tarihinin dışındaysa
  kotaya yazılmaz; ikisinde de sarı uyarı çıkar. Kota sayısı kendiliğinden artmaz, sonraki ilgisiz değişiklik yeniden uyarmaz. Otel toplamı
  overbooking kuralıyla ayrıca denetlenir (değişmedi: otelde yer yoksa reddedilir, yetkili "yine de" ile geçer).
- **Bloğa bağla / bloktan çıkar (var olan rezervasyon, kartta "Blok" satırı, `BlockService::attach` / `detach`, yetki `reservations.edit`):**
  - Listelenen bloklar: iptal olmayan, durum kodu alıma açık, tarihleri konaklamayı kapsayan ve oda tipinin her gecesinde kota satırı olan.
    Opsiyon, kesin ve içerideki rezervasyon bağlanır; bekleme listesi ve günübirlik bağlanamaz. Başka bloktaki önce oradan çıkarılır.
  - Oda kotadan düşer (alınan artar). **Kota yetmezse uyarır, kaydeder** (SORU-36 gibi); kota sayısı kendiliğinden artmaz, alınan kotayı aşar.
    Kotadan alım ve üyenin sonraki oda tipi değişikliği yukarıdaki HATA-107 kuralında kalır. İleti gerçekte olanı söyler: odayı
    paylaşan rezervasyon zaten bloktaysa "kota değişmedi", kota kısmen yetiyorsa düşen gece sayısı.
  - **Üyenin tarihi değişince (SORU-42, HATA-149, otel kararı):** eklenen gecede kota yetmezse ya da gece blok tarihinin dışındaysa sarı
    uyarı, kayıt yapılır. Blok dışı gece kotaya yazılmaz. Otel toplamı overbooking kuralıyla ayrıca denetlenir. Blok düzenlemede yalnız
    tarihi daraltmak üyeyi dışarıda bırakıyorsa reddedilir; tarih dışı üye öteki düzenlemeleri (ör. TEN → DEF) durdurmaz. Kesinleşen
    üyenin blok dışı ya da kotayı aşan gecesi otelde yer yoksa bloğun kapasite onayına girer.
  - Fiyat kodu, geceler, pazar ve acenta değişmez. *Blok fiyatını uygula* işaretlenirse rezervasyon bloğun fiyat koduna geçer, gelmemiş geceler
    blok gece fiyatıyla yeniden fiyatlanır (elle fiyatlı gece kalır). İşaretlenmezse sonraki tarih / kişi değişikliğinde de blok gece
    fiyatına geçmez (`uses_block_rate` = false; fiyat kodu bloğunkiyle aynı olsa bile). Kotadan alınan ve göçten önceki üyeler true.
  - Kesin blokta opsiyonlu rezervasyon kesinleşir (HATA-109). Kota karşılamıyorsa otel kapasitesi denetlenir.
  - Çıkarılınca oda bloğun kotasına döner (bırakılmış gecede otele), ana hesaba yönlendirmesi kalkar, fiyat değişmez. Kesin blok odayı geri
    ayırdığından otel bir oda daha tutar: yer yoksa overbooking yetkisiyle geçilir.
  - Değişiklik kaydı: rezervasyonda `block_attached` (blok, kotası yetmeyen geceler) / `block_detached`.
  - Paralel dönemde bağlanmış Fidelio rezervasyonunun kaynaktaki değişikliği dolu kota yüzünden reddedilmez; aktarım alınanı yeniden sayar.
- **Alınmış üyesi olan oda tipi bloktan çıkarılamaz (HATA-108):** blok düzenlemede tipin sayısı boşaltılırsa ve o tipte iptal / no-show
  olmayan üye varsa kayıt reddedilir ("önce rezervasyonları başka tipe taşıyın ya da iptal edin"); kotası sessizce silinmez.
- **Blok kesinleşince (HATA-109):** durum kodu tentative'den definite'e geçince önceden alınmış kesin olmayan (tentative) üyeler kesin
  (confirmed) olur, durum geçmişine yazılır ve müsaitlikten kesin olarak düşülür. Eski veri `2026_12_22_100000_hata109_definite_block_members`
  göçüyle düzeltilir (kaynak `migration`).
- **Opsiyon (cutoff_date)** geçince gece kapanışı alınmamış odaları bırakır (released) ve otelin müsaitliğine döndürür.
- **Bırakma günü (release_days) — SORU-24, Varsayılan (Suite8): gece gece (rolling) bırakma.** Her gece, o geceye N gün kalınca
  alınmamış odaları bırakılır (gece kapanışında: iş günü … iş günü + N arasındaki geceler); blok bütün olarak bırakılmaz. Bloğun tamamını
  bir tarihte bırakmak için opsiyon tarihi (cutoff_date) kullanılır. Ayrı ayar yok.
- **Bırakılmış gecede boşalan oda otele döner:** opsiyon geçmiş ya da bırakma gününe girilmiş (ve bırakılmış) gecede üye iptal / no-show
  olur, kısalır ya da tip değiştirirse boşalan oda bloğa değil otelin müsaitliğine döner (bırakılan = kota − alınan). Bırakılmamış
  gecede eskisi gibi bloğa döner.
- **Açık üyesi olan blok iptal edilemez** ("Blokta açık N rezervasyon var; önce onları iptal edin ya da bloktan çıkarın"). Üyelerin blokla
  birlikte toplu iptali kullanıcı kararını bekliyor.

---

## G. Kasa (folyo, kayıt, fatura)

### pms_transaction_code_groups — İşlem kodu grupları
```
id, property_id, parent_id FK self null, code, name,
type VARCHAR(20) — revenue / payment / non_revenue
sort                                                                     UQ(property_id, code)
```

### pms_transaction_codes — İşlem kodları (Fidelio departman kodları)
```
id
property_id          FK
group_id             FK
code                 VARCHAR(10)             UQ(property_id, code) — Fidelio numaraları aynen: 100 Room, 320 FOOD Cafe Rocks,
                                               900 Cash … ‹F: DC_NUMBER›
name                 VARCHAR(100)
type                 VARCHAR(20)             — revenue / payment / paid_out / deposit / ar_transfer / internal
payment_kind         VARCHAR(20)   null      — cash / card / bank_transfer / city_ledger / voucher / foreign_cash
                                               ‹F: PAYMENT_TYPE 0 nakit, 2 cari, 3 kart, 4 döviz, boş havale›
currency_code        CHAR(3)       null      — Döviz nakit kodları için
revenue_bucket       VARCHAR(20)   null      — room / breakfast / lunch / dinner / allinc_food / allinc_beverage /
                                               food / beverage / minibar / telephone / spa / laundry / other ‹F: GROSSROOM … GROSSMISC›
food_beverage        VARCHAR(10)   null      — food / beverage / other (outlet kodları)
is_discount          BOOLEAN                 — İndirim kodu (DISC …), negatif gelir
discount_of_transaction_code_id FK null      — Hangi kodun indirimi (322 → 320)
is_no_show           BOOLEAN                 — No-show geliri (105, 115)
legacy_id            VARCHAR(50)   null      ‹F: DC_ID›
is_tax_inclusive     BOOLEAN
default_price        DECIMAL(14,2) null
manual_post_allowed  BOOLEAN                 — Kullanıcı elle girebilir mi
outlet_id            FK            null
is_active, sort, timestamps, deleted_at
```

### pms_transaction_code_taxes
```
id, transaction_code_id FK, tax_id FK, sequence TINYINT, calc_base (net/net_plus_previous)
```

### pms_folios — Folyolar
```
id
property_id          FK
folio_number         VARCHAR(20)             UQ(property_id, folio_number)
type                 VARCHAR(20)             — guest / master / passer_by / pseudo_room / house_account / ar / event
reservation_id       FK            null
window               TINYINT                 — 1..8 (Fidelio pencere)       UQ(reservation_id, window) ‹F: WINDOW_NUMBER›
name                 VARCHAR(100)  null      — Rezervasyonsuz hesap adı ‹F: FA_LONGDESC›
folio_group_id       FK            null      — Rezervasyonsuz hesap grubu (Casino, Personel…) ‹F: FA groups›
window_type_id       FK            null      — Pencere tipi (Misafir, Şirket, Acente…)
valid_from, valid_until DATE       null      — Beklenen geçerlilik ‹F: FA_EXPVALIDFROM/UNTIL›
actual_from, actual_until DATE     null      — Gerçekleşen ‹F: FA_ACTVALIDFROM/UNTIL›
payee_profile_id     FK            null      — Bu pencereyi kim öder ‹F: WINDOW_INVOICE_TO_PROFILE_ID›
legacy_id            VARCHAR(50)   null      ‹F: WINDOW_ID / FA_ID›
ar_account_id        FK            null
status               VARCHAR(20)             — open / closed
balance              DECIMAL(14,2)           — Önbellek; kayıt atılırken kilitli güncellenir
opened_business_date DATE
closed_business_date DATE          null
closed_by            FK            null
notes                VARCHAR(500)  null
timestamps
```

### pms_routing_rules — Yönlendirme (oda şirkete, ekstralar misafire)

`is_share` (BOOLEAN def false): master / slave paylaşımın kendiliğinden kurduğu, bütün harcamaları kapsayan talimat.
```
id, property_id,
source_reservation_id FK
target_type          VARCHAR(20)             — window / reservation / folio
target_window        TINYINT       null
target_reservation_id FK           null
target_folio_id      FK            null
transaction_code_id  FK            null      — Belirli kod veya
transaction_code_group_id FK       null      — kod grubu (ikisi de boşsa: tümü)
date_from, date_to   DATE          null
credit_limit         DECIMAL(14,2) null
is_active, created_by, timestamps
```

**Yönlendirilen kaydın kaynağı (HATA-160):** harcama (gece satırı, minibar, Simphony, telefon, sabit ücret, elle kayıt) başka rezervasyona ya da
ana folyoya yönlenince kayda
`origin_reservation_id`, `origin_folio_id`, `origin_profile_id` yazılır (elle aktarmadaki alanlar; PROISV `POSTING_ORG_*`). Billing ekranı, folyo
baskısı ve fatura satırın yanında "oda no · misafir" gösterir (`PostingSource`); alanı boş eski kayıtta kaynak `reservation_night_id`'den (aktarılmış
kopyada aktarım zincirinden) bulunur, kayıt ve fatura satırı metni değişmez; kaynağı hiç yazılmamış eski kayıtta boş kalır. Ters kayıt, bölme,
aktarma, düzeltme, bağlı indirim ve harcama hakkı satırı aslının kaynağını taşır. Kayıt hedef folyonundur: bakiye, vergi, Logo ve bağlı indirim
kuralı eskisi gibi işler; acenta komisyonu konaklayan rezervasyona sayılır (docs/20).

### pms_postings — Folyo kayıtları (sistemin kalbi)
```
id
property_id          FK
business_date        DATE                    — Kaydın ait olduğu iş günü
folio_id             FK
reservation_id       FK            null      — Kopya (hızlı sorgu)
room_id              FK            null      — Kayıt anındaki oda (anlık görüntü)
transaction_code_id  FK
ledger               VARCHAR(10)             — guest / deposit / ar / package
kind                 VARCHAR(20)             — charge / payment / adjustment / transfer / deposit /
                                               deposit_transfer / paid_out / exchange / exchange_difference /
                                               allowance / discount ‹F: CDT 1 harcama, 5 ödeme›
description          VARCHAR(255)
reference            VARCHAR(100)  null      — Fiş no, slip no
quantity             DECIMAL(10,2)
unit_price           DECIMAL(14,2)           — Net ‹F: POSTING_UNITPRICE›
gross_unit_price     DECIMAL(14,2)           ‹F: POSTING_GROSSUNITPRICE›
amount               DECIMAL(14,2)           — İşaretli: harcama +, ödeme −   (tesis para biriminde, vergi dahil)
net_amount           DECIMAL(14,2)
tax_amount           DECIMAL(14,2)
foreign_currency     CHAR(3)       null
foreign_unit_price   DECIMAL(14,2) null      ‹F: POSTING_FOREIGNPRICE›
foreign_amount       DECIMAL(14,2) null      ‹F: POSTING_FOREIGNSUMUPAMOUNT›
exchange_rate        DECIMAL(18,8) null      ‹F: POSTING_EXCHRATE›
stay_date            DATE          null      — Oda ücretinin ait olduğu gece
reservation_night_id FK            null
package_id           FK            null
outlet_id            FK            null
event_id             FK            null      — Banket / toplantı etkinliği
pos_posting_id       FK            null      — Simphony'den geldiyse
pos_check_number     VARCHAR(30)   null
market_segment_id    FK            null      — Gelirin segmenti, transferden sonra da korunur ‹F: ORG_MARKETCODE›
origin_reservation_id FK           null      — İlk sahibi (transfer öncesi) ‹F: POSTING_ORG_RES_ID›
origin_folio_id      FK            null      ‹F: POSTING_ORG_FA_ID›
origin_profile_id    FK            null      ‹F: POSTING_ORG_PROFILE_ID›
discount_of_id       FK self       null      — Bu indirim hangi kaydın ‹F: REBATING_POSTING_ID›
rebate_code_id       FK            null      ‹F: ZRDF›
source               VARCHAR(20)             — manual / night_audit / fixed_charge / simphony / rsone / transfer / import
cashier_shift_id     FK            null
posted_by            FK users
reversal_of_id       FK self       null      — Bu kayıt neyin tersi
reversed_by_id       FK self       null      — Bu kaydı kim ters çevirdi
transfer_from_id     FK self       null      — Başka folyodan aktarıldıysa
reason_code_id       FK            null
note                 VARCHAR(500)  null
invoice_id           FK            null      — Faturaya girdiğinde dolar
idempotency_key      VARCHAR(100)  null      UQ
legacy_id            VARCHAR(50)   null      ‹F: POSTING_ID›
legacy_ledger_status TINYINT       null      — Fidelio ham defter durumu ‹F: POSTING_LEDGERSTATUS›
created_at                                   ‹F: POSTING_PCDATE›
IX(folio_id), IX(property_id, business_date), IX(transaction_code_id, business_date), IX(reservation_id), IX(outlet_id, business_date)
```
Kurallar:
- Güncellenebilen alanlar yalnız `reversed_by_id` ve `invoice_id`.
- Bu kural **veritabanı tetikleyicileriyle** de zorlanır (`pms_postings`, `pms_posting_taxes`, `pms_invoice_lines` silinemez/değiştirilemez; `pms_invoices` silinemez). Uygulama hatası ya da elle yapılan SQL bile mali kaydı bozamaz.
  Kurulum notu: MySQL'de ikili günlük (binlog) açıksa uygulama kullanıcısının tetikleyici oluşturabilmesi için `TRIGGER` yetkisi ve `log_bin_trust_function_creators = 1` gerekir.
- Folyo bakiyesi = `SUM(amount)`; `pms_folios.balance` aynı işlemde güncellenir, gece kapanışında doğrulanır.
- Transfer: kaynak folyoya ters kayıt + hedef folyoya yeni kayıt (`transfer_from_id`), ikisi aynı işlemde; `origin_*` alanları ilk sahibi taşır.
- **İndirim (rebate):** indirimli koda kayıt atılınca kural uygulanır, `kind = discount` ayrı kayıt `discount_of_id` ile bağlanır.
- **Kur farkı:** dövizle ödemede kayıt kuru ile ödeme kuru farkı `kind = exchange_difference` olarak tesisin kur farkı koduna (550) otomatik yazılır.

### pms_posting_taxes
```
id, posting_id FK, tax_id FK, rate DECIMAL(8,4), base_amount, tax_amount
```

### pms_invoices / pms_invoice_lines — Faturalar
```
pms_invoices:
  id, property_id, invoice_number UQ(property_id, invoice_number), series VARCHAR(10),
  type                (invoice / proforma / credit_note)
  status              (issued / cancelled)
  folio_id FK, reservation_id FK null, bill_to_profile_id FK null,
  bill_to_name, bill_to_tax_office, bill_to_tax_number, bill_to_address   — Anlık görüntü
  business_date, issued_at, issued_by,
  currency_code, total_net, total_tax, total_gross, total_paid,
  credit_note_for_id FK self null, replaces_invoice_id FK self null,
  cancelled_at null, cancelled_by null, cancel_reason_code_id null,
  tax_exemptions TEXT null (JSON [{code, name, invoice_note}]), tax_exemption_number null — HATA-81: kesildiği andaki muafiyet notu
  print_currency_code CHAR(3) null, print_exchange_rate DECIMAL(18,8) null — Suite8 folio currency: basım dövizi ve kesildiği günün kuru (docs/20 §13)
  print_count SMALLINT, pdf_path null, e_document_uuid null (ileride e-fatura için)
pms_invoice_lines:
  id, invoice_id FK, posting_id FK null, transaction_code_id FK, description,
  stay_date null, quantity, unit_price, net_amount, tax_amount, gross_amount, tax_breakdown JSON
```

Kurallar (Suite8):
- **Faturalı kayıt kilitlidir:** `invoice_id` dolu kayıt düzeltilemez (ters kayıt) ve başka folyoya aktarılamaz — "Faturalı kayıt değiştirilemez;
  önce faturayı iptal edin (Credit Bill)".
- **Credit Bill (fatura iptali):** yetki `cashiering.credit_bill` (SUP, IT1, FOM, AUD, ACC); fatura ekranındaki düğme. İade faturası
  (`type = credit_note`) kendi serisinden numara alır (`credit_note`, ön ek "IF"), satırları orijinalin eksisidir, `credit_note_for_id` orijinali
  gösterir; orijinal "iptal" olur, kayıtları serbest kalır (düzeltilebilir, aktarılabilir, yeniden faturalanabilir). Cari hesaba (A/R)
  aktarılmış fatura önce oradan geri alınmalıdır. **Neden zorunludur** (SORU-9): onay penceresinde `credit_bill` kategorisinden neden seçilir
  (ERR hatalı fatura, BILL fatura bilgisi değişti, DISP misafir itirazı, SPLIT hesap bölünecek, OTHER diğer; Ayarlar → Neden kodları).
  Orijinalin `cancel_reason_code_id` alanına yazılır, iptal edilen faturada görünür.
- **Yazdırma sayacı** (`print_count`): yalnız tarayıcıda gerçekten yazdırılınca artar (`POST /fatura/{id}/yazdirildi`, `afterprint`); faturayı
  ekranda açmak ya da iade sonrası yönlendirme saymaz (HATA-34).
- **Henüz yok:** e-fatura / e-arşiv iptali ve iade faturasının Logo'ya aktarımı (Logo tarafı hazır değil); iade faturası yalnız PMS'te kesilir.

### pms_cashiers / pms_cashier_shifts / pms_cashier_shift_totals — Kasa
```
pms_cashiers:            id, property_id, number SMALLINT ‹F: CASHIER_NUMBER›, initials VARCHAR(3) ‹F: CASHIER_INITIALS›, name,
                         user_id FK null, is_interface BOOLEAN — Arayüz (Simphony) kasiyeri, is_active, legacy_id ‹F: CASHIER_ID›,
                         pin_hash null, pin_attempts TINYINT, locked_until null — Hızlı kasiyer değişimi için PIN (Kamra),
                         max_cash_refund DECIMAL(14,2) null, allowed_payment_codes JSON null
                         UQ(property_id, number)
pms_cashier_shifts:      id, property_id, cashier_id FK, cashier_terminal_id FK null, business_date, status (open/closed),
                         opening_float JSON (para birimi bazında), opened_at, opened_by, closed_at null, closed_by null, notes null
pms_cashier_shift_totals: id, shift_id FK, transaction_code_id FK (ödeme kodu), currency_code,
                         opening_amount, system_amount, counted_amount, difference
```

---

## H. Cari hesaplar (City Ledger)

```
pms_ar_accounts:    id, property_id, account_number UQ, profile_id FK (şirket/acente), name,
                    status (active/on_hold/closed), restricted_reason null, credit_limit, payment_terms_days,
                    currency_code, statement_email null, logo_cari_code VARCHAR(30) — Logo cari kodu,
                    contact_name, contact_phone, notes, withholding_rate DECIMAL(5,2) null,
                    withholding_basis (net/tax/gross, varsayılan net) — stopaj önerisi (docs/20), timestamps, deleted_at
pms_ar_invoices:    id, property_id, ar_account_id FK, invoice_id FK null, folio_id FK null, posting_id UQ null (şehir hesabı kaydı),
                    business_date, document_date, due_date, amount, open_amount (önbellek), currency_code,
                    status (open/partially_paid/paid/disputed/written_off/transferred/reversed), reference null,
                    kind (invoice/write_off/transfer_out/transfer_in/reversal), adjusts_invoice_id null,
                    dispute_note null, created_by, timestamps
pms_ar_payments:    id, property_id, ar_account_id FK, business_date, payment_date,
                    transaction_code_id FK, amount, unallocated_amount, currency_code, exchange_rate null,
                    reference null, cashier_shift_id FK null, posted_by, reversal_of_id FK self null UQ, created_at
pms_ar_allocations: id, ar_payment_id FK, ar_invoice_id FK, amount, allocated_by, created_at,
                    reversed_at null, reversed_by null
pms_ar_statements:  id, ar_account_id FK, statement_date, period_from, period_to,
                    opening_balance, closing_balance, file_path null, sent_at null, created_by
```
Folyodan cariye aktarım: folyoda `payment_kind = city_ledger` ödeme kaydı (`ledger = guest`) + karşılığında `pms_ar_invoices` satırı (`ledger = ar`).

---

## I. Gece kapanışı ve istatistik

```
pms_night_audit_runs:   id, property_id, business_date, status (running/completed/failed/held),
                        trigger (manual/scheduled), run_by FK null, started_at, finished_at null,
                        current_step VARCHAR(40) null, exceptions_count SMALLINT,
                        host VARCHAR(100) null, pid null, heartbeat_at null  — HATA-112: yürüten süreç ve son sinyali
                        report_pack LONGTEXT (JSON)  — Günün raporları, sonradan değişmez
                        notes TEXT null                                    UQ(property_id, business_date)
pms_night_audit_steps:  id, run_id FK, code, sequence, status (pending/running/done/failed/skipped),
                        started_at, finished_at, result JSON null, error TEXT null
pms_night_audit_checks: id, run_id FK, code, severity (block/warn/info), items_count, items JSON,
                        acknowledged_by null, acknowledged_reason null
pms_daily_statistics:   id, property_id, business_date,
                        dimension VARCHAR(20)  — total / room_type / market_segment / source / rate_code /
                                                 nationality / agent / company
                        dimension_key VARCHAR(50),
                        rooms_available, rooms_ooo, rooms_sold, rooms_comp, rooms_house_use,
                        adults, children, arrivals, departures, no_shows, cancellations, walk_ins,
                        beds_available, rooms_oos, beds_oos, beds_ooo  ‹F: NOOFBEDS, OOS*, OOOBEDS›
                        room_revenue, breakfast_revenue, lunch_revenue, dinner_revenue, allinc_food_revenue,
                        allinc_beverage_revenue, fnb_revenue,
                        minibar_revenue, telephone_revenue, other_revenue, total_revenue,   — net ‹F: NET*›
                        room_revenue_gross, total_revenue_gross,
                        rooms_sold_tentative, blocks_definite, blocks_tentative, rooms_day_use  ‹F: PRO_YEARVIEW_NEW›
                        occupancy_pct, adr, revpar                    UQ(property_id, business_date, dimension, dimension_key)
                        — L2: gece kapanışı (statistics adımı) doldurur: walk_ins (is_walk_in, o gün giriş), cancellations (o iş günü
                          iptale çevrilen; durum geçmişi), rooms_day_use (o gün giren günübirlik), rooms_sold_tentative / blocks_* (o günün
                          müsaitliği: sold_tentative, block_remaining_*), *_gross (brüt = tutar, vergi dahil), telephone / allinc_* gelirleri.
                        — Boyutlar (DimensionStatistics; Suite8 Statistics by Market / Source / Rate Code / Nationality / Agent / Company):
                          market_segment, source, rate_code (anahtar: kod), nationality (ülke kodu), agent, company (profil id); değeri
                          olmayan '' anahtarında. Oda gecesi / kişi / comp / HU: o gün yazılmış (posted) geceler (in_house / checked_out),
                          günübirlik hariç (total satırındaki gibi; HATA-131); market ve fiyat kodu gecenin, diğerleri rezervasyonun / profilin. Gelir: o iş gününün gelir kayıtları, kaydın
                          rezervasyonu üzerinden (market: kaydın market kodu, yoksa rezervasyonun; fiyat kodu: kaydın gecesinin, yoksa
                          rezervasyonun); rezervasyonsuz hesap (FA) kaydı '' anahtarına (market kodu varsa o koda) yazılır. Geliş / çıkış / no-show / iptal / walk-in /
                          günübirlik: rezervasyon sayısı. rooms_available boyut satırında 0; occupancy_pct, adr, revpar otelin satılabilir
                          odasına / boyutun satılan odasına göre. HATA-131: her boyutun (room_type dahil) satırlarının rooms_sold, comp,
                          HU, kişi ve bütün gelir sütunlarının toplamı total satırına eşittir. room_type satırının geliri de gelir
                          kayıtlarından (kaydın gecesinin, yoksa rezervasyonun oda tipi; oda dışı gelir dahil), gece tutarından değil; oda
                          tipine bağlanamayan kayıtlar (FA) envanteri 0 olan '' anahtarlı room_type satırına.
                          HATA-139, Varsayılan (Suite8): paylaşımlı oda (share) bir satılan oda sayılır — total, room_type ve bütün
                          boyutlarda; comp / HU da oda gibi. Odayı birincil paylaşan (grubun en küçük numaralı, o gün iptal olmayan gecesi
                          olan rezervasyonu) taşır: oda onun oda tipine / segmentine / kaynağına / uyruğuna … yazılır, diğer paylaşanın boyut
                          satırında oda 0, kişi ve gelir kendi satırında. Kural tek yerde (ShareRoom); Manager, Bütçe / Gerçekleşen ve diğer
                          raporlar aynı kuralı kullanır, gece kapanışı ile raporlar aynı satılan oda ve doluluğu verir.
                          Gece kapanışı yazar (sil + yeniden yaz); geçmiş günler: `php artisan pms:statistics-backfill [--from= --to=
                          --property= --overwrite]` — yalnız verisi olan günler (yazılmış gece ya da kayıt). Boyutları ve room_type
                          satırlarını yazar (room_type: gece kapanışıyla aynı kod, DailyStatistics; envanteri olmayan günde gecesi / geliri
                          olan oda tipleri envanteri 0 ile); total satırına varsayılan olarak dokunmaz. Satırı olan gün yalnız --overwrite
                          ile yeniden yazılır (HATA-131 öncesi günlerin oda tipi satırları böyle düzelir). `--overwrite --totals`: total
                          satırını da aynı kodla (DailyStatistics) gelir kayıtlarından / gecelerden yeniden yazar — HATA-116 öncesi
                          günübirliği satılan odaya sayan, geliri oda tipi toplamından farklı eski total satırları düzelir; Fidelio
                          --totals --overwrite'sız reddedilir (geçmiş sessizce değişmez). --totals aynı günün pms_daily_revenue
                          satırlarını da aynı kayıt kümesinden (o iş gününün gelir kayıtları) yeniden yazar: Manager raporu ile Daily
                          Revenue raporu tutar (Suite8; kapanış biterken düşmüş kayıtlar ikisine de girer). Not: o günün Logo partisi
                          önceden indirildiyse mutabakatı (docs/05 §5.5) yeni günlük gelirle yapılır. Yalnız gece kapanışı tamamlanmış
                          (pms_night_audit_runs status = completed) günlerde: ilk kapanıştan önceki günlere total satırı / günlük gelir
                          yazılmaz, komut bu günleri listeler (Fidelio'dan aktarılan günler ayrı yoldan yazılacak). Envanter satırı olmayan
                          günde total satırının rooms_available / OOO / OOS değerleri 0 olur. Fidelio'dan aktarılan geçmiş günlerde
                          gece / kayıt yoksa o gün atlanır.
pms_daily_revenue:      id, property_id, business_date, transaction_code_id FK, outlet_id FK null,
                        postings_count, net_amount, tax_amount, gross_amount     — Logo'ya kaynak
                        — Gece kapanışı (istatistik adımı) ve `pms:statistics-backfill --overwrite --totals` yazar
                          (DailyStatistics::writeRevenue; total satırıyla aynı kayıt kümesi).
pms_ledger_balances:    id, property_id, business_date, ledger (guest/deposit/ar/package; gece kapanışı guest, deposit, ar yazar — LedgerBalanceService),
                        opening, debits, credits, closing                — Günlük defter dengesi
```

### Gece kapanışı adımları
| # | Adım | Ne yapar |
|---|---|---|
| 1 | Ön kontroller | Açık kasa, kapanmamış Simphony hesabı, çıkışı geçmiş misafir, gelmeyen misafir, fiyat sapması, yüksek bakiye, kredi limiti, oda durumu uyuşmazlığı (*engeller / uyarır / bilgi*) |
| 2 | No-show | Gelmeyen garantili rezervasyonları no-show yapar, iptal politikasına göre ceza kaydı |
| 3 | Opsiyon ve allotman | Süresi dolan opsiyonları iptal eder, release günü gelen blokları serbest bırakır |
| 4 | Oda ücretleri | İçerideki her rezervasyon için `pms_reservation_nights` → `pms_postings` (paket elemanları ayrı) |
| 5 | Sabit ücretler | `pms_fixed_charges` |
| 6 | Oda durumu | Dolu odaları *kirli* yapar |
| 7 | İstatistik | `pms_daily_statistics`, `pms_daily_revenue`, `pms_ledger_balances`, `pms_profile_stats` |
| 8 | Raporlar | Rapor paketini (`report_pack`) üretir |
| 9 | Logo | Günün aktarım partilerini kuyruğa atar |
| 10 | İş günü | `current_business_date` +1, yeni `pms_business_dates` kaydı |

**Bitmemiş kapanış ve o gece (FD-3, Suite8):** iş gününün kapanışı çalışırken ya da no-show adımına girdikten sonra yarıda kalmışken giriş,
girişi / çıkışı geri alma, yazılmamış gecesi olan misafirin çıkışı ve içeridekinin o geceyi değiştiren işlemleri (tarih, fiyat, kişi,
pansiyon, paket, sabit ücret, kalem) reddedilir (`NightAuditGate::assertNightChangeAllowed`): önce kapanış tamamlanır. Kontrolde duran
kapanış (henüz bir şey yazılmadı) engellemez. Ön kontrol **unposted_nights** (yalnız bildirir): RS PMS'te kapanmış bir güne ait, hâlâ
`expected` gecesi olan içerideki misafirler ve tutarları. Gece kendiliğinden yazılmaz; ücret folyoya elle girilir, satır misafir çıkana dek listede kalır.

Her adım kaldığı yerden devam edebilir (yarıda kesilirse tekrar çalıştırmak çift kayıt üretmez — `idempotency_key = audit:{tarih}:{rezervasyon}:{gece}`).

---

## J. Kat hizmetleri

```
pms_hk_sections:     id, property_id, code, name, sort
pms_hk_attendants:   id, property_id, user_id FK null, name, is_active
pms_hk_assignments:  id, property_id, business_date, attendant_id FK, room_id FK,
                     task_type (departure/stayover/turndown/deep_clean/inspection),
                     hk_task_type_id FK null, priority (low/normal/high/urgent), due_by null, escalation_level TINYINT,
                     reject_reason null,
                     status (pending/in_progress/done/inspected/skipped), credits,
                     started_at, finished_at, inspected_by null, note null, photo_path null, timestamps
                     IX(property_id, business_date, attendant_id)
pms_room_status_logs: id, property_id, room_id FK, field (hk_status/service_status/fo_status/hk_flag/hk_reported),
                     from_value, to_value, source (manual/check_out/night_audit/mobile/outage),
                     user_id null, created_at                         IX(room_id, created_at)
pms_room_discrepancies: id, property_id, business_date, room_id FK,
                     type (skip/sleep/person), fo_status, hk_reported_status,
                     fo_persons, hk_persons, resolved_by null, resolved_at null, note null
                     IX(business_date, property_id, room_id)
                     — Uyuşmazlık listesi canlı hesaplanır (pms_rooms.hk_reported_* ↔ içerideki rezervasyonlar); bu tablo
                       incelenen uyuşmazlığın kontrol notunu (kim, ne zaman, ne bulundu) iş günüyle saklar.
                       skip = ön büro dolu / kat boş, sleep = ön büro boş / kat dolu (Suite8 / Opera), person = kişi sayısı farklı
pms_room_service_flag_logs: id, property_id FK, room_id FK, flag (mur/dnd), state (on/off),
                     reason (manual/replaced/clean/inspected/check_out/room_move), source (user/api/interface/system),
                     source_name null, user_id FK null, api_client_id FK null, business_date, created_at
                     IX(room_id, created_at), IX(property_id, created_at)        — MUR / DND geçmişi (Parti 7)
pms_turndowns:       id, property_id FK, business_date, reservation_id FK (cascade), room_id FK, status (done/refused),
                     user_id FK null, marked_at, timestamps     UQ(reservation_id, business_date), IX(property_id, business_date)
                     — Turndown işareti (Suite8); istek pms_profiles.wants_turndown → pms_reservations.wants_turndown
                       (yeni rezervasyona profilden). Ayar housekeeping.turndown_enabled (Varsayılan: kapalı)
pms_lost_found:      id, property_id, room_id null, reservation_id null, profile_id null,
                     found_at, found_by, description, storage_location,
                     status (stored/returned/disposed), returned_at null, returned_to null, note null
```

---

## K. Simphony (ayrıntı: [Simphony belgesi](04-simphony.md))

```
pms_outlets:              id, property_id, code UQ(property_id, code), name,
                          type (restaurant/bar/room_service/minibar/spa/shop/other),
                          source_system (simphony/rsone/manual),
                          simphony_rvc_number INT null   — Simphony Revenue Center no
                          rsone_department_id BIGINT null,
                          default_transaction_code_id FK null, is_active, sort, timestamps
pms_pos_interfaces:       id, property_id, name, system (simphony), protocol (simphony_pms_tcp/fias/rest),
                          listen_host, listen_port, allowed_ips JSON, settings JSON (şifreli),
                          is_active, last_heartbeat_at null, timestamps
pms_pos_revenue_mappings: — Otelde her outlet için 4 kod: FOOD / BVRG / DISC FOOD / DISC BVRG (bkz. fidelio/eslesme.md §15)
                          id, property_id, outlet_id FK null (null = tüm outlet'ler),
                          source_type (sales_itemizer/major_group/family_group/service_charge/discount/tax/tip),
                          source_code VARCHAR(30), source_name, transaction_code_id FK, timestamps
                          UQ(property_id, outlet_id, source_type, source_code)
pms_pos_tender_mappings:  id, property_id, outlet_id FK null, tender_number INT, tender_name,
                          kind (room_charge/cash/card/city_ledger/comp/other), transaction_code_id FK null
pms_pos_messages:         id, property_id, interface_id FK, direction (in/out),
                          message_type (inquiry/posting/answer/link/heartbeat/error),
                          raw LONGTEXT, parsed JSON null, correlation_id null,
                          status (received/processed/failed), error null, created_at
                          IX(interface_id, created_at)                — 180 gün saklanır
pms_pos_postings:         id, property_id, interface_id FK, outlet_id FK, rvc_number, check_number,
                          workstation null, employee_number null, employee_name null, covers SMALLINT null,
                          pos_business_date null, business_date,
                          room_number, reservation_id FK null, folio_id FK null,
                          total_amount, subtotals JSON, tip_amount null,
                          status (accepted/rejected/reversed),
                          reject_reason (room_not_found/not_in_house/no_post/credit_limit/closed_day) null,
                          idempotency_key UQ, created_at
pms_pos_daily_sales:      id, property_id, outlet_id FK, pos_business_date, source (simphony_api/csv),
                          checks_count, covers, net_sales, tax, service_charge, discounts,
                          status (imported/verified/exported), imported_at, imported_by null
pms_pos_daily_sales_lines: id, daily_sales_id FK, line_type (revenue/tender/tax/discount/service),
                          source_code, source_name, transaction_code_id FK null, amount
```

---

## L. Logo (ayrıntı: [Logo belgesi](05-logo.md))

```
pms_logo_account_mappings: id, property_id, mappable_type (transaction_code/tax/ar_account/outlet/ledger),
                           mappable_id null, logo_key null (kimliksiz eşleme: defter adı guest/deposit/ar_manual/ar_write_off),
                           logo_account_code, logo_cost_center null, logo_department null,
                           logo_project_code null, valid_from DATE null, timestamps
pms_logo_export_batches:   id, property_id, business_date,
                           type (daily_revenue/collections/ar_invoices/ar_payments/outlet_sales),
                           status (draft/exported/failed/cancelled; eski pending → draft),
                           logo_document_number null, attempts, sent_at null, response JSON null, error null,
                           total_debit, total_credit, line_count, transport null (xml/rest/lobjects), file_name null,
                           exported_at null, exported_by FK pms_users null, reconciliation JSON null,
                           replaces_batch_id FK self null, created_by null, timestamps
                           IX(property_id, business_date, type)
pms_logo_export_lines:     id, batch_id FK, line_no, account_code, cost_center null,
                           debit, credit, currency_code, foreign_amount null, exchange_rate null,
                           description, source_type null, source_id null
```

---

## M. Entegrasyon (RS ONE, kimlik bildirimi, eski sistem)

```
pms_external_refs:        id, entity_type, entity_id, system (rsone/fidelio/simphony/channel), external_id,
                          meta JSON null, timestamps            UQ(system, entity_type, external_id)
pms_outbox:               id, event (reservation.checked_in / checked_out / room_moved / profile.updated),
                          payload JSON, target (rsone), status (pending/sent/failed), attempts,
                          next_attempt_at, last_error null, timestamps
pms_guest_registrations:  id, property_id, reservation_id FK, reservation_guest_id FK, profile_id FK, room_id FK,
                          type (check_in/check_out/room_change), business_date,
                          status (pending/sent/failed/not_required), attempts, sent_at null,
                          response JSON null, error null, timestamps           — Kimlik bildirimi (KBS)
pms_legacy_import_batches: id, entity, source (fidelio), parameters JSON null (ör. tarih aralığı), started_at, finished_at null,
                          total, imported, skipped, failed, log_path null, run_by
pms_legacy_import_errors: id, batch_id FK, legacy_id, error TEXT, payload JSON
pms_legacy_profile_stats: id, profile_id FK unique (Fidelio profiline karşılık gelen), stays, nights, first_stay_date, last_stay_date,
                          room_revenue, other_revenue, updated_at — kaynak başına Fidelio konaklama özeti; pms_profile_stats kalan
                          profilde bunların toplamıdır (birleştirmeye dayanıklı yeniden aktarım, docs/06)
pms_legacy_late_stays:    id, property_id FK, profile_id FK, reservation_legacy_id (tesis içinde tekil), nights, arrival_date,
                          departure_date, room_revenue, other_revenue, updated_at — istatistik kesiminden sonra Fidelio'da çıkış yapmış,
                          RS PMS'e gelmemiş konaklama; kalan profilin özetine eklenir (docs/06 §6.6)
pms_legacy_stays:         id, property_id FK, legacy_system, legacy_id (Fidelio RESERVATION_ID), confirmation_number, external_reference,
                          profile_legacy_id, profile_id FK null (birleştirmede taşınır), role (guest/accompanying/replaced), arrival_date,
                          departure_date, nights, is_day_use, room_number, room_type_code, rate_code, adults, children, rooms, amount,
                          currency_code, agent_legacy_id, agent_name, company_legacy_id, company_name, status (checked_out/no_show/
                          cancelled), timestamps; unique (property_id, legacy_system, legacy_id, profile_legacy_id) — Fidelio geçmiş
                          konaklaması, salt okunur, hiç silinmez; profil kartında listelenir, doluluk / istatistik / kasa görmez (docs/06)
pms_fidelio_sync_requests: id, property_id FK, kind (batch/trial/test/estimate/balances/live/daily/complete/folio), entity null, user_id FK null,
                          status (queued/running/done/failed), result JSON metin, error, created_at, started_at, finished_at —
                          ekranın Fidelio işlem istekleri; zamanlayıcı ayrı süreçte kesin sınırla çalıştırır (docs/06 §6.6)
pms_fidelio_daily_totals: id, property_id FK, source_view, business_date, item_legacy_id (oda tipi / döviz; otel toplamında ''), item_code,
                          rooms, beds, ooo_rooms, oos_rooms, sold_/block_ definite/tentative, arrivals, departures, adults, children,
                          pension_gross, pension_net, data JSON (ham satır), read_at — UQ(property_id, source_view, business_date, item_legacy_id);
                          V8LIVE özetleri, yalnız karşılaştırma ve kur arşivi (docs/06 §6.9)
pms_legacy_child_marks:   id, profile_id FK, kind (address/comm_<tür>/documents/memberships/relations), hash, updated_at
                          — aktarılan profil alt kayıtlarının son aktarımdaki özeti; tutmazsa RS PMS'te değişmiştir, yazılmaz (docs/06)
pms_legacy_postings:      id, property_id, PRO_ISV_POSTINGS'in 45 kolonu tipli (posting_id, posting_date, posting_sumupamount
                          DECIMAL(18,4), posting_res_id, posting_window_id, posting_fa_id, posting_comment …; adı Fidelio kolonunun küçük
                          harflisi, *_ID Fidelio kimliği, FK yok), extra TEXT null (tipe uymayan / yeni kolon, maskeli), read_run BIGINT null (son
                          okunduğu pencere), removed_at null (Fidelio'da artık yok; satır silinmez), timestamps —
                          UQ(property_id, posting_id); IX(property_id, posting_res_id, posting_window_id), (property_id, posting_fa_id),
                          (property_id, posting_date). Fidelio geçmiş folyo hareketleri, salt okunur; canlı folyo / defter / gün sonu /
                          Logo'ya girmez (docs/06 §6.11)
pms_legacy_revenue:       id, property_id, row_key (RESERVATION_ID, F+FA_ID ya da - | DETAIL_ID | DDATE | içerik özeti [#sıra]),
                          PRO_ISV_RESERVATIONREVENUE'nun 86 kolonu tipli (reservation_id, fa_id, ddate, grossroom … netallincbvrg
                          DECIMAL(18,4) …), extra, read_run, removed_at, timestamps —
                          UQ(property_id, row_key); IX(property_id, reservation_id, ddate), (property_id, fa_id), (property_id, ddate).
                          Gece başına Fidelio geliri, salt okunur; istatistiğe girmez (docs/06 §6.11)
```
API kimlik doğrulama: Laravel Sanctum (`personal_access_tokens`); RS ONE ve Simphony yardımcı servisleri için ayrı jeton.

---

---

## N. Suite8 işlev kapsamı — ek tablolar

Oracle'ın Suite8 kılavuzları (Setup, Reservations, Cashiering, Front Desk, Rooms Management, Miscellaneous, CRM) taranarak
Fidelio'da olup tasarımda eksik kalan işlevler eklendi. Tam liste: [08-kapsam-kontrolu.md](08-kapsam-kontrolu.md).

### N1. Kasa ve faturalama
```
pms_article_groups:        id, property_id, code, name                                       ‹F: Article Groups›
pms_articles:              id, property_id, article_group_id FK, transaction_code_id FK, code, name,
                           price DECIMAL(14,2), barcode null, is_active                       ‹F: Articles› — Minibar ürünleri gibi
pms_billing_instruction_codes: id, property_id, code, name, text                              ‹F: Billing Instruction Codes›
pms_window_types:          id, property_id, code, name, window (varsayılan pencere no), payee (guest/company/travel_agent)   ‹F: Billing Window Types› (SORU-19/6, docs/20 §8)
pms_folio_groups:          id, property_id, code, name (Casino, Personel, Ev hesabı)          ‹F: Financial Account Groups›
pms_tax_exemptions:        id, property_id, code, name, invoice_note null, is_active          ‹F: Tax Exemption› (SORU-13)
pms_tax_exemption_codes:   id, tax_exemption_id FK, transaction_code_id FK (muaf gelir kodları; tekil çift)
                           Bağ: pms_profiles.tax_exemption_id + tax_exemption_number, pms_reservations.tax_exemption_id,
                           pms_folios.tax_exemption_id (rezervasyonsuz hesap), pms_postings.tax_exemption_id (bilgi, FK yok)
pms_billing_authorizations: id, reservation_id FK, type (card_preauth/city_ledger/advance_billing),
                           payment_token_id FK null, ar_account_id FK null, amount, currency_code,
                           approval_code null, status (requested/approved/declined/released),
                           approved_by null, approved_at null, expires_at null                ‹F: Credit Card / City Ledger / Advanced Billing Authorization›
pms_document_templates:    id, property_id, type (invoice/proforma/information_folio/confirmation/
                           registration_card/statement/reminder/voucher), language_code, name,
                           body LONGTEXT (Blade şablonu), is_default                          ‹F: Folio Styles, Text Templates›
pms_documents:             id, property_id, documentable_type, documentable_id, template_id FK,
                           type, number null, file_path, sent_to null, channel (print/email/sms),
                           created_by, created_at                                             ‹F: Document History, Correspondence›
```
Kayıt kartı (EKSIK-68): `registration_card` şablonunun gövdesi Blade değil **düz metin + {alan}** yer tutucularıdır (HTML işlenmez,
kaçışlanır). Tanımsız {alan} boş basılır. Kart başlığı ve etiketleri kartın dilindedir (?lang= ya da misafirin dili). Her basım `pms_documents` satırı yazar (documentable_type = reservation, channel = print, template_id boş). Ayrıntı docs/eksikler.md.

### N2. Acente komisyonları (Travel Agent Processing)
```
pms_commission_codes:      id, property_id, code, name, currency_code, is_active              ‹F: Commission Codes›
pms_commission_rules:      id, commission_code_id FK, basis (room_net/room_gross/total_net),
                           percent DECIMAL(5,2) null, amount_per_night DECIMAL(14,2) null,
                           rate_code_id FK null, valid_from, valid_to                         ‹F: Commission Rules›
pms_commissions:           id, property_id, reservation_id FK, agent_profile_id FK, commission_code_id FK,
                           basis null, percent null, amount_per_night null, nights,
                           base_amount, commission_amount, calculated_amount, is_manual,
                           terms_missing (HATA-82: koşul kalmadı, elle satır korundu), currency_code,
                           status (calculated/approved/paid/cancelled), approved_by/at null,
                           paid_at null, paid_by null, paid_reference null,
                           ar_payment_id FK null, note null, created_by, timestamps           ‹F: Commission Details›
```
`pms_profiles` (acente): `commission_code_id FK null` eklenir.

### N3. Cari hesap ek tabloları
```
pms_ar_account_types:      id, property_id, code, name, payment_terms_days, credit_limit_default  ‹F: Accounts Types›
pms_ar_reminders:          id, ar_account_id FK, level TINYINT, sent_at, document_id FK null, created_by ‹F: Reminder Letters›
```
`pms_ar_accounts`: `ar_account_type_id FK` eklenir.

### N4. Hediye çeki ve kuponlar
```
pms_voucher_types:         id, property_id, code, name, barcode_prefix null, transaction_code_id FK (ödeme türü voucher),
                           is_active, default_amount null, valid_days null,
                           sale_transaction_code_id FK null (satış yükümlülük kodu; boşsa 907) ‹F: Voucher Types›
pms_vouchers:              id, property_id, voucher_type_id FK, number UQ, amount, currency_code,
                           issued_to_profile_id null, issued_to_name null, note null, issued_at, issued_by FK null,
                           valid_until null, status (active/used/cancelled; süresi geçen etkin çek "expired" görünür),
                           used_posting_id FK null, used_amount null, used_at null, used_by FK null,
                           cancelled_at null, cancelled_by FK null, cancel_reason null, is_complimentary,
                           sale_folio_id FK null, sale_posting_id FK null (satışın passer-by folyosu / kaydı),
                           rsone_gift_voucher_id null                                        ‹F: Voucher Management› (docs/20)
```

### N5. Rezervasyon hizmetleri
```
pms_amenities:             id, property_id, code, name, transaction_code_id FK null, price null,
                           department (housekeeping/fnb/front_office)                         ‹F: Amenities›
pms_reservation_amenities: id, reservation_id FK, amenity_id FK, deliver_date, cycle (once/daily/every_n_days),
                           quantity, status (pending/delivered/cancelled), delivered_by null, delivered_at null ‹F: Amenity Cycles›
pms_transport_types:       id, property_id, code, name (Havalimanı transferi, VIP), transaction_code_id FK null, price null ‹F: Transportation Types›
pms_reservation_transports: id, reservation_id FK, direction (arrival/departure), transport_type_id FK,
                           pickup_at, location (Ercan, Larnaka…), flight_no null, persons,
                           status (requested/confirmed/done/cancelled), posting_id FK null    ‹F: Guest Transportation›
pms_reservation_amenity_postings: id, reservation_amenity_id FK, service_date, posting_id FK
                           UNIQUE(reservation_amenity_id, service_date) — ücretli ikramın her hizmet günü folyoya bir kez
pms_items:                 id, property_id, code, name (bebek yatağı, ek yatak, ütü), quantity_total,
                           transaction_code_id FK null, price null                           ‹F: Miscellaneous Items / Inventory›
pms_reservation_items:     id, reservation_id FK, item_id FK, quantity, date_from, date_to   — Stok kontrollü
pms_guest_messages:        id, property_id, reservation_id FK, from_name, message TEXT,
                           received_at, received_by, delivered_at null, delivered_by null,
                           channel (desk/phone/sms/email)                                    ‹F: Messages›
pms_wakeup_calls:          id, property_id, reservation_id FK, room_id FK, call_at,
                           status (pending/done/failed/cancelled), source (manual/pbx), done_at null ‹F: Wake Up›
pms_luggage:               id, property_id, reservation_id FK null, profile_id FK null, tag_number,
                           pieces, location, stored_at, stored_by, released_at null, released_by null ‹F: Luggage›
```

### N6. Fiyat yönetimi ekleri
```
pms_day_types:             id, property_id, code, name, color                                ‹F: Day Types›
pms_day_type_calendar:     id, property_id, date, day_type_id FK                    UQ(property_id, date) ‹F: Day Types Calendar›
pms_turnaways:             id, property_id, business_date, arrival_date, nights, room_type_id FK null,
                           rate_code_id FK null, persons, reason_code_id FK, profile_id null,
                           source_code_id null, created_by, created_at                       ‹F: Turnaway Reasons› — Kaçan talep
pms_overbooking_limits:    id, property_id, room_type_id FK null (null = tüm otel), date,
                           limit SMALLINT, created_by                    UQ(property_id, room_type_id, date) ‹F: Overbooking›
```

### N7. Oda ve kat hizmetleri ekleri
```
pms_room_components:       id, suite_room_id FK, component_room_id FK                         ‹F: Virtual Suite Config›
                           — Bağlantılı odaların suit olarak satılması; suit satılınca bileşen odalar envanterden düşer
pms_service_requests:      id, property_id, room_id FK, reservation_id FK null, category (maintenance/housekeeping/guest_request),
                           description, priority, status (open/in_progress/resolved/cancelled),
                           sets_room_status (ooo/oos/null), photo_path null, rsone_task_id null,
                           reported_by, resolved_by null, resolved_at null, timestamps        ‹F: Maintenance›
pms_key_cards:             id, property_id, reservation_id FK, room_id FK, card_count, issued_at,
                           valid_until, issued_by, encoder null, cancelled_at null            ‹F: Key interface›
pms_virtual_numbers:       id, property_id, number VARCHAR(10), is_active                     ‹F: Virtual Number Setup›
pms_virtual_number_assignments: id, virtual_number_id FK, reservation_id FK, assigned_at,
                           released_at null, is_active                                       ‹F: PRO_ISV_VIRTUALNUMBERS›
```

### N8. Yönetim
```
pms_budgets:               id, property_id, date, metric (rooms_sold/occupancy/adr/room_revenue/fnb_revenue/...),
                           dimension (total/market_segment/room_type), dimension_key, value     ‹F: Budget›
                           — Ekran: Diğer → Bütçe (docs/10 §10.5); girilen satırlar dimension total, metric rooms_sold / room_revenue /
                             fnb_revenue / other_revenue (doluluk, ADR, toplam hesaplanır)
pms_manual_statistics:     id, property_id, business_date, code, name, value, created_by     ‹F: Manual Statistics›
                           — Ekran: Diğer → Manuel İstatistikler (docs/10 §10.6); kodlar pms_reason_codes kategori manual_statistic
pms_logbook_entries:       id, property_id, business_date, department, category, entry TEXT,
                           is_important, created_by, created_at, read_by JSON                ‹F: Logbook› — Vardiya defteri
pms_marketing_codes:       id, property_id, code, name, group                                ‹F: Marketing Info›
pms_profile_marketing_codes: profile_id FK, marketing_code_id FK                  PK(profile_id, marketing_code_id)
pms_attachments:           id, property_id, attachable_type (reservation / profile), attachable_id, category (identity / contract /
                           payment / correspondence / other), file_path (storage/app/private, uuid ad), file_name (temizlenmiş özgün ad),
                           mime (içerikten), size, description, uploaded_by, created_at, deleted_at, deleted_by, purged_at (kullanılmıyor: otel kararı, ekler silinmez)
                                                                                              ‹F: Linked Documents› (SORU-19/5, docs/22)
pms_scan_inbox:            id, property_id, original_name, file_path (storage/app/private/scans), sha256 (tesis başına tekil), mime, size,
                           received_at, ocr_status (pending / ok / invalid / no_mrz / failed / unavailable), ocr_error, mrz (JSON),
                           suggestions (JSON), score, status (pending / linked / ignored), profile_id, reservation_id, attachment_id,
                           auto_linked, linked_by, linked_at — kimlik / pasaport tarama kutusu (docs/23); silinmez
```

---

## O. Konferans, toplantı ve banket (Suite8 Conference & Catering)

Suite8 CCM modülünün karşılığı; Kamra'nın banket akışı (talep → teklif → etkinlik emri (BEO) → tahsilat → kapanış) örnek alındı.
Konaklamalı toplantılarda etkinlik rezervasyonu bir oda bloğuna (`pms_blocks`) bağlanır; faturalama etkinliğin ana folyosundan yapılır.

### O1. Salonlar
```
pms_function_spaces:          id, property_id, code, name, parent_id FK self null  — Bölünebilir salon / birleşik salon
                              is_combination BOOLEAN, floor_id FK null, area_m2, height_m null, has_daylight,
                              color, sort, is_active, timestamps, deleted_at          ‹F: Function Space Definition›
pms_seating_styles:           id, property_id, code, name (Tiyatro, Sınıf, U, Banket, Kokteyl, Toplantı masası) ‹F: Seating Arrangements›
pms_function_space_capacities: id, function_space_id FK, seating_style_id FK, capacity_min, capacity_max ‹F: Capacity Categories›
pms_function_space_rates:     id, function_space_id FK, period (hour/half_day/full_day/evening), amount,
                              currency_code, transaction_code_id FK, valid_from, valid_to ‹F: Function Space Rate Codes›
pms_event_attributes:         id, property_id, code, name, category (Teknik, Konfor…)  ‹F: Attributes, Attribute Categories›
pms_function_space_attributes: function_space_id FK, event_attribute_id FK, quantity null  PK(function_space_id, event_attribute_id)
```

### O2. Tanımlar
```
pms_event_types:              id, property_id, code, name (Toplantı, Düğün, Gala, Kokteyl, Seminer), event_group null ‹F: Event Types, Event Groups›
pms_event_statuses:           id, property_id, code, name (Prospect, Tentative, Definite, Actual, Cancelled, Lost),
                              blocks_space BOOLEAN — Salonu kapatır mı, is_final, sort  ‹F: Status Definition›
pms_competitors:              id, property_id, code, name                                  ‹F: Lost To›
pms_menu_categories:          id, property_id, code, name (Başlangıç, Ana yemek, Tatlı, İçecek)   ‹F: Menu Item Categories›
pms_menu_items:               id, property_id, menu_category_id FK, code, name, description, unit (kişi/adet/porsiyon),
                              price, cost null, transaction_code_id FK, is_active          ‹F: Menu Items, Menu Item Rates›
pms_menus:                    id, property_id, code, name, price_per_person, transaction_code_id FK, is_active ‹F: Standard Menus›
pms_menu_menu_items:          id, menu_id FK, menu_item_id FK, course SMALLINT, sort       ‹F: Menu Details›
pms_event_resources:          id, property_id, code, name (Projeksiyon, Mikrofon, Sahne), quantity_total,
                              price, period (event/day/hour), transaction_code_id FK      ‹F: Miscellaneous Items (CCM)›
pms_event_packages:           id, property_id, code, name (Tam gün toplantı paketi), price_per_person,
                              currency_code, is_active                                     ‹F: Conference Packages›
pms_event_package_elements:   id, event_package_id FK, element_type (space/menu/menu_item/resource/room),
                              element_id, quantity_per_person, amount, transaction_code_id FK ‹F: Package Events, Package Resources›
```

### O3. Etkinlik rezervasyonu (sözleşme başlığı)
```
pms_event_bookings:           id
                              property_id, booking_number UQ, name
                              event_status_id FK
                              profile_id FK (şirket / müşteri), agent_profile_id FK null, contact_profile_id FK null
                              block_id FK null              — Konaklama bloğu
                              sales_user_id FK users null   — Satış sorumlusu
                              start_date, end_date
                              attendees_expected SMALLINT
                              market_segment_id, source_code_id, channel_code_id FK null
                              currency_code
                              option_date DATE null, decision_date DATE null
                              cancellation_policy_id FK null, deposit_policy_id FK null
                              master_folio_id FK null       — Faturalama (pms_folios.type = event)
                              lost_to_competitor_id FK null, lost_reason_code_id FK null
                              notes TEXT null, legacy_id null
                              created_by, updated_by, timestamps, deleted_at          ‹F: CCM Booking›
pms_event_quotes:             id, event_booking_id FK, revision SMALLINT, total_amount, currency_code,
                              valid_until, status (draft/sent/accepted/rejected/expired), document_id FK null,
                              created_by, created_at                                       — Teklif revizyonları
pms_event_payment_schedules:  id, event_booking_id FK, due_date, amount, currency_code,
                              status (pending/paid/cancelled), paid_posting_id FK null     — Ödeme planı
```

### O4. Etkinlikler (fonksiyonlar) ve içerikleri
```
pms_events:                   id
                              event_booking_id FK, property_id
                              event_type_id FK, event_status_id FK
                              function_space_id FK, seating_style_id FK null
                              name
                              start_at, end_at              TIMESTAMP
                              setup_minutes, teardown_minutes SMALLINT
                              attendees_expected, attendees_guaranteed, attendees_actual SMALLINT
                              space_rate_amount DECIMAL(14,2) null, space_rate_period VARCHAR(10) null
                              is_space_shareable BOOLEAN
                              beo_number VARCHAR(20) null   — Etkinlik emri (BEO) no
                              notes TEXT null
                              created_by, timestamps
                              IX(function_space_id, start_at, end_at)  — Aynı salonda çakışma servis katmanında engellenir
pms_event_menus:              id, event_id FK, menu_id FK, covers SMALLINT, price_per_person, serve_at null, notes null
pms_event_items:              id, event_id FK, item_type (menu_item/resource/package/service/other), item_id null,
                              description, quantity, unit_price, transaction_code_id FK,
                              posted_posting_id FK null    — Faturalandığında
pms_event_tasks:              id, event_id FK, department (fnb/kitchen/technical/housekeeping/front_office/security),
                              description, due_at, status (open/done/cancelled), done_by null, done_at null
                              ‹F: Responsible Departments› — BEO görev listesi
```

Folyo bağlantısı: `pms_folios.type` değerlerine `event` eklenir; `pms_postings.event_id FK null` eklenir.
Etkinlik raporları (salon doluluğu, kişi başı gelir, kaybedilen işler) bu tablolardan üretilir.

---

## P. Kamra karşılaştırmasından eklenenler

Kamra'nın 148 veri tipi tek tek karşılaştırıldı ([09-kamra-karsilastirma.md](09-kamra-karsilastirma.md)). Eksik olan 26 tablo:

### P1. Kasa ve onay
```
pms_approval_requests:    id, property_id, type (allowance/adjustment/rate_override/refund/write_off/paid_out/ar_allocation),
                          approvable_type, approvable_id (folyo / rezervasyon / cari tahsilat), amount null, currency_code null,
                          reason_code_id FK null, reason TEXT, status (pending/approved/rejected/cancelled),
                          requested_by, requested_at, decided_by null, decided_at null, decision_note null
                          — Yetki sınırını aşan işlemler amire onaya gider (Kamra allowance_request). Kullanılmıyor: Suite8'de
                            karşılığı yok; amir onayı yetki + neden + denetim kaydıyla yerinde (docs/eksikler.md, Karar verilenler)
pms_cashier_terminals:    id, property_id, code, name (Resepsiyon 1, Resepsiyon 2), outlet_id FK null,
                          default_float DECIMAL(14,2), printer_name null, is_active
pms_cash_transfers:       id, property_id, business_date, kind (drop/transfer/float/bank_deposit),
                          from_shift_id FK null, to_shift_id FK null, currency_code, amount,
                          status (requested/received/cancelled), requested_by, requested_at, received_by null, received_at null, note null
                          — Kasadan kasaya / kasadan merkez kasaya para aktarımı
pms_currency_exchanges:   id, property_id, business_date, cashier_shift_id FK, profile_id FK null, folio_id FK null,
                          direction (buy/sell), currency_code, foreign_amount, exchange_rate, local_amount, fee_amount,
                          document_no, posted_by, created_at          ‹F: Currency Exchange› — Misafire döviz bozdurma
pms_security_deposits:    id, property_id, reservation_id FK, profile_id FK null, method (cash/card_preauth/transfer),
                          required_amount, collected_amount, withheld_amount, refunded_amount, currency_code,
                          status (required/collected/partially_refunded/refunded/withheld), reason null, evidence_path null,
                          refund_reference null, created_by, timestamps       — Hasar / teminat depozitosu
pms_security_deposit_movements: id, property_id, security_deposit_id FK, reservation_id FK, business_date,
                          kind (security_deposit_in/security_deposit_out/withhold), cashier_shift_id FK null,
                          transaction_code_id FK null, posting_id FK null, currency_code, amount, base_amount,
                          reference null, document_no (SD000123), posted_by, created_at
                          — Depozito alım / iadesi kasa vardiyasından geçer (yükümlülük, gelir değil); kesinti folyoya
pms_tax_withholdings:     id, property_id, ar_account_id FK, ar_payment_id FK null, invoice_id FK null, tax_id FK null,
                          label, rate, amount, withheld_on DATE, certificate_number null, certificate_date null,
                          status (pending/received/cancelled), cash_payment_id FK null (birlikte alınan tahsilat),
                          basis (net/tax/gross), base_amount, received_at, received_by FK null, created_by FK null
                          — Kurumların kestiği stopaj / tevkifat; ar_payment_id = stopajın kasasız tahsilat satırı (kod 906)
pms_payment_links:        id, property_id, folio_id FK null, reservation_id FK null, provider, amount, currency_code,
                          url, external_id, status (created/paid/expired/cancelled), paid_posting_id FK null,
                          expires_at, created_by, timestamps                  — Ön ödeme / depozito için ödeme bağlantısı
```

### P2. Çevrimiçi giriş (online check-in)
```
pms_precheckins:          id, reservation_id FK, token CHAR(64) UQ, status (sent/opened/submitted/verified/rejected),
                          sent_at, submitted_at null, verified_by null, verified_at null,
                          form_data JSON (kimlik, adres, geliş saati, istekler), signature_path null,
                          privacy_consent BOOLEAN, marketing_consent BOOLEAN, ip null
```

### P3. Fiyat yönetimi
```
pms_rate_guardrails:      id, property_id, room_type_id FK null, rate_code_id FK null, floor_price, ceiling_price,
                          weekdays TINYINT, is_active          — Elle fiyat girişinde alt/üst sınır (Kamra rate_guardrail)
pms_occupancy_rate_rules: id, property_id, rate_code_id FK, room_type_id FK null, basis (house/room_type), occupancy_from_pct,
                          action (amount/percent/rate_code), value null, target_rate_code_id FK null, is_active
                                                                — Doluluğa göre fiyat (Kamra hurdle_rate, Suite8 occupancy based rates; docs/22)
```

### P4. Kanal yöneticisi (sonraki aşama için şimdiden)
```
pms_channel_connections:  id, property_id, provider (channex/siteminder/hotelrunner/...), is_active, credentials JSON (şifreli),
                          external_property_id, endpoint null, webhook_secret null, sync_days SMALLINT, last_sync_at null
pms_channel_mappings:     id, channel_connection_id FK, room_type_id FK, rate_code_id FK null,
                          external_room_id, external_rate_id null
pms_channel_ari_queue:    id, channel_connection_id FK, date_from, date_to, kinds JSON (availability/rate/restriction),
                          status (queued/sent/failed), attempts, next_attempt_at null, sent_at null,
                          sent_values JSON null, error null, created_at      — Müsaitlik/fiyat gönderim kuyruğu
```

### P5. Kat hizmetleri, çamaşır, servis talebi
```
pms_hk_task_types:        id, property_id, code, name (Çıkış temizliği, Kalan oda, Akşam hazırlığı, Kontrol),
                          minutes SMALLINT, credits DECIMAL(4,1), requires_inspection BOOLEAN, same_day_turn_allowed BOOLEAN
pms_laundry_rates:        id, property_id, item_name, service_type (wash/dry_clean/iron), rate, express_rate,
                          transaction_code_id FK (510 Laundry), is_active
pms_laundry_orders:       id, property_id, reservation_id FK null, room_id FK null, order_type (guest/house),
                          status (collected/in_process/ready/delivered/cancelled), is_express, is_complimentary,
                          total, posted_posting_id FK null, collected_by, collected_at, ready_at null,
                          delivered_by null, delivered_at null, note null
pms_laundry_order_items:  id, laundry_order_id FK, laundry_rate_id FK, quantity, returned_quantity, rate, amount
                          — Çamaşırhane tabloları kullanılmıyor: otel kararı, çamaşırhane Simphony'den kaydedilir (RVC 9 → LAUN,
                            510–512; docs/04, docs/eksikler.md)
pms_service_request_events: id, service_request_id FK, kind (created/assigned/status_changed/comment/escalated),
                          from_value null, to_value null, note null, user_id null, created_at
```

### P6. Kontrol listeleri (SOP)
```
pms_checklist_templates:  id, property_id, key (check_in/check_out/night_audit/vip_arrival/event_beo/inspection), code null,
                          name, department null, room_type_id FK null (inspection: boş = bütün tipler), event_type_id FK null,
                          is_active, sort
pms_checklist_steps:      id, checklist_template_id FK, sequence, title, instruction TEXT null,
                          is_blocking BOOLEAN (inspection: zorunlu adım), due_offset_days SMALLINT null
pms_room_inspections:     id, property_id, room_id FK, template_id FK null, business_date, results JSON [{text, required, ok}],
                          passed, note null, inspected_by FK null, timestamps   — B5 oda kontrolü (Inspected); adımlar metniyle saklanır
pms_event_open_items:     id, event_booking_id FK, title, detail null, owner_side (hotel/client), due_date null,
                          price_impact DECIMAL(14,2) null, status (open/closed)   — Banket açık konular
```

### P7. Raporlama, bildirim, entegrasyon
```
pms_saved_reports:        id, property_id, user_id FK, title, is_shared, dataset, columns JSON, filters JSON,
                          group_by JSON, sort JSON, schedule (none/daily/weekly/monthly), schedule_time null,
                          recipients JSON null, last_sent_at null           — Kullanıcının kaydettiği rapor + e-posta zamanlama
                          — Rapor ekranında favoriler (docs/10 §10.7): dataset = rapor anahtarı, filters = {dates: relative|fixed,
                            from / to (iş gününe göre gün ya da tarih), room_type, user, unassigned, clean}; e-posta zamanlaması
                            Ayarlar → Zamanlanmış görevler'de (pms_scheduled_tasks), schedule alanları kullanılmıyor
pms_notifications:        id, property_id, module, subject, notifiable_type null, notifiable_id null, route null, created_at
pms_notification_reads:   notification_id FK, user_id FK, read_at                       PK(notification_id, user_id)
pms_webhooks:             id, property_id, label, url, events JSON, secret (şifreli), is_active,
                          last_status null, last_delivery_at null, consecutive_failures
pms_webhook_deliveries:   id, webhook_id FK, event, event_id, status (pending/sent/failed), attempts,
                          response_code null, duration_ms null, next_retry_at null, delivered_at null, last_error null, payload JSON
```

---

## Q. Rezervasyon seçenekleri (Suite8 Reservation → Options; kartta "Seçenekler" sekmesi, Alt+O)

Hepsi rezervasyon kartındaki tek sekmede, her biri ayrı bir bölüm; listeler kod tablolarından (Ayarlar → Kod tabloları).

| Bölüm | Tablo | Kural |
|---|---|---|
| Uyarılar (Alerts) | `pms_alerts` (`property_id`, alan: rezervasyon / giriş / çıkış) | Giriş ve çıkışta o alanın açık uyarıları gösterilir; çıkışta "yine de çık" ile geçilir (ilk isteğin alanları korunur). Kapatılan uyarı görünmez |
| Notlar | `pms_notes` (rezervasyona bağlı) + `pms_note_categories` (GEN, FO, HK, ACC) | Kategori, iç not, "girişte göster" (giriş uyarısına eklenir) |
| Özel istekler | `pms_reservation_special_requests` + `pms_special_requests` (HFL, QUI, NSM, BAB, HON, BIR, ALL) | Aynı istek bir kez; profil tercihleri tek düğmeyle kopyalanır |
| İkramlar (Amenities) | `pms_reservation_amenities` + `pms_amenities` (FRT, WIN, CAK, FLW) | Tarih konaklama içinde; bir kez / her gün; durum: beklemede → teslim / iptal. Kod tablosunda işlem kodu + fiyat varsa hizmet günü folyoya bir kez (teslimde ya da gece kapanışında); fiyatsız = ikram |
| Transferler | `pms_reservation_transports` + `pms_transport_types` (CAR, VAN, VIP, BUS) | Geliş / gidiş; alış zamanı geliş / çıkış gününün ±1 günü. Ücretli tip "yapıldı" ya da gece kapanışında folyoya bir kez |
| Kart ön provizyonu | `pms_billing_authorizations` | Kayıtlı kart (ödeme anahtarı) gerekir; önerilen tutar oda + sabit ücretler. İstendi → onaylandı (onay kodu zorunlu, 7 gün geçerli) / reddedildi; onaylı → bırakıldı. Çıkışta onaylılar bırakılır. İzin `reservations.authorization` |
| Güvence depozitosu | `pms_security_deposits` (`card_reference`) | Nakit / kart provizyonu / havale. Al, iade et, kes (kesinti gerekçe ister); elde olandan fazlası iade / kesilemez; durum kendiliğinden. Nakit / kart alım ve iade **açık kasa vardiyası** ister (kasa kapanışında ayrı satır, makbuz); kesinti seçilen gelir koduyla folyoya yazılır. Çıkışta elde tutulan tutar uyarı olarak gösterilir. İzin `reservations.security_deposit` |

Ücretli ikram / transfer ve güvence depozitosu SORU-11b ile kasaya / folyoya bağlandı.

**Depozito defteri → misafir defteri (SORU-6, Suite8):** ön ödeme depozito koduyla (992) folyoya `ledger = deposit` olarak yazılır. Girişte
her folyonun depozito defteri bakiyesi aktarım koduyla (904 Deposit transfer) iki satırla misafir defterine geçer: depozito defterine +X
(defter kapanır), misafir defterine −X (`kind = deposit_transfer`, `source = check_in`, vardiyasız — kasaya girmez). Folyo bakiyesi değişmez.
Bakiye sıfırsa yazılmaz (tekrar çağrı etkisiz). Değişiklik kaydı `deposit_transferred`. **Girişi geri al** açık aktarım satırlarını ters
kayıtla kapatır (`deposit_transfer_reversed`); depozito defteri kayıtları ve aktarım girişi geri almayı engellemez, gerçek harcama engeller.
**Depozito iadesi (HATA-120):** depozito koduyla eksi tutar (iade) folyonun depozito defterindeki tutarı aşamaz (`PostingService::payment`);
fazlası reddedilir. Girişten sonra depozito misafir defterine geçtiği için iade ödeme koduyla yapılır. Eşitlemede denetlenmez. Sınır döviz bazındadır: dövizli iade döviz tutarıyla aynı dövizdeki depozitoya, otel para birimindeki iade otel para birimindeki depozitoya bakar (TRY iadesi EUR depozitosundan yiyemez).
**Kartta depozito istekleri (HATA-126):** istek satırları nesnedir (`$d->id`); kopya aday listesinin döngü değişkeni ayrı (`$dup`). Depozito isteği olan kart testlerde `assertOk` ile denetlenir (hata sayfası şablon metnini de içerdiğinden yalnız `assertSee` yetmez).

## 3.1 Ana ilişkiler

```mermaid
erDiagram
    pms_properties ||--o{ pms_rooms : ""
    pms_room_types ||--o{ pms_rooms : ""
    pms_profiles ||--o{ pms_reservations : "ana misafir"
    pms_bookings ||--o{ pms_reservations : ""
    pms_blocks ||--o{ pms_reservations : "allotman"
    pms_reservations ||--|{ pms_reservation_nights : "gecelik"
    pms_reservations ||--o{ pms_reservation_guests : ""
    pms_rate_codes ||--o{ pms_rate_amounts : ""
    pms_reservations ||--o{ pms_folios : "pencere 1-8"
    pms_folios ||--o{ pms_postings : ""
    pms_transaction_codes ||--o{ pms_postings : ""
    pms_postings ||--o{ pms_posting_taxes : ""
    pms_folios ||--o{ pms_invoices : ""
    pms_invoices ||--o{ pms_invoice_lines : ""
    pms_ar_accounts ||--o{ pms_ar_invoices : ""
    pms_ar_payments ||--o{ pms_ar_allocations : ""
    pms_outlets ||--o{ pms_pos_postings : ""
    pms_pos_postings ||--o{ pms_postings : ""
    pms_night_audit_runs ||--o{ pms_night_audit_steps : ""
    pms_logo_export_batches ||--o{ pms_logo_export_lines : ""
```

## 3.2 Sayılar

| Modül | Tablo sayısı |
|---|---|
| A. Çekirdek (`users` dahil) | 15 |
| B. Envanter | 10 |
| C. Kodlar | 7 |
| D. Profiller (not tabloları genelleştirildi, üyelik tipi eklendi) | 12 |
| E. Fiyat, müsaitlik, promosyon, indirim | 20 |
| F. Rezervasyon | 14 |
| G. Kasa | 12 |
| H. Cari | 5 |
| I. Gece kapanışı | 6 |
| J. Kat hizmetleri | 6 |
| K. Simphony | 8 |
| L. Logo | 3 |
| M. Entegrasyon | 5 |
| N. Suite8 işlev kapsamı (N1–N8) | 40 |
| O. Konferans ve banket | 23 |
| P. Kamra karşılaştırması (P1–P7) | 26 |
| **Toplam** | **212** |

## 3.3 Fidelio uyumlu view'lar (PROISV ile aynı ad ve kolonlar)

Tablolar düzenli (normalize) kalır. Fidelio'daki **PROISV şemasının 13 view'ı**, RS PMS'te **aynı adla ve aynı kolon adlarıyla**
salt okunur view olarak yeniden oluşturulur. Böylece bugün bu view'lardan okuyan rapor, Excel ve yazılımlar yalnız bağlantı adresi
değiştirilerek çalışmaya devam eder; paralel çalışmada iki sistem aynı sorguyla karşılaştırılır.

| View | Satır birimi | Kolon | Kaynak tablolar |
|---|---|---|---|
| `PRO_ISV_POSTINGS` | Folyo kaydı | 45 | pms_postings, pms_transaction_codes, pms_folios, pms_cashiers, pms_reservations, pms_rooms, pms_profiles |
| `PRO_ISV_RESERVATIONINFO` | Rezervasyon × gece | 122 | pms_reservations, pms_reservation_nights, pms_profiles, pms_rate_codes, pms_market_segments, pms_market_groups, pms_source_codes, pms_channel_codes, pms_room_types, pms_room_classes, pms_bookings, pms_blocks, pms_postings |
| `PRO_ISV_RESERVATIONREVENUE` | Rezervasyon / rezervasyonsuz hesap × gün | 86 | pms_postings (gelir kovaları), pms_reservations, pms_reservation_nights, pms_folios, pms_blocks |
| `PRO_ISV_PROFILEINFO` | Profil (birincil adres/iletişim) | 52 | pms_profiles, pms_profile_addresses, pms_profile_communications, pms_profile_identities |
| `PRO_ISV_IND_FAM_LINKS` | Profil bağlantısı | 8 | pms_profile_relations, pms_profiles |
| `PRO_ISV_MEMBERCARDINFO` | Üyelik kartı | 5 | pms_profile_memberships, pms_membership_types |
| `PRO_ISV_MULTIGUEST_LIST` | Rezervasyon × ek misafir | 2 | pms_reservation_guests |
| `PRO_ISV_PROMOTIONS` | Gece × promosyon | 9 | pms_reservation_night_promotions, pms_promotions |
| `PRO_GIYKIMBIL` | Kimlik bildirimi satırı | 38 | pms_reservation_guests, pms_profiles, pms_profile_identities, pms_reservations |
| `PRO_ISV_DAILY_ROOMBED_RMTYP` | Oda tipi × gün | 7 | pms_rooms, pms_room_types, pms_room_classes |
| `PRO_ISV_OOOROOMBEDS_ROOMTYPE` | Oda tipi × gün | 9 | pms_room_outages, pms_room_types |
| `PRO_ISV_VIRTUALNUMBERS` | Rezervasyon × dahili no | 3 | pms_virtual_number_assignments, pms_virtual_numbers |
| `PRO_ISV_SAMPLE_INHOUSE` | İçerideki rezervasyon | 5 | pms_reservations (Fidelio'da geçersiz olan örnek; RS PMS'te çalışır hali) |

Kurallar:
- Kolon **adları, sırası ve anlamı** Fidelio ile aynıdır. Kod değerleri de Fidelio'daki gibi döner
  (ör. `RESERVATIONSTATUS` 0/1/3, `CALCULATEDSTATUS` 0–13, `PROFILE_INTERNALCATEGORY` 1–6, `CDT` 1/5, `SEX` 1/2/3).
  Dönüşüm tabloları: [fidelio/README.md](fidelio/README.md). Kolon karşılıkları: [fidelio/kolon-kolon.md](fidelio/kolon-kolon.md).
- Fidelio kimlikleri (`*_ID`) aktarılan kayıtlarda `legacy_id`'den, RS PMS'te açılan yeni kayıtlarda RS PMS `id`'sinden gelir.
- **Uygulama:** View'lar ana veritabanında `pro_isv_*` adlarıyla migration ile oluşturulur
  (`app/Support/Database/ProisvViews.php`). Her test çalışmasında 13 view'ın kolonlarının Fidelio'daki 391 kolonla
  ad ve sıra olarak birebir aynı olduğu doğrulanır (`tests/Fixtures/proisv_columns.php`).
- **Geri alınan geceler (HATA-102, Varsayılan (Suite8)):** `pro_isv_reservationinfo`'da gece durumu sütunu yoktur (tüketiciler
  `RESERVATIONSTATUS`'a bakar); etkin rezervasyonda kısaltmayla geri alınan ön faturalı ("cancelled") geceler görünümden çıkarılır,
  iptal / no-show rezervasyonun geceleri Fidelio'daki gibi durur (`ProisvViews::$excludeReleasedNights`, geçiş
  `2026_12_21_230000_proisv_views_exclude_released_nights`, down() eski tanımı kurar). Diğer view'lar değişmedi:
  `pro_isv_reservationrevenue` kayıtlardan (posting) üretilir, `pro_isv_promotions` canlanan gecede yeniden yazılır.
- **Sunucu:** `database/sql/proisv-schema.sql` bir kez çalıştırılarak Fidelio'daki gibi ayrı bir `proisv` şeması
  (büyük harfli `PRO_ISV_*` adlarıyla) ve yalnız okuma yetkili `proisv_okuma` kullanıcısı açılır.
- **Kişisel veri:** `TCKIMLIKNO`, `TCIDNO`, `PERSONAL_DOC_NUMBER` kolonları view'da boş döner (numara düz olsa da, docs/27 §27.9, salt okur kullanıcıya açılmaz);
  kimlik bildirimi gibi işler bu numarayı uygulama üzerinden (yetki kontrolüyle) alır.
- **Doğrulanacak kodlar:** `POSTING_LEDGERSTATUS` (aktarılan kayıtlarda Fidelio'nun ham değeri döner), `KIMLIKBELGESITURU`, `RATECODE_BOARDTYPE`
  değer listeleri Fidelio'daki gerçek değerlerle paralel çalışmada karşılaştırılacak.
- Ek gereken raporlar için V8LIVE'daki diğer view'ların (`PRO_YEARVIEW_NEW`, `PRO_EXCHANGERATES`, `PRO_DAILYROOMRATETOTAL` vb.)
  karşılığı da aynı yöntemle eklenebilir.

### Sözleşme kuru (2026_12_31_160000_contract_exchange_rate)

- `pms_reservations.fx_contract_date` (date, boş = sözleşme yok): sözleşme kurunun günü; `fx_refresh_at_check_in` (bool, boş = fiyat kodu),
  `fx_refresh_method` (string 30), `fx_refresh_value` (smallint), `fx_refresh_day` (tinyint 1–7) — boş = fiyat kodundan / genel ayardan.
- `pms_rate_codes.fx_refresh_method`, `fx_refresh_value`, `fx_refresh_day` (boş = genel ayar); girişte yenile: `refresh_exchange_at_checkin`.
