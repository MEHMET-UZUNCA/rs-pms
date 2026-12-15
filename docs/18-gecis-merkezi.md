# 18 — Geçiş Merkezi (bir oteli eski PMS'ten RS PMS'e taşımak)

Ekran: **Setup → Geçiş Merkezi** (`/ayarlar/gecis-merkezi`, yetki `setup.migration`). Mutabakat: **Miscellaneous → Mutabakat**
(`/mutabakat`, yetki `migration.reconcile`). Ayarlar tesis başınadır; birden çok otel aynı kurulumda ayrı ayrı taşınabilir.

Merkez otele özgü değildir. Eski sistem bir **kaynak bağdaştırıcısıyla** okunur (`App\Domain\Migration\Center\PmsSourceAdapter`,
kayıt `SourceRegistry::PMS`). Bugün tek bağdaştırıcı **Fidelio Suite8 (ODBC)**. Opera, Protel, Elektraweb gibi bir kaynak eklemek için
arayüzü uygulayan bir sınıf yazılır ve kayda eklenir. Ekran, canlı eşitleme ve mutabakat yalnız bu sözleşmeyi kullanır.

POS kaynağı Simphony arayüz kaydındaki seçimdir (IFC8 log klasörü / doğrudan bağlantı, docs/04 §4.7). Merkez bu seçimi gösterir ve
değiştirir; ayrı bir ayar tutmaz.

## 1. Sıra: bir otel nasıl taşınır

1. **Tanımlar.** Oda tipleri, odalar, fiyat kodları, pazar / kaynak kodları, departman kodları. Fidelio'da: docs/06 §6.4–6.5.
   *Ön koşullar → Kod eşleşmesi* aktarım hatalarında görülen ama RS PMS'te olmayan kodları listeler.
2. **Bağlantı.** Kaynağın ayar ekranında (Fidelio: Ayarlar → Fidelio aktarımı). *Ön koşullar → Şimdi denetle* ODBC sürücüsünü ve
   bağlantıyı dener.
3. **Kip: Veri aktarımı.** Profil ve rezervasyon dilimleri planlanır, *Profil ve rezervasyon aktarımı* modülü açılır. Bu kipte personel
   eski PMS'te çalışır. RS PMS arayüzlere ve misafire bir şey göndermez.
4. **Kip: Paralel dönem.** Dilimler bitince açılır. Bu kipte:
   - Canlı durum eşitlemesi açılır (§3).
   - IFC8 log okuma ve *Folyoya yaz* açılır.
   - Personel RS PMS'te deneme yapar.
   - Her sabah mutabakat okunur (§5).
5. **Geçiş gecesi.** Kontrol listesi (§6) sırayla işaretlenir.
6. **Kip: Geçiş tamamlandı.** Eşitleme durur. Arayüzler ve e-postalar canlıya geçer.

## 2. Kipler

| Kip | Eşitleme / aktarım | Arayüzler (santral, TV, kapı kilidi) ve misafir e-postası | Üstte işaret |
|---|---|---|---|
| Kapalı | çalışmaz | canlı | — |
| Veri aktarımı | çalışır | sessiz (anahtarına göre) | "Veri aktarımı" |
| Paralel dönem | çalışır | sessiz (anahtarına göre) | "Paralel dönem" |
| Geçiş tamamlandı | durur | canlı | — |

Fidelio aktarımı kurulmuş bir tesiste merkez ilk açıldığında **Paralel dönem** kipindedir. Diğer tesislerde **Kapalı** başlar.

Her kip ve modül değişikliği denetim kaydına yazılır: kim, ne zaman, eski → yeni (Ayarlar → Değişiklik kaydı, not `migration.center`).

## 3. Modüller

Her modül ayrı açılıp kapanır. Ekranda her modülün durumu görünür: çalışıyor / durdu / hata / kapalı. Yanında son çalışma, son hata
ve son 10 dakikanın sayacı yer alır.

