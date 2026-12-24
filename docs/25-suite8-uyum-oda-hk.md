# 25. Suite8 uyum kontrolü (oda/HK)

Bu bölüm Odalar, Kat Hizmetleri (HK), Room Rack ve Gece Kapanışı modüllerinin Suite8 davranışıyla karşılaştırmasıdır (Geliştirici 2, 12.2026).
Her satırda Suite8'deki davranış, RS PMS'teki durum ve yapılan iş yer alır. Otel kararı gereken yerlerde Suite8 varsayılanı uygulandı ve ayarla
değiştirilebilir bırakıldı; bunlar "Varsayılan (Suite8)" diye işaretlidir.

## Düzeltilenler

| Konu | Suite8 | Önceki durum | Şimdi |
|---|---|---|---|
| OOO / OOS dönüş durumu | OOO girişinde "Return Status"; kayıt bitince oda bu duruma geçer | Alan vardı ama hiç doldurulmuyordu | Girişte "Sonraki durum" seçilir. Varsayılan (Suite8): Dirty |
| OOO / OOS süresinin dolması | Süresi biten kayıt kapanır, oda dönüş durumunu alır | Yalnız hizmet durumu düzeliyordu | Gece kapanışı kaydı kapatır ve dönüş durumunu uygular (HATA-104) |
| OOO kaldırma zamanı | Durum değişikliği zamanı güncellenir | `hk_status_changed_at` güncellenmiyordu (pano süresi ve kontrol listesi kuralı bozuluyordu) | Güncelleniyor |
| Günübirlik (day use) çıkış | "Departures not checked out" kontrolüne girer | Kontrolden ve Pending Departures raporundan atlanıyordu; misafir kapanıştan sonra içeride kalıyordu | Kontrolde ve raporda yer alıyor |
| Çıkışı yapılmamış misafirde amir onayı | Kapanış durur; onay misafiri bir gece uzatır, gece ücreti yazılır | Onay yalnız gerekçe yazıyordu; misafir ücretsiz kalıyor, odası ertesi gelişe kapanıyordu | Bir gece uzatılır, gece normal yoldan yazılır. Varsayılan (Suite8): onaysız durur; `night_audit.auto_extend_due_outs` açıkken kendiliğinden uzatır (SORU-31) |
| Room Rack günübirlik | Room Plan'da o günün hücresinde görünür | Geliş = çıkış olduğu için hiç çizilmiyordu | O günün hücresinde çubuk; ipucunda "Day use"; çıkış sürüklenemez |
| Gece kapanışı sırasında kayıt | Kapanış çalışırken kayıt kilitlidir | Kayıt eski tarihe düşüp gelir hesabını bozuyordu | Kayıt geri çevrilir; arayüzler sonra yeniden dener (HATA-106) |
| Takılı gece kapanışı | Yetkili kullanıcı yeniden başlatır | Bir saatlik kilit; "zaten çalışıyor" | Takılı kapanış tanınır; gerekçeyle devralınıp sürdürülür (HATA-112) |
| İş günü ilerledikten sonra kesilen kapanış | Devralma kesilen günün kalan adımlarını sürdürür, yeni günü kapatmaz | Takılı uyarısı çıkmıyordu; devralma yeni günü baştan kapatıyordu, kesilen günün kalan işleri hiç bitmiyordu | Tarih ilerletme tek işlem; sonrası ayrı `new_day` adımı; ekran ve devralma kesilen günü sürdürür (HATA-128) |
| Takılı kapanışta kayıt | İş günü kapanış bitene kadar kilitli | Takılı kapanışta eski güne kayıt alınıyor, devralınca istatistiğe girmiyordu | Kilitli kalır; devralınca gelir / istatistik yeniden hesaplanır. Varsayılan (Suite8); `night_audit.stale_allows_postings` (SORU-28) |
| MUR / DND gece kapanışında | İşaretler kalır | İşaretler kalıyordu | Ayar eklendi. Varsayılan (Suite8): işaretler kalır (SORU-23) |
| No-show cezası | Yalnız garantili rezervasyonlara | Bütün no-show'lara yazılıyordu | Varsayılan (Suite8): yalnız garantili; ayarla garantisizlere de (SORU-22) |
| Günlük istatistik | Walk-in, iptal, day use, brüt gelir ve blok sayıları | Bu sütunlar hep 0'dı | Dolduruluyor (L2) |
| Gece kapanışı arayüz bildirimi | IFC'ye FIAS NS (başladı) / NE (bitti) | Gönderilmiyordu | NS / NE kuyruğa yazılır. Varsayılan (Suite8): yalnız LR ile isteyen arayüze; `night_audit.interface_signal` (docs/16) |
| Gelişi geçen bekleme listesi | Gece kapanışı "waitlist expired" sebebiyle iptal eder | Bekleme listesinde sonsuza dek kalıyordu | İptal edilir, adım sonucunda listelenir. Varsayılan (Suite8): açık; `night_audit.cancel_expired_waitlist` (HATA-123) |
| 0 tutarlı oda satırı | Yazılmaz (Night Audit parametresiyle yazılır) | 0,00 oda satırı yazılıyordu; parametre ekranda vardı ama kullanılmıyordu | Yazılmaz. Varsayılan (Suite8); `night_audit.post_zero_room_charges` ile yazılır (düşük 2) |
| Turndown | Profil / rezervasyonda turndown isteği, akşam listesi, yapıldı / reddetti | Yoktu (yalnız görev tipi) | Var. Varsayılan: kapalı, otel açar; `housekeeping.turndown_enabled` |
| IFC8 log yolunda kapanış sırasındaki çek | IFC bekleyen kayıtları NE'den sonra gönderir | `not_posted:night_audit_running` kalıyordu, elle işlenmesi gerekiyordu | İstek saklanır, kapanış bitince sonraki okumada yazılır |
| Otel Durumu "aynı gün rezervasyon" (Düşük v) | İş gününe bağlı: iş gününe gelen ve o iş gününde yapılan rezervasyonlar | Takvim günü (`now()`) ile sayılıyordu; gece yarısıyla gece kapanışı arasında yapılan kayıtlar sayıdan düşüyordu | Varsayılan (Suite8): iş günü penceresi önceki gece kapanışının bitişinden (`pms_night_audit_runs.finished_at`) şimdiye; kapanış kaydı yoksa iş gününün takvim günü başından. Kat hizmetleri, oda ve gece kapanışı servislerinde iş günü yerine takvim günü kullanan başka yer yok (`NightAuditService::today()` bilerek takvim günü: kapanışın çalışabileceği günü belirler) |
| Kuyruktaki odalar kat hizmetlerinde (HATA-143) | Queue Rooms'taki rezervasyonun odası kat hizmetlerinde işaretli, önce temizlenir | Yalnız ana ekranda sayı vardı; pano ve tablet kuyruğu göstermiyordu | Panoda "Kuyruk" işareti (rezervasyona `<x-route-link>`, kuyruğa alınma saati ve onay no ipucunda) ve "Kuyruktaki odalar" süzgeci (`?f=q`); tablette "Kuyruk" sekmesi ve işareti, kuyruktaki odalar listenin başında (en uzun bekleyen önce); Room Status raporunda hareket sütununda "Kuyruk ss:dd". Varsayılan (Suite8): her zaman açık. Oda atanmamış kuyruk kaydı odasız olduğu için panoda görünmez (Bekleyen odalar ekranında görünür) |
| Inspected yetkisi (Düşük s) | "Set Inspected" ayrı amir yetkisi | `housekeeping.status` olan herkes (kat görevlisi HKA dahil) tabletten INS verebiliyordu | Yeni yetki `housekeeping.inspect`: INS kodu, kontrol (inspection) ekranı ve OOO dönüşünde Inspected bu yetkiyi ister (yoksa 403 / doğrulama hatası); seçenek ve kontrol bağlantısı yetkisizde gizli. Varsayılan (Suite8): SUP, IT1, HKS, HKT ve admin; HKA ve ön büro rolleri almaz (rol ekranından verilebilir). Santral (PBX) oda kodlarıyla gelen durum değişikliği otel tanımına bağlı kalır |
| Kat tableti kullanıcı menüsü (Düşük p) | Kullanıcı dili, şifresini ve masaüstü ekranı her ekrandan seçer | HKA / HKT'nin açılış ekranı `/housekeeping/mobile`'da dil seçimi, şifre değiştirme ve (rezervasyon yetkisi yoksa) masaüstü bağlantısı yoktu | Başlıkta kullanıcı menüsü (☰): TR / EN, Masaüstü görünümü (`housekeeping.view`), Şifre değiştir, Çıkış |

