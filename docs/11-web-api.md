# 11. Web API (v1)

Otelin web sitesi **ayrı bir projedir**; oda tiplerini, online fiyatları ve müsaitliği bu API'den okur. Web sitesi PMS veritabanına
doğrudan bağlanmaz: veritabanı iç ağda kalır, fiyat kuralları tek yerde (PMS) çalışır, web sitesi yalnız izin verilen bilgiyi görür.

- Adres: `https://<pms-sunucusu>/api/v1/...`
- Biçim: JSON (UTF-8). Tarihler `YYYY-MM-DD`, tutarlar ondalık sayı (nokta ile).
- Sürüm: adresteki `v1`. Geriye uyumsuz değişiklik yeni sürümle (`v2`) gelir; v1'e alan eklenebilir, alan çıkarılmaz.
- Hız sınırı istemci anahtarına bağlıdır, okuma ve yazma ayrı sayılır: dakikada 120 okuma (GET), 30 yazma (rezervasyon açma / iptal);
  aşılırsa `429`. İstemciye özel sınır `pms_api_clients.read_per_minute` / `write_per_minute` (boşsa varsayılan; Ayarlar → Web API Anahtarları).

## 11.1 Kimlik doğrulama

Her istemcinin (web sitesi, ileride kanal yöneticisi) kendi anahtarı vardır. Anahtar sunucuda açılır, **yalnız bir kez gösterilir**;
veritabanında yalnız özeti (SHA-256) saklanır. Güvenlik G-5: anahtar varsayılan **365 gün** geçerlidir (`--days=N`, `--days=0` süresiz);
süresi dolan anahtar `401` alır, `--list` bitiş tarihini gösterir. Süre dolmadan yeni anahtar açılıp web sitesine yazılır, eskisi `--revoke` ile kapatılır.

**Ekran (H2-11):** Ayarlar → Arayüzler ve aktarım → **Web API Anahtarları** (`/settings/api-clients`, yetki `setup.api_clients`: SUP, IT1).
Liste (kapsam, anahtarın başı, durum, bitiş, son kullanım, dakikadaki sınırlar), yeni anahtar, ad / sınır değişikliği ve iptal. Yeni anahtar
yalnız açıldıktan sonraki ilk sayfada görünür. Kapsam ve süre sonradan değişmez; iptal edilen anahtar listede kalır, yeniden açılmaz. Oluşturma,
değişiklik ve iptal değişiklik kaydına girer (`api_client`); anahtar ve özeti kayda yazılmaz.

Aynı işlem komut satırından (aynı kurallar, `App\Domain\Core\Services\ApiClientService`):

```bash
php artisan pms:api-client "Web sitesi"
```
```bash
php artisan pms:api-client --list
```
```bash
php artisan pms:api-client --revoke=1
```

Her istekte başlık:

```
Authorization: Bearer rspms_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
Accept: application/json
```

Anahtarın kapsamı `--scope` ile verilir: `web` (varsayılan: oda tipi, fiyat, müsaitlik, rezervasyon) ya da `rooms` (oda otomasyonu, §11.6);
biri diğerinin uçlarına erişemez (`403`). `--list` kapsamı da gösterir.

Anahtar web sitesinin **sunucu tarafında** (ör. `.env`) tutulur; tarayıcıya ya da JavaScript'e konmaz.
Anahtar yoksa ya da kapatılmışsa cevap `401 {"error": "unauthorized"}`.

## 11.2 Neler döner

- **Oda tipleri:** PMS'te "online satılabilir" işaretli, aktif, sanal olmayan oda tipleri (liste, müsaitlik ve rezervasyon uçlarında aynı kural).
- **Fiyat kodları:** Ayarlar → Fiyat kodları'nda **"Online / Web (OTA)"** işaretli ve aktif kodlar. Online'a ayrı fiyat
  (ör. `27WEB`) tanımlanır ve yalnız o işaretlenir; acenta / şirket / complimentary kodları web'de görünmez.
- **Fiyat:** PMS'in rezervasyonda kullandığı hesapla aynıdır (dönem, oda tipi, kişi sayısı, Default, hafta sonu fiyatı, çocuk yaş kategorisi).
- **Kurallar:** satış dönemi (Startsell / Endsell bugüne göre), en az / en çok gece, erken rezervasyon günleri, oda tipinin kişi kapasitesi.

