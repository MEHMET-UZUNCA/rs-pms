# 21 — Fiyat kısıtlamaları (parti 6, Suite8 Rate Restrictions)

Suite8 davranışı esas alınır. Fiyat kodunun kendi satış kuralları (satış dönemi, en az / en çok gece, erken rezervasyon günleri;
Ayarlar → Fiyat kodları) yerinde kalır. Günlük kısıtlamalar bunlara **ek** olarak denetlenir.

## 1. Veri

- Tablo `pms_rate_restrictions` ilk şemada vardı ama kullanılmıyordu. Bu partide kullanılmaya başlandı; şema değişmedi.
  Göç `2026_12_19_100000_rate_restrictions_date_index` yalnız tarih indeksi ekler (`property_id, date`).
- Bir satır şu kapsamı kısıtlar: fiyat kodu × oda tipi × gün.
  - Fiyat kodu boşsa kısıtlama bütün fiyat kodlarına uygulanır; oda tipi boşsa bütün oda tiplerine uygulanır.
- Alanlar:
  - `is_closed`: satışa kapalı.
  - `closed_to_arrival` (CTA): o gün giriş yapılamaz.
  - `closed_to_departure` (CTD): o gün çıkış yapılamaz.
  - `min_los` / `max_los`: en az / en çok gece.
  - `min_advance_days` / `max_advance_days`: en az / en çok kaç gün önceden rezervasyon yapılabileceği.

## 2. Kurallar

- Bir güne uyan bütün satırlar (kodun kendisi ve "bütün kodlar"; tipin kendisi ve "bütün tipler") birleşir ve en sıkı olanı geçerli olur:
  - Kapalı, CTA ve CTD satırlardan herhangi birinde işaretliyse geçerlidir.
  - En az değerlerin büyüğü, en çok değerlerin küçüğü alınır.
- **Kapalı:** konaklamanın gecelerinden (geliş … ayrılıştan bir önceki gün) biri kapalıysa satılmaz.
- **CTA** geliş gününün satırından, **CTD** ayrılış gününün satırından okunur.
- Gece sayısı ve erken rezervasyon sınırları **geliş gününün** satırından okunur (Suite8 gibi). Önceden gün sayısı iş gününe göre hesaplanır.
- **Türetilmiş fiyat kodu (Suite8 derived rate):** kodun kendi satırı olmayan günde üst kodun (ve onun üstünün, en çok 5 kademe)
  kısıtlamaları geçerlidir. Örneğin üst kodun CTA günü türetilmiş kod da o gün geliş için satılmaz. Kodun o gün kendi satırı varsa
  (hangi oda tipi kapsamında olursa olsun) üst kodun satırları o gün yok sayılır (override). "Bütün kodlar" satırları her zaman geçerlidir.

## 3. Denetim

- Kısıtlamalar `BookingRules::rateIssues` içinde denetlenir; fiyat kodu kurallarıyla aynı yoldan geçer:
  - **Rezervasyon kartı** (yeni ya da değişen tarih, fiyat kodu, oda tipi, firma / acenta):
    - Kısıtlamaya uymayan kayıt uyarıyla durur.
    - `reservations.rate_override` yetkisi olan kullanıcı "Yine de kaydet" ile kaydedebilir. Bu durumda denetim kaydına
      `rate_rules_override` yazılır (fiyat kodu ve aşılan kurallar).
    - Sonradan eklenen kısıtlama var olan kaydı kilitlemez: kayıt düzenlenirken yalnız **tarih, fiyat kodu ya da oda tipi** değişince
      denetlenir. Oda atama, not, kişi sayısı, firma / acenta değişikliği serbesttir (firma / acenta değişince yalnız anlaşmalı fiyat denetlenir).
  - **Her tarih değişikliği (HATA-141) — Varsayılan (Suite8):** kural `ReservationService::changeDates` içinde de uygulanır; Room Rack
    sürükle / uzat, kart, blok ve API tarih değişikliği aynı yoldan geçer. Yetkisiz kullanıcının taşıması reddedilir (işaret yok sayılır);
    `reservations.rate_override` yetkilisine Room Rack "Fiyat kuralı dışında taşınsın mı?" diye sorar, onaylanınca taşır ve
    `rate_rules_override` yazılır (aynı istekte bir kez). Gece kapanışının içerideki misafiri uzatması sistem işlemidir, muaftır.
  - **Hızlı rezervasyon** (fiyat / müsaitlik sorgusu): oda tipi satırında kısıtlama nedeni kırmızı yazılır ve satır soluk görünür.
    Konaklama tarihleri için fiyatı olmayan oda tipi (tutar "—") "Müsait değil" yazar ve rezervasyon düğmesi gösterilmez — Varsayılan (Suite8).
  - **Web API:**
    - `GET /availability` kısıtlı fiyat kodunu ilgili oda tipi için listelemez.
    - `POST /reservations` kısıtlı kaydı `409 not_sellable` ile reddeder.
- Fidelio eşitlemesi, aktarım ve demo verisi muaftır (`BookingRules::exempt`).

## 4. Ekran (Ayarlar → Fiyat Kısıtlamaları, `/settings/rate-restrictions`, yetki `setup.rate_restrictions`)

- **Takvim:** satırlarda oda tipleri, sütunlarda günler gösterilir (14 / 31 / 62 gün). Üstteki "Bütün tipler" satırı tip seçilmeden
  girilmiş kısıtlamaları gösterir.
  - Takvim seçilen fiyat kodunun kapsamını gösterir; "Bütün fiyat kodları" seçilince kodsuz satırlar görünür.
  - Kısaltmalar: `X` kapalı, `CTA`, `CTD`, `2-7` en az–en çok gece, `A3-90` en az–en çok gün önceden.
  - Hücrenin üzerine gelince ayrıntı görünür.
- **Toplu giriş:**
  - Başlangıç ve bitiş tarihi, haftanın günleri, fiyat kodu (boş = hepsi) ve oda tipi (boş = hepsi) seçilir.
  - **Uygula** seçilen günlerde o kapsamın satırını verilen değerlerle değiştirir. Bütün değerler boşsa satır silinir.
  - **Temizle** seçilen günlerde o kapsamın satırlarını siler. İleti silinen satır sayısını verir (gün sayısını değil).
  - Sınırlar: aralık iş gününden önce başlayamaz, bir seferde en çok 400 gün girilir, en çok değeri en az değerinden küçük olamaz.
  - Her toplu giriş denetim kaydına yazılır.
- Varsayılan yetki: SUP, IT1, FOM, SLM. Otelde ayrı bir gelir / satış müdürü rolü (RSM) yoktur; fiyat kodu yetkisi gibi SLM'ye verildi.