## Uyumlu bulunanlar

- **Oda durum geçişleri.** Dirty → Clean → Inspected ve Pick Up (TU) var. Clean ya da Inspected verilince MUR kapanır. Inspected için kontrol listesi
  kullanılabilir (B5). Varsayılan (Suite8): kontrol listesi isteğe bağlıdır.
- **OOO ve OOS.** İçeride misafiri olan (çıkışı bugün olup henüz çıkmamış olan dahil), o gün günübirlik misafiri olan ya da o dönemde odası atanmış
  rezervasyonu olan odaya OOO girilemez. Henüz başlamamış kayıt kaldırılınca kat durumu değişmez. OOS girilebilir ve müsaitlikten düşmez.
  Sebepler Oda durum sebeplerinden seçilir (B7).
- **Oda değişimi.** Eski oda Vacant ve Dirty olur, MUR / DND kalkar. Yeni odanın HK durumu değişmez (SORU-7).
- **HK panosu süzgeçleri.** VD, VC, OD, OC, INS, Arrivals, Departures, OOO/OOS, MUR ve DND var. Pick Up odaları kirli sayılır.
- **Gece kapanışı adım sırası.** Kontroller → no-show → hesaplar → oda / paket ücretleri → istatistik → iş gününü ilerletme. Bu sıra Suite8 ile aynıdır.
  Zorunlu kontroller şunlardır: çıkışı yapılmamışlar, gelmeyenler, bakiyeli no-show'lar, açık kasa vardiyaları, süresi dolan ve beklenen hesaplar, uyruk.
  Her kontrolün cevabı (Stop / Continue) ayarlanabilir.