## 11.3 Uçlar

### GET /api/v1/room-types

```json
{
  "data": [
    {
      "code": "YMF", "name": "Deluxe,Dağ,French", "description": null,
      "max_adults": 2, "max_children": 0, "max_occupancy": 2, "rooms": 35,
      "features": [{ "code": "MV", "name": "Mountain View" }, { "code": "FB", "name": "French Bed" }]
    }
  ]
}
```

### GET /api/v1/rate-codes

```json
{
  "data": [
    {
      "code": "27IND", "name": "2027 IND", "board": "HBD", "board_name": "Half Board Dinner", "currency": "EUR",
      "sell_from": "2026-01-01", "sell_to": "2027-12-31", "min_nights": 2, "max_nights": null,
      "min_advance_days": null, "max_advance_days": null
    }
  ]
}
```

### GET /api/v1/availability

| Parametre | Zorunlu | Açıklama |
|---|---|---|
| `arrival` | evet | Giriş tarihi (`2027-03-10`); bugünden önce olamaz |
| `departure` | evet | Çıkış tarihi; girişten sonra, en çok 30 gece |
| `adults` | evet | Yetişkin sayısı (1–8) |
| `children` | hayır | Çocuk yaşları, virgülle (`5,9`); yaş kategorisine (CA1, CA2, CA3) PMS çevirir; kategorisi olmayan yaş en büyük kategoriye sayılır |
| `room_type` | hayır | Yalnız bu oda tipi (`YMF`) |
| `rate_code` | hayır | Yalnız bu fiyat kodu |

Örnek: `GET /api/v1/availability?arrival=2027-03-10&departure=2027-03-13&adults=1&children=9`

```json
{
  "arrival": "2027-03-10", "departure": "2027-03-13", "nights": 3, "adults": 1, "children": [9],
  "data": [
    {
      "room_type": "YMF", "name": "Deluxe,Dağ,French", "available": 12,
      "rates": [
        {
          "rate_code": "27IND", "rate_name": "2027 IND", "board": "HBD", "currency": "EUR",
          "total": 2160.00,
          "nightly": [
            { "date": "2027-03-10", "amount": 720.00 },
            { "date": "2027-03-11", "amount": 720.00 },
            { "date": "2027-03-12", "amount": 720.00 }
          ],
          "total_base_currency": 119656.87, "base_currency": "TRY"
        }
      ]
    }
  ]
}
```

- `available`: konaklama gecelerinin en düşük müsait oda sayısı (kesin rezervasyonlar, kesin bloklar ve arızalı odalar düşülmüş).
  `0` ise oda tipi o tarihlerde dolu; web sitesi "dolu" gösterir.
- Bir fiyat kodu, gecelerden birinde fiyatı yoksa o oda tipi için listelenmez. Hiç fiyatı olmayan oda tipi listede yer almaz.
- `total_base_currency`: fiyat kodu döviz ise, PMS'teki günün **Ratecode Rate** kuruyla TL karşılığı (Ayarlar → Döviz kurları).
- `nightly.amount` pansiyon (kahvaltı / akşam yemeği) dahil gece fiyatıdır.
- Günlük fiyat kısıtlamasına (kapalı, girişe / çıkışa kapalı, gece ve erken rezervasyon sınırı; docs/21) uymayan fiyat kodu o oda tipi için listelenmez.

## 11.4 Hatalar

Bütün hatalar tek biçimdedir: `{"error": "<kod>", "message": "..."}`; alan hatalarında ek olarak `"errors"` (alan adı → iletiler).
İstemci `error` koduna bakar, `message` insan içindir (İngilizce).