| Modül | Ayarlar | Nerede saklanır |
|---|---|---|
| Profil ve rezervasyon aktarımı | aralık (dk) | kaynağın ayarı (`fidelio.sync`: otomatik, aralık) |
| Canlı durum eşitlemesi | aralık (varsayılan 10 dk), gün ileri (varsayılan 3) | `migration.center` |
| IFC8 log okuma | — (klasör Simphony ayarında) | Simphony arayüz kaydı (`is_active`) |
| POS çeklerini folyoya yaz | — | Simphony arayüz kaydı (`log_post_to_folio`) |
| Arayüz sessizliği: santral / TV / kapı kilidi | her biri ayrı | `migration.center` |
| Misafir e-postaları sessiz | — | `migration.center` |
| RS PMS'te gece kapanışı | — | `migration.center` |
| Mutabakat raporu e-postası | alıcılar, saat | `migration.center` + Zamanlanmış görevler'de "Mutabakat" görevi |

Kod tarafında ayarlar tek servisten okunur:

```php
MigrationSettings::for($propertyId)->silenced('pbx')
```

Santral ve TV kuyruğu (`PbxService`), onay mektubu, cari ekstre e-postası ve gece kapanışı bu servise bakar.

**Canlı durum eşitlemesi** (`pms:migration-live`). Zamanlayıcı her dakika çağırır; ayarlanan aralık dolunca çalışır. Ekrandan
*Şimdi eşitle* ile de çalıştırılır.

- **Ne okunur:** içerideki misafirler; gelişi ya da çıkışı dünden N gün sonrasına kadar olan rezervasyonlar; son 30 dakikada değişenler.
  Fidelio'da tarih sınırları sabit `SYSDATE` ile yazılır, indeks kullanılsın diye.
- **İşlem sırası:** önce çıkış, iptal ve no-show (oda boşalsın), sonra oda değişimi, sonra giriş. Oda takası ilk turda çakışırsa ikinci
  turda yerine oturur.
