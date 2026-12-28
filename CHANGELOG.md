# Değişiklik günlüğü

## Geliştirme

- **Fidelio köprüsü Java uyarısında durmaz:** Java, iş parçacığı / bellek uyarısını cevap kanalına (stdout) yazıyordu; parti "beklenmeyen yanıt
  (json)" ile düşüyor ve ekran yanlış yere köprüyü derletiyordu. Uyarılar ayrı kanala alındı; hesabın işlem sınırı doluysa ekran bunu söyler,
  tanınmayan yanıtın metni de görünür. Test: `FidelioBridgeTest`. (M.U)
- **Arka plan isteği ekran iletisini tüketmez:** rezervasyon listesinde satır seçilir seçilmez işlem yapılınca satır özetinin isteği soruyu
  (kirli oda, erken geliş ücreti) ya da sonucu ekrandan silebiliyordu. Test: `BackgroundRequestFlashTest`. (M.U)
- **Erken geliş / geç ayrılış ücreti (Suite8 Early Arrival / Late Departure):** politika ekranında üçüncü tür (saatlik, varsayılan saatlik ve düz
  ücret; bireysel ve grup varsayılanı), fiyat koduna ve rezervasyona bağlanır. Rezervasyon seçenekleri → Politikalar: eylem Do nothing / Ask /
  Automatic, tampon, departman kodu, metin. Varsayılan otelin değeri: Do nothing, tampon 0; hiçbir ücret kendiliğinden yazılmaz ve kod seçilmeden
  Ask / Automatic açılmaz. Ask girişte / çıkışta sorar; folyoda C/O Options elle yazar ve ücret geçmişini gösterir. İki yeni yetki (değiştirme,
  atlama; SUP, IT1, FOM); ikisi de yoksa ücret yazılmak zorunda. Girişi geri alma ücreti de çevirir. Yeni tablolar `pms_early_late_policies`,
  `_policy_rules`, `pms_early_late_fees`. docs/03, 22, 27. Test: `EarlyLateFeeTest`, e2e `13-early-late-fee`. (M.U)
- **Dövizli sabit ücret (Suite8 Fixed Charges → Currency):** kartta para birimi seçilir (boş = otel parası, eskisi gibi). Gece kapanışı,
  proforma, ek ücret toplamı, depozito ve paylaşım kopyası rezervasyonun sözleşme kurunu kullanır; folyo ve faturada döviz tutarı görünür. Kur
  yoksa gece kapanışı ücret yazmadan durur. Yeni sütun: `pms_fixed_charges.currency_code`. docs/20. Test: `FixedChargeCurrencyTest`. (M.U)
- **Ask if new rate code has different currency:** açılırsa fiyat kodu başka dövizli koda geçerken sorulur (kart, blok fiyatıyla bağlama).
  Hazır değer kapalı. Ayarlar → Rezervasyon seçenekleri → Kur. docs/07, 20. Test: `CurrencyChangeQuestionTest`. (M.U)
- **Genel ayarlarda etkisiz alan kalmadı (docs/29 §2):** işlevi yazılanlar: ödeme makbuzu (folyo ve cari), dövizli kredi kartı, basılan
  folyo / faturada telefon ayrıntısı, cari hesapta elle kayıt, profilde ek alanlar, giriş ekranının dili, haftanın ilk günü, belge
  şablonlarında otel ve banka bilgileri. Bakiyeli kapanmış hesap denetimi yeni bir ayar ve kapalı gelir; gece kapanışını kendiliğinden
  durdurmaz. Karşılığı olmayan ya da para / numara düzenini değiştirecek 10 alan ekrandan kaldırıldı, kayıtlı değerleri duruyor.
  Test: `GlobalSettingsEffectTest`. (M.U)
- **Simphony aktarıcısı (kapalı gelir):** Ayarlar → Simphony'de üçüncü kaynak. Simphony → RS PMS → IFC8; baytlar ve Fidelio'nun cevabı
  değişmeden geçer, RS PMS kopyasını kaydeder (kabul / ret Fidelio'nun cevabından; paralel dönemde folyoya yazılmaz). Aktarıcı Laravel'siz
  ayrı süreçtir (`scripts/simphony-aktarici.php`): veritabanı, uygulama ya da disk durunca kasa beklemez; kopya dosyada birikir,
  `pms:simphony-relay-import` işler. Aktarıcı ile IFC8 logundan gelen aynı çek bir kez kaydedilir. `pms:health` satırı, sahte IFC8
  (`scripts/simphony-sahte-ifc8.php`). Yolların karşılaştırması docs/04 §4.8, kurulum ve geri dönüş docs/28 §28.9. Yeni sütunlar:
  `pms_pos_interfaces.relay_host`, `relay_port`. Test: `SimphonyRelayTest`. (M.U)
- **IFC8 log okuma:** günü bitmiş dosyanın son satırı da okunur (günün son çeki kaybolabiliyordu); log dosyası olmayan klasör ekranda ve
  `pms:health`'te uyarı verir. docs/15'teki güvenlik duvarı örneğinde Simphony sunucusunun adresi düzeltildi (192.168.200.9). Test:
  `Ifc8LogImportTest`. (M.U)
- **Döviz kuru Suite8 kılavuzuyla karşılaştırıldı, farklar düzeltildi:** fiyat kodundan başka dövizdeki paket Fidelio'dan aktarılmış
  içerideki misafirde giriş gününün kuruyla yazılır (önceden günün kuruyla, konaklama boyunca değişirdi). Otel parasındaki fiyatın dövizli
  paketi de kur yenileme yöntemine uyar. No contracted rate'te aktarılmış kur kullanılmaz. Gelmemiş aktarılmış rezervasyonun uzatılan ya
  da öne alınan gecesi rezervasyonun kurunu alır. Paylaşım uyarısının toplamı otel parasındadır. Tablo: docs/20 §14. Test:
  `ImportedForeignStayTest`, `ForeignPackageContractRateTest`. (M.U)
- **Yeni rezervasyonla paylaş asıl kaydı kopyalar (Suite8 "a copy of the original reservation"):** elle fiyat, promosyon, paketler ve sabit
  ücretler ekranda işaretli gelir, kaldırılabilir; çocuk ve ek yatak işaretsiz. Elle fiyat kopyası fiyat girme yetkisi ister, 0 yetişkinli
  kayda geçmez. Önceden hiçbiri kopyalanmazdı. docs/03. Test: `ShareWithNewReservationTest`. (M.U)
- **Number of adults must match linked guests açıkken 0 yetişkinli paylaşan giriş yapabilir;** odayı ödeyen kaydın eksik yetişkini yerine
  onun profili sayılır. docs/07. Test: `ShareWithNewReservationTest`. (M.U)
- **Rezervasyon genel ayarları Suite8 ile alan alan karşılaştırıldı (docs/29):** Default Check In / Out Time ve günübirlik saatleri
  kaydediliyor ama kullanılmıyordu. Artık yeni rezervasyonda ETA dolu gelir, boş ETD çıkış saatiyle yazılır; resmî çıkış saati geçtiyse
  çıkışta uyarı ve onay çıkar (tekli ve grup). "Late C/O" işareti günübirlikte Day use saatine bakar. Eklenen seçenekler, varsayılan
  kapalı: varsayılan oda tipi ve fiyat kodu, tek odalı tipte oda atama, girişte kredi kartı iletisi, girişten sonra folyo, zorunlu oda
  değişim nedeni (kart ve oda planı), bağlı misafirlerde çocuk sayısı, belge ve yaş denetimi. Billing karşılaştırması yalnız tablo.
  docs/07, 29. Test: `ReservationGlobalSettingsTest`. (M.U)
- **Girişi geri al odanın durumunu sorar (Suite8 Undo Check In → Select room status):** pencerede Clean / Inspected / Dirty / Pick Up
  seçilir (kapalı housekeeping kodu ve zorunlu kontrol listesi geçilmemiş Inspected çıkmaz). Hazır seçim girişten önceki durum; girişten
  sonra değiştirildiyse bugünkü. Seçilmeden çağrılırsa aynı değer uygulanır; önceden oda Dirty kalır, ikinci giriş kirli oda uyarısına
  takılırdı. Odada içeride başka misafir varsa sorulmaz, değişmez; son paylaşan da geri alınınca oda ilk girişten önceki durumuna döner.
  Fidelio eşitlemesi durumu değiştirmez. Girişin değiştirdiği kat durumu artık oda durumu günlüğünde (`check_in`, geri alma
  `undo_check_in`). docs/03, 07, 25, 27. Test: `UndoCheckInRoomStatusTest`. (M.U)
- **Karttaki ek ücretler sözleşme kuruyla:** proforma ve gece kapanışıyla aynı tutar. Test: `ContractExchangeRateTest`. (M.U)
- **Fidelio Reservation 1 seçenekleri:** otelde açık olup RS PMS'te karşılığı olmayanlar eklendi (Ayarlar → Rezervasyon seçenekleri).
  Yüzdeyle istenen depozito sabit ücretleri de içerir (sıklığına göre; var olan talepler toplu değişmez). İptalden sonra kabul edilebilen
  bekleme listesi kayıtları: tarihler aynıysa liste, değilse ileti. Blokta *Öğün planına ekle* (varsayılan hayır): alınmamış odalar öğün
  sayılarına girer, alınan iki kez sayılmaz. Kartta fiyat kodunun asıl fiyatı ve ek ücretlerin toplamı. Blokta grubun uyruğu (üyeye
  yazılmaz). Yeni sütunlar: `pms_blocks.nationality_code`, `include_in_meal_plan`. docs/03, 07, 22. Test: `ReservationTabOneTest`. (M.U)
- **Profil seçim listelerinde birleştirilmiş profil yok (QA br):** blok formunun firma listesi ve hesap (FA) ödeyici listesi
  birleştirilmiş (düşen) profili gösteriyordu. Kaydın profili birleştirilmiş ya da etkin değilse seçili değer kayboluyordu, kaydetmek
  profili sessizce değiştirirdi. Artık `ProfileOptions` listeden birleştirilmiş ve silinmiş profili çıkarıyor. Kaydın profili listede
  yoksa seçili kalıyor ve nedeni yazıyor ("… profiline birleştirildi"); kaydedilirse NotMergedProfile reddediyor. Cari formu zaten
  böyleydi. Öteki profil listeleri (komisyon süzgeci, bekleme listesi adları) seçim kaydetmiyor. docs/26. Test:
  `MergedProfileSelectTest`. (M.U)
- **Taşınan ayarlar yeni menüyle anılıyor (QA bq):** ceza penceresindeki "politika etkin değil" metni artık "Rezervasyon seçenekleri
  → Politikalar" diyor (EN "Reservation Options → Policies"). Fiyat kodu kur ipucu "Rezervasyon seçenekleri → Kur" diyor. Ceza kodu
  yok iletisi de Politikalar sekmesini gösteriyor. docs/20 ve docs/22 güncel. Tarama testi lang, docs, app ve görünümlerde eski
  menüyle anılan kur / politika ayarı bırakmıyor. Test: `MovedSettingsMenuTextTest`. (M.U)
- **Ayar ekranlarında kod listesi ve doğrulama tek kural (QA bp):** Politikalar → ceza departman kodu listesi ödeme / depozito
  kodlarını (900–996) da gösteriyordu, seçilince ceza sessizce 105'e düşüyordu. Genel ayarlar → Billing listesi ise tersine yalnız
  ödeme kodu gösterip kayıtlı 105'i düşürüyordu (sekme kaydedilince boşalırdı); A/R iç ödeme departmanı 993 (internal) için de aynı.
  Liste, sunucu doğrulaması ve servis artık `GlobalSettings::codeRule` kullanıyor: ceza kodu etkin ve ödeme / depozito olmayan,
  mahsup kodu (`deposit_applied_code`) etkin ödeme / depozito, iç ödeme departmanı ödeme ya da internal. Uygun olmayan kod listede
  yok, gönderilirse reddediliyor; kayıtlı uygunsuz değer seçili ve uyarılı görünüyor (`setup/_code-select`). Mahsup kodunda etkin
  olmayan kod da artık seçilemiyor. docs/22. Test: `ReservationOptionsTest`. (M.U)
- **e2e Room Rack kirli süzgeci:** süzgeç doğru: YMF + Dirty tam olarak kirli YMF odalarını (1102, 1103, 1107, 1111) veriyor.
  Tohumdaki dolu 1102, otelin Fidelio ayarı (Room Status after Check In = Dirty) gereği girişten sonra kirli. 04-rooms akışı
  artık 1102'yi kirli listede bekliyor, temiz 1108'in listede olmadığını denetliyor. Test: `E2E_ONLY=04-rooms`. (M.U)
- **e2e refakatçi yaşı:** otelin Fidelio ayarıyla "Show age column for accompanying guests" kapalı olduğundan refakatçi yaş alanı
  varsayılan gizli. 02-reservation akışı önce alanın gizli olduğunu doğrular, ayarı Rezervasyon seçenekleri → Guests ekranından
  açıp yaşı (8) ve yaştan çocuk kategorisi önerisini sınar; sonunda ayarı otelin değerine döndürüp alanın ve listedeki yaşın yine
  görünmediğini doğrular. Test: `E2E_ONLY=02-reservation`. (M.U)
- **Kur sözleşmesi: iptal gecesi ve alan etiketleri:** girişte yenile kapalıyken sözleşmesiz rezervasyonda yalnız iptal ("cancelled")
  gecede kalmış kur artık aktarılmış kur sayılmıyor, giriş günü sözleşme günü olur (ActiveNightsGuardTest). Rezervasyon kartı kur
  ayarı ve fiyat kodu formunda fx_ alanlarının doğrulama etiketi eklendi (ValidationAttributeLabelsTest). docs/20. Test:
  `ContractExchangeRateTest`, `ActiveNightsGuardTest`, `ValidationAttributeLabelsTest`. (M.U)
- **Yeni rezervasyonla paylaş (Suite8 Share with new reservation, Reservation Manual s. 234):** kartta ve navigatörde (`Alt+S`). Misafir seçilir ya da yeni
  profil açılır, yetişkin sayısı (0 dahil) ve ilk kaydın master olup olmayacağı sorulur; aynı oda, tarih, oda tipi ve fiyat koduyla kopya tek işlemde
  açılıp paylaştırılır. İkinci oda satılmaz (overbooking, blok kotası, müsaitlik); çift tıklama tek kayıt açar. docs/03, docs/07.
  Test: `ShareWithNewReservationTest`, `ConcurrencyTest`. (M.U)
- **Farklı dövizli paylaşım:** 0 yetişkinli kaydın payı her kaydın kendi sözleşme kuruyla çevrilir, günün kuruyla değil. docs/03.
  Test: `ShareWithNewReservationTest`. (M.U)
- **Çıkış geri alınınca paylaşımlı oda kapasitesi:** geri gelen gecelerde toplam kişi oda tipi kapasitesini aşarsa uyarır, kaydeder. docs/07.
  Test: `ShareCapacityWarningTest`. (M.U)
- **Paylaşımda çift fiyat eşit bölünür: 2 + 0 yetişkin (Suite8, Reservation Manual s. 233, 240–241):** paylaşımlı kayıtta yetişkin 0 girilebilir;
  hesap fiyatı 0'dır, *Fiyat bölüşülür* seçilince çift fiyat iki kayda eşit bölünür (150 → 75 + 75), toplam kaybolmaz. Elle girilmiş fiyat da
  bölünür. Paylaşımsız kayıtta 0 yetişkin girilemez; odada yetişkin kalmayan gece uyarılır. House Status kişi başı ortalaması 0 yetişkinli
  kaydın payını odaya sayar. docs/03, docs/07. Test: `ShareZeroAdultsTest`. (M.U)
- **Bağımsız ve Master / Slave paylaşım — Varsayılan (Suite8): bağımsız.** Paylaştırırken *Asıl kayıt bu olsun*: bağlı kaydın harcamaları asıl
  kayda gider, geliş / çıkış değişikliği hepsine uygulanır, girişte paylaşanlar sorulur; sonradan iki yöne çevrilir. Var olan ve Fidelio'dan gelen
  paylaşımlar bağımsız kalır. Migration `2026_12_31_140000_share_master_slave` (dizinsiz iki sütun, yeniden çalıştırılabilir). docs/03, docs/07.
  Test: `ShareMasterSlaveTest`. (M.U)
- **Paylaşımlı odada toplam kişi uyarısı (QA bo, otelin kararı: uyarır, kaydeder):** paylaşım kurulurken ve paylaşanın kişi sayısı, odası ya da oda
  tipi değişince ortak gecelerdeki toplam kişi oda tipi kapasitesiyle karşılaştırılır. Tarih değişince (yalnız yeni kesişen geceler),
  bekleme listesinden kesinleşince ve iptal / no-show geri alınınca da uyarır. docs/07. Test: `ShareCapacityWarningTest`. (M.U)
- **Kur yenileme değeri genel ayarda da yönteme göre denetlenir:** Rezervasyon seçenekleri → Kur sekmesinde Day of month değeri 1–31,
  X days after arrival 1–365 ister (boş ya da aralık dışı kaydedilmez); yönteme ait olmayan gizli değer 0 kaydedilir. Kur ve Politikalar
  sekmeleri tarayıcıda açılıp değiştirilip yeniden açılarak denendi; eski no-show ayarı hiçbir ekranda / dilde yok. docs/20 §14. Test:
  `ContractExchangeRateTest`. (M.U)
- **Aktarılmış içerideki misafirin RS PMS'te eklenen gecesi aynı kurla:** Fidelio'dan gelen (sözleşme günü boş) içerideki rezervasyon
  uzatılınca ya da gecesi yeniden kurulunca yeni gecenin aktarılmış kuru olmadığından günün kuruna düşüyordu (aynı konaklamada iki kur).
  Artık aynı dövizde önceki son kurlu gecenin kuru kullanılır (yöntem No contracted rate değilken); PHP ve SQL kuralı aynı, paket elemanı
  gecenin dövizine oda satırıyla aynı kurla çevrilir. docs/20 §14. Test: `ContractExchangeRateTest`. (M.U)
- **Sözleşme kuru ve kur yenileme (Suite8 Reservation 2 → Exchange rates), tek kural:** dövizli fiyat kodu gecesi ve paket elemanı artık
  rezervasyonun sözleşme gününün fiyat kodu kuruyla çevrilir (önceden gece kapanışı her gece günün kurunu kullanıyordu). Gece kapanışı,
  proforma, paket çevrimi, iptal / no-show cezası, depozito, provizyon önerisi, gelir raporları, tahmin, günlük doluluk, House Status, oda
  yönetimi ve profil istatistikleri aynı `ContractExchangeRate` kuralını kullanır. Sözleşme günü kayıtta iş günü, girişte yenilenir
  ("Refresh at check in"), gece kapanışında yönteme göre (Not automatic, Monthly, Day of month, Day of week, X days after arrival, No
  contracted rate) ilerler. Ayar sırası rezervasyon (kart → Gece fiyatları, yetki `reservations.rate_override`, denetim kaydı) > fiyat kodu
  > Genel ayarlar → Kur; otelin değeri (girişte yenile açık, Not automatic) göçle. Yazılmış geceler ve Fidelio'dan aktarılmış gecenin kendi
  kuru değişmez. Varsayılanlar docs/20 §14. Test: `ContractExchangeRateTest`. (M.U)
- **Politikalar (Suite8 Policies 6) gerçekten uygulanıyor; otelin Fidelio ayarı:** Genel ayarlarda yeni `policies` grubu: depozito
  Do nothing / Automatic (+ "var olan rezervasyonlarda uygulanmaz"), iptal Do nothing / Ask / Automatic, no-show Do nothing / Automatic,
  iptal ve no-show cezası kayıt metni (boş = varsayılan). Ask: iptal penceresinde ceza sorulur, iptal eden kişi yazmamayı seçebilir
  (neden istenmez, denetim kaydı `cancellation_penalty_declined`); Do nothing: ceza yazılmaz. Gece kapanışının no-show cezası artık
  yalnız `policies.no_show_action` = Automatic iken (eski `billing.night_audit_no_show_penalty` kalktı, tek ayar). Varsayılan: Web
  API iptalinde Ask, Automatic gibi uygulanır. Göç otelin değerlerini (Automatic / Ask "Cancellation Amount" / Do nothing "No Show
  amount") canlıda önceden kaydedilmiş ayara da yazar, değişen her ayar denetim kaydında; departman 105 ve elle no-show ücreti aynen.
  docs/22. Test: `CancellationPolicyTest`, `NightAuditReportsTest`. (M.U)
- Rezervasyon seçenekleri → Kur: yenileme değeri yalnız "ayın günü" / "gelişten X gün sonra", gün yalnız "haftanın günü" yönteminde görünür (M.U)
- **Fidelio Reservation 2 / 4 / Rates ayarları, otelin değerleriyle:** öğün sayıları ekranında seçilen günün misafirleri (ek misafirler
  dahil; Display guests on mealplan forecast screen), ek misafir profilleri aç / kapa, ek misafirde yaş sütunu (kapalı), yetişkin = bağlı
  misafir giriş denetimi (kapalı), kopyalanan rezervasyona ek misafirlerin kopyalanması, yeni blokta kodun biçimden dolması (CCCMMYY;
  çakışmada sıra numarası), promosyon hesabı aç / kapa (No posting: indirim gece fiyatından düşülür). Otelde kapalı olup bizde olmayanlar
  docs/07'de "otelde kapalı, alınmadı" tablosunda (M.U)
- **Gün tipi fiyatları ayara bağlı (Calculate day type rates, varsayılan kapalı):** kapalıyken gün tipi takvimi bütün fiyat yollarında
  (fiyat sorgusu, kart, web API, yeniden hesaplama, tutarsızlık raporu) uygulanmaz; Gün tipleri ekranında uyarı ve ayara bağlantı. Migration
  yalnız fiyatı gerçekten etkileyen tanım varsa (gün tipli fiyat satırı ve takvimde o tip) ayarı açar, denetim kaydıyla (M.U)
- **Oda durumu otelin Fidelio değerleriyle:** girişten sonra Dirty, gece kapanışında dolu oda Dirty, çıkıştan sonra Dirty, no-show'da
  değişmez (önceki "yalnız çıkışta" teyidi kullanıcı talimatıyla kalktı). Kayıtlı ayar migration'la bir kez bu değerlere getirilir, denetim
  kaydıyla. İçeride misafiri olan odaya (paylaşımın ikinci girişi) kirli oda uyarısı / engeli çıkmaz. docs/eksikler, docs/07, docs/25 (M.U)
- **Rezervasyon seçenekleri sekmeli (Fidelio Global Settings → Reservation):** Genel, Oda durumu, Öğün planı, Kur, Misafir ve paylaşım,
  Fiyat ve paket, Blok, Politikalar, Web. Her alanın altında kısa açıklama, EN'de Fidelio adı. Her sekme ayrı kaydedilir, öteki sekmelerin
  değeri değişmez. Ayar araması sekmeleri ve alanları iki dilde bulur; mobilde sekme şeridi kayar. Kur ve politika sekmeleri genel ayar
  gruplarını (`global.exchange` / `global.policies`) kendiliğinden gösterir. docs/07 "Rezervasyon seçenekleri" (M.U)
- `guncelle.sh`: ekran derlemesi iş parçacığı sınırında düşmez (canlıda çıkış 134): önce işçiler durur, bütün derleyici havuzları tek iş
  parçacığı, üç deneme; yine olmazsa sınır ve kullanım yazılır. docs/15. Test: `UpdateScriptTest`. (M.U)
- Fidelio aktarım kartı son parti ayrıntısı: eksik kod türlerinin hepsi (oda, ülke, dil dahil) EN / TR adıyla; iç anahtar (languages, countries) görünmez (M.U)
- Oluşturma tarihine göre rezervasyonlar: iptal / no-show kaydın tutarı gelire ve gece toplamına girmez; ayrı "İptal / no-show tutarı (gelire girmez)" sütununda (M.U)
- **Fidelio grubu blok kartında ve rezervasyon kartında; grupla süzüp seçerek bağlama:** Fidelio aktarımı blok açmaz, üyeyi bağlamaz;
  grup adı (`GROUPNAME`) yalnız ham kayıttaydı ve Fidelio kaydı karşılığını yanlışlıkla `pms_blocks.name` gösteriyordu. Grup adı ham
  kayıtla aranabilir tutulur (yeni sütun, var olanlar göçte doldurulur; Fidelio'ya sorgu yok). Rezervasyon kartının *Blok* satırı
  "Fidelio grubu: …" der; blok kartında **Fidelio grubundan bağla**: grup seçilir, bloğun tarihleri içindeki bağlanmamış üyeler
  listelenir, seçilenler bağlanır (fiyat değişmez, başka grubun rezervasyonu kabul edilmez). Otomatik bağlama yok. docs/28 §28.2,
  docs/fidelio. Test: `BlockAttachTest`. (M.U)
- **Fidelio kodu RS PMS kodundan uzunsa kırpılmaz, açılmaz, eşleme satırı gösterilir:** Fidelio kod genişliği belgede yok; RS PMS kanal /
  VIP / pazar / kaynak kodu 3 karakter. Uzun kod (ör. kanal `BOOKINGCOM`) kırpılmadan eksik kod satırında ve ham kayıtta kalır,
  rezervasyon isteğe bağlı alanda yine gelir. Geçiş Merkezi eksik kodlar listesi bu satırda *Tanımı aç* göstermez, *Hepsini aç* atlar
  (kırpılmış kod başka koda bağlanabilirdi); sınırı ve `eslesme.json` satırını (`"channel_codes": { "BOOKINGCOM": "…" }`) yazar.
  docs/06. Test: `FidelioReservationCodesTest`. (M.U)
- **Fidelio aktarımı: en düşük no bilinmiyorsa kalan "en çok" der:** Fidelio numaraları yüksekten başlayınca (ör. 100001) kimlikten
  tahmin 0'a kadar sayıyordu: 20 bin profilde "kalan 100.360 · %0,2 · 27,9 saatte biter". En düşük no Fidelio'dan okunmaz (view'da `MIN`
  tam tarama olur); alt sınır yoksa kart "en çok … (tahmini)", yüzde "≥", bitiş "en geç" der ve *Toplamı say*'ı önerir. Alt sınır
  biliniyorsa (*Yenileri al*) tahmin değişmez. İmleç, sayaç ve Fidelio sorguları değişmedi. docs/06. Test: `FidelioSyncTest`. (M.U)
- **Calculate Share Price Together (SORU-50) — Varsayılan (Suite8): kapalı.** Yeni rezervasyon seçeneği; açıkken paylaşım fiyatı odadaki toplam
  kişiye göre hesaplanır, bölüşmede kişi başına pay ödenir. Kişi sayısı değişince diğer paylaşanın payı da yenilenir; var olan paylaşımlar ayar
  değişince yeniden hesaplanmaz. Tam fiyatta pansiyonun kime yazıldığı kartta yazıyor. Migration `2026_12_31_130000_share_rate_together`
  (varsayılanlı tek sütun, yeniden çalıştırılabilir). docs/03, docs/07. Test: `SharePriceTogetherTest`. (M.U)
- **İletilerde numaranın ne olduğu yazıyor (QA bj):** kayıt aktarma ("folyo no 000023" / "hesap no …"), kredi limiti, No Post, passer-by, cari
  hesap ve açık bakiye iletileri. Test: `BillingScreenTest`. (M.U)
- **Gece fiyatları tablosu (QA bm):** döviz sütunu geldi; Paket sütunu yazılmamış gecede de gecenin dövizinde ve yazılacak tutarla aynı; gece
  fiyatına oranlanan pansiyonun yazılan payı geceye de yazılır. *Net* başlığı "vergi hariç" der, ipucu açıklar. docs/07. (M.U)
- **Paylaşım fiyatı ile kendi para birimindeki dahil paket (SORU-49 × HATA-159):** sıfır fiyatlı paylaşanda her gece yazılan gereksiz "pansiyon
  oranlandı" kaydı kalktı; elle fiyatın alt sınırı bölünen paya kırpılmış pansiyon değil paketin gerçek değeri (gecedeki pansiyon payı da
  düzelir); pansiyon değişince payı gece fiyatını aşmaz. docs/03. Test: `SharePackageCurrencyTest`. (M.U)
- Yeni numarasız raporlar: oluşturma tarihine göre rezervasyonlar (günün aldığı rezervasyonlar), bekleme listesi (Waitlist ekranıyla aynı sıra, öncelik, neden, boş oda) ve vadesi gelen depozitolar (istenen / ödenen / kalan, para birimine göre ara toplam) (M.U)
- P4556 Faturası basılmamış departman kodu toplamları (günlük), vergi grubuyla: günün gelir kayıtları kodun vergi grubuna göre gruplu, ara toplamlı; seçim "faturası basılmamış" (varsayılan) / "tüm kayıtlar" (M.U)
- Raporlarda seçim kipi: P4333 geliş / çıkış tarihi, P4324 konaklama aralığı / içeridekiler (bugün) / oluşturma tarihi, P4329 konaklama aralığı / içeridekiler / geliş / çıkış; P4039 tarih aralığı (geçmiş geceler konaklayanlar, iş günü içeridekiler, sonraki geceler beklenen); P4375'e cut-off tarihi. Varsayılan kip ve gece kapanışı paketi eskisi gibi; kip basılı raporda ve favoride (M.U)
- **Geçiş provası (ölçekli, belge sırasıyla):** `MigrationRehearsalScaleTest` docs/28 §28.7–28.8'i sahte Fidelio kaynağıyla ekrandan
  baştan sona yürütür (profiller, Oracle kopması, bakım modu ve ölen parti, Tamamlama, eksik kodlar, rezervasyonlar, *Yeniden başlat*,
  folyo arşivi, canlı eşitleme, mutabakat, geçiş gecesi ve devir) ve her adımda toplamları kaynakla karşılaştırır. 20 000 profil /
  3 000 rezervasyonla MariaDB'de çalıştırıldı. Sahte kaynağın kimlik araması büyük listede doğrusal. docs/28. Test:
  `MigrationRehearsalScaleTest`. (M.U)
- **Mutabakat: aktarımdan önce çıkmış konaklama fark sayılmaz:** geçiş provasında (docs/28 adım 7.2) rezervasyonlar aktarılmadan önce
  Fidelio'da çıkış yapmış bugünkü konaklamalar (bilerek aktarılmaz: yalnız ham kayıt, konaklama folyo arşivinde) "RS PMS'te yok (eski
  PMS: Çıkış yaptı)" farkı olarak listeleniyordu; hiçbir işlemle kapanmadığı için 7.2 temiz olmuyordu. Artık bilgi satırıdır; içerideki
  misafirin RS PMS'te olmaması yine farktır. Test: `ParallelPeriodFixesTest`. (M.U)
- **Fidelio aktarımı: kilit dolu bekleyen kart "sırada" der:** geçiş provasında güncelleme sırasında parti süreci ölünce (sunucu yeniden
  başladı) kilit bir süre tutulu kaldı; *Sürdür*'den sonra kart "Çalışıyor · sonraki parti 03:22" deyip hiçbir şey yapmıyordu, takılmış
  gibiydi. Zamanlayıcı sırası gelmiş partinin kilidini 3 dk'dan uzun dolu bulursa kart "Sırada (… beri): aktarım kilidi başka bir işte …
  en geç 20 dakikada kendiliğinden düşer, hata değil" yazar; parti çalışınca satır kalkar. docs/28. Test: `FidelioSyncTest`. (M.U)
- **Fidelio aktarımı: son parti ayrıntısında kod türü ve atlama nedeni sözcükle:** kart iç anahtarları gösteriyordu ("missing vip_levels:
  16", "skipped no_show: 2", "status_6", "changed_in_rs_pms"). Artık "eksik VIP: 16", "atlanan gelmedi (no-show): 2", "çıkmış (yalnız ham
  kayıt)", "RS PMS'te elle değişmiş"; bilinmeyen Fidelio durumu numarasıyla. Geçiş provasında (docs/28) bulundu. Test: `FidelioSyncTest`. (M.U)
- **Fidelio aktarımı → Tamamlama: bittikten sonra gelen kayıtlar kartta yazar:** geçiş provasında (20 000 profil, 3 000 rezervasyon)
  eksik kodlar açılıp rezervasyonlar *Yeniden başlat*ıldığında ve canlı eşitleme yeni rezervasyon getirdiğinde bunlar tamamlamadan
  geçmiyordu (kimlik bildirimi, bağ, kart, promosyon, sanal numara yok); kart "Bitti · 137 / 145 rezervasyon" diyordu. Kart artık kaç
  profil / rezervasyonun sonradan geldiğini ve geçiş gecesinin son turunda (7.4) ya da *Başlat* ile işleneceğini yazar; sayılar binlik
  ayraçlı. docs/28. Test: `FidelioCompletionTest`. (M.U)
- **Fidelio aktarımı: eksik VIP / kanal / rezervasyon tipi kodu için "rezervasyonlar aktarılmaz" denmez:** geçiş provasında (docs/28)
  Rezervasyonlar kartı yalnız eksik VIP 16 varken kırmızı "bu kodlu rezervasyonlar aktarılmaz" diyordu; oysa VIP, kanal ve rezervasyon tipi
  rezervasyonu durdurmaz (alan boş kalır, kod açılınca önceden aktarılmış kayıtlara yazılır; tip yoksa varsayılan). Kart artık durduran
  türleri (oda tipi, fiyat, pazar, kaynak, para birimi) kırmızı uyarıda, ötekileri ayrı bilgi satırında gösterir. docs/06. Test:
  `FidelioReservationCodesTest`. (M.U)
- **Kuyruk işçisi yanlış bağlantıyı dinliyorsa Arka plan servisleri ve `pms:health` nedenini ve çözümünü söyler:** canlıda `.env`
  `QUEUE_CONNECTION=redis` iken crontab işçisi `queue:work database` dinliyordu; işler hiç alınmıyor, health yalnız "hiç sinyal yok" diyordu.
  İşçi her döngüde dinlediği bağlantıyı kaydeder; çalışan işçi başka bağlantıdaysa ekranda kırmızı kutu ve health'te HATA: doğru satır
  (`queue:work redis`) ve `pkill -u pms -f queue:work`. Ekrandaki crontab satırı artık `QUEUE_CONNECTION`'ın bağlantısını kullanır (sabit
  `database` değil). İşçi hiç yoksa health crontab satırını sorar. docs/15. Test: `HealthCheckTest`, `GlobalSettingsTest`. (M.U)
- **`guncelle.sh`: günlük dosyası ve "YARIDA KALDI" kutusu; `pms:health` bakım modunu HATA gösterir:** canlıda ilk güncelleme göçten
  sonraki bir adımda çıktısız yarıda kaldı, site bakımda kaldı, 503 ile fark edildi. Betiğin bütün çıktısı `storage/logs/guncelleme-*.log`'a
  da yazılır (`0600`, gizli değer yok); hata, Ctrl+C ya da sonlandırmada en sonda kutu içinde duran adım, adımın komutu, sitenin durumu
  (açık / yeniden açıldı / bakımda) ve yapılacak komut yazar. SSH kopması güncellemeyi durdurmaz. `git pull`'dan sonra kalan adımlar çekilen
  betikten çalışır; gövde tek işlev olduğundan dosya çalışırken değişse de betik bozulmaz (eski betikle başlayan güncelleme de biter).
  `pms:health` "Bakım modu" satırı: site bakımdaysa HATA, son güncelleme günlüğü ve komut. docs/15. Test: `UpdateScriptTest`,
  `HealthCheckTest`. (M.U)
- **Paketler ekranı:** elemanın harcama hakkı alanları ikinci satıra alındı; tablo 1366 genişlikte taşmıyor, tutar kutuları okunuyor. (M.U)
- **HATA-160 devamı: yönlendirilen bütün harcamalarda kaynak "oda no · misafir"** (minibar, Simphony, telefon, sabit ücret, elle kayıt); ters
  kayıt, bölme, aktarma, düzeltme, indirim ve faturada korunur. Kaynağı yazılmamış eski kayıtta boş kalır. **Ana folyoya yönlenen oda ücreti
  artık konaklayan rezervasyonun acenta komisyonuna sayılır** (Varsayılan (Suite8)), hedef rezervasyonda sayılmaz; aktarılmış kaydın yeniden
  aktarılması ya da çevrilmesi komisyon esasını şişirmez. Eski kayıtlar ve hesaplanmış komisyonlar değişmez. docs/03, docs/20. Test:
  `RoutedChargeSourceTest`. (M.U)
- **SORU-48: profil birleştirme ayrı yetki** (`profiles.merge`; Varsayılan (Suite8)): başlangıçta SUP, IT1, FOM ve varsa rezervasyon müdürü rolü;
  ön büro çalışanında yok. Cari hesabı olan profilde A/R yetkisi de gerekir. Onay penceresi taşınacak kayıtları sayar. docs/27. Test:
  `ProfileScreenTest`. (M.U)
- **İletilerde numaranın adı yazıyor:** "ana folyo no …", "folyo no …", "onay no …" (EN: master folio no., folio no., confirmation no.); grup
  yönlendirme, rezervasyon kaydı, geri alma, paylaşım, oda çakışması, no-show, minibar, bekleme listesi iletileri. (M.U)
- **HATA-160: ana folyoya yönlendirilen oda ücretinde "oda no · misafir"** Billing ekranında, folyo baskısında ve faturada görünüyor (Suite8).
  Yeni kayıtlarda kaynak rezervasyon, folyo ve profil alanları dolar; eski kayıtlar değiştirilmeden gece bağından gösterilir. Bakiye, vergi, Logo,
  komisyon ve indirim kuralı aynı; PROISV `POSTING_ORG_*` sütunları bu satırlarda artık dolu. docs/03. Test: `RoutedChargeSourceTest`. (M.U)
- **HATA-159: dövizli fiyat kodunda paket tutarı artık kendi para biriminde** (Suite8 Packages → Currency). Ayarlar → Paketler'de elemanın para
  birimi var (yeni elemanda otelin parası); 100 EUR fiyat + 500 TRY kahvaltı, kur 37 → 3.200 oda + 500 kahvaltı, folyo toplamı aynı. Var olan
  elemanların anlamı değişmez (para birimi boş = fiyatın dövizi); etkilenen paket, fiyat kodu ve gece sayısı ekranda listelenir, seçim yalnız
  yazılmamış gecelere uygulanır. Paket fiyatın tamamını alıyorsa kurulumda ve rezervasyonda uyarı. Migration
  `2026_12_31_120000_package_element_currency` (iki boş geçilebilir sütun, yeniden çalıştırılabilir). docs/03. Test: `PackageCurrencyTest`. (M.U)
- **Oturum süresi dolunca değişiklik kaybolmuyor (QA bh):** süre dolmadan 2 dk önce uyarı ve *Oturumu uzat*; dolunca sayfa örtülür, form
  kapanmadan yerinde yeniden giriş yapılır. Başka kullanıcı giriş yaptıysa sayfa açılmaz; form, şifre, kart ve kimlik no hiçbir yerde
  saklanmaz. Tarayıcı bekçisi çalışmadıysa giriş ekranı "değişiklik KAYDEDİLMEDİ" der ve aynı karta döner; 419 boş sayfası yerine ileti çıkar.
  docs/27 §27.5. Test: `SessionExpiryTest`, e2e `11-session`. (M.U)
- **Blok durumu kuralı ekranda yazıyor:** yeni blokta DEF seçilememesi (Suite8 Block Status → *Can Start?*) ve grup giriş / çıkış yapınca
  durumun TEN kalması (Suite8'de durum yalnız *Change Status* ile değişir) kılavuza uygundur, davranış değişmedi. Blok formu nedeni ve ayarın
  yerini, blok sayfası opsiyonda kalmış girişli grubu söyler; başlıkta durum kodu görünür. docs/03. Test: `BlockStatusHintTest`. (M.U)
- **Paylaşımlı odada fiyat seçimi (SORU-49) — Varsayılan (Suite8):** paylaştırırken ya da sonradan kartta seçilir: her kayıt kendi fiyatı
  (kılavuzun varsayılanı, bugünkü davranış), fiyat bölüşülür, tam fiyat bir kayıtta. Kuruş farkı kaybolmaz; kişi sayısı, pansiyon, promosyon,
  tek tarafın uzaması / erken çıkışı, iptal, geri alma ve ayrılma payı kendiliğinden günceller; yazılmış ve elle fiyatlı geceye dokunulmaz.
  Aynı gecede iki kayıt da fiyat ödüyorsa kart uyarır. Fidelio'dan aktarılan paylaşımların gece tutarı değişmez. Migration
  `2026_12_31_120000_share_rate_mode` (boş geçilebilir tek sütun, yeniden çalıştırılabilir). docs/03, docs/07. Test: `ShareRateTest`. (M.U)
- **Sonradan eklenen fiyat kısıtlaması var olan kaydı kilitlemez (QA bi):** kartta yalnız tarih, fiyat kodu ya da oda tipi değişince
  denetlenir. Firma / acenta değişikliği bütün satış kurallarını yeniden denetliyordu; artık yalnız anlaşmalı fiyatı denetler. docs/21.
  Test: `RestrictionAddedLaterTest`. (M.U)
- **`guncelle.sh`: eksik OCR aracı uyarısı** AlmaLinux / CWP'de `apt` yerine `dnf` komutunu gösterir. (M.U)
- **Eksik kod tamamlaması: profilde alan bazında koruma ve "sırada" durumu:** başka alanı (ör. telefonu) elle değişmiş profilin boş VIP'i
  artık yazılır (elle yazılan hiçbir şey ezilmez, aktarımın o profildeki elle değişiklik koruması aynı kalır); VIP'i elle değişmiş /
  boşaltılmış, anonim ya da RS PMS'te birleştirilmiş profile yazılmaz. Aktarım partileri kilidi tutarken ekranda "Sırada: aktarımın
  boşluğunu bekliyor, hata değil" yazar (en geç aktarım bitince tamamlanır). docs/06. Test: `LegacyCodeBackfillTest`. (M.U)
- **Geçiş Merkezi: Kurulacak bileşenler tablosunda uzun metin kendi sütununda kırılır:** Fidelio bağlantısı satırının uzun metni (1366
  genişlik, EN) sağdaki kontrol listesinin üstüne taşıyordu (tablo hücresi satır kırmıyordu, ızgara sütunu içeriğe göre genişliyordu).
  Test: `FidelioConnectionTest`. (M.U)
- **Geçiş Merkezi → Eksik kodlar: sonradan açılan kod önceden aktarılmış kayıtlara da yazılır:** VIP kodu (canlıda 16, 15, 12, 14) açılınca
  yalnız sonraki profiller VIP alıyordu. Artık kod açılınca, elle tanımlanınca ya da bu düzeltmeden önce açılmışsa, profilin VIP'i ve
  rezervasyonun VIP / kanal alanı Fidelio'ya gitmeden ham kayıttan (VIPCODE, CHANNELCODE) doldurulur: yalnız boş alan, aktarımın koruma
  kuralı (elle değişmiş / birleştirilmiş / anonim profil; işlem görmüş, durumu ya da alanı elle değişmiş rezervasyon) korunur, denetim izi
  aktarım kaynaklı, eslesme.json çevirisi uyulur. Zamanlayıcı (`pms:fidelio-code-backfill`) aktarım kilidiyle, sırada aktarım partisi yoksa,
  500'lük partilerle; istekte tarama yok, aktarım imleci değişmez. Bölümde durum satırı ve *Önceki kayıtları yeniden tara*. docs/06, docs/28.
  Test: `LegacyCodeBackfillTest`. (M.U)
- Ayarlar araması yeni eş sözcüklerle buluyor: "user rights" → Roller, "neden kodu" → Kod tabloları, "bekleme" / "waitlist" → Genel ayarlar. Türkçe arayüzde kat hizmetleri işaret adları (Bagaj yok, Odada kalmadı, Servis istemiyor, Çift kilit, Rahatsız etmeyin) durum düğmeleriyle aynı kuralla Türkçe (otelin adı korunur); Hızlı Rezervasyon ve kartta "Other CA" sütunu "Diğer çocuk" (docs/07, docs/03). (M.U)
- Misafir istekleri / trace: onay no ile kapanmış (iptal, no-show, çıkış yapmış) rezervasyona ve iş gününden önceki tarihe yeni kayıt anlaşılır iletiyle reddediliyor; var olan kayıtlar ve Fidelio'dan gelenler etkilenmiyor (docs/07). (M.U)
- P4329 fiyat farkı ayrıntılı: genel ve ara toplamda kod fiyatı, fiyat ve fark yalnız kod fiyatı olan gecelerden toplanıyor (Fiyat − Kod fiyatı = Fark); kod fiyatı olmayan geceler için altta "Kod fiyatı olmayan n gece toplama girmedi" notu (docs/10 RT5). (M.U)
- HATA-158: Navigatörde odasız girişin oda penceresi, bugün çıkacak ama misafiri hâlâ içeride olan odayı artık boş gibi başa koymuyor; oda en sonda "Dolu · çıkış bekleniyor" diye pasif. Kartın oda listesi değişmedi (docs/07). (M.U)
- **Fidelio folyo arşivi ve tamamlama: yavaş view'da pencere / parti süre bütçesine sığar:** kimlik aşamalarında 450 sn'yi aşan pencere
  (parti) sonrası o aşamanın büyüklüğü orantılı küçülür (100 kimlikten aşağı değil: yavaş view'da sorgu süresi 62–100 kimlikte
  aynı; 1000'de ölçülmedi, 70 sn'de bitmemişti), hızlı biten sonrası ikiye katlanarak ekrandaki değere döner; yarıda kalan (öldürülen) pencere / partiden sonra yarıya iner.
  Üst sınır durumda aşama başına (`cap`); kayıtlı parti, konum ve sayaçlar değişmez, göç yok. Gelir penceresi 1000 kimlikte 11 sorgu
  (~9,7 dk) sürüyordu. docs/28'e yavaş view için önerilen ayar tablosu ve süre tahmini (rezervasyon, tamamlama, folyo arşivi); docs/06.
  Test: `FidelioFolioArchiveTest`, `FidelioCompletionTest` (sahte saatle). (M.U)
- **Fidelio aktarımı: yavaş konaklama özeti view'ında rezervasyon partisi süre bütçesinde bölünür:** `PRO_ISV_RESERVATIONREVENUE` otelde
  sorgu başına ~53 sn. Rezervasyon partisi geç konaklamaların özetini 100'er kimlikle, imleç sırasıyla partinin başında okur; 450 sn'lik
  bütçe (kesin sınırın yarısı) sıradaki sorguya yetmeyecekse durur, parti okunan yerde bölünür (kalan rezervasyonlar sonraki partide,
  imleç yalnız yazılanların ardına ilerler). Kesin sınırda öldürme / yeniden deneme döngüsü yok, konaklama atlanmaz ya da iki kez okunmaz,
  kayıtlı parti değişmez; bir partide en çok 8 özet sorgusu (~7 dk). Test (sahte saatle, beklemeden): `FidelioSlowViewTest`. docs/06. (M.U)
- **Fidelio aktarımı: uyarlama kapalıyken parti süre yüzünden küçülmez:** yavaş parti sınırı yalnız uyarlama açıkken partiyi yarıya
  indiriyordu sanılıyordu, kapalıyken de indiriyordu (canlıda yavaş view yüzünden 500 → 62). Artık uyarlama kapalıyken başarılı parti
  sabit kalır; tekrarlayan hatada (ikinci hata) yarıya inme korunur. Ekran notu (EN + TR) ve docs/06 buna göre. Test: `FidelioSyncTest`. (M.U)
- **Bekleme listesi (Suite8 Waitlist):** yeni ekran Rezervasyon → Bekleme Listesi: gelişe ve önceliğe göre sıra, kalış boyunca boş oda, öncelik / neden
  değişikliği, kesinleştirme. Öncelik (1–9) ve neden rezervasyon kartında da var; nedenler Kod tabloları → Bekleme listesi nedenleri. Hızlı
  Rezervasyon'da dolu oda tipi bekleme listesine alınabiliyor. Migration `2026_12_31_110000_waitlist_reasons` (yeniden çalıştırılabilir, boş geçilebilir
  tek sütun). Belge: docs/07. Test: `WaitlistTest`. (M.U)
- **Trace rezervasyona bağlanıyor:** rezervasyon kartında *Trace / istek* düğmesi (açık sayısıyla); Misafir istekleri formunda onay no alanı. Gelişten
  önceki rezervasyona da tarihli istek yazılabiliyor. Test: `GuestRequestTest`. (M.U)
- Belgeler: docs/03, 08, 12, 14 ve eksikler'deki eskimiş "kaldı / yok" satırları güncellendi. (M.U)
- **Web API anahtarları ekranı (H2-11):** Ayarlar → Arayüzler ve aktarım → Web API Anahtarları. Liste (kapsam, durum, bitiş, son kullanım, dakikadaki
  istek sınırı), yeni anahtar, ad / sınır değişikliği ve iptal. Anahtar yalnız bir kez gösterilir; veritabanında özeti durur, değişiklik kaydına ne
  anahtar ne özeti yazılır. `pms:api-client` komutu aynı servisi kullanıyor ve artık o da değişiklik kaydı bırakıyor. Yeni yetki `setup.api_clients`
  (SUP, IT1). Belge: docs/11 §11.1. Test: `ApiClientSetupTest`. (M.U)
- Rezervasyon navigatörü: Giriş düğmesinin altında seçili satırda neden yazıyor (geliş bugün değil, oda atanmamış). Odasız gelişte Suite8 gibi Giriş (Alt+G) oda seçme penceresini açıyor; seçilen oda mevcut atama servisiyle atanıp aynı işlemde giriş yapılıyor, giriş olmazsa atama geri alınıyor (docs/07). (M.U)
- Kat Hizmetleri: "Temizle" düğmesi "İşareti kaldır" (EN "Remove flag") oldu (temizlik durumu sanılıyordu). Türkçe arayüzde durum düğmeleri Türkçe ad gösteriyor ("CL · Temiz", "TU · Toparlanacak"); otelin elle verdiği ad korunuyor. Telefon ekranında da aynı (docs/07). (M.U)
- Ayarlar menüsü araması eş sözcüklerle iki dilde buluyor: "rate code" / "fiyat kodu" → Fiyat kodları, "permission" / "yetki" → Roller, "night audit" → Genel ayarlar, "source" / "segment" → Kod tabloları, "parola" → Kullanıcılar …; Türkçe ek farkı (kodu / kodları) tolere ediliyor. Rapor ağacı araması da iki dilde ve ek toleranslı; "4415" yazınca Kat Hizmetleri ekranına götüren satır çıkıyor (docs/07, docs/10). (M.U)
- P4329 fiyat farkı ayrıntılı: genel toplamda tek para birimiyse kod fiyatı, fiyat ve fark toplamı yazılıyor; karışık para biriminde toplam boş, para birimi başına toplamlar raporun altında. İki para birimli rezervasyonun ara toplamı karışık toplanmıyor (docs/10 RT5). (M.U)
- **HATA-157 — gelecek tarihli içeridekiler ve kalan geliş / çıkış:** iş gününden sonraki tarih seçilince içeridekiler raporu bugünün misafirlerini o tarihle basıyordu; artık o gece konaklaması beklenen rezervasyonları (gece satırlarından, doluluk tahminiyle aynı kural; opsiyon işaretli) gösteriyor. Kalan geliş / çıkış yalnız o günün beklenen hareketlerini alıyor. Ekran başlığı, basılı başlık ve parametre satırı "Beklenen" diyor. Bugün ve geçmiş tarih değişmedi (docs/10 FO3, FO7). (M.U)
- **HATA-156 — aynı adlı acentalar raporlarda birleşmiyor:** gruplu raporlar (4589 komisyon, kasa, departman, 4609, P4329) kaydın kimliğine göre gruplanıyor; aynı adlı iki acenta iki grup, başlıkta profil no. P4333 acenta / şirket özeti ve P4326 indirimler de profil başına (indirimlerde aynı adlılar birleşiyordu). CSV ve eski gece kapanışı paketleri değişmedi (docs/10 §10.3). (M.U)
- **Ayarlar menüsü gruplu:** üst menüdeki tek uzun liste yerine Kasa, Rezervasyon, Fiyat yönetimi, Arayüzler ve aktarım, Sistem sütunları;
  soldaki ayar ağacıyla aynı kaynak (`App\Support\SetupMenu`), daha önce yalnız ağaçta olan ekranlar da menüde. Uzun menüler ekrandan taşmaz.
  Üstte **arama kutusu** var: yazdıkça süzer (Türkçe / İngilizce ad, aksansız yazım da olur), Enter ilk sonucu açar.
  Belge: docs/07. Test: `SetupCatalogTest`. (M.U)
- Kat Hizmetleri ekranında Yazdır (Alt+P): ekrandaki arama (süzgeç, blok, kat) Suite8 4415 HSK Rooms per Search gibi numaralı rapor olarak basılıyor; parametre satırı ve sayfa n / m var (docs/10 HK6). 4420 (kat görevlisine göre) otelde görevli ataması kullanılmadığı için eklenmedi.
- Yeni rapor 4589 Basit komisyon (Suite8 Simple Commission): acentaya göre gruplu; rezervasyon başına onay no, misafir, tarihler, gece, oda, komisyon %, esas ve komisyon; acenta başına ara toplam. Kaynak Komisyonlar ekranındaki acenta komisyonları; iptal edilen yok. P4329 raporunun adı dil dosyasına eklendi; her raporun adı iki dilde var mı testte (docs/10 FI14).
- Yeni rapor P4329 Fiyat farkı ayrıntılı: elle fiyatlı geceler rezervasyona göre gruplu, gece gece fiyat kodunun o geceki fiyatı, yazılan fiyat, fark, elle fiyatın kaynağı ve neden; rezervasyon başına ara toplam (docs/10 RT5).
- Cari yaşlandırma Suite8 numarasıyla: 4610 (hesaplar alfabetik) ve yeni 4609 (hesap türüne göre gruplu, tür başına ara toplam; Cashier Manual). 4501 Trial Balance Sep VAT bağlanmadı: İsrail'e özel KDV ayrımlı rapor, bizim defter dengesiyle içerik uymuyor (docs/10 §10.6).
- Raporlarda gruplu düzen (Suite8 gibi grup başlığı, ara toplam, genel toplam): departman kodu toplamları türe göre (gelir, ödeme, paid-out …), kasa raporu kasiyere göre, fiyat koduna göre rapor para birimine göre gruplu; ara toplam ekranda ve baskıda. Baskıda zebra satır, grup çizgisi ve kalın genel toplam. CSV düz kalıyor (docs/10 §10.3).
- Raporlarda Fidelio rapor numarası (Suite8 gibi numara önde): ağaç, başlık, zamanlanmış görevler ve e-posta konusu "P4001 İçerideki misafirler" gösteriyor; aramaya numara yazılabiliyor; CSV adında numara var. Numaralar yalnız otelin Fidelio ekranından (17 rapor), uydurulmadı (docs/10 §10.6). Basılı raporda parametre satırı (tarih, oda tipi, kullanıcı, işaretler) ve sağ altta "Sayfa n / m" var.
- **2.1 — blok kotasını aşan üyenin geri alınması reddedilmez, uyarır:** kota doluyken iptal / no-show üyeyi geri almak ya da erken çıkışı
  aynı gün geri almak artık "kota aşılıyor" diye reddedilmiyor; SORU-42 gibi sarı uyarıyla (kota yetmeyen / blok dışı geceler) kaydediliyor.
  Kural tek yerde (`recountStay`); uyarı Navigatör'de görünür. Kotayı elle düşürme, kotadan yeni alım ve oda tipi değişikliği reddedilmeye
  devam eder; otelin overbooking kuralı değişmedi. Belge: docs/03. Test: `BlockScenarioTest`. (M.U)
- Test: 1. yayından (bdf18bdb) kalan kullanıcısız `manual` değişiklik izi profili "RS PMS'te elle değişmiş" yapmıyor; yükseltmeden sonra Fidelio güncellemesi sürüyor. Profil koruması yalnız kullanıcılı izle (personel) çalışıyor (docs/06).
- Fidelio aktarımının (dilim ve CSV) yazdığı değişiklik kaydı artık *elle* (`manual`) değil, `fidelio_import` kaynaklı (QA ay). Örnek: Fidelio'da kalkan gecenin silinme izi. Değişiklik kaydı ekranı ve rezervasyon kartının *Değişiklikler* listesi kullanıcısız kayıtta "sistem" yerine *Fidelio aktarımı* ya da *Fidelio eşitlemesi* yazıyor. Aktarımın izi elle değişiklik sayılmıyor; eşitleme kuralları değişmedi (docs/03).
- Rezervasyon Navigatörü'nün alt özetinde (*Folyolar* satırı) Fidelio rezervasyonunun *Folyo hareketleri* bağlantısı var (QA aw). Görme + folyo yetkisi olan (ör. muhasebe) rezervasyonun folyo arşivi sayfasını artık açabildiği bir ekrandan buluyor; *Fidelio kaydı* ekranı düzenleme yetkisi istiyor. Folyo yetkisi yoksa, arşivde satır yoksa ya da misafir anonimse bağlantı görünmüyor.
- Fidelio aktarımı → *İstekler* listesinde folyo arşivi ve tamamlama satırı artık "Okunan: 0" göstermiyor; o çalıştırmada okunan satırı ve aşamayı yazıyor (QA au). `pms:fidelio-folio`, arşiv aktarım partisine ya da başka isteğe okumadan yol verdiğinde önceki turun sayısını basmıyor: "0 satır" ve "yol verdi" diyor (QA av).
- Fidelio aktarımı → Rezervasyonlar kartındaki sıra notu artık ne yapılacağını söylüyor (HATA-155): rezervasyon, profil turu bir kez sonuna dek bitince açılır; sonradan *En yeniden başla* kapatmaz. Bu sürümden önce bitip en yeniden başlatılmış profil turu kanıtsız açılmaz (yarım aktarılmış otelde sırayı yanlışlıkla açmamak için); profil turunu sonuna dek bitirmek yeter. Kod değişmedi; docs/28 §28.8 ve yarım profille yükseltme testi eklendi.
- **HATA-154 ek (düzen):** `FidelioImporter::rsNightPrice` açıklaması yeniden metodun üstünde (inceleme notu). (M.U)
- **HATA-154 ek:** tarihi elle değişmiş Fidelio rezervasyonunda yalnız RS PMS'te olan geçmiş (iş gününden önceki) gece artık hiç değişmez
  (yeniden fiyatlanmaz, oda tipi / kişi kalır); Fidelio'da karşılığı olan geçmiş gece Fidelio'ya uyar. Yeniden fiyatlanan gecede para birimi
  değişirse eski kur ve döviz tutarları boşalır. Belge: docs/18 §3. Test: `ManualDatesNightsTest`. (M.U)
- **SORU-46 — Fidelio rezervasyonunun geçişten önceki geceleri "ücreti yazılmamış gece" uyarısına girmez:** gece kapanışı kontrolü
  Fidelio'dan gelen rezervasyonun RS PMS'in ilk kendi gününden önceki gecelerini saymaz (Fidelio yazdı, bakiye 879 ile devredildi); kaç
  gecenin bu nedenle atlandığı kontrolün altında görünür. RS PMS'in kendi rezervasyonları ve geçişten sonraki geceler eskisi gibi uyarılır.
  EN + TR. Belge: docs/20. Test: `UnpostedLegacyNightsTest`. (M.U)
- **Gece kapanışı notu kipin adını söyler (QA ax):** Geçiş Merkezi Veri aktarımı kipindeyken gece kapanışı ekranındaki "kapanış kapalı" notu
  "Paralel dönem" diyordu; artık o anki kipin adıyla başlar (Veri aktarımı / Paralel dönem). EN + TR. Test: `ParallelBusinessDayTest`. (M.U)
- **HATA-154 — tarihi elle değişmiş Fidelio rezervasyonunda başlık ile geceler ayrışmaz:** RS PMS'te tarihi elle değişmiş rezervasyonda
  Fidelio'nun oda tipi / fiyat değişikliği yalnız başlığa yazılıyordu (geceler eski oda tipi, kod ve fiyatla kalıyordu). Artık elle
  değişmeyen alanlar korunan tarihlerin gecelerine de yazılır: oda tipi; kişi sayısı (elle değişmediyse); fiyat (elle değişmediyse) Fidelio'da
  da olan gecede Fidelio'nun gece fiyatı ve kodu, yalnız RS PMS'te olan gecede yeni koda göre RS PMS fiyatı. Elle değişen alan başlıkta da
  gecede de korunur. Elle fiyatlı ve folyoya işlenmiş gece değişmez; başlık toplamı gecelerden. Belge: docs/18 §3. Test:
  `ManualDatesNightsTest` (tarih / kişi / fiyat birleşimleri). (M.U)
- Canlıya geçiş yönergesi (docs/28 §28.8) geçiş gecesine adım 7.5 eklendi: iş günü eşitlendikten sonra Müsaitlik ekranında paralel dönem aralığı için 31 günlük parçalarla *Yeniden hesapla*. Paralel dönemde geride kalan günlerde çıkmış misafirin kalınan gecesi böylece satışa girer (HATA-153). Fidelio'dan yazılan geçmiş günlerin oda sayısı korunur.
- Doğum tarihinde yıl başta yazılmış tireli tarih (`80-12-31`) artık gün iki haneli yıl sanılarak 1931 olmuyor. Tireli biçimde iki haneli yıl yalnız harfli ayla (`15-MAR-45`) aranıyor (inceleme Dev4).
- Test: FidelioLockRaceTest'te personel işleminin kilidi aldığı artık sabit 700 ms beklemeyle varsayılmıyor; çocuk süreç sinyal dosyası yazıyor, aktarım bundan sonra başlıyor (en çok 30 sn). MariaDB'deki tek seferlik hatanın bu testten çıktığı kanıtlanmadı; yük altında kırılganlığı kaldırmak için.
- Folyo arşivi kartı ve komutu QA notlarına göre düzeltildi (ap, aq, ar, at).
  - Notlar: view başına bir kez çıkıyor ve aşamanın adını söylüyor. Gelir view'ı yoksa üç not yerine tek not yazılıyor.
  - Başlat: bittikten sonraki *Başlat* önceki turun notlarını, son hatasını ve tur sayaçlarını siliyor.
  - Son çalıştırma satırı: satır okumayan çalıştırmada da güncelleniyor.
  - Rezervasyonlar baştan alınınca duraklama: hata sayılmıyor. Neden kartta tek satır, istek listesinde istek *Bitti* görünüyor, *Hata* değil.
  - `pms:fidelio-folio` çıktısı: arşivdeki gerçek sayıyı yazıyor. Kilit meşgulse "istek sırada" diyor.
  - Yüzdeler Türkçede virgüllü.
  - Belgede elle duraklatılan kart için düğme adı *Sürdür*.
- Fidelio tarihlerinde iki inceleme notu kapandı (Dev4).
  - İki haneli yıl (`01.02.25`) artık bugünün saati sanılmıyor; Oracle kuralıyla çözülüyor (00–69 → 20yy, 70–99 → 19yy).
  - Doğum tarihinde yüzyıl belirsizse alan boş kalıyor, ham değer veri farkına düşüyor.
  - Yalnız saat ya da yıl (`12:30`, `2025`) okunamaz sayılıyor.
  - `24:00` saatli tarih o günün tarihi olarak okunuyor; gün kaybolmuyor, folyo arşivinde ham değer ek alanda kalıyor.
- Fidelio folyo arşivi sayfası (salt okunur) artık görme ve folyo görme yetkisiyle açılıyor (SORU-44, SORU-45).
  - Gereken yetkiler: profiles.view ya da reservations.view, ayrıca cashiering.billing. Düzenleme yetkisi gerekmiyor; biri eksikse 403.
  - RS PMS'e alınmış Fidelio rezervasyonunun *Fidelio kaydı* ekranında da *Folyo hareketleri* bağlantısı var: `reservations.fidelio-folio`, arşivde satırı varsa görünür.
  - Düzenleme yetkisi olmayanın geri bağlantısı listeye gidiyor.
- Fidelio aktarımı → İstekler listesinde folyo arşivi isteğinin adı Türkçe ve İngilizce yazılıyor (HATA-151). Artık anahtar görünmüyor. Bütün istek türlerinin iki dilde de adı olduğu testle denetleniyor.
- Açık bakiye isteğinin hatası (geçiş gecesi değil, kip) adım ve kip adlarını artık anahtar olarak saklıyor (HATA-152). İstek listesinde ekranın dilinde görünüyor; zamanlayıcının dilinde kalmıyor. Kodlu notların parametresi liste de olabiliyor; her öğesi çevrilip virgülle birleştiriliyor.
- Fidelio aktarımında takvimde olmayan tarih (ör. `31.02.2025`) artık sonraki aya kaymıyor (QA as). Alan boş kalıyor; ham değer veri farkına "Okunamadı" olarak, folyo arşivinde de satırın ek alanına yazılıyor. Bilinen tarih biçimleri değişmedi.
- Müsaitliğin yeniden hesabı Fidelio'nun geçmiş gün oda / OOO / OOS sayısını yalnız RS PMS'in ilk kendi gününden önce korur; o gün ve sonrası, `legacy_system` işareti kalmış olsa da bugünkü oda tablosundan hesaplanır (inceleme önerisi, Dev2).
- **Belge düzeltmesi: olmayan `pms:rebuild-inventory` komutu.** Belgede ve kod yorumunda böyle bir komut geçiyordu. Yerine Müsaitlik ekranındaki *Yeniden hesapla* (Alt+R) yazıldı; Fidelio'nun yazdığı geçmiş günlerin korunduğu da eklendi (docs/03).
- **Tamamlamanın *Baştan* onay metni gerçeğe uyduruldu.** Metin "yalnız profiller yeniden gezilir" diyordu. Gerçekte bütün aşamalar yeniden çalışır: profiller, rezervasyonlar, geçmiş konaklamalar ve envanter. Hiçbir kayıt silinmez. Profilde yalnız boş alan dolar ve elle girilen değer ezilmez. Gece promosyonu, sanal numara ve tamamlamanın yazdığı envanter günü Fidelio'nun son hâline güncellenir; RS PMS'in kendi envanter günü korunur (TR / EN, docs/06 §6.10).
- **Fidelio tamamlama: rezervasyon aşaması rezervasyon aktarımını bekler.** Aktarım bitmeden aşama bitmez ve geçmiş konaklamalar aşamasına geçilmez; önceden geçilseydi henüz gelmemiş rezervasyon geçmiş konaklama sayılırdı. Beklerken gelen rezervasyonlar işlenir. Kartta "Rezervasyonlar bekleniyor" yazar. Aktarım bitince (ya da bittikten sonraki *Yenileri al* turunda) aşama kendiliğinden sürer. Beklerken yeni rezervasyon yoksa zamanlayıcı istek açmaz. Yönerge (docs/28 §28.8 adım 3 ve 5) geçmiş konaklamalar aşamasıyla birlikte güncellendi.
- **Fidelio aktarım paneli: açık bakiyeler yalnız geçiş gecesi; sürdürme düğmesinin adı.** *Açık bakiyeler* kartı en alta indi. Düğme, adres, istek kuyruğu (sıraya girerken ve çalışırken) ve `pms:fidelio-sync --balances` yalnız geçiş gecesi koşullarında açık: kip *Veri aktarımı* / *Paralel dönem*, rezervasyon aktarımı bitmiş ve hazırlık listesinde değil, kontrol listesinde son kapanış ile son rezervasyon eşitlemesi son 12 saatte işaretli. Değilse nedeni kartta, komutta ve istekte yazılır; eski provadan kalan işaret kapıyı açık tutmaz. Elle duraklatılan kart *Sürdür*, üst üste hatayla duran kart *Tekrar dene* gösterir. Komut, isteğin kodlu hatasını artık okunur metin olarak yazar. Yönerge (docs/28 §28.8) buna göre güncellendi.
- **2. yayın aktarım yönergesi (docs/28 §28.8):** otelde adım adım sıra (sayım ve disk, profiller sürerken güncelleme, tamamlama, rezervasyonlar, promosyon / sanal numara / envanter, folyo arşivi, geçiş gecesi açık bakiyeler ve son turlar); her adımda panel, süre formülü, yalnız SELECT COUNT sayım sorguları, disk hesabı ve sorun çözümü; paneldeki sıra bulguları. (M.U)
- **Folyo arşivi, ikinci inceleme (docs/06 §6.11):** kimliği 0 olan gelir satırları sahipsiz / hesap geliri sayılır ve okunur; ileri tarihli sahipsiz satırlar ilk pencerede; önceden dolu aralık ya da view boş dönerse arşiv toptan "Fidelio'da artık yok" işaretlenmez, not çıkar; büyük hesabın sayfaları bütün kolonlarla sıralanır; arşiv sırası gelen aktarım partisine ve canlı eşitlemeye yol verir; rezervasyonlarda *Yenileri al* arşivi durdurmaz. (M.U)
- **Folyo arşivi inceleme düzeltmeleri (docs/06 §6.11).**
  - Gelir satırı anahtarı artık sahibin bütün satırlarıyla, yazma dilimlerine bölünmeden önce belirlenir. Anahtar: sahip | detay | gün | içerik özeti. Bütünüyle aynı satırlar 1000. / 1001. sırada olsa da ikisi de kalır.
  - Rezervasyonu ve hesabı olmayan gelir satırları da alınır: dördüncü aşama, `DDATE` tarih pencereleri; 1990 öncesi ve tarihsiz satırlar son pencerede.
  - Yeniden okumada Fidelio'dan kalkan hareket ya da gelir satırı silinmez. `removed_at` ile "Fidelio'da artık yok" işaretlenir; profil kartında ayrı listede durur, toplamlara girmez. Geri gelirse işaret kalkar.
  - Pencere genişliği aktarım imlecinin kuralını izler: yarıdan az satırda iki katı, dolu pencerede görülen sıklık. Bir çalıştırma yaklaşık 40 sn'lik süre bütçesince art arda pencere okur; Fidelio'ya aynı anda tek sorgu gider. Kart son hızı gösterir.
  - Pencere sürerken *Baştan* ya da parti büyüklüğü değişikliği artık ezilmez (sürüm numarası, satır kilidi). Pencere başlamadan hata sayacı artar: çöken ya da süre sınırına takılan pencere de hata sayılır, üçte imleç duraklar.
  - Tek hesabın gelir satırları satır tavanını aşarsa sayfa sayfa okunur; arşiv durmaz.
  - Profil kartındaki listede miktar ondalığıyla görünür. (M.U)
- **Profil kartında Fidelio "Folyo hareketleri"**: geçmiş konaklama listesinde arşivde hareketi olan Fidelio konaklamasından salt okunur
  folyo hareketleri ve gece geliri sayfası (kart numarası maskeli, `cashiering.billing` yetkisiyle, yalnız profilin kendi konaklaması). (M.U)
- **Fidelio folyo arşivi (PRO_ISV_POSTINGS, PRO_ISV_RESERVATIONREVENUE)**: bütün geçmiş folyo hareketleri (45 kolon) ve gece başına gelir
  (86 kolon) salt okunur iki arşiv tablosunda (`pms_legacy_postings`, `pms_legacy_revenue`), her kolon tipli; RS PMS folyosuna, defterine,
  gün sonuna, istatistiğe ve Logo'ya karışmaz, açık bakiye devri değişmez. Ayrı imleç (Ayarlar → Fidelio aktarımı → *Folyo arşivi*,
  `pms:fidelio-folio`): kimlik pencereleriyle en büyükten küçüğe, yalnız SELECT, tekil, başlat / duraklat / sürdür / baştan; rezervasyon
  aktarımı bitmeden ve hazırlanan varlıkken başlamaz. Kart numaraları maskeli; tipe uymayan ve yeni kolon değerleri `extra`'da. 1 milyon satır
  tahmini docs/06 §6.11. (M.U)
- **Belge: gece promosyonunda bilinen istisna (koordinatör):** RS PMS'in promosyonsuz yeniden fiyatladığı gecede Fidelio indirimi
  sayılmaya devam eder; otelin cevabı (Fidelio gece fiyatı indirimli mi) gelince ele alınacak. Belge: docs/06 §6.10. (M.U)
- **SORU-43 — "Fidelio kaydı" ekranında gece promosyonları ve sanal numaralar; kimliksiz satırlar Veri farkı'ndan açılır:**
  rezervasyonun (`/reservations/{id}/fidelio`) ve profil kartındaki geçmiş konaklamanın (`/profiles/{id}/fidelio/stays/{no}`) Fidelio
  kaydına iki bölüm eklendi (listenin sonunda). *Gece promosyonları*: rezervasyonun gecelerinin `PRO_ISV_PROMOTIONS` ham satırları, gece
  sırasıyla; RS PMS'te gecesi olan satırda durum (Sayılıyor / Bilgi: RS PMS satırı sayılıyor / Fidelio'da artık yok). *Sanal dahili
  numaralar*: `PRO_ISV_VIRTUALNUMBERS`. Kolon karşılıkları (promosyon, sanal numara, günlük oda / OOO view'ları) kolon-kolon belgesinden,
  İngilizceleriyle. Veri farkı ekranına **Kimliksiz satırlar** listesi: `bos:` anahtarlı satır "Fidelio kaydı" ekranında bütün
  kolonlarıyla açılır (geçiş yetkisi). E2E: Fidelio kaydı ve kimliksiz satır ekranı açılışı. EN + TR. Belge: docs/06 §6.8, §6.10.
  Test: `FidelioRecordScreenTest`, e2e `07-admin`. (M.U)
- **Gece promosyonunda RS PMS'in kendi satırı önce gelir (paralel dönem, koordinatör kararı; Dev2 sorusu):** RS PMS'te yeniden
  fiyatlanan Fidelio gecesinde RS PMS'in promosyon satırı ile Fidelio'nun satırı birlikte kalır (Fidelio satırı "artık yok" işaretlenmez,
  silinmez). Gecede RS PMS'in kendi geçerli satırı (`legacy_system` boş) varsa gece toplamı ve `pro_isv_promotions` yalnız onu sayar;
  Fidelio satırı bilgi olarak "Fidelio kaydı"nda görünür. RS PMS satırı yoksa Fidelio satırı sayılır. Önceden aynı gecenin indirimi iki
  kaynaktan toplanıyordu. Folyo ve gece fiyatı değişmez. Göç view'ı yeniden kurar (veri değişmez). Belge: docs/03, docs/06 §6.10,
  kolon-kolon. Test: `FidelioProisvExtrasTest`. (M.U)
- **HATA-150 — yeniden fiyatlanan rezervasyonda Fidelio gece bağı ve gece promosyonları kaybolmaz:** kişi sayısı, fiyat kodu, oda tipi
  (paylaşımcılar dahil), promosyon, elle fiyat, tarih değişikliği ve iptalin geri alınmasında tarihi süren gece silinip yeniden açılmaz,
  yerinde güncellenir (id, `legacy_id`, Fidelio promosyonları kalır; fiyat yeni hesaptan; eski döviz tutarı yeni fiyatla kalmaz). Gerçekten
  kalkan gece promosyonlarıyla, eşitlemenin değiştirdiği DETAIL_ID eskisiyle değişiklik kaydına yazılır. RS PMS'in kendi promosyon satırı
  yenilenir. Fidelio promosyon tutarı yeni toplamı etkilemez. Folyoya işlenmiş gece değişmez. EN + TR. Belge: docs/06, docs/22.
  Test: `NightRowsKeptTest`, `ParallelPeriodFixesTest`. (M.U)
- **Fidelio gece promosyonu RS PMS'in kendi satırını ezmez (Dev2 incelemesi):** gecenin var olan satırları eşlenirken yalnız aktarımın
  yazdığı satırlar (`legacy_system`) okunur; kodu RS PMS promosyonuna eşlenen kodsuz Fidelio satırı RS PMS satırının tutarını
  değiştirmez, ayrı satır olarak yazılır. Belge: docs/06 §6.10. Test: `FidelioProisvExtrasTest`. (M.U)
- **Gece sorgusu koruması (HATA-102) Fidelio tamamlama dosyalarını tanır:** `ActiveNightsGuardTest` izin listesine `FidelioProisvExtras`
  ve `FidelioCompletion` gerekçesiyle eklendi (geceyi durumundan bağımsız legacy_id ile bağlar); satırlar gelistirme/gece-yerinde ile
  aynı (birleşmede çakışmaz). (M.U)
- **Fidelio'da artık olmayan gece promosyonu "artık yok" işaretlenir; en eski gün okumasında geçici hata yeniden denenir (Dev2
  incelemesi, koordinatör kararı):** tamamlama imlecinin yazdığı gece promosyonu satırı (`legacy_system`) gecenin okuması başarılıyken
  Fidelio'da artık yoksa (kural kalktı, kod ya da kodsuz kuralın adı / türü değişti, gecenin satırı kalmadı) silinmez, `removed_at` ile
  işaretlenir; toplama ve PROISV view'ına girmez, geri gelirse işaret kalkar. Kodsuz kuralın adı değişince gece toplamı iki katına çıkmaz.
  Elle girilen satıra dokunulmaz; view tümden boş dönerse işaretlenmez. En eski envanter günü sorgusunda geçici hata parti hatasıdır
  (yedek sınıra geçilmez); yedek yalnız sorgu desteklenmiyorsa. Belge: docs/03, docs/06 §6.10. Test: `FidelioProisvExtrasTest`. (M.U)
- **Müsaitlik yeniden hesabı Fidelio'nun geçmiş gün envanterini ezmez (Dev4 incelemesi):** `AvailabilityService` aralığı yeniden
  hesaplarken tamamlama imlecinin yazdığı günde (`legacy_system` dolu) oda / OOO / OOS sayısını Fidelio'nunki olarak bırakır; satılan oda ve
  blok eskisi gibi hesaplanır, `available` bunlardan. Önceden rezervasyon aktarımının sonu, eski gelişli misafirin tarih değişikliği ya da
  müsaitlik ekranındaki yeniden hesap bu günleri bugünkü oda sayısıyla eziyordu (o günlerin istatistiği de değişirdi). Bugün ve sonrası
  değişmez. Belge: docs/03, docs/06 §6.10. Test: `FidelioAuditFixesTest`, `FidelioProisvExtrasTest`. (M.U)
- **Tamamlama: geçmiş konaklamaların promosyon / sanal numarası, envanter en eski güne kadar, boş kimlikli satır (Dev2 incelemesi):**
  rezervasyona alınmamış Fidelio konaklamalarının (geçmiş konaklama ham kayıtları) gece promosyonları ve sanal numaraları yeni *geçmiş
  konaklama* aşamasında okunur, ham kayıtta saklanır. Envanter boş dilimde değil Fidelio'nun en eski gününde (MIN(DDATE), turda bir kez)
  biter; okunamazsa 12 boş dilim / 1990. Kimliği ya da günü boş satır içeriğiyle (özet anahtarıyla) ham kayıtta, veri farkında. Tek
  gecenin promosyonu ve sanal numarası tavanı aşarsa sayfalanır. `available` eksiye düşmez; tamamlamanın yazdığı gün (`legacy_system`)
  yeniden okumada güncellenir, RS PMS satırı korunur. Gece promosyon satırı promosyon + kural koduyla (harfe duyarlı) eşlenir: kural adı
  değişince çift satır olmaz (Dev3). `kept_rs_pms` veri farkı türlerinde. EN + TR. Belge: docs/03, docs/06 §6.10. Test:
  `FidelioProisvExtrasTest`, `FidelioCompletionTest`. (M.U)
- **Gece promosyonu, envanter ve kilit sırası düzeltmeleri (Dev3 incelemesi, f880ed0b):** gecede aynı promosyonun her kuralı ayrı satır
  (kural kodu / adı / türü gece satırında; aynı kural iki kez gelirse tutar toplanır, hiçbir tutar kaybolmaz); promosyon ve kural kodu
  kesilmez (3 → 20; tanım ekranı da 20), promosyon Fidelio kodunun tamamıyla bulunur, ayrı kodlar birleşmez, RS PMS'in kodu yalnız aynı
  kodda bağlanır. PROISV view'ı gece satırının kuralını verir. Günlük oda / OOO view'ı okunamazsa envanter aşaması o turda atlanır,
  "bitti" yazılmaz; izin gelince *Başlat* yeniden okur. Promosyon ve sanal numara yazımı rezervasyonları ortak sırayla (id) kilitler.
  Rezervasyon partisi en çok 2000 gece. Belge: docs/03, docs/06 §6.10, kolon-kolon.md. Test: `FidelioProisvExtrasTest`,
  `FidelioLockRaceTest` (MariaDB). (M.U)
- **Ek misafir satırları ham kayıtta, geçmiş konaklama yeniden kurulunca ek misafirler döner (Dev4 incelemesi):** `PRO_ISV_MULTIGUEST_LIST`
  satırları rezervasyon başına ham kayda yazılır; `pms:legacy-stays` misafir satırlarından sonra bu ham kayıtlardan ek misafir
  (`accompanying`) satırlarını da kurar (anonimleştirilmiş profile yazılmaz, hiçbir satır silinmez) ve sayısını söyler. EN + TR.
  Belge: docs/06, kolon-kolon.md, README. Test: `ReleaseTwoRehearsalTest`. (M.U)
- **Tamamlama imleci: yarıda kalan parti hata sayılır; testçi düzeltmeleri:** parti başlamadan durum satırına işaret yazılır; süreç
  parti bitmeden sonlanırsa (çökme, süre sınırı) sonraki parti bunu hata sayar, üçüncüde imleç duraklar ve aynı parti sonsuz denenmez
  (Dev4 incelemesi). HATA-147: istek sırasında `complete` türünün adı (TR / EN). Kimlik bildiriminde `DOGUMTARIHI` (DOGUMTARIHI2'nin
  yedeği) Veri farkı'nda "Saklanmıyor" görünmez. Belge: docs/06 §6.10, kolon-kolon.md. Test: `FidelioCompletionTest`. (M.U)
- **Tamamlama imleci inceleme düzeltmeleri (Dev3, 0b1d5e7c):** kimlik bildirimi dilimi plakasını yazacağı rezervasyonları profillerden
  önce kilitler (ortak sıra rezervasyon → oda → oda tipi → profil; ekranla 1213 yok). `pms_reservation_nights` (property_id, legacy_id)
  dizini (yeniden çalıştırılabilir, MariaDB'de çevrimiçi; 1 milyon gecede 1,3 sn) ve dilimin gecelerini tek sorguda bulma. Denetim ve parti
  sonu ayar satırının kilidi altında; parti sürerken *Baştan* basılırsa parti sonu eski konumu yazmaz (tur numarası), o sırada verilen
  parti büyüklüğü kalır. Tek profilin 50'den çok kimlik bildirimi sayfa sayfa okunur (eskiden yalnız ilki). Alt view dilimi bütün profil
  eşlemesini okumaz; varsayılan parti 1000 (317 bin profil ~5,5 saat). Belge: docs/06 §6.6, §6.10. Test: `FidelioCompletionTest`,
  `FidelioProisvExtrasTest`, `FidelioLockRaceTest` (MariaDB). (M.U)
- **Gece promosyonları, sanal dahili numaralar ve geçmiş oda / OOO envanteri (proisv-tam 2. parça):** tamamlama imlecine iki aşama
  eklendi. Rezervasyonlar: `PRO_ISV_PROMOTIONS` geceye bağlanır (tutarlar olduğu gibi; gece fiyatı ve folyo değişmez; yeni promosyon
  kodu pasif ve 0 değerli açılır, var olana dokunulmaz; kural kodu / adı / türü aynen, Veri farkı'nda "Eşleme doğrulanacak"),
  `PRO_ISV_VIRTUALNUMBERS` numara ve atama olarak. Envanter: `PRO_ISV_DAILY_ROOMBED_RMTYP` ve `PRO_ISV_OOOROOMBEDS_ROOMTYPE` yalnız RS PMS'in
  ilk kendi gününden önceki, satırı olmayan günlerin `pms_inventory_daily`'sine (iş günü ve sonrası, müsaitlik, kapatılmış günün
  istatistiği değişmez); istatistik `pms:statistics-backfill` ile bundan hesaplanır. Yatak sayıları ham kayıtta, hesaplanandan farklıysa
  Veri farkı'nda. Her satır ham kayıtta; tekrarında çift kayıt yok. Veri farkına iki yeni tür. EN + TR. Belge: docs/06 §6.10,
  docs/fidelio/kolon-kolon.md, README. Test: `FidelioProisvExtrasTest`, `FidelioCompletionTest`. (M.U)
- **proisv-tam düzeltmeleri (main bdf18bdb birleştirildi):** profile bağlı view'ların ham kaydını silen anonimleştirme kodu çıkarıldı.
  Bağ view'ında bağlı profilin adı ve durumu (`LP_NAME1`, `LP_FORMATTEDNAME`, `LP_ACTIVE_STATUS`) da ham kayıtta durur. Profil kartına
  medeni hal eklendi (bekâr, evli, dul, boşanmış; doğrulamalı, EN + TR). Fidelio kimlik bildiriminde yalnız E / B eşlenir; başka kod
  tahmin edilmez, Veri farkı'nda "tanınmayan kod" olarak görülünce eşlenir. Belge: docs/06 §6.10, docs/07, kolon-kolon.md.
  Test: `FidelioCompletionTest`, `ProfileScreenTest`. (M.U)
- **Profile bağlı PROISV view'ları ve tamamlama imleci (proisv-tam 1. parça):** kimlik bildirimi (`PRO_GIYKIMBIL`), profil bağları ve
  kartların her satırı bütün kolonlarıyla profil başına ham kayıtta durur, okunmayan dolu kolon Veri farkında görünür (anonimleştirmede
  silinir). Kimlik bildirimi RS PMS'te yalnız boş olanı doldurur: baba / ana adı, doğum yeri ve tarihi, cinsiyet, medeni hal, meslek,
  TC belgesinin seri no ve nüfus kaydı, adresi yoksa ikamet adresi, yoksa telefon / cep, gecenin rezervasyonunda boşsa araç plakası.
  Yeni *Tamamlama* imleci (Ayarlar → Fidelio aktarımı; `pms:fidelio-complete`) aktarılmış profillere profilleri yeniden okumadan
  yalnız bu view'ları ekler: parti, duraklat / sürdür / baştan, aktarım kilidi altında, tekrarında çift kayıt yok. EN + TR.
  Belge: docs/06 §6.10, docs/fidelio/kolon-kolon.md. Test: `FidelioCompletionTest`. (M.U)
- **Blok üyesinin uzatılması uyarır, kaydeder (HATA-149, SORU-42):** üyenin yeni gecelerinde blok kotası yetmezse ya da konaklama blok
  tarihini aşarsa sarı uyarı çıkar, kayıt yapılır; blok dışı geceler kotaya yazılmaz. Tarih dışı üyesi olan blok artık düzenlenir ve kesine
  çevrilir; yalnız bloğun tarihini daraltmak reddedilir. Otelin overbooking kuralı değişmedi. Aşılmış kota artırılabilir. Bağlama ve
  çıkarma iletisi gerçekte olanı söyler (paylaşımlı odada "kota değişmedi"). (M.U)
- **HATA-153 belgesi (Dev2 incelemesi):** iş günü ve sonrasında çıkış yapmış misafirin gecesi satış sayılmaz (koordinatörün "bugün ve
  sonrası aynen" kuralı). Paralel dönemde RS iş günü Fidelio'nun gerisindeyken yapılan çıkışta RS iş gününden sonraki kalınmış gece de
  sayılmaz; bu bilinçlidir, belgeye yazıldı. Belge: docs/03. (M.U)
- **HATA-153 — Müsaitlik yeniden hesabı geçmiş günde çıkış yapmış misafirin gecesini satıştan düşürmez:** iş gününden önceki günlerde
  `checked_out` rezervasyonun çıkış tarihinden önceki, iptal olmayan gecesi kesin satış sayılır (ör. 22.12 YMF 3 → 1 olmaz; geceler
  faturalanmış). Bugün ve sonrası değişmez: erken çıkışın kalan gecesi boşalır, aynı gün çıkan oda satılabilir. No-show istatistikteki gibi
  satış değildir; blok kotası, paylaşımlı oda (tek oda) ve overbooking denetimi aynı. Belge: docs/03. Test: `AvailabilityAndSequenceTest`. (M.U)
- **Profilde boşaltılan adres silinir (SORU-39):** adresin alanları boşaltılıp kaydedilince boşalır, hepsi boşsa adres silinir; önceden ülke
  seçili kalınca eski sokak ve şehir sessizce duruyordu. Eski hâli değişiklik kaydında kalır, Fidelio aktarımı geri getirmez. (M.U)
- **"Fidelio kaydı" ekranı bütün view'ları gösterir (SORU-38):** profilde kimlik bildirimi, bağlı profiller ve üyelik kartları, rezervasyonda ek
  misafirler ayrı bölümdür (ham kaydı varsa). İngilizce ekranda RS PMS karşılığı açıklamaları İngilizcedir. (M.U)
- **Değişiklik kaydında tam metin (HATA-148):** silinen satırın eski hâli ve uzun değerler 60 karakterde kesiliyordu; tıklanınca bütün alanlar
  tam metniyle açılır. Tablo ve bilinen alan adları Türkçe / İngilizcedir, JSON ve sınıf adı görünmez. Silinen kimlik belgesinin numarası
  izde kalır (SORU-40). (M.U)
- **Değişiklik kaydında ham ad kalmadı (HATA-148):** kayda giren bütün tablo, alan, kayıt türü ve işlemlerin adı Türkçe / İngilizcedir;
  0/1 yerine Evet / Hayır, kullanıcı no yerine kullanıcı adı görünür. Yeni bir alan adsız kalırsa kodu tarayan `AuditFieldNamesTest` alanı
  yazarak kırılır. (M.U)
- **Bloğa bağla / bloktan çıkar:** var olan bireysel rezervasyon, kartındaki *Blok* satırından tarihi ve oda tipi uyan bir bloğa bağlanır; oda
  blok kotasından düşer. Kota yetmezse uyarılır ama kaydedilir. Fiyat kendiliğinden değişmez; *Blok fiyatını uygula* işaretlenirse bloğun
  fiyatı gelir. Çıkarılınca oda kotaya döner, ana hesaba yönlendirmesi kalkar. İki işlem de değişiklik kaydındadır. İşaretlenmeden bağlanan
  rezervasyon sonraki değişikliklerde de blok fiyatına geçmez (`pms_reservations.uses_block_rate`; var olan üyeler etkilenmez). Canlıya geçişte bloklar opsiyon açılıp üyeler bağlanır (docs/28 4b). (M.U)
- **Uyarılar ayrı sarı kutuda:** kişi kapasitesi (SORU-36), blok kotası / kapasitesi ve günübirlik oda uyarısı artık yeşil "kaydedildi"
  kutusunun içinde değil, altında sarı uyarı kutusunda görünür. (M.U)
- **Sağlık denetimi:** döviz kurunun "son çekim" saati ekranda ve `pms:health`'te aynı, otelin saatiyle; Fidelio sürücüsü satırında ham
  anahtar yerine çevrilmiş metin. (M.U)
- **Eksikler listesi düzeltildi:** bütçe, elle istatistik ve kayıtlı raporların ekranları vardır. (M.U)
- **Silinen verinin izi süresiz kalır:** eski kayıt temizliği (Kayıt günlüğünü sil, gün sonra) silinen satırın verisini taşıyan değişiklik
  kayıtlarını (silme, profil birleştirme, ezilen takvim günleri) silmez. Öteki kayıtlar eskisi gibi temizlenir. (M.U)
- **Silinen satır değişiklik kaydında kalır:** ekrandan silinen (ya da kaydederken listeden çıkarılan) satır, silinmeden önce alt satırlarıyla
  birlikte bütün kolonlarıyla değişiklik kaydının eski değerlerine yazılır (işlem *Satır silindi* / *Silindi*), aynı işlemde: iz yazılamazsa
  silme de olmaz. Rezervasyon (not, özel istek, ikram teslimi, sabit ücret, ek paket, kalem, oda özelliği, turndown, indirim bağı, garanti kartı),
  profil (adres, iletişim, belge, tercih, üyelik, ilişki, pazarlama kodu), blok (kota geceleri, yönlendirme), kayıp eşya, geri çevrilen talep,
  vardiya defteri, kayıtlı rapor, tanımlar (oda, oda tipi, paket, kalem, outlet, sezon, kategori, grup, politika, komisyon, indirim, muafiyet, kontrol
  listesi, rol, Logo eşlemesi, geçiş adımı), fiyat kodu ve vergi bağları; fiyat kısıtlaması, overbooking ve gün tipi takviminde ezilen eski satırlar.
  Profil birleştirmede silinen yineleyen satırlar ve toplanan istatistikler birleştirme kaydındadır. Parola, kart ve anahtar alanları yazılmaz.
  Ekranlar değişmedi. Ayrıntı: docs/03 `pms_audit_logs`. (M.U)
- **Anonimleştirme kodu kaldırıldı, Fidelio birleştirmesi geri alınınca geçmiş konaklama döner**: `ProfileAnonymizer` yalnız okuma
  (önceki sürümde anonimleştirilmiş profile aktarım / tarama yazmaz) kısmına indi; silen / boşaltan metotlar ve testleri kalktı. Fidelio'da
  birleştirme geri alınır ya da hedefi değişirse, birleşikken eski kalan profile yazılmış geçmiş konaklama satırları profile döner ve
  doğru kartta görünür (Yazılımcı 3 incelemesi). (M.U)
- **Geçmiş konaklamada istekler ve notlar; geçmiş kayıt silinmez**: profil kartının konaklama geçmişinde RS PMS konaklamasının altında
  o konaklamanın trace / misafir istekleri, özel istekleri ve notları görünür (misafir yeniden geldiğinde "geçen sefer sert yastık
  istedi" görülür). Fidelio geçmiş konaklama satırı hiçbir yoldan silinmez: Fidelio'da misafiri değişen rezervasyonun eski satırı
  gizlenir, birleşen asıl + ek misafirin iki satırı da kalır (kartta bir kez), RS PMS'e alınan kaydın satırı listede gösterilmez.
  Fidelio'nun trace / tercih aktarımı görünümleri bilinince ayrıca gelecek. (M.U)
- **Fidelio geçmiş konaklamaları (Yazılımcı 3 incelemesi)**: durum aktarımla aynı kuraldan gelir (metinde NO SHOW / CANCEL ya da
  RESERVATIONSTATUS 3 artık çıkmış görünmez); çok odalı konaklamada oda sayısı ve bütün odaların tutarı gösterilir; Fidelio'da misafiri
  değişen rezervasyon eski misafirin kartında kalmaz; Fidelio'da birleşmiş profilin ve RS PMS'te açılmış acentaya birleşen Fidelio
  acentasının geçmişi kaybolmaz; asıl misafir ile ek misafiri birleşince konaklama bir kez görünür; ham kaydı silinmiş satırda "Fidelio
  kaydı" bağlantısı yok. (M.U)
- **Fidelio geçmiş konaklamaları profil kartında**: RS PMS'e alınmayan çıkmış, no-show ve iptal Fidelio rezervasyonları artık profil
  kartının "Konaklama geçmişi" listesinde RS PMS konaklamalarıyla birlikte, "Fidelio" etiketiyle, en yeni önce ve sayfalı görünür
  (oda, gece, fiyat kodu, tutar + para birimi, durum); satır "Fidelio kaydı" ekranını açar. Salt okunurdur, RS PMS rezervasyonu olmaz:
  doluluk, müsaitlik, istatistik, kasa ve gece kapanışı görmez, istatistik toplamları çift saymaz. Ek misafirin ve şirket / acenta
  kartında da görünür; aynı rezervasyon RS PMS'te varsa RS PMS kaydı kazanır. Birleştirmede taşınır, geçmiş kayıt hiçbir yoldan silinmez. Daha önce
  aktarılmış kayıtlar için `php artisan pms:legacy-stays` Fidelio'ya bağlanmadan ham kayıtlardan kurar. (M.U)
- **Rezervasyon ve açık bakiye aktarımı açıldı** ("Hazırlanıyor" kilidi kalktı). Sıra korunur: profil bitmeden rezervasyon, rezervasyon bitmeden
  folyo arşivi başlatılamaz; açık bakiye yalnız geçiş gecesi açılır (panel, sıradaki istek, CLI, zamanlayıcı). Güncelleme hiçbirini başlatmaz; göç etkin kalmış imleci durdurur, konumu
  korur (hatayla duran *Tekrar dene* kalır). Profilin bir kez bitmesi yeter: yeniden baştan alınması rezervasyonları durdurmaz. (M.U)
- **Kur çekilemezse:** banka (varsayılan KKTC Merkez Bankası) cevap vermezse başka kaynağa kendiliğinden geçilmez, son kur geçerli kalır; Ayarlar →
  Döviz kurları artık `pms:health` ile aynı kuralla uyarır (son başarılı çekim saatiyle). Elle giriş açıktır. Test: `ExchangeRateTest`.
- **Logo ve giriş fotoğrafı:** giriş ve şifre değiştirme ekranı otel fotoğrafıyla tam ekran, ortada logo ve kutu; üst çubukta küçük logo, ana sayfanın
  arkasında çok soluk logo, yazdırılan bütün belgelerin başında logo + tesis adı (toplu kayıt kartında her kartta), sekme simgesi. Onay mektubunun
  antetinde otelin logosu zaten var. Zamanlanmış raporun HTML eki artık kendi başına açılır: logo gömülü, iç adres ve araç çubuğu yok.
  *Setup → Logo ve giriş ekranı*'ndan ikisi de değiştirilir ya da varsayılana döner (JPG / PNG / WebP; yeniden kodlanır; SVG yok). Dosyalar yedeğe
  girer, `scripts/sifirla.sh`'tan sonra kalır. Belge: docs/07, docs/27. Test: `LoginScreenTest`, `UploadSecurityScenarioTest`, e2e 01.
- **SORU-36: oda tipi kapasitesi aşılınca rezervasyon ekranı uyarır, kaydeder.** Uyarı oda tipini, izin verileni ve girileni söyler
  (yetişkin, çocuk, toplam). Yeni kayıt, kart, hızlı rezervasyon ve oda planında oda tipi değişikliğinde çıkar; kişi sayısı ya da oda tipi
  değişmeyen kayıtta tekrar çıkmaz. Engel, gerekçe ya da ek onay yok. Tek kural `RoomType::exceeded`: Web API (reddeder), fiyat sorgusu ve
  hızlı rezervasyon da bunu kullanır. Yeni: en çok çocuk sınırı (0 ise ayrı sınır yok, toplam geçerli) Web API'de de denetlenir.
  Fidelio aktarımı ve canlı eşitleme uyarmaz. EN + TR. Belge: docs/07, docs/11. Test: `CapacityWarningTest`. (M.U)
- **Rezervasyon ekranı küçük hataları (ekran turu, birleşik 9b8c04c):**
  - Form sunucu hatasıyla geri dönünce Geliş / Çıkış 2026-12-21 biçiminde geliyordu; artık yazılan biçimde (21.12.2026). Tek ara katman (`KeepTypedDateInput`):
    tarihi ISO'ya çeviren bütün formlarda (blok, paket, kayıp eşya, kat hizmetleri …) aynı düzeltme.
  - Oda listesi seçilen tarihlerde başka rezervasyona atanmış odayı "Boş / Temiz" diye öneriyordu; artık "atanmış (onay no)" yazar ve seçilemez,
    geliş / çıkış değişince ekranda yenilenir (kayıttaki çakışma kuralı: iptal olmayan gece, aynı paylaşım grubu hariç, çıkış günü boş).
  - Kart → Profiller ipucundaki "kimlik no profilde şifreli tutulur" cümlesi çıkarıldı (EN + TR); veri düz tutuluyor.
  Belge: docs/07. Test: `ReservationScreenFixesTest`. (M.U)
- **Misafir verisi silinmez (otel kararı):** anonimleştirme kaldırıldı: profil kartındaki düğme, adres, `pms:anonymize-profiles` komutu, aylık
  görev, saklama süresi ayarı ve `profiles.anonymize` yetkisi yok. Eski kayıt günlüğünün temizliği (Genel ayarlar) aynen kalır. Silen kod da kalktı (`ProfileAnonymizer`
  yalnız önceden işaretlenmiş profili tanır; ham kayıt silme yolu yok).
  görev, saklama süresi ayarı ve `profiles.anonymize` yetkisi yok. Eski kayıt günlüğünün temizliği (Genel ayarlar) aynen kalır.
  Yükseltmede kullanılmayan `profiles.anonymize` yetki satırı ve rol bağları kalkar (`2026_12_30_110000`).
  Belge: docs/15, docs/27. Test: `PrivacyTest`. (M.U)
- **Misafir kendiliğinden pasife alınmaz (otel kararı):** "gelmeyen misafiri pasif yap" (90 gün) ayarı ve gece işi kaldırıldı. Aktarılan
  profil Fidelio'daki açılış tarihini taşıdığından aktarımın ertesi gecesi eski misafirlerin hepsi pasife düşüp aramada gizlenirdi.
  Test: `RoutingAndCheckoutTest`. (M.U)
- **Çocuk yaş kategorisinde "Free of charge" uygulanır:** işaret hiçbir yerde okunmuyordu. Açık kategorideki çocuk kişi sayısına girer,
  fiyat satırında tutarı olsa da ücretlenmez (yeni kayıt, kart, hızlı rezervasyon, fiyat sorgusu, Web API; no-show esası gece tutarıdır).
  Fiyat satırında o kategoriye tutar varsa "ücretsiz kategori, uygulanmaz" ipucu. Aktarılan (Fidelio) gece tutarları değişmez.
  Belge: docs/03. Test: `ChildAgeCategoryTest`. (M.U)
- **HATA-145: ceza vergisi ikinci kez eklenmez:** ceza kodu (105) "vergi hariç" yapılınca politika cezası vergiyi gecenin vergi dahil
  tutarına bir daha ekliyordu (2.500 → 2.625). Ceza artık gecenin vergi dahil tutarıdır, kodun ayarı ne olursa olsun aynen yazılır,
  net + KDV olarak ayrışır. İptal penceresi, elle ceza, gece kapanışının no-show cezası ve Web API iptali aynı yoldan; sabit tutarlı
  kuralda ekranda görünen = folyoya yazılan. Belge: docs/03. Test: `CancellationPolicyTest`, `WebApiTest`. (M.U)
- **Aktarımda kategorisi yazılmamış çocuk Other CA:** Fidelio'da toplam (`CHILDREN`) CA1–CA3 ve Other CA'dan büyükse fark Other CA'ya yazılır,
  toplam her gecede kategorilerin toplamıdır. Tutar Fidelio'nunkidir; yeniden aktarım, uzatma ve karttan kayıt yeniden fiyatlamaz.
  Belge: docs/03. Test: `ParallelPeriodFixesTest`, `ManualNoShowTest`.
- **Varsayılan kur kaynağı KKTC Merkez Bankası:** ekrandan kaynak seçilmemişse kurlar artık oradan çekilir; seçilmiş kaynak korunur. `pms:health` ve
  `pms:golive-check`'e "Döviz kurları" satırı eklendi (bugünün kuru alınmadıysa HATA). Belge: docs/06 §6.9, docs/15 §15.12. Test: `ExchangeRateTest`,
  `HealthCheckTest`.
- **Fidelio günlük toplamları gece kendiliğinden okunur:** son 31 gün ve 365 gün ileri; yalnız veri aktarımı / paralel dönemde, Geçiş Merkezi'nden
  kapatılabilir. Tur aktarım kilidini en çok 180 saniye tutar. Tanım tablosu okunamazsa günlük toplamlar yine gelir, hata ayrı görünür.
  Belge: docs/06 §6.9, docs/18 §3. Test: `FidelioDailyTest`.
- **Fidelio günlük doluluk karşılaştırması:** Mutabakat → Günlük doluluk; gün gün Fidelio / RS PMS (kesin, opsiyon, geliş, gidiş, kişi, arıza, blok,
  oda geliri), fark süzgeci, CSV, rezervasyon listesine bağlantı. Kaynak V8LIVE özet view'ları; satırlar ham haliyle `pms_fidelio_daily_totals`'ta
  durur, istatistiklere karışmaz. Kapsamı belirsiz kolon "doğrulanmadı" görünür. Okuma düğmeyle ya da `pms:fidelio-daily` ile. Aynı turda Fidelio'nun
  geçmiş kurları yazılır (elle / banka kuru ezilmez, bugünün kuru değişmez), oda tipi ve sınıfı tanımları eşlenir, farklar raporlanır.
  Rezervasyon listesine `stay` (o gece konaklayanlar) süzgeci eklendi. Belge: docs/06 §6.9, docs/18 §5, docs/fidelio. Test: `FidelioDailyTest`.
- **EUP / USP kuru otomatik:** 1. yayında elle ve yuvarlamasız açılan kural, personel değiştirmediyse otomatik olur (bankanın EUR / USD döviz satışı,
  2 ondalık, oran 0; yeniden çalışabilir göç). Belge: docs/06 §6.9. Test: `FidelioDailyTest`. (M.U)
- **Otel kurunda yuvarlama (EUP / USP):** kur kuralına ondalık eklendi: banka kuru → oran → yuvarlama; boşsa eskisi gibi. EUP / USP günlük çekimde
  EUR / USD satış kurundan 2 ondalıkla üretilir. Yeni kuralın dayanağı artık döviz satış. Belge: docs/06 §6.9. Test: `ExchangeRateTest`.
- **Kısmi düzeltmeler kayıtla birlikte aktarılır:** düzeltilmiş kayıt başka pencereye / hesaba aktarılınca düzeltme satırı eski pencerede kalıyordu.
  Artık hepsi birlikte gider, hedefte net tutar kalır (vergi, döviz, neden aynen). Düzeltmelerden biri faturalıysa aktarım iletiyle reddedilir.
  Belge: docs/20 §12. Test: `PostingAdjustTest`, `FinanceFixesTest`.
- **Rol ve kullanıcı ekranı yetkiye uyar:** `admin` / `SUP` rolü sınırsız olmayan kullanıcıya salt okunur açılır; kullanıcı formunda veremeyeceği rol
  kapalı görünür. Eskiden hata ancak kaydederken çıkıyordu. Belge: docs/27. Test: `RoleEscalationTest`.
- **Elle no-show (Fidelio No Show):** navigatörde ve kartta "No-show" (`Alt+H`); kesin / opsiyon ve gelişi iş günü ya da öncesi olan rezervasyonda.
  Ücreti her seferinde personel belirler: ilk gecenin ya da toplam konaklamanın yüzdesi, düz tutar ya da ücretsiz. Tutar otel para biriminde ve vergi
  dahil anında görünür, folyoya aynen yazılır; yöntem, yüzde ve esas kaydın notunda ve denetim kaydındadır. Politika varsa öneri olarak gelir, sapınca
  neden ister. Gece kapanışı elle işaretlenen rezervasyona ceza yazmaz, eşitleme ezmez. Yeni sütun `pms_reservations.no_show_fee_method`.
  Belge: docs/22. Test: `ManualNoShowTest`, `ConcurrencyTest`, `ParallelPeriodFixesTest`.
- **Belge: denemeler Fidelio aktarımından önce.** Simphony doğrudan bağlantı denemesi ve RS PMS'te folyo kaydı / ödeme / kasa vardiyası
  açan her eğitim aktarım başlamadan yapılır; bitince `scripts/sifirla.sh`, sonra aktarım. Aktarım başladıktan sonra canlı veritabanında
  böyle deneme yapılmaz (RS PMS'te doğmuş kayıt `pms:set-business-date`'i kalıcı engeller). Paralel dönemde personel yalnız rezervasyon
  işlemlerini dener. docs/28 §28.3, docs/04 §4.1, docs/15 §15.14, docs/18 §1.
- **Paralel dönemde iş günü ve arayüz ücretleri (docs/28 §28.3):** eski PMS asıl sistemken RS PMS'in kapanışı ve ücret yazması kapatıldı.
  Varsayılan (Suite8): geçişten önce asıl folyo ve gece kapanışı eski PMS'tedir.
  - RS PMS'te gece kapanışı veri aktarımı / paralel kipte **varsayılan kapalı**; anahtar açıkça açılırsa çalışır, geçiş tamamlanınca anahtar
    yok sayılır. Night Audit ekranı düğmeyi kapatır ve nedenini yazar; servis aynı iletiyle reddeder (`NightAuditService::blockedReason`,
    EN + TR). Zamanlanmış kapanış ya da kapanış komutu yok; eklenirse aynı denetimden geçer.
  - `pms:health`: paralel dönemde (kapanış kapalıyken) gece kapanışı satırı bilgi olur: "paralel dönem: RS …, Fidelio açık günü …".
    Takılı / yarıda kalmış / hatalı kapanış ve canlı kipte sabah hâlâ açık iş günü yine HATA.
  - IFC8 log *Folyoya yaz*, santral ve TV ücretleri paralel dönemde RS PMS folyosuna yazılmaz (açık olsa da; çift olurdu). Çek kabul kalır,
    nedeni `not_posted:parallel`; santral / TV kaydı `parallel_period`, arayüze NG. Ayar ekranı ve Geçiş Merkezi nedenini gösterir. Geçiş
    tamamlanınca yeni ücretler kendiliğinden yazılır; paralelde okunanlar (bekleyen kalanlar dahil) sonradan toplu yazılmaz. Mutabakat bu
    çekleri RS folyosuyla karşılaştırmaz. Simphony doğrudan bağlantısı değişmedi.
  - Geçiş gecesi kontrol listesine "İş günü eşit" adımı (açık bakiyelerden sonra); yanında RS ve eski PMS'in açık günü yazar. Önceden
    kopyalanmış listelere de eklenir.

  Test: `ParallelBusinessDayTest`, `Ifc8LogImportTest`, `InterfaceScenarioTest`.
- **Canlıya geçişte iş günü hizalama: `pms:set-business-date YYYY-AA-GG`:** aktarım günler sürer, RS PMS iş günü kurulum gününde kalır.
  Geçiş gecesi Fidelio'nun açık iş gününe (son kapanış + 1) bir kez eşitlenir; boş gece kapanışı çalıştırılmaz, yeniden sıfırlama
  yapılmaz. Varsayılan (Suite8).
  - Yalnız RS PMS hiç gece kapanışı yapmamışken ve RS PMS'te doğmuş kayıt yokken çalışır; zorlama seçeneği yok. Aktarımla gelen kayıt
    engel değildir: folyo kaydı `source = import` ve `legacy_id` dolu, fatura / cari fatura `legacy_id` dolu. Belirsiz olan (ör.
    `legacy_id`'siz import, Simphony kaydı, cari tahsilat, kasa vardiyası) reddedilir.
  - Tarih otelin bugününden ileri olamaz; geri alınırken sonraki güne yazılmış aktarım kaydı varsa ret. Bakım modu ister, gece kapanışı
    kilidini ve otel satırını kilitler, engelleri kilit altında yeniden sayar.
  - Eski → yeni tarihi ve etkilenen rezervasyonları gösterir: yeni günde gelen, içeride, çıkışı geçmiş içeride, gelişi geçmiş kesin /
    opsiyon (rezervasyon dalının no-show adımıyla ilk kapanışta no-show olur, cezasız). Onay ister; `--dry-run`; denetim kaydı
    (`business_date_set`).
  - Müsaitlik, biten arızalar ve blok bırakma yeni güne göre yenilenir. İstatistik, sıra numarası ve kur yenilenmez; gerekçesi docs/28 §28.3
    tablosunda.
  - docs/28 §28.2 adım 4a ve §28.3 "İş günü hizalama", "Paralel dönemde iş günü"; docs/15 §15.14 bağlandı.

  Test: `SetBusinessDateTest`.
- **Sıfırdan kurulum provası ve `scripts/sifirla.sh`:** canlı git ile sıfırdan kurulacak (henüz veri yok, Fidelio aktarımı sonra).
  docs/15 baştan sona denendi: ayrı klasör, root olmayan hesap, yalnız kendi veritabanında yetkili MariaDB kullanıcısı,
  `APP_ENV=production`.
  - Yeni bölüm docs/15 §15.14 "Sıfırdan kurulum":
    - root ile pms kullanıcısının adımları ayrı, sırayla ve kopyalanabilir; CWP'ye uygun.
    - Saat dilimi tabloları root adımına eklendi.
    - Kurulumdan sonraki denetimler ve ilk iş gününün nasıl belirlendiği yazıldı: tanımlar yazılırken otelin o günkü tarihi; yalnız gece
      kapanışı ilerletir.
    - Prova sonuçları eklendi.
  - Saat dilimi çevirmesi (`pms:timezone-shift`) yeni kurulumda gerekmez (docs/28 §28.1a notu). Göçün kesim kaydı uyarı üretmez.
  - Yeni `scripts/sifirla.sh` (a): klasör, `.env` (`APP_KEY`) ve `storage/app/private` dururken yalnız veritabanını baştan kurar.
    - Önce `pms:real-records` ile gerçek kayıtlara bakar: rezervasyon, folyo kaydı, fatura, cari fatura, profil, gece kapanışı. Kayıt varsa
      sayıları gösterip durur; devam için `KAYITLARI SIL` yazılmalı.
    - Bakım modu, servisler ve cron kilitleri durur; sonra yedek alınır (alınamazsa durur, veritabanına dokunmaz).
    - Sonra `db:wipe --drop-views`, migrate, tanımlar, ilk yönetici ve önbellek. Demo veri yazmaz. Hata olursa bakımda kalır ve geri
      yükleme komutunu gösterir.
  - Düzeltilenler:
    - Kuyruğun kalp atışı sabit `database` bağlantısına konuyordu. Redis'li kurulumda `pms:health` kuyruğu hep "durmuş" sayıyordu; artık
      `QUEUE_CONNECTION`'a konur.
    - §15.9'daki `ls -A … && rm -rf ~/public_html` dolu klasörü de siliyordu; yerine `rmdir`.
    - `.env` için `chmod 600` eklendi.

  Test: `ResetScriptTest`, `RealRecordsTest`, `QueueHeartbeatTest`.
- **İptal penceresindeki ceza folyoya yazılan tutardır:** vergi hariç ceza kodunda pencere net tutarı gösteriyor, folyoya vergi eklenerek yazılıyordu.
  Pencere artık vergi dahil toplamı "(vergi dahil)" etiketiyle gösterir; elle yazılan tutar da vergi dahildir ve folyoya aynen geçer. Web API ve
  gece kapanışı aynı tutarı kullanır. Belge: docs/03. Test: `CancellationPolicyTest`.
- **No-show cezası yalnız no-show rezervasyona:** kapanışın listesinden sonra yeniden etkinleştirilen rezervasyona ceza yazılmaz (durum kilit
  altında okunur). Test: `NoShowPenaltyTest`.
- **Yarıda kalan göç yeniden çalıştırılabilir:** cari fatura bağı, planlanan çıkış, günlük ikram teslimi ve web numarası göçleri yapılmış adımı atlar
  (MariaDB DDL'i geri almaz); bağlanmış fatura, taşınmış teslim ve verilmiş web numarası ikinci çalıştırmada değişmez. Test: `RerunnableMigrationsTest`.
- **Çocuk yaş kategorileri (Fidelio gibi CA1 / CA2 / CA3 / Other CA):** kartta ve yeni rezervasyonda tek çocuk sayısı yerine dört sayı girilir; toplam
  bunların toplamıdır, fiyat her kategorinin kendi tutarıyla hesaplanır (yalnız dağılım değişince de). Other CA kişi sayısına girer, oda ücreti 0'dır.
  Misafir / refakatçi doğum tarihinden geliş günündeki yaşa göre, doğum tarihi yoksa refakatçiye elle yazılan yaşa göre kategori önerilir ("Uygula"; 18 ve üstü yetişkin), kendiliğinden yazılmaz. Quick Reservation, Rate Query ve
  kopyalama dağılımı taşır; yalnız çocuk sayısı gönderen istek eskisi gibi CA1 sayılır. **Hata:** aktarımla gelen Other CA, kart kaydında, tarih / fiyat
  değişikliğinde, geri almada ve paylaşımcının oda tipi değişince siliniyordu. Belge: docs/03, 08, 11. Test: `ChildAgeCategoryTest`.
- **Blok kapasite aşımı amir onayı ister:** kesin blokta (yeni, kesine çevirme, düzenleme, gece gece kota) istenen oda satılabilir odayı (oda − arızalı −
  satılan − diğer kesin bloklar + overbooking sınırı) aşarsa `reservations.overbooking` yetkisi olan gerekçe yazarak geçer (denetim kaydı
  `overbooking_approved`), olmayan tarih / tip / istenen / uygun bilgisiyle reddedilir. Opsiyon blokta yalnız uyarı. Denetim oda tipi kilidi altındadır.
  Kesin bloktan alım kendi kotası için ikinci kez kapasiteye takılmaz. Belge: docs/03. Test: `BlockCapacityTest`, `ConcurrencyTest`.
- **Kilitlenme (MariaDB 1213) giderildi:** gece fiyatı ve pansiyon değişikliği, blok kotası / bırakma ve folyo kaydı (Simphony dahil) artık çıkış, iptal ve
  tarih değişikliğiyle aynı sırada kilitler (rezervasyon → oda → oda tipi → kota → folyo). Folyo kaydı yine de kilitlenirse işlem baştan
  denenir; satır anahtarı tekil olduğundan çift yazılmaz. Simphony çeki rezervasyonu / hesabı çek satırından önce kilitler. Belge: docs/03. Test: `ConcurrencyTest`.
- **No-show adımı sürerken değişen rezervasyon kapanışı durdurmaz:** bu arada iptal edilen, giriş yapan ya da kesinleşen rezervasyon atlanır, sayılmaz
  (bekleme listesi iptalinde de). Kat durumu no-show gerçekleşince değişir. Kapanıştaki her hata 500 sayfası yerine ileti verir. Belge: docs/03.
  Test: `NightAuditNoShowTest`, `ConcurrencyTest`.
- **Uçtan uca testte "database is locked" giderildi:** DEFERRED SQLite işlemi okuduktan sonra yazmaya geçerken bekleme süresine bakılmadan
  reddediliyordu; e2e sunucusu IMMEDIATE işlem ve 10 sn bekleme kullanır (`DB_TRANSACTION_MODE`, `DB_BUSY_TIMEOUT`; varsayılanlar değişmedi).
  Laravel bu ayarı PHP 8.4'ten önce yok saydığından PHP 8.3'te işlem boş bir yazmayla başlatılır.
- **Blok kotasında paylaşımlı oda tek oda sayılır:** odayı paylaşan üyeler kotadan kişi başına oda düşüyordu; göç eski sayıları yeniler. Kota doluyken
  paylaşımdan ayrılma reddedilir. Belge: docs/03. Test: `BlockScenarioTest`.
- **Sistem rolünün izinlerini yalnız sınırsız kullanıcı (admin / SUP) değiştirir;** IT1 kendinde olan izni de `admin` / `SUP` rolünden kaldıramaz.
  Belge: docs/27. Test: `RoleEscalationTest`.
- **Harcama hakkı ve web iptali tutarları:** folyoda elle çevrilmiş hak kullanımı, gece çözülünce misafire ikinci kez yazılmaz. Web API iptali, vergi
  hariç ceza kodunda da folyoya yazılan (vergili) tutarı bildirir. Test: `FinanceFixesTest`, `WebApiTest`.
- **Birleştirme (finans + rezervasyon): kapanış denetimi ile oda kilidi aynı sırada.** "Dolu odaların durumu" ayarı açıkken gece kapanışının iş gününü
  ilerletmesi, aynı anda yapılan rezervasyon değişikliğiyle birbirini kilitleyebiliyordu (MariaDB 1213); kapanış da önce odaları kilitler. Blok
  üyesinde ve tip değişikliğinde bütün oda tipleri baştan kilitlenir. Kapanış yarıdayken eşitlemenin girişi uygulanmaz, "başarısız" olarak
  raporlanır ve sonraki turda uygulanır. Test: `ConcurrencyTest`, `ParallelPeriodFixesTest`.
- **Rezervasyon, profil, oda ve rol denetimi: 26 bulgu (Geliştirici 4).** Belge: docs/03 (Rezervasyon ve oda kuralları), 11, 22, 25, 27.
  - **Çıkışı / girişi geri alma:** çıkış anındaki planlanan tarih geri gelir (`planned_departure_date`), gecesiz uzama yok; oda başkasına verilmiş ya da
    arızalıysa reddedilir; erken çıkışta toplam kalınan gecelerdir; girişi geri alınan opsiyon opsiyon kalır. Test: `UndoCheckOutRestoreTest`.
  - **Oda kilidi:** atama, tarih değişikliği, paylaşım, çıkış ve arıza kaydı aynı sırayla kilitler (rezervasyon → oda → oda tipi).
    Test: `ConcurrencyTest` (MariaDB, ayrı bağlantılar).
  - **Tarih kuralları:** geçmiş geliş ve içeridekine geçmiş çıkış reddedilir; elle fiyatlı kart kaydı ön faturayı geri alır ve overbooking'i denetler;
    arızalı odaya uzatılamaz. Eşitleme geçmiş çıkışı uygular. Test: `ReservationDateRulesTest`, `ParallelPeriodScenarioTest`.
  - **Arıza kaydı:** çıkışı bugün olan / günübirlik misafirli odaya girilemez; başlamamış kaydı kaldırmak odayı kirletmez. Test: `RoomOutageOccupancyTest`.
  - **No-show:** gelişi geçmiş rezervasyon da kapanışta listelenir ("Gelişi geçmiş") ve no-show olur; blok kotası ve depozito talebi kapanır.
    İptal ve çıkışta elle açılmış bekleyen depozito talebi de kapanır. Test: `NightAuditNoShowTest`.
  - **Paylaşım:** farklı odalarda içeridekiler paylaşamaz; ayrılmada müsaitlik denetlenir; ekranlarda tek oda sayılır. Test: `ShareRoomRulesTest`.
  - **Kart:** çocuk yaş bantları korunur, pazar segmenti gelmemiş gecelere geçer. Test: `ReservationCardKeepTest`.
  - **Roller:** `admin` / `SUP` kodu değişmez ve alınamaz; "ADMIN" olmuş kod göçle düzelir. Test: `RoleEscalationTest`.
  - **Web API:** aynı e-postada soyad da eşleşmeli; eşzamanlı tekrar istek tek rezervasyon açar (`web_reference` tekil); ceza yazılamazsa 409;
    pasif oda tipi ve en çok yetişkin kuralı bütün uçlarda aynı. Test: `WebReservationRulesTest`, `ConcurrencyTest`.
  - **Diğer:** profil birleştirme dosyaları da taşır (`ProfileMergeAttachmentTest`); her gün tekrarlanan ikram her gün teslim edilir
    (`DailyAmenityDeliveryTest`).
- **FD-8: aktarıldıktan sonra bölünen ön fatura satırı da geri alınır:** erken çıkışta misafir kalmadığı gecenin ücretini ödüyordu. Aynı düzeltme
  aktarılıp bölünen iptal / no-show cezasında. Eski kayıtlar için göç gerekmez.
- **FD-3: "ücreti yazılmamış geceler" kontrolü** rezervasyon numarası, gece ve elle yazılacak tutarı (otel para birimi, dövizi parantezde) yazar;
  kapanışın kaydında da kalır. Ücretsiz / house use geceler listelenmez.
- **Test:** profil konaklama geçmişi testi, FD-11 ile eklenen döviz ve tarih sütunlarını da okur.
- **FD-12: aynı folyodaki ikinci fatura birincinin ödemesini yeniden göstermez;** ödemeler önce kesilmiş faturalara sayılır, kalan yazılır.
- **FD-14: hesap kapatma folyoyu kilitleyip bakiyeyi yeniden okur;** o sırada yazılan masraf kapalı hesapta ödenmemiş kalmaz. Aynı düzeltme
  misafir çıkışında.
- **FD-16: departman kodunun "Kapalı" bayrakları sunucuda da uygulanır:** Ödemelerde (folyo, cari hesap, hediye çeki satışı), Cari hesapta ve
  Ön kayıtta — son ikisi ayarda vardı ama hiçbir yerde okunmuyordu. Belge: docs/20. Test: `FinanceFixesTest`.
- **FD-10: proforma gece kapanışının yazacağı tutarları gösterir:** dövizli geceler 1:1 TL sayılıyor, ek paketler ve ayrıca ücretlendirilen
  pansiyon hiç görünmüyordu. Artık gece kapanışıyla aynı hesap (`PackagePosting::nightCharges`); kuru girilmemiş dövizde tutar boş, belgede not.
- **FD-11: tahmin raporları dövizli geceleri otel para birimine çevirir:** farklı dövizler tek toplamda toplanıyordu. Occupancy Forecast,
  History & Forecast, bireysel / grup tahmini, acente özeti, iptal ve no-show raporları; aynı hata House Status ortalamaları, oda ve profil
  geçmişi, iptal / no-show cezası, depozito politikası ve kart provizyonu önerisinde de düzeltildi. Kuru olmayan döviz toplama girmez, rapor
  altında not çıkar. Belge: docs/10. Test: `FinanceFixesTest`.
- **FD-9: vergi hariç departman kodunda vergi folyoya yazılır:** "Tutar vergi dahil girilir" kapalı kodda folyoya yalnız net tutar yazılıyor,
  vergi tahsil edilmiyordu. Folyo, fatura, günlük gelir ve kredi limiti artık net + vergi üzerinden; Simphony çeki gibi zaten vergili
  tutarlar büyümez. Eski kayıtlar değişmez. Belge: docs/20 §15. Test: `FinanceFixesTest`.
- **FD-7: ön faturası çözülen gecenin harcama hakkı da kalkar:** erken çıkışta gecenin ücreti geri alınıyor, hakkı açık kalıp çıkışta ikinci
  kez alacak yazılıyordu. Paket satırı geri alınınca hak kapanır; yazılmış alacak geri alınır, kullanılmış kısım misafire yazılır. Folyoda
  elle düzeltilen paket satırında da aynı.
- **FD-8: düzeltilmiş ön fatura gecesi neti kadar geri alınır:** kısmi düzeltme (Adjust) olan gecede konaklama kısaltılamıyor, faturalıysa
  fazla alacak yazılıyordu. Fatura düzeltme satırı artık döviz ve vergiyi aslıyla orantılı taşır; aynı gece iki kez ön faturalanıp çözülünce
  eski kayıt ikinci kez geri verilmez. Belge: docs/20 §9. Test: `FinanceFixesTest`.
- **FD-4: folyoda düzeltilen şehir hesabı (City Ledger) ödemesi cari faturayı da kapatır:** ödeme düzeltilince cari hesaptaki fatura açık
  kalıyordu. Kayıt faturaya bağlanır (`pms_ar_invoices.posting_id`, göç eski kayıtları da bağlar); ikisi aynı işlemde çevrilir. Fatura
  ödenmiş, dağıtılmış, silinmiş ya da aktarılmışsa düzeltme açıklamayla reddedilir. Bu sürümden önce düzeltilmiş ödemelerin açık kalmış cari
  faturaları kendiliğinden kapanmaz; cari hesapta elle düzeltilir.
- **FD-5: cari hesap yalnız otel para biriminde:** şehir hesabı tutarı dövizli cari hesaba çevrilmeden yazılıyordu. Yeni hesapta başka para
  birimi seçilemez, eski dövizli hesaba şehir hesabı aktarımı reddedilir.
- **FD-13: bir tahsilat iki kez iptal edilemez:** aynı anda gelen iki istek tahsilatı iki kez çevirebiliyordu. Tahsilat kilitlenir, denetim
  kilit altında yapılır, veritabanında da tekil dizin vardır. Göç eski çift iptallerden ilkini bırakır; fazlasını silmez, bağını kaldırıp
  açıklamasına "Çift iptal" yazar (bakiye değişmez, hesapta görülüp düzeltilir). Belge: docs/17. Test: `FinanceFixesTest`.
- **FD-3: gece kapanışı bitmeden giriş yapılmaz (Suite8):** kapanış no-show adımından sonra yarıda kalmışken giriş yapan misafirin o gecesi hiç
  ücretlendirilmiyordu. O günün kapanışı çalışırken ya da no-show adımından sonra yarıdayken giriş, girişi / çıkışı geri alma, yazılmamış gecesi
  olan misafirin çıkışı ve o geceyi değiştiren işlemler (tarih, fiyat, pansiyon, paket, sabit ücret, kalem) "önce kapanışı tamamlayın"
  iletisiyle reddedilir. **İçerideki misafirin uzatması da reddedilir:** kapanış yarıda kaldıysa uzatmadan önce kapanış tamamlanır. Yeni ön kontrol "Ücreti yazılmamış gecesi olan içerideki misafirler" eskiden kaybolan geceleri de gösterir (kapanışı
  durdurmaz). Belge: docs/03. Test: `FinanceFixesTest`.
- **FD-2: fatura talimatı gece kapanışında da yalnız kendi kodlarını taşır:** finansal hesaba giden her talimat ("Yalnız telefon" bile) gece
  kapanışında bütün oda ve pansiyonu hesaba yazıyordu. Gece kapanışı, ön fatura ve günübirlik çıkış artık gündüzle aynı kuralı kullanır
  (`PostingService::routedFolio`), her satır kendi departman koduyla ve gecenin tarihine göre yönlenir; hedef pencere ve hedef rezervasyon da
  geçerlidir. Kapsamı boş grup ana hesabı kuralı eskisi gibi oda ve pansiyonun tamamını alır. Belge: docs/20. Test: `FinanceFixesTest`.
- **FD-15: ücreti grup hesabına yönlenen misafirin harcama hakkı açılır:** hak gecenin rezervasyonuna yazılır (kullanılmayan "credit" hak
  ücreti ödeyen hesaba döner). Test: `FinanceFixesTest`.
- **FD-1: iptal edilen para vardiyanın beklenen kasasından düşer:** folyodaki ters kayıt vardiyasız yazılıyordu, iptal edilen nakit kasa
  kapanışında eksik görünüyordu. Ters kayıt artık işlemi yapanın açık vardiyasına, döviz tutarıyla yazılır (aslının vardiyası kapalıysa da).
  Aktarılmış ödeme kopyası, bölünen paid-out ve paid-out düzeltmesi de aynı kuralda. Belge: docs/19. Test: `FinanceFixesTest`.
- **FD-6: ters kayıt ve aktarım dövizi taşır:** ters kayıt, aktarım, bölme ve düzeltme satırları para birimini, döviz tutarını ve kuru
  kaybediyordu; iptal edilen EUR depozito iade edilebiliyor, elde duran TRY depozito iade edilemiyordu. Girişte depozito → misafir defteri
  aktarımı da para birimi başına yazılır. İade sınırı çevrilmiş ödemeyi alınmış saymaz (düzeltmeden önceki kayıtlarda da). Test: `FinanceFixesTest`.
- **Profil durumu "Sonlandırılmış"**: Fidelio'dan sonlandırılmış (ACTIVE_STATUS 3) gelen profil listede ve kartta adıyla görünür; başka alanı
  düzenlenip kaydedilince artık sessizce aktif olmaz (birleştirilmiş durum da). *Aktif* kutusu işaretlenirse aktif olur. (M.U)
- **Fidelio'da geri alınan birleştirme**: MERGEDTO boşalır ya da değişirse aktarımın kurduğu birleştirme bağı kaldırılır / yeni hedefe
  geçer ve konaklama özetleri ayrılır. RS PMS'te elle yapılan ya da kaynağı belirsiz birleştirmeye dokunulmaz; kaynak `merged_at` ile
  Fidelio MERGETIME karşılaştırılarak ayırt edilir, eski değişiklik kaydı silinse de geçerlidir. CSV aktarımı profili, kalan profili ve
  birleştirme hedefini id sırasıyla kilitler. (M.U)
- **"Oda bekliyor" sayacı ve büyük CSV (Yazılımcı 3 incelemesi)**: Geçiş Merkezi'ndeki sayaç bekleyeni ilk turda da gösterir, eşitleme
  aralığı uzunken turlar arasında 0'a düşmez, oda boşalınca sonraki turda azalır ve rezervasyonu bir kez sayar. Değişiklik kaydı
  ekranının özeti aynı sayıyı kullanır: bir günden uzun süren bekleme artık 0 görünmez. Çift doluluk uyarısı rezervasyonları 1000'erlik
  parçalarla sorar; çok büyük CSV aktarımı veritabanının parametre sınırına takılmaz. (M.U)
- **Aynı oda / aynı gece iki konaklayan uyarısı**: parti aktarımı SHARENUMBER'sız aynı odaya yazılmış iki konaklayanı yine yazar ama artık
  uyarır (sonuçta sayı, panelde uyarı) ve Mutabakat'ta yeni "Aynı odada iki konaklayan" bölümü oda, geceler ve iki onay numarasını
  listeler (yalnız gelecek / içeride; günübirlik + konaklayan ve geçmiş uyarı değil). Canlı eşitlemenin "oda dolu" beklemesi hata değil
  "oda bekliyor" sayılır: her turda yeniden denenir, hata sayacı şişmez, Geçiş Merkezi'nde ayrı gösterilir. Günübirlik giriş istisnasının
  yalnız eşitlemede geçtiği ekran isteğiyle de sınandı. (M.U)
- **Fidelio hataları kullanıcının dilinde (HATA-146):** zamanlayıcı İngilizce çalıştığı için aktarım ekranında hatalar ve notlar İngilizce
  kalıyordu. Artık imlecin son hatası / notu, "Son partiler" notu, isteklerin hatası ve bağlantı denemesi / bileşen denetimi sonucu,
  köprü (ORA) ve ODBC hataları anahtar + parametre (MigrationNote) olarak saklanır ve ekranın dilinde gösterilir. Eski düz metin
  kayıtlar olduğu gibi görünür. Belge: docs/18. Test: `FidelioSyncTest`. (M.U)
- **Atlanan devir ve döviz satırı mutabakatı (Yazılımcı 3 incelemesi)**: devri aktarılmamış rezervasyonun mutabakat satırı RS PMS bakiyesini
  de yazar; sıfırsa "devir aktarılmadı", değilse "elle girilmiş, tutarı kontrol edin" der, birimler farklı olduğu için satır kendiliğinden
  kapanmaz. Karışık birimli rezervasyonda yerel satır panelle aynı kodla (TRY). Önceki aktarımda devri yazılmış, sonra birimi uyuşmayan
  rezervasyon ayrıca sayılır. Günün hareketlerinde yerel birimi tutmayan tek satır artık POS / oda geliri karşılaştırmasını durdurmaz:
  birimiyle ayrı fark satırı olur, kalan karşılaştırılır. Veri farkında HES kodu, medeni hal, gerekçe metni ve iletişim değeri de kişisel
  sayılır (örnek gösterilmez). (M.U)
- **Fidelio: tanınmayan belge türü sessizce kimlik kartı olmaz (test bulgusu ae):** bilinmeyen `PERSONAL_DOC_TYPE` (ör. XX) belgesi yine
  kimlik kartı olarak yazılır, ama veri farkına "Tanınmayan kod" olarak ham koduyla düşer. `eslesme.json` `document_types` ile
  eşlenince yeniden okumada belge doğru türe geçer (çift belge açılmaz), fark kalkar. Belge: docs/06. Test: `LegacyGapTest`. (M.U)
- **Fidelio aktarımı: hata veren / yarım kalan parti doğru görünür (test bulgusu af):** hata veren parti kartta önceki partinin
  "1.000 kayıt"ıyla başarılı görünüyordu; öldürülen (kill, kesin sınır) ya da takılı kalan parti "Son partiler"de hiç yoktu. Artık
  listede *Hata* ya da *Yarım kaldı* olarak, okunan ve yeni sayısı o denemenin gerçekten yaptığıyla (yazma izinden) yer alır; kartın
  "Son parti" satırı sonucu ve yazılan kayıt sayısını gösterir. Belge: docs/06. Test: `FidelioSyncTest`. (M.U)
- **eslesme.json: ham kayda ham değer**: eşlenmiş bilinmeyen kodda veri farkının ham kaydına ve örneklerine yeniden Fidelio'nun ham
  değeri yazılır ("RACK → BAR" etiketi yalnız rapor ve ekranda; 49b90ac etiketi ham kayda da yazıyordu). (M.U)
- **Aktarım oda geliri para birimine göre**: rezervasyon aktarımı sonucundaki oda geliri toplamı (`room_amount`) artık para birimine göre
  ayrı (TRY, EUP, USP …); önceden TL ve döviz tutarları tek sayıda toplanıyordu. (M.U)
- **Veri farkı: kişisel kolon örnekleri her yerde gizli**: kişisel veri olabilecek kolonun örnekleri artık yalnız üstteki "kullanılmıyor"
  grubunda değil, ana tabloda ve CSV'de de gösterilmez ("kişisel veri olabilir, gösterilmez"). Yalnız gösterim; saklanan örnek değişmez. (M.U)
- **eslesme.json ile eşlenmiş eksik kod**: Fidelio kodu eslesme.json ile çevrildiyse (RACK → BAR) eksik kod listesi, hata notu, aktarım
  raporu, "Tanımı aç" ve bekleyen kodlar artık eşlenmiş RS PMS kodunu (BAR) kullanır; ekran ikisini "RACK → BAR" diye gösterir. Önceden
  Fidelio kodu açılıyor, aktarım yine eşlenmiş kodu arayıp bulamıyordu. Yeni sütun `pms_legacy_missing_codes.source_code`. (M.U)
- **Atlanan devir bakiyesi ayrı raporlanır**: Fidelio yerel birimi tutmayan rezervasyonun devri aktarılmaz; atlanan tutar artık para
  birimine göre ayrı toplamda ve rezervasyon sayısıyla sonuçta, panelde ve komut çıktısında görünür ("Fidelio = aktarılan" eşitliği onu
  gizlemez). Mutabakat o rezervasyon için "devir aktarılmadı" satırı yazar, ötekileri karşılaştırmayı sürdürür (önceden bütün bakiye
  bölümü tek hata satırıyla dururdu). (M.U)
- **Çıkışta oda, içeride kalan misafire geçer**: paylaşım ortağı olsun olmasın, odada içeride başka misafir varken (eşitlemede günübirlik
  + konaklayan) çıkış ya da giriş geri alma odayı boşaltmaz, şimdiki misafiri ona verir; oda son çıkanla boşalır. Aktarım, odada
  konaklayan varken günübirliği odanın şimdiki misafiri yapmaz. Günübirlik istisnası yalnız eşitlemede (ekrandan dolu odaya giriş yok). (M.U)
- **Fidelio partisi hızlıysa ikiye katlanır**: okuma hedef sürenin yarısından kısaysa parti başlangıçtan tavana da ikiye katlanır
  (rezervasyonda 500 → 1000 tek partide; önceden 10'ar adımla 50 parti). Daha yavaşsa adım kadar büyür. (M.U)
- **Paylaşımlı oda: Fidelio SHARENUMBER gece başına; günübirlik oda dolu sayılmaz**: canlı veride (22.12.2026, 90 gün) SHARENUMBER
  konaklamaya değil geceye verilir. Rezervasyonun bütün gecelerindeki numaralardan biri ortaksa aynı grup (geliş günleri farklı da olsa);
  sonraki partide gelen ilk gelenin grubuna katılır, zincirde gruplar birleşir (numara → grup eşlemesi). Dilim kilidi grubun bütün
  üyelerini baştan kilitler; canlı eşitleme ortağın odasını dolu saymaz. RS PMS'te elle kurulan / çözülen paylaşım ezilmez. Paylaşım
  yalnız bazı gecelerdeyse müsaitlik gece gece doğru. Canlı eşitlemede günübirlik (gelen ya da içerideki) oda dolu sayılmaz; numarasız
  iki konaklayan aynı odadaysa sonra gelen "oda dolu" diye bekler, oda boşalınca aktarılır (kayıt kaybolmaz). (M.U)
- **Geçmiş, çıkmış, no-show ve iptal rezervasyonların ham kaydı**: RS PMS'e rezervasyon olarak alınmayanlar da gece satırlarıyla ham
  kayıt olarak saklanır (Fidelio yeniden okunmaz, parti en eskiye kadar ilerler); listeye, müsaitliğe, istatistiğe girmez. Anonim
  misafirinki yazılmaz; misafir sonradan anonimleştirilince silinir (ham kayıtta misafirin Fidelio profil numarası). 1000 kayıt
  ~2,5 MB. (M.U)
- **2. yayın provası ve bulguları**: profil → rezervasyon (geçmiş, içeride, gelecek, iptal, no-show, paylaşımlı, çok odalı, EUR / EUP /
  TRL, eksik kodlu, CA1–CA3 ve kategorisiz çocuk) → devir bakiyesi (EUP ve USP ödeme, düzeltme, vergi hariç kod, kapanmış defter) →
  canlı eşitleme (yeni, uzatma, giriş, çıkış, iptal, oda değişimi) → mutabakat; her adımda kaynakla kayıt / gece / tutar / bakiye
  toplamı aynı, ikinci tur hiçbir toplamı değiştirmez (SQLite ve MariaDB). Düzeltilenler:
  - Fidelio paylaşım numarası (SHARENUMBER) RS PMS'te elle kurulan paylaşım grubuyla çakışabiliyordu (grup = en küçük rezervasyon
    id'si): ilgisiz rezervasyonlar aynı gruba düşerdi. Fidelio grupları ayrı sayı aralığında.
  - Eksik kod hatası kodu göstermiyordu ("'…'" diye maskeleniyordu); artık "rate_codes DAV CASINO RS PMS'te yok".
  - docs/28 §28.7: 2. yayının ilk günü, ne beklenir, ne olursa durulur. (M.U)
- **Fidelio kaydı ekranı, veri farkında "kullanılmıyor" grubu, zamanlayıcıda adil sıra**:
  - Profil ve rezervasyon kartında *Fidelio kaydı* (salt okunur): Fidelio'dan okunan her kolon, değeri, RS PMS karşılığı
    (docs/fidelio/kolon-kolon.md) ve "Kullanılmıyor" işareti; rezervasyonda gece gece değişenler ayrı tabloda. Yetki kartınki, kart
    numaraları maskeli, anonim profilde görünmez.
  - Veri farkı raporunun üstünde "Fidelio'da dolu, RS PMS'te kullanılmıyor": kolon başına kaç kayıtta dolu; kişisel veri olabilecek
    kolonlarda örnek gösterilmez.
  - Zamanlayıcı vadesi gelenlerden en uzun bekleyeni çalıştırır (önce hep profil gidiyordu; profil partisi uzun sürünce rezervasyon aç
    kalıyordu). Profili gelmemiş rezervasyon profilini yine kimliğiyle getirir.
  - E2E: Fidelio aktarımı panelinde zamanlayıcı nabız uyarısı beklenen uyarı sayılır; başka hata uyarısı yine hata. Belge: docs/06. (M.U)
- **Fidelio rezervasyon ham kaydı**: her okunan rezervasyonun bütün kolonları profille aynı biçimde (`LegacyRawRecords`, düz JSON)
  saklanır: ortak kolonlar bir kez, gece gece değişenler (fiyat kodu, pazar, tutar …) ayrı. Yazılamayan (eksik kodlu) rezervasyonun da
  ham kaydı tutulur; anonim misafirin rezervasyonunda yazılmaz. Ekranı ("Fidelio kaydı") ikinci yayında. Parti 500'den, en çok 1000 (öntanımlı); 1000 gerçekçi rezervasyonun
  (~4000 gece) yazımı MariaDB'de ~8 sn ölçüldü (docs/06). (M.U)
- **Fidelio rezervasyon aktarımı: tek para birimi eşlemesi, "seçilmedi" kodları, eksik kodların Geçiş Merkezi'nden açılması**:
  - Para birimi tek yerden (`FidelioCurrency`): TRL → TRY (yerel), SFR → CHF, CDN → CAD; EUP ve USP kendi kodlarıyla ayrı birim. Bugün TL
    rezervasyon (TRL) yabancı sayılıp yabancı anahtara takılıyordu. Rezervasyon, folyo devri (BASECURRENCY / POSTING_CURRENCY), ham değer
    taşıma, fiyat CSV'si, canlı eşitleme (dövizli rezervasyonda dövizli gece fiyatı) ve mutabakat aynı eşlemeyi kullanır. Kur rezervasyonun
    kendi gece satırından. Bilinmeyen kod tahmin edilmez: satır rapora ve eksik kod listesine. Logo otelin birimini kur kuralındaki
    bankadaki dövizle (EUP → EUR) yazar.
  - CHANNELCODE " No Channel Code" ve GUARANTEECODE "Not selected" boş sayılır.
  - Geçiş Merkezi → Ön koşullar → **Eksik kodlar**: aktarımın gördüğü, RS PMS'te olmayan kodlar; fiyat / kaynak / pazar / VIP için
    *Tanımı aç* ve *Hepsini aç* (ad Fidelio açıklaması ya da kod, "Fidelio'dan açıldı" işareti, legacy_id, denetim izi). Oda tipi, kanal,
    rezervasyon tipi, para birimi elle. Açılan fiyat kodu yeni satışa kapalı ve fiyatsız: gece tutarı Fidelio'dan, "eski PMS fiyatı",
    fiyat motoru yeniden hesaplamaz. Eksik kod varken Fidelio aktarımı ekranında rezervasyon kartında açık uyarı. Bir rezervasyonun bütün
    eksik kodları tek turda listelenir. Belgeler: docs/06 §6.4, docs/fidelio/kolon-kolon.md. (M.U)
- **Fidelio köprüsü UTC'de çalışır; güncelleme köprüyü kendisi derler**: köprü komutuna `-Duser.timezone=UTC` eklendi (sunucunun saat
  dilimi adını Oracle 19c tanımazsa ORA-01882 olurdu). Tarihler zaten UTC takvimle okunuyor; test, JVM Berlin'deyken de değerlerin
  değişmediğini gösterir. `scripts/fidelio-surucu.sh --derle` yeni: indirmeden, yalnız kaynak değiştiyse köprüyü yeniden derler; sürücü
  kurulu değilse atlar. `scripts/guncelle.sh` bunu her güncellemede çağırır; derlenemezse güncelleme durmaz, uyarı verir. Köprü sürüm 2
  (deneme cevabında `tz`). Belgeler: docs/06 §6.6, docs/15. (M.U)
- **CurrencyIso önbelleksiz**: uzun yaşayan kuyruk sürecinde kur kuralı değişince eski karşılık kalmaz; Logo dışa aktarımı haritayı
  aktarım başına bir kez okur. (M.U)
- **Testler MariaDB'de de yeşil**: görünen ad uzunluk testi kolonun gerçek uzunluğuna (MariaDB 250) bakar; okuma süresi testindeki
  yavaşlatma MariaDB'nin ters tırnaklı SQL'ini de tanır. (M.U)
- **Fidelio aktarımı: ekranla kilitlenme yok, anonim profile hiçbir adım yazmaz**: 25 kayıtlık dilim rezervasyonları (paylaşım grupları,
  oda kardeşleri), odaları (hedef oda dahil), oda tiplerini ve profilleri baştan, id sırasıyla kilitler; aynı anda çıkış / harcama / yeni
  rezervasyon yapan ekran yalnız bekler, 1213 almaz. Onay numarası serisi dilimden önce, ilk folyo dilimden sonra yazılır. Profil,
  kimlik, bağ, kart ve ham kayıt yazımında anonimlik kilitten sonra denetlenir. Birleştirme ve anonimleştirme aynı kilit sırasında.
  MariaDB'de iki bağlantılı testler. (M.U)
- **Fidelio hata metni**: Windows-1254 gelen Oracle iletisi çevrilir, boş ileti genel metin olur; hatalı istek her zaman "hata" olarak
  biter (önceden boş metinle "bitti" görünüyordu). Kesme işaretli adlar (O'Brien) da gizlenir. (M.U)
- **Fidelio göçleri**: yarım parti izi (`pending`) mediumText (5000'lik parti sığmıyordu; kurulu sistemde de genişler). Pencereli sayfalama
  göçü yarıda kalırsa yeniden çalıştırma imleç sıfırlamasını da yapar. (M.U)
- **Fidelio parti büyüklüğü**: geçici yavaşlıkla küçülen parti başlangıç büyüklüğüne ikiye katlanarak döner (500 → 1000 tek parti; önceden
  10'ar artıyordu). (M.U)
- **EUP / USP ödeme dövizleri ayrı satır**: "Pay Euro" (EUP) ve "Pay US Dollar" (USP), 2 hane, `legacy_id` yazılabilir; EUR / USD'ye
  çevrilmez (yeniden çalıştırılabilir migration + seeder). Kur kuralında bankadaki karşılık EUR / USD (elle kur); Logo XML'inde
  `CURR_TRANS` ISO karşılığıyla yazılır (`CurrencyIso`). (M.U)
- **Fidelio ham kaydı saklanır (profil)**: her profilin Fidelio'dan okunan bütün satırı düz JSON (`pms_legacy_raw_records`,
  `LegacyRawRecords`; rezervasyon da aynı biçimi kullanır: ortak kolonlar bir kez, gece başına değişenler ayrı). Boş değer yazılmaz,
  kart numarasına benzeyen değer maskelenir; RS PMS'te değişen kayıtta da her okumada güncellenir, veri farkı sayacını etkilemez;
  anonimleştirme siler, deneme partisi iz bırakmaz. Ekranı ikinci yayında. (M.U)
- **VIP 11 ve 13**: Fidelio'da pasif, eski profil ve rezervasyonlarda kullanılan kodlar RS PMS'te pasif satır ("VIP 11", "VIP 13";
  yeniden çalıştırılabilir migration + seeder): aktarımda bulunur, eksik kod olmaz, yeni seçimde çıkmaz. (M.U)
- **Fidelio uzunluk denetimi: sessiz kısaltma yok**: profilin görünen adı merkezi kesmeden (fit) geçer, aşarsa "kesildi" raporlanır;
  üyelik kartı kodu / adı / numarası, IATA ve vergi no kesilirse parti ayrıntısında "kart alanı kesildi" sayılır (numara rapora
  yazılmaz). Uzun değer kaydı düşürmez. (M.U)
- **Fidelio profil kodları** (otelin verisi): dil tek harf T/E/R/G/F/I → tr/en/ru/de/fr/it, bilinmeyen dil kodu eksik kod olarak
  raporlanır; KKTC ülke satırı (`KK`, Fidelio kodu `KK`, ISO3 boş; migration + seeder); belge türü IDC uyruğa göre KKTC / TC kimliği
  (geçerli TC, TCIDNO ile tek kayıt), PAS pasaport; cinsiyet 3 bilinmiyor. Kod eklenip yeniden okununca boş alan dolar (personelin
  değişikliği korunur). kolon-kolon.md: CARDROLE → pms_membership_types.role. (M.U)
- **Fidelio paneli: profil ilerleme kartı ve son partiler** (otel 5): parti büyüklüğü, aktarılan / kalan, yüzde çubuğu, sıradaki parti
  saati, tahmini bitiş; son 20 parti (saat, kimlik aralığı, okunan, yeni, güncellenen, hatalı, Fidelio okuma ve toplam sn, sonuç).
  Rezervasyon ve folyo aktarımı ikinci yayına dek "Hazırlanıyor": panelden başlatılamaz, zamanlayıcı çalıştırmaz. TR / EN, e2e. (M.U)
- **Fidelio aktarımı otelin ölçümüne göre** (otel kararı): şema varsayılanı `PROISV` (kayıtlı ayar değişmez). Profil 5 dakikada bir
  1000'er (en büyük 1000, aralık kısalmaz; yavaşlarsa küçülür, 1000'e geri büyür); rezervasyon ve folyo 500'den, en çok 1000. Aralık
  tek yerden (Geçiş Merkezi, varsayılan 5 dk) ve partinin başından sayılır: uzun parti sürerken ikincisi başlamaz, bitince sıradaki
  dakikada başlar. Yeni imleçte kimlik penceresi en az 2 × parti, parti değişince uyar (elle verilen korunur). Küçülme kararı Fidelio
  okuma süresine bakar (yazma hariç); yavaş parti sınırı toplamla. Parti başına kayıt `pms_fidelio_sync_batches` (son partiler). (M.U)
- **Fidelio / canlı eşitleme: paylaşımlı odada ekranla aynı kilit sırası**: aktarım ve canlı eşitleme yalnız ilgili rezervasyonu değil,
  paylaşım grubunun bütün üyelerini id sırasıyla, sonra odaları kilitler (`ReservationService::lockForWrite` varsa o). Ters sıra
  kaynaklı 1213 olmaz; MariaDB'de iki bağlantılı paylaşımlı oda testi. (M.U)
- **Fidelio bağlantısı Oracle'ın resmî JDBC thin sürücüsüyle; bilgiler admin panelinden**: Fidelio veritabanı Oracle 19c (10.2 değil).
  PHP'ye Oracle / ODBC eklentisi gerekmez. Küçük Java köprüsü (`resources/fidelio/FidelioBridge.java`) PHP CLI'nin alt sürecidir:
  - stdin / stdout'tan satır satır JSON alışverişi yapar.
  - Şifre yalnız stdin'den gider; argümanda, ortamda, günlükte ve hata metninde yoktur.
  - Salt okunur çalışır, yalnız tek SELECT kabul eder; NLS ayarlarını köprü içinde yapar.
  - Sorgu zaman aşımı hem sürücüde hem bekçide uygulanır.
  - stdin kapanınca ya da üst süreç ölünce kendini sonlandırır.

  SQL üretimi, assertBounded ve satır tavanları yerinde kalır; yalnız sorguyu çalıştırma kısmı ayrıldı (`JdbcTransport` varsayılan,
  `OdbcTransport` seçenek). Ayarlar → Fidelio aktarımı → **Bağlantı** sekmesi:
  - Alanlar: sunucu, port, service name / SID (otomatikte ORA-12514 / 12505 gelirse SID denenir), kullanıcı, şifreli şifre, şema.
  - Alanlar sıkı denetlenir; JDBC URL'sine enjeksiyon olmaz.
  - *Bağlantıyı dene* sıraya girer. Sonuç: sürüm, Türkçe harf doğru / bozuk, en büyük profil no, 1000 profilin okunma süresi.
  - Bilinen ORA hatalarının EN + TR açıklaması gösterilir.

  `scripts/fidelio-surucu.sh` (pms kullanıcısı) Maven Central'dan sabit sürüm ve SHA-256'yla ojdbc8 19.33 + orai18n indirir ve köprüyü
  derler; yedek sürücü `--ojdbc6` ile seçilir. Geçiş Merkezi → Ön koşullar → **Kurulacak bileşenler** CLI'nin son denetimini, sunucuda
  çalıştırılacak komutu (root / pms, kopyala düğmesiyle) ve zamanlayıcı çalışmıyorsa bunu ilk satırda gösterir. `pms:health` aynı
  parçaları denetler. Testler gerçek süreçle yapıldı (H2 sürücüsü ve sahte Oracle dinleyicisi): büyük sonuç, Türkçe, null, zaman aşımı,
  şifre sızıntısı, kill -9. Belgeler: docs/06 §6.6, 15, 18, 28. (M.U)
- **Fidelio göçleri yarıda kalınca kaldığı yerden sürer**: 2026_12_27_110000 ve sonraki göçlerde her sütun, tablo, dizin ve yabancı
  anahtar ayrı adım (`MigrationSteps`: hasTable / hasColumn / hasIndex / yabancı anahtar denetimi); doldurmalar yeniden çalıştırılabilir,
  down() yarımdan çalışır. Her ara adımdan sürdürme testi (SQLite ve MariaDB). (M.U)
- **Fidelio istekleri: gerçek eşzamanlılık testi** (son kontrol A6): MariaDB'de altı süreç aynı anda aynı isteği açar, tek açık satır
  kalır. (M.U)
- **Fidelio aktarımı: önce kilit, sonra denetim, sonra yazma** (son kontrol A2): profil ve alt kayıtları (adres, iletişim, belge, iz)
  denetimden önce kilitlenir (profil → alt kayıt sırası; ekrandan profil kaydı da profil satırını önce kilitler), rezervasyon satırları
  kimlik sırasıyla. 1205 / 1213 parti yeniden denemesine gider. MariaDB'de iki gerçek bağlantıyla test. (M.U)
- **Fidelio / canlı eşitleme: personelin okuma sırasındaki değişikliği ezilmez** (son kontrol A1): korunacak alanlar ve durum kararı
  yazma işleminin içinde, rezervasyon satırı kilitlendikten sonra yeniden bulunur; canlı eşitlemenin okumadan önce hesapladığı liste
  bunun üstüne eklenir. Giriş / çıkış / iptal / no-show, oda ve çıkış tarihi uygulamaları da kilitle yeniden bakar; bu arada elle
  değişmişse geri alınır, "elle korundu" yazılır. (M.U)
- **Fidelio çocuk süreç sinyalle ölürse hata sayılır** (son kontrol A3): `ProcessSignaledException` yakalanır, 128 + sinyal (kill -9 →
  137) çıkış kodu sayılır; imleç ve istek "çalışıyor"da kalmaz, hemen kapanır. Gerçek `kill -9` ile test. (M.U)
- **Fidelio hata metinlerinde kişisel veri yok** (son kontrol A4): aktarım hata kaydı, imlecin son hatası, istek sonucu, canlı
  eşitleme notu ve günlük `SafeError` ile yazılır: sorgu hatasında SQLSTATE / sürücü kodu / tablo / kolon, SQL ve bağlı değerler yok;
  diğer iletilerde tırnaklı değerler, e-posta ve uzun numaralar gizlenir. Anonimleştirme eski hata kayıtlarını da temizler. (M.U)
- **Fidelio geç konaklama RS PMS'e gelince bir kez sayılır** (son kontrol A5): `pms_legacy_late_stays`'e yazılmış konaklama sonradan RS
  PMS'e rezervasyon olarak gelirse geç satır düşer ve özet yeniden kurulur; özet yeniden okunsa da RS PMS'te olan rezervasyonun geç
  satırı sayılmaz. (M.U)
- **Fidelio istekleri: tür başına tek açık istek, süresi dolan çalışmaz** (son kontrol A6, A7): açık istekte benzersiz `open_key`
  (bitince boşalır), eşzamanlı tıklamalar ikinci satır açamaz. Sırada 60 dakikadan uzun bekleyen istek çalıştırılmaz, ekranda
  "Süresi doldu". (M.U)
- **Fidelio yarım parti: sayaçlar şişmez, metin doğru** (son kontrol A8): dilimli yazımda yarıda kalan partinin önceki dilimleri kalır;
  yazmadan önce partinin kimlikleri ve RS PMS'te zaten olanları imleçte (`pending`) tutulur, yeniden denemede yarım denemenin açtığı
  kayıtlar "yeni" sayılır (güncellenen şişmez; çocuk süreç öldürülse de). Hata metinleri (TR / EN) "hiçbir şey yazılmadı" yerine
  "yarıdaki dilim geri alındı, önceki dilimler kaldı; yeniden çalıştırmak güvenli". (M.U)
- **Fidelio içerideki misafir aralığı Fidelio'nun kesimine göre**: geliş aralığı (−60 / +2 gün) RS iş gününden değil Fidelio'nun son
  kapanan günü + 1'den hesaplanır; paralel dönemde RS iş günü geride kalsa da son günlerde gelen içerideki misafir ilk geçişte gelir.
  Kapanan gün okunamazsa RS iş günü ile otelin bugününden ileri olanı. (M.U)
- **Fidelio: izsiz profilde okunamayan belge numarası onarılır** (eski 3 düzeltmesi): anahtarı kayıp (okunamayan) kimlik numarası RS PMS
  değeri sayılmaz; izsiz profilde de Fidelio'nun numarası yerine yazılır. (M.U)
- **Fidelio işlemleri web isteğinde çalışmaz: istek sırası** (yeniden inceleme Y2, Y4, Y5, eski 11): *Şimdi bir parti aktar*, *Deneme
  partisi*, bağlantı denemesi, *Toplamı say*, açık bakiyeler ve *Şimdi eşitle* yalnız istek kaydı bırakır (`pms_fidelio_sync_requests`);
  dakikalık zamanlayıcı her birini ayrı süreçte (`pms:fidelio-request`) kesin süre sınırı ve kilit altında çalıştırır. Ekran sırada /
  çalışıyor / sonuç gösterir, zamanlayıcı nabzı yoksa uyarır. Canlı eşitlemenin zamanlayıcı turu ve `--balances` da aynı yoldan.
  Çocuğun PHP'si `PhpExecutableFinder` ile bulunur, `PMS_PHP_BINARY` (config/services.php) ile verilebilir. Sıfırdan farklı her çıkış
  (çökme, sinyal) hata sayılır: sayaç, yarıya, üçte duraklama, ekranda metin; imleç "çalışıyor"da kalmaz. Kilit süresi her yerde kesin
  sınırdan uzun (deneme partisi dahil). (M.U)
- **Fidelio: izsiz profilde RS PMS değeri korunur** (yeniden inceleme, eski 3): izden önce aktarılmış profilde alt kayıt türünün izi
  yoksa RS PMS değeri Fidelio'yla karşılaştırılır; aynıysa iz benimsenir, farklıysa korunur ve veri farkı raporuna "RS PMS korundu"
  yazılır. İzsiz profilde silinmiş bağ / kart / TC kimlik geri eklenmez, sayılır. (M.U)
- **Profil birleştirme Fidelio izlerini kaynakta bırakır** (yeniden inceleme, eski 8): `pms_legacy_profile_stats`, `pms_legacy_late_stays`
  ve `pms_legacy_child_marks` birleştirmede taşınmaz (taşınınca yinelenen özet silinir, tek profilin yeniden aktarımında toplam düşerdi).
  `pms_profiles`'a bağlanan her tablo `SPECIAL` ya da `MOVE` listesinde olmalı; olmayan yeni tablo testte yakalanır. (M.U)
- **Fidelio: personelin değiştirdiği misafir notu korunur** (yeniden inceleme, eski 1): `guest_comments` elle değiştiyse parti aktarımı
  ve canlı eşitleme Fidelio `REMARKS`'ı yazmaz (ManualChanges `comments` grubu); değişmemişse Fidelio'dan güncellenir. (M.U)
- **Fidelio alt sayfası NULL'a dayanıklı** (yeniden inceleme, subPageSql): tek profilin bağları / kartları sayfalanırken Oracle boş metni
  NULL saydığından `k > ''` satır vermiyordu. Sıra `NVL(TO_CHAR(k), CHR(1))` ile, sayfa ROWNUM aralığıyla (10.2) alınır; boş ya da eş
  anahtarlı satır kaybolmaz. (M.U)
- **Fidelio "En yeniden başla" gerçekten en yeniden başlar** (yeniden inceleme): elle verilmiş başlangıç kimliği / tarihi de silinir,
  en büyük kimlik yeniden okunur. (M.U)
- **Fidelio: profil ve rezervasyon geçişi aynı istatistik kesimini kullanır** (yeniden inceleme Y8): rezervasyon partileri, içerideki
  misafirler ve canlı eşitleme de donmuş `stats_cutoff`'u kullanır. Kesimden sonra ayrılıp Fidelio'da çıkış yapmış, RS PMS'e gelmemiş
  konaklamalar rezervasyon başına özetle `pms_legacy_late_stays`'e yazılıp profil özetine eklenir: arada ayrılan misafir ne kaybolur ne
  çift sayılır; yeniden aktarım ve kesimin ileri alınması toplamı değiştirmez. (M.U)
- **Fidelio okumaları yazma işleminin dışında, yazma kısa dilimlerle** (yeniden inceleme Y1, engelleyen): parti (profil, rezervasyon,
  içerideki misafirler), canlı eşitleme ve bakiye önce bütün Oracle okumalarını (ana, eksik profil, kimlik, bağ, kart, ek misafir,
  istatistik) işlem dışında belleğe alır, sonra 25 kayıtlık kısa işlemlerle yazar; yavaş Fidelio'da onay numarası, müsaitlik ve oda
  satırları kilitli kalmaz. Dilim hatasında imleç ilerlemez, yeniden çalıştırma idempotent. Test kaynağı işlem içinde okunursa hata verir. (M.U)
- **KVKK: anonimleştirilmiş profilin ham Fidelio değerleri veri farkından çıkar** (yeniden inceleme Y6): anonim profilin rezervasyonunda
  fark sayılır ama ham değer (BOOKER, misafir adı …) `pms_legacy_extras`'a ve kolon örneklerine yazılmaz; anonimleştirme profilin ve
  rezervasyonlarının var olan ham değerlerini siler, örneklerden çıkarır (sayım değişmez). (M.U)
- **Fidelio aktarımında kilit çakışması kayıt hatası sayılmaz** (yeniden inceleme Y7): 1205 (kilit beklemesi) ve 1213 (kilitlenme)
  aktarımda ve canlı eşitlemede yukarı iletilir; parti / tur geri alınır, imleç ilerlemez, hata sayılıp yeniden denenir. (M.U)
- **Tekil profil göçü 3+ kopyada da çalışır** (yeniden inceleme Y3): ayrılan her tekrar kendi değerini alır (`<eski kimlik>#<profil id>`,
  1062 yok); yeniden çalıştırmada önceki tekrar raporu ezilmez; geri alma ayrılanları eski sistem / kimliğe döndürür. Göç henüz yayında
  değildi ve 3+ kopyada yarıda kalıyordu; yerinde düzeltildi (ilk sürümün ayırdıkları da geri alınabilir). (M.U)
- **Fidelio deneme partisi** (inceleme): *Ayarlar → Fidelio aktarımı → Bağlantı → Deneme partisi* en yeni 100 profili gerçek aktarım
  yolundan geçirip geri alır; okunan, yeni, güncellenen, korunan (RS PMS'te değişmiş), kesilen ve hatalı sayısını gösterir, hiçbir şey
  yazmaz. Aktarım ya da canlı eşitleme sürerken çalışmaz. (M.U)
- **Fidelio bağlantı denemesi Türkçe karakterleri denetler; NLS_LANG kurulum adımı** (inceleme 15): *Bağlantıyı dene* Oracle'da UNISTR
  ile "şğİçöüı" üretip DUAL'dan geri okur ve veritabanı karakter kümesini gösterir; karakterler bozuk gelirse bağlantı çalışsa da hata
  verir. docs/06'ya web (PHP-FPM) ve zamanlayıcı / kuyruk (cron, supervisor) kullanıcısı için NLS_LANG adımları eklendi. (M.U)
- **Fidelio ODBC istemci sürümü düzeltildi** (inceleme 14, docs/06): Oracle'ın Instant Client sayfasına göre 19.x istemci yalnız 11.2 ve
  üstü sunucuya bağlanır; Fidelio'nun 10.2 sunucusu için kurulum adımları 11.2.0.4 (gerekirse 10.2.0.5) Instant Client'a çevrildi, tam
  çizelge için MOS Doc ID 207303.1 belirtildi. (M.U)
- **Veri farkı "görülen" sayacı ve "Yenileri al"** (inceleme 12): görülen kayıt sayısı yeniden aktarılan (rapordan önce gelmiş) kayıtları da
  bir kez sayar, çift saymaz; *Yenileri al* servis tarafında da yalnız bitmiş varlıkta çalışır. (M.U)
- **Fidelio partisi ayrı süreçte, kesin süre sınırıyla** (inceleme 11): `pdo_odbc` sorgu zaman aşımını uygulamaz (docs/06 düzeltildi).
  Her parti kendi PHP sürecinde (`pms:fidelio-batch`) 900 sn sınırla çalışır; aşılırsa süreç durdurulur, hiçbir şey yazılmaz, parti
  yarıya iner. Kilit üst süreçte, süreç yaşadıkça tutulur (çocuk sahip anahtarıyla devralır). Oracle profil sınırı
  (CPU_PER_CALL / LOGICAL_READS_PER_CALL) Fidelio yöneticisi için isteğe bağlı adım olarak yazıldı. (M.U)
- **Fidelio imleç sürümü** (inceleme 10): en yeniden başlatma, başlangıç kimliği / tarihi, strateji gibi konum değişiklikleri imleç
  sürümünü artırır; parti bitince imleci yalnız başladığı sürüm duruyorsa yazar, parti sürerken yapılan değişiklik kazanır. (M.U)
- **Fidelio profilinde tekil anahtar, ortak kilit** (inceleme 9): `pms_profiles` (tesis, eski sistem, eski kimlik) tekil. Göç var olan
  tekrarları silmez / birleştirmez: en eskisi bağlı kalır, diğerleri `fidelio_dup`'a ayrılır, raporlanır ve ekranda uyarılır. Çakışmada
  aktarım var olan satırı kullanır; parti ve canlı eşitleme aynı kilidi bekler (parti sürerken eşitleme turu atlanır). (M.U)
- **Fidelio alt okumaları ve istatistik birleştirmeyi izler** (inceleme 8): birleştirilmiş profilin kimlik bildirimi, bağı, kartı,
  rezervasyonu kalan profile yazılır; konaklama özeti kaynak profil başına tutulur (`pms_legacy_profile_stats`), kalan profilde toplanır.
  Birleştirilmiş profili yeniden aktarmak toplamları değiştirmez. (M.U)
- **Fidelio konaklama geçmişi kesimi donar, çift sayım yok** (inceleme 7): kesim günü aktarım başına bir kez okunup profiller imlecinde
  durur (`stats_cutoff`); kesimden önce ayrılmış ama RS PMS'te olan konaklamalar Fidelio özetinden düşülür. (M.U)
- **Fidelio penceresi sıklığa göre daralır, "dolu" satırla anlaşılır** (inceleme 6 ve 13): dolu gelen kimlik penceresinin genişliği ve
  tarih penceresinin gün sayısı görülen sıklığa (kapladığı aralığın iki katı) iner; pencere, sorgunun döndürdüğü satır ROWNUM tavanına
  değdiyse dolu sayılır (aynı kimliğin birden çok satırı kalan kimlikleri atlatmaz). (M.U)
- **Fidelio aktarımında uzun değer kaydı düşürmez** (inceleme 5): profil, adres, iletişim, rezervasyon ve booking satırındaki her metin
  tek merkezde kolonun gerçek uzunluğuna (MariaDB) kesilir, veri farkına ham hâliyle "kesildi" yazılır. MariaDB'de sınandı. (M.U)
- **Anonimleştirilmiş profil Fidelio'dan yeniden dolmaz** (inceleme 4): `pms_profiles.anonymized_at` (eski anonimleştirmeler değişiklik
  kaydından işaretlenir). Parti, canlı eşitleme, eksik profil getirme, kimlik / bağ / kart okumaları profili atlar; rezervasyonu yapan adı
  yazılmaz; tarama aday göstermez ve belge eklenmez. (M.U)
- **Fidelio aktarımı RS PMS'te değişen profil alt kayıtlarını ezmez** (inceleme 3): adres, iletişim türleri, kimlik belgeleri,
  üyelik kartları ve bağlar için son aktarımın özeti tutulur (`pms_legacy_child_marks`); personel, tarama, birleştirme ya da API
  değiştirdiyse / sildiyse yeniden aktarım o türe dokunmaz, silinen bağ ve kart geri gelmez. (M.U)
- **Fidelio alt okuma hatası imleci ilerletmez** (inceleme 2): parti tek işlemdir; kimlik, bağ, kart, ek misafir ya da konaklama
  geçmişi okuması hata verirse ya da satır tavanına değerse hiçbir şey yazılmaz, parti yeniden denenir (ikincide yarıya, üçüncüde
  durur). Tavanda kimlik listesi bölünür, tek profil tavanı aşarsa bağları / kartları sayfa sayfa okunur. Yalnız view yokluğu
  (ORA-00942) geçilir ve ekranda kalıcı uyarı olur. (M.U)
- **Fidelio parti aktarımı personelin işini ezmez** (inceleme 1): içeridekiler ve pencere partileri canlı eşitlemeyle aynı kuralı
  kullanır (elle tarih, oda, kişi, fiyat korunur; elle kesinleşen opsiyonun durumu kalır; elle iptal / giriş / çıkış yapılana dokunulmaz). (M.U)
- **Şifresiz veri ve veri farkı: ek düzeltmeler.**
  - Okunamayan (eski anahtarla şifreli) kimlik numarası profil ekranında, ek misafirde ve kayıt kartında "okunamadı" yazar; boş form
    değeriyle silinmez / ezilmez. Fidelio aktarımı ya da tarama aynı türde yeni numara getirirse onun yerine yazılır.
  - Veri farkının ham değerlerinde kart numarası (13-19 hane, Luhn) maskelenir, son 4 hane kalır (üyelik kartı hariç).
  - Veri farkı CSV'sinde `=`, `+`, `-`, `@` ile başlayan hücre etkisizleştirilir.
  - `pms:legacy-promote`: tarih / sayı çevrilir; uzun ya da türü uymayan değer atlanır, sayılır ve listelenir (yarıda durmaz).
  - Güvenlik belgesinde bölüm 27.9 oldu. (M.U)
- **Veri farkı ekranı: doğrulama alanlarının etiketleri** (süzgeç ve karar hatası ekrandaki adla). (M.U)
- **Otel kararı: misafir verisi şifresiz.** Kimlik / pasaport numarası ve tarama MRZ'si artık düz saklanır; göç mevcut şifreli değerleri
  yerinde çözer (çözülemeyen satır olduğu gibi kalır, sayılır, raporlanır; yeniden çalıştırmak güvenli; geri alma yeniden şifreler).
  Arama özeti (HMAC) kalır. ODBC / SMTP / Logo şifreleri, API anahtarları ve kart saklama değişmedi (docs/27 §27.9). (M.U)
- **Fidelio veri farkı raporu.** Ayarlar → Fidelio aktarımı → *Veri farkı*: Fidelio'da dolu olup RS PMS'te saklanmayan kolonlar ve
  değer kayıpları (kesildi, tanınmayan kod, okunamadı, birden çok değer), Fidelio şema değişikliği uyarısı. Kayıt başına bir kez sayılır
  (yeniden aktarım çift saymaz); doluluk, en uzun değer, örnekler, "Alan açılsın mı?" kararı, CSV. Ham değer kayıt başına saklanır;
  alan açılınca `pms:legacy-promote --field=… --from=…` boş alanlara taşır. (M.U)
- **Fidelio profil ayrıntısı.** Her profil partisinde yalnız partinin kimlikleriyle: bağlı profiller (IND_FAM_LINKS → profil bağları; bağlı
  profil yoksa önce getirilir), üyelik kartları (MEMBERCARDINFO → A/R no, IATA, vergi no, sadakat, firma no), Fidelio konaklama / gelir
  geçmişi (kesimden önce ayrılanlar → profil istatistiğine eklenir, çift sayım yok). Parça okunamazsa parti durmaz; ekranda alt sayılar. (M.U)
- **Canlı eşitleme: odasız kardeşin girişi günlüğü doldurmaz.** Kardeş kendi kimliğiyle (X-2) yazılır; yapılamayan giriş bir kez "hata"
  olarak düşer, sonraki turlar tekrar sayısını artırır. (M.U)
- **Fidelio denetim bulguları 3–6.**
  - Çok odalı rezervasyon (X, X-2, X-3): canlı eşitlemede iptal, no-show, giriş ve çıkış bütün kardeşlere işler; oda sayısı düşünce
    fazla kardeşler iptal edilir (canlı eşitleme ve parti aktarımı).
  - Fidelio'da kesinleşen opsiyon artık donmaz: durum uyar, envanter yeniden sayılır, tarihler tazelenir. Mutabakat opsiyon ↔ kesin çiftini fark sayar.
  - Parti aktarımı daha önce aktarılmış ve Fidelio'da iptal edilmiş rezervasyonu iptal eder (iptaller varsayılan yine aktarılmaz).
  - Bakiye aktarımı yeniden çalışınca: devir kaydı yeniden yazılmaz; bakiye değiştiyse "bakiye değişti" hatası, rapordaki toplam folyodaki gerçek tutar.
  - Tarih değişince eski ve yeni aralığın envanteri yeniden sayılır.
  - docs/06, docs/18. (M.U)
- **Fidelio aktarımı: içerideki misafir geçişi ve canlı eşitleme Fidelio'yu taramaz.** Durum süzgeci (`CALCULATEDSTATUS`) indekssizse her
  sayfada view'ın tamamını tarıyordu.
  - İçerideki misafirler: yanına geliş aralığı (iş gününden 60 gün geriye – yarın; ekrandan ayarlanır). Kimlik listesi bir kez okunur,
    imleçte tutulur; partiler listeden yürür. Daha eski gelişler kimlik pencereleriyle gelir, kimse kaybolmaz.
    Liste okuma süresi ekranda; yönetici *İçeridekileri atla* ile geçişi atlayabilir.
  - Canlı eşitleme: tek OR süzgeci yerine her biri kendi aralığıyla dört sorgu (içeride, gelişler, çıkışlar, son değişenler); kimlikler PHP'de birleşir.
  - Koruma: yalnız durum süzgeçli sorgu artık reddedilir. Geçiş `2026_12_27_130000`. docs/06 §6.6. (M.U)
- **Fidelio aktarımı: pencereli sayfalama (kimlik aralığı varsayılan, tarih penceresi seçenek).** Canlıda view'ın tamamını sıralayan sorgu
  1 satır için ~20 sn sürdü; artık her parti küçük bir pencere süzer, `ORDER BY` yalnız pencerenin içinde.
  - Kimlik aralığı: `PROFILE_ID < üst AND PROFILE_ID >= üst − genişlik`, en büyükten. Başlangıç `MAX(PROFILE_ID)` bir kez okunur
    (ekranda *Başlangıç ID* ile elle de). Genişlik 200; az kayıtta ikiye katlanır, yavaşsa yarıya iner. Rezervasyon `RESERVATION_ID` penceresiyle.
  - Tarih penceresi (seçenek): 7 günlük pencere geriye, pencere içinde (tarih, kimlik) keyset; tarihi boşlar sonda kimlik penceresiyle.
  - Alt okumalarda (kimlik listesi) de `ORDER BY` yok; sıra PHP'de.
  - Koruma genişledi: her sorguda pencere süzgeci şart; ADAY 1'in bütün view'ı sıralayan sorgusu reddedilir.
  - Ekranda pencere, son / ortalama pencere süresi (ms) ve sayımsız tahmini bitiş (kalan kimliklerden).
  - *Yenileri al*: aktarım sürerken açılan kayıtlar (önceki başlangıcın üstü).
  - Geçiş `2026_12_27_120000`: imleç en büyük kimlikten yeniden başlar (yeniden aktarım çift kayıt üretmez). docs/06 §6.6. (M.U)
- **Fidelio aktarımı: Oracle'a sınırsız sorgu yok (Geliştirici 1):** Kullanıcı: "veri süzmeden okursa çöker."
  - Her satır sorgusunda seçici WHERE ve ROWNUM tavanı var. `OdbcFidelioSource::assertBounded` ikisi olmayan sorguyu göndermeden reddeder.
  - İçerideki misafirler de sayfalı (kimlik sırasıyla).
  - Kimlik sorguları en çok 100 kimlik içerir; satır tavanı kimlik × beklenen satır. Tavana değilirse veri sessizce kesilmez: parti hata verir, küçülür, yeniden dener.
  - Canlı eşitleme ve günün kayıtları da sayfalı. Kesim günü sorgusu 7 gün / 50.000 satırla sınırlı.
  - *Bağlantıyı dene* ve Geçiş Merkezi denetimi artık saymaz: DUAL'dan ve profil view'ından tek satır okur.
    Toplam yalnız *Toplamı say* ile ve uyarıyla sayılır; sayılmamışsa ekranda "toplam bilinmiyor" yazar.
  - Test: FidelioSyncTest (her yolun SQL'i, koruma, sayımsız deneme, içerideki sayfası, yalnız partinin kimlikleri).
- **Fidelio aktarımı ADAY 1b-a: ekrandan yönetim ve uyarlanır parti büyüklüğü — Varsayılan (Suite8) (Geliştirici 1):**
  - **Uyarlanır parti:** 100'den başlar; dolu ve hedef süreden (20 sn) kısa her partiden sonra 10 artar (100 → 110 → 120 …), en büyüğe dek.
    Hedefi aşınca ×0,75, yavaş parti sınırını (60 sn) aşınca ya da hata olunca yarıya iner; en küçüğün (20) altına inmez. Eksik parti büyütmez.
    En büyükteyken art arda 3 hızlı partide aralık bir dakika kısalır (en kısa aralık 2 dk).
  - Varlık başına ayarlar ekrandan: açık / kapalı, başlangıç, artış adımı, en küçük, en büyük (2000), hedef süre, yavaş parti sınırı, aralık, en kısa aralık.
    Uyarlama kapalıyken büyüklük sabit. Ekranda şimdiki parti, yön (↑ / ↓ / =) ve not ("Parti boyu 100 → 110 (8 sn)").
  - **Ana anahtarlar:** *Otomatik aktarımı aç / kapat* ve *Tümünü duraklat*. Otomatik açık ama Geçiş Merkezi gölge kipte değilse uyarı.
    Parti sürerken duraklatılan varlık parti bitince duraklatılmış kalır.
  - **Menü ve yetki:** Ayarlar menüsünde "Veri aktarımı (Fidelio)". Ekran `setup.options` yerine `setup.migration` yetkisine bağlandı (yönetici, SUP, IT1);
    bağlantı şifresi ve toplu aktarım Geçiş Merkezi yetkisinde. Komut satırı gerekmez.
  - Belge: docs/06 §6.6 (operatör kılavuzu: düşük başlayın, sistem kendisi hızlanır), docs/27. Test: FidelioSyncTest.
- **Denetim 8 (ek): santral dinleyicisi açık işlem varken veritabanı bağlantısını bırakmaz; testler MariaDB'de de geçer:** dinleyici
  MariaDB zaman aşımına karşı her turda bağlantıyı bırakıyor. Açık bir işlem varken bırakmak işlemi sessizce geri alır. Artık yalnız
  işlem yokken bırakılır; dinleyicide tur sonunda işlem açık kalmaz, davranış değişmez. MariaDB'de testin işlemi geri alınıyordu ve
  yeniden eşitleme testi bu yüzden kalıyordu. Tam yazma testi de 60 KB yerine sütun sınırındaki (1000 karakter) 3500 mesajla
  arabellekleri doldurur. Test: `InterfaceListenReconnectTest`.
- **Denetim 2 (ek): güncellemedeki tanım seeder'ı vergilerin Fidelio departman numarasını yalnız boşsa doldurur:** departman kodu içe
  aktarıcısı, "var olana dokunma" kipinde de vergilerin `legacy_department_number` değerini her çalışmada yeniden yazıyordu. Ayarlar →
  Departman Kodları'ndan değiştirilen numara güncellemede geri dönüyordu. Artık bu kipte yalnız boş numara doldurulur. Eski sürümle
  tohumlanan veritabanında vergiler içe aktarıcıdan sonra açıldığı için numaralar boştur; ilk güncellemede doldurulur. Elle içe aktarma
  (`pms:import-fidelio-department-codes`) eskisi gibi günceller. Canlı veritabanı kopyasıyla ilk güncelleme provasında bulundu.
  Test: `ReferenceSeederRerunTest`.
- **Denetim 9 (ek): saat dilimi kesimini güncelleme betiği kaydeder, elle `git pull` kesimi bozmaz:** kesim yalnız göç adımında
  kaydediliyordu. Göç canlıdaki önbellekli yapılandırmayı (`app.timezone` UTC) gördüğü için kaydı atlıyordu. Eski dinleyicilerin göçten
  sonraki UTC kayıtları da kesimden sonra kalıyordu. Artık:
  - `scripts/guncelle.sh` kesimi eski dinleyiciler durduktan hemen sonra, site açılmadan kaydeder (`pms:timezone-shift --record-cutover`).
  - Elle `git pull`'dan sonra yeni kod eski önbellekle UTC yazdığı için bu an doğrudur. Önbellek yoksa betik kodun çekildiği anı verir
    (`git reflog`).
  - Göç (`2026_12_27_120000`, adı Yazılımcı 1'in aynı anlı göçünden ayrılsın diye değişti) yalnız eski betik çalışırsa yedek kayıttır.
    Önbelleğe bakmaz; önbellek yoksa reflog anını (`git reflog`, kaydın zamanı; commit tarihi değil) kullanır. `composer install`
    önbelleği sildiği için betikle güncellemede bu yol seçilir; betik bu güncellemede yazılan yedek kaydın yerine geçer.
  - Kesimden önce yerel farkla yazılmış kalp atışı varsa kayıt yapılmaz.

  Bu güncellemede önerilen komut: `git pull && bash scripts/guncelle.sh`. Belge: docs/28 §28.1a. Test: `TimezoneTest`, `UpdateScriptTest`.
- **Denetim 1 (ek): yorumları kapalı sunucuda geçerli yedek reddedilmez:** `my.cnf`'te `skip-comments` / `compact` varsa mysqldump
  "-- Dump completed" satırını yazmaz; doğru yedek "tamamlanmamış" sayılırdı. Artık:
  - `pms:backup` `--skip-compact --comments` verir; komut satırı `my.cnf`'i ezer. MariaDB 10.11 ile denendi, yalnız `--comments` yetmiyor.
  - `--no-tablespaces` verilir: MySQL 8'de `PROCESS` yetkisi olmayan kullanıcının tam yedeği hata sayılmaz.
  - `geri-yukle.sh` yorumsuz dökümü son satırından (oturum ayarını geri alan `SET`) tanır. Başında yorum olup sonunda satır olmayan
    döküm yine reddedilir. `--compact` döküm yalnız `--sonu-denetlenmeden` ile yüklenir.

  Belge: docs/15 §15.6. Test: `BackupCommandTest`, `RestoreScriptTest`.
- **Denetim 21: sağlık raporu santral / TV hattının açık olup olmadığını gösterir:** istemci kipindeki dinleyici bağlanmadan önce de sinyal
  verdiği için, santrale saatlerce bağlanamasa da `pms:health` "TAMAM" diyordu. Artık dinleyici çalışırken hat (`link_status`) açık
  değilse satır UYARI olur. Karşı tarafın en son görüldüğü an ve kuyrukta bekleyen mesaj sayısı yazılır. Belge: docs/15 §15.12. Test:
  `HealthCheckTest`.
- **Denetim 20: günün elle girilen döviz kuru otomatik çekimde ezilmez:** otomatik çekim açık dövizde 15:40 çekimi aynı gün elle girilen
  kuru bankanınkiyle değiştiriyordu. Varsayılan (Suite8): o günün elle kuru (`source = manual`) korunur, çekim o dövizi atlar; ertesi gün
  kur yine bankadan alınır. Belge: docs/24. Test: `ExchangeRateTest`.
- **Denetim 19: ikinci yedek kopyası da temizlenir, kopya alınamazsa yedek başarısız sayılır:** `pms:backup` `BACKUP_COPY_PATH`'teki eski
  yedekleri hiç silmiyordu; ikinci disk / paylaşım doluyordu. Kopyalanamayan yedek de "başarılı" dönüyordu. Gün içi yedek `--keep=30` ile
  otelin `BACKUP_KEEP_DAYS` ayarını eziyordu. Artık eski yedekler iki yerde de silinir. Kopya klasörü açılamazsa ya da kopyanın boyutu
  tutmazsa komut hata verir; yerel yedek kalır. Zamanlanmış yedekler `--keep` vermez. Belge: docs/15 §15.6. Test: `BackupCommandTest`.
- **Denetim 18: taranan belge, kaydı yazılmadan klasörden silinmez:** tarama kutusu kaynağı satırı eklemeden önce siliyordu. Ekleme
  hatasında (veritabanı) belge kayboluyordu. Artık önce kayıt yazılır, sonra kaynak silinir. Kayıt yazılamazsa kopya geri alınır, dosya
  klasörde kalır ve sonraki turda yeniden alınır. Belge: docs/23. Test: `ScanInboxTest`.
- **Denetim 14: zamanlanmış işlerin üst üste binme kilidi kısa sürer:** `withoutOverlapping()` varsayılan 24 saatlik kilitle
  kullanılıyordu (dakikalık `pms:scheduled-tasks` dahil). Yeniden başlatma ya da öldürülen bir çalışma, raporları bir güne kadar
  durdurabiliyordu. Artık her işin kilidi kısa sürede düşer: dakikalık görevler 15 dk, döviz 30 dk, doğum günü 30 dk, günlük temizlik 60 dk,
  gün içi yedek 60 dk, gece yedeği ve anonimleştirme 120 dk. Belge: docs/15 §15.9. Test: `ScheduleOverlapTest`.
- **Denetim 12: tek bozuk santral / Simphony kaydı dinleyiciyi durdurmaz:** geçersiz UTF-8 ya da 10 karakterden uzun oda alanı MariaDB katı
  kipte eklemeyi düşürüyordu. Hata yakalanmadığı için süreç çıkıyordu; santral kaydı yeniden gönderince yine düşüyordu. Simphony'de ham kayıt
  `try` dışındaydı. Artık:
  - FIAS kaydı UTF-8 değilse Windows-1254 olarak okunur ve denetim karakterleri atılır.
  - Oda, sıra ve numara alanları sütun boylarına kısaltılır.
  - Hata kayıt başına yakalanıp raporlanır, sonraki kayda geçilir.
  - Simphony ham kaydı temizlenir; kayıt hatası çerçeveyi düşürmez.

  Belge: docs/16, docs/04 §4.5. Test: `InterfaceScenarioTest`, `InterfaceListenReconnectTest`, `SimphonyProtocolTest`.
- **Denetim 8: santral / TV mesajı bütün baytları yazılınca "gönderildi" olur:** bloklamayan sokette `fwrite` hiç ya da eksik yazdığında
  da başarı sayılıyordu. Santral okumadığında check-in, check-out ve uyandırma mesajları kaybolabiliyordu. Artık dinleyici bütün baytlar
  gidene dek yazar. Santral 15 sn okumazsa bağlantıyı kapatır; mesaj ve sonrakiler kuyrukta kalır. Kopan bağlantıdan sonra hat açılınca
  odalar bir kez yeniden eşitlenir (`DS` / odalar / `DE`). Belge: docs/16. Test: `InterfaceListenReconnectTest`.
- **Denetim 7: IFC8 çekinin folyoya yazılması yarıda kalırsa yeniden denenir:** çek satırı folyo kaydından önce yazılıyordu. Yazma
  yarıda kalınca (veritabanı hatası, süreç düştü) sonraki okuma satırı "çift" sayıp atlıyordu ve çek folyoya hiç yazılmıyordu. Kapanışta
  tutulan çekin yeniden yazılmasında da neden önce siliniyordu. Artık çek satırı isteğiyle birlikte "bekliyor" (`not_posted:pending`) yazılır.
  Bu işaret folyo kaydıyla aynı işlemde silinir. Bekleyen ve kapanışta tutulan çekler her okumada yeniden yazılır; idempotency anahtarı iki
  kez yazmayı engeller. Beklenmeyen hata raporlanır, okumayı durdurmaz. Belge: docs/04 §4.7. Test: `Ifc8LogImportTest`.
- **Denetim 9: saat dilimi çevirmesi kesim anıyla, bakım modunda ve kaldığı yerden:** `pms:timezone-shift` bütün satırları eski (UTC) sayıyordu;
  yeni kod canlıda çalışmışsa otel saatiyle yazılmış satırları da kaydırırdı, yarıda kalınca yeniden çalıştırma çevrilmiş satırları ikinci
  kez kaydırırdı. Artık kesim anı (`--before`, otel saati; ya da eski koddan geçen güncellemenin göç adımında kaydedilen
  `timezone_shift.cutover`, göç `2026_12_27_120000_record_timezone_cutover`) verilir; yalnız ondan önce yazılan satır (`updated_at`, yoksa
  `created_at`) çevrilir, sonra değişmiş satırda yalnız eski `created_at`. Yazma saati sütunu olmayan tablo "karar yok" listelenir, tahmin
  edilmez. Kesim yokken karışık veri işareti (yerel farklı kalp atışı, UTC'ye göre gelecekte kayıt) varsa reddeder. Deneme yalnız okur:
  tablo tablo taşınacak / kesim sonrası sayıları ve kişisel veri içermeyen örnekler. Gerçek çalıştırma bakım modu ve durmuş servisler ister;
  ilerleme (tablo, son id) her dilimle aynı işlemde yazılır, yeniden çalıştırma kaldığı yerden sürer. Belge: docs/28 §28.1a. Test:
  `TimezoneTest`.
- **Denetim 10: yarım kalan güncelleme siteyi yarım şemayla açmaz:** `guncelle.sh` her hatada `artisan up` çalıştırıyordu (başlık "bakımda
  kalır" diyordu), yedek alınamazsa yalnız uyarıp devam ediyordu. Artık yedek alınamazsa hiçbir şey yapmadan durur (`--yedeksiz` ile bilerek
  geçilir); göçten önceki hatada site eski kodla açılır, göç başladıktan sonraki hatada bakım modunda kalır. MariaDB DDL'i geri almadığı
  için `2026_12_16_130000_single_open_cashier_shift` ve `2026_12_18_200000_room_service_flags_and_hk_reports` her adımı (sütun, dizin, tablo)
  var mı diye bakarak yapar: yarıda durunca yeniden çalıştırılabilir. Belge: docs/15 §15.7. Test: `UpdateScriptTest`,
  `RerunnableMigrationsTest`.
- **Denetim 11: canlı geri yükleme dinleyicileri ve kuyruğu durdurur, cron'u engeller:** `geri-yukle.sh --canli` yalnız bakım moduna
  alıyordu; Simphony / santral / TV dinleyicileri ve kuyruk işçisi bakım modunu dinlemez, cron (`flock -n`) da her dakika yeniden başlatır.
  Güvenlik yedeğinden sonra kabul edilen Simphony çeki kayboluyor, yükleme sırasında yazma olabiliyordu. Artık sıra: bakım modu → servisler
  ve dakikalık arka plan işleri durdurulur, cron kilit dosyaları betik bitene kadar betikte tutulur (yeniden başlatılan olursa tekrar
  durdurulur; Supervisor yeniden başlatırsa veritabanına dokunmadan durur) → güvenlik yedeği → yükleme. Betik çıkınca kilitler bırakılır.
  Belge: docs/15 §15.6. Test: `RestoreScriptTest::test_live_restore_stops_services_and_holds_cron_locks`.
- **Denetim 1: yarıda kalan döküm iyi yedek sayılmıyor:** `pms:backup` `mysqldump | gzip` borusunun yalnız gzip çıkış kodunu ve 100 bayt alt
  sınırını denetliyordu; bağlantı koparsa yarım döküm "başarılı" yedek oluyordu ve `geri-yukle.sh` (yalnız `gzip -t`) canlı tabloları silip
  onu yüklerdi. Artık mysqldump'ın kendi çıkış kodu (sh'ta pipefail olmadan, ayrı dosyaya) ve dökümün sonundaki `-- Dump completed` satırı
  aranır; biri yoksa dosya silinir, komut hata verir. Geri yükleme de bu satırı görmeden hiçbir tabloyu silmez. Belge: docs/15 §15.6.
  Test: `BackupCommandTest::test_failed_or_truncated_dump_is_not_a_backup`, `RestoreScriptTest` (sahte istemciyle).
- **Denetim 2: güncelleme otelin tanımlarını ezmez, kaldırılan yetkiyi geri vermez:** `scripts/guncelle.sh` her güncellemede
  `RocksHotelReferenceSeeder` çalıştırıyordu; oda tipi adı / kapasitesi, odanın tipi / sigara / etkinliği, outlet adı / etkinliği, POS ve ödeme
  eşlemeleri, departman kodu adı / grubu / gelir kovası / ödeme türü, döviz, tesis ve rol adı seed değerine dönüyor, FOM'dan kaldırılan
  `setup.rooms` gibi yetkiler geri veriliyordu. Seeder artık yalnız eksik kaydı ekler; sınıflandırma (gelir kovası, ödeme türü, vergi, outlet,
  indirim bağı) yalnız o çalıştırmada açılan departman kodlarına uygulanır (`FidelioDepartmentCodeImporter::import(updateExisting: false)`);
  POS eşlemeleri ve oda özellikleri yalnız yeni outlet / odaya. Yetki rollere — admin dahil, `ModuleDefaultsSeeder`'da da — yalnız sisteme
  ilk eklendiğinde verilir; rol yalnız ilk açıldığında başlangıç yetkilerini alır. Eski değer düzeltmeleri (TU adı, çocuk yaş aralığı, OOO/OOS
  sebepleri) bir kez (`reference.legacy_fixes`). Boş veritabanında sonuç öncekiyle aynı (tablo tablo karşılaştırıldı). Belge: docs/15 §15.7.
  Test: `ReferenceSeederRerunTest`.
- **Bağımlılık güvenlik uyarıları kapatıldı:** `composer audit` 10 pakette 51 uyarı (yüksek: guzzle, laravel/framework, symfony/http-foundation,
  http-kernel, mime) → 0. Aynı ana sürümde güncellendi, `composer.json` değişmedi: laravel/framework 13.48.0, guzzle 8.8.1, symfony 7.4.26–27,
  league/commonmark 2.11.1, nesbot/carbon 3.16.1 (bağımlılıklarıyla). PHP 8.3 ve `composer install --no-dev` ile kuruluyor. Davranış
  değişiklikleri (doğrulama, URL/vekil, oturum, posta, Carbon) ve TrustProxies kararı (vekile güvenilmez, `'*'` yok) docs/27 §27.8'de.
  Test: `SecurityHardeningTest::test_forwarded_headers_are_not_trusted`.
- **Fidelio aktarımı yeniden eskiye, küçük partilerle — ADAY 1: motor + profiller + rezervasyonlar (Geliştirici 1):** Yarım aylık dilim planı
  (eskiden yeniye, ay ay) kaldırıldı. Yerine varlık başına imleç geldi (`pms_fidelio_sync_cursors`; eski `pms_fidelio_sync_chunks` silindi,
  durum ters yöne çevrilemediği için taşınmadı, yeniden aktarım çift kayıt üretmez).
  - **Sayfa:** Oracle 10.2 uyumlu keyset (`ROWNUM`, `OFFSET` yok). Aynı andaki kayıtları kimlik ayırır.
    - Profiller: `CREATIONDATE DESC, PROFILE_ID DESC`, sonra tarihsizler.
    - Rezervasyonlar: önce içerideki misafirler tek partide, sonra `ARRIVALDATE DESC, RESERVATION_ID DESC` (rezervasyon başına, bütün geceleriyle).
  - **Zamanlayıcı:** Varsayılan (Suite8) 10 dakikada bir 100 kayıt. Her dakika sırası gelen tek varlığın bir partisi çalışır.
    Aynı anda tek parti (kilit). Varlık başına parti büyüklüğü, aralık, en eski tarih, saat penceresi ve yavaş parti sınırı ayarlanır.
  - **Yavaşlık ve hata:** 60 sn'yi aşan partiden sonra parti yarıya iner (en az 20) ve not düşülür. Okuma koparsa hiçbir şey yazılmaz.
    Art arda 3 hatada varlık duraklar; *Tekrar dene* ile sürer. Takılan parti 30 dakika sonra yarıda kalmış sayılır.
  - **Toplam:** her partide COUNT sorulmaz. *Bağlantıyı dene* / *Toplamı say* toplamı bir kez sayıp saklar.
  - **Ekran:** varlık başına durum, ulaşılan en eski tarih, sayaçlar, son parti, saatlik hız ve tahmini bitiş.
    Düğmeler: Başlat / Duraklat / Tekrar dene / Şimdi bir parti aktar / Toplamı say / En yeniden başla. Geçiş Merkezi sayacı okunan kayıt gösterir.
  - **Korunanlar:** RS PMS'te düzenlenen ya da RS PMS'te birleştirilen profilin üzerine yazılmaz ("changed_in_rs_pms").
    Profil partisinde birleştirme hedefi ve ana kişi partide yoksa kimlikle getirilir.
  - **Kapsam dışı:** çıkmış konaklama tarihçesi, kayıt arşivi ve fiyat adımı ADAY 2'de.
  - Belge: docs/06 §6.6 (operatör kılavuzu dahil), docs/18, docs/27. Test: FidelioSyncTest (yeniden yazıldı).
  - Göç geri alınınca eski dilim tablosu boş olarak geri gelir (önceki göçler geri alınabilsin; StageOneSchemaTest).
- **H2-12: `/up` sağlık denetimi kendi içinde:** Laravel'in hazır `/up` sayfası dışarıdan CDN (Tailwind) yüklüyordu, CSP engelliyordu. Artık
  `HealthController`: web ara katman grubu dışında, oturumsuz, düz metin, dış kaynak yok. Veritabanı yanıt verir ve `DiagnosingHealth` dinleyicileri
  hata atmazsa 200 "OK", yoksa 503 "FAIL"; bakım modunda 503. Belge: docs/27. Test: `SecurityHardeningTest::test_health_check_is_self_contained`.
  H2-11 (API anahtarları yalnız komut satırından) docs/eksikler'e yazıldı, ertelendi.
- **H2-10: Ayarlar ağacı yeniden gruplandı ve eksik ekranlar eklendi — Varsayılan (Suite8):** Fiyat kısıtları Kasa altında duruyordu; Promosyonlar,
  İptal ve depozito politikaları, Değişiklik kaydı, Geçiş merkezi ve Tarama klasörü ağaçta yoktu. Fiyat kısıtları ve Promosyonlar Fiyat yönetiminde,
  Politikalar Rezervasyonda, Geçiş merkezi / Tarama klasörü / Değişiklik kaydı Sistemde. Ağaç tek tablodan çizilir; her satır `RouteAccess::allows()`
  ile süzülür ve `<x-route-link>` ile verilir (açılamayan ekran ve boş grup başlığı görünmez; eski soluk "yakında" satırları kalktı).
  Test: `SetupCatalogTest::test_setup_tree_groups_and_permissions`.
- **H2-7: profil bağlantı seçicisi bağlantı türüne göre süzülür — Varsayılan (Suite8):** firma ya da acente isteyen bağlantı türünde
  ("Çalıştığı firma", "Rezervasyon yapan") seçici kişi profillerini öneriyor, kayıt reddediyordu. Seçici seçili türü arama isteğine ekler
  (`/profiles/search?relation=`); kişi profilleri önerilmez. Kayıt ve seçici tek kural (`ProfileExtrasService::excludedTypes`); tür değişince
  seçim temizlenir. Belge: docs/26. Test: `ProfileExtrasTest` (bağlantı türüne göre öneriler).
- **H2-6: profil konaklama geçmişinde oda geliri istatistikle aynı kaynaktan — Varsayılan (Suite8):** geçmiş listesi planlanan tutarı,
  istatistik satırı kaydedilen geliri gösteriyordu. Artık içeride, çıkış yapmış ve no-show konaklamada kaydedilmiş oda geliri (istatistik
  satırıyla aynı sorgu), gelecek konaklamada planlanan tutar gösterilir (soluk, ipucunda "Planlanan"). Belge: docs/26.
  Test: `ProfileScreenTest::test_stay_history_room_revenue_matches_statistics`.
- **H2-2 yeniden denetim: folyo ve fiyat kodu yan panelleri:** 1366x768'de folyo (`/folios/reservations/N`, `/folios/account/N`: Folyo yazdır,
  Fatura, Kapat, Hesabı düzenle) H2-1'deki `.btn-side` düzeltmesiyle zaten tam boy. Fiyat kodu düzenlemede (`/settings/rate-codes/N/edit`) yeni
  detay / düzenle / kopyala / kapat düzgündü, ama `.btn-side` olmayan OK (F10) düğmesi 22 px'e büzülüyordu. `.btn-side` içeren yan panelin bütün
  doğrudan çocukları artık `shrink-0` (formdaki düğmeler, OK). e2e `04-rooms › yan panel düğmeleri büzülmez (H2-1, H2-2)` bu üç sayfayı da
  1366x768 ve 1366x600'de ölçer (en az 28 px; düzeltme öncesi fiyat kodu sayfasında kalıyordu).
- **H2-4: Room Rack'te çıkışı bugün olan içerideki misafir iş günü sütununda — Varsayılan (Suite8):** içeride olup çıkışı bugün (ya da geçmiş)
  olan misafirin çubuğu çizilmiyordu (örn. 1106 dolu görünüyor, hücre boş). Artık çıkış yapılana dek çubuk iş günü sütununu da kaplar; dönem
  ileride başlıyorsa ya da çıkış yapılınca çizilmez. Test: `RoomRackTest::test_in_house_guest_due_out_is_drawn_on_the_business_date`.
- **Düşük v ek: aynı gün rezervasyon penceresi ortak kuralla:** HouseStatusService iş günü penceresini kendi sorgusu yerine
  `BusinessDayWindow::start()` ile alır (düşük z ile tek kural). Davranış değişmedi; test: `HouseStatusTest::test_same_day_reservations_follow_the_business_day`.
- **Düşük z: "Bugün iptal edilenler" iş gününe bağlı — Varsayılan (Suite8) (Geliştirici 1):** Rezervasyon Navigatörünün iptal görünümü
  `cancelled_at`'ı takvim günüyle karşılaştırıyordu. Gece yarısından sonra, kapanıştan önce bakınca iş gününün akşam iptalleri kayboluyordu.
  Artık iş günü penceresi kullanılır: önceki gece kapanışının bitişinden şimdiye; kapanış yoksa iş gününün başından. Ortak yardımcı
  `BusinessDayWindow::start` (Otel Durumu "aynı gün rezervasyon" da kullanabilir). Ön büro / kasa / raporda takvim günüyle "bugün" sayan
  başka yer yok; uyandırma saati bilerek takvimde. Belge: docs/26. Test: ReservationNavigatorTest.
- **Küçük düzeltmeler (Geliştirici 1):** Tipsiz `/profiles/new` 404 yerine bireysel profil formuna gider (Suite8 New Profile varsayılanı).
  Giriş ekranı görselinin dosyası diskten silinmişse giriş ekranı sessizce görselsiz açılır; `/login/background` 404 verir (500 ya da kırık resim yok).
  Test: ProfileDuplicateTest, LoginScreenTest.
- **Düşük y: Tarih ipucu dile göre (Geliştirici 1):** EN profil ve rezervasyon kartındaki doğum / evlilik tarihi alanında "gg.aa.yyyy" yazıyordu.
  İpucu artık dil anahtarından gelir (EN `dd.mm.yyyy`, TR `gg.aa.yyyy`). Görünümlerde başka sabit "gg.aa.yyyy" kalmadı. Belge: docs/07. Test: ProfileScreenTest.
- **Düşük x: Yetkisiz menü maddeleri gizlenir — Varsayılan (Suite8) (Geliştirici 1):** Kullanıcının yetkisi olmayan maddeler soluk ve
  "Sırası gelince açılacak" ipucuyla görünüyordu; bu metin "henüz yapılmadı" anlamına geliyordu. Artık gösterilmezler; maddesi kalmayan menü de gizlenir.
  Kısayollar ekranında yetkisiz kısayol "(Yetkiniz yok / No permission)" yazar. Belge: docs/07 §7.1. Test: LinkPermissionTest, QuickKeysTest.
- **Düşük w: Birleştirilmiş profil salt okunur — Varsayılan (Suite8) (Geliştirici 1):** Düşen profil açılıp düzenlenebiliyordu.
  Artık kart salt okunur açılır; uyarı şeridinde yaşayan profile bağlantı vardır (birleştirme zinciri izlenir). Kaydet, profil ekleri ve
  anonimleştirme 403 verir. Rezervasyon (misafir, şirket, acente), blok, cari hesap, folyo ödeyicisi ve kasa hareketinde seçilemez (422,
  yeni NotMergedProfile kuralı). Belge: docs/26. Test: ProfileScreenTest.
- **H2-2: Profiller → Yeni de ad eşleşmesiyle kopya arar — Varsayılan (Suite8) (Geliştirici 1):** `duplicate_search_name_only` açıkken
  "Demir, Ayse" uyarısız kaydediliyordu; "Demir, Ayşe" zaten vardı. Rezervasyon kartının servisi artık profil ekranında da adla arar (Türkçe harf duyarsız).
  Şirket / acente / kaynak / grup profilinde şirket adıyla arar. Düzenlemede ad ölçütü sorulmaz. Belge: docs/26. Test: ProfileDuplicateTest.
- **H2-1 HATA: masaüstü yan panel düğmeleri büzülüyordu:** `/housekeeping` yan panelindeki durum düğmeleri (CL / DI / INS / TU) ve alttaki
  bağlantılar 1366x768'de 2 px, 1920x1080'de 7 px kalıyordu; oda durumu masaüstünden değiştirilemiyordu. Neden: dikey flex sütunu `.btn-side`
  düğmelerini büzüyordu (MUR / DND `min-h-8` ile kurtuluyordu). `.btn-side` artık `shrink-0`; `.btn-side` içeren yan panel sığmazsa kaydırılır
  (`aside:has(> .btn-side)`). Ortak sınıf olduğu için bütün dikey yan paneller düzeldi (kuyruk, OOO, navigatör, folyo, bloklar, ayar ekranları);
  Room Rack ve uyuşmazlık ekranında düğmeler yatay çubukta, etkilenmiyordu. e2e: `04-rooms › yan panel düğmeleri büzülmez (H2-1)`: kat
  hizmetleri, kuyruk ve OOO yan panellerinde 1366x768 ve 1366x600'de düğmeler en az 28 px (düzeltme öncesi kalıyordu).
- **Düşük v: Otel Durumu "aynı gün rezervasyon" iş gününe bağlı — Varsayılan (Suite8):** sayı `now()` takvim gününe göre süzülüyordu; gece
  yarısıyla gece kapanışı arasında iş gününe gelen kayıtlar sayıdan düşüyordu. Artık iş gününe gelen ve iş günü penceresinde (önceki kapanışın
  bitişinden şimdiye; kapanış kaydı yoksa iş gününün takvim günü başından) yapılan rezervasyonlar sayılır. Kat hizmetleri, oda ve gece kapanışı
  servislerinde başka benzer yer yok. Belge: docs/25. Test: `HouseStatusTest::test_same_day_reservations_follow_the_business_day`.
- **HATA-142 test (Geliştirici 1):** MariaDB oturum saat dilimi testi gerçek saat yerine oturumun UTC farkını karşılaştırır (testler sabit tarihe gider).
- **HATA-142 ek: Fidelio aktarımında serbest biçimli tarih yerel saatte (Geliştirici 1):** `01.12.2026` gibi değerler
  `strtotime` ile okunuyordu ve UTC'ye çevriliyordu; otel saatinde bir gün geri (30.11) düşüyordu. Artık uygulama saat diliminde okunuyor.
  Test: FidelioImportTest.
- **HATA-142: Uygulama otel yerel saatinde — Varsayılan (Suite8) (Geliştirici 1):** Uygulama UTC çalışıyordu.
  - Sonuç: ekranlar 3 saat geride görünüyordu, 06:54'te 05:30 uyandırması kabul ediliyordu, santrale UTC saat gidiyordu.
  - `config/app.php` saat dilimi artık `APP_TIMEZONE` (varsayılan `Europe/Nicosia`).
  - Veritabanı oturumu bağlanınca aynı bölgeye ayarlanır (`DbTimezone`): saat dilimi tabloları varsa adlı bölge, yoksa o anki sabit fark.
    Dinleyicilerde fark Heartbeat ile yenilenir. `pms:health`'e "Saat dilimi" satırı eklendi: UTC ise HATA; sabit farkta ya da tesis dilimi farklıysa UYARI.
  - Zamanlanmış işin sonraki çalışma saati ve paralel dönem eşitleme günü artık yerel saatte.
  - Eski UTC kayıtları için bir kerelik `pms:timezone-shift --from=UTC [--dry-run]` komutu eklendi:
    - Kullanıcının yerel girdiği sütunlar (uyandırma, transfer, etkinlik saatleri vb.) aynı kalır.
    - Sunucunun varsayılanı UTC ise anlar zaten doğrudur.
    - Mali kayıt koruması olan tablolar atlanır.
    - İkinci kez çalışmaz.
  - Runbook: docs/28 §28.1a (önce yedek, saat dilimi tabloları). Test: TimezoneTest.
- **Düşük (u): Logo XML indirme yan etkisiz (Geliştirici 1):** XML yönteminde `GET /logo/{id}/download` partiyi "Aktarıldı" yapıp deneme
  sayıyordu. İndirme artık yalnız dosyayı verir; "Aktarıldı işaretle" ayrı POST (CSRF) düğmesidir (taslak partide görünür). QA partileri
  108 / 109 için ekranda geri alma işlemi yok; dokunulmadı. Belge: docs/05. Test: LogoExportTest.
- **Düşük (t): Simphony durumu dinleyici kaydından (Geliştirici 1):** Ekran 2 dakikadır çek gelmeyince dinleyici çalışırken "Çalışmıyor"
  diyordu. Durum artık dinleyicinin / log okuyucunun "çalışıyorum" kaydından (Heartbeat, Arka plan servisleri ekranıyla aynı sınır) gelir;
  "N dakikadır çek / ileti gelmedi" ayrı bilgi olarak yazılır, dinleyicinin son kaydı da gösterilir. Belge: docs/04 §4.7.
  Test: SimphonyStatusTest.
- **HATA-141: Room Rack tarih değişikliği fiyat kısıtlamalarına uyar — Varsayılan (Suite8) (Geliştirici 1):** Kart CORP / YMT kapalı günü
  reddederken Room Rack sürükle / uzat (`POST /room-rack/{id}/move`) yetkisiz kullanıcıda geçiyordu (`changeDates` kuralı denetlemiyordu).
  Fiyat kodu kuralları ve günlük kısıtlamalar (kapalı, CTA / CTD, en az / en çok gece) artık servisteki her tarih değişikliğinde
  uygulanır (Room Rack, kart, blok, API). Yalnız `reservations.rate_override` yetkilisi geçer: Room Rack onay penceresi sorar, geçiş
  denetim kaydına bir kez yazılır. Gece kapanışının içerideki misafiri uzatması muaftır. Belge: docs/21. Test: RateRestrictionTest.
- **Düşük s: Inspected ayrı amir yetkisi (`housekeeping.inspect`) — Varsayılan (Suite8):** kat görevlisi (HKA) tabletten INS verebiliyordu.
  Yeni yetki INS kodunu (403), kontrol ekranını (rota ara katmanı, 403) ve OOO dönüşünde Inspected seçimini (doğrulama hatası) korur; INS düğmesi,
  dönüş seçeneği ve kontrol bağlantısı yetkisizde gizli. Varsayılan roller: SUP, IT1, HKS, HKT ve admin (ModuleDefaultsSeeder; var olan rollere
  yetki ilk açılışta verilir, canlıda seed ile); HKA ve ön büro rolleri almaz. Santral oda kodları otel tanımına bağlı kalır. Belge: docs/25, docs/27.
  Test: `HousekeepingScreenTest::test_only_inspect_permission_can_set_inspected`.
- **HATA-143: kuyruktaki odalar kat hizmetlerinde — Varsayılan (Suite8):** kuyruktaki (Queue Rooms) rezervasyonun odası kat hizmetlerinde
  görünmüyordu (yalnız ana ekranda sayı). Panoda "Kuyruk" işareti (rezervasyon kartına `<x-route-link>`; ipucunda kuyruğa alınma saati ve onay no)
  ve "Kuyruktaki odalar" süzgeci (`/housekeeping?f=q`, sayaçlı); tablette "Kuyruk" sekmesi, kart işareti (saat) ve kuyruktaki odalar listenin başında
  (en uzun bekleyen önce); Room Status raporunda hareket sütununda "Kuyruk ss:dd". Tek kaynak `QueueService::byRoom()`. Oda atanmamış kuyruk kaydı
  panoda yok (Bekleyen odalar ekranında). Belge: docs/25. Test: `HousekeepingScreenTest::test_queued_rooms_are_marked_filtered_and_first_on_tablet`.
- **Düşük r (kat hizmetleri): OOO / OOS tarihinde çözülemeyen değer 422:** `HousekeepingController::outage` tarih kutusunu çözemeyince ham
  değeri doğrulamaya bırakıyordu; "5 December 2026", "2026-12-05 10:00", "2026/12/02" gibi değerler `date` kuralından geçip veritabanına ham
  yazılıyordu (MariaDB'de 500 olabilir). Artık gg.aa.yyyy, ISO, `t` ve `+n` kabul edilir, ISO saklanır; çözülemeyen değer doğrulama hatası (Dev1
  7146ad8 ile aynı kalıp). Kat hizmetleri, oda ve gece kapanışı denetçilerinde aynı kalıp başka yerde yok (diğerleri GET süzgeci: çözülemezse varsayılan
  tarih; manuel istatistik tarihi zaten 422). Test: `HousekeepingScreenTest::test_out_of_order_dates_reject_unparseable_input`.
- **HATA-140 ek: oda değişimi testi onaylı tip değişikliğiyle (Geliştirici 1):** RoomServiceFlagTest içerideki misafiri YMF odadan 1109'a
  (YMT) servis üzerinden taşıyordu; HATA-140 sonrası tip değişikliği onay istediği için çağrı `changeType: true` ile yapılır (testin amacı
  MUR işaretinin oda değişiminde kalkması; davranış değişmedi).
- **Wording: tarih karşılaştırma iletisinde "tarihi" iki kez yazılmıyor (Geliştirici 1):** Yönlendirme hatası "Bitiş tarihi Başlangıç tarihi
  tarihi ya da sonrası olmalı." diyordu. Alan adı "… tarihi" ile bitiyorsa (Başlangıç tarihi, fiyat başlangıç / bitiş tarihleri) Türkçe
  iletideki ikinci "tarihi" yazılmaz: "Bitiş tarihi Başlangıç tarihi ya da sonrası olmalı.", "… Başlangıç tarihinden sonra olmalı.".
  HATA-138 çiftleri (komisyon, promosyon, finans hesabı) denetlendi. İngilizce iletiler sadeleşti: "End date must be on or after Start date.".
  Belge: docs/07. Test: ValidationWordingTest.
- **Düşük (r): çözülemeyen tarih 500 yerine doğrulama hatası (Geliştirici 1):** `/settings/promotions` gg.aa.yyyy tarihi `date` kuralından
  geçirip ham kaydediyordu; MariaDB 500 (SQLSTATE 22007) veriyordu. Promosyon tarihleri artık iş günü tarih çözücüsüyle (ISO, gg.aa.yyyy,
  "t", "+1" …) ISO'ya çevrilir; çözülemeyen değer 422 olur. Aynı açık (çözülemeyince ham değerin `date` kuralına gitmesi, ör. "next monday")
  komisyon kuralı, sezon tarihleri, vergi geçerlilik tarihleri, fiyat kısıtı ve blok rezervasyon alma formlarında da kapatıldı.
  Belge: docs/22. Test: PromotionTest, SetupCatalogTest, TravelAgentCommissionTest.
- **HATA-140: başka tipteki odaya taşımada oda tipi değişir — Varsayılan (Suite8) (Geliştirici 1):** Room Rack'te YMF rezervasyon YMT
  odaya taşınınca oda tipi YMF kalıyor, kart sonra "1105 odası YMT tipinde…" diye kaydedilemiyordu; paylaşımcılarda fiyat oda tipi farklı
  kalabiliyordu. Artık taşıma oda denetimlerinden sonra "Oda tipi değişsin mi?" diye sorar; onaylanınca rezervasyonun ve bütün
  paylaşımcıların oda tipi odanın tipi olur, fiyat oda tipi, fiyat kodu ve fiyat aynı kalır (fiyatsız upgrade / downgrade; denetim kaydı
  `room_type_changed`). Kart yalnız oda tipi değişince fiyat oda tipini günceller; kartta oda tipi değişince paylaşımcıların fiyat oda tipi
  de aynı kuralla değişir. Paylaşıma katılan rezervasyon odanın tipini alır. Belge: docs/07. Test: ShareRoomMoveTest, RoomRackTest.
- **Düşük (q), kalanlar: liste ekranlarında yetkisiz kart / folyo bağlantısı yok (Geliştirici 1):** Muhasebe kullanıcısı uyandırma
  listesinde ve blok üye listesinde rezervasyon kartına (403) giden bağlantı görüyordu. Karta, folyoya ya da hesaba bağlantı veren bütün
  listeler `<x-route-link>` kullanır: uyandırma, blok (üyeler, ana folyo), oda değişiklikleri, emanet bagaj, komisyonlar, kredi limitleri,
  yoldan geçen hesaplar, Fidelio aktarım değişiklikleri. Oda planı menüsündeki "Kart" yalnız kartı açabilene çıkar. Belge: docs/27.
  Test: LinkPermissionTest (ACC uyandırma, blok, oda değişikliği, kredi limiti ve oda planı ekranlarını da gezer).
- **HATA-138: yalnız üst sınırlı fiyat sınırı kaydedilir (Geliştirici 1):** `/settings/rate-guardrails` ekranında alt sınır boşken
  `gte:floor_price` yine çalışıyordu, bu yüzden yalnız üst sınır girilen satır kaydedilemiyordu. Karşılaştırma artık yalnız iki alan da doluysa
  yapılır. Aynı düzeltme benzer çiftlere de uygulandı (başlangıç boşken bitiş kabul edilir): promosyon konaklama ve rezervasyon tarihleri,
  komisyon kuralı geçerlilik tarihleri, finans hesabı geçerlilik tarihleri, yönlendirme tarihleri. Belge: docs/22. Test: RateGuardrailTest.
- **HATA-137: iade sınırı pencerenin toplam alacağına göre (Suite8) (Geliştirici 1):** Sınır yalnız iadenin dövizindeki kayıtları sayıyordu:
  2.000 TRY harcama + 100 EUR ödemeli pencerede 100 EUR iade onaysız geçip misafiri 2.000 borçlu bırakıyor, 100 TRY iade "0,00 TRY
  alacak" diye reddediliyordu. Artık iade pencereyi sıfırın altına götürmez: sınır = en küçüğü (toplam alacak iadenin kuruyla iade
  dövizine çevrilmiş; alınan tutar — döviz iadesinde o dövizde alınan, otel para biriminde bütün ödemeler; önceki iadeler düşülmüş).
  İleti iade edilebilecek tutarı söyler. Belge: docs/24. Test: RefundCapTest (iki yön).
- **Kat hizmetleri, oda ve gece kapanışı ekranlarında izinli bağlantı (`<x-route-link>`):** oda geçmişindeki onay numarası ve gece kapanışı
  kontrollerindeki folyo bağlantısı `<x-route-link>` ile verilir; kullanıcı hedef ekranı açamıyorsa düz metin (`data-no-access`). Kat hizmetleri
  servis bayrağı (oda geçmişine) da aynı bileşende. Gezinme düğmeleri (kuyruktaki ve uyuşmazlık ekranındaki kat hizmetleri, mobildeki masaüstü,
  minibar) ve Otel Durumu'ndaki kat hizmetleri okları `RouteAccess::allows()` ile — aynı rota izin tablosu; düğme izin yoksa gizli kalır (düz metin
  düğme yanıltıcı). Satır içi `@can` denetimleri kalktı. Test: `HousekeepingLinkPermissionTest`.

- **HATA-139: paylaşımlı oda istatistikte bir oda:** 12.04'te 2023 / 2024 aynı odayı paylaşıyordu; gece kapanışı 22 oda / %14,19 yazdı,
  Manager ve Bütçe / Gerçekleşen 21 / %13,5 gösterdi. Gece kapanışı istatistiği her geceyi oda sayıyordu, raporlar paylaşımı biliyordu.
  Artık kural tek yerde (ShareRoom): DailyStatistics (total, oda tipi) ve DimensionStatistics (bütün boyutlar) da paylaşılan odayı bir
  kez sayar; comp / HU da. Varsayılan (Suite8): oda birincil paylaşanın (grubun en küçük numaralı rezervasyonu) boyutuna yazılır, kişi ve
  gelir herkesin kendi satırında; boyut toplamları total satırını tutmaya devam eder (HATA-131). pms:statistics-backfill aynı kodu
  kullanır. Test: DimensionStatisticsTest. docs/03. (M.U)
- **Düşük (q): açılamayan ekrana bağlantı yok (Geliştirici 1):** Muhasebe kullanıcısı ana ekranda ve değişiklik kaydında rezervasyon
  kartına (403), finans ayarlarında outlet ekranına (403) bağlantı görüyordu. Yeni `<x-route-link>` bileşeni hedef rotanın izinlerini
  (pms:route-permissions tablosu, `App\Support\RouteAccess`) denetler; izin yoksa metin bağlantısız yazılır. Ana ekran, değişiklik kaydı,
  Simphony ayarı bileşeni kullanır; ayar ağacında Outlets izinle. Kat hizmetleri görünümleri (ör. /queue-rooms) için bileşen Geliştirici 2'ye
  hazır. Belge: docs/27. Test: LinkPermissionTest (ACC kullanıcısı ana ekranı, değişiklik kaydını ve açabildiği bütün ayar ekranlarını gezer).
- **Düşük (o): günübirlik çıkış iletisinde iade sözcükleri (Geliştirici 1):** Ön ödeme fazla olunca ileti "ödenecek tutar -5.100,00 TRY.
  Tahsil edip…" diyordu. Bakiye eksiyse (misafirin alacağı) "misafire iade edilecek tutar 5.100,00 TRY. İadeyi yapıp yeniden çıkış
  yapın." (HATA-127 iletisi gibi). Belge: docs/08, docs/26. Test: DayUseCheckoutTest.
- **SORU-35: iade alacak bakiyesiyle sınırlı — Varsayılan (Suite8) (Geliştirici 1):** Misafir defterine eksi ödeme (iade; depozito 992
  değil) penceredeki o dövizin alacak bakiyesini aşamaz. Aşan iade yeni `cashiering.refund_override` hakkı (SUP, admin) ve nedenle
  yazılır: ödeme formunda "Amir onayı" kutusu ve neden alanı açılır, haksız kullanıcıya amir gerektiği yazılır; denetim kaydı
  `refund_cap_override`. Ayar Genel ayarlar → Billing "İade alacak bakiyesini aşamaz" (`refund_cap_credit_balance`, varsayılan açık).
  Belge: docs/24. Test: RefundCapTest.
- **Düşük (m): sistem pencere tiplerinin adı kullanıcının dilinde (Geliştirici 1):** Pencere tipleri yalnız Türkçe kurulduğu için
  İngilizce ekranda "Şirket" görünüyordu. Kod tabloları tek dilli (otelin adı); sistemin kurduğu GST / CMP / EXT / AGT adı değiştirilmediyse
  kasa pencere sekmelerinde, "pencereye aktar" listesinde ve kartta yönlendirmede dil dosyasındaki ad (Guest, Company, Extra, Agent)
  gösterilir; otelin değiştirdiği ad olduğu gibi. Belge: docs/20 §8. Test: WindowTypesTest.
- **Düşük (l): İngilizce doğrulama iletileri alan adıyla başlar (Geliştirici 1):** "The Adjustment reason field is required." gibi
  iletilerde büyük harfli etiket "The"dan sonra geliyordu. Tek kural: alan adı cümle başında ve ekrandaki gibi (":Attribute …"):
  "Adjustment reason is required.", "Nationality is not a valid choice.", "Amount cannot be zero."; başka alana gönderme (:other)
  ekrandaki adıyla. Framework'ün bütün İngilizce iletileri lang/en/validation.php'de bu biçimde. Test: ValidationWordingTest (hiçbir
  ileti "The :attribute" ile başlamaz), AccompanyingGuestTest.
- **SORU-33: eksi tutarlı harcama kaydı ayrı hak ister — Varsayılan (Suite8) (Geliştirici 1):** Folyoda elle kayıt ve hızlı kayıtta eksi
  tutar yeni `cashiering.post_negative` hakkını ister (SUP, ACC, admin; FOA'da yok). Hakkı olmayana "Eksi tutarlı harcama kaydı hakkı
  gerekir" iletisi; düzeltme (adjust), ters kayıt, transfer ve cari hesap kayıtları kendi haklarıyla yürür. Ayar Genel ayarlar → Billing
  "Eksi tutarlı harcama kaydı ayrı hak ister" (`negative_post_requires_permission`, varsayılan açık). Belge: docs/24. Test:
  NegativePostingTest (CreditLimitPostingTest'te eksi satır ayar kapalıyken).
- **HATA-136: paylaşımlı odada oda değişikliği bütün gruba (Suite8) (Geliştirici 1):** Room Rack'te paylaşımcılardan biri taşınınca
  yalnız o rezervasyon taşınıyor, paylaşım bölünüyor ve ortağın "Oda değiştirilmez" işareti aşılıyordu. Artık oda değişikliği (Room Rack,
  kartta oda değişikliği, içerideki misafirin oda değişimi, oda tipi değişikliği) aynı odadaki açık paylaşımcıları da taşır; oda ataması
  kaldırılınca hepsinden kalkar (içeride paylaşımcı varsa kaldırılmaz). Paylaşımcılardan birinde "Oda değiştirilmez" varsa hiçbiri
  taşınmaz, ileti işaretli rezervasyonu söyler. Belge: docs/07. Test: ShareRoomMoveTest.
- **docs/eksikler.md: parti 5 ve 6 tamam, parti 7'de kalanlar (Geliştirici 1):** Parti 5 (komisyon, komisyon kodları, vergi muafiyeti,
  stopaj, iptal / depozito politikaları, voucher ve tipleri, rebate kodları) ve parti 6 (promosyonlar, doluluğa göre fiyat, fiyat
  sınırları, gün tipleri ve takvim, fiyat kısıtlamaları) ekranlarıyla doğrulandı, ✅. Parti 7'de çamaşırhane ve onay istekleri karar
  verildi; ekranı olmayanlar: bütçe, elle istatistik, kayıtlı raporlar. Test: PartyScreensTest (adı geçen her ekran açılır).
- **Çamaşırhane: Simphony'den kaydedilen gelir merkezi, PMS ekranı yok (otel kararı) (Geliştirici 1):** Karar docs/eksikler.md
  ("Karar verilenler"), docs/04, docs/03 ve docs/09'a yazıldı; `pms_laundry_*` tabloları kullanılmıyor. Simphony eşlemesi doğrulandı:
  RVC 9 → outlet LAUN (varsayılan 510, 510–512), her Simphony outlet'inde satış kalemi 7 → 510, 510'un indirimi 511. Test:
  SimphonyProtocolTest::test_laundry_department_codes_are_mapped_for_simphony, DecidedUnusedTablesTest (çamaşırhane tabloları).
- **Onay istekleri: Suite8'de karşılığı yok, kullanılmayacak (Geliştirici 1):** `pms_approval_requests` (Kamra `allowance_request`)
  için ekran yapılmadı. Suite8'de amir onayı kuyruğu yoktur; yetki sınırını aşan işlem yetkili kullanıcıyla yerinde yapılır, nedeni yazılır.
  RS PMS bunu yetki + zorunlu neden + denetim kaydıyla zaten yapıyor (fiyat sınırı, kredi limiti, elle fiyat, iptal cezası). Karar
  docs/eksikler.md ("Karar verilenler"), docs/03 ve docs/09'a yazıldı. Test: DecidedUnusedTablesTest (uygulama tabloyu kullanmaz).
- **Doluluğa göre fiyat (parti 6, Suite8 occupancy based rates) (Geliştirici 1):** Yeni ekran Ayarlar → Doluluğa Göre Fiyat
  (`/settings/occupancy-rates`, yetki `setup.occupancy_rates`: SUP, IT1, FOM, SLM). Kural fiyat koduna bağlı: otel ya da oda tipi
  doluluğu eşiğe ulaşınca gece fiyatına tutar / yüzde eklenir ya da başka fiyat koduna (fiyat seviyesi, aynı para birimi) geçilir; en
  yüksek eşik, sonra oda tipine özel kural geçerli. `RateCalculator` uygular (fiyat sorgulama hücresinde `*`, hızlı rezervasyonda
  "Doluluğa göre fiyat uygulandı"); fiyat sınırı gözetilir. Ayar Genel ayarlar → Fiyat: Varsayılan (Suite8) kural rezervasyon
  yapılırken uygulanır, gecelerde sabit kalır (yeniden hesaplanmadıkça); "Kapalı" seçilebilir. Göç: `pms_occupancy_rate_rules`
  (rate_code_id, basis, action, value, target_rate_code_id; premium_pct / min_rate kalktı). Belge: docs/22, docs/03, docs/27.
  Test: OccupancyRateTest.
- **Düşük q (Geliştirici 2 bölümü): yetkisiz ekrana bağlantı yok:** Kuyruktaki odalar ekranında "Kat hizmetleri" bağlantısı yalnız
  `housekeeping.view` ile (muhasebe kuyruğu görüyor, bağlantı 403 veriyordu). HK, oda ve gece kapanışı ekranlarındaki diğer bağlantılar
  tarandı: hepsi hedefin yetkisiyle gösteriliyor. Geliştirici 1'in Blade yardımcısı main'e gelince bu ekranlar ona geçirilecek.
  Test: QueueRoomsTest. (M.U)
- **Düşük p: kat tableti ekranında kullanıcı menüsü:** HKA / HKT'nin açılış ekranı `/housekeeping/mobile` başlığında kullanıcı menüsü (☰):
  dil (TR / EN), Masaüstü görünümü (kat hizmetleri masaüstü ekranı, `housekeeping.view`; önce yalnız rezervasyon yetkisiyle görünüyordu),
  Şifre değiştir, Çıkış. Etiket "Tam ekran" → "Masaüstü görünümü". Test: HousekeepingScreenTest. docs/25. (M.U)
- **SORU-34, Varsayılan (Suite8): kat hizmetleri kullanıcıları HK raporlarını görür:** HKT (kat amiri tablet) ve HKA (oda görevlisi)
  rollerine `reports.housekeeping` verildi (HKS'de vardı); rapor ekranında yalnız Odalar / Kat Hizmetleri grubu (boş odalar, oda durumu,
  OOO / OOS, uyuşmazlıklar). Geliş / ayrılış (ön büro grubu) ve finans raporları kapalı; yetkisi olmayan raporun adresi artık 403.
  Seeder her çalışmada verir. Test: ReportTest. docs/10 §10.3. (M.U)
- **Parti 7: favori raporlar (pms_saved_reports):** rapor ekranında "Favorilere kaydet" (ad, sabit tarih, paylaş); favoriler rapor
  ağacının üstünde, tek tıkla süzgeçleriyle açılır. Varsayılan (Suite8): tarihler iş gününe göre saklanır ve her açılışta ilerler; "Sabit
  tarih" ile aynen kalır. Açmak için raporun grup yetkisi gerekir; paylaşmak / paylaşılanı silmek `reports.saved_share`. Test:
  StatisticsModulesTest, e2e 08-statistics. docs/10 §10.7. (M.U)
- **Parti 7: manuel istatistikler (pms_manual_statistics):** Diğer → Manuel İstatistikler; sayaç kodları Kod tabloları → Manuel istatistik
  kodları (varsayılan BFC / LUC / DIC kuver, SPA). İş gününe `statistics.manual`; Varsayılan (Suite8): kapanmış güne yalnız
  `statistics.manual_closed`, gelecek güne giriş yok, her değişiklik değişiklik kaydında. Manager raporunun sonunda gün / ay / yıl ve geçen
  yıl toplamlarıyla. Test: StatisticsModulesTest, e2e 08-statistics. docs/10 §10.6. (M.U)
- **Parti 7: bütçe (pms_budgets):** Diğer → Bütçe (`statistics.budget`): yıl görünümü (12 ay bütçe / gerçekleşen / geçen yıl) ve ay
  görünümü (ay toplamı günlere dağıtılır, günler tek tek). Girilen: satılan oda, oda / yiyecek-içecek / diğer gelir; doluluk, ADR, RevPAR,
  toplam hesaplanır. Varsayılan (Suite8): eşit günlük dağıtım, doluluk bütçesi fiziksel oda sayısına göre. Manager raporuna gün / ay / yıl
  bütçe kolonları (bütçe girilmiş yılda), yeni Bütçe / Gerçekleşen raporu (fark, fark %, geçen yıl). Gerçekleşen üç yerde de aynı hesap
  (ReportBuilder::periodStats). Test: StatisticsModulesTest, e2e 08-statistics. docs/10 §10.5. (M.U)
- **Düşük (k): "Sebep" ve "Folio text" (Geliştirici 1):** Arızalı oda ekranında etiket "Sebep", ileti "Seçilen Neden geçersiz" diyordu;
  genel etiket ekranın sözcüğü "Sebep" (fatura düzeltme, OOO / OOS ekranları da "Sebep"). "Neden" diyen ekranlar (turnaway, iptal, fiyat
  değişikliği) kendi etiketini zaten verir; oda değişikliği nedeni de ekrandaki "Oda değişim nedeni" etiketini verir. İngilizce fiyat kodu
  ekranında "Foliotext" → "Folio text". Test: ValidationWordingTest.
- **Kapı kilidi arayüzü şimdilik yapılmayacak (otel kararı, SORU-25) (Geliştirici 1):** docs/eksikler.md (Bekliyor ve menü kapsamı,
  Messages / Locator gibi), docs/28 §28.4 (canlıya arayüzsüz geçilir; kartlar kilit üreticisinin kendi yazılımında basılır) ve docs/25
  güncellendi. `pms:golive-check` bu arayüzü sormaz; GoLiveCheckTest bunu da denetler.
- **Düşük (j): doğrulama iletilerinde alan adı ekrandaki gibi (Geliştirici 1):** (1) Genel etiketler (lang/{tr,en}/validation.php
  'attributes', 361 alan) ekrandaki alan adından alındı (yazım ve büyük harf; örn. Nationality, Phone, E-mail, Statement e-mail, Pieces);
  ekranda adı olmayanlar elle yazıldı. Cari hesap, profil, departman kodu, paket ve bagaj formlarında denetleyici formun dil anahtarlarını
  verir (Payment days, Contracted Curr., Statistic Type, Posting…). (2) Yıldızlı alan adıyla: "The Room field must be an integer."
  (3) Gece kapanışı ayarlarında iletide kısa ad (pms.global.short: "Stuck after (minutes)", "Health due hour", "Interface signal"; tr
  karşılıkları). (4) `date_format` iletisinde biçim okunur: "SS:DD (örn. 07:30)" / "HH:MM (e.g. 07:30)"; Y-m-d ve Y-m de
  (validation.date_formats, AppServiceProvider). (5) İngilizce yazım birliği: E-mail, Last name / First name, Start sell / End sell.
  Testler: ValidationWordingTest (yeni), ValidationAttributeLabelsTest (genel etiket büyük harfle başlar, kısa), AccompanyingGuestTest.
- **Düşük (h): doğrulama iletilerinde etiketsiz alan adı kalmadı (Geliştirici 1):** Uyandırma formu boş gönderilince "date zorunlu"
  çıkıyordu; denetleyiciye "Tarih" etiketi eklendi. Tarama: denetleyicilerde etiketi verilmemiş 354 doğrulanan alan (ör. note, code,
  currency_code, room_type_id, rooms.*) lang/tr ve lang/en validation.php 'attributes' içine Türkçe / İngilizce etiketle eklendi
  (denetleyicinin verdiği etiket önceliklidir). Yeni ValidationAttributeLabelsTest (PHP belirteçleriyle) app/ içindeki her
  validate / validateWithBag / Validator::make çağrısında etiketsiz alan kalırsa düşer; web API (Api/V1) alan adlarını olduğu gibi
  döndürür, sayılmaz. Test: PbxTest (boş uyandırma formu "Tarih zorunlu.").
- **Düşük (i): `--totals` günlük geliri de yazar, kapanışsız güne yazmaz:** `--overwrite --totals` sonrası 11 eski günde istatistik
  pms_daily_revenue'dan 6,67 / 13,34 farklıydı (kapanış biterken düşmüş minibar kayıtları); 11–13.12 (ilk kapanıştan önce) total satırı
  yaratılmıştı. Artık --totals aynı günün günlük gelirini de istatistikle aynı kayıt kümesinden yeniden yazar (Manager = Daily Revenue,
  Suite8; gece kapanışı da aynı kodu kullanır) ve gece kapanışı tamamlanmamış günlere total satırı / günlük gelir yazmaz, bu günleri
  listeler. Daha önce yaratılmış kapanışsız total satırları silinmez. Test: DimensionStatisticsTest. docs/03. (M.U)
- **Düşük (e): hızlı rezervasyonda fiyatsız satır müsait değil (Geliştirici 1):** Tarihler için tutarı olmayan oda tipi ("—") yine
  "Rezervasyon" düğmesi gösteriyor, kart da reddediyordu. Suite8 gibi satır "Müsait değil (bu tarihlerde fiyat yok)" yazar, düğme yok
  — Varsayılan (Suite8). Fiyat sorgusu tablosunda fiyatsız hücre zaten bağlantısızdı. docs/21. Test: QuickReservationTest.
- **HATA-135: doğrulama iletisi her ekranda görünür (Geliştirici 1):** Folyo ekranında "0,00", "-0", "abc" tutarı ya da bilinmeyen kod
  ileti olmadan geri dönüyordu (yalnız kırmızı çerçeve; ödeme tutarı bakiyeyle eziliyordu). Ana şablon (layouts/app) artık `$errors`
  iletilerini Suite8 ileti kutusu gibi gösterir; ekran iletiyi kendi kutusunda zaten gösteriyorsa yinelemez (cari hesap, kart, ayar
  ekranları). Folyo: borç ve ödeme formu gizli `_form` alanıyla ayrılır, eski girdi ve hata çerçevesi yalnız gönderilen forma döner,
  imleç ilk hatalı alanda (autofocus), seçilen ödeme kodu korunur. Testler: BillingScreenTest (followingRedirects ile ileti, girdi,
  odak), AccountsReceivableTest (ileti bir kez).
- **Düşük (f): `pms:statistics-backfill --overwrite --totals`:** geri doldurma eski toplam satırlarına dokunmuyordu; 14 eski günde gelir
  6,67 / 13,34, 3 günde satılan oda 1 farklıydı (HATA-116 öncesi günübirlik sayılmış). `--totals` toplam satırını da oda tipi satırlarıyla
  aynı kodla gelir kayıtlarından / gecelerden yeniden yazar; varsayılan kapalı (yalnız `--overwrite` ile, geçmiş sessizce değişmez). Fidelio
  geçmişi de bununla yazılacak. Test: DimensionStatisticsTest. docs/03. (M.U)
- **Düşük (g): birden çok çakışmada yol gösterici cümle bir kez:** SORU-31 uzatması durunca "Misafirin çıkışını yapın ya da diğer
  rezervasyonu taşıyın…" her rezervasyondan sonra tekrarlanıyordu; artık rezervasyonlar sırayla, cümle bir kez sonda. Test:
  NightAuditDueOutTest. (M.U)
- **Düşük (b): sıfır tutarlı kayıt reddedilir (Geliştirici 1):** `not_in:0` metin karşılaştırdığı için "0.00", "0,00", "-0" ve kuruşa
  yuvarlanınca 0 olan tutarlar geçiyor, folyoya 0 tutarlı ödeme / borç yazılıyordu. Yeni `App\Rules\NonZeroAmount` (kuruşa yuvarlanmış
  değer 0 ise "Tutar sıfır olamaz."): folyo ödemesi (depozito ödemesi dahil), elle borç (paid-out dahil; birim fiyat × adet ya da dövizden
  çevrilen tutar 0'a yuvarlanırsa da), bölme (split) ve cari hesap elle borç. Diğer giriş noktaları zaten sıfırdan büyük istiyordu
  (kasa hareketi, cari tahsilat, hediye çeki, sabit ücret, depozito isteği, düzeltme). Komisyon düzeltmesi tutarı değiştirir, 0 (komisyon
  yok) geçerli kalır. Testler: BillingScreenTest, AccountsReceivableTest.
- **Düşük (a): cari hesap "Ekstreyi gönder" JS hatası (Geliştirici 1):** Satır içi onclick `f.bas` / `f.bit` alanlarını arıyordu, alanlar
  `from` / `to` (İngilizce sorgu parametresi geçişinden kalma); e-posta adresi olan hesapta düğme hata verip tarihsiz gönderiyordu.
  onclick kaldırıldı (CSP): genel `data-copy-fields="from,to"` işleyicisi (resources/js/app.js) düğmenin içinde durduğu formdaki alanları
  `form="…"` hedef formuna kopyalar. Test: AccountsReceivableTest — düğmenin kopyaladığı her alan iki formda da aynı adla var, onclick yok.
- **Düşük (c): pms:golive-check arayüz satırları (Geliştirici 1):** Simphony / santral / TV satırı geçse de kalsa da "etkin kayıt (docs/16)"
  yazıyordu. Artık "etkin kayıt var" ya da "etkin kayıt yok"; tarama klasörü satırı "açık" / "kapalı". Test: GoLiveCheckTest.
- **Düşük (a): "today" sözcüğü Türkçe (Geliştirici 1):** `before:today` iletisi "Doğum tarihi today tarihinden önce olmalı." diye
  çıkıyordu. Tarih kurallarında (before, before_or_equal, after, after_or_equal, date_equals) today / tomorrow / yesterday / now
  kullanıcı dilinde basılır (`validation.date_words`; AppServiceProvider'da tek replacer, başka değerler çerçevenin kuralıyla: alan adı ya
  da tarih). "Doğum tarihi bugün tarihinden önce olmalı." Test: AccompanyingGuestTest.
- **Düşük (b) güvenlik: yedeğin ikinci kopyası 0640 (Geliştirici 1):** `BACKUP_COPY_PATH`'e kopyalanan veritabanı dökümü ve dosya
  yedeği (kimlik taramaları) `0644` ile herkesçe okunabiliyordu (ana dosya `0640`). Kopyalar artık `umask 0027` altında yazılıp `0640`
  yapılır, kopya klasörü `0750` açılır; `pms:backup --files` ve onu çağıran `scripts/yedek.sh` dahil. Eski kopyalar için tek seferlik
  `chmod` docs/15 §15.6'da. Test: BackupCommandTest (ana dosya ve iki kopyanın izni).
- **Düşük (b): uzatılanlar tamamlanan gece kapanışında görünür:** SORU-31 "Bir gece uzatıldı" listesi yalnız kapanış sürerken adımın
  altında çıkıyordu; artık tamamlanma iletisinde ve son kapanış / `?date=` görünümünde de. Test: NightAuditScreenTest. docs/07. (M.U)
- **Düşük (c): tamamlanan gece kapanışında eski kontrol hatası:** durdurulan denemenin hatası (ör. departures_pending) adımda kalıyor,
  tamamlanan çalışmada kırmızı kontroller satırı görünüyordu. Adım bitince hatası silinir; eski kayıtlarda tamamlanan adımın hatası
  ekranda (son kapanış ve ?date=) gösterilmez. Test: NightAuditScreenTest. (M.U)
- **Düşük (d): gece kapanışını engelleyen kontroller iletide adlarıyla:** "Gece kapanışını engelleyen kontroller: departures_pending,
  arrivals_pending" gibi iç kodlar yazılıyordu; artık ekrandaki adlar (ör. "Çıkışı yapılmamış misafirler (Due out)"). Test:
  NightAuditScreenTest. (M.U)
- **Düşük (a): SORU-31 amir onayı hepsi ya da hiçbiri:** çıkışı yapılmamış misafirler tek tek uzatılıyordu; birinin odası çakışınca kapanış
  duruyor ama öncekiler (ör. 1897) uzatılmış kalıyordu. Artık önce bütün uzatılacakların yeni gecelerinde oda çakışması denetlenir (çakışanlar
  iletide birlikte); biri uzatılamazsa hiçbiri uzatılmaz, uzatmalar tek işlemde. Varsayılan (Suite8). Test: NightAuditDueOutTest. docs/07. (M.U)
- **`pms:statistics-backfill` oda tipi satırlarını da yazar (HATA-131 devamı):** oda tipi satırları gece kapanışıyla aynı kodla (yeni
  `DailyStatistics`; kapanış da onu kullanır) yazılır: `--overwrite` HATA-131 öncesi günlerin oda tipi satırlarını düzeltir (günübirlik
  satılan odadan çıkar, gelir kayıtlardan, oda dışı gelir ve FA '' satırı), satırı olmayan gün `--overwrite` olmadan doldurulur. Envanteri
  olmayan gün (Fidelio geçmişi): gecesi / geliri olan oda tipleri envanteri 0 ile. Toplam satırına dokunulmaz; oda tipleri toplanınca
  toplam satırını verir (test). docs/03. (M.U)
- **Tarayıcı duman testi CSP kapısı ve yeni akışlar:** `npm run e2e` sunucusu artık varsayılan olarak `CSP_ENFORCE=true` ile çalışır
  (`E2E_CSP_ENFORCE=0` yalnız rapor kipi; önceden ortam sıfırdan kurulduğu için CSP hep rapor kipindeydi). "Content Security Policy" geçen
  her konsol iletisi ve `/csp-report`'a her istek adımı kırar. Yeni akışlar: kartta refakatçi, yeni profil, içerideki misafirde
  anonimleştirme reddi, A/R hesabı ve ekstresi, kullanıcı listesi, genel ayarlar (bütün sekmeler, gece kapanışı sekmesinin kaydı). E2eSeeder
  bir A/R hesabı (E2E01) açar. 22 adım, CSP uygulanırken ihlal yok. docs/15 §15.13. (M.U)
- **Düşük (b): başka üst kaydın alt kaydı 404 (Geliştirici 1):** Rezervasyon paketi, yönlendirme kuralı, sabit ücret, depozito isteği
  durumu, refakatçi ve paket elemanı adreste başka rezervasyonun / paketin kaydıyla çağrılınca hiçbir şey yapmadan boş iletili 302
  dönüyordu. Artık kayıt adresteki üst kayda ait değilse 404 (diğer ekranlar gibi). HATA-132 ret iletisi: flash ayarlı ve yönlendirilen
  sayfada görünüyor (profil ekranından ve Referer olmadan; PrivacyTest'e eklendi). Test: WrongParentTest.
- **Düşük (a): Türkçe doğrulama iletileri tamam (Geliştirici 1):** `lang/tr/validation.php` yalnız 16 kuralı içeriyordu; eksik kurallar
  İngilizce'ye düşüyordu (ör. refakatçide "The Yaş field must be between 0 and 17.", "The Soyad field is required when profile id is not
  present."). Laravel'in bütün kuralları Türkçe eklendi (between, required_without, after, date_format, mimes, password.* …). Refakatçi
  formunda `profile_id` alan adı "Var olan profil": "Var olan profil seçilmediyse Soyad zorunlu.", "Yaş 0 ile 17 arasında olmalı.".
  Yeni `TurkishValidationMessagesTest`: çerçevenin her kuralı Türkçe dosyada var. Test: AccompanyingGuestTest.
- **HATA-134: CSP bildirimi hep 419 alıyordu (Geliştirici 1):** `/csp-report` rotası `ValidateCsrfToken`'ı çıkarıyordu; Laravel 13'te web
  grubunda üst sınıf `PreventRequestForgery` çalıştığı için CSRF denetimi sürüyor, tarayıcının bildirimi 419 alıyor, hiçbir ihlal loga
  yazılmıyordu. Rota artık `PreventRequestForgery`'yi çıkarır. Test testte kapalı olan gerçek CSRF ara katmanını açar (`/logout` 419,
  `/csp-report` 204), rotanın çözülmüş ara katmanlarında CSRF olmadığını ve dakikada 30 sınırını (31. istek 429) denetler.
  Test: SecurityHardeningTest. Belge: docs/27 §27.4.
- **pms:golive-check pms:health'i kullanır (Geliştirici 1):** Kalp atışı, yedek, disk ve tarama klasörü denetimlerinin ikinci kopyası
  kaldırıldı. Komut önce `SystemHealth`'in bütün satırlarını, sonra yalnız geçişe özgü satırları basar: .env / yapılandırma, CSP,
  `BACKUP_COPY_PATH` girilmiş mi, arayüz kayıtları (Simphony, santral, TV) ve tarama klasörü açık mı, rota izin matrisi, kullanıcılar,
  Logo. Durumlar `pms:health` ile aynı (TAMAM / UYARI / HATA); `--min-free-gb` geçer. Test: GoLiveCheckTest. Belge: docs/28 §28.1,
  docs/15 §15.8 / §15.12 iki komuta tutarlı bağlanır; ilk haftanın günlük denetimi `pms:health`.
- **pms:health yedek yolları ve env() koruması (Geliştirici 1):** origin/main (c0aa18b) birleştirildi; `pms:backup --files` korundu, yedek
  yolları `config/backup.php`'den. `pms:health` de `BACKUP_PATH` / `BACKUP_COPY_PATH`'i `env()` ile okuyordu (canlıda yapılandırma
  önbelleğinde boş: yedek diski ve ikinci kopya denetlenmezdi). Denetimler ortak `App\Support\Health\SystemHealth` sınıfına taşındı
  (`pms:health` ve `pms:golive-check` kullanır), yollar config'den. Yeni `NoEnvOutsideConfigTest`: app/, routes/, database/'da `env()`
  çağrısı varsa kırılır (yorumlar sayılmaz). Test: HealthCheckTest, BackupCommandTest. Belge: docs/15 §15.12.
- **docs/28 canlıya geçiş günü (Geliştirici 1):** Yeni runbook, ayrıntı için ilgili bölümlere (15, 18, 04, 16, 23, 05, 27) bağlanır:
  - Geçiş öncesi kontrol listesi: `pms:golive-check` tablosu ve elle bakılacaklar (kullanıcı / rol, API anahtarları, Logo, kabul testi, mutabakat).
  - Geçiş gecesi sırası: yedek → Fidelio son gece kapanışı → dondurma → veri aktarımı (yer tutucu; Fidelio günlük veri aktarımı ayrı,
    sonraki aşama, kullanıcı yönetir) → mutabakat → arayüzler → kip "Geçiş tamamlandı" → RS PMS'te ilk gece kapanışı.
  - Arayüzlerin çevrilmesi ve doğrulaması: Simphony, santral ve TV (FIAS), kimlik tarayıcı.
  - Geri dönüş planı: karar noktası, adımlar, Fidelio 30 gün okunabilir kalır.
  - İlk hafta günlük kontroller; 7. gün CSP uygulama kararı.
  docs/15 §15.8 docs/28'e bağlandı.
- **`pms:golive-check` (Geliştirici 1):** Canlıya geçiş denetimi; her satır OK / UYARI / HATA, HATA varsa çıkış kodu 1. Denetlenenler:
  - `.env`: APP_ENV production, APP_DEBUG false, APP_KEY, APP_URL https, Secure çerez; CSP uygulanıyor mu (uyarı); SMTP; ortak önbellek; kuyruk.
  - Son 26 saatte yedek ve ikinci kopya klasörü.
  - Kalp atışları (Ayarlar → Servisler ile aynı süreler): zamanlayıcı, kuyruk, Simphony, santral / TV.
  - Kimlik tarama klasörü, rota izin matrisi (`pms:route-permissions`), etkin kullanıcılar ve ilk şifre değişikliği, Logo firma / dönem.
  Test: GoLiveCheckTest. Belge: docs/28.
- **Yedek yolu canlıda yok sayılıyordu (Geliştirici 1, go-live incelemesi):** `pms:backup` `BACKUP_PATH`, `BACKUP_COPY_PATH`,
  `BACKUP_KEEP_DAYS`'i doğrudan `env()` ile okuyordu. Canlıda `php artisan optimize` yapılandırmayı önbelleğe aldığından `env()` boş döner:
  yedek `/var/backups/rs-pms` yerine `storage/app/backups`'a yazılır, ikinci yere (ağ / ikinci disk) **kopyalanmazdı**. Değerler artık
  yeni `config/backup.php`'den okunur. Test: BackupCommandTest. Belge: docs/15 §15.6.
- **docs/27: kimlik taraması ekleri otel kararı (Geliştirici 1):** Açık soru kapandı — otel kararı: KVKK anonimleştirmesi kimlik
  taraması eklerini silmez; kaldırılması istenen tarama personelce elle, mevcut ek silme yetkisiyle silinir. Kod değişikliği yok.
- **Tarayıcı duman testi (`npm run e2e`):** `tests/e2e/` altında Playwright (önceden kurulu chromium) ile giriş, fiyat sorgusu →
  rezervasyon, check-in, kayıt / ödeme, folyo yazdırma, çıkış (günübirlik ve harcama hakkı alacağı dahil), Room Rack süzgeçleri, HK durumu,
  Turndown, kasa kapatma, gece kapanışı, rapor paketi ve Logo partisi indirme akışları. Her çalıştırma geçici SQLite veritabanı ve
  `E2eSeeder` ile; gerçek kimlik bilgisi yok. Her sayfada 200 / 5xx yok / konsol hatası yok denetlenir; ~30 sn. Bulunanlar: kasa
  kapatma düğmesi örtülüyordu (E2E-2, düzeltildi), harcama hakkı alacaklı çıkış (main'de HATA-127 ile düzeltildi). docs/15 §15.13. (M.U)
- **SORU-31 — çıkışı yapılmamış misafir gece kapanışında (Varsayılan (Suite8)):** çıkışı kapanan gün ya da daha önce olup çıkışı
  yapılmamış içerideki misafir (günübirlik dahil) kapanışı durdurur. Amir onayı artık yalnız gerekçe yazıp geçmez: misafiri bir gece uzatır
  (günübirlik konaklamaya çevrilir) ve geceyi normal yoldan (oda ücreti adımı) yazar; daha önce ücretsiz kalan geceler de yazılır. Oda aynı
  gün başka misafire verilmişse kapanış durur ve çakışan rezervasyonu söyler. Yeni ayar `night_audit.auto_extend_due_outs` (varsayılan
  kapalı): açıkken kapanış onay beklemeden uzatır. Uzatma değişiklik kaydında ve kapanış adımında listelenir. Olay: günübirlik 1820
  1102'de ücretsiz iki gece kaldı, 1817 odaya giremedi. docs/07, docs/25. (M.U)
- **HATA-133 — Oda Planı "Yalnız boş" bugün çıkacak misafirin odasını boş gösteriyordu:** çıkış günü çubukta çizilmediğinden bugün
  çıkacak (ya da çıkışı geçmiş) içerideki misafirin odası (ör. 1125, rez. 1738) listeleniyordu. Artık içeride misafiri olan oda çıkış
  yapılana dek boş sayılmaz. docs/07. (M.U)
- **HATA-131 — istatistik boyutları toplam satırını vermiyordu:** market / kaynak / fiyat kodu / uyruk / acenta / şirket satırları
  günübirlik geceleri satılan odaya, kişiye ve doluluğa sayıyordu (19.03: 32'ye karşı 29); artık toplam satırındaki gibi saymaz.
  Rezervasyonsuz hesap (FA) gelirleri boyutlarda '' anahtarına yazılır. Oda tipi satırının geliri gece tutarından değil gelir
  kayıtlarından gelir ve oda dışı geliri (kahvaltı, F&B, minibar…) de içerir (21.03: 80.866,62'ye karşı 69.133,31; toplam gelir = oda
  geliri kalıyordu); oda tipine bağlanamayan gelir '' anahtarlı oda tipi satırındadır. Her boyutun satırları toplanınca toplam satırını
  verir (test). Geçmiş günler: `pms:statistics-backfill --overwrite` (boyutlar); oda tipi satırı gece kapanışında yazılır. docs/03. (M.U)
- **HATA-130 — eski kırık gece kapanışı yeniden sürdürülüyordu:** 22.03'ün iş günü ilerletme adımında kalmış çalışması, 23.03 ve 24.03
  kapandıktan sonra "yarıda kaldı" sayılıyordu: kapanış 22.03'ün adımlarını yeniden çalıştırıyor, 25.03'ü kapatmıyor ve boş ileti
  gösteriyordu. Artık yalnız şimdiki iş gününden bir önceki günün çalışması sürdürülür. Daha eski "running" / "failed" çalışmalar devralma
  istemez; sonraki kapanış başlarken "Yerine geçildi" olur, notuna ve değişiklik kaydına yazılır. Hata iletisi boşsa genel ileti
  gösterilir. docs/07. (M.U)
- **E2E-2 — Kasa kapatma düğmesi örtülüyordu:** 1366×768'de açık vardiyada "Döviz bozma / kasa aktarımı" bölümü "Vardiyayı kapat"
  düğmesinin üstüne biniyordu. Düğmeye fareyle basılamıyordu, yalnız F10 çalışıyordu. Izgara satırları artık içerik kadar uzar
  (`auto-rows-max`). Tarayıcı duman testi buldu. (M.U)
- **Düşük (c): Do Not Move kaldırılıp aynı kayıtta oda değişimi (Geliştirici 1):** Kartta "Oda değiştirilmez" işareti kaldırılıp aynı
  kaydetmede oda değiştirilince eski (işaretli) değerle denetlendiği için reddediliyordu. Artık işaret kaldırılıyorsa oda değişikliğinden
  önce kaldırılır; işaretleme yine oda değişikliğinden sonra uygulanır. İşaret dururken kartta oda değişimi reddedilir. Test: RoomRackTest.
  Belge: docs/26.
- **Düşük (b): refakatçi formunda alan adları (Geliştirici 1):** Uyruk hatası "The selected nationality code is invalid." diye ham sütun
  adıyla çıkıyordu. Refakatçi ekleme doğrulaması bütün alanlarda ekrandaki adı kullanır (Uyruk, Ad, Belge türü / numarası, Tür); ayrıca
  `lang/tr/validation.php` ve yeni `lang/en/validation.php` `attributes`: nationality_code, country_code, language_code, document_number
  (ekranda ad verilmeyen yerler için). Test: AccompanyingGuestTest.
- **Düşük (a): JSON doğrulama özeti Türkçe (Geliştirici 1):** Pansiyon değişikliği (`/reservations/{id}/board`) gibi JSON 422 cevaplarında
  ilk iletiye eklenen çerçeve metni "(and 2 more errors)" İngilizce kalıyordu. Yeni `lang/tr.json`: "(ve :count hata daha)" ve
  "Girilen bilgiler geçersiz." — bütün JSON doğrulama cevaplarında geçerli. Test: MultiboardTest.
- **SORU-30 (2): refakatçide kopya profil araması (Geliştirici 1):** Varsayılan (Suite8): rezervasyon kartında adla yeni refakatçi
  eklenirken yeni profil ve rezervasyondaki kopya araması (HATA-122) çalışır — belge no özeti, soyad + ad + doğum tarihi ve
  `profile.duplicate_search_name_only` açıksa soyad + ad (harf / aksan duyarsız). Aday varsa kayıt yapılmaz, adaylar Profiller sekmesinde
  listelenir, girilenler formda kalır: *Var olanı kullan* o profili ekler, *Yine de kaydet* yeni profil açar. `profile.duplicate_search`
  kapalıysa aranmaz. Test: AccompanyingGuestTest. Belge: docs/26.
- **SORU-30 (1): kayıt kartında belge numarası (Geliştirici 1):** Varsayılan (Suite8): basılı kayıt kartı / polis formunda ana
  misafirin ve beraberindekilerin kimlik / pasaport numarası tam basılır (önceden ikisi de yalnız son 4 haneydi). Yeni ayar Genel ayarlar →
  **Kayıt kartı** sekmesi `registration_card.mask_document_no` (varsayılan kapalı; açılırsa yalnız son 4 hane). Ekrandaki rezervasyon
  kartında refakatçi numarası her zaman maskeli. Test: RegistrationCardTest, AccompanyingGuestTest. Belge: docs/26, docs/eksikler.
- **HATA-132: refakatçi profili anonimleştirilmiyor (Geliştirici 1):** KVKK anonimleştirmesi yalnız `pms_reservations.profile_id`'ye
  bakıyordu; konaklayan rezervasyonda refakatçi (`pms_reservation_guests`) olan profil anonimleştirilebiliyordu. Artık profil etkin
  (confirmed / tentative / waitlist / inquiry / in_house — bekleyen geliş dahil) bir rezervasyonda ana misafir ya da refakatçiyse elle
  anonimleştirme reddedilir, saklama süresi komutu (`pms:anonymize-profiles`) da atlar (`ProfileAnonymizer::onActiveReservation`).
  Test: PrivacyTest. Belge: docs/07.
- **Güvenlik: rota → izin matrisi (Geliştirici 1):** Yeni `php artisan pms:route-permissions` (`--markdown`) her rotanın yetki denetimini
  listeler (permission ara katmanı, API anahtarı + kapsam ya da nedeni yazılı izin listesi); denetimsiz rota varsa hata verir.
  `RoutePermissionMatrixTest`: denetimsiz rota yok, izin listesindeki rotalar var, giriş / dil / CSP bildirimi dışında her web rotasında
  `auth` + `property`, veri değiştiren rotalardan yalnız ikisi (`availability.rebuild`, `reservations.preferences`) bilerek `*.view` ile.
  docs/27: §27.2 tam tablo, §27.3–27.7 IDOR, girdiler, oturum, gizli bilgiler, başlıklar incelemesi; açık soru: anonimleştirmede kimlik
  taraması ekleri silinmiyor (otel kararı bekleniyor).
- **Güvenlik G-7 devamı: CSP önce yalnız rapor (Geliştirici 1):** Content-Security-Policy artık varsayılan olarak
  `Content-Security-Policy-Report-Only` gönderilir — tarayıcı satır içi betik / düğme / yazdırma ekranlarında hiçbir şeyi engellemez,
  ihlali `POST /csp-report`'a bildirir; uygulama bunu `laravel.log`'a `CSP ihlali` olarak yazar (sayfa, kural, engellenen adres, satır;
  sorgu dizesi atılır). Rota oturumsuz ve CSRF'siz (tarayıcı kendisi gönderir), IP başına dakikada 30. Ekranlar CSP açıkken denendikten
  sonra `config/security.php` `csp_enforce` (`.env` `CSP_ENFORCE=true`) ile uygulanır; varsayılan kapalı. HSTS yalnız HTTPS isteğinde
  (yerel http sabitlenmez). Test: SecurityHardeningTest. Belge: docs/15 §15.3, docs/27.
- **Güvenlik G-9 (Yüksek): kendisinden yetkili kullanıcı yönetilemez (Geliştirici 1):** kullanıcı yönetimi izni olan kişi, rolünde kendisinde
  olmayan izin bulunan kullanıcıyı düzenleyemez, şifresini sıfırlayamaz, kilidini açamaz (admin / SUP hariç); önceden IT yetkilisi
  yöneticinin şifresini sıfırlayıp onun adıyla girebiliyordu. Listede o kullanıcıda Düzenle / Şifre / Kilidi aç çalışmaz. docs/27, docs/15. (M.U)
- **Güvenlik G-8: özel disk rotası kapalı (Geliştirici 1):** `storage/app/private` için Laravel'in imzalı `/storage/{path}` indirme / yükleme
  rotası kullanılmıyordu, kapatıldı; ekler ve taramalar yalnız yetki denetleyen ekranlardan verilir. docs/27. (M.U)
- **Güvenlik G-7: CSP, HSTS, Permissions-Policy (Geliştirici 1):** HTML sayfalarına Content-Security-Policy (kaynaklar yalnız bu sunucudan,
  eklenti yok, form yalnız bu siteye, çerçeve yalnız aynı site; satır içi betik nedeniyle `'unsafe-inline'`), HTTPS isteğine
  Strict-Transport-Security (1 yıl), her cevaba Permissions-Policy (kamera, mikrofon, konum kapalı). Vite geliştirme sunucusunda ve
  PDF / dosya cevaplarında CSP yok. docs/15 §15.3 başlık tablosu ve nginx önerisi, docs/27. (M.U)
- **Güvenlik G-6: güvenli oturum çerezi ve kısa "Beni hatırla" (Geliştirici 1):** `APP_URL` https ise oturum çerezi varsayılan olarak `Secure`
  (`SESSION_SECURE_COOKIE` ile değiştirilebilir); "Beni hatırla" çerezi ~400 gün yerine 12 saat (`AUTH_REMEMBER_MINUTES`, bir vardiya).
  docs/27, docs/15. (M.U)
- **Güvenlik G-5: web API anahtarının süresi (Geliştirici 1):** `pms_api_clients.expires_at`; `pms:api-client` yeni anahtarı varsayılan 365 gün
  geçerli açar (`--days=N`, `--days=0` süresiz), süresi dolan anahtar 401 alır, `--list` bitişi gösterir. Var olan anahtarlar süresiz kalır.
  docs/27, docs/11. (M.U)
- **Güvenlik G-4: belge numarası özeti anahtarlı (Geliştirici 1):** kimlik / pasaport numarası arama özeti düz SHA-256 yerine APP_KEY'e bağlı
  HMAC-SHA-256; göç var olan özetleri şifreli numaradan yeniden hesaplar. APP_KEY değişirse `php artisan pms:rehash-documents`. docs/27,
  docs/03. (M.U)
- **Güvenlik G-3: tarama kutusunda MRZ şifreli (Geliştirici 1):** okunan MRZ (belge no, ad, doğum tarihi) `pms_scan_inbox.mrz`'de APP_KEY ile
  şifreli tutulur; göç sütunu metne çevirip eski kayıtları şifreler. KVKK anonimleştirmesi profile bağlı taramaların MRZ, tanı metni ve
  önerilerini de siler. docs/27, docs/23. (M.U)
- **Güvenlik G-2: girişte cevap süresi hesabı açığa çıkarmaz (Geliştirici 1):** bilinmeyen, pasif ya da kilitli kullanıcıda da şifre bcrypt ile
  denetlenir (bilinmeyen kullanıcıda sahte özet); yanlış şifreyle aynı sürede aynı mesaj. docs/27. (M.U)
- **Güvenlik G-1: kuyruğa alma giriş izni ister (Geliştirici 1):** Queue Rooms'a alma / çıkarma `reservations.view` yerine
  `reservations.checkin` ister; navigatördeki "Kuyruğa al" ve kuyruk ekranındaki "Çıkar" düğmeleri yetkisize görünmez. docs/27 (güvenlik
  incelemesi) açıldı. (M.U)
- **Testlerde APP_DEBUG=false (Geliştirici 1):** `phpunit.xml` (ve yerel MariaDB test ayarı) hata ayıklama kapalı çalışır; 500 hatasında Laravel
  hata sayfası Blade kaynağını içerdiğinden `assertSee` yanlışlıkla geçebiliyordu. Kapalıyken SQLite ve MariaDB tam takımında hata ayıklamaya
  bağlı kırmızı test çıkmadı; yanlış geçen testler (DepositTest, ProfileDuplicateTest) önceden `assertOk` ile düzeltildi (HATA-126). (M.U)
- **Beraberindeki misafirler (Suite8 Accompanying Guests) (Geliştirici 1):** rezervasyon kartı → Profiller'de beraberindeki misafir listesi;
  var olan kişi profili aranıp eklenir ya da ad, uyruk, doğum tarihi ve kimlikle (numara şifreli) yeni profil açılır; rol beraberinde / çocuk
  ve yaş; çıkarma (emniyet bildirimi varsa engellenir), denetim kaydı. Kimlik ekranda maskeli. Sicil kartında kişinin kimliği, içerideki
  misafirler raporunda ana misafirin yanında görünür; içerideki rezervasyona eklenen kişi girişli sayılır, giriş / çıkış ve geri alınmaları
  kişilerin zamanlarını da günceller. (M.U)
- **Fiyat Sorgulama (Suite8 Rate Query) (Geliştirici 1):** Rezervasyon → Fiyat Sorgulama: geliş, gece, yetişkin, çocuk ve fiyat kategorisi için
  fiyat kodu × oda tipi ızgarası. Hücrede konaklama toplamı (ipucunda gece ortalaması ve kısıtlar), başlıkta tip başına konaklama boyunca en az
  boş oda; kısıtlı hücre kırmızı, boş oda yok ya da kişi fazla ise soluk; fiyatı olmayan kod listelenmez. Hücreye tıklayınca kart tip, kod,
  tarih ve kişilerle dolu açılır. docs/26: misafir mesajları otel kararıyla yapılmayacak, Simphony Akış 2 açılış kapsamı dışında. (M.U)
- **docs/26 — Suite8 uyum kontrolü, ön büro / finans (Geliştirici 1):** rezervasyon, profil, fiyat / paket, kasa, cari ve arayüzlerin
  Suite8 karşılaştırması: düzeltilenler, uyumlu bulunanlar, bilinçli farklar ve koordinatöre büyük işler (fiyat sorgusu, beraberindeki misafirler,
  misafir mesajları, Simphony satış aktarımı, Logo gönderimi). (M.U)
- **Suite8 uyum — rezervasyon kopyalama (Geliştirici 1):** kartta "Kopyala" aynı misafir, oda tipi, fiyat kodu, kişi sayısı, kodlar, firma /
  acenta ve garantiyle yeni kart açar (`/reservations/new?copy={id}`); yeni kartta seçili misafir adıyla görünür (docs/07, docs/26). (M.U)
- **Suite8 uyum — profil istatistiği (Geliştirici 1):** `pms_profile_stats` hiç doldurulmuyordu. Profil özetinde konaklama, gece, oda /
  toplam gelir, iptal, no-show ve ilk / son konaklama rezervasyon ve folyo kayıtlarından anlık hesaplanır (`ProfileStatistics`) (docs/07, docs/26). İzleyen
  commit yalnız içe aktarma sırasını düzeltir (pint). (M.U)
- **Suite8 uyum — "Oda değiştirilmez" (Do Not Move) (Geliştirici 1):** `is_room_locked` alanı vardı ama kullanılmıyordu. Kartta
  işaretlenir; işaretliyken oda Room Rack'ten, oda değişiminden ya da karttan değiştirilemez / kaldırılamaz (docs/07, docs/26). (M.U)
- **Logo düşük (c) — aktarılmış partiyi yeniden üretme gerekçeli (Geliştirici 1):** Logo'ya aktarılmış parti için ekran "önce Logo'da
  fişi ters kayıtla kapatın" uyarısı gösterir, gerekçe zorunlu; gerekçe denetim kaydına yazılır, gerekçesiz istek reddedilir (docs/05). (M.U)
- **Logo düşük (b) — "son 90 gün" iş gününe göre (Geliştirici 1):** eşleme ekranı, eksik eşleme raporu ve
  `block_audit_on_missing_mapping` "son 90 günde kullanılan" kalemleri sunucu saatine göre seçiyordu; artık otelin iş gününe göre (docs/05). (M.U)
- **Logo düşük (a) — fiş açıklaması temiz (Geliştirici 1):** defter satırının açıklamasındaki iç mutabakat anahtarı ("[deposit] …")
  Logo fişine gidiyordu. Anahtar artık satır tablosunda ayrı sütunda (`source_key`, göç `2026_12_24_120000`); mutabakat oradan okur,
  eski partilerde açıklamadaki öneki (docs/05). (M.U)
- **Room Rack dizini test uyumu (Geliştirici 1):** ReservationExtrasTest sırasız "ilk içerideki misafiri" alıyordu; yeni dizinle bugün
  çıkan misafir geliyor ve kalem ücreti yazılmıyordu. Test bu gece kalan misafiri açık sırayla seçer; davranış değişmedi. (M.U)
- **Performans — Room Rack (Geliştirici 1):** yük testinin en yavaş ekranı (p95 1,5 sn) işçileri tutup bütün sayfaların p95'ini
  büyütüyordu. Etkin rezervasyon sorgusu için dizin (göç `2026_12_24_110000`, çevrimiçi, 1553 uyumlu geri alma) ve çubuk döngüsünde tarih
  başına tek ayrıştırma: tek istek ~375 → ~100 ms. 10 kullanıcı / 60 sn p95: ana sayfa 384, kart 367, folyo 360, Room Rack 479 ms
  (önce 1.117 / 850 / 884 / 1.519) (docs/15). (M.U)
- **Performans — kart ve ana sayfa (Geliştirici 1):** kartın uygun oda listesi bütün gece tablosunu tarıyordu (oda tipinin odalarına
  süzülür, yeni oda + gün dizini); ana sayfa doğum günleri profilleri DATE_FORMAT ile tarıyordu (sanal `birth_mmdd` sütunu + dizin).
  Göç `2026_12_24_100000` (çevrimiçi, 1553 kuralına uygun geri alma). QA boyutunda tek istek: ana sayfa ~150 → 57 ms, kart ~115 → 52 ms;
  10 kullanıcıda p95 ana sayfa 1.117 → 873, kart 850 → 759, folyo 884 → 778 ms (docs/15). (M.U)
- **Düşük (e) — pansiyon değişikliği tarih iletisi çevrildi (Geliştirici 1):** `/reservations/{id}/board` ISO dışı ya da ters tarih
  aralığında çerçevenin İngilizce "must match the format Y-m-d" iletisi yerine kullanıcı dilinde ileti verir (alan adı dahil) (docs/14). (M.U)
- **Düşük (d) — SORU-26: aynı dövizle ödeme önce kendi talebine (Geliştirici 1):** TRY ve EUR talebi olan rezervasyonda (1764) EUR
  ödeme son tarihi önce gelen TRY talebine çevrilip EUR talebi açık kalıyordu. Dağıtım iki geçişli: önce her talep kendi dövizindeki
  ödemeyle, sonra eksik kalan artan başka döviz depozitosuyla (docs/22). (M.U)
- **Düşük (c) — cari ekstre yaşlandırması kapanışla tutar (Geliştirici 1):** ekstredeki yaşlandırma özeti eşlenmemiş tahsilatı
  göstermiyor ve iş gününe göre hesaplanıyordu. Artık dönem sonuna göre, eşlenmemiş tahsilat ayrı kova ve toplam satırıyla; toplam
  kapanış bakiyesine eşit (basılan ve e-postayla giden ekstre) (docs/17). (M.U)
- **Düşük (a) düzeltme (Geliştirici 1):** anonimleştirmenin oda listesi iptal edilmiş geceleri saymaz (HATA-102 gece sorgusu
  denetimi). (M.U)
- **Düşük (a) — anonimleştirmede Simphony "oda/SOYAD" (Geliştirici 1):** çek mesajlarındaki "1102/YILMAZ" biçimi tam ad aramasına
  girmediği için kalıyordu. Soyad artık yalnız misafirin kendi rezervasyonlarının odası ve tarih aralığındaki Simphony mesajlarında
  (tam sözcük, ASCII biçimi dahil) maskelenir; başka oda / dönemdeki aynı soyada dokunulmaz (docs/07). (M.U)
- **HATA-129 — Simphony iptali önce misafir payını azaltır (Geliştirici 1):** iptal, hakkı misafirin ödediği kısımdan önce geri
  veriyordu. Suite8 gibi çek bazında: iptal önce aynı çekte misafirin ödediği kısmı azaltır, kalanı hakka döner (400 çek = 300 hak +
  100 misafir; 150 iptal → 100 misafirden, 50 hakka) (docs/03, docs/04). (M.U)
- **HATA-127 — "credit" paket hakkı olan misafir çıkamıyordu (Geliştirici 1):** kullanılmayan hakkın alacağı çıkışın dış işleminde
  yazıldığından bakiye iletisiyle birlikte geri alınıyor, iade edilecek tutar hiç görünmüyordu. Alacak artık (HATA-124 gibi) kasa ve
  blok çıkışında çıkış işleminden önce ve ayrı yazılır; iletide iade tutarı görünür, yeniden deneme çift yazmaz (docs/03). (M.U)
- **Canlıya hazırlık (ops):**
  - Tam yedek: `pms:backup --files`, `storage/app/private`'ı (ekler, kimlik taramaları) da `rs-pms_files_{zaman}.tar.gz` olarak alır.
    Gece 04:15 yedeği artık böyle alınır. Elle almak için `scripts/yedek.sh`.
  - Geri yükleme: `scripts/geri-yukle.sh`. Deneme kipi (`--hedef-db`) canlıya dokunmaz. Felaket kipi (`--canli`) önce şimdiki durumun
    yedeğini alır, siteyi bakım moduna alır, eski dosya klasörünü saklar ve migrate çalıştırır. İki kip de doğrulama tablosu basar
    (sayılar, eksik ek dosyaları).
  - Betiklerde kimlik bilgisi yoktur; bağlantı bilgileri `.env`'den okunur.
  - Aylık geri yükleme denemesi yazıldı.
  - `php artisan pms:health` şunları denetler: zamanlayıcı / kuyruk sinyali, açık arayüz dinleyicileri, gece kapanışı (takılı, yarıda
    kalmış, hata vermiş ya da sabah hâlâ açık iş günü), disk, son yedek ve ikinci kopya, tarama paylaşımının bağlı olması. HATA'da
    çıkış kodu 1, `--json` destekler.
  - Yeni ayar `night_audit.health_due_hour`, Varsayılan (Suite8): 6.
  - Arka plan servisleri ekranı ile `pms:health` aynı servis listesini kullanır.
  - docs/15 §15.6, §15.11, §15.12. (M.U)
- **Gece kapanışı otel ölçeğinde (performans):** yeni geliştirme aracı `php artisan pms:seed-volume`: 300 oda, 250 konaklayan misafir
  ve bir yıllık geçmiş yazar (folyo kayıtları, istatistik, A/R); canlıda (`APP_ENV=production`) çalışmaz. Ölçüm (MariaDB, 219 bin folyo
  kaydı): gece kapanışı 11,5 → 6,9 sn (sorgu 12.435 → 6.856), rapor paketi 3,5 → 1,4 sn, Kredi limiti raporu 0,90 → 0,06 sn,
  `pms:statistics-backfill` (365 gün) 30,7 → 17,7 sn. Düzeltmeler: kapanış boyunca ayarlar bir kez okunur, kredi limiti tek sorguda,
  Manager gelir sorgusu sadeleşti, boyut istatistiği paketle yazılır, iki yeni çevrimiçi dizin (`pms_postings` defter, durum geçmişi
  gün). Folyo kilidi yalnız checks → advance_date arasında (~3 sn). docs/15 §15.10. (M.U)
- **HATA-128 — iş günü ilerledikten sonra kesilen gece kapanışı:** "İş gününü ilerlet" tek işlem (kat durumu, kapanan / açılan gün, otelin
  tarihi); sonraki işler (biten OOO / OOS, hizmet durumu, MUR / DND, müsaitlik, blok bırakma) yeni, tekrar çalıştırılabilir `new_day` adımı.
  Kesilirse ekran kesilen günü gösterir (takılıysa devralma formu da), çalıştırma / devralma o günün kalan adımlarını sürdürür, yeni günü
  kapatmaz (Suite8). Yeni günün folyo kayıtları açık kalır; IFC8 log yolunda bekleyen çekler yalnız şimdiki günü kapatan kapanışı bekler.
  docs/04, docs/07, docs/25. (M.U)
- **Düşük b — yevmiye Kaynak sütunu:** çıkışta yazılan (`check_out`) ve paket harcama hakkı (`allowance`) kayıtları da çevrilir
  (Çıkış / Paket harcama hakkı); ham anahtar görünmez. docs/10. (M.U)
- **Turndown (Suite8 akşam yatak hazırlığı):** profil ve rezervasyonda "Turndown istiyor" işareti (yeni rezervasyona profilden gelir); Kat
  Hizmetleri ekranında ve telefon ekranında bu akşamın listesi, oda başına "Yapıldı" / "İstemedi" / "Geri al" (iş gününe bağlı, `pms_turndowns`).
  Varsayılan: kapalı; otel `housekeeping.turndown_enabled` ile açar. docs/03, docs/07, docs/25. (M.U)
- **İstatistik boyutları (Suite8 Statistics by …):** gece kapanışı `pms_daily_statistics`'e market, kaynak, fiyat kodu, uyruk, acenta ve şirket
  satırlarını da yazar (oda gecesi, kişi, comp / HU, gelir, geliş / çıkış / no-show / iptal); geçmiş günler `php artisan pms:statistics-backfill`
  ile (yalnız yazılmış gecesi / rezervasyon kaydı olan günler). docs/03. (M.U)
- **Room Rack süzgeçleri (Suite8 Room Plan):** oda tipi ve kata ek olarak kat hizmeti durumu, oda özelliği ve "Yalnız boş" (görünen
  dönemde rezervasyonu ve OOO / OOS'u olmayan odalar); süzgeçler dönem değişince korunur. docs/07, docs/25. (M.U)
- **HATA-126 — depozito isteği olan rezervasyon kartı 500 veriyordu (Geliştirici 1):** HATA-122'de kopya aday listesi için
  `$d['id']` yapılan satırlar depozito isteği döngüsündeydi (satırlar nesne). Depozito döngüsü yine `$d->id`, kopya listesi `$dup`
  kullanır. Testler kartı `assertOk` ile denetler (hata sayfası şablon metnini içerdiği için `assertSee` yanlış geçiyordu) (docs/03). (M.U)
- **SORU-29 test uyumu (Geliştirici 1):** OverbookingTest aynı adla art arda rezervasyon açtığından artık çıkan kopya aday listesini
  "yine de kaydet" ile geçer; davranış değişmedi. (M.U)
- **Düşük (c) — telefon biçimleri eşleşir (Geliştirici 1):** "0555 111 22 33" ile "+905551112233" kopya aramasında, profil
  aramasında ve birleştirmede aynı numara sayılır; yerel numaraya ülke kodu Genel ayarlar → Profil `phone_country_code`'dan
  (Varsayılan 90). Kayıtlı numaraların karşılaştırma biçimi göçle yeniden hesaplanır (`2026_12_23_120000`) (docs/07). (M.U)
- **Düşük (b) — depozito iade sınırı döviz bazında (Geliştirici 1):** TRY iadesi EUR depozitosunu kullanamaz; dövizli iade aynı
  dövizdeki depozito tutarıyla sınırlı. İleti dövizi de gösterir (docs/03). (M.U)
- **Düşük (a) — ön fatura iletisinde yazılan toplam (Geliştirici 1):** "N gece yazıldı (tutar)" iletisi yalnız fiyat toplamını
  gösteriyordu; artık fiyata ek pansiyon ve ek paketler dahil yazılan toplamı gösterir (docs/20 §9). (M.U)
- **SORU-29 — rezervasyonda adla kopya profil adayı (Geliştirici 1):** Varsayılan (Suite8): rezervasyondan soyad + ad yazılan yeni
  misafirde aynı adlı profiller (harf ve Türkçe aksan duyarsız: "OZTURK isil" = "Öztürk Işıl") aday listesinde görünür; engellemez
  ("Yine de kaydet"). Ayar Genel ayarlar → Profil `duplicate_search_name_only` (varsayılan açık) (docs/07). (M.U)
- **HATA-125 — içeride misafiri olan odaya günübirlik (Geliştirici 1):** aynı gün geceleyecek misafir odaya girmişse günübirlik o
  odaya verilmez (HATA-117'deki "aynı gün geliş" istisnası yalnız henüz gelmemiş misafir için) (docs/08). (M.U)
- **HATA-124 (Yüksek) — ödemesiz günübirlik çıkış yapamıyordu (Geliştirici 1):** kasadaki çıkış her şeyi tek işleme sardığı için
  günübirlik oda ücreti iç işlem olarak çıkış reddiyle geri alınıyor, folyo 0,00 görünüp "bakiyesi kapanmamış folyo" deniyordu. Ücret
  artık çıkış işleminden önce ayrı yazılır (kasa ve blok çıkışı), folyoda kalır, iletide ödenecek tutar görünür; yeniden deneme çift
  yazmaz (docs/08). (M.U)
- **Logo aktarımı, PMS tarafı (Geliştirici 1):** Ayarlar → Logo Hesap Eşlemesi (departman kodu, vergi, cari hesap, defter → Logo
  hesabı / masraf merkezi; eksik eşleme raporu). Gece kapanışından sonra günlük partiler (gelir, tahsilat, cari borç, cari tahsilat),
  iş günü + tür başına tek etkin parti; durumlar draft / exported / failed / cancelled, yetkiyle yeniden üretim (eskisi iptal, denetim
  kaydı). Kasa → Logo Aktarımı ekranı: partiler, satırlar, XML indirme (Logo Tiger 3 mahsup fişi; biçim otelin Logo'sunda
  doğrulanacak), REST / LObjects taslağı ("yapılandırılmadı"), gece kapanışıyla mutabakat. Genel Ayarlar → Logo (Varsayılan:
  kapanıştan sonra üret açık, eksik eşlemede kapanışı durdurma kapalı, yöntem XML). Kimlik bilgisi tutulmuyor. Yeni yetkiler
  `setup.logo`, `cashiering.logo`, `cashiering.logo_regenerate`; parti tablosuna toplamlar / aktarım alanları (docs/03, 05,
  eksikler 8). (M.U)
- **Paket harcama hakkı (Suite8 allowance) (Geliştirici 1):** hak elemanı (Ayarlar → Paketler: hak işareti, outlet, kullanılmayan
  kısım) gece kapanışında rezervasyona hak açar; Simphony'den odaya yazılan eşleşen çek netiyle haktan düşer (eksi `allowance`
  kaydı), aşan kısım misafire; çek iptali hakkı geri verir. Kullanılmayan kısım sonraki gece kapanışında / çıkışta otelde kalır
  (Varsayılan (Suite8)) ya da misafire alacak yazılır. Yeni tablo `pms_reservation_allowances` (docs/03, 04, 08). (M.U)
- **Biçim (Geliştirici 1):** OverbookingScenarioTest pint düzeltmesi (import sırası, tam nitelikli adlar); davranış değişmedi. (M.U)
- **KVKK saklama notu (Geliştirici 1):** otel kararı — otomatik silme yok; aylık komut kalır, saklama süresi varsayılan 0 olduğundan
  bir şey yapmaz (docs/15). (M.U)
- **Düşük — A/R ekstresinde alacak Alacak sütununda (Geliştirici 1):** eksi elle borç / kredi (ör. QAR4114 hesabındaki −200) Borç
  sütununda eksi yerine Alacak sütununda pozitif görünür (Suite8); yürüyen bakiye aynı (docs/17). (M.U)
- **Düşük (g) — pansiyon değişikliği yalnız ISO tarih alır (Geliştirici 1):** `POST /reservations/{id}/board` `from` / `to` için
  `Y-m-d` dışındaki biçimleri (ör. 12/10/2026, göreli tarih) reddeder. (M.U)
- **Düşük (d) — geri alınan rezervasyonun iptal numarası (Geliştirici 1):** geri almada `cancellation_number` temizlenir; eski numara
  durum geçmişinde kalır ve kartta gösterilir (docs/22). (M.U)
- **Düşük (c) — geri almada overbooking "yine de" düğmesi (Geliştirici 1):** iptal / no-show geri almada yer yoksa ileti "aşağıdan
  onaylayın" diyordu ama düğme yoktu; artık `reservations.overbooking` yetkilisine "Yine de kaydet" çıkar (ceza kararı korunur),
  yetkisiz kullanıcıya çıkmaz. (M.U)
- **Düşük (b) — "Son vardiyalarım" farkı döviz döviz (Geliştirici 1):** fark sütunu dövizleri ve mutlak değerleri toplamıyordu; artık
  her döviz için kendi farkı işaretiyle gösterilir (ör. "5,00 EUR · -10,00 TRY"). (M.U)
- **Düşük (a) — kör sayım reddi ekranda (Geliştirici 1):** kasa kapanışında boş bırakılan nakit satırı için ret iletisi artık formun
  üstünde görünür (önce yalnız alan kırmızı oluyordu). (M.U)
- **SORU-27 — KVKK anonimleştirme yetkisi ve arayüz kayıtları (Geliştirici 1):** yeni yetki `profiles.anonymize` (SUP, IT1); düğme ve
  istek yalnız bu yetkiyle. Anonimleştirme santral mesajlarındaki (FIAS GN), Simphony mesajlarındaki, giden olay / webhook ve aktarım
  hatası kayıtlarındaki misafir adını da siler. Etkisiz "Store private data" işareti formdan kaldırıldı (otel kararı: otomatik silme yok;
  saklama süresi varsayılan kapalı) (docs/07). (M.U)
- **SORU-26 — dövizle alınan depozito isteğe sayılır (Geliştirici 1):** TL depozito isteği EUR ödemeyle (ödeme kuruyla), EUR isteği TL
  ödemeyle (günün folyo kuruyla) karşılanabilir; önce aynı dövizdeki ödeme kullanılır. Genel ayarlar → Billing
  `deposit_request_same_currency_only` (Varsayılan (Suite8) kapalı) açılırsa yalnız aynı döviz (docs/22). (M.U)
- **HATA-119 — iptal edilen günübirlik geri alınabilir (Geliştirici 1):** Reinstate çıkış = giriş olan günübirliği "tarih geçmiş"
  sayıp reddediyordu; artık giriş günü geçmemiş günübirlik geri alınır, geçmişse reddedilir (docs/08). (M.U)
- **HATA-121 — döviz faturada satırlar kendi döviz tutarıyla (Geliştirici 1):** EUR basılan faturada EUR yazılmış kayıt (ör. 100 EUR gece)
  fatura günü kuruyla yeniden çevrilmez, kendi tutarıyla görünür (folyo basımı gibi); döviz toplamı satırların toplamı. Kur farkı (550)
  faturaya girmez, folyoda kalır; "Ödenen" kur farkı düşülerek yazılır (Varsayılan (Suite8)) (docs/20 §13). (M.U)
- **HATA-117 düzeltmesi — günübirlik uyarısı doğrulama metnini ezmiyordu (Geliştirici 1):** yeni uyarı anahtarı `err.day_use_shared_room`
  oldu (önceden `err.day_use_same_day` iki kez tanımlıydı; günübirlik tarih hatası uyarı metniyle görünüyordu). `pms:lang-check` artık
  aynı dosyada aynı düzeyde tekrarlanan anahtarları da bulur ve hata verir; bulunan eski tekrar (`menu.accounts_receivable`) kaldırıldı,
  görünen metin değişmedi (docs/07). (M.U)
- **HATA-123 — bekleme listesi kullanılabilir (Geliştirici 1):** kartta "Bekleme listesi" ile envanter düşmeyen, odasız rezervasyon
  alınır; navigatörde "Bekleme listesinden kesinleştir" (Alt+W) müsaitliği denetleyerek kesinleştirir (docs/08). (M.U)
- **HATA-122 — profil kopya araması (Geliştirici 1):** yeni ya da düzenlenen profil ve rezervasyondan açılan yeni misafir kaydedilmeden önce
  belge no, ad + doğum tarihi ve e-posta / telefonla benzer profiller aranır; "Var olanı kullan" ya da "Yine de kaydet". Genel ayarlardaki
  `duplicate_search` ve `check_duplicates_after_edit` artık uygulanır (docs/07). (M.U)
- **HATA-117 — günübirlik oda çakışması iki yönde denetlenir (Geliştirici 1):** konaklamanın ortasına aynı odaya günübirlik atanamaz;
  günübirlik günü aynı odaya geceleyecek misafir uyarıyla kabul edilir (Rezervasyon seçenekleri → "Günübirlik odaya aynı gün ...",
  Varsayılan (Suite8) açık) (docs/08). (M.U)
- **HATA-118 — geri almada ceza sorulur, ceza iki kez yazılmaz (Geliştirici 1):** cezalı iptal / no-show rezervasyon geri alınırken
  "cezayı geri al" (varsayılan evet, neden zorunlu, kasa düzeltme yetkisi) sorulur; geçerli cezası olan rezervasyona yeniden iptalde ya da
  no-show'da ikinci ceza yazılmaz (docs/22). (M.U)
- **HATA-120 — depozito iadesi tutulan depozitoyu aşamaz (Geliştirici 1):** depozito koduyla iade folyonun depozito bakiyesiyle
  sınırlı; fazlası iletiyle reddedilir (docs/03 depozito defteri). (M.U)
- **HATA-116 — günübirlik çıkışta oda ücreti kaybolmaz (Geliştirici 1):** günübirlik rezervasyonun oda (ve paket) ücreti çıkışta
  yazılır, ön faturası geri alınmaz; gece kapanışı istatistiğinde oda gelirine ve günübirlik odaya (`rooms_day_use`) sayılır (docs/08). (M.U)
- **Türetilmiş fiyat kodu üst kodun kısıtlamalarını miras alır (Geliştirici 1, test bulgusu):** üst kodun kapalı / CTA / CTD /
  gece sınırı günleri türetilmiş koda da uygulanır; türetilmiş kodun o güne kendi kısıtlaması girilmişse o geçerlidir (docs/21 §2). (M.U)
- **HATA-115 — paket yazma ritmi ve ek paketler (Geliştirici 1):** gece kapanışı paketi ritmine göre yazar (her gece / geliş gecesi /
  son gece / bir kez); fiyata dahil olmayan pansiyon ritim gecesinde ayrıca ücretlendirilir; rezervasyon kartının Packages sekmesinden
  ek paket (adet, tarih aralığı, isteğe bağlı elle tutar) eklenir ve kaldırılır. Allowance (harcama hakkı) ayrı iş olarak bırakıldı
  (docs/03 pms_packages). (M.U)
- **HATA-114 — odası başkasına ayrılmış gecelere uzatma reddedilir (Geliştirici 1):** içerideki (ön faturalı ya da değil) ve odası
  atanmış rezervasyonun yeni gecelerinde oda başka rezervasyondaysa tarih değişikliği (kart, elle fiyatlı kart, tarih değiştirme)
  iletiyle reddedilir; iki rezervasyon aynı odayı tutmaz (docs/03 pms_reservation_nights). (M.U)
- **Gece kapanışının OOO / OOS bitiş kaydı (test turu düşük a):** süresi biten arızanın dönüş durumu ve hizmet durumu oda durum geçmişine
  kaynak `night_audit` ile yazılır (önceden `manual`). docs/07. (M.U)
- **SORU-28 — takılı gece kapanışında iş günü kilitli:** Varsayılan (Suite8): takılı ("running", sinyalsiz) kapanış da folyo kayıtlarını
  reddeder (Simphony / santral aynı yeniden denenir cevabı); `night_audit.stale_allows_postings` açıksa kayıt alınır. Sürdürülen
  kapanış gelir ve istatistik adımını her zaman yeniden hesaplar: aradaki kayıt istatistiğe girer. docs/07, docs/25. (M.U)
- **0 tutarlı oda satırı yazılmaz (test turu düşük 2):** gece kapanışı 0 fiyatlı ya da tamamı pansiyon payı olan gecede 0,00 oda satırı
  yazmaz (pansiyon satırları yazılır). Varsayılan (Suite8): yazılmaz; Genel Ayarlar → Gece kapanışı → "0 tutarlı oda ücretleri de
  yazılsın" (`post_zero_room_charges`, önceden kullanılmıyordu) açıksa yazılır. docs/07, docs/25. (M.U)
- **Yevmiye "Kaynak" sütunu çevrilir (test turu düşük f):** Posting Journal ve gece kapanışı paketinde kaynak ham anahtar (`cancellation_penalty`,
  `check_in`, `advance_bill`, `night_audit` …) yerine dil dosyasından yazılır (tr / en `pms.reports.posting_sources`). docs/10. (M.U)
- **Manager Report günübirlik satırı (test turu düşük e):** "Günübirlik oda" ve "bunun günübirlik oda geliri" satırları; günübirlik geliri oda
  gelirinde ve RevPAR'da kalır, ADR'den çıkarılır (Suite8: day use ayrı, ADR odasına girmez) — önceden ADR şişiyordu. docs/10. (M.U)
- **HATA-123 — gelişi geçen bekleme listesi (gece kapanışı):** no-show adımı gelişi geçmiş `waitlist` rezervasyonlarını "Waitlist expired"
  (iptal sebebi `WLX`, yoksa oluşturulur) ile cezasız iptal eder ve adım sonucunda / ekranda listeler. Varsayılan (Suite8): açık;
  Genel Ayarlar → Gece kapanışı → `cancel_expired_waitlist`. docs/07, docs/25. (M.U)
- **IFC8 log yolu: gece kapanışında bekleyen çek sonra yazılır:** "Folyoya da yaz" açıkken kapanış sürerken gelen çek
  (`not_posted:night_audit_running`) isteğiyle saklanır, kapanış bitince sonraki okumada folyoya bir kez yazılır (önceden elle işlenmesi
  gerekiyordu). docs/04 §4.7, docs/25. (M.U)
- **Gece kapanışı arayüzlere NS / NE gönderir (Suite8 / IFC8):** kapanış "running" olurken santral / TV kuyruğuna FIAS `NS` (Night Audit
  Start), "running"den çıkınca (tamamlandı, kontrolde durdu ya da hata) `NE` yazılır; arada gelen ücret yine `AS=NA` ile geri çevrilir
  (HATA-106). Genel Ayarlar → Gece kapanışı → `interface_signal`: Varsayılan (Suite8) `declared` — yalnız LR ile NS / NE isteyen arayüze;
  `always` her etkin arayüze, `off` kapalı. docs/16, docs/07. (M.U)
- **Folyo ekranında Ön fatura düğmesi kesilmez (Geliştirici 1, test turu 3 düşük c):** dar yan panelde uzun etiket satır kaydırır. (M.U)
- **Blok ekranında son tarihler, attrition ve gece fiyatı (Geliştirici 1, test turu 3 düşük b):** blok formunda isim listesi ve
  depozito son tarihi, attrition %; gece gece kotada gece fiyatı — üyenin gecesi fiyat kodu yerine bu fiyatla yazılır (docs/03). (M.U)
- **Opsiyondan sonra iptal edilen blok üyesinin odası otele döner (Geliştirici 1, test turu 3 düşük a):** bırakılmış gecelerde
  boşalan oda bloğa değil genel müsaitliğe geçer (docs/03 blok kuralları). (M.U)
- **SORU-24 kararı — blok bırakma günü gece gece (Geliştirici 1):** Varsayılan (Suite8): her gece o geceye N gün kalınca bırakılır
  (mevcut davranış); bütün bloğun bırakılması opsiyon tarihiyle. Belgelendi, ayar eklenmedi (docs/03 blok kuralları). (M.U)
- **HATA-113 — gelen yönlendirmesi olan misafirin çıkışında uyarı (Geliştirici 1):** başka açık rezervasyonun harcamaları bu
  misafire yönlendiriliyorsa check-out (tekli ve blok toplu) önce uyarır: kaynak oda, ad, onay no ve çıkıştan sonra harcamaların
  kaynağın kendi folyosunda kalacağı (docs/24 §1). (M.U)
- **HATA-108 — alınmış üyesi olan oda tipi bloktan çıkarılamaz (Geliştirici 1):** blok düzenlemede üyesi olan tipin kotası artık
  sessizce silinmez, kayıt iletiyle reddedilir (docs/03 blok kuralları). (M.U)
- **EKSIK-111 — cari alacak sonraki faturaya uygulanır (Geliştirici 1):** açık alacak satırı (eksi elle borç / aktarım) "Alacağı
  uygula" ile işaretli ya da en eski açık faturaya uygulanır, geri alınabilir (`pms_ar_allocations.credit_ar_invoice_id`); geçmiş
  tarihli yaşlandırma uygulamayı tarihiyle sayar. Dağıtılmamış tahsilat sonraki faturaya dağıtılır. Hatırlatma mektubu alacakları,
  dağıtılmamış tahsilatları ve net ödenecek tutarı gösterir (docs/17 madde 10). (M.U)
- **HATA-110 — eksi elle cari kayıt her yerde sayılır (Geliştirici 1):** cari bakiye tek kaynaktan (satır tutarları − tahsilatlar,
  ekstreyle aynı); yaşlandırma durumdan bağımsız açık tutarla. Eski "paid" durumlu eksi elle borç da liste, bakiye, yaşlandırma ve
  kredi limiti denetiminde ekstreyle aynı sonucu verir (docs/17). (M.U)
- **HATA-109 — blok kesinleşince üyeler de kesinleşir (Geliştirici 1):** blok tentative → definite olunca önceden alınmış kesin
  olmayan üyeler confirmed olur (durum geçmişiyle), envanter yenilenir; mevcut kesin blokların üyeleri veri göçüyle düzeltilir
  (docs/03 blok kuralları). (M.U)
- **HATA-107 — blok kotasını aşan değişiklik 500 vermez (Geliştirici 1):** kotayı alınanın altına indirmek, kota doluyken iptal
  edilmiş üyeyi geri almak ve üyenin oda tipini dolu tipe değiştirmek iletiyle reddedilir (Varsayılan (Suite8)). Müsaitlik ve blok
  hesapları alınan > kota olan eski veride MariaDB'de taşmaz (docs/03 blok kuralları). (M.U)
- **Aktarılan indirim kodunu korur (Geliştirici 1, test turu 2 L1):** indirim (rebate) kaydı aktarılınca hedefteki kopya
  `rebate_code_id` ve notu (ücretsiz adet) taşır (docs/20 §5). (M.U)
- **Kasa kapanış iletisi rapor sayfasında (Geliştirici 1, test turu 1 düşük b):** vardiya kapanınca açılan kasa raporunun araç
  çubuğunda "Vardiya kapandı." görünür; yazdırmaya girmez (docs/24 §5). (M.U)
- **Ön faturadan sonra kişi / fiyat değişikliği uyarısı (Geliştirici 1, test turu 1 düşük a):** ön faturalı gece varken kartta kişi
  sayısı, fiyat kodu, oda tipi ya da elle fiyat değişirse yazılmış geceler değişmez; kayıt iletisi "N gece ön faturalı; tutar
  değişmedi, gerekirse düzeltme yapın" der (docs/20 §9). (M.U)
- **EKSIK-105 — günübirlik rezervasyon ekrandan (Geliştirici 1):** rezervasyon kartında ve yeni rezervasyonda "Günübirlik" (Suite8 day
  use): çıkış = giriş, 0 gece, tek günlük fiyat fiyat kodundan ya da elle; tarih / fiyat değişikliği kartta. İşaretsiz aynı gün çıkış
  anlaşılır iletiyle reddedilir. Günübirlik oda gece envanterinden düşmez (raporlardaki gibi) (docs/08). (M.U)
- **Fidelio uyumlu görünüm geri alınan geceleri vermez (Geliştirici 1, HATA-102 devamı):** `pro_isv_reservationinfo` etkin
  rezervasyonun kısaltmayla geri alınan (cancelled) gecelerini dışlar; iptal / no-show rezervasyon değişmez (docs/03 §3.3). (M.U)
- **HATA-103 — Multiboard pansiyon değişikliği fiyata dahil payı yeniler (Geliştirici 1):** yazılmamış gecede pansiyon değeri ve fiyata
  dahil pay yeni pansiyonla hesaplanır; gece fiyatı yeni payın altına inemez (docs/22). (M.U)
- **Kat Hizmetleri MUR / DND düğmeleri (QA low):** yan paneldeki MUR, DND ve kaldır düğmelerinde uzun metin (ör. "Rahatsız etmeyin (DND)")
  kesilmiyor; satır kaydırır, kısayol (Alt+M / D / K) görünür kalır, üzerine gelince tam ad. (M.U)
- **L2 — günlük istatistik sütunları:** gece kapanışı `walk_ins`, `cancellations`, `rooms_day_use`, `rooms_sold_tentative`,
  `blocks_definite` / `blocks_tentative`, `room_revenue_gross` / `total_revenue_gross`, telefon ve all-inclusive gelirlerini de doldurur
  (önceden hep 0). docs/03. (M.U)
- **SORU-22 — no-show cezası yalnız garantiliye:** gece kapanışı politika cezasını yalnız garantili rezervasyon tipine yazar
  (Varsayılan (Suite8)); `billing.no_show_penalty_non_guaranteed` açılırsa garantisizlere de. Adım sonucunda `penalty_not_guaranteed`. docs/22. (M.U)
- **SORU-23 — gece kapanışında MUR / DND:** Genel Ayarlar'a Kat Hizmetleri sekmesi; "Gece kapanışı MUR / DND işaretlerini kaldırır"
  (`housekeeping.night_audit_reset_dnd_mur`). Varsayılan (Suite8): kapalı, işaretler kalır; açıkken iş günü ilerlerken kalkar (neden
  `night_audit`, adım sonucunda `service_flags_reset`). docs/07. (M.U)
- **HATA-104 — OOO / OOS süresi bitince dönüş durumu:** bitiş tarihine gelen, elle kaldırılmamış OOO / OOS gece kapanışında
  (iş günü ilerlerken) kapanır ve oda kayıttaki "Sonraki durum"u alır (oda durum geçmişine yazılır); önceden yalnız hizmet durumu
  düzeliyordu. Kapanış adım sonucunda `outages_expired`. docs/07. (M.U)
- **HATA-112 — takılı gece kapanışı:** kapanış sunucu / PID / son sinyal (`heartbeat_at`) kaydeder; süreci ölmüş ya da
  `night_audit.stale_minutes` (varsayılan 10) dakikadır sinyalsiz "running" kapanış takılı sayılır: kayıtlar açılır, ekranda
  `night_audit.override` yetkisine gerekçeli **Devral ve sürdür** (eski kilit kaldırılır, denetim kaydı `night_audit_takeover`, bitmemiş
  adımdan sürer). Bir saatlik kilit beklemesi ve "zaten çalışıyor" kilitlenmesi biter. docs/07, docs/03. (M.U)
- **HATA-106 — gece kapanışı sırasında kayıt:** o gün için kapanış çalışırken folyo kaydı geri çevrilir (`NightAuditRunningException`,
  ekranda "gece kapanışı çalışıyor" iletisi); kapanış otel satırını yazma kilidiyle "running" yapar, kayıtlar paylaşımlı kilitle okur:
  arada kayıt kaçıp gelir hesaplandıktan sonra eski tarihe düşmez. Simphony `N D "Gece kapanisi, tekrar deneyin"`, santral FIAS `AS=NA`;
  tekrarı yeniden değerlendirilir. Hata alan kapanış artık "running" kalmaz (`failed`, adım hatasıyla). docs/07, docs/04, docs/16. (M.U)
- **HATA-102, HATA-101 — ön faturadan sonra kısaltma / uzatma (Geliştirici 1):** kısaltmada geri alınan (iptal) geceler artık satılmış
  sayılmaz, odayı bloke etmez (müsaitlik, oda ataması, raporlar, ceza, onay mektubu, kart); geri alınırken oda boşaltılır, geçiş eski
  veride odaları boşaltıp envanteri yeniden hesaplar. Gece satırı sorgularını denetleyen statik test. Mali kaydı bağlı gece yeniden
  kurulurken silinmez, iptal edilir: kısalt → uzat ve çıkış geri alma sonrası kart 500 vermez (docs/20 §9). (M.U)
- **Paid-out dövizde, paid-out makbuzu, kör kasa kapanışı (Geliştirici 1, docs/24 §3, §5):** paid-out kodunda döviz seçilir (günün
  nakit kuruyla çevrilir, döviz tutarı ve kur saklanır, kasada o dövizin nakit satırından düşer); paid-out makbuzu basılır ("Print petty
  cash receipt" açıkken kayıttan sonra bağlantı). Global ayarlar → Billing "Kör kasa kapanışı" (varsayılan kapalı): kasiyer sistem
  tutarlarını görmez, nakit satırlarını girmek zorunda. (M.U)
- **Döviz folyo / fatura basımı ve kur farkı — Suite8 folio currency / Exchange Difference (Geliştirici 1, docs/24 §1, §4):** döviz
  fiyatlı gece, gece kapanışında günün fiyat kodu kuruyla çevrilir, döviz tutarı ve kur kayda yazılır (kur yoksa kapanış oda ücretinden
  önce durur). Dövizle ödeme folyonun döviz bakiyesini kapatıp TL farkı bırakırsa kur farkı (kod 550, `exchange_difference`) otomatik
  yazılır. Folyo ve fatura dövizde basılır; fatura kesildiği günün kurunu saklar ve basımda yazar (docs/20 §13). (M.U)
- **A/R: hesaplar arası aktarım, silme (write-off), dağıtımı geri alma, dağıtım tarihi (Geliştirici 1, docs/24 §6):** işaretli
  faturaların açık tutarı başka cari hesaba aktarılır (kaynakta transfer_out, hedefte aynı vadeyle transfer_in); ayrı yetkiyle
  (`cashiering.ar_write_off`) neden kodlu silme; dağıtım geri alınıp yeniden dağıtılır. Dağıtım / geri alma iş günü tutulur, geçmiş
  tarihli yaşlandırma tam (eski dağıtımlar göçle). Trial Balance'ta silinen ayrı satır (docs/17 §6–9). (M.U)
- **Depozito defteri ve Fatura listesi raporları — Suite8 Deposit Ledger / Invoice Journal (Geliştirici 1, docs/24 §11):** Raporlar →
  Kasa / Finans: rezervasyon bazında alınan / aktarılan / bakiye depozito listesi (toplamı Trial Balance ile aynı) ve dönemde kesilen
  faturalar ile iade faturaları; ikisi de gece kapanışı paketinde (docs/10 FI11, FI12). (M.U)
- **Defter bakiyeleri bir kez migration ile yeniden hesaplanır (Geliştirici 1, müdür isteği):** `2026_12_21_190000_ledger_balances_backfill`
  `pms:ledger-backfill --overwrite` çağırır (boş veritabanında hiçbir şey yapmaz, ilerleme log'a yazılır, geri alma yok); canlıda elle
  çalıştırma adımı gerekmez. (M.U)
- **Defter bakiyeleri: depozito ve cari (A/R) de, Trial Balance kayıtlı bakiyeyle, geçmiş günler için backfill (Geliştirici 1, docs/24 §12):**
  gece kapanışı misafir, depozito ve cari defterinin gün bakiyesini (açılış, borç, alacak, kapanış) `pms_ledger_balances`'e yazar
  (`LedgerBalanceService`). Trial Balance kapanmış günde açılış / kapanışı oradan alır, kayıtlarla tutmazsa fark satırı gösterir.
  `php artisan pms:ledger-backfill` eksik günleri doldurur, `--overwrite` yeniden hesaplar (docs/10 FI9). (M.U)
- **Fidelio fiyat aktarımı türetilmiş kodları bağlar (Geliştirici 1, docs/24 §7):** `pms:import-fidelio-rates` gece fiyatlarından
  türetilmiş kod önerir (`--suggest-derived`: sabit yüzde / tutar farkı), elle (`--derive=27NRF:27BAR:-10%`) ya da önerilerle
  (`--derive-suggested`) türetilen koda üst kod, yüzde / tutar ve yuvarlamayı yazar; türetilen kodun kendi tutarı yazılmaz, döngü ve
  farklı para birimi reddedilir (docs/06 §6.5). (M.U)
- **Kısmi düzeltme — Suite8 Adjust ve Düzeltmeler raporu (Geliştirici 1, docs/24 §2):** kasada seçili harcama / paid-out kaydının bir
  kısmı aynı kod ve vergi oranıyla düzeltilir; neden kodu zorunlu (kod tablosu kategori Düzeltme, varsayılan kodlar açılır), ayrı yetki
  `cashiering.adjust`, toplam aslını aşamaz, denetim kaydı `posting_adjusted`. Ters kayda da neden seçilebilir. Yeni rapor Düzeltmeler
  (Adjustment Report), gece kapanışı paketinde (docs/20 §12, docs/10 FI10). (M.U)
- **Kayıt bölme — Suite8 Split (Geliştirici 1, docs/24 §2):** kasada seçili harcama / paid-out kaydı tutar, yüzde ya da adetle ikiye
  bölünür; aynı kod ve vergi oranı, tutar / net / vergi satırları toplamı aslına eşit, bağlı indirim de oranla bölünür. Faturalı kayıt
  bölünmez; denetim kaydı `posting_split` (docs/20 §11). (M.U)
- **Aktarım: başka oda / onay no / finansal hesap, FA'dan aktarım, çoklu seçim (Geliştirici 1, docs/24 §2):** kasada Transfer seçili satırla
  birlikte işaretlenen kayıtları aynı rezervasyonun penceresine ya da oda no, onay no veya FA no ile başka hesaba aktarır; FA ekranından da
  aktarılır. İndirim taşıma ve kredi limiti uyarısı korunur; denetim kaydı `postings_transferred` (docs/20 §10). (M.U)
- **Tarama tanı metni MRZ satırlarını gösterir (Geliştirici 1, tester low):** "MRZ bulunamadı" / "kontrol hanesi tutmuyor" taramada
  saklanan OCR alıntısı belgenin başlığı yerine `<` içeren satırları (MRZ adayları) öncelikli alır, yoksa ilk 3 satır; maskeleme aynı (docs/23). (M.U)
- **Suite8 uyum kontrolü (finans/rezervasyon) — docs/24 (Geliştirici 1):** folyo / fatura, split / transfer, paid-out / iade, döviz,
  kasa kapanışı, A/R yaşlandırma / ekstre, türetilmiş fiyat, grup ana hesabı, city ledger ve Suite8 standart rapor listesi karşılaştırıldı;
  küçük eksikler ayrı commit'lerle düzeltildi, büyükler listelendi. docs/08'de kodda olmayan split ve kur farkı ✅ işaretleri düzeltildi. (M.U)
- **Pazar segmenti / kaynak istatistiği raporu — Suite8 Statistics by Market / Source (Geliştirici 1, uyum kontrolü):** Raporlar →
  Fiyat: segment ve kaynak koduna göre rezervasyon, oda gecesi, pay, kişi, gelir, ortalama fiyat (docs/10 RT10). (M.U)
- **Defter dengesi raporu — Suite8 Trial Balance (Geliştirici 1, uyum kontrolü):** Raporlar → Kasa / Finans: günün misafir, depozito
  ve cari defteri (açılış + hareketler = kapanış, kalemleriyle); iş gününde folyo bakiyeleriyle kontrol satırı. Gece kapanışı paketine
  girer (docs/10 FI9). (M.U)
- **Cari yaşlandırma geçmiş tarihe göre; eksi elle borç bakiyede (Geliştirici 1, uyum kontrolü):** Raporlar → Cari yaşlandırma'da iş
  gününden önceki tarih o güne kadarki faturalar ve tahsilatlarla hesaplanır (önce bugünkü açık tutarları gösteriyordu). Eksi elle borç
  (alacak düzeltmesi) "ödendi" yazıldığı için bakiye ve yaşlandırmaya girmiyor, ekstreye giriyordu; artık açık kalır, eski satırlar göçle
  düzeltilir (docs/17). (M.U)
- **Paid-out kasa kapanışında nakitten düşer (Geliştirici 1, uyum kontrolü):** paid-out kodu (800) kapanışta kendi eksi satırını
  açıyor, nakit satırını azaltmıyordu; artık tutar nakit ödeme kodunun TL satırından düşer, vardiyanın harcama listesinde
  görünür (Suite8 Paid Outs, docs/19). (M.U)
- **Türetilmiş fiyat kodu ayarı — Suite8 Derived Rates (Geliştirici 1, uyum kontrolü):** fiyat kodu ekranında ana fiyat kodu, türetme
  (yüzde / tutar), değer ve yuvarlama (yok / 1 / 5 / 10). Hesaplayıcı bunu zaten kullanıyordu ama ekrandan girilemiyordu. Döngü (kod kendinden
  türeyen koda bağlanamaz) ve farklı para birimli ana kod reddedilir. (M.U)
- **Kayıt kartı standart metni TR / EN (Geliştirici 1):** ödeme sorumluluğu (firma / acenta ödemezse misafir, kart provizyonu),
  otel kuralları ve kişisel veriler bölümleriyle standart alt metin; her otel için TR "Standart" / EN "Standard" varsayılan şablon
  olarak açılır (Ayarlar → Belge Şablonları'ndan düzenlenir, var olan şablona dokunulmaz); imza yerleri kartta (docs/eksikler). (M.U)
- **Kasada limit reddi boş pencere açmaz; aktarılan ücretsiz indirimde hak geri gelir (Geliştirici 1):** kasa ve hızlı kayıt kredi
  limiti denetimi de yönlendirme penceresini açmadan hesaplar (`routedFolio(..., open: false)`); açılmamış pencere için amir onayı
  rezervasyona yazılır. Ücretsiz adet indirimi aktarıldıktan sonra çevrilirse hak aktarım zincirinin aslından bulunup geri verilir (docs/20). (M.U)
- **Simphony reddedilen çek boş pencere açmaz (Geliştirici 1, tester düşük b):** kredi limiti denetimi yönlendirme hedefi pencereyi
  açmadan hesaplar (`PostingService::routedFolio(..., open: false)`); limit yüzünden reddedilen ya da dryRun'daki çek pencere 2'yi
  açmaz, yalnız kabul edilen çekin kaydı açar. Red denetim kaydında açılmamış pencerenin folio_id'si boş (docs/04). (M.U)
- **Aktarılan indirim bağı (Geliştirici 1, tester düşük a):** harcamayla birlikte taşınan indirimin kopyası `discount_of_id` ile yeni
  harcama kopyasına bağlanır (ayrıca aktarılsa da korunur); kopya çevrilince indirimi de çevrilir (docs/20 §5). (M.U)
- **SORU-21 kredi limiti yok işareti (Geliştirici 1):** rezervasyon ve finansal hesapta `credit_limit_unlimited` işareti (yalnız
  `credit_limit_edit` yetkisiyle); boş limit = varsayılan limit, 0 girilirse "limit yok" işareti sayılır. CreditLimitService sırası:
  işaret varsa limitsiz, yoksa folyo → rezervasyon → varsayılan; Simphony ve rapor aynı kuralı kullanır. Denetim kaydı limit ve
  işareti birlikte yazar. docs/20 §6 ve docs/04'teki "0 = yok" ifadeleri düzeltildi. (M.U)
- **HATA-100 pansiyon payı elle gece fiyatını aşamaz (Geliştirici 1):** kişi / çocuk / oda tipi değişikliği ya da fiyat ayarsız
  Multiboard pansiyon değişikliği elle fiyatlı (gece / sabit / eski PMS) gecede yeni payı gece fiyatının üstüne çıkarıyorsa işlem durur,
  ileti tarih / gece fiyatı / yeni payı listeler; eşitleme etkilenmez (docs/22). (M.U)
- **Hediye çeki 907 kararı ve reinstate testi (Geliştirici 1):** docs/20 §4: satış yükümlülüğü 907 "Voucher sold" varsayılan (Suite8),
  tür bazında Satış kodu ile değiştirilebilir; süresi dolan / iptal / yanan çek karşılığı 907'de kalır, otomatik gelire aktarılmaz.
  İptal edilmiş rezervasyon reinstate edilince gecelerin durumu ve tutarları (elle gece fiyatı dahil) test edildi. (M.U)
- **SORU-19 / 4 ön fatura — Advance Bill (Geliştirici 1, varsayılan Suite8):** kasada içerideki misafirin kalan gecelerinin oda +
  pansiyon ücreti şimdi yazılır (gece kapanışıyla aynı hesap, kaynak `advance_bill`); gece kapanışı bu geceleri tekrar yazmaz. Erken
  çıkışta kalınmayan gecelerin kaydı ters kayıtla çevrilir, faturalanmışsa eksi düzeltme satırı yazılır; gece iptal edilir, uzatmada
  yeniden kullanılır (docs/20 §9). Ayrıca docs/23'te MRZ eğitim verisinin tam indirme adresleri. (M.U)
- **HATA-97 / 98 / 99 tarama kutusu (Geliştirici 1):** tesseract ve ImageMagick tek iş parçacığıyla (`OMP_THREAD_LIMIT=1`; yük altında
  60 sn zaman aşımı yerine ~0,3 sn). MRZ ad satırı kısa okunsa da bulunur (yalnız üst sınır, `<` ile tamamlanır), dolgudaki çöp harfler
  atılır; MRZ eğitim verisi docs/23'te "gerekli", ayarlar sayfası yalnız `eng` varsa uyarır. Öneri skoru: belge no soyad ya da doğumla
  doğrulanırsa 100, doğrulanmazsa en çok 70 ve "ad / doğum tutmadı" uyarısı. Low: geçersiz MRZ'de kimliğe ekle kutusu yerine bilgi;
  MRZ bulunamayan / geçersiz taramada ham OCR'ın ilk satırları maskeli saklanır (`ocr_excerpt`). (M.U)
- **Tester low'ları (Geliştirici 1):** tarama ayarında göreli yol "/ ile başlamalı" iletisini alır (UNC iletisi değil); yol tanımlı
  değilken test / komut `scan_inbox_down` yazmaz (docs/23). Web API'de zaten iptal edilmiş rezervasyon yeniden iptal edilince
  `409 already_cancelled`, ceza tekrar yazılmaz (eşzamanlı istekte de; docs/11). Güvenlik: `/api/*` altında APP_DEBUG açıkken bile
  iz / dosya yolu dönmez, beklenmeyen hata `500 server_error`; `scripts/guncelle.sh` canlıda `APP_DEBUG=true` görürse büyük UYARI
  basar; docs/15 kontrol listesi. (M.U)
- **SORU-19 / 3b promosyonlar (Geliştirici 1, varsayılan Suite8):** Ayarlar → Promosyonlar; yüzde / gece başına tutar / son N gece
  ücretsiz, konaklama ve satış aralığı, en az gece, kullanım sınırı, geçerli fiyat kodları. Rezervasyon kartında seçilir; yalnız fiyat
  kodundan gelen geceler indirilir (pansiyon payının altına inmez), gece başına indirim kaydı tutulur, kullanım sayılır (docs/22). (M.U)
- **SORU-19 / 6 folyo pencere tipleri (Geliştirici 1, varsayılan Suite8):** `pms_window_types` pencere numarası ve ödeyen alır;
  varsayılan 1 Misafir, 2 Şirket, 3 Ekstra, 4 Acente (migration + kurulum verisi). Pencere açılınca tipi bağlanır, ödeyeni tipten gelir
  (şirket / acente yoksa misafir). Ayarlar → Kod tabloları → Pencere tipleri; kasa sekmeleri ve kartta yönlendirme hedefi tip adıyla
  (docs/20 §8). (M.U)
- **Klavye tarayıcı testi kendi gelişini açar (Geliştirici 1):** `tests/browser/keys.cjs` bugün gelen rezervasyon yoksa "↓ + Enter"
  adımından önce bir rezervasyon açar (docs/13). (M.U)
- **Aktarımda kredi limiti uyarısı (Geliştirici 1):** pencere aktarımı hedef hesabı limit üstüne çıkarıyorsa (ya da aşımı büyütüyorsa)
  aktarım yapılır, ekranda uyarı gösterilir (docs/20 §6). (M.U)
- **Aktarımda bağlı indirim harcamayla gider (Geliştirici 1):** pencere / folyo aktarımında harcamanın Rebate indirimi (aynı folyoda,
  çevrilmemiş, faturasız) de hedefe aktarılır; bakiyeli çıkışta hesaba aktarım bu indirimi ikinci kez denemez (docs/20 §5). (M.U)
- **Cari tahsilatta 905 yok (Geliştirici 1):** güvence depozitosundan mahsup kodu (Rezervasyon seçenekleri, varsayılan 905; tür
  `deposit_applied`) cari hesap tahsilat listesinde çıkmaz, gönderilirse sunucu reddeder (docs/17). (M.U)
- **Gün tipi silme (Geliştirici 1):** silinen gün tipinin takvim günleri yalnız o tesiste silinir ve sayılır (denetimdeki gün sayısı). (M.U)
- **HATA-94 kirli odaya giriş onayı (Geliştirici 1):** "uyar" kipinde kirli (dirty / pickup) odaya giriş artık giriş yapıldıktan sonra
  uyarılmaz, önce sorulur. Onay yalnız yeni `reservations.dirty_check_in` yetkisiyle (SUP, IT1, FOM, FOS) olur, yetkisize engellenir.
  Onaylı giriş `dirty_room_check_in` denetimine yazılır. Grup toplu girişi aynı kural: kirli odalı üyeler listelenir ve onayla girilir;
  yetkisizde atlanır ve raporlanır. Eski PMS eşitlemesi etkilenmez (docs/07, docs/12). (M.U)
- **HATA-93 düzeltme: gece kapanışında borç gece fiyatını geçmez (Geliştirici 1):** pay altı gecede oda 0 yazılır ve pansiyon kalemleri
  gece fiyatına oranla küçültülür (kuruş farkı son kaleme); toplam = gece fiyatı. `room_charge_clamped` oranı da yazar (docs/22). (M.U)
- **HATA-93 fiyat pansiyon payının altına inemez (Geliştirici 1):** gece fiyatı sekmesi ve kart elle fiyatı fiyata dahil pansiyon
  payından düşükse kayıt engellenir ("… pansiyon payından (X) düşük olamaz"). Gece kapanışı eksi oda payını 0'a çeker, uyarı loglar ve
  `room_charge_clamped` denetimi yazar (docs/22). (M.U)
- **HATA-90 / SORU-20 Simphony çeki kredi limitini aşarsa reddedilir; çamaşırhane RVC'si (Geliştirici 1):**
  - POS denetimi kasadaki `CreditLimitService` ile aynı: folyo → rezervasyon → varsayılan limit, 0 / boş = limit yok. Satırlar yönlendirme
    hedefine göre denetlenir. Eskiden yalnız rezervasyon limitine bakılıyor, limit 0 her çeki reddediyordu.
  - Ret metni "Kredi limiti asildi", ret kaydı `credit_limit`, denetim `pos_rejected_credit_limit`. Ayar `billing.pos_reject_over_limit`
    (varsayılan açık). IFC8 log karşılaştırması aynı kuralı uygular.
  - Çamaşırhane: RVC 9 / outlet LAUN / 510 (KDV %16) eşlemesi zaten vardı; varsayılan ürünler 5101 Laundry, 5102 Dry cleaning,
    5103 Pressing (Ütü) eklendi (docs/04 §4.4, docs/20 §6). (M.U)
- **HATA-91 kredi limitini yalnız yetkili değiştirir (Geliştirici 1):** rezervasyon kartı ve finansal hesapta kredi limiti yeni
  `cashiering.credit_limit_edit` yetkisiyle (SUP, IT1, FOM, ACC) değişir. Yetkisize alan salt okunur, sunucu değeri yok sayar. 0 = limit
  yok (boşaltılır). Değişiklik `credit_limit_changed` denetim kaydına yazılır (docs/20 §6). (M.U)
- **Gece kapanışı raporları (SORU-18 A1):** *No Show Report* (Ön Büro, tarih süzgeci): gelişi o gün olup no-show olan rezervasyonlar
  (rezervasyon tipi / garanti, acenta / şirket, folyo bakiyesi, oda geliri); gece kapanışı paketinde de saklanır, arşivden kapanan günün
  haliyle açılır. docs/10 FO6. (M.U)
- **Gece kapanışı raporları (A2):** *Pending Arrivals / Departures* (kalan geliş / çıkış): gelmemiş gelişler ve çıkmamış çıkışlar, bakiyeyle;
  gece kapanışında kontroller geçtiği anki haliyle (no-show adımından önce) pakete alınır, arşivde değişmez. docs/10 FO7. (M.U)
- **Gece kapanışı raporları (A3):** *Room & Rate Check*: o geceki fiyatı 0, fiyat kodu olmayan, elle fiyatlı, ücretsiz (comp) ve otel
  kullanımı (HU) geceler (SORU-5 bayrakları); gece kapanışı paketinde. docs/10 FO8. (M.U)
- **Gece kapanışı paketi (A5):** pakete çıkışlar, iptaller / no-show'lar, ertesi günün gelişleri (arşivde rapor tarihi ertesi gün),
  oda durumu ve uyumsuz odalar eklendi; oda durumu ve uyumsuz odalar kontroller geçtiği anki haliyle sabitlenir. docs/10. (M.U)
- **Gece kapanışı ekranı (A6):** önceki bir kapanış tarihle seçilir (geçmiş tablosundaki tarih ya da "Önceki gece kapanışı" kutusu):
  adımları, hataları, atlanan hizmet ücretleri, kontrol uyarıları ve amir gerekçeleri, kapanan günün özeti. docs/07. (M.U)
- **Gece kapanışı raporları (A4):** *Credit Limit Report* (Kasa): kredi limitini aşan açık hesaplar (limitin kaynağı, limit, bakiye, aşım);
  hesap Yazılımcı 1'in `CreditLimitService`'iyle; gece kapanışı paketinde oda ücretleri yazıldıktan sonraki haliyle. docs/10 FI8. (M.U)
- **Oda durum sebepleri (B7):** Ayarlar → Kod tabloları → Oda durum sebepleri (Suite8 Room Status Reasons; OOO / OOS için tek liste,
  Varsayılan (Suite8)). OOO / OOS yalnız etkin oda durum sebebiyle girilir (önce her sebep kodu kabul ediliyordu); "not zorunlu" sebepte not istenir. docs/07. (M.U)
- **Inspected kontrol listesi (B5):** Ayarlar → Kontrol listeleri (oda tipine özel ya da genel; `*` zorunlu adım; P6 tabloları
  `key = inspection`), Kat Hizmetleri → ✓ Kontrol / telefonda "Kontrol (liste)": zorunlu adımlar tamamsa oda Inspected, değilse kayıt
  yazılır oda kalır; son kontroller (`pms_room_inspections`). Rezervasyon seçeneği "Inspected öncesi kontrol listesi": isteğe bağlı
  (Varsayılan (Suite8)) / zorunlu (toplu INS geçen kontrol ister). docs/03 P6, docs/07. (M.U)
- **Bağlantılı odalar (B6):** Ayarlar → Odalar → oda kartında tanım (iki yönlü, `pms_room_connections`); oda listesinde sütun, oda
  planında `⇄`, rezervasyon kartında bağlantılı odalar ve o tarihlerdeki rezervasyonları. docs/07. (M.U)
- **Gece kapanışında no-show cezası:** no-show adımı o günün no-show'ları için `NoShowPenalty::apply` çağırır (kapanışı yapan
  kullanıcıyla; tekrar çalışmada çift ceza yok). Genel Ayarlar → Kasa → `billing.night_audit_no_show_penalty` (Varsayılan (Suite8): açık).
  No Show Report'ta "Ceza" sütunu ve toplamı. docs/22, docs/10 FO6. (M.U)
- **Web API bozuk JSON (QA low):** `Content-Type: application/json` ile gelen ve çözülemeyen (ya da nesne olmayan) gövde artık alan
  hataları (422) yerine `400 {"error": "invalid_json"}` alır (`RejectInvalidJson`, api grubu). docs/11 §11.4. (M.U)
- **OOO / OOS dönüş durumu (Suite8 uyum):** OOO / OOS girişinde "Sonraki durum" (Dirty / Clean / Inspected / Pick Up) seçilir;
  kayıt kaldırılınca oda bu HK durumuna geçer. Varsayılan (Suite8): Dirty. Daha önce alan hiç doldurulmuyordu. Kaldırmada
  `hk_status_changed_at` da yenilenir (pano süresi, denetim kontrol listesi). docs/07. (M.U)
- **Gece kapanışı — günübirlik çıkış (Suite8 uyum):** içerideki günübirlik (day use) misafir "Çıkışı yapılmamış" kontrolüne ve
  Pending Arrivals / Departures raporuna girer; önceden atlanıyor, kapanıştan sonra da içeride kalıyordu. docs/07. (M.U)
- **Room Rack günübirlik (Suite8 uyum):** geliş = çıkış olan günübirlik rezervasyon o günün hücresinde çubuk olarak görünür
  (önceden hiç çizilmiyordu); ipucunda "Day use", sağ kenardan çıkış sürükleme yok. docs/07. (M.U)
- **Parti 7 — QA notları:** (d) Kat Hizmetleri'nde MUR / DND rozeti Room History'ye götürür; orada odanın MUR / DND geçmişi (son 50:
  işaret, kondu / kaldırıldı, neden, kaynak, kullanıcı ya da API istemcisi, zaman). (e) Telefon ekranında DND sekmesi. (f) Web API hataları
  tek biçimde `{error, message[, errors]}`: Laravel'in 422 / 404 / 405 / 429 gövdeleri `/api/*` altında çevrilir (`ApiErrors`), alan
  hataları `{"error": "validation", "message", "errors"}`; MUR / DND ucu da `validation` döner (önceden `invalid`); docs/11 §11.4.
  (g) Uyuşmazlık kontrol notu üstüne yazılmaz: her not değişiklik kaydına düşer, ekranda son not ve "Geçmiş (n)". (M.U)
- **Kimlik / pasaport tarama kutusu (Geliştirici 1):** tarayıcının ağ klasörüne bıraktığı taramalar dakikada bir alınır (`pms:scan-inbox`).
  - MRZ sunucuda okunur (tesseract, pdftoppm, ImageMagick; kontrol haneleri denetlenir). OCR yoksa tarama "okunamadı" olarak elle
    eşleştirmeye düşer.
  - Ayarlar → Tarama klasörü: sunucuda bağlı klasör yolu, "Bağlantıyı test et", otomatik eşleştirme (varsayılan kapalı; MRZ geçerli,
    skor ≥ 95, tek aday). SMB kimlik bilgisi uygulamada tutulmaz.
  - Ön büro → Eşleşmeyen taramalar: öneri, bağla (kimlik eki), yoksay, yeniden oku. sha256 ile tekrar, yazımı bitmemiş dosya, uygun
    olmayan dosya `_rejected` klasörüne. Hiçbir tarama silinmez.
  - Klasör erişilemezse ekranlarda, profil kimlik alanında ve ana sayfada "Ağ yolu hatalı"; log ve denetim durum değişince.
    Profil kimlik alanında "Veri yok" ayrı görünür (docs/23, docs/15). (M.U)
- **HATA-96 iptal edilmiş rezervasyonun depozito talebi yeniden açılıyordu (Geliştirici 1):** iptal / no-show / çıkış yapmış
  rezervasyonların bekleyen talepleri migration ile kapatıldı (ödenen kısmı olan o tutarla "ödendi", olmayan iptal). Rezervasyonun kalanı
  0, vadesi boş. `DepositService` yeniden hesaplaması da bu rezervasyonlarda talebi yeniden açmaz (docs/22). (M.U)
- **Ekler migration'ı MariaDB'de geri alınamıyordu (Geliştirici 1):** `2026_12_20_150000_attachments_security` down() önce ayrı
  `property_id` dizini ekler, sonra (property_id, category) dizinini düşürür; MariaDB'de bu dizin yabancı anahtarın tek dizini olmuştu
  (SQLSTATE 1553). MariaDB'de geri alma testi geçti. (M.U)
- **HATA-95 kart elle fiyatında yetki ve neden (Geliştirici 1):** "Gece başı elle fiyat" yalnız `reservations.rate_override` yetkisiyle ve
  zorunlu neden koduyla girilir.
  - Yetkisi olmayana alan görünmez. Sunucu yetkisiz değeri reddeder; değer tutarı değiştirmiyorsa sessizce yok sayar.
  - Geceler kart kaynaklı olur ve kart nedeni her geceye yazılır. Denetim kaydı `manual_price_set` (eski / yeni). Fiyat sınırı geçerli.
  - Gecelerde yeni `override_source` sütunu (card / night / board / fixed / legacy). Sabit fiyat uzatması nedene değil kaynağa bakar.
    Eski nedenli kayıtlar `night`, nedensiz kayıtlar `legacy` olarak doldurulur (docs/03, docs/22). (M.U)
- **HATA-92 tek gecenin elle fiyatı bütün konaklamaya yayılıyordu (Geliştirici 1):** tarih değişikliğinde yalnız elle değiştirilmiş gece
  korunur; diğer ve yeni geceler fiyat kodundan gelir (3 × 2.500, orta gece 1.000, 1 gece uzatma = 8.500).
  - Sabit fiyat uzatması (SORU-2) yalnız bütün konaklama elle / sabit fiyatlıysa olur; gece bazlı neden kodlu değişiklik tetiklemez.
  - Eski konaklama geceleri silinmeden önce okunur; eski geceler "yeni gece" sayılıp sabit fiyat almaz.
  - Tespit: `pms:check-night-overrides --dry-run` şüpheli geceleri listeler, kayıt değiştirmez (docs/22). (M.U)
- **B4 minibar girişi (Geliştirici 1):** kat hizmetlerinde (masaüstü ve telefon) oda oda minibar tüketimi.
  - Ürünler Kod tabloları → Ürünler (minibar) ekranından tanımlanır; ücret ürünün departman koduyla, fiyat × adet yazılır.
  - Santral aynı gün aynı ürünü yazdıysa onay istenir. Aynı form iki kez gönderilirse tek kayıt atılır.
  - Bugün çıkış yapmış odada ücret misafir adına açılan geç ücret (passer-by) hesabına gider; rezervasyon yeniden açılmaz.
  - Yetki `housekeeping.minibar` (docs/20 §7). (M.U)
- **Web API iptalinde politika cezası (Geliştirici 1):** `POST /api/v1/reservations/{onay no}/cancel` iptal politikası cezasını
  hesaplar ve her zaman 1. pencereye yazar (kayıt notu "via api", denetimde `via: api`). Yanıtta `penalty_amount` ve `penalty_currency`
  döner. Ceza yazılamazsa iptal de geri alınır (docs/11, docs/22). (M.U)
- **Ekler hiçbir zaman otomatik silinmez (otel kararı, Geliştirici 1):** `pms:purge-attachments` komutu, gece planı ve "Kimlik eki
  saklama (gün)" ayarı kaldırıldı; kayıtlı ayar migration ile silinir. `purged_at` sütunu kalır, kullanılmıyor (docs/22). (M.U)
- **SORU-19/8 no-show cezası girişi (Geliştirici 1):** gece denetimi için tek çağrı `NoShowPenalty::apply()`.
  - Yalnız no-show kurallarıyla hesaplanan cezayı 1. pencereye yazar.
  - Tekrar çağrıda ikinci kayıt atmaz; aktarılan ceza sayılır, düzeltmeyle kaldırılan ceza yeniden yazılır.
  - İçerideki / çıkmış / iptal rezervasyona yazmaz. Durum değişikliği Geliştirici 2'nin gece denetiminde (docs/22). (M.U)
- **SORU-19/9 bilgi faturası / proforma (Geliştirici 1):** rezervasyon kartında **Proforma** düğmesi (Suite8 Information Invoice).
  - Yazılmış kayıtlar, alınan depozito, henüz yazılmamış geceler ve gelecek sabit ücretler gösterilir; sonunda tahmini bakiye çıkar.
  - Mali belge değildir, fatura numarası almaz.
  - Alt metin Belge Şablonları'nda "Bilgi faturası" türünden gelir. Basım pms_documents'a yazılır.
  - "Proforma fatura" genel ayarı kapalıysa düğme görünmez (docs/22). (M.U)
- **SORU-19/5 ekler / Linked Documents (Geliştirici 1):** rezervasyon kartı ve profilde **Ekler (N)** ekranı geldi.
  - Dosyalar yalnız storage/app/private altında, uuid adla durur. Yalnız denetleyiciden verilir: indirme `attachment`, PDF / resim önizlemesi
    `inline`, her yanıtta `nosniff`.
  - Tür içerikten belirlenir: PDF, JPG, PNG, HEIC, DOCX, XLSX; en çok 10 MB. SVG, HTML ve makrolu Office reddedilir, uzantı içerikle
    uyuşmalı.
  - Yetkiler: `attachments.view`, `attachments.manage` ve kimlik / pasaport için `attachments.sensitive` (görüntüleme denetime yazılır).
  - Başka tesisin eki 404 döner. Silme soft delete'tir ve denetime yazılır.
  - KVKK kimlik eki saklama süresi (gün) varsayılan kapalı, otel karar verecek; gece `pms:purge-attachments` siler (docs/22). (M.U)
- **Hediye çeki numarası tür başına (Geliştirici 1):** numaralar tek ortak sayaçtan veriliyordu. Suite8'deki gibi her türün kendi
  sayacı var (önek + sayaç). Yeni sayaç eski ortak sayacın kaldığı yerden başlar; tür ekranında "Sıradaki numara" ile değiştirilir ve
  denetime yazılır; kullanılmış numara atlanır (docs/20). (M.U)
- **QA düşük öncelikli düzeltmeler (Geliştirici 1):**
  - Fiyat kodu / kısıtlama kuralı "Yine de kaydet" ile aşılınca denetim kaydı `rate_rules_override` yazılır (docs/21).
  - Kısıtlama **Temizle** iletisi silinen satır sayısını verir (gün sayısını değil).
  - İptal cezası: kutu işaretli, tutar 0 ve neden girilirse kayıt yazılmaz, `cancellation_penalty_skipped` denetimi yazılır (docs/22).
  - İndirim kodu kuralı: indirim kodunun kendisi kapsam seçilemez; aynı kodda aynı harcama kodu / grubu için ikinci kural reddedilir (docs/20).
  - Hediye çeki satış kodu listesi: yalnız etkin internal kodlar zaten listeleniyordu; sistemin ayırdığı A/R iç ödeme (993) ve Fidelio
    bakiye devri (879) kodları da çıkarıldı, sunucu da reddeder (docs/20).
  - Kayıt kartı: belge başlığı kartın dilinde (tek dil basımda); tanımsız `{alan}` boş basılır (docs/03).
  - Komisyon listesi: "koşul yok" işaretli satırda eski esas, % ve gecelik tutar gizlenir. (M.U)
- **HATA-88 / HATA-89 tarayıcı testinde Türkçe parametre adı (Geliştirici 1):** `keys.cjs` oda rafı gruplamasında `grup=1` bekliyordu →
  `group=1`. Ad denetimi de artık `tests/browser` altını tarar ve tırnakla başlayan adres parçasını (`'grup=`) yakalar. (M.U)
- **HATA-86 aktarılan kopyaya ikinci indirim (Geliştirici 1):** "zaten indirimli" denetimi yalnız kaydın kendisine bakıyordu; başka
  pencereye aktarılan harcama ikinci kod "hemen" bağlanınca yeniden indirim alıyordu. Denetim artık aktarım zincirini aslına kadar izler
  (`RebateService::discountOf`). Atlanan kayıtlar iletide, indirimi yazan kodla gösterilir (docs/20). (M.U)
- **HATA-85 hediye çeki kodu cari tahsilatta (Geliştirici 1):** ödeme türü hediye çeki olan kod (930) A/R tahsilat listesinde çıkıyor ve
  numarasız kabul ediliyordu. Listeden çıkarıldı, sunucu doğrulaması da reddeder. Ödeme türü boş kodlar listede kalır (docs/17). (M.U)
- **HATA-84 stopaj satırının tersi kasa vardiyasına yazılıyordu (Geliştirici 1):** cari hesapta yalnız 906 stopaj satırı çevrilince ters
  kayıt kullanıcının vardiyasına düşüyordu (vardiya raporunda "906 … -1.000"). Ters kayıt artık aslı gibi vardiyasız; vardiyasız satırın
  iptali kasa vardiyası da açtırmaz (docs/20 §3). (M.U)
- **HATA-83 stopaj esası (Geliştirici 1):** 903 ile şehir carisine aktarılan, faturası Logo'da kesilen folyoda (invoice_id boş) esas elle
  borç gibi hesaplanıyordu (net = brüt, KDV 0; 5.000 / KDV 238,10 için net esas 5.000, KDV esasında öneri yok). Artık oran folyonun
  hizmet kayıtlarının net ve KDV toplamından alınır (docs/20 §3). (M.U)
- **HATA-87 kısmi depozito ödemesi (Geliştirici 1):** depozito ödemesi talebin tamamını "ödendi" yapıyordu (10.500 talep, 1.000 ödeme →
  ödendi, `deposit_required` 0). Artık ödenen tutar taleplere en erken son tarihten başlayarak dağıtılır. Kısmi ödenen talep bekler ve
  `pms_deposit_requests.paid_amount` ödenen kısmı tutar; kartta "Kısmi ödendi · Kalan" görünür. Politika senkronu kalanı görür. Depozito
  ödemesi çevrilince talepler yeniden hesaplanır. Mevcut hatalı kayıtlar migration'da gerçek ödemelerden düzeltilir (docs/22). (M.U)
- **Fiyat sınırı / guardrail (SORU-19 / 3d, Geliştirici 1):**
  - Ayarlar → Fiyat Sınırları (`/settings/rate-guardrails`, yetki `setup.rate_guardrails`): fiyat kodu ve / veya oda tipi için elle
    fiyatın alt / üst sınırı, hafta günleri, etkin. En belirgin satır geçerlidir.
  - Rezervasyon kartında elle fiyat ve gece bazlı fiyat değişikliği sınır dışındaysa reddedilir. `reservations.guardrail_override`
    yetkisi (SUP, IT1, FOM) olan amir nedenle onaylar; denetim kaydı `rate_guardrail_override` (docs/22). (M.U)
- **Gün tipleri ve takvimi (SORU-19 / 3a, Geliştirici 1):**
  - Ayarlar → Gün Tipleri (`/settings/day-types`): gün tipi tanımı (kod, ad, renk) ve yıllık takvim. Tarih aralığının seçili hafta
    günlerine gün tipi verilir ya da temizlenir; denetim kaydı `day_type_calendar`.
  - Fiyat kodu detay satırına "Gün tipi" eklendi. Satır yalnız takvimde o tipteki günlerde geçerli ve gün tipsiz satırdan önce gelir.
  - Takvim değişikliği mevcut rezervasyonları yeniden fiyatlamaz (docs/22). (M.U)
- **Kalan Türkçe sorgu değerleri (Geliştirici 1):** kayıt kartı toplu baskısının dönüş bağlantısı `f=gelecek` yerine `f=upcoming`;
  tarayıcı kısayol testi `f=upcoming` / `f=in-house` bekler. Statik test artık eski değerleri de (`'f' => 'gelecek'`, `?f=iceride`)
  `LegacyQuery::VALUES`'tan türeterek arar. (M.U)
- **Gece bazlı fiyat değişikliği (SORU-19 / 7, Geliştirici 1):**
  - Rezervasyon kartının Gece fiyatları sekmesinde, `reservations.rate_override` yetkisiyle henüz yazılmamış gecelerin tutarı değişir.
  - Neden kodu zorunlu (`rate_override` kategorisi; varsayılan NEG / UPG / COMP / MGR / OTH). Denetim kaydı `night_price_changed`.
  - Gece kapanışı o gecenin tutarını yazar. Yeniden kurulumda elle fiyat ve nedeni korunur (docs/22). (M.U)
- **Kredi limiti — kasa uyarısı, amir onayı, aşım listesi (SORU-19 / 2, Geliştirici 1):**
  - Folyoda ve toplu kayıtta limiti aşan elle kayıt reddedilir. `cashiering.credit_override` yetkisi (SUP, IT1, FOM, ACC) olan kullanıcı
    nedenle onaylayıp kaydeder; onay denetim kaydına (`credit_limit_override`) yazılır.
  - Kasa → Kredi Limiti Aşımları (`/cashier/credit-limits`) listesi eklendi.
  - `Audit::record` testlerde hatayı yeniden fırlatır; canlıda davranış aynıdır (report, işlem düşmez) (docs/20 §6). (M.U)
- **İptal cezası denetim kaydı MariaDB'de yazılmıyordu (Geliştirici 1):** eylem adı `cancellation_penalty_not_posted` 31 karakterdi,
  `pms_audit_logs.action` 30 karakter. MariaDB eklemeyi reddediyor, Audit::record hatayı yutuyordu (SQLite uzunluğa bakmaz).
  Ad `cancellation_penalty_skipped` oldu. Testte `app/` altındaki bütün sabit eylem adlarının 30 karakteri geçmediği denetlenir. (M.U)
- **HATA-82 komisyon yeniden hesabı (Geliştirici 1):**
  - Koşul kalmayınca (kod pasif, kural silinmiş, acenta değişmiş) elle değiştirilmiş satır artık silinmez. Tutarı ve notu kalır, hesap
    tutarı 0 olur, "koşul yok" diye işaretlenir (`pms_commissions.terms_missing`). Elle olmayan satır silinir ve denetim kaydına `deleted` yazılır.
  - Yeniden hesap iletisi "N hesaplandı / M değişti / K silindi" der.
  - Aynı kod için tarihleri çakışan genel kural ve aynı kod + fiyat kodunda çakışan kural reddedilir (docs/20 §2). (M.U)
- **İptal cezası kutusu (SORU-19 / 1 düzeltmesi, Geliştirici 1):** "Cezayı folyoya yaz" kutusunu kaldırmak sıfırlamakla aynı kurala bağlandı.
  - Yetkisi olmayan kullanıcıda kutu kilitli ve işaretli; sunucu yetkisizin isteğini yok sayıp hesaplanan cezayı yazar.
  - `reservations.cancel_penalty` yetkili kullanıcı kutuyu kaldırırsa neden zorunlu; neden ve kullanıcı denetim kaydına yazılır.
  - Ceza 0 ise kutu gösterilmez (docs/22). (M.U)
- **İptal ve depozito politikaları (SORU-19 / 1, Geliştirici 1):**
  - Ayarlar → İptal ve Depozito Politikaları: politika ve kurallar. İptal kuralı: gelişten N gün önce, saat, ceza (gece / yüzde / tutar),
    no-show'da da geçerli mi. Depozito kuralı: son tarih (rezervasyonda / gelişten N gün önce) ve tutar. Fiyat kodu formunda seçilir.
  - Depozito talepleri rezervasyon kaydında açılır. Tarih ya da fiyat kodu değişince yeniden hesaplanır; ödenmiş ve elle açılmış talebe
    dokunulmaz. İptalde politikadan gelen bekleyen talepler iptal olur.
  - İptal penceresi cezayı gösterir. "Folyoya yaz" varsayılan işaretli; ceza 1. pencereye ceza departman koduyla yazılır (yeni Genel Ayar,
    varsayılan 105).
  - `reservations.cancel_penalty` yetkisiyle tutar değiştirilir ya da sıfırlanır; neden zorunlu, denetim kaydına yazılır.
  - Yetkiler `setup.policies` (SUP, IT1, FOM, SLM) ve `reservations.cancel_penalty` (SUP, IT1, FOM).
  - Şema: `pms_deposit_requests.deposit_rule_id` (docs/22). (M.U)
- **Kredi limiti servisi (SORU-19 / 2, Geliştirici 1):** `CreditLimitService` — limit çözümü (folyo → rezervasyon → yeni Genel Ayar
  "Varsayılan kredi limiti"), bakiye kapsamı ve aşım listesi. Gece denetimi A4 raporu bunu kullanacak. Kasadaki uyarı ayrı commit'te (docs/20 §6). (M.U)
- **Parti 6 — fiyat kısıtlamaları (Suite8 Rate Restrictions, Geliştirici 1):**
  - Ayarlar → Fiyat Kısıtlamaları: fiyat kodu ve oda tipi bazında günlük satışa kapalı, girişe / çıkışa kapalı, en az / en çok gece,
    en az / en çok gün önceden. Oda tipi × gün takvimi; tarih aralığı ve haftanın günleriyle toplu giriş / temizleme.
  - Rezervasyon kartında denetlenir: uyarı verilir, `reservations.rate_override` yetkisiyle "Yine de kaydet".
    Hızlı rezervasyonda kısıtlama nedeni gösterilir.
  - Web API: kısıtlı fiyat kodu müsaitlikte listelenmez, rezervasyon `409 not_sellable` ile reddedilir.
  - Yetki `setup.rate_restrictions` (SUP, IT1, FOM, SLM). Kullanılmayan `pms_rate_restrictions` tablosu kullanıldı; yalnız tarih indeksi
    eklendi (docs/21). (M.U)
- **Sorgu parametreleri İngilizce** (adresler gibi): `?tur=` → `?type=`, `?ad=` → `?name=`, `?ara=` → `?q=`, `?bas=` / `?bit=` →
  `?from=` / `?to=`, `?gun=` → `?days=` (uyandırma ve seyir defterinde `?date=`), `?sekme=` → `?tab=`, `?secili=` → `?selected=`,
  `?pasif=` → `?inactive=`, `?acenta=` → `?agent=` (komisyonlar), `?goster=` → `?show=`, `?dil=` → `?lang=` … ve navigatör süzgeçleri `?f=iceride` → `?f=in-house`,
  `gelecek` → `upcoming`, `gidecek` → `departing`, `cikmis` → `departed`, `fa-acilacak` → `fa-opening` …; mobil kat hizmetleri
  `kirli` / `istek` / `hepsi` → `dirty` / `requests` / `all`. Ekranlar, menü, kısayollar, JavaScript ve testler yeni adları kullanır.
  Eski adlar bir süre daha okunur (`TranslateLegacyQuery` ara katmanı, tablo `LegacyQuery`); eski yol + eski sorgu yeni yol + yeni sorguya
  301 ile yönlenir, yer imleri bozulmaz. docs/07 §7.6. (M.U)
- **Testçi bulguları (Geliştirici 1):**
  - HATA-80: vardiya hareket listesinde ve dökümünde ters çevrilen depozito mahsup satırı "ters kayıt" olarak işaretli ve soluk görünür.
  - Rezervasyon kartı: misafir anlaşmanın sahibiyse "Anlaşmalı fiyat önerildi" ipucunda boş parantez basılmaz.
  - EKSIK-75: Simphony dinleyicisinde `--max-memory` en az başlangıç belleği + 16 MB olur (uyarıyla); yeniden başlama döngüsü kalktı.
  - Simphony'den geçersiz iş günü tarihi gelince SQL hatası yerine "Invalid date" reddi döner.
  - Tarayıcı kısayol testi yeni rezervasyon adresini (`/reservations/{id}`) arar. (M.U)
- **EKSIK-68 kayıt kartı (Suite8 Registration Card, Geliştirici 1):**
  - Rezervasyon kartında "Kayıt kartı" düğmesi; Ön büro → Kayıt Kartları ile günün gelişlerinin toplu basımı (her kart ayrı sayfa).
  - Kart: konaklama ve misafir bilgileri, kimlik belgesi (numara yalnız son 4 hane), beraberindekiler, imza yerleri.
  - Alt metin Ayarlar → Belge Şablonları'ndan (dil başına varsayılan, düz metin + {alan} yer tutucuları); şablon yoksa yerleşik metin.
  - Basımlar belge geçmişine yazılır. Yetki `setup.document_templates`. Şema değişmedi (docs/eksikler.md). (M.U)
  - Dil parametresi `?lang=en` (Türkçe `?dil=` yerine). (M.U)
- **Parti 5 — finans (Geliştirici 1):**
  - **İndirim kodları (Suite8 Rebate):**
    - Ayarlar → İndirim Kodları: kod ve kurallar. Kapsam harcama kodu ya da kod grubu; tür yüzde, kayıt başı tutar ya da ücretsiz adet;
      indirim kodu seçilebilir (otomatik: düzeltme kodu).
    - Rezervasyon kartında (Fixed Charges sekmesi) kod bağlanır: açık kayıtlara da ya da yalnız yeni kayıtlara.
    - Harcama yazılınca indirim kaydı kendiliğinden aynı folyoya düşer (`kind = discount`, harcamaya bağlı).
      Harcama çevrilince indirimi de çevrilir; ücretsiz adet hakkı geri gelir.
    - Yetki `setup.rebate`; bağlama `reservations.edit`. Şema değişmedi (docs/20 §5). (M.U)
  - **HATA-81 (vergi muafiyeti notu):**
    - Muafiyet notu ve belge numarası fatura kesildiği anda faturaya yazılır. İade faturası aslının notunu taşır; aslının yeniden basımında
      da not kaybolmaz. Mevcut faturalar satır kayıtlarından doldurulur.
    - Doğrulama mesajında "tax exemption id" yerine alanın adı çıkar.
    - docs/20: ayar kapalıyken alan değer varsa pasif görünür; rezervasyon profilin muafiyetini ayardan bağımsız devralır. (M.U)
  - **SORU-13 vergi muafiyeti (Suite8 Tax Exemption):**
    - Muafiyet bir gelir kodu kümesidir (Ayarlar → Vergi Muafiyetleri).
    - Profilde tanımlanır; rezervasyona misafir → firma → acenta sırasıyla geçer. Rezervasyonda ve folyoda yetkiyle değişir.
    - Muaf koda vergi atılmaz; fiyata dahil kodda brüt aynı kalır.
    - Genel ayar "Vergi muafiyeti uygulansın" ile açılır.
    - Faturaya muafiyet notu ve belge numarası basılır.
    - Yetkiler: `setup.tax_exemption`, `cashiering.tax_exemption_apply`, `profiles.tax_exemption`, `reservations.tax_exemption`.
    - İlk şemadaki kullanılmayan yer tutucu tablo bu tasarımla değişti (docs/20). (M.U)
  - **Acenta komisyonu (Suite8 Travel Agent Commission):**
    - Komisyon kodları ve kuralları: oda net / brüt ya da toplam net üzerinden yüzde ve / veya gece başı tutar; fiyat koduna özel kural ve
      geçerlilik.
    - Acenta profilinde komisyon kodu; kod yoksa profil yüzdesi kullanılır.
    - Çıkışta gerçekleşen gelir üzerinden kendiliğinden hesaplanır.
    - Kasa → Acenta Komisyonları ekranı: dönem hesabı, elle tutar (nedenli), onay, ödeme (referanslı), iptal / yeniden açma, acenta ekstresi.
    - Yetkiler: `setup.commission`, `cashiering.commission` (docs/20). (M.U)
    - Eşzamanlı hesap: çıkış ile dönem hesabı yarışırsa ikinci ekleme tekil indekse takılıp hata vermez; var olan satır okunup güncellenir. (M.U)
  - **Stopaj (vergi kesintisi):**
    - Cari hesapta stopaj oranı ve esası (net / KDV / brüt).
    - Tahsilat formunda önerilen stopaj tutarı ve belge no.
    - Stopaj, aynı faturalara kasasız ayrı bir tahsilat satırı olarak yazılır (kod 906, kendiliğinden açılır).
    - Stopajlar listesinde belge takibi (bekliyor / alındı); belge alındı adımı denetim kaydına yazılır.
    - Tahsilat iptali bağlı stopajı da çevirir ve iptal eder (docs/20). (M.U)
  - **Hediye çeki (Suite8 Voucher Management):**
    - Ayarlar → Hediye Çeki Türleri: önek, ödeme kodu (ödeme türü "Voucher"), varsayılan tutar, geçerlilik günü.
    - Kasa → Hediye Çekleri: çek kesme (otomatik numara), arama ve durum süzgeci, nedenli iptal, çek yazdırma.
    - Folyoda çek numarasıyla ödeme: tür, durum, süre, para birimi ve tutar denetlenir; çek tek kullanımlık.
    - Ödemenin (ya da aktarılmış kopyasının) ters kaydı çeki yeniden etkin yapar.
    - Yetkiler: `setup.voucher`, `cashiering.voucher` (docs/20). (M.U)
    - Satış: "Bedeli tahsil et" ile passer-by folyosuna gelir olmayan yükümlülük kodu (türün satış kodu, yoksa 907 Voucher sold) ve ödeme;
      folyo kapanır. Ücretsiz çekte tahsilat yok. Muhasebe onayı bekleyen varsayılan karar (docs/20). (M.U)
  - `reservations.amenity_deliver`: sonradan tanımlanacak F&B rolüne de verilmeli (docs/07). (M.U)

- **Parti 7 — odalar (1):**
  - **HATA-79:** gece kapanışında yazılamayıp atlanan hizmet ücretleri (room_charges → services_skipped) yalnız adım kaydında kalıyordu;
    iş günü ilerleyince ekran göstermiyordu. Tamamlanma iletisi "N hizmet ücreti yazılamadı" der, liste ekranda; gece kapanışı ekranında son
    tamamlanan kapanışın adımları ve uyarıları da görünür. Test eklendi. (M.U)
  - **SORU-7:** gece kapanışı dolu odaları Dirty yapmaz (kullanıcı kararı). Suite8 parametresi "Room Status after N/A if occupied"
    (Ayarlar → Rezervasyon seçenekleri) zaten vardı, varsayılan No Action; gece kapanışında başka hiçbir şey kat durumunu değiştirmiyor.
    Oda yalnız check-out'ta ve oda değişiminde (eski oda) Dirty olur. Test eklendi. (M.U)
  - **Oda servis işaretleri MUR / DND** (Suite8 Make Up Room / Do Not Disturb): kat durumundan bağımsız, odada en çok bir işaret (DND MUR'u
    kapatır, MUR DND'yi). Kim / ne zaman / kaynak (user, api, interface, system) odada, geçmiş `pms_room_service_flag_logs`'ta, değişiklik
    kaydında. Kat Hizmetleri `Alt+M` / `Alt+D` / `Alt+K`, süzgeç `Alt+9` / `Alt+0`, alt çubukta sayı; oda planı, telefon ekranı (MUR sekmesi)
    ve House Status'ta rozet. Clean / Inspected MUR'u, check-out ve oda değişimi ikisini kaldırır. Fidelio kat işareti DND servis işaretine
    taşındı; santralden (oda telefonu, FIAS RE DN) gelen DND de servis işaretine yazılır (kaynak interface). Yeni yetki `housekeeping.service_flags` (SUP, IT1, FOM, FOS, FOA, FOG, AUD, HKS, HKT, HKA). (M.U)
  - **Oda otomasyonu API'si:** `POST /api/v1/rooms/{oda}/service-flags` (idempotent, kaynak api + istemci adı) ve
    `GET /api/v1/rooms/service-flags`; KNX / Node-RED örneği docs/11 §11.6. API anahtarlarına kapsam (`pms:api-client --scope=web|rooms`):
    web sitesi anahtarı oda işaretine, oda otomasyonu anahtarı rezervasyona erişemez; eski anahtarlar `web`. (M.U)
  - **EKSIK-20 — Discrepant Rooms** (`/room-discrepancies`, Rooms Management menüsü): kat durumu girişi (dolu / boş, kişi; iş gününe bağlı),
    skip (ön büro dolu / kat boş), sleep (ön büro boş / kat dolu) — Suite8 / Opera tanımı, SORU-17 — ve kişi sayısı listesi, kontrol notu (`pms_room_discrepancies`), rapor *Discrepant Rooms* (yazdır / CSV). Yeni yetki
    `housekeeping.hk_occupancy` (SUP, IT1, FOM, HKS, HKT, HKA). (M.U)
- **Paket B — düzeltmeler (2):**
  - **HATA-55:** güvence depozitosu kesintisi yalnız gelir yazıyordu, misafir iki kez ödüyordu. Artık aynı tutarda "depozitodan mahsup"
    alacağı (905, ayarlanabilir) da yazılır, folyo net 0; vardiya raporunda mahsup satırı; ters kayıt ikisini çevirip kesintiyi geri
    alır (docs/19). (M.U)
  - **HATA-58:** elde kalan depozito döviz bazında (farklı dövizler toplanmıyordu). (M.U)
  - **HATA-56:** ikram / transfer tiplerine her işlem kodu seçilebiliyordu; ödeme kodu (900) teslimde 500 veriyor, gece kapanışını
    durduruyordu. Artık yalnız etkin gelir kodu (liste ve doğrulama); eski hatalı tanım teslimde anlaşılır hata verir, gece kapanışında
    satır atlanıp ekranda raporlanır (docs/19). (M.U)
  - **HATA-57:** blok ekranındaki toplu giriş / çıkış tekli işlemin kurallarını atlıyordu. Uyarılı ya da depozitosu elde tutulan
    üye artık onaysız işlenmez (iletileriyle listelenir, "Yine de …" yalnız o üyeleri işler); toplu çıkış ve Fidelio canlı eşitlemesindeki
    çıkış onaylı kart provizyonlarını bırakır. (M.U)
  - **HATA-60:** profil birleştirme tercih / üyelik / anlaşmalı fiyatları yineliyordu. Göç var olan yinelemeleri temizler (silinen kartlar
    değişiklik kaydında) ve tekil dizin ekler; birleştirmede kalan profilin çakışan anlaşmalı fiyatı korunur. (M.U)
  - **HATA-61:** kartta anlaşmalı fiyat önerisi misafir (yeni kartta aramayla seçilen dahil), firma, acenta ve geliş tarihi değişince
    `/reservations/negotiated-rates` ile yenilenir. (M.U)
  - **EKSIK-62:** fiyat kodu formunda "Yalnız anlaşmalı". (M.U)
  - **HATA-63:** üyelik numarası normalleşir (boşluksuz, büyük harf), tipte tekil (hata diğer profili söyler); süre iş gününe göre. (M.U)
  - **SORU-12:** anlaşmalı fiyatlara sıra (öneri sırası); Geçiş Merkezi'nde eski PMS CSV'sinden aktarım. (M.U)
  - **SORU-15:** rezervasyon ve profil kartı sekmeleri `Alt+1 …` (Chrome `Ctrl+1..8`'i ayırıyor). (M.U)
  - **SORU-16:** yeni yetki `profiles.negotiated_rates`, profil düzenleyebilen rollere varsayılan. (M.U)
  - **SORU-14:** canlı eşitleme özeti yalnız aktarımın okuduğu Fidelio kolonlarından (türetilen kolonlar yeniden aktarım yapmaz; satır
    başına bir kez kodlanır); gece fiyatı / sayısı değişikliği "uygulandı" sayılır ve değişiklik günlüğüne yazılır (docs/18). (M.U)
  - **HATA-69:** cari hesap ekstresi e-postası araç çubuklu, betikli, iç adresli yazdırma sayfasını ve "zamanlanmış görev" metnini
    gönderiyordu. Artık kendi başına açılan ekstre eki ve müşteriye yazılmış metin (dönem, bakiye, otel imzası). (M.U)
  - **HATA-71:** "İçerideki misafirler" raporu tarih alır; geçmiş tarihte o gecenin kayıtlarından (çıkmış misafir dahil). (M.U)
  - **EKSIK-72:** açık bakiyeyle kesilen faturada "Ödenecek bakiye" satırı (toplam − ödenen; iade faturasında yok). (M.U)
  - **EKSIK-73:** kat hizmetleri / F&B için ikram teslim listesi (`/amenities`, tarih ve bölüm süzgeci, teslim / geri al); yeni yetki
    `reservations.amenity_deliver` (SUP, IT1, FOM, FOS, FOG, HKS, HKT, HKA — otelde ayrı F&B rolü yok, tanımlanınca verilir). (M.U)
  - **SORU-5:** yönetici raporunda ADR ücretli odalardan (ücretsiz / otel kullanımı hariç), ayrıca "ADR ücretsiz / HU dahil" ve
    "bunun ücretsiz / otel kullanımı" satırları; doluluk bu odaları dolu sayar (docs/10). (M.U)
- **Paket B — düzeltmeler (1):**
  - **HATA-76:** `/cashier/exchange` "buy" dışındaki yönü doğrulama hatasıyla reddeder (önceden sessizce alışa çeviriyordu). (M.U)
  - **HATA-77:** LIKE aramalarında `%` / `_` düz karakter (`App\Support\Like::prefix / contains`): rezervasyon kartı profil araması,
    Simphony ad sorgusu, defter, navigatör, Geçiş Merkezi, profil listesi / birleştirme; ayrıca cari hesap, bagaj ve kayıp eşya
    aramaları. Kart ve Simphony testleri. (M.U)
  - **EKSIK-54:** rezervasyon kartı misafir kutusu (`/reservations/profiles`) ve bağlantı araması (`/profiles/search`) tam TC kimlik /
    pasaport numarasıyla da bulur (şifreli numaranın özeti; kısmi numara bulmaz). (M.U)
  - **HATA-70:** eksik çeviri anahtarları `pms.pbx.states.suppressed`, `pms.codes.values.credit_bill`. (M.U)
  - **EKSIK-74:** `pms_reservations (property_id, check_in_business_date)` ve `(property_id, check_out_business_date)` dizinleri. (M.U)
  - **EKSIK-75:** Simphony dinleyicisinde sorgu günlüğü kapalı (mesaj başına ~2 KB büyüme); `--max-messages` / `--max-memory` ile iki
    mesaj arasında temiz çıkış, Supervisor / systemd (`scripts/rs-pms-simphony.service`, `Restart=always`) yeniden başlatır. (M.U)
- **Paket C — İngilizce adresler, eklenebilir diller** (kullanıcı isteği; docs/07 §7.6): bütün web adresleri arayüz dilinden
  bağımsız İngilizce (`/rezervasyon/yeni` → `/reservations/new`, `/kasa` → `/cashier`, `/ayarlar/…` → `/settings/…` …); rota adları
  aynı. Eski Türkçe GET adresleri `config/legacy_paths.php` tablosundan üretilen 301 yönlendirmeleriyle çalışır (parametre ve sorgu
  dizesi korunur; 112 adres, hepsi testli). Diller `lang/` klasöründen bulunur (`lang/<kod>/pms.php` + `meta.php` adı); dil seçicileri
  ve onay mektubu dilleri kendiliğinden listelenir. Yeni komut `php artisan pms:lang-check [kod] [--keys]`: İngilizceye göre eksik /
  fazla anahtarlar. Modül başına tek önek: `/cashiering/…` → `/cashier/…`, `/accounts/…` (rezervasyonsuz hesap) →
  `/financial-accounts/…` (cari hesap `/accounts-receivable/…` ile karışmasın); ilk İngilizce adresler de 301 tablosunda. (M.U)
- **Eşzamanlılık paketi** (testçi; docs/01 §1.4/5):
  - **HATA-53:** son oda için eşzamanlı 6 rezervasyonun 5'i kaydoluyor, `pms_inventory_daily` eski kalıyordu. Müsaitlik hesabı oda
    tipi kilidi altında kaynaktan yeniden sayar; MariaDB bağlantısı READ COMMITTED (Suite8 / Oracle gibi; `DB_ISOLATION_LEVEL`).
    İlk numara serisi eşzamanlı açılışta yinelenen anahtar hatası vermez. (M.U)
  - **HATA-64:** aynı folyoya eşzamanlı iki fatura isteği aynı kayıtlar için iki fatura kesiyordu. Folyo kilidi + kayıt sahiplenme. (M.U)
  - **HATA-65:** kasa kapanışı toplamları hesaplanırken açık vardiyaya ödeme düşebiliyordu. Kapanış ve vardiyaya her para hareketi
    vardiya satırını kilitler; kapanmış vardiyaya kayıt reddedilir. (M.U)
  - **HATA-66:** bir kasiyerde iki açık vardiya açılabiliyordu. Kasiyer kilidi + veritabanında tekil açık vardiya (var olan çiftler
    göçte kapatılır). **HATA-78:** göç, kayıtlı çift açık vardiyada mali kayıt tetikleyicisine takılıp duruyordu; kayıtlar artık
    taşınmaz, eski vardiya yerinde kendi sistem toplamlarıyla kapatılır (sayılan = sistem, not "HATA-66 otomatik kapanış"). (M.U)
  - **HATA-67:** eşzamanlı giriş / iki gece kapanışı tekil dizinden 500 veriyordu; artık anlaşılır ileti. Gece kapanışı ekranı
    gösterdiği iş gününü gönderir (Suite8 gibi); kilit altında otelin iş günü farklıysa ("bu gün zaten kapandı") çalışmaz — ilki bittikten
    hemen sonra gelen ikinci istek iş gününü iki kez ilerletmiyor. MariaDB'de çok süreçli
    yarış testleri (`ConcurrencyTest`). (M.U)
- **HATA-59 (acil düzeltme):** profilde iki bağlantı ya da ilki bugün geçerli olmayan iki anlaşmalı fiyat varsa profil kartı ve
  özeti 500 veriyordu (`Collection::each` geri çağrısı `false` dönünce döngü duruyordu). Regresyon testi eklendi. (M.U)
- **Parti 4 — profil ekleri** (docs/07 §7.3): profil kartında Tercihler, Bağlantılar (iki yönlü), Üyelikler, Anlaşmalı fiyatlar, Pazarlama
  sekmeleri (`Ctrl+1..6`); Kod tablolarına Üyelik kartı tipleri ve Pazarlama kodları. Anlaşmalı fiyat rezervasyon kartında firma / acenta
  seçilince önerilir; "yalnız anlaşmalı" kod anlaşmasız rezervasyonda fiyat kodu kuralı uyarısı verir. Profil özetinde ekler görünür. (M.U)
- **SORU-11b — güvence depozitosu kasadan, ücretli ikram / transfer folyoya** (docs/19 §3): depozito alım / iadesi açık kasa
  vardiyası ister, kasa kapanışında ve vardiya raporunda ayrı satırdır (gelir değil), makbuz basılır (SD belge no). Kesinti seçilen
  gelir koduyla folyoya yazılır. İkram / transfer tiplerine isteğe bağlı işlem kodu + fiyat; fiyatlıysa hizmet günü folyoya bir kez
  (teslim / yapıldı ya da gece kapanışı), fiyatsızsa ikram. (M.U)
- **Performans paketi** (testçi; docs/18 §3, docs/15):
  - **HATA-50:** canlı eşitleme değişmeyen gelecek rezervasyonları her turda yeniden yazıyordu (2000 rez.: 83 s, 45.777 sorgu,
    8 bin gece sil-ekle). Kaynak özeti (`legacy_hash`) aynıysa atlanır; geceler fark ile yazılır; tur verisi toplu okunur.
    Sonra: 0,3 s, 16 sorgu. Elle değişiklik özeti siler. (M.U)
  - **EKSIK-47:** müsaitlik ekranı açılışta her gün × oda tipi için 6 sorgu ile yeniden hesaplıyordu (6,9 s, 1349 sorgu).
    Hesap toplu yapılır (aralık başına ~6 sorgu; 385 gün × 10 tip: 16 s → 0,27 s, sonuç birebir aynı). GET yalnız okur, eksik gün
    varsa hesaplar; "Yeniden hesapla" (Alt+R) düğmesi; gece kapanışı tüm pencereyi yeniden kurar. Dizin
    `pms_reservation_nights(room_type_id, stay_date)`. /musaitlik: 0,12 s. (M.U)
  - **EKSIK-48:** Manager raporu 6 dönem × 4 sorgu yapıyordu (perf DB 5,9 s dizinsiz). Kapsayan dizin
    `pms_postings(property_id, business_date, transaction_code_id, net_amount, amount, tax_amount, quantity)` + dönemler tek seferde
    (gece ve gelir için günlük gruplu birer sorgu): 1,2 s, 4 sorgu; sonuç birebir aynı (4 tarihte karşılaştırıldı). Gece kapanışı
    rapor paketi 6,2 s → 1,0 s. (M.U)
  - **HATA-49:** her `@can` ayrı yetki sorgusuydu (navigator 192 sorgu). İzin kümesi istek başına bir kez okunur; rol / izin
    değişikliği sonraki istekte geçerli (HATA-40 korunur). /rezervasyon 192 → 19 sorgu, ana sayfa 138 → 54, /musaitlik 90 → 14. (M.U)
  - **EKSIK-51:** profil aramasında "Ad" alanına TC kimlik / pasaport no yazılınca tam eşleşmeyle bulunur (şifreli numaranın özeti,
    dizinli). Ad / telefon arama davranışı değişmedi (Suite8 gibi). (M.U)
- **HATA-52:** eşitlemede oda takasında (1118↔1117) son taşınan misafirin eski odasına `RE|CS0` gidiyor, içinde misafir olan odanın
  santral hattı kapanıyordu. Oda değişiminde eski odada başka içerideki misafir kaldıysa hat kapatılmaz (HATA-37'nin taşıma karşılığı). (M.U)
- **SORU-11:** erken çıkış geri alınınca asıl çıkış tarihi (bugünden sonraysa) geri yüklenir; iptal edilen geceler eski fiyat ve
  durumuyla açılır, müsaitlik yeniden hesaplanır, overbooking kontrolü uygulanır (yetkili "Yine de kaydet"). Mesaj: "Çıkış tarihi
  20.12 olarak geri yüklendi". (M.U)
- **Parti 3 — rezervasyon seçenekleri** (Suite8 Reservation → Options; kartta "Seçenekler" sekmesi, Alt+O; docs/03 §Q): uyarılar (rezervasyon
  / giriş / çıkış; giriş ve çıkışta gösterilir), not kategorileri ve notlar, özel istekler (profil tercihlerinden kopyalama), ikramlar,
  transferler, kart ön provizyonu (onay kodu, çıkışta bırakılır) ve güvence depozitosu (al / iade / kesinti gerekçeli; çıkışta elde
  olan uyarılır). Yeni izinler `reservations.authorization`, `reservations.security_deposit`; kod tabloları: not kategorileri, özel
  istekler, ikramlar, transfer tipleri. Depozito / ikram / transfer şimdilik folyoya kayıt atmaz (karar bekliyor). (M.U)
- **Arayüz paketi** (testçi; docs/16):
  - **HATA-37:** paylaşımda biri çıkınca odadaki diğer misafirin santral hattı kapanıyordu (RE CS0). Odada içerideki misafir kaldıysa
    yalnız GO GS=Y gider; son çıkan kapatır. Check-in geri almada da aynı.
  - **EKSIK-38:** Reinstate Departed Guest (çıkışı geri al): aynı iş günü, yetkiyle, oda boşsa; folyolar açılır, GI + RE CS3,
    değişiklik kaydı. Navigator'da Alt+Y.
  - **HATA-39:** yıllık sıfırlanan numara serisinde yıl takvimden (UTC) alınıyordu; iş gününün yılı kullanılır (gece yarısından sonra,
    kapanıştan önce kesilen fatura eski yıla ait). Sıfırlama ayarı değişmedi (SORU-10 kullanıcıda).
  - Testçinin CrossPropertyAccess testi MariaDB'de de çalışır (PRAGMA yerine Schema ile yabancı anahtar kapatma). (M.U)
- **HATA-46:** içerideki misafirin odasına ilgisiz ikinci içerideki misafir konabiliyordu (eşitlemede oda değişimi, elle taşıma /
  oda planı). Suite8 gibi: paylaşım (share) dışında dolu odaya taşıma reddedilir ("Oda dolu: <rez>"). Fidelio oda takası aynı turda
  birlikte değerlendirilir: hedef odadaki misafir de o turda odasından çıkıyorsa (elle korunmadıysa) sıra ne olursa olsun işlenir;
  çok geceli takas da çalışır. Elle takas geçici odayla yapılır. Mutabakat eşitleme satırında tekrar sayısı (×n); TR notları büyük
  harfle başlar. (M.U)
- **Güvenlik paketi** (testçi; docs/15 §15.7a, docs/11):
  - **HATA-40:** pasif yapılan kullanıcı açık oturumla çalışmaya devam ediyordu. Her istekte denetim: pasif / kilitli / hiçbir tesise
    yetkisi kalmamış kullanıcının oturumu kapanır, giriş ekranında açıklama.
  - **HATA-41:** şifre değişikliği (kendisi ya da yönetici) diğer oturumları kapatmıyordu. Oturumda şifre parmak izi tutulur; değişince
    oturum kapanır, "beni hatırla" anahtarı yenilenir. Değiştiren kişinin kendi oturumu açık kalır.
  - **HATA-42:** giriş sınırı kullanıcıya bağlı (kullanıcı adı / e-posta / harf büyüklüğü aynı sayaç) + IP üst sınırı.
  - **EKSIK-43:** hesap kilidi (Suite8): art arda N hatalı şifre (Global Settings, varsayılan 5, 0 = kapalı) → kilit; yönetici açar
    (`setup.users.unlock`); değişiklik kaydı. Mesaj yanlış şifreyle aynı.
  - **HATA-44:** Web API sayaçları ayrıldı: okuma 120/dk, yazma 30/dk, istemci anahtarına göre (istemciye özel sınır). Eskiden GET'ler
    rezervasyon açmayı engelliyordu ve sayaç IP'ye bağlıydı.
  - **HATA-45:** rol atayan / rol düzenleyen kendinde olmayan izni veremez (admin, SUP hariç); rol ekranında "roller bütün tesislerde ortak".
  - Güvenlik başlıkları (X-Frame-Options, X-Content-Type-Options, Referrer-Policy); Geçiş Merkezi ön koşullarında "ortak önbellek". (M.U)
- **Paralel dönem öncesi küçük paket** (docs/18 §3, §5):
  - **HATA-35:** oda değişiminde (swap: A→B'nin odası, B→A'nın odası) eski oda koşulsuz boşaltılıyordu; odada başka içerideki misafir
    kaldıysa oda dolu kalır ve oda göstergesi o misafiri gösterir. Eşitlemede ve elle taşımada aynı.
  - **HATA-36:** geçiş notları zamanlayıcının dilinde (İngilizce) yazılıyordu. Not anahtar + parametre olarak saklanır, ekranın dilinde
    gösterilir; "Profil aktarılmamış" da çevrilir. Eski satırlar olduğu gibi kalır.
  - Aynı korundu / hata / işaretlendi satırı her turda yeniden yazılmaz: sayaç ve son görülme güncellenir.
  - Mutabakatın eşitleme bölümü tesisin yerel gününe (UTC'ye çevrilerek) göre süzülür.
  - Credit Bill nedeni iade faturasında da görünür.
  - `--now` kip/modül kapalı olduğu için çalışmazsa tek satır yazar. (M.U)
- **Credit Bill nedeni (SORU-9, koordinatör kararı):** iade faturası artık neden kodu ister (Suite8 uygulaması, denetim). Yeni `credit_bill`
  kategorisi ve TR/EN neden kodları; neden iptal edilen faturada görünür. **HATA-34:** fatura sayfasını her açış yazdırma sayısını
  artırıyordu; sayaç yalnız gerçek yazdırmada artar. (M.U)
- **Paralel dönem düzeltmeleri** (testçi uçtan uca senaryosu; docs/18 §3, §5, §6):
  - **HATA-32:** `pms:migration-live --now` geçiş tamamlandıktan (`done`) ya da kip kapalıyken de Fidelio'dan eşitliyordu. `--now` artık yalnız
    aralığı atlar; kip ve modül kuralı geçerli.
  - **HATA-30:** "elle yapılan kazanır" bütün gelecek olayları susturuyordu: RS PMS'te deneme girişi yapılan misafiri Fidelio çıkarınca oda RS
    PMS'te dolu kalıyor, sıradaki Fidelio misafiri giremiyordu. Elle yapılan yalnız o geçişi korur; Fidelio yaşam döngüsünde ilerideyse (çıkış /
    iptal / no-show) olay uygulanır ve "elle yapılandan sonra işlendi" yazılır. Güvenlik ağı: eşitleme dolu odaya ikinci içerideki misafiri
    koymaz ("oda dolu: <rez>", mutabakatta). Bakiyeli folyo eşitlemeyle çıkışta açık kalır ve işaretlenir.
  - **HATA-31:** içerideki misafirin Fidelio'daki uzatması, RS PMS'te fiyat kodunun tutarı yoksa hata veriyordu. Gece fiyatı Fidelio'nunki
    (RATEMANUAL / RATECODEAMOUNT) elle fiyat olarak yazılır.
  - **HATA-33:** mutabakat dünden eski günde canlı pencere dışını "fark" gösteriyordu. Artık "Geçmiş gün karşılaştırılamaz (Fidelio canlı
    penceresi dün–bugün)"; yeni *Eşitleme sorunları* bölümü.
  - **SORU-8 (alan düzeyi):** elle değişiklik alan grubu başına korunur (durum, oda, tarihler, kişi sayısı, fiyat). Odası elle değişen gelecek
    rezervasyonun tarih / kişi / fiyatı Fidelio'dan gelmeye devam eder. Değişiklik kaydına işlem kaynağı (`source`) eklendi.
  - Kontrol listesinde "Arayüzler canlı" işaretlenince santral / TV için *Dolu odaları yeniden gönder*; kapı kilidi sessizlik anahtarı
    kaldırıldı ("arayüz yok"). (M.U)
- **Rezervasyon kuralları** (testçi bulguları; tek servis `BookingRules`, Fidelio eşitlemesi ve aktarım muaf):
  - **HATA-26:** opsiyondan garantiliye geçiş, iptalden geri alma ve Room Rack'te uzatma dolu güne kontrolsüz overbooking yapıyordu. Kapasite
    denetimi servise taşındı; her yol aynı sınırı ve aynı "yine de kaydet" yetkisini (reservations.overbooking) kullanır. Uzatmada yalnız yeni
    geceler denetlenir.
  - **HATA-27:** web API fiyat kodunun satış kurallarını (satış dönemi, en az / en çok gece, erken rezervasyon) atlıyordu; artık 409 not_sellable.
  - **HATA-28:** kart pasif / silinmiş fiyat kodu, oda tipi ve rezervasyon tipini sunuyor ve kabul ediyordu. Artık yeni seçilemez; var olan
    rezervasyon kendi kodunu gösterir.
  - **EKSIK-29:** kartta fiyat kodu kuralları uyarısı (Suite8): "Fiyat kodu BAR uygun değil: en az 3 gece"; "Yine de kaydet" yeni yetkiyle
    (reservations.rate_override — SUP, FOM, FOS, REA). (M.U)
- **Sabit fiyatlı rezervasyonun uzatılması (SORU-2, otel kararı):** elle fiyat girilmiş rezervasyon uzatılınca yeni geceler aynı fiyatla açılır.
  Hafta içi gece son hafta içi gecenin fiyatını; hafta sonu gecesi son hafta sonu gecesinin fiyatını, yoksa fiyat kodunun o tarihteki hafta sonu
  fiyatını, o da yoksa sabit fiyatı alır (hafta sonu günleri fiyat kodunda). Fiyat kodunda o tarihe fiyat olmasa da uzatma yapılır. Kayıttan
  sonra ileti: "Sabit fiyat yeni gecelere taşındı" ve oda toplamı. (M.U)
- **Kasa devri düzeltmeleri** (testçi bulguları):
  - **HATA-22:** alıcı teslim almadan vardiyasını kapatınca devir hiçbir kasada görünmüyordu. Artık teslim alınmamış devir varken vardiya
    kapanmaz; devir alıcının o an açık vardiyasına girer; gönderen ya da amir, gönderenin vardiyası kapanmış olsa da geri alabilir (tutar
    gönderenin açık vardiyasına iade edilir). Ekranda "Gönderilmiş, teslim alınmamış" listesi (docs/19).
  - **HATA-23:** var olmayan "en çok bozdurma tutarı" denetimi kaldırıldı (SORU-3 cevabına göre geri gelebilir).
  - **HATA-24:** yazdırma başlıkları Türkçe büyük harfle ("DÖVİZ", "İ").
  - **HATA-25 (güvenlik):** rapor CSV'sinde (ekrandan ve e-postayla giden) =, +, -, @ ile başlayan metin hücreleri ' ile başlar; Excel formül
    olarak çalıştırmaz. Sayılar değişmez. (M.U)
- **Kat hizmetleri ve rapor düzeltmeleri** (testçi bulguları):
  - **HATA-15:** ileri tarihli OOO / OOS başlangıç ya da bitiş gününe gelince oda durumu değişmiyordu (Room Rack, kat hizmetleri yanlış).
    Gece kapanışı yeni güne geçince bütün odaların hizmet durumunu arıza dönemine göre günceller.
  - **HATA-16:** yönetici raporu, doluluk tahmini ve oda durumu raporu arızanın bitiş gününü de arızalı sayıyordu. Arıza [başlangıç, bitiş):
    bitiş günü oda satılabilir.
  - **HATA-17:** arıza tipi ekrandan "OOO / OOS", raporlarda "ooo" aranıyordu (SQLite'ta hiç sayılmıyordu). Tek biçim ooo / oos; eski kayıtlar
    güncellemede bir kez düzeltilir.
  - **EKSIK-21:** profil ekranındaki tip sekmeleri dar ekranda alt satıra geçer. (M.U)
- **Fatura kilidi ve Credit Bill** (testçi bulguları, Suite8 davranışı):
  - **HATA-18:** faturalanmış kayıt düzeltilebiliyor / aktarılabiliyordu (fatura ile folyo ayrışıyordu). Artık reddedilir: "Faturalı kayıt
    değiştirilemez; önce faturayı iptal edin (Credit Bill)".
  - **EKSIK-19 — Credit Bill:** fatura ekranında "Fatura iptali" (yetki `cashiering.credit_bill`): iade faturası kendi serisinden (IF000001)
    kesilir, orijinale bağlanır, orijinal iptal olur ve kayıtları serbest kalır. Cari hesaba aktarılmış fatura iptal edilemez. Folyo ekranında
    iade faturası ve iptal durumu görünür. e-fatura / Logo tarafı henüz yok (docs/03). (M.U)
- **Parti 2: döviz bozdurma ve kasa devri** (docs/19-kasa-hareketleri.md), kasa ekranında:
  - **Döviz bozdurma** (Fidelio Currency Exchange; yetki `cashiering.exchange`): otelin Cash Rate kuru, Exchange Rate Fee komisyonu,
    belge numarası ve makbuz. Kasa kapanışında döviz satırı artar, TL satırı azalır.
  - **Kasa devri** (yetki `cashiering.cash_transfer`): açılış avansı, kasaya bırakma, bankaya yatırma, başka kasiyere devir (alan kasiyer
    teslim alınca kasasına girer; teslim alınmamış devir iptal edilebilir).
  - Kapanış raporunda vardiyanın para hareketleri. (M.U)
- **Düzeltme (HATA-9): aynı kaydı iki kullanıcı aynı anda kaydedince ilkinin değişikliği sessizce kayboluyordu.** İyimser kilit
  (Suite8 "record changed by another user"): rezervasyon kartı, profil ve fiyat kodu formu açılırken kaydın parmak izi forma yazılır; o arada
  başka biri kaydettiyse kaydedilmez, "Kayıt başka bir kullanıcı tarafından değiştirildi, yeniden yükleyin." uyarısıyla forma dönülür,
  girilen değerler korunur. (M.U)
- **Düzeltme (HATA-14): profil birleştirmede geçmiş kaybı.** Bir tabloda tek çakışma olunca düşen profilin o tablodaki bütün satırları
  siliniyordu (ör. iki profil aynı rezervasyonda eşlik eden misafirse düşen profilin diğer konaklamaları kayboluyordu). Artık yalnız
  kalan profilde aynı anahtarla zaten olan satır silinir, gerisi taşınır (eşlik eden misafir, komisyon, üyelik, bağlantılar). Kalan ↔ düşen
  bağlantısı silinir (kendine bağlantı olmaz). Konaklama istatistikleri toplanır (ilk / son konaklama genişler). (M.U)
- **Blok düzeltmeleri** (testçi bulguları; Suite8 davranışı esas):
  - **HATA-11 (kritik):** opsiyon (cutoff) tarihi geçmiş blok varken gece kapanışı "toImmutable() on string" ile duruyordu; opsiyon tarihli
    bloğun düzenleme ekranı da açılmıyordu. Blok `cutoff_date`, `rooming_list_due`, `deposit_due_date`; rezervasyon `room_assigned_at`,
    `cancelled_at`, `no_show_at`; profil `privacy_notice_at` artık tarih olarak okunur (bütün modeller tarandı, başka eksik yok).
  - **HATA-12:** blok üyesinde iptal, no-show, kısaltma, tarih / oda tipi değişikliği ve geri almada "alınan" sayısı güncellenmiyordu.
    Artık hemen yeniden sayılır, oda bloğa döner; oda tipi değişince eski tipin müsaitliği de yenilenir. Kotadan alım kilit altında
    yapılır (eşzamanlı alım kotayı aşamaz).
  - **HATA-13:** açık üyesi olan blok iptal edilebiliyordu. Artık reddedilir: "Blokta açık N rezervasyon var; önce onları iptal edin ya da
    bloktan çıkarın" (EN de). (M.U)
- **Multiboard düzeltmeleri** (testçi bulguları; Suite8: pansiyon gecenin özelliğidir):
  - **HATA-5:** kişi sayısı, çocuk, oda tipi ya da tarih değişince geceler yeniden kurulurken elle değiştirilmiş gece pansiyonu
    fiyat kodununkine dönüyordu. Artık kalan gecelerin pansiyonu korunur; uzatmada yeni geceler son gecenin pansiyonunu, öne çekilen
    giriş fiyat kodunun pansiyonunu alır. Pansiyonu yalnız fiyat kodu değişikliği sıfırlar. İptalden geri almada da korunur.
  - **HATA-6:** gece kapanışı fiyat kodunun paketini yazıyordu; artık gecenin pansiyonunun elemanları yazılır (kayıtta package_id gecenin
    pansiyonu). Gecede pansiyon yoksa fiyat kodununki.
  - **HATA-7:** Fidelio aktarımı gecelere pansiyon yazmıyordu (öğün sayıları 0). Gecenin fiyat kodunun pansiyonu yazılır; var olan boş geceler
    güncellemede bir kez doldurulur (göç, tekrar çalışınca değişmez).
  - **EKSIK-8:** rezervasyon kartı, öğün sayıları ve ana sayfadaki gün adları dile göre (TR "Per", EN "Thu"). (M.U)
- **Düzeltme (HATA-10):** aynı Simphony isteği aynı anda iki dinleyiciye gelince ikincisi "PMS hatasi" cevabı alıyordu; kasiyer çeki başka
  ödeme tipiyle yeniden kapatabilirdi (çift tahsilat). Artık ilk kaydın cevabı aynen döner. IFC8 log yolunda da aynı. (M.U)
- **Simphony tekrar oynatma** (`pms:simphony-replay`, docs/18 §7): IFC8 logundaki istekler RS PMS kurallarından geçirilir ve Fidelio'nun
  cevabıyla karşılaştırılır: aynı / yalnız Fidelio kabul etti / yalnız RS PMS kabul ederdi / farklı misafir / farklı hesap. Hiçbir şey yazılmaz.
  `--date`, `--diff`, `--json`. (M.U)
- **Çıkış sonrası iptal reddedilir — otel kararı:** çıkış yapmış misafirin çekine gelen Simphony iptali "Guest not found" ile reddedilir,
  kapanmış folyo değişmez; kasiyer başka ödeme tipiyle kapatır, muhasebe elle düzeltir (docs/04). Testle sabitlendi. (M.U)
- **Simphony iptalleri** (doğrudan bağlantı ve IFC8 logu): kalem iptali, odaya yazılmış çekin iptali, error correct, bölünmüş ödemenin
  iptali ve oda dışı ödemenin iptali test edildi. Hepsinde folyoya doğru eksi kayıt düşüyor ve bakiye doğru kalıyor.
  - **Düzeltme:** error correct sonrası aynı tutar aynı çekte yeniden odaya yazılınca, istek önceki kaydın tekrarı sanılıyor ve yazılmıyordu.
    Arada aynı çekte başka bir kayıt varsa istek artık yeni kayıt sayılıyor.
  - Ayrıntılar: docs/04 §4.2. (M.U)
- **Düzeltme (HATA-3):** santral / TV dinleyicisi (sunucu kipi) santral yeniden bağlanırken çöküyordu: aynı turda eski bağlantı kapatılıp sonra okunmaya çalışılıyordu. Kapanmış bağlantı artık atlanıyor. (M.U)
- **Geçiş Merkezi ve paralel dönem** (docs/18-gecis-merkezi.md):
  - **Setup → Geçiş Merkezi**, tesis başına (yetki `setup.migration`).
    - Kip: Kapalı / Veri aktarımı / Paralel dönem / Geçiş tamamlandı.
    - Kaynak sistem (bugün Fidelio Suite8; bağdaştırıcı yapısıyla başka PMS eklenebilir) ve POS kaynağı.
    - Modül anahtarları ve durumları: aktarım, canlı eşitleme, IFC8, folyoya yazma, santral / TV / kapı kilidi / e-posta sessizliği,
      gece kapanışı, mutabakat e-postası.
    - Ön koşullar, geçiş gecesi kontrol listesi, değişiklik kaydı.
    - Her değişiklik denetim kaydına yazılır.
  - **Canlı eşitleme** (`pms:migration-live`, varsayılan 10 dk): Fidelio'daki giriş, çıkış, oda değişimi, iptal, no-show ve çıkış tarihi
    RS PMS'e işlenir.
    - Eşitlemeyle çıkışta ödeme istenmez, bakiye kalır.
    - Personel RS PMS'te elle yaptıysa RS PMS kazanır; fark kaydedilir.
    - İşlemlerin kaynağı (elle / eşitleme) durum geçmişinde, oda değişiminde ve folyo kapanışında tutulur.
  - **Paralel dönemde sessizlik:** santral ve TV mesajları gönderilmez ("suppressed" olarak saklanır). Onay mektubu ve ekstre e-postası
    gönderilmez. Üst çubukta "Paralel dönem" işareti görünür.
  - **Miscellaneous → Mutabakat:**
    - İçeridekiler, günün gelişleri ve çıkışları, folyo bakiyeleri.
    - POS çekleri: IFC8 ↔ RS PMS folyosu ↔ Fidelio.
    - Oda geliri: DC 100.
    - Elle yapılan deneme işlemleri.
    - Raporlar ve zamanlanmış görevlerde "Geçiş mutabakatı". (M.U)
- Düzeltme: Simphony iade çekinde kişi sayısı eksi gelir (IFC8 logunda `Covers -2`). `pms_pos_postings.covers` işaretsiz olduğu için
  MariaDB kaydı reddediyordu. IFC8 içe aktarımı o çekte takılıyor, doğrudan bağlantı "PMS hatasi" dönüyordu. Sütun artık işaretli. (M.U)
- Ön büro defterleri (docs/08):
  - **Front Desk → Logbook** (`/defter`): vardiya ve bölümler arası devir notu; iş günü ve bölüm süzgeci, metinde arama, önemli / okunmamış.
    Okuyanlar nota işlenir. Okunmamış önemli notlar ana sayfada uyarı olarak görünür. Not yalnız yazanca aynı iş günü silinir. Yetki `front_office.logbook`.
  - **Reservation → Turnaways** (`/turnaway`): karşılanamayan talep (geliş, gece, kişi, oda tipi, fiyat kodu, neden, kaynak, misafir).
    Dönem için nedene ve oda tipine göre talep ve oda-gece toplamı. Müsaitlik ekranından Alt+W ile tarih dolu açılır.
    Nedenler Kod tabloları → Turnaway nedenleri (başlangıç: NOAV, RATE, RTYP, LOC, RES, COMP, OTH).
  - **Front Desk → Luggage** (`/bagaj`): emanet bagaj; etiket no (sıradaki önerilir), parça, yer, oda numarasıyla rezervasyona bağlanır ya da adla.
    Teslimde kime verildiği yazılır; emanetteki etiket ve parça sayısı başlıkta. Yetki `front_office.luggage`. (M.U)
- Baştan sona tarama (docs/13): bütün ekranlar iki dilde, sunucu ve gerçek tarayıcıyla. Bulunan hatalar düzeltildi:
  - Tutar girişi tek kural oldu: "1.250,50", "1.000" (bin) ve "12.50" doğru okunur. Önceki hatalar:
    - Folyoya kayıt ve ödemede "1.000" 1 TL olarak kaydediliyordu; virgüllü tutar hata veriyordu.
    - Kredi limitinde "1500.50" 150.050 oluyordu.
    - Fiyat kodu fiyatında "620.50" 62.050 oluyordu.
  - Navigatörde sığmayan yan düğmeler kısaltıldı; yeni rezervasyon / hesap kısayolu Alt+N olarak gösterilir.
  - Trace bölümü "housekeeping" çevirisi eklendi.
  - Kur komutu olmayan dosyada anlaşılır hata verir.
  - Yeni betik `tests/browser/allpages.cjs`: bütün ekranları açar ve hata, taşma, çeviri anahtarı arar. (M.U)
- Fidelio aktarımı Suite8 alışkanlıklarına göre düzeltildi (otelin Node-RED raporundaki sorgu temel alındı; docs/06 §6.6):
  - Profilde ad `NAME3`'ten alınır (`NAME2` boş geliyordu).
  - TC kimlik no ve uyruk `PRO_GIYKIMBIL`'den gelir (en son geliş).
  - İptal `RESERVATIONSTATUS 3` ya da CANCEL metniyle tanınır; no-show metniyle gelen rezervasyon alınmaz.
  - Ücretsiz / house use `CHTEXT` metninden de tanınır.
  - Bakiyede pencere `POSTING_FA_ID`'den alınır.
  - Oracle oturumunda tarih biçimi sabitlenir.
  - Rezervasyon kesimi Fidelio'nun son kapanan gününe göre yapılır (gün sonu oda ücreti kuralı) ve bu gün ekranda gösterilir. (M.U)
- Fidelio aktarımı rezervasyonlar ve bakiyelerle (docs/06 §6.6): profillerden sonra rezervasyonlar (gecelik satırlar ve ek misafirleriyle) — ilk dilim içerideki misafirler, sonra geliş tarihine göre yarım aylık dilimler, yalnız iş gününden sonra ayrılanlar; dilimde RS PMS'e gelmemiş profil (sonradan açılan misafir, şirket, acenta, ek misafir) varsa önce kimlikle getirilir; ileri tarihli iptaller ayara bağlı. Hepsini yeniden aktar (geçişten önce son eşitleme). Geçiş gecesi açık bakiyeler tek seferde (pencere başına devir kaydı, kod ayardan; `pms:fidelio-sync --balances`). Dilim tablosunda ayrıntı: ek misafir, getirilen profil, gece, atlanma nedenleri, eksik kodlar. (M.U)
- Ayarlar → Fidelio aktarımı (docs/06 §6.6): profiller doğrudan Fidelio veritabanından (ODBC, PRO_ISV_PROFILEINFO, yalnız okuma) ay ay, her ay iki dilim (1–15, 16–ay sonu), eskiden yeniye aktarılır. Bağlantı ayarları (şifre şifreli), bağlantı denemesi, plan (başlangıç / bitiş ayı, tarihsiz profiller), otomatik çalışma (zamanlayıcı her N dakikada bir dilim; `pms:fidelio-sync`), sıradakini aktar, tekrar dene, dilim tablosu (okunan / yeni / güncellenen / hatalı). Dilim tek işlemde yazılır, hata olursa geri alınır; 3 başarısız denemede otomatik durur; aynı profil tekrar gelirse güncellenir. (M.U)
- Simphony veri kaynağı seçimi (Ayarlar → Simphony (POS); docs/04 §4.7): Simphony'den doğrudan ya da IFC8 log klasöründen. Log kaynağında Fidelio canlıyken IFC8'in yazdığı M87POS_SPH_IFC1_*.RTF dosyaları 10 saniyede bir okunur: Simphony'nin kayıt isteği Fidelio'nun cevabıyla eşleşir (kabul / ret ve nedeni), oda dışı ödemeler (nakit, kart → 9901 / 9902), iptal ve bölünmüş ödemeler ayrı kayıt, fiş metni çeke eklenir; her istek bir kez kaydedilir. İsteğe bağlı "folyoya da yaz" (paralel dönemde kapalı). Ekranda klasör kontrolü, son okuma, bugünkü kabul / ret toplamı, son çekler, Şimdi oku. Cron / Servisler sayfası seçili kaynağa göre (log kaynağında ayrı crontab satırı gerekmez). (M.U)
- Fiyat içe aktarıcı: dövize bağlı kodlar (USP / EUP) dövizli tutarla ve USD / EUR fiyat kodu olarak (kur hareketi sahte sezon üretmez), kod listesi (--codes) ve dışarıda bırakma (--exclude), başlıksız sekmeli yapıştırma. (M.U)
- Fidelio fiyatları rezervasyon gecelerinden (pms:import-fidelio-rates; docs/06 §6.5): PROISV sorgusunun CSV çıktısından fiyat kodu × oda tipi × kişi sayısı için gecelik en çok kullanılan tutar, hafta içi / Cuma–Cmt ayrı, sezon aralıkları; hedef yıla (2027) 1 Ocak–31 Aralık eksiksiz taşıma, kod eşleme (26 → 27), yüzde artış ve yuvarlama; önce deneme (--dry-run) tablosu. (M.U)
- Cari tahsilatlar kasa kapanışında ve kasiyer raporunda (A/R işaretli); tahsilat iptali iptali yapanın vardiyasına eksi olarak yazılır. Ekstre hesabın ekstre e-postasına gönderilebilir (yazdırma sayfası ekli, gönderim kaydedilir). Logo hedefi Tiger 3 olarak belgelendi. (M.U)
- Cari hesaplar (A/R, Cashiering → Cari hesaplar; docs/17-cari-hesaplar.md): folyoda City Ledger ödemesi cari hesaba fatura olarak düşer (hesap seçilmezse şirket / acenta / ödeyiciden bulunur, ayar açıksa açılır; askı ve kredi limiti denetimi), hesap listesi (bakiye, vadesi geçmiş, limit), hesap kartı, faturalar ve tahsilatlar, tahsilat (seçili ya da en eski faturalardan dağıtım), tahsilat iptali (ters kayıt), elle borç (açılış bakiyesi), ekstre ve hatırlatma mektubu (3 seviye) yazdırma, yaşlandırma; Raporlar → Cari yaşlandırma (gece kapanışı arşivinde de). Yeni yetki cashiering.ar. Genel ayarlar → A/R seçenekleri bağlandı. (M.U)
- Santral IFC8 loglarıyla birebir: bağlantı (LS → LD/LR → LA, dakikalık LA'ya cevap yok, LE'ye LE), yalnız santralin LR'de bildirdiği alanlar, check-in GI + RE CS3, check-out RE CS0 + GO, oda değişimi GC (RO) + iki RE, ad SOYAD...AD, dil EA, ML / DN Y / N, eşitlemede boş odalar da (GO, SF), numaralı rezervasyonsuz hesaplar (sanal oda 9000–9062, 9400 …) santrale açılıp kapanır. Simphony logu (M87POS) ile karşılaştırıldı: kasanın gönderdiği bütün mesaj türleri destekleniyor. (M.U)
- Yönlendirme (Routing) ve fatura talimatları: rezervasyon kartında fatura talimatı (HB, BB, FB, LA, TE …) ya da departman kodu → aynı rezervasyonun 2–8. penceresi, başka rezervasyon ya da rezervasyonsuz hesap; misafirin 1. penceresine gelen kayıt (elle, gece kapanışı, Simphony, santral) kendiliğinden hedefe gider. Bakiyeli check-out: Genel ayarlarda açıksa (Fidelio'da açık) bakiye misafir adına açılan yeni hesaba aktarılıp çıkış yapılır; teslim edilmemiş misafir mesajı varsa uyarılır; 0 tutarlı kayıtlar ayara göre gizlenir; kayıt tutarı uyarısı hızlı kayıt ekranında da. Gece kapanışı müsaitlik penceresini ayardaki gün kadar (365) ileri taşır; her gece eski günlükler (999 gün) silinir ve uzun süredir gelmeyen misafir (90 gün) pasif yapılır. Departman kodlarının boş arrangement kodları dolduruldu (konaklama ve pansiyon ACC, diğer gelir EXT, ödemeler CC / CAS / CL / BNK / CHE). Santralden gelen oda durumu kodları Kod tabloları → Arayüz yetkileri (tür rs) üzerinden düzenlenebilir. (M.U)
- Ayarlar → Cron / Arka plan servisleri: sunucu crontab'ına girilecek bütün satırlar tek sayfada (zamanlayıcı, kuyruk işçisi, Simphony, santral, Playroom; her biri ve tamamı için kopyala) ve her servisin durumu — çalışıyor / çalışmıyor / gerekmiyor (arayüz kapalı) ve son çalışma işareti. Servisler kısa aralıklarla "çalışıyorum" kaydı bırakır (zamanlayıcı her dakika, kuyruk 5 dakikada bir, dinleyiciler 30 sn'de bir). (M.U)
- Genel ayarlar (Ayarlar → Genel ayarlar; Fidelio Global Settings): Otel bilgileri (ad, adres, posta kodu, telefon, faks, e-posta, web, banka / IBAN, vergi dairesi / no), Billing, Cari hesaplar (A/R), Gece kapanışı ve Profil sekmeleri; varsayılanlar otelin Fidelio ekranlarından. Etkileri: içerideki misafirin uyruğu boşsa gece kapanışı durur ("Country code mandatory", Fidelio'da açık); kayıt tutarı uyarı sınırını (1.000) aşınca onay sorulur; yeni rezervasyonsuz hesapta varsayılan pazar (COG) ve kaynak, istenirse zorunlu; yeni profilde varsayılan dil (Türkçe) ve adres ülkesi; posta kodu büyük harf. Arayüzler ve Zamanlanmış görevler sayfalarında sunucuya eklenecek cron satırı (kopyala düğmesi). Çocuk yaş kategorileri çakışmasız: CA1 0–2 (ücretsiz), CA2 3–12, CA3 13–17. (M.U)
- Zamanlanmış görevler (Ayarlar → Zamanlanmış görevler; Fidelio Scheduled tasks): raporlar belli saatlerde (her gün, haftanın günleri, ayın günü) ya da gece kapanışından hemen sonra e-postayla (Excel için CSV ve yazdırma sayfası ekli) gönderilir veya sunucuya dosya olarak kaydedilir; son / sonraki çalışma, şimdi çalıştır, kopyala, çalışma kaydı ve dosya indirme. Fidelio'daki görevler varsayılan olarak eklendi (e-posta görevleri SMTP ayarlanınca açılacak şekilde kapalı). Doğum günleri: ana ekranda önümüzdeki 7 günün doğum günleri (içerideyse oda, gelecekse geliş tarihi); konaklaması sırasında doğum günü olan misafir için her sabah resepsiyona otomatik istek (Fidelio BIR). Uyandırmaya not alanı. (M.U)
- Fidelio listeleri (Ayarlar → Kod tabloları): Lost & Found grupları (Underwear … Other, saklama 180 gün; eşyada saklama bitişi, geçmişse kırmızı) ve hareket kategorileri (CLA, SEA, FAT, FAS, FGU, MAI, LET, TEL, SEN; eşyaya kategoriyle hareket yazılır); Block Status (INI, OPT, OFF, TEN, DEF, CXL — müsaitliği etkileyip etkilemediği, başlangıç olabilir mi, pickup açık mı; blok formunda durum bu koddan seçilir, pickup kapalı durumda rezervasyon alınmaz); iptal sebepleri (HEA, WEA, HOU, NOT, NO, TRA, CON, WCC; web API iptali WCC); çocuk yaş kategorileri (CA1 Baby 0–2 ücretsiz, CA2 Child, CA3 Teenager); trace tipleri (misafir isteği penceresinde seçilince bölüm ve metin dolar; yeni bölümler: rezervasyon, muhasebe). (M.U)
- Arayüzler (docs/16-arayuzler.md): santral (LG-Ericsson iPECS eMG800) ve Playroom IPTV, FIAS ile, her biri ayrı servis ve ayrı cron (`pms:interface-listen --kind=pbx` / `--kind=tv`). Check-in'de oda, ad, dil, VIP ve yetki (santral hat yetkisi COS, TV yetkisi), check-out'ta yetki kısılır (HOT), oda değişimi, ad değişikliği, mesaj lambası, rahatsız etmeyin; bağlantı yokken mesajlar kuyrukta bekler, santral isteyince ya da ekrandan yeniden eşitleme. Santralden: görüşme ücretleri folyoya (400 Telephone, aynı kayıt iki kez yazılmaz), oda telefonundan minibar, kat görevlisinin tuşladığı oda durumu (Dirty / Clean / Inspected), misafirin açtığı DND, uyandırma. Ayarlar → Arayüzler (yetki setup.interfaces), Kod tabloları → Arayüz yetkileri (HOT, LOC, NAC, NOR), rezervasyon kartında telefon yetkisi. Front Office → Uyandırma: uyandırmaları görme, kurma, iptal (santrale gider; sonuç geri gelir). (M.U)
- Dövizli gelir kodları (Fidelio "Interface Dept. Code - Currency Links"): casino departman kodları (670–672, 680–682, 690–692) USD; Simphony'den gelen tutar günün folyo kuruyla otelin para birimine çevrilir, döviz tutarı ve kur kayıtta saklanır, kredi limiti çevrilmiş tutarla denetlenir; kur yoksa kayıt reddedilir. Departman kodu kartında döviz alanının açıklaması. (M.U)
- Oda özellikleri Fidelio ile aynı (MRK Markiz Koltuk, TEK Tekli Koltuk, UCL Üçlü Koltuk eklendi). OOO / OOS sebepleri Fidelio "Room Status Reason" listesi oldu (42 kod: elektrik, ısıtma / klima, boya, doğrama, sıcak / soğuk su, klozet, banyo, telefon, jaluzi, minibar, jakuzi … ; tür OOO / OOS ayrıca seçilir); önceki başlangıç listesi (TEC, AC, PLB …) kullanılmamışsa silinir, kullanılmışsa pasif. Oda listesinin tamamı (1101–2510) Fidelio ile karşılaştırıldı. (M.U)
- Oda listesi Fidelio ile satır satır karşılaştırıldı (1123–2510, 8885–8888): 1308 YMT → YMF (oda tipi sayıları Fidelio ile aynı: YMT 20, YMF 35), 2404 / 2405 açıklamaları yer değiştirmişti (2404 French, 2405 Twin; yatak özellikleri düzeltildi). Canlıda migration odaları düzeltir ve müsaitliği bir yıl yeniden hesaplar. (M.U)
- Fidelio kod listeleri varsayılan veri oldu (Ayarlar → Kod tabloları'ndan düzenlenir): pazar grupları Fidelio kodlarıyla (AGT, CAS, CRP, IND, FOO, HUC; pasif "Other" alınmadı, RCK grupsuz); VIP kodları Fidelio'daki etkin 1–6 (her biri ayrı renk; V1 / V2 / V3 / CIP kaldırıldı, pasif 0 ve 11–16 alınmadı); Petty Cash kodları (12); cari hesap tipleri (CMP, AGT, IND); Oracle indirimleri (503 BB, 505 HB, 507 FB, 511 CASINO, 513 COMP, 509 MARKETING; rezervasyon kartında seçilir); Arrangement kodları (ACC, EXT, CC, CAS, CL, BNK, CHE; departman kodu kartında öneri listesi); ürün grupları (MIN, MAS, QMA, KUA); fatura talimatları departman kodlarıyla (A, TE, FP, HB, RB, FB, BB, LA). Profil tipleri (I, C, T, S, V, M, B, CON): profil ekranının sekmeleri ve adları bu tablodan; yeni türler tedarikçi, toplantı organizatörü, rezervasyonu yapan, irtibat kişisi. (M.U)
- Pazar kodları otelin Fidelio listesine döndü ve varsayılan oldu: 7 pazar grubu (AGENCY, CASINO, CORPORATE, INDIVIDUAL, FOREIGN MARKET, Other, HOUSE & COMP) ve 18 pazar kodu (AGI, CAS, COG, IND, WLK, FOO, FOA, FOB, FOI, RCK, CMP, HUS, DOY, DOS, DOK, ISK, MSU, DAK) gruplarına bağlı. Güncellemede bir kez ad / grup / sıra Fidelio'daki haline döner, listede olmayan kodlar pasif olur (silinmez); sonraki güncellemeler ekrandaki değişikliklere dokunmaz. (M.U)
- Varsayılan VIP seviyeleri: V1 Standart VIP / Sadık misafir, V2 Kurumsal VIP / Acente yetkilisi, V3 Üst düzey VIP / Protokol, CIP Commercially Important Person (kod en çok 3 karakter; renkli; yalnız eksikse eklenir, Ayarlar → Kod tabloları → VIP seviyelerinden değiştirilir). (M.U)
- Canlı test (temiz kurulum, tarayıcıyla): Quick Reservation → kart → onay mektubu → oda → check-in → kat hizmetleri isteği → tablette tamamlandı → gece kapanışı → ödeme → check-out → tablette temizlik. Düzeltmeler: kod tablolarında alan uzunlukları veritabanıyla aynı (pazar / kaynak / kanal / VIP 3 karakter; "MAIL" 500 hatası), rezervasyon kartında oda seçili oda tipinden olmalı (sunucu denetimi), kat hizmetlerine açılan istekler tablette (İstekler sekmesi, oda kartında rozet, Tamamlandı). (M.U)
- Kat hizmetleri tablet ekranı: yeni roller HKT (kat şefi: durum, işaret, OOO / OOS, arıza bildirimi) ve HKA (kat görevlisi: durum, işaret, arıza bildirimi); rezervasyon yetkisi olmayan kat hizmetleri kullanıcısı girişte doğrudan tablet ekranına gider; tablette 2–3 sütun, üstte kullanıcı ve Çıkış; "Hepsi" sekmesi düzeltildi; TU kodunun adı Touch Up; seeder kat hizmetleri kodlarının adlarının üzerine yazmaz. (M.U)
- Kat hizmetleri OOO / OOS: tür ve sebep ayrı başlıklı; sebep listesi türün tekrarı değil (teknik arıza, klima, tesisat, elektrik, tadilat, derin temizlik, ilaçlama, diğer); eski OOO / OOS sebepleri pasif. (M.U)
- Gece kapanışı iş gününü bugünün (otelin saat dilimi) ilerisine götürmez: iş günü bugüne eşitse kapanış çalışmaz, ekranda uyarı çıkar, düğme kapanır (art arda çalıştırınca ileri tarihe gitme hatası). (M.U)
- Bütün tablolar pms_ önekli: users, sessions, cache, cache_locks, jobs, job_batches, failed_jobs, password_reset_tokens yeniden adlandırıldı (migration 2026_11_30_100000; yabancı anahtarlar ve PROISV görünümleri taşınır), Laravel'in geçiş kayıt tablosu migrations → pms_migrations (migrate başlamadan kendiliğinden). Mevcut kurulumda veri kaybı yok; güncelleme betiği yeterli. (M.U)
- Paylaşımlı oda (Share): rezervasyon kartında onay numarasıyla paylaş / paylaşımdan çık; aynı paylaşım grubundakiler aynı odaya atanabilir ve girebilir, biri çıkınca oda dolu kalır; müsaitlik ve doluluk raporlarında paylaşılan oda tek oda sayılır. (M.U)
- Eksikler giderildi: Ayarlar → Kod tabloları (pazar grupları / segmentleri, kaynak, kanal, rezervasyon tipi, VIP, sebep kodları, oda özelliği / sınıfı, blok, kat, kat hizmetleri bölümü ve kodları, hesap grupları, fatura talimatı, iptal kuralı; kullanılan kod silinmez); Reservation → Quick Reservation (oda tipine göre boş oda ve konaklama fiyatı, kartı dolu açar); 8 yeni rapor (geçmiş ve tahmin, oda bazında gelir, bireysel / grup tahmini, A/C/G özeti, fiyat dağılımı, indirim, bloklar, fiyat değişiklikleri). (M.U)
- Cashiering → Posting (hızlı kayıt): 10 satırlık tablo; oda no (içerideki misafirin 1. penceresi) ya da hesap no, departman kodu (adı ve varsayılan fiyatı kendiliğinden), adet, fiyat, açıklama, fiş no; satırların hepsi birlikte yazılır ya da hatalı satırlar gösterilip hiçbiri yazılmaz; kasiyer vardiyasına bağlanır; bugünkü hızlı kayıtlar listesi. Cashiering → Passer By: konaklamayan misafire hesap açma (folyo türü passer_by), satış / ödeme / fatura folyo ekranında; rezervasyonsuz hesaplar için "Hesabı kapat" (Alt+O, bakiye sıfır olmalı). (M.U)
- Ayar ağacındaki eksik ekranlar: Department Code Groups (ana grup / grup, tür, sıra), Taxes (oran / sabit tutar, dahil, geçerlilik tarihleri, Logo kodu; kayıtlarda kullanılmış verginin oranı değişmez — bitiş tarihi verilip yeni vergi açılır), Payment Types (ödeme kodlarının ödeme türü, dövizi, kart komisyonu, çekmece, etkinlik), Rate Categories, Rate Seasons (sezon ve tarih aralıkları; aralıklar çakışmaz), Packages (pansiyon / ek paket, öğünler, kayıt sıklığı, fiyata dahil; elemanlar: departman kodu, hesaplama, yetişkin / çocuk tutarı, allowance). Kullanılan kayıt silinmez. Düzeltme: yeni giriş ekranında Enter dil değiştiriyordu, artık giriş yapar. (M.U)
- Yeni giriş ekranı: tam ekran arka plan (otel fotoğrafı ya da varsayılan degrade), otel adı, karşılama metni ve saat; yarı saydam giriş kartı, simgeli alanlar, parola göster / gizle, Caps Lock uyarısı, dil seçimi; telefona uyumlu. Ayarlar → Giriş ekranı: arka plan görseli yükle / kaldır (JPG, PNG, WebP; en az 800 × 500, en çok 8 MB), karartma oranı, karşılama başlığı ve metni, canlı önizleme. Görsel storage/app/private/branding altında, /giris/arka-plan adresinden verilir (storage:link gerekmez). Eksik iki çeviri (common.save, res.check_out) eklendi; koddaki her sabit çeviri anahtarının dil dosyasında olduğunu denetleyen test. (M.U)
- Ayarlar → Room Types ve Rooms: oda tipleri satır içinde (kod, ad, kişi sınırları, yatak, sanal, web, etkin, sıra; kullanılan tip silinmez), odalar listesi (tipe / kata göre, pasifleri göster) ve oda formu (numara, tip, blok, kat, kat hizmetleri bölümü, kişi, temizlik puanı, sigara / engelli / sanal / etkin, özellikler). Değişiklikte müsaitlik bir yıl ileriye yeniden hesaplanır; rezervasyonu atanmış odanın tipi değişmez, oda pasif yapılamaz; geçmişi olan oda silinmez. Yeni yetki setup.rooms (SUP, IT1, FOM). Simphony dinleyicisi arayüz kapalıyken cron'da sessiz çıkar. (M.U)
- Canlı güncelleme betiği `scripts/guncelle.sh`: yedek, bakım modu, git pull, composer, migration, seeder, npm build, önbellek, Simphony dinleyicisi ve kuyruğun yeniden başlatılması; root'la çalıştırılmaz. (M.U)
- Gece kapanışı rapor arşivi: kapanışta yönetim, departman kodu toplamları, günlük gelir, kayıt dökümü, kasa, içeridekiler, açık bakiyeler ve vergi raporları kapanan günün haliyle saklanır; rapor ekranında "Gece kapanışı arşivi" tarihiyle değişmeden açılır, yazdırılır, CSV alınır. (M.U)
- Navigatörde gruplama: "Grupla" seçimi (acente / şirket, oda tipi, pansiyon, fiyat kodu, durum, uyruk, geliş günü); grup başında rezervasyon, kişi ve bakiye ara toplamı; seçim kullanıcıya özel saklanır. (M.U)
- Bloklar: gece gece kota tablosu (Alt+Q kaydet; alınan sayının altına inilemez; başlıktaki sayı değişmedikçe gece istisnaları korunur), bırakma günü (release days) alanı; gece kapanışında opsiyon tarihi geçen ya da bırakma gününe gelen gecelerin alınmamış odaları bırakılır ve genel müsaitliğe döner (kalan = kota − alınan − bırakılan); toplu çıkış (Alt+O, bugün çıkan ve bakiyesi sıfır üyeler, bakiyeli olan bildirilir). (M.U)
- Kat hizmetleri telefon ekranı (Rooms Management → Housekeeping (phone), /kat-hizmetleri/mobil): büyük oda kartları, kirli / çıkacak / gelecek / kontrollü / hepsi, kata göre süzme, dokunarak durum ve işaret, arıza bildirimi (teknik servise misafir isteği olarak); misafir adı gösterilmez. (M.U)

- Küçük işler (docs/14 #13–15): rezervasyon kartında Walk-in işareti (yeni kartta ?walkin=1 ile işaretli gelir; House Status walk-in sayısı); Multiboard'da "Pansiyon farkını fiyata yansıt" — eski ve yeni pansiyonun paket değeri farkı (elemanlar × gecenin kişi sayısı) kaydı atılmamış gecelerin fiyatına eklenir, gece elle fiyat olur, mesajda toplam fark; envanter kalemi (Inventory) fiyatı ve departman kodu tanımlıysa her gece kapanışında adet × fiyat 1. pencereye yazılır (aynı gece bir kez). (M.U)

- Raporlar (Miscellaneous → Reports, Ctrl+Shift+R / Alt+Shift+R): rapor ağacı ve arama, süzgeçler, F10 göster, yazdır (A4, geniş raporlar yatay), Excel için CSV. 18 rapor: Arrivals, Departures, In House, No Show / Cancellations, uyruğa göre; Free Rooms, Room Status by Floor, OOO / OOS; Occupancy Forecast, Manager Report (gün / ay / yıl, geçen yıl); departman kodu toplamları, günlük gelir, kayıt dökümü, kasa raporu, açık bakiyeler, vergi; fiyat koduna göre rezervasyonlar, fiyat farkı. Grup başına yetki (reports.front_office / housekeeping / occupancy / finance; roller seeder'da). docs/10 §10.0. (M.U)

- Fidelio veri aktarımı: `php artisan pms:import-fidelio {klasör}` — PROISV CSV'lerinden profiller (adres, iletişim, şifreli kimlik belgesi, birleştirme bağı), kesim tarihinden sonraki rezervasyonlar ve gece satırları (beklenen, içeride, bekleme listesi, teklif, istenirse iptal; çok odalı satır bölünür; onay no Fidelio numarası), ek misafirler, içerideki misafirlerin pencere bazında açık bakiyesi (879 devir). --dry-run, --only, --from, eslesme.json ile kod çevirisi, tekrar çalıştırılabilir, doğrulama raporu (sayılar, tutarlar, eksik kodlar, hatalar). Ülke listesi 260 ülkeye tamamlandı (ISO 2/3, İngilizce / Türkçe). docs/06 §6.4. (M.U)

- Yedekleme ve sunucu kurulumu: `php artisan pms:backup` (MySQL / MariaDB'de tutarlı mysqldump, SQLite'ta dosya kopyası; gzip; BACKUP_PATH, ikinci yere kopya BACKUP_COPY_PATH, BACKUP_KEEP_DAYS'ten eskileri siler; parola komut satırına yazılmaz), her gece 04:15 ve gün içinde 4 saatte bir zamanlanmış. docs/15-sunucu-kurulum.md: gerekenler, .env canlı değerleri, Nginx HTTPS, cron, Supervisor (Simphony dinleyicisi, kuyruk), güvenlik duvarı, binlog, geri yükleme denemesi, güncelleme adımları, canlıya geçiş kontrol listesi. (M.U)

- Kişisel veri (KVKK / KKTC 89/2007): profil kartında "Anonimleştir (KVKK)" — misafirin talebiyle ad, iletişim, adres, kimlik belgeleri, kart ve kişisel alanlar silinir, profil "Anonim #no" olarak kalır; rezervasyon, folyo, fatura ve istatistik korunur; güncel / ileri rezervasyonu olan anonimleştirilemez; değişiklik kaydındaki eski değerler de temizlenir. Rezervasyon seçeneklerinde saklama süresi (yıl); `pms:anonymize-profiles` (--dry-run, --years) her ayın 1'inde süresi dolanları anonimleştirir (0 = kapalı). (M.U)

- Depozito / ön ödeme takibi: rezervasyon kartı Credit Card sekmesinde depozito istekleri (son tarih, tutar, döviz); folyoya depozito koduyla (992) ödeme atılınca en eski bekleyen istek kendiliğinden "ödendi" olur, elle ödendi / iptal de yapılır; rezervasyonda bekleyen toplam ve en yakın son tarih tutulur; navigatörde "Depozitosu geciken" görünümü; değişiklik kaydına yazılır. (M.U)

- Servis hata mesajları dil dosyasında (pms.err, 63 mesaj): rezervasyon, folyo, kasa, kat hizmetleri, gece kapanışı, outlet, departman kodu, vergi, kur, blok ve sabit ücret kuralları artık arayüz diline göre İngilizce ya da Türkçe. Yeni test: iki dil dosyasının anahtarları eşit olmalı. (Simphony protokol hataları yalnız loga yazıldığı için Türkçe kaldı.) (M.U)

- Değişiklik kaydı (audit log): rezervasyon, profil, fiyat kodu ve fiyat detayı, blok, folyo / hesap, departman kodu, kullanıcı, arıza kayıtlarında oluşturma / değişiklik (yalnız değişen alanlar, eski → yeni) / silme kendiliğinden yazılır; rol yetkileri (eklenen / çıkarılan), kullanıcının rolü, şifre sıfırlama, rezervasyon seçenekleri, overbooking ve profil birleştirme ayrıca yazılır. Kullanıcı, iş günü, IP ile. Şifre ve token özetleri yazılmaz. Rezervasyon kartı Notlar sekmesinde "Değişiklikler"; Ayarlar → Değişiklik kaydı ekranı (tarih, kayıt türü, kayıt no, kullanıcı süzgeci; yeni yetki setup.audit: SUP, IT1, FOM, ACC, GMH). (M.U)

- Reinstate (Alt+I) ve Undo Check-in (Alt+U) navigatörde: iptal / no-show rezervasyon geri alınır (geliş geçmişse bugüne çekilir, geceler yeniden kurulur, elle fiyatlar korunur, önceki durumuna döner); yanlış giriş, giriş günü içinde ve folyoda kayıt yoksa geri alınır (oda boşalır). İkisi de durum geçmişine yazılır. (M.U)

- Genel kontrol (docs/14-genel-kontrol.md): kod stili (pint) temizlendi, eksik iki çeviri eklendi, yetki ve tesis ayrımı denetlendi. Düzeltmeler: **overbooking** — rezervasyon kartı artık müsaitliği aşan kaydı geri alır ve uyarır; yeni Reservation → Overbooking ekranında oda tipi × gün izin verilen fazla satış (hücre hücre ya da dönem için); sınır içi kayıt uyarısız, sınır üstü yalnız `reservations.overbooking` yetkisiyle "Yine de kaydet"; yalnız not gibi değişiklikler engellenmez; web sitesi müsaitliğin üstüne satmaz. Erken çıkışta çıkış tarihi bugüne çekilir. (M.U)

- Rezervasyon kartının boş sekmeleri tamamlandı: Features (Ctrl+6) — oda tercihleri (deniz manzarası, sigara içilmeyen …) ve bu özelliklerin hepsine sahip, konaklama boyunca boş, arızasız odalar; odaya tıklayınca Rezervasyon sekmesinde seçilir. Credit Card (Ctrl+7) — garanti kartı: kart sahibi, tür, yalnız son 4 hane, son kullanma (tam numara girilirse reddedilir; kart numarası ve CVV saklanmaz), kaldırma. Inventory (Ctrl+2) — sayılı kalemler (bebek yatağı, ek yatak …) tarihlerle, her gece için stok denetimiyle; Ayarlar → Envanter kalemleri ekranı (kod, ad, toplam adet, fiyat). Packages (Ctrl+4) — fiyat kodunun pansiyon paketi ve içeriği (departman kodu, hesap, yetişkin / çocuk tutarı); ek ücretler Fixed Charges'ta. Migration: pms_reservation_features. (M.U)

- Ekran ve klavye kabul testi (inceleme önerisi 7): tests/browser/sweep.cjs (30 ekran × 1093 / 1280 / 1366 / 1920 px: taşma, sığmayan düğme, JS hatası) ve tests/browser/keys.cjs (yalnız klavyeyle 17 adımlık ön büro akışı); sonuçlar docs/13-kabul-testi.md. Bulunan sorun: yan düğmelerde kısayol etiketi sığmıyordu — yan düğmeler sıkılaştırıldı. (M.U)

- Web sitesinden rezervasyon (Web API v1.1): POST /api/v1/reservations (fiyat PMS'te hesaplanır, müsaitlik ve fiyat kodu kuralları denetlenir, external_reference ile tekrar denemede aynı rezervasyon döner, aynı e-postalı profil yeniden kullanılır), GET /api/v1/reservations/{onay no}?last_name= (durum), POST …/cancel (giriş gününden önce iptal). Kodlar Ayarlar → Rezervasyon seçenekleri → Web sitesi rezervasyonları (rezervasyon tipi, pazar, kaynak, kesin / opsiyon); boşken kapalı (503). Navigatörde "Web (7 gün)" görünümü. docs/11-web-api.md §11.5. (M.U)

- Misafir istekleri ve şikâyetler (Front Desk → Guest Requests; Elektraweb görev yönetimi): oda numarasıyla kayıt (odadaki içerideki misafir ve rezervasyon kendiliğinden bağlanır) ya da serbest (lobi vb.); tür (istek / şikâyet), sorumlu departman (ön büro, kat hizmetleri, teknik servis, yiyecek içecek, concierge, spa, misafir ilişkileri, güvenlik), öncelik, son gün ve saat. Sekmeler: Açık, Gecikmiş, Benim açtıklarım, Kapanan (7 gün), Hepsi; departman süzgeci. Alt panelde işlem: Başla, Tamamlandı, İptal, Yeniden aç (notla), not ekle; bütün geçmiş kullanıcı ve saatle. Son saati geçen açık işler kırmızı, üst çubukta "n geciken istek" uyarısı. Yeni yetki front_office.requests. Fidelio Messages / Locator değildir. Migration: pms_traces alanları, pms_trace_logs. (M.U)

- Oda planı: hızlı kayıt (Elektraweb Oda Planı) — içerideki misafirin çubuk menüsünde "Hızlı kayıt" (P): departman kodu, tutar, adet, açıklama; folyoya gitmeden 1. pencereye yazılır (vergi, vardiya, yetki kuralları folyodaki gibi). Oda tipine göre gruplama (Alt+T): odalar tip sırasıyla, her tipin başında ad ve oda sayısı. (M.U)

- Navigatör kolonları kullanıcıya özel (Fidelio grid gibi): Kolonlar (Alt+K) penceresinde kolon seç / gizle, ↑ ↓ ile sırala, alt panel yüksekliği (gizli / küçük / orta / büyük), Varsayılan. Varsayılanda Gece ve Fiyat kodu kapalı (alt panelde görünür) — dizüstü ekranda yatay kaydırma olmaz. Tercihler users.preferences'ta (migration). (M.U)

- Ön büro aksiyonları: kontrol panelindeki bugün gelecek / çıkacak satırlarına tıklayınca (ya da satırda Enter) işlem menüsü — rezervasyon kartı, oda ata (odası yoksa), giriş G (odası varsa), folyo / ödeme B, çıkış O, onay mektubu L, navigatörde aç N; ↑/↓ satır ve menüde gezinme, Esc kapatır. Navigatörde yeni operasyon görünümleri: Opsiyon / bekleme, İptal (bugün iptal edilen ya da gelişi bugün ve sonrası), No-show (son 7 gün); çıkış günü gelmiş misafir için Check Out düğmesi (Alt+O, folyoya gider). (M.U)

- Tipografi ve görsel hiyerarşi (inceleme önerisi): Inter yazı tipi projeye gömülü (sunucuda internet gerekmez; Türkçe karakterler dahil), gövde 14 px, tablolar 13.5 px, etiketler 12.5 px, satır aralığı 1.45; kalınlık azaltıldı (yarı kalın 580, tablolarda ad sütunu ve seçili satır 500), rakamlar tablo hizalı. Pencere başlıkları koyu mavi yerine beyaz zemin + ince marka çizgisi, ikinci bilgi gri. Giriş alanları ve düğmeler 32 px; sağ komut sütunu biraz genişletildi, uzun düğme adları taşmaz. Önce / sonra: docs/ekran/tipografi-*.png. (M.U)

- Rezervasyon iptali navigatörden (Alt+X): seçili gelmemiş rezervasyon için pencere, iptal nedeni zorunlu (Misafir, Acenta, Tarih değişti, Fiyat, Mükerrer, Otel iptali, Diğer); iptal numarası verilir, oda ve geceler boşalır, durum geçmişine nedenle yazılır. Önceden soluk "yakında" etiketiydi. (M.U)

- Profil birleştirme (Profiles → Alt+M): olası mükerrer profiller (aynı ad, soyad + doğum tarihi, aynı telefon / e-posta, aynı kimlik belgesi) ya da adla aranan profil; hangi profilin kalacağı seçilir, onay sorulur. Bütün bağlantılar (rezervasyonlar — misafir / şirket / acenta / kaynak / grup, bloklar, folyo ödeyeni, faturalar, kayıtlar ve diğer bütün tablolardaki profil bağlantıları) kalan profile taşınır; eksik iletişim, adres ve belgeler eklenir, boş alanlar doldurulur; kara liste korunur. Birleşen profil "merged" olur, merged_into_id ile kalanı gösterir, listelerde görünmez. (M.U)

- Kirli odaya giriş ayarı (Rezervasyon seçenekleri): izin ver / uyararak izin ver (varsayılan) / izin verme. "İzin verme"de kirli ya da Pick Up odaya giriş yapılamaz (navigatör, oda planı, toplu grup girişi); "uyar"da giriş yapılır, uyarı çıkar. (M.U)
- Oda değişim nedeni ve listesi: içerideki misafirin odası kartta değişirken neden seçilir (Misafir isteği, Upgrade, Arıza, Gürültü, Otel kararı, Diğer — reason codes, kategori room_move); Front Desk → Room Moves: tarih aralığında oda değişimleri (eski / yeni oda, tip değişimi, kullanıcı), neden sonradan da girilebilir (oda planında sürükleyerek yapılan değişimler için). (M.U)

- Fatura yeri kuralı (otel teyidi): anlık (bireysel) müşterilerin faturası PMS'ten, cari hesapların faturası Logo'dan kesilir. Folyonun ödeyeni şirket / acenta / kaynaksa ya da folyo City Ledger ile kapatılmışsa fatura penceresinde uyarı çıkar ve PMS faturası kesilmez; gerekirse "Yine de PMS'te fatura kes" işaretlenir. (M.U)

- Dövizli ödeme: folyoda ödeme formunda döviz seçimi; tutar dövizde girilir, nakitte günün Cash Rate'i (yoksa Posting Rate), kartta Posting Rate ile TL'ye çevrilir; döviz tutarı ve kur kayıtta saklanır, açıklamaya yazılır (ör. "900 Cash EUR 100,00 × 39,0000"). Kuru olmayan dövizde uyarı. (M.U)
- Kasiyer ve vardiya (Cashiering → Close Cashier): her kullanıcının kasiyer kaydı ilk kayıtta açılır; folyoya elle kayıt / ödeme ilk atıldığında vardiya açılır, kayıtlar vardiyaya bağlanır. Kasa kapanışı ekranı: ödeme kodu × döviz sistem toplamı (TL karşılığıyla), sayılan tutar (boş = sistem), fark, not; kapanınca kasa raporu (yazdırılır). Son vardiyalar listesi; yeni yetki cashiering.shifts ile bütün kasiyerlerin vardiyaları ve raporları (SUP, IT1, FOM, FOS, ACC, AUD). (M.U)
- Folyo yazdırma (Alt+F, bilgi amaçlı döküm: kalemler, borç / ödeme, bakiye, KDV kırılımı, imza alanları) ve fatura kesme (Alt+I): alıcı adı, vergi dairesi / no, adres profilden gelir, değiştirilebilir; pencerenin faturalanmamış harcamaları faturaya girer ve tekrar faturalanamaz; numara "invoice" serisinden boşluksuz; fatura yazdırma (net, KDV oranına göre matrah ve KDV, genel toplam, ödenen). Folyo ekranında kesilen faturaların bağlantısı. Ortak A4 yazdırma düzeni (Ctrl+P, Esc). (M.U)

- Oda planından işlemler: rezervasyon çubuğuna tıklayınca (ya da seçip Enter) menü — rezervasyon kartı, folyo / ödeme (B), giriş (G, bugün gelen ve odası atanmış), çıkış (O, çıkışı gelmiş içerideki). Sürükle-bırak: çubuğu başka odaya ve / veya tarihe taşıma, sağ kenarından çekerek çıkış tarihini değiştirme (onay sorulur; içerideki misafirin girişi değişmez; dolu / çakışan / arızalı odaya taşınamaz, hata olursa hiçbir şey değişmez); boş hücrelerde sürükleyerek o oda ve tarihlerle yeni rezervasyon. (M.U)
- Müsaitlik ekranı (Reservation → Availability): oda tipi × gün satılabilir oda (7 / 14 / 21 / 31 gün), altta müsait, satılan, opsiyon, blokta kalan, arızalı ve doluluk %; az kalan sarı, biten kırmızı; sayıya tıklayınca o tip ve tarihle yeni rezervasyon. (M.U)

- Blok / grup rezervasyonu (Reservation → Block Reservation / Group Reservation): blok listesi (güncel / geçmiş / iptal, kod / ad / acenta araması); blok kartı (kod, ad, grup ya da kontenjan, opsiyonlu / kesin / iptal, acenta / şirket, geliş–çıkış, opsiyon tarihi, sözleşme no, fiyat kodu, pazar, kaynak, not; oda tipine göre gecelik oda sayısı). Grup bloğunda grup profili kendiliğinden açılır. Blok ekranı: oda tipine göre kota / alınan / kalan; bloktan rezervasyon açma (oda tipi, adet, kişi, rezervasyon tipi, tarihler, isim listesi — her satıra bir misafir; isim yoksa grup adıyla), kotayı aşamaz ve blok tarihleri dışına çıkamaz; üyeler listesinde toplu işlemler: boş-temiz odaları otomatik atama, toplu giriş, ana hesaba yönlendirme / kaldırma. Ana hesap (master): grup adına rezervasyonsuz hesap; yönlendirilen üyelerin oda ve pansiyon ücretleri gece kapanışında bu hesaba yazılır (routing). Kota müsaitliğe işler. Rezervasyon kartında blok bağlantısı. Migration: pms_blocks.master_folio_id. (M.U)

- Ön büro kontrol paneli (ana sayfa; rezervasyon ya da kat hizmetleri yetkisi olana): girişler, çıkışlar, içeride, bu gece doluluk, ortalama fiyat, boş oda, boş kirli oda, bekleyen odalar kutuları (tıklayınca ilgili liste); 14 günlük doluluk tahmini (satılan, opsiyon, arızalı, boş, %); son kapanan günün doluluk ve gelirleri (gece kapanışı istatistiği, net); bugün gelecekler (ETA, oda kirliyse uyarı, kuyrukta) ve bugün çıkacaklar (ETD, gecikmiş). VIP ve kara liste işaretli. Telefonda tek sütun. (M.U)

- Fixed Charges (rezervasyon kartı, Ctrl+8): rezervasyona sabit ücret (departman kodu, açıklama, adet, tutar, sıklık: bir kez / her gece / haftalık, başlangıç–bitiş, folyo penceresi); tarihler konaklama geceleri içinde olmalı, ödeme kodu seçilemez, kodun varsayılan fiyatı tutara gelir. Gece kapanışı (Oda, paket ve sabit ücretler adımı) o geceye düşen ücretleri kendiliğinden ilgili folyo penceresine yazar; aynı gece ikinci kez yazılmaz. Geliş / çıkış saati (ETA / ETD) kartta; çıkış saati seçenekteki saatten sonraysa kartta ve navigatörde "Late C/O" işareti (ücreti Fixed Charge "bir kez" ya da kasadan kayıtla alınır). (M.U)

- Kara liste profil kartına geri eklendi: "Blacklisted" kutusu ve nedeni (zorunlu); kara listeden çıkınca neden silinir. Rezervasyonda profil aramasında kara listedeki misafir kırmızı ve nedeniyle görünür, rezervasyon kartında uyarı çıkar (rezervasyon engellenmez). Profil aramasında pasif profiller gelmez. (M.U)

- Profil kartı Fidelio'daki kullanılan alanlara göre: Yeni (Alt+N) önce Select Profile Type penceresi; kart tek sayfada Fidelio Profile + More Fields alanları — pozisyon, departman, mektup hitabı, doğum yeri, evlilik yıldönümü yeni; Active? kutusu; kimlik belgeleri (Personal Documents: pasaport, kimlik, KKTC / TC kimlik, ehliyet; numara şifreli saklanır). Kullanılmayan alanlar (meslek, pazarlama izni, kara liste nedeni) karttan kaldırıldı; eski kara liste kayıtları korunur. Ekranlarda açılan pencereler için genel yapı (data-modal). Migration: pms_profiles.position, department. (M.U)

- Simphony satış kalemleri (Sales Itemizers) otelden alındı: 1 Yiyecek, 2 İçecek, 3 Alkollü içecek, 4 Diğer, 5 Tobacco, 6 Spa, 7 Laundry, 8 Kuaför. Her outlet için departman kodu eşlemesi: yiyecek → FOOD, içecek ve alkollü içecek → BVRG, diğer → outlet'in Other kodu, tobacco 470 (Byblos 720), spa 513, laundry 510, kuaför 640. Test eklendi. (M.U)

- Oda durumu kuralları otel teyidine göre: oda yalnız check-out'ta ve oda değişiminde (eski oda) Dirty olur; girişte ve gece kapanışında kat durumu değişmez (Rezervasyon seçenekleri varsayılanları "No Action"). Oda değişiminde durum değişim saati de yazılır. 1308 = YMT teyit edildi; teyit bekleyen kayıtlar docs/eksikler.md'de ayrı "Teyit edilecekler" bölümünde. (M.U)

- Profiller (Fidelio Customer Relation → Profiles, Ctrl+P): Bireysel / Şirket / Acenta / Kaynak / Grup sekmeleri (Alt+1–5), ad / vergi no / IATA, şehir, telefon ya da e-posta ile arama; seçili profilin özeti ve konaklama geçmişi (misafir ya da şirket / acenta / kaynak / grup olarak). Profil kartı: bireyselde soyad, ad, unvan, cinsiyet, hitap, doğum tarihi, meslek, uyruk, dil, kimlik/pasaport no, VIP; şirket ve acentada firma adı, vergi dairesi ve no, IATA, komisyon, varsayılan pazar / kaynak / fiyat kodu; cep, telefon, e-posta, adres; pazarlama izni, posta / e-posta gönderme, kişisel veri, durum (aktif / pasif / kara liste ve nedeni). Yeni yetkiler profiles.view, profiles.edit. Düzeltme: sonradan eklenen yetkiler (kullanıcılar, rezervasyon seçenekleri, kurlar, fiyatlar, PM hesabı, Lost & Found, profiller) ilk kurulumda roller oluşmadan atanmaya çalışılıyordu; artık roller oluştuktan sonra verilir. Her yetkinin rol ekranında iki dilde adı var (testle denetlenir). Testler SQLite ve MySQL'de geçti. (M.U)

- Multiboard (çoklu pansiyon): pansiyon tiplerinin öğünleri (BB kahvaltı; HBD kahvaltı + akşam; HBL kahvaltı + öğle; FB ve ALL üç öğün); rezervasyonun her gecesi kendi pansiyonunu tutar (başlangıçta fiyat kodunun pansiyonu, mevcut geceler de dolduruldu). Rezervasyon kartında Meal Plan sekmesi (Ctrl+0): gece gece pansiyon ve öğünler, seçili gecelerin pansiyonunu değiştirme (kalış ortasında BB → HB gibi; oda fiyatı değişmez). Öğün sayıları ekranı (Reservation menüsü): gün gün kahvaltı / öğle / akşam yetişkin ve çocuk sayısı, pansiyona göre oda-gece; giriş günü, çıkış günü ve günübirlik öğünleri rezervasyon seçeneklerindeki Fidelio varsayılanlarına göre (Rocks: giriş günü akşam, çıkış günü kahvaltı ve öğle), ara günlerde kahvaltı önceki gecenin pansiyonundan. Testler SQLite ve MySQL'de geçti. (M.U)

- Queue Rooms (Fidelio, Front Desk menüsü): bugün gelen misafir odası hazır değilse navigatörde Alt+Q ile kuyruğa alınır; Bekleyen odalar ekranı oda durumunu (hazır = boş ve temiz / kontrol edilmiş, arızasız), kuyruğa alınma saatini ve bekleme süresini gösterir, dakikada bir yenilenir; oda hazır olunca Alt+G ile giriş, Alt+E oda atama, Alt+D kuyruktan çıkar. Üst çubukta "Kuyruk n · hazır m" uyarısı (hazır oda varsa yeşil); girişte kuyruktan kendiliğinden çıkar. Rezervasyon seçeneklerindeki Queue Rooms ayarına bağlı. Testler SQLite ve MySQL'de geçti. (M.U)

- Rooms Management: Out of Order listesi (güncel / planlanan / geçmiş sekmeleri Alt+1–3, OOO/OOS ve oda süzgeci, yeni arıza Alt+N, kaldır Alt+R; kat hizmetleri kurallarıyla: dolu odaya OOO girilmez, çakışma kontrolü), Room History (oda numarasıyla: kalan misafirler, o odadaki gece ve oda geliri, oda durumu değişiklikleri, arızalar, oda değişiklikleri; tarih aralığı). Housekeeping ekranına Fidelio'daki alt durum çubuğu (satılabilir oda, beklenen/gerçekleşen giriş-çıkış, oda değişikliği, doluluk ve %, bu gece boş, bu gece içeride). Arıza bitiş tarihi her yerde oda açılış tarihi olarak gösterilir. Testler SQLite ve MySQL'de geçti. (M.U)

- House Status (Fidelio Ctrl+H, Rooms Management menüsü): Total (toplam, satılabilir oda), Movement (beklenen / gerçekleşen giriş, odası atanmış giriş, beklenen / gerçekleşen çıkış, günübirlik, walk-in, aynı gün rezervasyon, oda değişikliği, erken çıkış, şu anki doluluk ve yüzde — oda / kişi / çocuk), Housekeeping (temiz / kirli dolu-boş, OOO, OOS, bekleyen odalar), End of Day (bu geceki ortalama oda fiyatı brüt / net ve kişi başı, bu gece boş, kontenjan / grup / bireysel, bu gece içeride). "Çocukları kişiye ekle" ve "günübirlikler dahil" seçenekleri; aşağı oklar ilgili listeyi açar; 5 dakikada bir kendini yeniler (F5 hemen). Rezervasyon ya da kat hizmetleri yetkisi olan görür. Testler SQLite ve MySQL'de geçti. (M.U)

- Lost & Found (Fidelio "Lost & Found Items", Front Desk menüsü): solda kayıp, sağda bulunan eşyalar; her listede süzgeç (tarih, grup, eşya metni, oda, ortak alan, kaybeden/bulan, eşleşenler ve kapananlar dahil). Yeni kayıp (Alt+L) / bulunan (Alt+F): eşya, grup, tarih-saat, oda, ortak alan, yer, kişi, iletişim, saklama yeri, not; numara L000001 / F000001. Alt+M ile kayıp ↔ bulunan eşleştirme, eşleşmeyi kaldırma, teslim (kime) ya da imha/bağış ile kapatma (eşleşen kayıt da kapanır), geçmişe not; her adım hareket geçmişinde (işlem, zaman, kullanıcı, not). Kapanmış eşya düzenlenmez, eşleşmiş ya da kapanmış eşya silinmez. Eşya grupları ve ortak alanlar başlangıç listesiyle yüklendi. Yeni yetki front_office.lost_found. Messages + Locator kullanılmayacağı için menüden ve Quick Keys'ten (Ctrl+M) kaldırıldı. Testler SQLite ve MySQL'de geçti. (M.U)

- Web API v1 (otelin web sitesi ayrı proje; bilgileri PMS'ten okur): istemci anahtarı (pms:api-client, yalnız SHA-256 özeti saklanır, kapatılabilir), dakikada 120 istek; GET /api/v1/room-types, /rate-codes (yalnız "Online / Web" işaretli aktif kodlar), /availability (tarih, yetişkin, çocuk yaşları → oda tipi başına müsait oda ve fiyat kodu başına gece gece fiyat, toplam, dövizse TL karşılığı). Fiyatlar PMS'in rezervasyon hesabıyla aynı; satış dönemi, en az/en çok gece, erken rezervasyon günü ve oda kapasitesi uygulanır. Belge: docs/11-web-api.md. Testler SQLite ve MySQL'de geçti. (M.U)

- Fiyat kodları (Fidelio Rates / Rate Edit), Ayarlar → Rate Management: kategori ağacında fiyat kodları (Rack Rates, Agent Rates, 2026 / 2027 FIYATLARI), sağda Fidelio'daki gibi özet; Rate sekmesi alanları (kod, açıklama, folyo metni, pazar, kaynak, satış başlangıç/bitiş, en az/en çok gece, ücretsiz türü, departman kodu ve hafta sonu departman kodu, pansiyon tipi, para birimi, erken rezervasyon günleri, girişte kur yenileme, hafta sonu günleri, sabit/düz fiyat, fiyatı yazdır, Online / Web, pasif); kopyala (detaylarıyla), kullanılmamış kodu sil. Rate Details: dönem, sezon, birden çok oda tipi (boşsa hepsi), belirli oda numaraları, varsayılan pazar/kaynak, geçerli günler; Prices: Default ve 1–4 yetişkin fiyatı, hafta sonu fiyatı, ek yetişkin, ek yatak, çocuk yaş kategorisi (CA1, CA2) fiyatı ve hafta sonu fiyatı. Fiyat hesabı bunlara göre (belirli oda > gün tipi > belirli oda tipi > en dar dönem; hafta sonu fiyatı; Default). Pansiyon tipleri (BB, HBD, HBL, FB, ALL), Fidelio pazar ve kaynak kodları, 2027 fiyat kodları başlıklarıyla yüklendi. Web fiyatları süzgeci. Yeni yetki setup.rates. Testler SQLite ve MySQL'de geçti. (M.U)

- Döviz kurları (Fidelio Exchange Rates): kaynak ayardan seçilir — TCMB (varsayılan), KKTC Merkez Bankası, elle. Sunucuda günlük servis (pms:fetch-exchange-rates, zamanlayıcıyla 09:05 ve 15:40) bankanın XML'ini okur, otel kurlarını kurala göre veritabanına yazar; PMS kurları yalnız kendi veritabanından okur. Döviz başına kural: dayanak (döviz/efektif alış/satış), Rate / Cash Rate / Ratecode Rate için ayrı yüzde kâr payı (+/−), bankadaki karşılığı (ör. EUP → EUR), otomatik güncelleme. Rocks varsayılanı Fidelio'daki gibi: Rate = TCMB döviz satış, Cash Rate −%5. Ayarlar → Döviz kurları ekranı: günün kurları, banka kurları, Alt+F şimdi çek, kural ve elle kur. Yeni yetki setup.exchange_rates. Testler SQLite ve MySQL'de geçti. (M.U)

- Simphony oda sorgusu kasadaki ekranlarla aynı: odadaki her misafir ayrı satır (refakatçiler "rezervasyon/profil" kimliğiyle), ad Fidelio biçiminde "SOYAD, AD Unvan", refakatçinin soyadıyla da bulunur; Guest Profile'da ülke adı ve tek harf dil kodu (T, E, G …), VIP kodu; Reservation Detail'de notlar Remarks 1–2'ye bölünür, teslim edilmemiş mesaj sayısı. Rezervasyon seçenekleri (Fidelio Global Settings → Reservation 1): giriş/çıkış ve günübirlik saatleri, girişte / çıkışta / gece kapanışında dolu odada / no-show'da oda durumu (Rocks: Dirty, Dirty, Dirty, No Action), Queue Rooms, yemek planı ve giriş / çıkış / günübirlik günü öğün varsayılanları; Ayarlar → Rezervasyon seçenekleri ekranı, yeni yetki setup.options. Testler SQLite ve MySQL'de geçti. (M.U)

- Quick Keys menüsü ve Kısayollar ekranı (F1): Fidelio'daki genel kısayollardan otelin kullandıkları — Arrivals Ctrl+A, Billing Ctrl+B, In House Ctrl+I, New Reservation Ctrl+N (tarayıcıda Alt+Shift+N), Room Rack Ctrl+L, Update Reservation Ctrl+U; House Status Ctrl+H, Messages Ctrl+M, Reports Ctrl+Shift+R ekranları gelince açılır. Kısayollar ekranı genel ve ekranlara özel bütün tuşları listeler. Ekrandaki düğme genel kısayoldan önce gelir; Ctrl/Alt+harf Türkçe klavyede de çalışır; Ctrl+Shift kısayolları ayrıldı. Menüler otelin kullandıklarına göre düzenlendi (Front Desk, Rooms Management; Attendants / Maintenance çıkarıldı). Menü açılır listelerinin menü çubuğunca kesilmesi düzeltildi; ana sayfadaki ekran listesi menüden üretilir. Testler SQLite ve MySQL'de geçti. (M.U)

- New Financial Account (PM hesabı): Ön Büro menüsünden ve navigatörün hesap süzgecinde Ctrl+N ile rezervasyonsuz hesap açma; Fidelio penceresindeki alanlar (grup, tarih aralığı, profil, hesap numarası, açıklama, pazar, kredi limiti, kaynak, sözleşme para birimi, fatura bilgisi, notlar, No Post). Numara boşsa sıradaki numara verilir; başlangıcı ileri tarihli hesap "beklenen" olur ve gece kapanışında açılır. "No Post" hesaba harcama yazılmaz, ödeme alınır. Folyo ekranında Alt+A ile hesap düzenleme. Hesap grubu "PM Accounts". Yeni yetki: cashiering.accounts (SUP, IT1, FOM, FOS, AUD, ACC). Testler SQLite ve MySQL'de geçti. (M.U)

- Kullanıcılar ve Roller ekranı (Fidelio Setup → Users / User Groups): kullanıcı listesi (kullanıcı adı, ad, baş harfler, unvan, rol, dil, son giriş, şifre değiştirmeli, pasif), yeni / düzenle (tesiste tek rol), Alt+P ile yeni geçici şifre (bir kez gösterilir, ilk girişte değiştirme zorunlu); kullanıcı silinmez, pasif yapılır. Roller: yetki listesi modüllere göre gruplu, grup başına tümünü seç, yeni / kopyala / sil (kullanıcıya verilmiş rol ve sistem yöneticisi silinmez). Kendini kilitleme koruması: kendi hesabını pasif yapamaz, kendi rolünden kullanıcı yönetimi yetkisini kaldıramaz. Yeni yetki: setup.users (Supervisor ve IT Manager rollerine verildi). Testler SQLite ve MySQL'de geçti. (M.U)

- Onay mektubunu e-postayla gönderme: mektup sayfasında misafirin e-postası (profilden) ve "Send by e-mail"; e-posta şablonla aynı metin ve görsellerle (görseller e-postaya gömülü, Outlook uyumlu tablo düzeni), konu "Reservation Confirmation – Rocks Hotel & Casino (no)". Gönderimler pms_reservation_letters'a yazılır, sayfada son gönderim görünür. SMTP bilgileri .env'de (MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_FROM_ADDRESS) otel tarafından doldurulur; boş kaldıkça gönderme kapalıdır. Yetki: reservations.edit. Testler SQLite ve MySQL'de geçti. (M.U)

- Gece kapanışı otomatik cevapları (Fidelio "Answers for Automatic Night Audit"): yeni kontroller — bakiyesi olan gelmeyen misafir, süresi dolan hesaplar (FA), açılması beklenen hesaplar (FA); her kontrolün cevabı Stop / Continue olarak ayarlanır (Rocks'ta hepsi Stop, varsayılan). Stop olan kontrolde kayıt varsa kapanış durur ve amir onayıyla geçilir; Continue'da gelmeyen misafir No Show olur, süresi dolan FA bir gün uzatılır, beklenen FA açılır. Çıkışı yapılmamış misafir ve açık kasa her zaman Stop. Cevaplar gece kapanışı ekranından night_audit.override yetkisiyle değiştirilir. Testler SQLite ve MySQL'de geçti. (M.U)

- Onay mektubu (Reservation Confirmation Letter): Rocks Hotel'in EN ve TR şablonlarıyla aynı A4 sayfa (başlık bandı, otel adres satırı, metinler, imza, alt bilgi); misafir adı, rezervasyon numarası, giriş/çıkış tarihi, gece sayısı, oda tipi, kişi sayısı, gecelik fiyat, acenta/şirket ve özel istekler rezervasyondan doldurulur. Navigatörde ve rezervasyon kartında Alt+L; dil EN/TR seçilebilir, verilmezse misafir profilinin dili. Tarayıcıdan yazdırılır ya da PDF'e kaydedilir. Metinler lang/en/letter.php ve lang/tr/letter.php'de. Testler SQLite ve MySQL'de geçti. (M.U)

- Kat Hizmetleri ekranı (Fidelio Housekeeping): Fidelio kodları (INS, CL, DI, TU; DND, NL, SO, NS, DBL) yüklendi; oda listesi (blok/kat, Vacant/Occupied, temizlik durumu, işaret, OOO/OOS, misafir, bugün giriş/çıkış), sayaçlı süzgeçler (Alt+1…8), blok ve kat süzgeci, seçili odalara toplu durum ve işaret, OOO/OOS girişi ve kaldırma (dolu ya da atanmış odaya OOO girilmez, kaldırınca oda kirli), durum geçmişi. Yetkiler: housekeeping.view, housekeeping.status, housekeeping.outage. Testler SQLite ve MySQL'de geçti. (M.U)

- Kullanıcı içe aktarma (pms:import-users): Fidelio kullanıcıları rastgele 12 karakterlik geçici şifre ve Fidelio grubuna karşılık gelen rolle açılır; şifreler kullanıcıların rol ve yetkileriyle birlikte depo dışındaki bir metin dosyasına yazılır (storage/app/private). İlk girişte şifre değiştirme zorunlu (en az 8 karakter, harf ve rakam, eskisinden farklı); kullanıcı adına tıklayarak şifre değiştirme. Kullanıcıya baş harfler ve unvan alanları. Testler SQLite ve MySQL'de geçti. (M.U)

- Rocks Hotel'in gerçek odaları Fidelio'dan: 10 oda tipi (EMF, EMT, ESU, EST, ESF, YSF, YST, YMT, YMF, YSU), 155 aktif oda (açıklama, kat, kişi sayısı; süresi bitmiş odalar pasif), A/B blokları, 7 kat, oda özellikleri (Sea View, Mountain View, French/Twin Bed, Non Smoking, Connecting, Engelli) odalara açıklamalarından bağlandı. Fidelio kullanıcı grupları (15) rol olarak; yetkiler başlangıç önerisi. Örnek veri artık gerçek odaları kullanır. Testler SQLite ve MySQL'de geçti. (M.U)

- Gece Kapanışı ekranı (Fidelio Night Audit): kapanış öncesi kontrol listesi (engelleyen / uyarı, ilgili rezervasyonlar ve folyo bağlantısı), amir onayıyla geçiş (gerekçe kullanıcı adıyla kaydedilir), F10 ile çalıştırma ve adım durumu, yarıda kalan kapanışa devam, son kapanan günün doluluk / satılan oda / ADR / RevPAR / gelir özeti ve departman kodu bazında gelir, geçmiş. Yetkiler: night_audit.view, night_audit.run, night_audit.override. Örnek veride geçmiş geceler kendi iş gününe yazılır (ADR doğru). Testler SQLite ve MySQL'de geçti. (M.U)

- Oda Planı (Fidelio Room Rack, Ctrl+L her ekrandan): odalar × günler, rezervasyon çubukları (In House / Expected / Tentative), OOO/OOS dönemleri, oda durum kısaltmaları (VC/VD/OC/OD), günlük doluluk ve odası atanmamış rezervasyon sayısı, 7/14/30 gün, önceki/sonraki dönem (Alt+←/→), oda tipi ve kat süzgeci, çubuktan rezervasyon kartına geçiş. Genel kısayollar için data-hotkey-global. Testler SQLite ve MySQL'de geçti. (M.U)

- Folyo (Fidelio Billing): rezervasyonun 8 penceresi (Alt+1…Alt+8, ihtiyaç olunca açılır) ve rezervasyonsuz hesaplar; kayıt listesi (tarih, kod, açıklama, adet, tutar, vergi, referans, kullanıcı), Alt+P kayıt (KDV dahil birim fiyat × adet; elle kayda kapalı kodlar engellenir), Alt+Y ödeme, Alt+R düzeltme, Alt+T pencereye transfer, Alt+O check-out; düzeltmeleri göster/gizle. Navigatörde Alt+B ile açılır. Yetkiler: cashiering.billing, cashiering.post, cashiering.reverse, reservations.checkout. Testler SQLite ve MySQL'de geçti. (M.U)

- Rezervasyon Kartı (Fidelio New / Edit Reservation): Ctrl+1…Ctrl+0 sekmeleri (Rezervasyon, Profiller, Gece fiyatları, Notlar çalışır; diğerleri yerinde), yeni misafir ya da profil arama, Fidelio tarih girişi, oda tipine göre süzülen oda listesi (oda durumuyla), fiyat kodu ve elle fiyat, rezervasyon tipi / segment / kaynak / şirket / acente / garanti / kredi limiti / oda hesabı izni, notlar ve durum geçmişi. Navigatörde Ctrl+N yeni, Enter / çift tık düzenle. Rezervasyon servisine düzenleme metodu (tarih, oda, fiyat, kişi değişikliği; elle fiyatla tarih uzatma). Yetki: reservations.edit. Testler SQLite ve MySQL'de geçti. (M.U)

- Çok dilli arayüz: varsayılan dil İngilizce, terimler Fidelio Suite8 ile aynı (Reservation Navigator, In House, Arrivals, Departures, Check In, Billing, Department Codes, Business Date; kat hizmetleri: Vacant/Occupied, Clean/Dirty/Inspected/Pick Up, Out of Order/Out of Service); Türkçe ikinci dil. Kullanıcı dilini üst çubuktan (ve giriş ekranından) seçer, seçim kullanıcı kaydında saklanır. Metinler lang/en/pms.php ve lang/tr/pms.php'de; Türkçe doğrulama mesajları. Bütün ekranlar (ana çerçeve, giriş, outlet'ler, departman kodları, rezervasyon navigatörü) dil dosyalarına bağlandı. Testler SQLite ve MySQL'de geçti. (M.U)

- Simphony eşlemeleri Fidelio'nun 24.11.2026 kayıtlarından: her outlet için satış kalemi 1 → FOOD, 2 → BVRG kodu; ödeme tipleri 131/231/402/404/401 → sanal hesaplar 9901/9902/9903/9401 ve 900/910/903 ödeme kodları. Oda dışı ödemeler artık Fidelio'daki gibi sanal hesaba satış + ödeme olarak yazılır (outlet cirosu PMS'te). Eksi tutarlı ödeme (iade) doğru işaretle yazılır. Testler SQLite ve MySQL'de geçti. (M.U)

- IFC8 ayar dosyası (SPH.XML) incelendi ve belgelendi; satış kalemi eşlemesinin Suite8'deki 7 numaralı arayüzde tutulduğu tespit edildi. (M.U)

- Simphony dinleyicisi (pms:simphony-listen): IFC8 logundan çıkarılan MF_ENH protokolü (docs/simphony-protokol.md) — çerçeve ve checksum, akıştan çerçeve ayırma, sürüm, oda sorgusu, rezervasyon/misafir detayı, misafir mesajı/locator, oda hesabı (misafir seçimi, kayıt, ret sebepleri: misafir yok, oda hesabı kapalı, kredi limiti, kapalı gün), fiş dökümü, oda dışı ödemeler (satış kaydı), tekrar gönderim ve çift ödeme koruması, bölünmüş ödemede oranlama, ping; bütün mesajlar pms_pos_messages'a yazılır; IP izin listesi. Satış kalemleri departman kodlarına (eşleme yoksa outlet varsayılan kodu, indirim için Adjustment Dept). Simphony arayüz kaydı seeder'da (kapalı, port 5010). Fiş metni pms_pos_postings.receipt_text. 8 test + gerçek TCP denemesi. Testler SQLite ve MySQL'de geçti. (M.U)

- Simphony Enhanced IFC 19.1.4 paketi incelendi: ayar dosyasındaki değerler belgelendi; ISL betikleri şifreli olduğundan mesaj biçimi gerçek trafik logundan çıkarılacak. (M.U)

- Simphony: kasadaki PMS penceresinin (Extension Application ONBURO, MF_ENH betiği) yapısı ve misafir listesi / rezervasyon detayı cevap biçimi belgelendi. (M.U)

- Rezervasyon Navigatörü: sorgu (ad, oda, rez. no, şirket/acente, geliş/çıkış — Fidelio tarih girişi t, +1, 25.11 —, durum), Fidelio hızlı filtreleri Alt+1…Alt+0 (içeride, bugün gelecek/gidecek, çıkmış, ileri tarihli, rezervasyonsuz hesaplar), sonuç listesi (bakiye dahil), seçili kaydın ağacı ve bilgi paneli (sayfa yenilenmeden), Alt+G giriş. Örnek veri seeder'ı (DemoDataSeeder; gerçek servislerle: rezervasyon, oda atama, giriş, folyo, kayıt, çıkış, iptal, FA). Yetkiler: reservations.view, reservations.checkin. Simphony EMC arayüz ayarları belgelendi (Enhanced protokol MF_ENH, TCP 192.168.200.11:5010, seçenekler; paralel deneme için ikinci arayüz). Bekleyen bilgiler listesi: docs/eksikler.md. Testler SQLite ve MySQL'de geçti. (M.U)

- Ayarlar → Departman Kodları ekranı (Fidelio "Department Codes"): liste Fidelio sırasıyla (No, Kısa, Açıklama, Elle, Grup, Birim, KDV, Outlet), grup süzgeci, yeni/düzenle/kopyala/sil, yukarı/aşağı; düzenleme penceresi Fidelio alanlarıyla (Folio Text, Arrangement, Government Code, Return Dep., Unit, Physical Origin, Disabled kutuları, Payment Type, Foreign Currency, Direct Debit, Non-Hotel Revenue, CC Commission, Statistic type, Credit Limit, Folio Subfunction, Adjustment Dept, Open Cash Drawer, Hostess, Post Tax Only). Departman kodu vergileri artık tarihli (Fidelio gibi): bir kodun vergisi bir tarihten itibaren değiştirilebilir, geçmiş bozulmaz. Kullanımdaki kod silinemez. Fidelio P4556 raporuna göre 510 Laundry ve 520 Transfer %16. Fidelio liste sırası, Adjustment Dept bağlantıları (100 → 102, 107 → 108) ve 10/11 grup adları (Room Revenue) yüklenir. Testler SQLite ve MySQL'de geçti. (M.U)

- Departman kodlarına vergi bağlandı (otel kararı): bütün gelir kodları %5; "Others %0/%16/%20" kodları adındaki oranla; kur farkı ve gelir dışı kodlar vergisiz. Spa, kuaför, çamaşırhane ve birkaç özel kod teyit listesinde (docs/fidelio/eslesme.md §16). Ekrandan değiştirilen bağlantıya seeder dokunmaz. Test eklendi. Testler SQLite ve MySQL'de geçti. (M.U)

- Simphony: Oracle'ın Simphony 18.2 PMS arayüzü belgeleri incelendi (Standart ve Enhanced protokol, mesaj biçimleri, ping, tekrar gönderim, EMC ayarı); satış aktarımı yöntemleri karşılaştırıldı (önerilen: Reporting & Analytics BI API) ve docs/04-simphony.md güncellendi. Outlet'ler Simphony EMC RVC listesine göre düzenlendi: RVC numaraları girildi, Spa Center, Laundry ve Kuaför eklendi (18 outlet), Dragon Rest elle kayıt. Testler SQLite ve MySQL'de geçti. (M.U)

- Uygulama 3. adım: ilk ekranlar. Giriş (kullanıcı adı ya da e-posta, hatalı denemede bekleme, pasif kullanıcı giremez), Fidelio düzeninde ana çerçeve (menü çubuğu, durum çubuğunda tesis/kullanıcı/iş günü), tesis seçimi ve rol yetkisi (pms_user_properties → pms_role_permissions). Ayarlar → Outlet'ler ekranı: liste (hızlı arama, pasifleri göster, ↑/↓), yeni/düzenle/kopyala/sil, yukarı/aşağı, Fidelio kısayolları (Alt+N/E/C/D/U/O, F10, Esc); outlet'e departman kodu bağlama (bir kod tek outlet'te, ödeme kodu bağlanamaz), varsayılan kod, Simphony RVC no (tesiste tek), kullanımdaki outlet silinmez. Rocks Hotel seeder'ı departman kodlarının tamamını (277) yükler; 15 outlet (Banket, La Habenera, Dragon Rest, Onyx, Byblos eklendi), grup adları (geçici), ödeme türleri ve dövizleri, 9 yeni para birimi, yönetici rolü. pms:create-user komutu. Kullanıcıya kısa kullanıcı adı alanı. Dış yazı tipi kaldırıldı (sistem yazı tipi). Ekran görüntüleri ve video docs/ekranlar altında. Testler SQLite ve MySQL'de geçti. (M.U)

- Fidelio departman kodu listesinin tamamı (277 kod, ekran görüntülerinden) database/data/fidelio/department-codes.tsv dosyasına alındı. İçe aktarıcı iyileştirildi: indirim/rebate kodları addan da tanınıyor ("… Disc.", "D.COUNT …", "REBETA …"); asıl koda kelime sırasından bağımsız, yazım farklarına dayanıklı ve aynı grupta en benzer adla bağlanıyor; "Other Room Service" artık oda geliri sayılmıyor; telefon/faks, spa ve "Bev." gelir kovaları tanınıyor. Tam liste testi eklendi. Testler SQLite ve MySQL'de geçti. (M.U)

- Uygulama 2. adım: Fidelio "Tax Details" vergileri (oranlar formülden: %0, %1, %5, %10, %16, %20; Fidelio adı/departmanı, sıra, sıfır kaydetme saklanır), tarihli vergi oranı değişikliği (pms:change-tax-rate), Fidelio kayıtlarından oran içe aktarma (pms:import-fidelio-tax-rates), Fidelio departman kodu içe aktarma (pms:import-fidelio-department-codes; ROO/DIS/REB/PEN/IND kategorileri, grup numaraları, vergi departmanları, indirim/rebate bağlantıları); rezervasyon servisi (açma, tarih değiştirme, iptal, oda atama, giriş, çıkış); gece kapanışı servisi (kontroller, no-show, oda ücreti + paket elemanları, istatistik, iş günü ilerletme, amir onayıyla geçiş). Tarih alanları yalnız tarih olarak saklanır (DateOnly). Testler SQLite ve MySQL'de geçti. (M.U)

- Uygulama katmanı 1. adım: 34 model; Rocks Hotel tanım verileri (Fidelio'nun 61 departman kodu, 22 indirim kodu asıl kodlarına bağlı, 10 outlet, para birimleri, kur farkı kodu); servisler: boşluksuz numara serisi, vergi hesaplama (fiyata dahil/hariç), fiyat hesaplama (kişi sayısı, çocuk bantları, ek yatak, en dar aralık, haftanın günü, gün tipi, türetilmiş fiyat, yuvarlama, pansiyon paketi), günlük müsaitlik hesabı (arıza, kesin/opsiyon satış, blok), folyo kaydı (harcama, ödeme, ters kayıt, transfer, tekrar güvenliği, kapalı folyo/iş günü kontrolü) — 12 yeni test. Testler SQLite ve MySQL'de geçti. (M.U)

- Fidelio uyumlu PROISV view'ları: 13 view, 391 kolon — Fidelio ile aynı ad, kolon adı, sıra ve kod değerleri (durum 0–13, profil kategorisi 1–6, CDT 1/5, ödeme tipi, cinsiyet…). Kolonların Fidelio ile birebir aynı olduğunu ve kod değerlerini doğrulayan testler; sunucu için ayrı proisv şeması ve yalnız okuma kullanıcısı betiği. Testler SQLite ve MySQL'de geçti. (M.U)

- 8. aşama: dış kimlikler, RS ONE olay kuyruğu, kimlik bildirimi, Fidelio aktarım partileri ve hataları, kanal yöneticisi (bağlantı, eşleme, gönderim kuyruğu), kayıtlı raporlar, bildirimler, webhook — 13 tablo. Tasarım belgesindeki her tablonun veritabanında bulunduğunu doğrulayan test eklendi. Veritabanı tamamlandı: 211 tablo, 604 bağlantı, 10 tetikleyici. Testler SQLite ve MySQL'de geçti. (M.U)

- 7. aşama: Simphony (outlet'ler, arayüz, gelir ve ödeme eşlemeleri, ham mesajlar, oda hesabı kayıtları, günlük satış) ve konferans/toplantı/banket (salonlar, oturma düzeni ve kapasite, salon fiyatı, özellikler, etkinlik tipi ve durumu, rakipler, menüler, ekipman, toplantı paketleri, etkinlik rezervasyonu, teklif, ödeme planı, açık konular, etkinlikler, menü/kalem/görevler) — 32 tablo ve testleri. Tetikleyici kuralları tek sınıfta toplandı (FinancialRecordGuard). Testler SQLite ve MySQL'de geçti. (M.U)

- 6. aşama: cari hesaplar (hesap tipi, hesap, cari faturalar, tahsilatlar, eşleme, ekstre, ihtar), stopaj, acente komisyonları (kod, kural, hesaplanan komisyon), Logo Tiger aktarımı (hesap eşlemesi, aktarım partisi, fiş satırları) — 14 tablo ve testleri. Profil, folyo ve provizyonun cari/komisyon bağlantılarına kısıt eklendi. Cari tahsilat silinemez, Logo fiş satırı değiştirilemez (tetikleyici). Testler SQLite ve MySQL'de geçti. (M.U)

- 5. aşama: gece kapanışı (çalışma, adımlar, kontrol listesi), günlük istatistik (Fidelio gelir kovaları ve yatak bazlı sayılar), günlük gelir, defter dengesi; kat hizmetleri (bölüm, görevli, görev tipi, görev, durum geçmişi, uyuşmazlık, kayıp eşya); suit bileşenleri, servis talepleri ve geçmişi, kart anahtar, sanal dahili no; çamaşır; bütçe, elle istatistik, vardiya defteri, pazarlama kodları, ek dosyalar; kontrol listeleri — 30 tablo ve testleri. Testler SQLite ve MySQL'de geçti. (M.U)

- 4. aşama: kasa — folyo (8 pencere), yönlendirme, folyo kayıtları, vergi kırılımı, fatura ve satırları, kasiyer/terminal/vardiya ve sayım, vergi muafiyeti, provizyon/cari onayı, onay istekleri, para aktarımı, döviz bozdurma, teminat depozitosu, ödeme bağlantısı, ürünler, belge şablonları ve geçmişi, hediye çekleri — 25 tablo ve testleri. Mali kayıtların silinmesi ve değiştirilmesi veritabanı tetikleyicileriyle engellendi (yalnız ters kayıt). Testler SQLite ve MySQL'de geçti. (M.U)

- 3. aşama: rezervasyon tabloları — blok/allotman, çok odalı rezervasyon, rezervasyon, gece satırları, ek misafirler, paketler, durum ve oda değişikliği geçmişi, sabit ücretler, depozito talepleri, kart anahtarları, izler, uyarılar, gece promosyonları, indirim bağlantıları, çevrimiçi giriş; rezervasyon hizmetleri (ikram, transfer, ödünç eşya, mesaj, uyandırma, bagaj) — 27 tablo ve testleri. Odanın içerideki rezervasyonu bağlantısına kısıt eklendi. Testler SQLite ve MySQL'de geçti. (M.U)

- Ekran taslakları (Rezervasyon Navigatörü, Rezervasyon Kartı, Oda Planı) docs/ekranlar altına düzenli adlarla kaydedildi: 13 ekran görüntüsü, 3 kullanım videosu, kaynak dosyalar ve yerel görüntüleyici. (M.U)

- 2. aşama: işlem kodları (Fidelio departman kodları), fiyat kodları, sezonlar, gün tipleri, fiyat tablosu, paketler, iptal/depozito politikaları, kısıtlar, günlük müsaitlik, overbooking, promosyon ve indirim kuralları, fiyat sınırları, kaçan talepler — 27 tablo ve testleri. 1. aşamadaki profil/fiyat bağlantılarına kısıt eklendi. Testler SQLite ve MySQL'de geçti. (M.U)

- Kamra'nın 148 veri tipi tek tek karşılaştırıldı; 26 tablo ve ek alanlar eklendi (onay istekleri, kasa terminali ve para aktarımı, döviz bozdurma, teminat depozitosu, stopaj, ödeme bağlantısı, çevrimiçi giriş, fiyat sınırları, kanal yöneticisi, çamaşır, kontrol listeleri, kayıtlı raporlar, bildirimler, webhook). Toplam 212 tablo. Profil tablosuna fotoğraf ve izin kaynağı eklendi. Arayüz belgesi Fidelio Suite8 yerleşimi ve klavye kısayollarıyla yeniden yazıldı. (M.U)

- 1. aşama: Laravel 13 projesi kuruldu; çekirdek, oda envanteri, kodlar ve profiller için 43 tablo (migration) ve şema testleri eklendi. Testler SQLite ve MySQL (MariaDB) üzerinde geçti. Veritabanı yapısı (ilişkisel, tek ana veritabanı) mimari belgesine eklendi. (M.U)

## Tasarım

- Konferans/toplantı/banket modülü eklendi (23 tablo). Raporlama view'ları Fidelio PROISV ile aynı ad ve kolonlara çevrildi (13 view). Toplam 186 tablo. (M.U)

- Veritabanı kapsam kontrolü: canlı PROISV view'larının 391 kolonu tek tek eşlendi (kolon-kolon.md); Suite8 kılavuzlarındaki işlevler tarandı (08-kapsam-kontrolu.md); 40 yeni tablo ve yeni alanlar eklendi. Toplam 163 tablo. (M.U)

- Fidelio: PROISV postings view'ında olmayan 12 kolon ve etkisi belgelendi. (M.U)

- Fidelio aktarım kaynağı PROISV şemasındaki 13 view olarak belirlendi; PROISV'de olmayan veriler listelendi. (M.U)

- Veritabanı tasarımı Fidelio view'ları ve canlı kodlara göre düzenlendi: 15 ekleme (profil tipleri, kanal kodları, promosyon, indirim kuralları, kur farkı, gecelik brüt/net ve döviz, kimlik alanları, gelir kovaları, folyo ilk sahip alanları), Fidelio karşılıkları işaretlendi, raporlama view'ları eklendi. Toplam 121 tablo. (M.U)

- Fidelio: canlı departman kodları, ödeme tipleri ve outlet'ler belgelendi; rebate'in düzeltme değil indirim olduğu düzeltildi. (M.U)

- Fidelio: PRO_ISV_POSTINGS, döviz ve doluluk view'ları eşlendi; Suite8 tablo adları (YRES, YDET, YRMS, YCAT, YCAD, YBLD, ZCUR, ZRDF, WDAT) belgelendi. (M.U)

- Fidelio PROISV view'ları incelendi; view → RS PMS eşleme belgesi ve önerilen tasarım eklemeleri yazıldı (onay bekliyor). (M.U)

- Onaylanan kararlar işlendi: Logo Tiger, Simphony 18 (kayıt IFC8, sorgu doğrudan), KBS sonraya, Fidelio erişimi mevcut. (M.U)

- Mimari, kaynak karşılaştırması (Fidelio, Kamra, QloApps), veritabanı tasarımı (115 tablo), Simphony entegrasyonu,
  Logo aktarımı, Fidelio'dan geçiş ve arayüz belgeleri eklendi. Onay bekliyor. (M.U)