| Kod | Ne zaman | Gövde |
|---|---|---|
| 400 | `Content-Type: application/json` ama gövde çözülemiyor ya da JSON nesnesi değil (alan kontrolünden önce; GET etkilenmez) | `{"error": "invalid_json", "message": "Request body is not valid JSON: ..."}` |
| 401 | Anahtar yok / yanlış / kapatılmış | `{"error": "unauthorized", "message": "..."}` |
| 403 | Anahtarın bu uca kapsamı yok (§11.6) | `{"error": "forbidden", "message": "..."}` |
| 404 | Bilinmeyen uç, oda ya da rezervasyon | `{"error": "not_found", "message": "..."}` |
| 405 | Uç bu yöntemi kabul etmiyor | `{"error": "method_not_allowed", "message": "..."}` |
| 409 | Satılamıyor / dolu / fiyat yok / reddedildi (§11.5) | `{"error": "not_sellable" \| "not_available" \| "no_rate" \| "rejected" \| "too_late" \| "already_cancelled", "message": "..."}` |
| 422 | Parametre hatalı (alan hatası, tarih, kişi sayısı, 30 geceden uzun, geçmiş tarih) | `{"error": "validation", "message": "...", "errors": {"alan": ["..."]}}` (`errors` yalnız alan hatalarında) |
| 429 | Hız sınırı aşıldı | `{"error": "too_many_requests", "message": "..."}` + `Retry-After` başlığı |
| 503 | Web rezervasyonu ayarlanmamış (§11.5) | `{"error": "not_configured", "message": "..."}` |
| 500 | Beklenmeyen sunucu hatası | `{"error": "server_error", "message": "Server error."}` |

Güvenlik: `APP_DEBUG=true` olsa bile `/api/*` cevaplarında iz (trace), dosya yolu ya da istisna sınıfı bulunmaz; ayrıntı yalnız
`storage/logs`'a yazılır. Canlıda yine de `APP_DEBUG=false` olmalıdır (docs/15 §15.8; `scripts/guncelle.sh` aksi halde uyarır).

## 11.5 Rezervasyon (v1.1)

Ön koşul: **Ayarlar → Rezervasyon seçenekleri → Web sitesi rezervasyonları**'nda rezervasyon tipi, pazar ve kaynak kodu seçilir
(ör. GTD / IND / DIR ya da otelin web kodları). Seçili değilse uçlar `503 {"error": "not_configured"}` döner.
Yeni web rezervasyonunun durumu aynı ekrandan: kesin (`confirmed`) ya da opsiyon (`tentative`). Ön büro web'den gelenleri
**Navigatör → Web (7 gün)** görünümünde görür.

### POST /api/v1/reservations

```json
{
  "external_reference": "W-1001",
  "arrival": "2027-03-10", "departure": "2027-03-13",
  "adults": 2, "children": [9],
  "room_type": "YMF", "rate_code": "27IND",
  "guest": { "last_name": "Weber", "first_name": "Anna", "email": "anna@example.com", "phone": "+49 151 000 000", "nationality": "DE", "language": "de" },
  "eta": "18:30", "comments": "Sea view if possible"
}
```

Cevap `201`:

```json
{ "data": { "confirmation_number": "000123", "status": "confirmed", "external_reference": "W-1001", "arrival": "2027-03-10", "departure": "2027-03-13",
  "nights": 3, "room_type": "YMF", "rate_code": "27IND", "adults": 2, "children": 1, "currency": "EUR", "total": 1920.00, "guest": "Weber, Anna",
  "cancellation_number": null } }
```

- **Fiyat PMS'te hesaplanır**; web'in tutarı gönderilmez / kullanılmaz. `total` PMS'in kesin tutarıdır, web sitesi bunu gösterir.
- `external_reference` web sitesinin kendi rezervasyon numarasıdır; aynı numarayla tekrar gelirse yeni rezervasyon açılmaz, aynısı `200`
  ve `"duplicate": true` ile döner (bağlantı koparsa web sitesi güvenle yeniden dener).
- Aynı e-posta **ve aynı soyadla** (büyük / küçük harf ve aksan farkı yok) kayıtlı bireysel profil varsa o kullanılır, yoksa yeni profil açılır.
  Aynı adresle başkası adına yapılan rezervasyon o kişinin profiline yazılmaz.
- Aynı `external_reference` ile aynı anda gelen istekler de tek rezervasyon açar (tekil anahtar `web_reference`).
- Kurallar: oda tipi online satılabilir, fiyat kodu "Online / Web" işaretli ve aktif, kişi sayısı oda kapasitesi içinde (en çok yetişkin, en çok çocuk — 0 ise ayrı sınır yok — ve toplam kişi; tek kural `RoomType::exceeded`, ekranlar aynı kuralla yalnız uyarır), geçmiş tarih ve 30 geceden uzun olamaz,
  oda tipinde müsait oda olmalı, her gece fiyatı bulunmalı.