- **Durum geçişleri** RS PMS'in kendi işlemleriyle yapılır:
  - giriş (Fidelio'nun odasıyla), çıkış, oda değişimi, iptal (neden `SYNC`), no-show, girişin geri alınması;
  - içerideki misafirde çıkış tarihi değişikliği.
- **Eşitlemeyle çıkış:** ödeme istenmez, folyo bakiyesi kapatılmaz. Folyo `closed_source = fidelio_sync` işaretiyle kapanır, bakiye olduğu
  gibi kalır.
- **Yeni ve değişmiş rezervasyonlar:** kaynağın aktarım kurallarıyla yazılır; eksik profiller kimlikle getirilir. İçeridekiler ve personelin
  dokunduğu rezervasyonlar bu yolla yeniden yazılmaz.
- **İşlemin kaynağı:** her işlem kaynağıyla yazılır.
  - Durum geçmişinde (`pms_reservation_status_logs.source`) ve oda değişiminde (`pms_reservation_room_moves.source`): `manual` ya da
    `fidelio_sync`.
  - Folyo kapanışında: `pms_folios.closed_source`.
- **Personel yaptıysa RS PMS kazanır.** Personel bir rezervasyonda RS PMS'te elle giriş, çıkış, iptal ya da oda ataması / değişimi yaptıysa
  eşitleme o alana dokunmaz. Fark değişiklik kaydına "korundu" olarak yazılır ve mutabakatta görünür.
- **Değişiklik kaydı** (`pms_migration_changes`; ekran *Geçiş Merkezi → Değişiklik kaydı*): zaman, rezervasyon, alan, eski → yeni,
  sonuç (işlendi / korundu / hata), kaynak.

## 4. Ön koşullar

Her biri ✓ / ✗ ve açıklamayla gösterilir:

- ODBC sürücüsü.
- Eski PMS bağlantısı (yalnız *Şimdi denetle* ile denenir).
- Kod eşleşmesi.
- IFC8 klasörüne erişim.
- Zamanlayıcının çalışması (son 3 dakikada kalp atışı).

## 5. Mutabakat

Bir gün seçilir. Üstte bölüm başına fark ve uyumlu sayıları, altta her fark için kısa açıklamalı bir satır görünür. Farklar kendiliğinden
düzeltilmez.

| Bölüm | Karşılaştırma |
|---|---|
| İçerideki misafirler | yalnız eski PMS'te / yalnız RS PMS'te / farklı oda |
| Gelişler ve çıkışlar | günün geliş ve çıkışlarında farklı durum |
| Folyo bakiyeleri | içerideki rezervasyon başına eski PMS bakiyesi (Fidelio `PRO_ISV_POSTINGS`, pencereler toplamı) ↔ RS PMS folyoları |
| POS çekleri | oda başına: IFC8'de kabul edilen çek ↔ RS PMS folyo kaydı ↔ eski PMS kaydı. Folyoya yazılmamış çek, farklı tutar |
| Oda geliri | RS PMS gece kapanışı ↔ eski PMS (Fidelio DC 100). RS PMS'te kapanış yapılmadıysa bilgi satırı |
| Elle işlemler (deneme) | personelin RS PMS'te yaptığı giriş / çıkış / iptal. Eski PMS ile tutarlıysa ✓ başarılı |

Mutabakat raporu e-postası açılırsa her gün verilen saatte bir önceki günün mutabakatı gönderilir. Görev **Zamanlanmış görevler**'de
"Mutabakat" adıyla görünür. Rapor **Raporlar** listesinde de vardır.

## 6. Geçiş gecesi kontrol listesi

Varsayılan adımlar:

1. Eski PMS'te son gece kapanışı.
2. Son rezervasyon eşitlemesi.
3. Açık bakiyelerin aktarımı.
4. Mutabakat temiz.
5. Simphony #101 arayüzünü RS PMS'e çevir (docs/04 §4.1).
6. Paralel dönemi kapat.
7. Arayüzler canlı.

Liste şablondan tesisin kendi listesine kopyalanır; tesis adım ekleyip silebilir. İşaretlenen adımda kimin, ne zaman işaretlediği görünür.

## 7. Simphony tekrar oynatma

```
php artisan pms:simphony-replay [IFC8 logu ya da klasör] [--date=YYYY-MM-DD] [--diff] [--json=dosya] [--property=n]
```

- Yol verilmezse Simphony arayüzünün log klasörü (Ayarlar → Simphony) okunur.
- Logdaki her PostRequest, Fidelio'nun PostAnswer cevabıyla eşleşir. İstek RS PMS'in doğrudan bağlantıdaki kurallarından geçirilir:
  misafir bulunamadı, oda hesabına kapalı, açık folyo yok, departman kodu / kur yok, kredi limiti.
- **Hiçbir şey yazılmaz:** POS kaydı, folyo, mesaj kaydı değişmez.
- Sonuç türleri:

| Tür | Anlamı | Ne yapılır |
|---|---|---|
| same | İkisi de kabul (aynı misafir / hesap) ya da ikisi de ret | — |
| fidelio_only | Fidelio kabul etti, RS PMS reddederdi | Geçişte gelir kaybı riski: oda / misafir eşitlemesi, departman kodu eşlemesi, kur eksik |
| rs_only | Fidelio reddetti, RS PMS kabul ederdi | Çoğunlukla Fidelio'da çıkmış, RS PMS'te içeride olan misafir: canlı eşitlemeyi kontrol edin |
| name_diff | İkisi de kabul, farklı misafir | Odadaki misafirler farklı: eşitleme / oda değişimi |
| account_diff | Oda dışı ödemede farklı sanal hesap | Ödeme tipi eşlemesi (Fidelio 9901 / 9902) |

- RS PMS'in cevabı **bugünkü** içerideki misafirlere göredir. En anlamlı sonuç, günün logu gün içinde oynatıldığında alınır
  (ör. paralel dönemde öğleden sonra ve akşam). Eski günlerin logu yalnız eşleme eksiklerini (departman kodu, kur, ödeme tipi) bulmak için kullanılır.
- `--diff` yalnız farkları listeler; `--json` sonucu dosyaya yazar (sayılar + satırlar).