- **Girişi geri alırken oda durumu.** Suite8 Undo Check In adımındaki "Select room status" gibidir; hazır seçim girişten önceki durum (docs/07).
- **Dolu odanın gece kapanışında kirli yapılması.** Suite8'deki "Room Status after N/A if occupied" parametresiyle aynıdır. Otelin değeri: Dirty
  (girişten ve çıkıştan sonra da Dirty, no-show'da değişmez; Ayarlar → Rezervasyon seçenekleri → Oda durumu, 24.12.2026).
- **Bağlantılı odalar (B6) ve kat raporları.** Room Status, Out of Order, Discrepant Rooms ve Free Rooms raporları var.

## Otel kararıyla dışarıda bırakılanlar

- **HK görevlisi ataması (attendant / section assignment) ve görevli bazlı kat raporu.** Otel kararıyla yapılmayacak.

## Büyük işler (koordinatöre)

1. ~~**Turndown.**~~ Yapıldı: profil ve rezervasyonda "turndown istiyor" işareti (rezervasyona profilden gelir), akşam listesi Kat Hizmetleri ve
   telefon ekranında, yapıldı / misafir istemedi işareti. Varsayılan: kapalı; `housekeeping.turndown_enabled` ile otel açar (docs/07).
2. ~~**Room Rack süzgeçleri.**~~ Yapıldı: HK durumu, yalnız boş odalar ve oda özelliği süzgeçleri (docs/07 Oda Planı).
3. ~~**İstatistiğin diğer boyutları.**~~ Yapıldı: market, kaynak, fiyat kodu, uyruk, acenta, şirket; geçmiş günler `pms:statistics-backfill` (docs/03).
4. **Kapı kilidi (key card) arayüzü (SORU-25).** Arayüz belgesinde geçiyor ama üründe yok (`pms_key_cards` tablosu boş duruyor). Suite8'deki
   encode / duplicate / delete akışı ve PMS tarafında gerekenler koordinatöre not olarak iletildi. **Kapı kilidi arayüzü şimdilik yapılmayacak
   (otel kararı)**: canlıya bu arayüz olmadan geçilir, kartlar kilit üreticisinin kendi yazılımında basılır (docs/28 §28.4, docs/eksikler.md).