### GET /api/v1/reservations/{onay no}?last_name=Weber

Rezervasyonun güncel durumu (aynı biçim). Soyad eşleşmezse ya da rezervasyon web'den gelmemişse `404`.

### POST /api/v1/reservations/{onay no}/cancel

Gövde: `{"last_name": "Weber"}`. Giriş gününden önce iptal edilir (iptal nedeni "Misafir iptal etti", iptal numarası verilir).
Ceza folyoya yazılamazsa iptal de yapılmaz: `409 {"error": "rejected"}`.
Giriş günü ve sonrasında `409 {"error": "too_late"}` — otel iptal eder.
Zaten iptal edilmiş rezervasyon yeniden iptal edilirse `409 {"error": "already_cancelled", "message": "...", "cancellation_number": "..."}`
döner; ceza / ödeme yeniden yazılmaz (aynı anda gelen iki istekte de ikincisi bu cevabı alır).

- İptal politikası cezası (docs/22) ön büro iptalindeki gibi hesaplanır ve **her zaman yazılır**: ön büro penceresindeki "cezayı yaz"
  kutusu yoktur.
  - Ceza 1. pencereye ceza departman koduyla yazılır (`source = cancellation_penalty`, kayıt notu `via api`). Denetim kaydı
    `cancellation_penalty` içinde `via: api` bulunur.
- Cevap rezervasyon biçimindedir; ek olarak `penalty_amount` (ceza yoksa 0) ve `penalty_currency` (otel para birimi, ceza yoksa `null`)
  döner:

```json
{ "data": { "confirmation_number": "000123", "status": "cancelled", "...": "...", "penalty_amount": 640.00, "penalty_currency": "EUR" } }
```

- Ceza yazılamazsa (ceza departman kodu tanımlı değil) iptal de geri alınır ve `409 {"error": "rejected"}` döner.

### Hatalar (rezervasyon)

| Kod | Ne zaman |
|---|---|
| 409 `not_available` | Oda tipi o tarihlerde dolu |
| 409 `no_rate` | Gecelerden birinde fiyat yok |
| 409 `not_sellable` | Fiyat kodu kuralı ya da günlük fiyat kısıtlaması (docs/21) bu tarihlere izin vermiyor |
| 409 `too_late` | İptal giriş günü ya da sonrasında |
| 422 | Alan hatası, bilinmeyen oda tipi / fiyat kodu, geçmiş tarih, kapasite |
| 503 `not_configured` | Web rezervasyon kodları ayarlanmamış |

Hız sınırı: rezervasyon açma ve iptal için dakikada 30 istek.

## 11.6 Oda servis işaretleri — oda otomasyonu / KNX (Parti 7)

Suite8'deki **Make Up Room (MUR)** ve **Do Not Disturb (DND)** oda servis işaretleri. Kat durumundan (Clean / Dirty / Inspected,
OOO / OOS) bağımsızdır; odada en çok bir işaret olur (DND açılınca MUR kapanır, MUR açılınca DND kapanır — oda panelindeki gibi son
basılan geçerli). Kat hizmeti odayı Clean / Inspected yapınca MUR, check-out ve oda değişiminde (eski oda) ikisi de kendiliğinden kalkar.
İşaret Kat Hizmetleri ekranında (Alt+M / Alt+D / Alt+K, süzgeç Alt+9 / Alt+0), oda planında, telefon ekranında ve House Status'ta görünür.

**Anahtar ayrı ve kapsamlıdır.** Oda otomasyonu için yalnız `rooms` kapsamlı anahtar açılır; bu anahtar rezervasyon / fiyat uçlarına
erişemez, web sitesi anahtarı da oda işaretlerine erişemez (`403 {"error": "forbidden"}`). Kapsamdan önce açılmış anahtarlar `web` sayılır.

```bash
php artisan pms:api-client "KNX gateway" --scope=rooms
```

Okuma dakikada 120, yazma dakikada 30 istek (istemciye özel sınır `pms_api_clients.read_per_minute` / `write_per_minute`).
Oda başına bir anahtar basımı bir istek olduğundan bu yeter; toplu ilk eşitleme gerekiyorsa istemcinin yazma sınırı yükseltilir.

