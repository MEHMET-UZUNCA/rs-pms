# 18 — Geçiş Merkezi (bir oteli eski PMS'ten RS PMS'e taşımak)

Ekran: **Setup → Geçiş Merkezi** (`/settings/migration-center`, yetki `setup.migration`). Mutabakat: **Miscellaneous → Mutabakat**
(`/mutabakat`, yetki `migration.reconcile`). Ayarlar tesis başınadır; birden çok otel aynı kurulumda ayrı ayrı taşınabilir.

Merkez otele özgü değildir. Eski sistem bir **kaynak bağdaştırıcısıyla** okunur (`App\Domain\Migration\Center\PmsSourceAdapter`,
kayıt `SourceRegistry::PMS`). Bugün tek bağdaştırıcı **Fidelio Suite8 (Oracle 19c, JDBC köprüsü; seçenek ODBC)**. Opera, Protel, Elektraweb gibi bir kaynak eklemek için
arayüzü uygulayan bir sınıf yazılır ve kayda eklenir. Ekran, canlı eşitleme ve mutabakat yalnız bu sözleşmeyi kullanır.

POS kaynağı Simphony arayüz kaydındaki seçimdir (IFC8 log klasörü / doğrudan bağlantı, docs/04 §4.7; aktarıcı, §4.8 — aktarıcıya geçiş ve çıkış yalnız Ayarlar → Simphony'den). Merkez bu seçimi gösterir ve
değiştirir; ayrı bir ayar tutmaz.

## 1. Sıra: bir otel nasıl taşınır

1. **Tanımlar.** Oda tipleri, odalar, fiyat kodları, pazar / kaynak kodları, departman kodları. Fidelio'da: docs/06 §6.4–6.5.
   *Ön koşullar → Kod eşleşmesi* aktarım hatalarında görülen ama RS PMS'te olmayan kodları listeler.
2. **Bağlantı.** Kaynağın ayar ekranında (Fidelio: Ayarlar → Fidelio aktarımı → Bağlantı). *Ön koşullar → Şimdi denetle* isteği sıraya
   girer; zamanlayıcı (CLI) Oracle bağlantı sürücüsünü (Java 17, ojdbc + orai18n, köprü) denetler ve bağlantıyı dener (docs/06 §6.6).
3. **Kip: Veri aktarımı.** Profiller ve rezervasyonlar küçük partilerle, yeniden eskiye aktarılır (docs/06 §6.6); *Profil ve rezervasyon aktarımı* modülü açılır. Bu kipte personel
   eski PMS'te çalışır. RS PMS arayüzlere ve misafire bir şey göndermez.
4. **Kip: Paralel dönem.** İçerideki ve gelecek rezervasyonlar aktarılınca açılır (eski kayıtların partileri sürebilir). Bu kipte:
   - Canlı durum eşitlemesi açılır (§3).
   - IFC8 log okuma açılır. *Folyoya yaz* açık olsa da bu kipte RS PMS folyosuna yazılmaz (asıl folyo eski PMS'te; §3).
   - Personel RS PMS'te yalnız rezervasyon işlemlerini dener (giriş, çıkış, oda, iptal). Folyoya kayıt, ödeme, kasa vardiyası ve
     Simphony doğrudan bağlantı denemesi bu kipte yapılmaz: bunlar aktarım başlamadan yapılır, sonra sıfırlanır (docs/28 §28.3).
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
| Profil ve rezervasyon aktarımı | aralık (dk; bütün varlıklara yazılır) | kaynağın ayarı (`fidelio.sync`: otomatik) ve varlık imleçleri (`pms_fidelio_sync_cursors`: parti, aralık, pencere). Sayaç: okunan kayıt ve biten varlık |
| Canlı durum eşitlemesi | aralık (varsayılan 10 dk), gün ileri (varsayılan 3) | `migration.center` |
| Fidelio günlük toplamları ve kurları | aç / kapat (varsayılan açık). Gece bir kez, son 31 gün ve 365 gün ileri (docs/06 §6.9) | `migration.center` |
| IFC8 log okuma | — (klasör Simphony ayarında) | Simphony arayüz kaydı (`is_active`) |
| POS çeklerini folyoya yaz | — (veri aktarımı / paralel dönemde açık olsa da etkisiz: çek `not_posted:parallel`, ekranda nedeni yazar; geçiş tamamlanınca kendiliğinden yazılır, paralelde okunanlar sonradan yazılmaz) | Simphony arayüz kaydı (`log_post_to_folio`) |
| Arayüz sessizliği: santral / TV | her biri ayrı | `migration.center` |
| Arayüz sessizliği: kapı kilidi | — ("arayüz yok": RS PMS kapı kilidine bağlı değil, anahtar gösterilmez) | — |
| Misafir e-postaları sessiz | — | `migration.center` |
| RS PMS'te gece kapanışı | — (**varsayılan kapalı**: eski PMS canlıyken kapanış yapılamaz, Night Audit ekranı nedenini yazar; iş günü geçişte `pms:set-business-date` ile eşitlenir, docs/28 §28.3) | `migration.center` |
| Mutabakat raporu e-postası | alıcılar, saat | `migration.center` + Zamanlanmış görevler'de "Mutabakat" görevi |

Kod tarafında ayarlar tek servisten okunur:

```php
MigrationSettings::for($propertyId)->silenced('pbx')
```

Santral ve TV kuyruğu (`PbxService`), onay mektubu, cari ekstre e-postası ve gece kapanışı bu servise bakar.

**Canlı durum eşitlemesi** (`pms:migration-live`). Zamanlayıcı her dakika çağırır; ayarlanan aralık dolunca çalışır. Ekrandan
*Şimdi eşitle* ile de istenir: web isteği Fidelio okumaz, istek sıraya girer; zamanlayıcı ayrı süreçte kesin süre sınırıyla
çalıştırır, sonuç Fidelio aktarımı ekranının *İstekler* listesindedir (docs/06 §6.6). Zamanlayıcı turu da aynı yoldan çalışır. `--now` yalnız aralığı atlar: kip veri aktarımı ya da paralel dönem olmalı ve modül açık olmalı.
Geçiş tamamlandıysa (`done`) ya da kip kapalıysa komut hiçbir tesiste eşitleme yapmaz.

- *Çok odalı rezervasyon.* Fidelio'da NOOFROOMS > 1 olan rezervasyon RS PMS'te X, X-2, X-3 … olur. İptal, no-show, giriş ve çıkış
  bütün kardeşlere işler (oda kaynakta yalnız X'tedir; odasız kardeşin girişi yapılamazsa hata olarak mutabakatta görünür).
  Oda sayısı düşerse fazla kardeşler iptal edilir.
- *Opsiyon ↔ kesin.* RS PMS'te opsiyon, Fidelio'da kesin (ya da tersi) olan rezervasyonun durumu kaynağa uyar, envanter yeniden sayılır,
  sonra tarihler ve geceler tazelenir. Personel durumu RS PMS'te elle değiştirdiyse korunur ("korundu"). Mutabakat bu çifti fark sayar.
- Eşitleme bir RS PMS kuralına takılırsa (dolu oda, servis dışı oda, kapasite) değişiklik yapılmaz; "hata" olarak günlüğe ve mutabakata düşer.

*Değişmeyen kayıt atlanır (HATA-50).* Her aktarılan rezervasyonun kaynak satırlarının özeti (`pms_reservations.legacy_hash`,
sha1: alanlar ve gece satırları sıralı, korunan alan grupları dahil) saklanır. Sonraki turda özet aynıysa rezervasyon yeniden
aktarılmaz; değiştiyse geceler fark ile yazılır (değişen gece güncellenir, eksik eklenir, fazla silinir; değişmeyene dokunulmaz).
RS PMS'te rezervasyon elle değişince özet silinir, sonraki tur yeniden değerlendirir (elle alanlar yine korunur). Rezervasyonlar,
elle değişiklik bayrakları ve oda numaraları tur başında toplu okunur. Ölçüm (2000 gelecek rezervasyon, 8022 gece, değişiklik yok):
önce 83 s / 45.777 sorgu (testçinin makinesinde 28 s / 41k), sonra 0,3 s / 16 sorgu.
Özete yalnız aktarımın okuduğu kolonlar girer (`LiveSyncService::HASH_COLUMNS`, SORU-14); Fidelio'nun türettiği ya da kullanılmayan
kolonlar (CURRENT_DETAIL_ID, CURRENTROOM*, CALCULATEDSTATUS*, EXCHANGERATE, POSTAMOUNT, TOTAL_*, NETPOSTAMOUNT, varış istatistikleri)
değişse de rezervasyon yeniden aktarılmaz. Gece fiyatı ya da gece sayısı değişikliği "uygulandı" sayılır ve değişiklik günlüğünde
"Geceler (sayı × toplam)" satırı olarak görünür.

- **Ne okunur:** içerideki misafirler; gelişi ya da çıkışı dünden N gün sonrasına kadar olan rezervasyonlar; son 30 dakikada değişenler.
  Fidelio'da tarih sınırları sabit `SYSDATE` ile yazılır, indeks kullanılsın diye.
- **İşlem sırası:** önce çıkış, iptal ve no-show (oda boşalsın), sonra oda değişimi, sonra giriş. Oda takası ilk turda çakışırsa ikinci
  turda yerine oturur.
- **Durum geçişleri** RS PMS'in kendi işlemleriyle yapılır:
  - giriş (Fidelio'nun odasıyla), çıkış, oda değişimi, iptal (neden `SYNC`), no-show, girişin geri alınması;
  - içerideki misafirde çıkış tarihi değişikliği. Gece fiyatı kaynağınkidir (Fidelio `RATEMANUAL`, yoksa `RATECODEAMOUNT`) ve elle fiyat
    olarak yazılır; RS PMS'te fiyat kodunun o güne tutarı olmasa da uzatma işlenir.
- **Eşitlemeyle çıkış:** ödeme istenmez. Bakiyesiz folyo `closed_source = fidelio_sync` işaretiyle kapanır. Bakiyesi olan folyo **açık
  kalır**; çıkış yine yapılır (eski PMS ana kaynak), değişiklik kaydına "mutabakat için işaretlendi" yazılır ve mutabakatta görünür.
- **Güvenlik ağı:** eşitleme dolu bir odaya ikinci içerideki misafiri koymaz (paylaşım ortağı hariç). Giriş de yeni içerideki (walk-in)
  aktarımı da "oda dolu: &lt;rezervasyon&gt;" hatasıyla durur ve mutabakatın *Eşitleme sorunları* bölümünde görünür.
- **Yeni ve değişmiş rezervasyonlar:** kaynağın aktarım kurallarıyla yazılır; eksik profiller kimlikle getirilir. İçeridekiler bu yolla yeniden
  yazılmaz; personelin elle değiştirdiği alanlar aktarımda RS PMS'teki değerle kalır (aşağıda).
- **İşlemin kaynağı:** her işlem kaynağıyla yazılır.
  - Durum geçmişinde (`pms_reservation_status_logs.source`) ve oda değişiminde (`pms_reservation_room_moves.source`): `manual` ya da
    `fidelio_sync`.
  - Folyo kapanışında: `pms_folios.closed_source`.
- **Personel yaptıysa RS PMS kazanır — alan düzeyinde.** Her alan grubu kendi elle kaydıyla korunur; korunmayan alanlar kaynaktan gelmeye
  devam eder. Örnek: personel odayı değiştirdiyse yalnız oda korunur, tarih / kişi / fiyat Fidelio'dan gelir.

  | Alan | Elle sayılan | Nereden okunur |
  |---|---|---|
  | Durum | giriş, çıkış, iptal, no-show, geri alma | `pms_reservation_status_logs.source = manual` |
  | Oda | atama / değişim | `room_assigned_by`, `pms_reservation_room_moves.source = manual` |
  | Tarihler | geliş / çıkış tarihi | değişiklik kaydı (`pms_audit_logs`, `source = manual`) |
  | Kişi sayısı | yetişkin, çocuk, çocuk bantları | değişiklik kaydı |
  | Fiyat | fiyat kodu, elle fiyat, para birimi | değişiklik kaydı |
  | Misafir notu | `guest_comments` (Fidelio `REMARKS`) | değişiklik kaydı |

  Tarihler korunursa gecelerin tarihleri RS PMS'teki gibi kalır; elle değişmeyen alanlar bu gecelere de yazılır, başlık ile geceler
  ayrışmaz (HATA-154, `FidelioImporter::followKeptDates`): oda tipi Fidelio'dan; kişi sayısı korunmuyorsa Fidelio'dan; fiyat korunmuyorsa
  Fidelio'da da olan gecede Fidelio'nun gece fiyatı ve kodu, yalnız RS PMS'te olan gecede yeni fiyat koduna göre RS PMS fiyatı (kodun o güne
  fiyatı yoksa son Fidelio gecesinin tutarı, "eski PMS fiyatı"). İş gününden önceki gece Fidelio'da karşılığı varsa Fidelio'ya uyar; yalnız
  RS PMS'te olan geçmiş gece hiç değişmez (yeniden fiyatlanmaz, oda tipi / kişi de kalır). Para birimi değişen gecede eski kur ve döviz
  tutarları boşalır (`staleForeign`). Elle fiyatlı gecenin (kart / gece fiyatı) fiyatı ve folyoya işlenmiş gece değişmez; başlık toplamı
  gecelerden. Değişiklik kaydında `source` sütunu öncesinden kalan satırlar,
  bir kullanıcı yaptıysa elle sayılır. Fark değişiklik kaydına "korundu" olarak yazılır.
- **Elle yapılan durum yalnız o geçişi korur.** Kaynak yaşam döngüsünde ilerideyse (rezerve → içeride → çıkış / iptal / no-show) kaynağın yeni
  olayı uygulanır ve "elle yapılandan sonra işlendi" (`applied_after_manual`) yazılır. Örnekler: RS PMS'te deneme girişi yapılmış, Fidelio
  misafiri çıkarmış / iptal etmiş / no-show yapmış; RS PMS'te rezerve, Fidelio'da iptal. RS PMS ilerideyse (ör. Fidelio hâlâ rezerve) elle
  yapılan korunur. İçeride → iptal / no-show için giriş önce geri alınır.
- **Değişiklik kaydı** (`pms_migration_changes`; ekran *Geçiş Merkezi → Değişiklik kaydı*): zaman, rezervasyon, alan, eski → yeni,
  sonuç (işlendi / elle yapılandan sonra işlendi / korundu / işaretlendi / hata), kaynak.
  - Notlar (ör. "oda dolu", "profil aktarılmamış") metin olarak değil anahtar + parametre olarak saklanır ve ekranın dilinde gösterilir;
    zamanlayıcının (komut satırı) dili önemli değildir. Eski serbest metin notlar olduğu gibi görünür.
  - Fidelio aktarımının sakladığı hata ve notlar da öyle (HATA-146): imlecin son hatası / notu (parti boyu değişti, kesin sınır, süreç
    hatası, yarıda kaldı, atıldı), parti satırının notu, isteklerin hatası ve sonucu (bağlantı denemesi, bileşen denetimi), köprü (ORA)
    ve ODBC hataları. Bilinen hata `NotedError` (köprü, `NotedException`) ise `SafeError::of` anahtarı yazar; anında gösterim ve günlük
    `getMessage()` ile o anki dilde kalır. Bilinmeyen sürücü iletisi düz metindir.
  - Korundu / hata / işaretlendi satırı, aynı rezervasyonun aynı alanındaki son satırla birebir aynıysa her turda yeni satır açılmaz:
    satırdaki sayaç artar ve son görülme zamanı yazılır (ekranda "×3 (son 15.12.2026 10:40)").
- **Dolu oda:** eşitleme ve elle taşıma, içerideki misafirin odasına paylaşım dışı ikinci içerideki misafiri koymaz ("Oda dolu: <rez>",
  değişiklik kaydında hata, mutabakatta). Fidelio'nun oda takası (A → B'nin odası, B → A'nın odası) aynı turda birlikte değerlendirilir:
  hedef odadaki misafir de o turda odasından çıkıyorsa (odası elle korunmuyorsa) takas sıradan bağımsız işlenir. RS PMS'te elle takas
  geçici bir odayla yapılır.
- `pms:migration-live --now` kip ya da modül kapalı olduğu için çalışmazsa tek satır "eşitleme yapılmadı: kip/modül kapalı" yazar.

## 4. Ön koşullar

Her biri ✓ / ✗ ve açıklamayla gösterilir:

- Oracle bağlantı sürücüsü (CLI'nin son denetimi; ODBC seçiliyse pdo_odbc).
- Eski PMS bağlantısı (son bağlantı denemesi ve saati; web isteği bağlanmaz).
- *Kurulacak bileşenler* listesi: Java 17 (JDK), Oracle sürücüsü, bağlantı köprüsü, zamanlayıcı nabzı, Fidelio bağlantısı; her satırda
  durum, sürüm ve eksikse sunucuda çalıştırılacak komut (kopyala düğmesi, root ya da pms). Panel kurmaz (docs/06 §6.6).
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
| POS çekleri | oda başına: IFC8'de kabul edilen çek ↔ RS PMS folyo kaydı ↔ eski PMS kaydı. Folyoya yazılmamış çek, farklı tutar. Paralel dönemde bilerek yazılmayan çek (`not_posted:parallel`) folyo karşılaştırmasına girmez |
| Oda geliri | RS PMS gece kapanışı ↔ eski PMS (Fidelio DC 100). RS PMS'te kapanış yapılmadıysa bilgi satırı |
| Elle işlemler (deneme) | personelin RS PMS'te yaptığı giriş / çıkış / iptal. Eski PMS ile tutarlıysa ✓ başarılı |
| Eşitleme sorunları | o gün eşitlemenin işleyemediği (ör. "oda dolu") ya da işaretlediği (açık bakiyeyle çıkış) kayıtlar; tekrarlar bir kez. "Gün" tesisin yerel günüdür (saat dilimi tesis ayarından, Lefkoşa); kayıtlar UTC tutulur ve aralık çevrilir |

Fidelio'nun canlı penceresi dün–bugündür. Daha eski bir gün seçilirse içerideki misafir, gelişler / çıkışlar, bakiye ve elle işlemler
karşılaştırılmaz; "Geçmiş gün karşılaştırılamaz (Fidelio canlı penceresi dün–bugün)" uyarısı çıkar. POS, oda geliri ve eşitleme sorunları
tarihe göre okunduğundan her gün için çalışır.

Mutabakat raporu e-postası açılırsa her gün verilen saatte bir önceki günün mutabakatı gönderilir. Görev **Zamanlanmış görevler**'de
"Mutabakat" adıyla görünür. Rapor **Raporlar** listesinde de vardır.

### Günlük doluluk

Mutabakat ekranından açılır (`/reconciliation/daily`, yetki `migration.reconcile`). Tarih aralığında (en çok 93 gün) gün gün Fidelio / RS PMS;
yalnız farklar süzgeci ve CSV vardır. Gün, o gece konaklayanların rezervasyon listesini; geliş ve gidiş sayısı o günün listesini açar.
Fidelio sayıları daha önce okunmuş olandır (docs/06 §6.9); ekrandaki düğme yeniden okutur.

RS PMS tarafı doluluk raporu ve müsaitlikle aynı kurallardır: kesin = confirmed / in_house / checked_out, günübirlik hariç, paylaşımlı oda tek oda,
arıza = OOO, blok = kalan kota, gelir = gecenin tutarı otel para biriminde.

Sonuç: eşit, fark (✗), *doğrulanmadı* (?). Fidelio kolonlarının kapsamı canlıda doğrulanmadığından aşağıdaki durumda ayrılık "fark" sayılmaz:

| Ölçü | Fidelio kolonu | Doğrulanacak |
|---|---|---|
| Kesin oda / opsiyon | DEFNOOFROOMS / TENTNOOFROOMS | Ücretsiz, ev kullanımı ve bloktan alınan oda dahil mi (o gün varsa "?") |
| Yetişkin | DEFADULTNO | Ücretsiz / ev kullanımı kişileri dahil mi (o gün varsa "?") |
| Çocuk | DEFCHILDREN | Ücretsiz çocuk (DEFFREECHILD) ve comp / ev kullanımı dahil mi (o gün varsa "?") |
| Gidiş | DEFDEPROOM | Ücretsiz / ev kullanımı dahil mi (o gün varsa "?") |
| Geliş | DEFEXPROOM | "Beklenen": giriş yapılınca düşüyor mu (hep "?") |
| Blok | DEFBLOCKSUBSTRACT / TENTBLOCKSUBSTRACT | Kalan kota mı, toplam kota mı (hep "?"; aday: YBLD_DEFNOOFROOMS) |
| Oda geliri | PENSION_GROSS | Paket elemanları (BREAKDOWNTOTAL_*) ve opsiyonlar dahil mi, brüt mü (hep "?") |

## 6. Geçiş gecesi kontrol listesi

Varsayılan adımlar:

1. Eski PMS'te son gece kapanışı.
2. Son rezervasyon eşitlemesi.
3. Açık bakiyelerin aktarımı.
4. İş günü eşit: `pms:set-business-date` (eski PMS'in açık günü; docs/28 §28.3). Yanında RS PMS iş günü ve eski PMS'in açık günü
   yazar. Bu sürümden önce kopyalanmış listeye de kendiliğinden eklenir.
5. Mutabakat temiz.
6. Simphony #101 arayüzünü RS PMS'e çevir (docs/04 §4.1).
7. Paralel dönemi kapat.
8. Arayüzler canlı (santral, TV). Adım işaretlenince yanında her etkin santral / TV arayüzü için *Dolu odaları yeniden gönder* düğmesi
   çıkar: paralel dönemde susturulan giriş / ad / yetki bilgileri arayüze bir kez daha gönderilir.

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