### POST /api/v1/rooms/{oda no}/service-flags

```json
{ "flag": "MUR", "state": "on" }
```

`flag`: `MUR` | `DND`, `state`: `on` | `off` (büyük / küçük harf fark etmez). Cevap `200`:

```json
{ "data": { "room": "1102", "flag": "MUR", "set_at": "2026-12-17T10:42:05+02:00", "source": "api", "source_name": "KNX gateway" }, "changed": true }
```

- **İdempotent:** aynı istek tekrar gelirse bir şey değişmez, `"changed": false` döner (ağ geçidi güvenle yeniden dener).
- `state: off` yalnız o işareti kapatır: oda DND iken `MUR off` gelirse DND kalır (`changed: false`).
- `data.flag` odanın işlemden sonraki işaretidir (`null` = işaret yok).
- Her değişiklik oda servis işareti geçmişine (`pms_room_service_flag_logs`: kaynak `api`, istemci adı) ve değişiklik kaydına
  (kaynak `api`) yazılır.
- Hatalar: `404 {"error": "not_found"}` bilinmeyen oda; `422 {"error": "validation", "errors": {...}}` geçersiz `flag` / `state`; `401` anahtar yok; `403` anahtarın `rooms` kapsamı yok.

### GET /api/v1/rooms/service-flags

İşaretli odalar (işaretsiz odalar listelenmez):

```json
{ "data": [ { "room": "1102", "flag": "DND", "set_at": "2026-12-17T10:45:00+02:00", "source": "user", "source_name": null } ],
  "as_of": "2026-12-17T10:50:00+02:00" }
```

`source`: `user` (PMS ekranı), `api`, `interface`, `system` (otomatik kaldırma). Ağ geçidi açılışta bunu okuyup panel ışıklarını eşitleyebilir.

### Örnek: KNX ağ geçidi / Node-RED

Oda panelindeki MUR / DND düğmesi KNX grup adresine yazar; KNX IP ağ geçidini dinleyen Node-RED akışı PMS'e iletir:

```
[knx-ultimate in: 1/1/102 "1102 MUR"] → [function] → [http request POST] → [debug]
```

`function` düğümü (grup adresinden oda ve işarete; değer 1 = açık, 0 = kapalı):

```js
// msg.knx.destination "1/1/102" → oda 1102, MUR; "1/2/102" → oda 1102, DND (otelin KNX adres planına göre uyarlanır)
const [main, middle, sub] = msg.knx.destination.split('/').map(Number);
const room = String(1000 + sub);                 // örnek eşleme
msg.url = `https://pms.rockshotel.local/api/v1/rooms/${room}/service-flags`;
msg.method = 'POST';
msg.headers = { 'Authorization': 'Bearer ' + env.get('RSPMS_ROOMS_KEY'), 'Accept': 'application/json', 'Content-Type': 'application/json' };
msg.payload = { flag: middle === 1 ? 'MUR' : 'DND', state: msg.payload ? 'on' : 'off' };
return msg;
```

Aynı istek komut satırından:

```bash
curl -sS -X POST https://pms.rockshotel.local/api/v1/rooms/1102/service-flags \
  -H "Authorization: Bearer $RSPMS_ROOMS_KEY" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"flag":"DND","state":"on"}'
```

Anahtar Node-RED'in ortam değişkeninde / kimlik bilgisi düğümünde tutulur, akış dosyasına yazılmaz. PMS'ten panele geri bildirim
(ör. kat hizmeti MUR'u kapatınca panel ışığının sönmesi) için ağ geçidi `GET /rooms/service-flags`'i aralıkla okur; PMS'in
olay göndermesi (webhook) "Bekliyor" listesinde.

## 11.7 Sırada

| Uç | Ne yapacak | Not |
|---|---|---|
| `GET /api/v1/calendar` | Ay takvimi: gün gün en düşük fiyat ve müsaitlik | Web sitesinin takvim görünümü için |
| Ödeme | Sanal POS ön provizyon / ödeme bilgisi | Otelin kararına göre; kart bilgisi PMS'e gelmez, yalnız ödeme sağlayıcısının işlem numarası |
