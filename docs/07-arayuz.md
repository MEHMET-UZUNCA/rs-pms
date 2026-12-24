# 7. Arayüz

**İlke: Personel Fidelio Suite8'den geçerken yeniden öğrenmek zorunda kalmamalı.**
Bu yüzden ekranların **yerleşimi, adları, sekme sırası ve klavye kısayolları Fidelio Suite8 ile aynıdır.**
**Birebir kopya değil, benzer:** Otelin kullanmadığı alanlar ve menüler alınmaz (otel kararı, 26.11.2026). Bir ekran yapılırken
personelin gerçekten kullandığı alanlar sorulur; terimler ve kısayollar Fidelio'daki gibi kalır.
Görsel olarak (renk, yazı tipi, düzen inceliği) modern ve sade bir web arayüzü kullanılır; QloApps yönetim panelinin liste ve filtre
ekranları ile Kamra'nın "Bugün" ekranı bu görsel dil için örnektir. Arayüz Türkçedir; RS ONE ile aynı bileşenler (Blade + Tailwind) kullanılır.

Kaynak: Oracle *Suite8 Quick Keys / Introduction / Reservations / Cashiering / Front Desk / Rooms Management / Miscellaneous Manual V8.9*.

## 7.1 Ana düzen (Fidelio Suite8 ile aynı)

```
┌──────────────────────────────────────────────────────────────────────────────┐
│ Menü çubuğu: Rezervasyon · Ön Büro · Kasa · Kat Hizmetleri · Müşteri ·       │
│              Toplantı/Banket · Hızlı Tuşlar · Çeşitli · Ayarlar · Pencereler │
├───────────┬──────────────────────────────────────────────────────────────────┤
│ Kısayol   │ Navigator ekranı (Fidelio düzeni)                                │
│ çubuğu    │ ┌──────────────────────────────────────────────────────────────┐ │
│ (renkli   │ │ Sorgu alanları (ad, oda, rez. no, tarih, durum filtreleri)   │ │
│ gruplar)  │ ├──────────────────────────────────────────────────────────────┤ │
│           │ │ Sonuç tablosu (kolonlar kullanıcıya göre ayarlanır)          │ │
│ Favoriler │ ├──────────────────────────────┬───────────────────────────────┤ │
│ Rezerv.   │ │ Ağaç (adres, iletişim, rez., │ Bilgi paneli (Fidelio "HTML   │ │
│ Ön büro   │ │ folyo, notlar, geçmiş)       │ view"): seçili kaydın özeti   │ │
│ Kasa      │ └──────────────────────────────┴───────────────────────────────┘ │
│ ...       │                                                                  │
├───────────┴──────────────────────────────────────────────────────────────────┤
│ Durum çubuğu: Tesis · Kullanıcı · Kasiyer · İŞ GÜNÜ (tarih kutusu) · Bildirim│
└──────────────────────────────────────────────────────────────────────────────┘
```

- **Menü çubuğu** Fidelio'daki ana menülerle aynı sırada. Düşük x, Varsayılan (Suite8): kullanıcının yetkisi olmayan madde gösterilmez; maddesi kalmayan menü de gizlenir. Kısayollar ekranında yetkisiz kısayol "(Yetkiniz yok)" diye yazılır.
- **Kısayol çubuğu (Shortcut Bar):** solda renkli gruplar; kullanıcı kendi **Favoriler** grubunu oluşturur, sağ tıkla ekler/çıkarır, sürükleyerek sıralar (Fidelio ile aynı).
- **Navigator ekranları:** Rezervasyon, Profil, Kasa (Billing), Blok, Etkinlik ekranlarının hepsi aynı üç bölümlü yapıdadır: üstte sorgu, ortada sonuç tablosu, altta ağaç + bilgi paneli. Bilgi paneli çift tıkla gizlenir/açılır, kullanıcı tercihi saklanır.
- **Mavi detay oku:** Bir sayının yanındaki ok o sayının listesini açar (ör. Ev Durumu'nda "Arızalı oda 3 →").
- **Tarih kutusu:** Her ekranda tarih kutusu Fidelio'daki gibi çalışır (yazarak `+1`, `-7`, `t` = bugün; takvimden seçim). Serbest tarih alanlarının ipucu dile göre: EN `dd.mm.yyyy`, TR `gg.aa.yyyy` (`pms.common.date_placeholder`, Düşük y).
- **Tablolar:** Kolonlar sürükle-bırakla sıralanır, gizlenir, genişlik kaydedilir (kullanıcı bazında).

### Dil

- **Varsayılan dil İngilizce**; terimler Fidelio Suite8 ile birebir aynı (Reservation Navigator, In House, Arrivals, Departures, Check In,
  Check Out, Billing, Department Codes, Business Date; kat hizmetlerinde Vacant / Occupied, Clean / Dirty / Inspected / Pick Up,
  Out of Order / Out of Service).
- İkinci dil **Türkçe**. Her kullanıcı üst çubuktaki **EN / TR** düğmesiyle dilini seçer; seçim kullanıcı kaydında saklanır
  (giriş ekranında da seçilebilir).
- Metinler `lang/en/pms.php` ve `lang/tr/pms.php` dosyalarındadır; iki dosyada aynı anahtarların bulunduğu test edilir.
  Yeni dil eklemek: `lang/<kod>/pms.php` + `config/app.php` → `locales`.

## 7.2 Klavye kısayolları (Fidelio Suite8 ile birebir)

### Genel
| Tuş | İşlev |
|---|---|
| `F1` | Yardım |
| `Alt + F4` | Açık pencereyi kapat |
| `F10` | Tüm pencereleri kapat (Close All) |
| `F8` | Oturumu kilitle / kullanıcı değiştir (Login ekranı) |
| `F12` | İmleci sorgu kutusundan sonuç tablosunun ilk satırına taşı |
| `Alt + harf` | Altı çizili harfi olan alana git (ör. Profil aramada `Alt + A` → Ad) |
| `Alt + ↓` | Açılır listeyi aç |
| `Tab` / `Shift + Tab` | Sonraki / önceki alan |
| `Ctrl + Tab` / `Ctrl + Shift + Tab` | Sonraki / önceki sekme |
| `Esc` | İşlemi iptal et, açılır listeyi kapat |
| `Home` / `End` | Alanın başı / sonu |
| `Shift + F8` | Arayüz işlevleri (anahtar kartı, uyandırma, telefon hakkı) |

### Rezervasyon ve ön büro
| Tuş | İşlev |
|---|---|
| `Ctrl + N` | Yeni rezervasyon |
| `Ctrl + Q` | Hızlı rezervasyon |
| `Ctrl + D` | Müsaitlik |
| `Ctrl + Shift + D` | Oda tipi müsaitliği |
| `Ctrl + Shift + M` | Azami müsaitlik |
| `Ctrl + R` | Fiyat sorgulama (Rate Query) |
| `Ctrl + L` | Oda planı (Room Rack) |
| `Ctrl + F` | Kat planı (Floor Plan) |
| `Ctrl + S` | Oda arama |
| `Ctrl + W` | Bekleme listesi önceliği |
| `Ctrl + Shift + S` | Otel segmenti istatistiği |
| `Ctrl + Shift + G` | Hedefler (Goals) |
| `Shift + Alt + L` | Vardiya defteri (Logbook) |
| `Shift + Alt + R` | Döviz hesaplayıcı |

### Rezervasyon kartı sekmeleri
| Tuş | Sekme |
|---|---|
| `Ctrl + 1` | Rezervasyon |
| `Ctrl + 2` | Envanter (ödünç eşya) |
| `Ctrl + 3` | Profiller (misafir, şirket, acente, kaynak, grup; beraberindeki misafirler: profil arama ya da yeni profil — ad, uyruk, doğum tarihi, kimlik; çocuk ve yaşı) |
| `Ctrl + 4` | Paketler |
| `Ctrl + 5` | Gece gece fiyat (Grid) |
| `Ctrl + 6` | Özellikler / özel istekler |
| `Ctrl + 7` | Kredi kartı |
| `Ctrl + 8` | Sabit ücretler |
| `Ctrl + 9` | Notlar |
| `Ctrl + 0` | Yemek planı / özel özellikler |

Rezervasyon sekmesinde **Oda değiştirilmez** (Suite8 *Do Not Move*, `is_room_locked`): işaretliyken atanmış oda Room Rack'ten, oda değişiminden
ya da karttan değiştirilemez ve kaldırılamaz; önce işaret kaldırılır. İşaret aynı kayıtta oda değişikliğinden sonra uygulanır. Eski PMS aktarımı etkilenmez.
**Bloğa bağla:** kartın Rezervasyon sekmesinde *Blok* satırı, tarihi ve oda tipi uyan blokları kalan odasıyla listeler. *Bloğa bağla* odayı
kotadan düşer; kota yetmezse uyarır ama kaydeder. Fiyat değişmez, istenirse *Blok fiyatını uygula* işaretlenir. Bloktaki rezervasyonda
*Bloktan çıkar* odayı kotaya döndürür. Kurallar: docs/03 blok kuralları.

**Paylaşımlı oda (HATA-136, Suite8):** oda değişikliği bütün paylaşım grubuna uygulanır. Room Rack'te taşıma, kartta oda değişikliği,
içerideki misafirin oda değişimi ve oda tipi değişikliği aynı odadaki (ya da hep birlikte odasız) açık paylaşımcıları da yeni odaya / tipe
geçirir (içeridekilere ayrı oda değişim kaydı yazılır). Kartta oda tipi değişince fiyat oda tipi, ana rezervasyondaki kuralla (içeride
değilse) paylaşımcılarda da yeni tipi izler ve gelmemiş geceleri yeniden fiyatlanır (elle fiyatlar korunur). Oda ataması kaldırılınca bütün
paylaşımcılardan kalkar; paylaşımcılardan biri içerideyse kaldırılamaz. Paylaşımcılardan birinde "Oda değiştirilmez" varsa hiçbiri
taşınmaz; ileti işaretli paylaşımcıyı söyler. Eski PMS eşitlemesi her rezervasyonu ayrı gönderdiği için orada grup uygulanmaz.
**Paylaşım fiyatı (SORU-49, Suite8 Shares → Price):** *Paylaş*ın yanındaki seçim: *Her kayıt kendi fiyatını öder* (varsayılan), *Fiyat bölüşülür*,
*Tam fiyat bu kayıtta, diğerleri 0*. Sonradan *Fiyatı uygula* ile değişir. Yetki `reservations.rate_override`; yetkisi olmayan paylaştırabilir,
fiyat seçemez. Aynı gecede birden çok kayıt fiyat ödüyorsa kartta oda toplamıyla uyarı görünür. Kurallar: docs/03 rezervasyon kuralları.
Tam fiyat seçiliyse kart, pansiyonun yalnız ödeyen kaydın kişileriyle yazıldığını söyler. Fiyatın odadaki toplam kişiye göre hesaplanması:
Ayarlar → Rezervasyon seçenekleri → *Calculate Share Price Together* (kapalı gelir).
Çift fiyatı eşit bölmek (Suite8): paylaştırın, ikinci kaydın yetişkin sayısını 0 yapın, *Fiyat bölüşülür* seçip *Fiyatı uygula*yın. Yetişkin 0 yalnız
paylaşımlı kayıtta girilir.
**Paylaşım türü (Suite8 Independent / Master-Slave):** *Paylaş*ın yanındaki *Asıl kayıt bu olsun* işaretlenmezse paylaşım bağımsızdır. Kart türü
(Bağımsız / Asıl / Bağlı) gösterir; *Asıl kayıt yap* ve *Bağımsız paylaşım* ile değişir. Kurallar: docs/03 rezervasyon kuralları.
**Yeni rezervasyonla paylaş (Suite8 Share with new reservation):** kartta *Paylaş*ın yanında ve navigatörde (`Alt+S`). Misafir aranır ya da yeni misafir
girilir, yetişkin sayısı (0 dahil) seçilir, ilk rezervasyonun master olup olmayacağı sorulur (evet: asıl / bağlı, hayır: bağımsız). Yeni rezervasyon aynı
oda, tarih, oda tipi ve fiyat koduyla açılır, otel dolu olsa da ikinci oda satılmaz. Çift fiyatı bölmek için 0 yetişkinle açıp kartta *Fiyat bölüşülür*
seçin. İlk kayıtta birden çok yetişkin varsa yetişkin alanı 0 gelir. Kopyalanmayanlar ekranda yazar.
**Gece fiyatları tablosu:** tutarlar satırdaki dövizdedir. *Net* gece fiyatının vergisi düşülmüş hali; *Paket* bir gecelik pansiyon tutarı
(yazılmamış gecede gece kapanışının yazacağı, yazılmış gecede yazılan tutar; kur yoksa —).
**Başka tipteki odaya taşıma (HATA-140) — Varsayılan (Suite8):** Room Rack'te rezervasyon başka oda tipindeki odaya sürüklenince oda
denetimlerinden (Oda değiştirilmez, dolu, arızalı) sonra "Oda tipi değişsin mi?" sorulur; onaylanmadan hiçbir şey değişmez. Onaylanınca
rezervasyonun ve bütün paylaşımcıların oda tipi (ve gelmemiş gecelerin oda tipi) odanın tipi olur; fiyat oda tipi (charge / Suite8 rate
room type), fiyat kodu ve fiyat aynı kalır — fiyatsız upgrade / downgrade. Denetim kaydı: `room_type_changed`. Kartta oda, karttaki oda
tipinden olmalıdır (oda tipi açıkça değiştirilir, fiyat yeni tipe göre hesaplanır); kart yalnız oda tipi değişince fiyat oda tipini
günceller, böylece taşımada korunan fiyat oda tipi sonraki kayıtta bozulmaz. Paylaşıma katılan rezervasyon odanın tipini alır (fiyatı
değişmez). Oda değişiklikleri ekranı (/room-moves) yalnız listeler; taşıma kart ya da Room Rack'ten yapılır.
**Kopyala** (Suite8 *Copy Reservation*): aynı misafir, oda tipi, fiyat kodu, kişi sayısı, rezervasyon tipi / pazar / kaynak kodu, firma / acenta
ve garantiyle yeni kart açar (geliş iş günü, gece sayısı kaynaktaki kadar); oda, notlar, ödemeler kopyalanmaz.

### Rezervasyon ve kasa navigatöründe hızlı filtre
| Tuş | Filtre |
|---|---|
| `Alt + 1` | İçerideki rezervasyonlar |
| `Alt + 2` | Bugün gelecekler |
| `Alt + 3` | Bugün gidecekler |
| `Alt + 4` | Çıkış yapmış rezervasyonlar |
| `Alt + 5` | İleri tarihli rezervasyonlar |
| `Alt + 6` | İçerideki rezervasyonsuz hesaplar (FA) |
| `Alt + 7` | Bugün açılacak FA'lar |
| `Alt + 8` | Bugün kapanacak FA'lar |
| `Alt + 9` | Kapanmış FA'lar |
| `Alt + 0` | İleri tarihli FA'lar |

### Kasa
| Tuş | İşlev |
|---|---|
| `Ctrl + B` | Folyo / Billing |
| `Ctrl + E` | Kayıt at (Posting) |
| `Ctrl + T` | Acente komisyonları (Travel Agent Processing) |

### Toplantı / banket
| Tuş | İşlev |
|---|---|
| `F3` | Konferans günlüğü (salon takvimi) |
| `Ctrl + F3` | Salon doluluğu |
| `Ctrl + Shift + F3` | Etkinlik boşlukları |
| `Shift + Alt + F3` | Konferans kat planı |

### Diğer
| Tuş | İşlev |
|---|---|
| `F4` | Takvim (görev ve etkinlikler) |
| `Ctrl + Shift + R` | Raporlar |
| `Alt + I` / `Alt + E` | Not alanında şablon metni içe al / dışa ver |

Tarayıcının kendi kısayollarıyla çakışanlar (`Ctrl + N`, `Ctrl + R`, `Ctrl + L`, `Ctrl + S`, `Ctrl + W`, `Ctrl + D`, `Ctrl + F`, `Ctrl + T`, `Ctrl + E`, `Ctrl + B`, `Ctrl + Q`, `F3`, `F4`, `F12`, `Alt + F4`):
uygulama bu tuşları yakalar ve Fidelio işlevini çalıştırır. `Ctrl + W`, `Ctrl + N`, `Ctrl + T` ve `Alt + F4` gibi bazı tuşları tarayıcı
sekmede yakalamaya izin vermez; bu yüzden RS PMS, resepsiyon bilgisayarlarında **uygulama modunda** (tam ekran, sekmesiz pencere,
Chrome/Edge "uygulama olarak yükle") çalıştırılır. Bu modda bütün Fidelio tuşları çalışır.

## 7.3 Ekranlar (Fidelio adları ve içerikleriyle)

| Fidelio ekranı | RS PMS ekranı | İçerik |
|---|---|---|
| Reservation Navigator | Rezervasyon Navigatörü | Sorgu + sonuç + ağaç/bilgi paneli; `Alt+1..0` filtreleri |
| New / Edit Reservation | Rezervasyon Kartı | `Alt+1..0` sekmeleri; profil bağlama, gece gece fiyat, paylaşım, iz, uyarı |
| Quick Reservation | Hızlı Rezervasyon | Tek ekranda ad, tarih, tip, fiyat |
| Availability / Room Type Availability | Müsaitlik | Oda tipi × gün; blok, opsiyon, OOO; kaçan talep kaydı |
| Rate Query | Fiyat Sorgulama | Geliş, gece, yetişkin, çocuk, fiyat kategorisi → fiyat kodu × oda tipi: konaklama toplamı (ipucunda gece ortalaması ve kısıtlar), tip başına konaklama boyunca en az boş oda; kısıtlı hücre kırmızı, boş oda yok / kişi fazla soluk; fiyatı olmayan kod listelenmez; hücre kartı dolu açar (`/rate-query`) |
| Billing | Folyo | Alt+F folyo yazdır, Alt+I fatura kes; ödemede döviz seçimi |
| Close Cashier | Kasa Kapanışı | Açık vardiyanın ödeme toplamları, sayılan tutar, F10 kapat, Alt+R rapor |
| Guest Requests | Misafir İstekleri | Alt+1–5 sekmeler, Alt+N yeni (F10 kaydet), alt panelde durum ve not. Yeni istek / trace iş gününden önceki tarihe ve onay no ile kapanmış (iptal, no-show, çıkış yapmış) rezervasyona açılmaz (anlaşılır ileti); var olan kayıtlar ve Fidelio'dan gelenler etkilenmez, onlara not / durum girilir. Tarih boşsa bugün (takvim günü iş gününden gerideyse iş günü) |
| Room Rack | Oda Planı | Odalar × günler; sürükle-bırak oda değiştir, uzat, kısalt; giriş/çıkış, OOO |
| Floor Plan | Kat Planı | Katlara göre oda kutuları; durum renkleri |
| Room Search | Oda Arama | Özellik, kat, tip, durum filtreleri |
| House Status | Ev Durumu | Bugün/yarın: dolu, boş, gelen, giden, OOO/OOS (mavi detay oklarıyla) |
| Arrivals / In House | Gelecekler / İçeridekiler | Toplu giriş, oda atama, anahtar, kimlik |
| Billing | Folyo | 8 pencere sekmesi, kayıt at, ters kayıt, transfer, böl, yönlendir, ödeme, fatura |
| Posting | Kayıt At | Toplu / tek kayıt girişi |
| Passer By | Ayakta Satış | Rezervasyonsuz hızlı satış |
| Close Cashier | Kasa Kapanışı | Sayım, fark, kasa raporu |
| Accounts Receivable | Cari Hesaplar | Açık kalemler, yaşlandırma, tahsilat eşleme, ekstre, ihtar |
| Housekeeping / Attendants | Kat Hizmetleri | Oda durum panosu, görev dağıtımı, telefon ekranı |
| Amenities (delivery list) | İkram teslimleri (`/amenities`) | Günün teslim edilecek ikramları (bir kezlik o gün, her gün tekrarlananlar konaklama boyunca), bölüme göre süzülür; "Teslim edildi" kartdakiyle aynı (ücretliyse folyoya). Yetki `reservations.amenity_deliver` (kat hizmetleri, misafir ilişkileri; rezervasyon yetkisi gerekmez). Sonradan bir F&B rolü tanımlanınca bu yetki ona da verilmeli (ikram teslimi F&B'nin de işi) — EKSIK-73 |
| Discrepant Rooms | Uyuşmazlıklar | Skip / sleep / kişi sayısı |
| Amenities (delivery list) | İkram teslimleri (`/amenities`) | Günün teslim edilecek ikramları (bir kezlik o gün, her gün tekrarlananlar konaklama boyunca), bölüme göre süzülür; "Teslim edildi" kartdakiyle aynı (ücretliyse folyoya). Yetki `reservations.amenity_deliver` (kat hizmetleri, misafir ilişkileri; rezervasyon yetkisi gerekmez) — EKSIK-73 |
| Discrepant Rooms | Uyuşmazlıklar (`/room-discrepancies`) | `Alt+1` uyuşmazlıklar (skip: ön büro dolu / kat boş, sleep: ön büro boş / kat dolu — Suite8 / Opera tanımı, SORU-17; kişi sayısı; tipe göre süzgeç; satırda kontrol notu), `Alt+2` kat durumu girişi (her oda dolu / boş, kişi; kat süzgeci; `F10` kaydet), `Alt+P` yazdır, `Alt+X` CSV (rapor *Discrepant Rooms*). Kontrol notu geçmişlidir: son not kutuda, önceki notlar "Geçmiş (n)" altında (değişiklik kaydı, tip `room_discrepancy`). Görmek: kat hizmetleri ya da rezervasyon yetkisi; giriş `housekeeping.hk_occupancy` — EKSIK-20 |
| Night Audit | Gece Kapanışı | Kontrol listesi, adım adım ilerleme, raporlar |
| Room Rack | Oda Planı | Çubuğa tıkla / Enter: menü (kart, folyo B, giriş G, çıkış O); çubuğu sürükle: oda / tarih; sağ kenar: çıkış tarihi; boş hücrelerde sürükle: yeni rezervasyon |
| Availability | Müsaitlik | Oda tipi × gün; Alt+← / Alt+→ dönem; sayıya tıkla: yeni rezervasyon |
| Block / Group Reservation | Bloklar ve Gruplar | Blok listesi (Alt+1–3), yeni grup Alt+N, yeni kontenjan Alt+K; blok ekranında bloktan rezervasyon Alt+P, oda ata Alt+A, toplu giriş Alt+G, ana hesaba yönlendir Alt+M. Toplu giriş / çıkış tekli işlemin kurallarına uyar: uyarısı (girişte gösterilecek notu) ya da elde tutulan güvence depozitosu olan üye atlanır, iletileriyle listelenir ve "Yine de giriş / çıkış yap" ile o üyeler işlenir; çıkışta onaylı kart provizyonları bırakılır. Kirli odalı üye (HATA-94, "uyar" kipi) listelenir ve yalnız `reservations.dirty_check_in` yetkisiyle onaylanıp girilir; yetkisiz kullanıcıda atlanır ve hata iletisinde listelenir |
| Ana sayfa | Ön büro kontrol paneli | Bugünün kutuları (giriş, çıkış, içeride, doluluk, ortalama fiyat, boş / kirli oda, kuyruk), 14 günlük doluluk tahmini, son kapanan günün gelirleri, bugün gelen / çıkan listeleri |
| Profiles | Profil Navigatörü | Bireysel, şirket, acente, kaynak, grup; birleştirme. Alt panelde Suite8 profil istatistiği (konaklama, gece, oda ve toplam gelir vergiler dahil, iptal, no-show, ilk / son konaklama; şirket / acentada bağlı rezervasyonlar; anlık hesaplanır). Yeni (`Alt+N`): önce *Select Profile Type* penceresi (↑/↓, Enter). Profil kartı tek sayfa: Fidelio'nun Profile ve More Fields sekmelerinden yalnız kullanılan alanlar (soyad, ad, pozisyon, departman, dil, unvan, hitap, mektup hitabı, adres, cep / telefon / e-posta, Active?, kara liste ve nedeni (zorunlu; rezervasyonda uyarı), doğum tarihi / yeri, cinsiyet, medeni hal (bekâr, evli, dul, boşanmış), uyruk; No Mailing, No E-Mailing, Save Profile, pazar segmenti, fiyat kodu, VIP, evlilik yıldönümü, kimlik belgeleri). Vendor, Meeting Planner, Booker, Contact tipleri ve kullanılmayan alanlar alınmadı. Kayıtlı profilde sekmeler (Parti 4): `Alt+1` Profil, `Alt+2` Tercihler, `Alt+3` Bağlantılar, `Alt+4` Üyelikler, `Alt+5` Anlaşmalı fiyatlar, `Alt+6` Pazarlama (bkz. 7.3 Profil ekleri). Kopya araması (HATA-122, Genel ayarlar → Profil `duplicate_search` / `check_duplicates_after_edit`): kayıttan önce belge no özeti, soyad + ad + doğum tarihi ve e-posta / telefonla aranır; aday varsa listelenir — *Var olanı kullan* ya da *Yine de kaydet*. Düzenlemede yalnız bu alanlardan biri değiştiyse aranır. Rezervasyon kartında yeni misafir için de aynı (var olanı seçince rezervasyon o profile açılır); SORU-29 (Varsayılan (Suite8), ayar `duplicate_search_name_only` açık): rezervasyonda soyad + ad yazılınca aynı adlı profiller de (büyük / küçük harf ve Türkçe aksan duyarsız) aday listelenir — engellemez, Suite8 profil listesi gibi. Telefon eşleştirmesi biçimden bağımsızdır (Düşük c): "0555 111 22 33", "+90 555…", "0090 555…" aynı `+905551112233` olarak saklanır ve aranır (`App\Support\Phone`); ülke kodu yazılmamış yerel numaraya Genel ayarlar → Profil `phone_country_code` (Varsayılan 90) eklenir, kayıtlı numaralar göçle yeniden hesaplandı. Profil aramasında numaranın bir parçası da bulunur. Anonimleştirme yoktur (otel kararı: misafir verisi silinmez). "Store private data" (STOREPRIVATEDATA) işareti formdan kaldırıldı: otel kararı, misafir verisi silinmez. Sütun Fidelio aktarımı / PROISV görünümü için kalır. |
| Block Reservation | Blok / Allotman | Blok başlığı, gün × tip tablosu, rooming list, release |
| Conference Diary | Konferans Günlüğü | Salon × saat çizelgesi, sürükle-bırak etkinlik |
| Logbook | Vardiya Defteri | Departman notları, okundu bilgisi |

### Rezervasyon Navigatörü (yapıldı)

Sorgu: Ad (`Alt+A`), oda, rezervasyon no, şirket/acente, geliş, çıkış, durum; `F3` ara. Tarih kutusu Fidelio gibi: `t` iş günü,
`+1` / `-7`, `25.11`, `25.11.2026`. Hızlı filtreler `Alt+1 … Alt+0` (yukarıdaki tablo). `↑/↓` satır seçer; seçili kaydın ağacı
(iletişim, adres, profiller, folyolar, geçmiş) ve bilgi paneli altta sayfa yenilenmeden açılır. `Alt+G` giriş (check-in),
`Alt+X` iptal, `Alt+H` no-show (kartta da; ücret yüzde / tutar / ücretsiz, docs/22). Giriş düğmesinin altında, seçili satırda girişin
neden yapılamadığı ya da ne olacağı yazar (geliş bugün değil; oda atanmamış). Odasız gelişte (onaylı / opsiyon, geliş bugün) Suite8 gibi
`Alt+G` oda seçme penceresini açar: oda tipindeki, rezervasyonun oda tercihlerine uyan, konaklama boyunca boş odalar (kartın Oda tercihleri
listesi, `ReservationExtrasService::matchingRooms`); kirli oda kırmızı. HATA-158: liste gece çakışmasına bakar; bugün çıkacak misafiri
hâlâ içeride olan oda (ön büro durumu dolu) seçilemez, en sonda "Dolu · çıkış bekleniyor" diye pasif durur (girişte de reddedilir).
Kartın Oda tercihleri listesi (ileri tarih için) değişmedi. Seçilen oda mevcut atama servisiyle (`assignRoom`: çakışma, OOO,
Oda değiştirilmez) atanır ve aynı işlemde giriş yapılır (`checkIn`: kirli oda kuralı, kapanış vb.); giriş reddedilir ya da kirli oda
onayı sorulursa atama geri alınır (onay seçilen odayla aynı yoldan gider). Yeni kural yok.

### Rezervasyon Kartı (yapıldı)

Navigatörde `Ctrl+N` (ya da `Alt+N`) yeni kart, `Enter` / çift tık / `Alt+E` seçili rezervasyonu açar. Sekmeler `Alt+1 … Alt+0`
(Fidelio sırası; Fidelio'daki `Ctrl+1..8` tarayıcıda sekme geçişine ayrılmış olduğu için Alt — SORU-15); çalışanlar: `Alt+1` Rezervasyon,
`Alt+3` Profiller, `Alt+5` Gece fiyatları, `Alt+9` Notlar — diğerleri sırası gelince. Profil kartı sekmeleri de `Alt+1 … Alt+6`.
Misafir: soyadla var olan profil aranır ya da yeni misafir yazılır. Tarih kutuları Fidelio girişini kabul eder (`+2`, `25.11`).
Oda listesi seçili oda tipine göre süzülür ve odanın durumunu gösterir (Vacant / Dirty …). `F10` kaydet, `Esc` kapat.
Kapasite (SORU-36): kişi sayısı oda tipinin en çok yetişkin / çocuk / toplam kişi sınırını aşarsa kayıt yapılır, ayrı sarı uyarı kutusunda "Kapasite uyarısı: DBL oda
tipinde en çok 3 yetişkin kalabilir, 4 girildi." görünür (engel, gerekçe ya da ek onay yok). Yeni kayıt, kart, hızlı rezervasyon ve oda planında
oda tipi değişikliğinde; kişi sayısı ya da oda tipi değişmeyen kayıtta tekrar çıkmaz. Kural Web API'nin reddettiği kuralla aynıdır
(`RoomType::exceeded`); Fidelio aktarımı ve canlı eşitleme uyarmaz.
Paylaşımlı odada (otelin kararı) toplam kişi de denetlenir: paylaşım kurulurken, paylaşanın kişi sayısı, odası ya da oda tipi değişince uyarır,
kayıt sürer. Tarih değişince yalnız yeni kesişen geceler için, paylaşan bekleme listesinden kesinleşince, iptali / no-show'u geri alınınca
ya da çıkışı geri alınınca da uyarır (odası henüz atanmamışsa paylaşanın odasında sayılır). Yalnız aynı odadaki
açık kayıtların ortak, geçmemiş geceleri sayılır; iletide aşılan geceler yazar.
Seçilen tarihlerde başka rezervasyona atanmış oda listede "atanmış (onay no)" yazar ve seçilemez (kayıttaki çakışma denetimiyle aynı kural;
çıkış günü boştur); geliş / çıkış değişince liste ekranda yenilenir. Form sunucu hatasıyla geri dönünce tarih alanları yazılan biçimde
(21.12.2026) gelir: `KeepTypedDateInput` ara katmanı, denetleyicinin ISO'ya çevirdiği eski girdiyi kullanıcının yazdığıyla değiştirir (bütün formlar).
Kayıt rezervasyon servisinden geçer: onay numarası, gece fiyatları (elle fiyat korunur), müsaitlik, oda çakışması ve arıza kontrolü.

### Profil durumu (Fidelio ACTIVE_STATUS)

Fidelio'daki alanla aynıdır: 1 aktif, 0 pasif, 3 sonlandırılmış (`terminated`), 4 birleştirilmiş (`merged`); RS PMS'te ek olarak kara liste.
Profiller listesinde ("Pasifleri göster" açıkken) aktif olmayan durum adıyla yazar. Kartta *Aktif* kutusu pasif, sonlandırılmış ve
birleştirilmiş profilde işaretsizdir; son ikisinde kutunun yanında durumun adı yazar. Başka alan düzenlenip kaydedilince durum değişmez; kutu
işaretlenirse profil aktif olur. Profil arama kutularının (rezervasyon, blok, cari, profil bağı) süzgeci değişmedi.

### Profil ekleri (Parti 4, Suite8 Profile options)

Kayıtlı profilin kartında sekmeler; her sekmenin kendi küçük formu var (profil formu F10 ile ayrıca kaydedilir).

- **Tercihler:** özel istek kodları + not (Kod tabloları → Özel istekler). Rezervasyon → Seçenekler → Özel istekler → "Profilden al" ile rezervasyona kopyalanır.
- **Bağlantılar:** çalıştığı firma, rezervasyon yaptığı firma, aile, eşi, çocuğu, asistanı. Bağlı profil adla aranır; bağlantı iki profilde de görünür
  (karşı tarafta "Çalışanı", "Ebeveyni" gibi). Firma bağlantıları yalnız firma / acenta profiline yapılır.
- **Üyelikler:** kart tipi (Kod tabloları → Üyelik kartı tipleri; rol: sadakat, cari hesap no, IATA, vergi no, firma no), numara, seviye, geçerlilik sonu.
  Numara boşluksuz büyük harfe çevrilir (`tk 123` = `TK123`); aynı tipte bir numara yalnız bir profilde olabilir (hata hangi profilde olduğunu
  söyler — HATA-63). Süresi iş gününe göre geçmiş kart kırmızı.
- **Anlaşmalı fiyatlar:** fiyat kodu + isteğe bağlı başlangıç / bitiş + **sıra** (öneri sırası, SORU-12); aynı kod için tarihler çakışamaz;
  ekleme / silme / sıra değişikliği değişiklik kaydına yazılır. Ekleme ve silme ayrı yetki: `profiles.negotiated_rates` (SORU-16; profil
  düzenleyebilen rollere varsayılan verilir). Eski PMS'ten Geçiş Merkezi → "Anlaşmalı fiyatlar (CSV)" ile alınır (profil eski no; kod; başlangıç;
  bitiş; sıra — yeniden yüklenebilir).
  Rezervasyon kartında misafir (yeni kartta aramayla seçilen dahil), firma, acenta ya da geliş tarihi değişince öneri sunucudan yenilenir
  (`/reservations/negotiated-rates`, HATA-61); firma ya da acenta seçilince anlaşmalı kodlar fiyat kodu listesinin başında "Anlaşmalı fiyatlar" grubunda gelir; seçili kod
  anlaşmalı değilse ilk anlaşmalı kod seçilir ve "Anlaşmalı fiyat önerildi: KOD (firma)" yazılır. Kayıtlı rezervasyonda misafirin kendi anlaşmaları da gruptadır.
  Fiyat kodunda "yalnız anlaşmalı" (is_negotiated) işaretliyse misafir / firma / acenta / kaynak profilinde geliş günü geçerli anlaşma yoksa kayıt
  fiyat kodu kuralı uyarısı verir (yetkili "Yine de kaydet" diyebilir). Kod, tarih ya da firma / acenta değişince yeniden denetlenir.
  "Yalnız anlaşmalı" fiyat kodu formunda işaretlenir (EKSIK-62).
- **Pazarlama:** ilgi alanları / listeler (Kod tabloları → Pazarlama kodları), gruplara ayrılmış onay kutuları.
- Profil özetinde (navigatör bilgi paneli) tercihler, üyelikler, geçerli anlaşmalı kodlar ve bağlantılar görünür. Profil birleştirmede hepsi kalan profile taşınır;
  aynı tercih ve aynı kart yinelenmez (veritabanında tekil), kalan profilde çakışan aralığı olan anlaşmalı fiyatlarda kalanınki geçerli, düşenin
  satırı silinip değişiklik kaydına yazılır (HATA-60).

### Folyo — Billing (yapıldı)

Navigatörde `Alt+B` (Billing düğmesi) seçili rezervasyonun ya da rezervasyonsuz hesabın (FA) folyosunu açar. Pencereler `Alt+1 … Alt+8`
(pencere ilk kayıtta açılır). `Alt+P` kayıt (departman kodu, birim fiyat KDV dahil, adet, açıklama), `Alt+Y` ödeme (tutar pencere bakiyesiyle
dolu gelir), `Alt+R` düzeltme (ters kayıt; bir kayıt bir kez), `Alt+T` seçili kaydı başka pencereye transfer, `Alt+O` check-out (bakiye sıfır
olmalı). Düzeltmeler varsayılan gizli, "Show corrections" ile görünür. Elle kayda kapalı kodlar (Allow Manual Post / Disabled in Billing) kullanılamaz.

### Oda Planı — Room Rack (yapıldı)

`Ctrl+L` her ekrandan açar. Odalar × günler; odası atanmış rezervasyonlar çubuk (In House yeşil, Expected mavi, Tentative turuncu),
arızalı (OOO) ve hizmet dışı (OOS) dönemler gri; dönem başından önce başlayan konaklama "‹" ile. Satırda oda tipi ve durum kısaltması
(VC, VD, OC, OD). Altta her gün dolu oda / doluluk yüzdesi ve odası atanmamış rezervasyon sayısı. 7 / 14 / 30 gün, `Alt+←` / `Alt+→`
önceki/sonraki dönem, iş gününe dön, oda tipi ve kat süzgeci. Çubuğa tıklama rezervasyon kartını açar. (Sürükle-bırakla oda değiştirme sonra.)

**Süzgeçler (Suite8 Room Plan):** oda tipi, kat, kat hizmeti durumu (Clean / Dirty / Inspected / Pick Up; odanın bugünkü durumu), oda
özelliği (Ayarlar → oda özellikleri; tanım yoksa kutu görünmez) ve **Yalnız boş**: görünen dönemin (7 / 14 / 30 gün) tamamında rezervasyon
çubuğu ve OOO / OOS dönemi olmayan odalar; içeride misafiri olan oda (bugün çıkacak ya da çıkışı geçmiş olsa da, çıkış günü
çubukta çizilmez) çıkış yapılana dek boş sayılmaz (HATA-133; dönem ileride başlıyorsa çubuklar yeter). Süzgeçler birlikte çalışır, dönem / gün sayısı değişince korunur; altta günlük doluluk her zaman
bütün otelin. Adres parametreleri `hk`, `feature`, `vacant=1`.

**Bağlantılı odalar (B6, Suite8 Connecting Rooms):** Ayarlar → Odalar → oda kartında "Bağlantılı odalar" (oda numaraları virgülle; iki yönlü
kaydedilir, kendisi ve bilinmeyen numara reddedilir, değişiklik denetim kaydına yazılır). Oda listesinde "Bağlantılı" sütunu, oda planında oda
satırında `⇄1105`, rezervasyon kartında oda seçiminde `⇄` ve odanın altında bağlantılı odalar ile konaklama tarihlerindeki rezervasyonlar
(misafir, tarih, karta bağlantı; yoksa "boş").

### Gece Kapanışı — Night Audit (yapıldı)

Çeşitli → Gece Kapanışı. Kapanış öncesi kontrol listesi: çıkışı yapılmamış misafirler ve açık kasa vardiyaları **engeller**, gelmeyen
misafirler **uyarıdır** (kapanışta No Show olur); her kontrolde ilgili rezervasyonlar ve folyo bağlantısı. Engel varken yalnız
`night_audit.override` yetkisi olan kullanıcı gerekçe yazarak geçer (gerekçe kullanıcı adıyla kaydedilir). `F10` başlatır; adımlar:
kontroller → no-show → oda ve paket ücretleri → istatistik ve gelir → iş gününü ilerlet. Yarıda kalan kapanış "devam et" ile kaldığı yerden
sürer, çift kayıt üretmez. Son kapanan günün doluluk, satılan oda, ADR, RevPAR, oda ve toplam gelir özeti ve departman kodu bazında gelir; geçmiş.
Geçmiş tablosundaki tarih ya da "Önceki gece kapanışı" kutusu (`?date=gg.aa.yyyy`, son 60 kapanış listeden seçilir) o kapanışı açar (A6):
adımları, hata iletileri, atlanan hizmet ücretleri, kontrol uyarıları (sayı, rezervasyon / folyo numaraları, amir gerekçesi) ve kapanan günün özeti.
Kapanış formu her zaman güncel iş gününündür.

**Çıkışı yapılmamış misafir (SORU-31, Varsayılan (Suite8)):** çıkışı kapanan gün ya da daha önce olup çıkışı yapılmamış içerideki misafir
(günübirlik dahil) "Departures not checked out" kontrolünde listelenir ve kapanışı durdurur. Amir onayı (gerekçe; `night_audit.override`
yetkisi) misafiri bir gece uzatır: çıkış = kapanan gün + 1, günübirlik konaklamaya çevrilir; kapanan günün gecesini oda ücreti adımı normal
yoldan yazar, daha önceki yazılmamış geceler (çıkışı geçmiş, günübirliğin giriş günü) de aynı yoldan yazılır. Uzatma değişiklik kaydına
(`night_audit_extended`, amir gerekçesiyle) ve kontrol adımı sonucuna (`due_outs_extended`) yazılır; "Bir gece uzatıldı" listesi
kapanış sürerken adımın altında, tamamlanınca tamamlanma iletisinde ve son kapanış / `?date=` görünümünde kalır. Günübirliğin
odası aynı gün başka misafire (HATA-117 uyarısıyla) verilmişse ya da oda başka nedenle uzatılamıyorsa kapanış durur ("held"), iletide
rezervasyon ve çakışan rezervasyon; misafirin çıkışı yapılır ya da diğer rezervasyon taşınır. Varsayılan (Suite8): hepsi ya da hiçbiri — önce bütün
uzayacak misafirlerin yeni gecelerinde oda çakışması denetlenir (çakışanların hepsi iletide); biri uzatılamazsa hiçbiri uzatılmaz, uzatmalar
tek işlemde yapılır (sonradan bir hata çıkarsa öncekiler de geri alınır). Genel Ayarlar → Gece kapanışı →
`auto_extend_due_outs` açıkken (varsayılan kapalı) kontrol uyarıya döner ve kapanış amir onayı beklemeden uzatır (not: "gece kapanışı
uzattı"). Olay: günübirlik 1820, 1102'de ücretsiz iki gece kaldı ve gelecek 1817'yi odaya sokmadı — önceden onay yalnız gerekçe yazıp geçiyordu.
Kontrol anındaki kalan geliş / çıkış raporu (pending_movements) uzatmadan önce alınır.

**Bekleme listesi ekranı (Suite8 Waitlist):** Rezervasyon → Bekleme Listesi (`/waitlist`, görme `reservations.view`, değiştirme
`reservations.edit`). Geliş gününe, sonra önceliğe göre (1 en önce, boş en sonda), eşitse kayıt sırasıyla; tarih, oda tipi ve neden süzgeci.
*Boş oda* oda tipinin kalış boyunca en düşük müsaitliğidir. Öncelik ve neden (Kod tabloları → Bekleme listesi nedenleri; ikisi de isteğe bağlı)
satırda ya da rezervasyon kartında girilir, değişiklik kaydına girer. *Kesinleştir* navigatördeki `Alt+W` ile aynı işlemdir. Hızlı Rezervasyon'da
dolu oda tipinin yanında *Bekleme Listesi* düğmesi kartı işaretli açar.

**İptalden sonra bekleme listesi (Suite8 Display acceptable reservations automatically):** navigatörden ya da karttan iptal edilen
rezervasyonun gecelerine rastlayan, kalış boyunca oda tipinde boş oda bulunan (*Boş oda* ≥ 1) bekleme listesi kayıtları iptal iletisinin
altında gösterilir. Geliş ve çıkışı iptal edilenle birebir aynı olanlar öncelik, sonra kayıt sırasıyla listelenir (*Kesinleştir* düğmesiyle);
yalnız başka tarihliler varsa sayısı ve bekleme listesi bağlantısı. Oda tutmayan kaydın (bekleme listesi, inquiry) iptalinde ileti çıkmaz.
Kendiliğinden kesinleştirme yoktur. Ayar: `show_acceptable_waitlist`.

**Rezervasyon seçenekleri, Fidelio Reservation 1 karşılıkları** (Ayarlar → Rezervasyon seçenekleri; varsayılanlar otelin Fidelio ekranından):

| Suite8 | Anahtar | Varsayılan | RS PMS'te |
|---|---|---|---|
| Add fixed charges to total amount for deposits | `deposit_include_fixed_charges` | açık | yüzdeyle istenen depozito, docs/22 |
| Display acceptable reservations automatically | `show_acceptable_waitlist` | açık | yukarıda |
| Blocks in meal plan forecast | `blocks_in_meal_plan` | açık | öğün sayılarına *Öğün planına ekle* işaretli blokun alınmamış ve bırakılmamış odaları girer |
| Include by default | `block_meal_plan_default` | kapalı | yeni blok formunda işaretin ilk hâli; var olan bloklar değişmez |
| Show original rate amount | `show_original_rate` | açık | kartta elle fiyatlı gece varsa kodun asıl fiyatı (toplam ve fiyat sekmesinde gece gece) |
| Show sum of extra charges | `show_extra_charges` | açık | kartta fiyata dahil olmayan paketler + sabit ücretler + ücretli envanter kalemleri (toplam ve gece gece), otel para biriminde |
| Groups Nationality Handling | `group_nationality` | açık | blok formunda *Grubun uyruğu*; üyenin profiline yazılmaz (kılavuzda böyle bir kural yok) |

Öğün tahmininde blokun kişi sayısı tutulmadığından oda başına 2 yetişkin (bloktan alma ekranının varsayılanı), pansiyon olarak bloğun fiyat
kodunun pansiyonu alınır; giriş / çıkış günü öğünleri rezervasyonlardaki kuralla sayılır. Alınan oda kendi rezervasyonuyla sayılır, geçmiş
gecenin alınmamış odası sayılmaz. Öğün sayıları ekranı hangi bloğun kaç oda-geceyle girdiğini ayrıca listeler.

**Bekleme listesinin süresi (HATA-123):** no-show adımı önce gelişi geçmiş (geliş ≤ kapanan gün) bekleme listesi (`waitlist`) rezervasyonlarını
iptal eder: iptal sebebi `WLX` "Waitlist expired" (iptal sebeplerinde yoksa kapanış oluşturur), iptal numarası verilir, ceza yazılmaz, durum
geçmişinde `waitlist → cancelled`. İptal edilenler adım sonucunda (`waitlist_cancelled`) ve ekranda no-show adımının altında listelenir; günün
iptal sayısına girer. Varsayılan (Suite8): açık — Genel Ayarlar → Gece kapanışı → `cancel_expired_waitlist` ile kapatılır (kapalıyken bekleme
listesi olduğu gibi kalır).

**Gece kapanışının oda durumu kayıtları (düşük a):** süresi biten OOO / OOS'un dönüş durumu ve hizmet durumu değişikliği oda durum geçmişine
(`pms_room_status_logs`) kaynak `night_audit` ile, kullanıcı olarak kapanışı çalıştıran (zamanlanmış kapanışta boş) yazılır; önceden `manual`
görünüyordu. MUR / DND sıfırlaması (SORU-23) kendi geçmişinde neden `night_audit`, kaynak `system` ile.

**0 tutarlı oda satırı (düşük 2):** oda ücreti adımı tutarı 0 olan oda satırını (0 fiyatlı gece, ya da gece fiyatının tamamı fiyata dahil
pansiyon payı — pansiyon satırları yine yazılır) folyoya yazmaz; gece "posted" olur, `posted_posting_id` boş kalır. Ücretsiz / otel kullanımı
geceleri zaten yazılmaz. Varsayılan (Suite8): yazılmaz — Genel Ayarlar → Gece kapanışı → "0 tutarlı oda ücretleri de yazılsın"
(`post_zero_room_charges`, Fidelio Night Audit parametresi; önceden ekranda vardı ama kullanılmıyordu) açılırsa 0,00 satırı yazılır.
Ön fatura (advance bill) yolu satırı her zaman yazar (geri alma / yeniden faturalama turunu oda satırıyla sayar).

**Kapanış sırasında folyo kaydı (HATA-106):** bir iş günü için kapanış çalışırken ("running") o güne folyo kaydı alınmaz: kasa, ön büro,
Simphony ve santral kaydı geri çevrilir ("… gece kapanışı çalışıyor: bitene kadar folyoya kayıt alınmaz"), böylece gelir ve istatistik
hesaplandıktan sonra kapanan güne kayıt düşmez. Kapanış "running" olurken otel satırını yazma kilidiyle kilitler; her folyo kaydı aynı
satırı paylaşımlı kilitle okur — kapanış, o an yazılmakta olan kayıtların bitmesini bekler, sonra gelen kayıt reddedilir (arada kayıt
kaçmaz). Kapanışın kendi kayıtları (oda / paket ücretleri, no-show cezası, hizmetler) geçer. Kontrolde duran kapanış `held`, adımda hata
alan kapanış `failed` olur (adımın hatası yazılır); ikisinde de kayıt yeniden açılır, kapanış tekrar çalıştırılınca bitmemiş adımdan sürer.
Arayüzler geçici hatayı ayrı kodla alır ve aynı isteği sonra yeniden gönderir: Simphony `N D "Gece kapanisi, tekrar deneyin"`
(`reject_reason = night_audit_running`; tekrarı yeniden değerlendirilir), santral FIAS `PA AS=NA` (aynı P# tekrarında yazılır).
Santral / TV'ye kapanış başında FIAS `NS`, sonunda (tamamlandı, `held` ya da `failed`) `NE` gider — Varsayılan (Suite8): yalnız bu kayıtları
LR ile isteyen arayüze; Genel Ayarlar → Gece kapanışı → `interface_signal` (declared / always / off). Ayrıntı docs/16.

**Takılı kalan kapanış (HATA-112):** çalışan kapanış sunucu adını, PID'ini ve son sinyalini (`heartbeat_at`: başlarken, her adım başında,
oda ücreti yazarken en çok 30 saniyede bir) kaydeder. Süreç çöker ya da öldürülürse kayıt "running", önbellek kilidi bir saate kadar
tutulu kalır. Aynı sunucuda süreci yoksa ya da Genel Ayarlar → Night Audit → "takılı sayılma süresi" (varsayılan 10 dakika) boyunca sinyal
gelmezse kapanış **takılı** sayılır: ekranda uyarı ve `night_audit.override`
yetkisi olan kullanıcıya gerekçe kutusuyla **Devral ve sürdür** düğmesi çıkar. Devralma eski kilidi kaldırır, eski süreci (sunucu, PID, son
sinyal, adım) ve gerekçeyi kullanıcı adıyla denetim kaydına yazar (`night_audit_takeover`) ve kapanışı bitmemiş adımdan sürdürür (biten
adımlar tekrarlanmaz, çift kayıt olmaz). Takılı olmayan (sinyali taze, başka sunucuda çalışan) kapanış devralınamaz: "zaten çalışıyor".

**Takılı kapanışta iş günü kilitli (SORU-28):** Varsayılan (Suite8): takılı kapanış da folyo kayıtlarını kilitler — kasa, ön büro reddedilir;
Simphony ve santral aynı geçici cevabı alır (`N D "Gece kapanisi, tekrar deneyin"`, FIAS `AS=NA`) ve kapanış bitince yeniden gönderir.
Genel Ayarlar → Gece kapanışı → "Takılı gece kapanışında folyo kaydı alınsın" (`stale_allows_postings`) açılırsa takılı kapanışta kayıt
alınır (eski HATA-112 davranışı). Sürdürülen her kapanışta (devralma, hata ya da kontrolde durduktan sonra yeniden çalıştırma) **gelir ve
istatistik adımı** bitmiş olsa da yeniden hesaplanır (günün satırları silinip yeniden yazılır, defter bakiyesi de): arada kapanan güne
düşmüş kayıt istatistiğe ve gelire girer; diğer bitmiş adımlar tekrarlanmaz.

**İş günü ilerledikten sonra kesilen kapanış (HATA-128, Suite8):** "İş gününü ilerlet" (`advance_date`) tek veritabanı işlemidir: dolu
odaların kat durumu, kapanan günün "closed", yeni günün "open" kaydı ve otelin iş günü birlikte yazılır ya da hiçbiri yazılmaz; tekrar
çalışırsa tarih zaten ilerlemişse ikinci kez ilerletmez. İlerledikten sonraki işler ayrı, tekrar çalıştırılabilir "Yeni gün: oda durumu ve
müsaitlik" (`new_day`) adımıdır (biten OOO / OOS, oda hizmet durumu, MUR / DND kaldırma ayarı, müsaitlik penceresi, blok bırakma). Kapanış bu
noktada kesilirse (hata ya da süreç öldü) ekran kesilen günü gösterir (kırmızı uyarı, takılıysa devralma formu da), F10 / devralma **kesilen
günün** kalan adımlarını sürdürür ve yeni günü kapatmaz (eski sekmeden yeni günün tarihi gelse de). Yeni günün folyo kayıtları bu sırada
kapalı değildir (kesilen kapanış eski güne aittir); IFC8 log yolunda bekletilen çekler de bu durumda beklemez, yeni güne yazılır.
Yalnız **şimdiki iş gününden bir önceki günün** kapanışı "yarıda kaldı" sayılır (HATA-130). Daha eski bir kırık çalışma (sonraki günler
kapanmışsa) sürdürülmez ve devralma istemez: sonraki kapanış başlarken "Yerine geçildi" (`superseded`) olur, notuna ve değişiklik kaydına
yazılır. Kapanış hatası iletisi hiçbir zaman boş kalmaz.

### Kat Hizmetleri — Housekeeping (yapıldı)

Kat Hizmetleri → Oda Durumu. Fidelio kodlarıyla: INS Inspected, CL Clean, DI Dirty, TU T.U (temizlik durumu) ve DND, NL No Luggage,
SO Sleep Out, NS No Service, DBL Double Lock (işaret). Oda listesi: blok+kat, ön büro durumu (Vacant/Occupied), temizlik durumu, işaret,
OOO/OOS, içerideki misafir, bugün giriş/çıkış. Sayaçlı süzgeçler `Alt+1 … Alt+8` (Vacant Dirty, Vacant Clean, Occupied Dirty, Occupied Clean,
Inspected, Arrivals, Departures, OOO/OOS), blok ve kat süzgeci. Odalar işaretlenip sağdaki düğmeyle toplu durum verilir. Durum düğmeleri kod +
arayüz dilinde ad: Türkçede "CL · Temiz", "TU · Toparlanacak" (kurulumdaki İngilizce Fidelio adı çevrilir; otel adı Ayarlar → Kod
tablolarından değiştirdiyse o ad kalır; İngilizcede Fidelio adı). İşaretler de aynı kuralla: NL "Bagaj yok", SO "Odada kalmadı",
NS "Servis istemiyor", DBL "Çift kilit", DND "Rahatsız etmeyin" (satırda ve işaret düğmesinin ipucunda). İşaret silme düğmesi "İşareti kaldır" / "Remove flag". OOO/OOS: tarih
aralığı, sebep, not; içeride misafiri ya da o dönemde odası atanmış rezervasyonu olan odaya OOO girilemez. Girişte "Sonraki durum" (Suite8 Return Status:
Dirty / Clean / Inspected / Pick Up; Varsayılan (Suite8): Dirty) seçilir; elle kaldırınca da süresi bitince de oda bu duruma geçer — süresi
biten kayıt gece kapanışında iş günü ilerlerken kapanır (kaldıran boş = sistem, HATA-104).
Sebepler Ayarlar → Kod tabloları → **Oda durum sebepleri** (Suite8 Room Status Reasons, B7): kod, ad, not zorunlu, etkin; OOO ve OOS için
tek liste — Varsayılan (Suite8). Yalnız etkin sebep seçilir; "not zorunlu" sebepte (listede `*`) not yazılmadan kayıt yapılmaz; kullanılan sebep silinmez, pasif yapılır.

**Kontrol listesi — Inspected (B5):** Ayarlar → Kontrol listeleri: kod, ad, oda tipi (boş = bütün tipler), sıra, etkin ve adımlar (her
satır bir adım, `*` ile başlayan zorunlu). Kat Hizmetleri'nde temiz / kontrollü odanın numarasının yanındaki ✓ (telefon ekranında
"Kontrol (liste)") odanın listesini açar: oda tipine ait etkin liste, yoksa genel liste. Zorunlu adımların hepsi işaretlenince oda Inspected
olur; olmazsa kontrol yine kaydedilir, oda olduğu gibi kalır ve işaretlenmeyen zorunlu adımlar söylenir. Liste tanımlı değilse kaydetmek
doğrudan Inspected verir. Aynı ekranda odanın son 10 kontrolü (kim, ne zaman, işaretlenmeyen adımlar, not); kontrol adımlarıyla birlikte
saklandığından liste sonradan değişse de geçmiş okunur. Ayarlar → Rezervasyon seçenekleri → "Inspected öncesi kontrol listesi":
**isteğe bağlı — Varsayılan (Suite8)** (toplu `INS` her zaman çalışır) ya da **zorunlu** (listesi olan oda, son kat durumu değişikliğinden
sonra geçen bir kontrol olmadan toplu `INS` ile Inspected yapılamaz).
Her değişiklik oda durum geçmişine yazılır.

**Oda servis işaretleri MUR / DND (Parti 7, Suite8 Make Up Room / Do Not Disturb):** kat durumundan ve OOO / OOS'tan bağımsız; odada
en çok bir işaret (DND açılınca MUR kapanır, MUR açılınca DND). Seçili odalara `Alt+M` MUR, `Alt+D` DND, `Alt+K` kaldır (yetki
`housekeeping.service_flags`: kat hizmetleri ve ön büro rolleri). Fidelio işaret kodu DND de bu işarete yazılır; "Kaldır" kat işaretiyle
birlikte servis işaretini de kaldırır. Süzgeç `Alt+9` MUR, `Alt+0` DND (sayaçlı); alt durum çubuğunda MUR / DND sayısı. Rozet (turuncu MUR,
mor DND) Kat Hizmetleri, telefon ekranı (MUR ve DND sekmeleri), oda planı ve House Status'ta (MUR / DND satırları, ⬇ süzgece gider) aynı renktedir;
üzerine gelince kim / ne zaman / kaynak; tıklayınca Room History'de odanın MUR / DND geçmişi (son 50 kayıt: işaret, kondu /
kaldırıldı, neden, kaynak, kullanıcı ya da API istemcisi / arayüz, zaman). Kat hizmeti Clean / Inspected verince MUR (oda zaten temiz görünse de), check-out ve oda değişiminde
(eski oda) ikisi de kendiliğinden kalkar. Gece kapanışı işaretlere dokunmaz — Varsayılan (Suite8); Genel Ayarlar →
Kat Hizmetleri → "Gece kapanışı MUR / DND işaretlerini kaldırır" (`housekeeping.night_audit_reset_dnd_mur`, SORU-23) açılırsa iş günü
ilerlerken bütün işaretler kalkar (geçmişte neden "gece kapanışı"). Oda otomasyonu / KNX: `POST /api/v1/rooms/{oda}/service-flags` (docs/11 §11.6).
**Turndown (Suite8 Housekeeping → Turndown, akşam yatak hazırlığı):** Varsayılan: kapalı; otel Genel Ayarlar → Kat Hizmetleri →
"Turndown (akşam yatak hazırlığı) listesi" (`housekeeping.turndown_enabled`) ile açar. Açıkken misafir profilinin More Fields bölümünde ve
rezervasyon kartında "Turndown istiyor" işareti görünür; yeni rezervasyonda alan boş bırakılırsa (ya da rezervasyon kart dışından — hızlı
rezervasyon, grup, kanal — açılırsa) profilin işareti geçer. Kat Hizmetleri ekranındaki "Turndown" düğmesi (`/housekeeping/turndown`) ve telefon
ekranındaki "Turndown (kalan/toplam)" sekmesi bu akşamın listesini verir: bu gece otelde kalacak (içeride ve çıkışı bugünden sonra, ya da bugün
gelecek ve odası atanmış; günübirlik hariç), işareti açık rezervasyonların odaları; kata göre süzülür, DND rozeti görünür. Kat görevlisi her oda
için "Yapıldı" ya da "İstemedi" (misafir reddetti) işaretler, "Geri al" işareti kaldırır (yetki `housekeeping.status`); kim / saat listede görünür.
Kayıt iş gününe bağlıdır (`pms_turndowns`), ertesi akşam liste yeniden başlar. Ayar kapalıyken sayfa ve işaretleme 404 döner.
Gece kapanışı dolu odaları Dirty yapar (Suite8 "Room Status after N/A if occupied", Ayarlar → Rezervasyon seçenekleri → Oda durumu; otelin
değeri Dirty, 24.12.2026; SORU-7'deki "değiştirmez" kararı kullanıcı talimatıyla kalktı). Girişten ve çıkıştan sonra da oda Dirty olur, no-show'da
değişmez; oda değişiminde eski oda Dirty. İçeride misafiri olan odaya yeni giriş (paylaşım) kirli oda uyarısı vermez.
**Girişi geri al** (Alt+U) penceresi oda durumunu sordurur (Suite8 Select room status): Clean, Inspected, Dirty, Pick Up; hazır seçim girişten
önceki durum, girişten sonra değiştirildiyse bugünkü. Odada içeride başka misafir varsa sorulmaz, durum değişmez.

### Ayarlar menüsü

Üst menüdeki *Ayarlar* gruplu açılır: Kasa, Rezervasyon, Fiyat yönetimi, Arayüzler ve aktarım, Sistem. Soldaki ayar ağacıyla aynı liste
(`App\Support\SetupMenu`); yeni ayar ekranı yalnız oraya eklenir. Üstteki arama iki dilde ekran ve grup adında ve ekranın eş
sözcüklerinde arar (`pms.setup_kw`, ekran etiketinin dil anahtarı nokta yerine `_`: "rate code" / "fiyat kodu" → Fiyat kodları, "permission"
/ "yetki" / "user rights" → Roller, "neden kodu" → Kod tabloları, "bekleme" / "waitlist" → Genel ayarlar, "night audit" / "gece kapanışı" → Genel ayarlar, "source" / "kaynak kodu" → Kod tabloları, "parola" / "password" →
Kullanıcılar …). Türkçe ek farkı tolere edilir: sözcük ya da eki (-ı/-i/-u/-sı/-lar/-ları …) atılmış kökü geçmeli ("fiyat kodu" →
"Fiyat kodları"). Yeni ekrana eş sözcük `setup_kw`'ye iki dilde eklenir. Enter ilk sonucu açar, aşağı ok sonuçlara iner, Esc kapatır.
Rapor ekranının ağaç araması da aynı kuralla iki dilde ad ve numarada arar.

### Rezervasyon seçenekleri (Suite8 Global Settings → Reservation)

**Ayarlar → Rezervasyon seçenekleri** sekmelidir; her sekme ayrı kaydedilir, öteki sekmelerin değerleri değişmez (kısmi kayıt). Her alanın
altında kısa açıklama var; İngilizce ekranda alan adı Fidelio'daki adıyla durur. Ayar araması sekmeleri ve alan adlarını / açıklamalarını
iki dilde bulur (sonuç "Rezervasyon seçenekleri › Blok" gibi o sekmeyi açar). Mobilde sekme şeridi yana kayar. Alanlar
`ReservationOptions::TABS` listesinden çizilir; başka ekipten gelen genel ayar grubu (`global:<grup>`) sekmeye kendiliğinden girer.

| Sekme | Alanlar (otelin değeri) |
|---|---|
| Genel | Check In / Check Out ve günübirlik saatleri, günübirlik odaya aynı gün geceleyen, Queue Rooms, Display acceptable reservations automatically **açık**; Default Room Type / Rate Code, Assign room if room type has only one room, Ask for Credit Card at Check-In, Show billing after check-in, Mandatory room move reason (otelin değeri bilinmiyor, kapalı gelir) |
| Oda durumu | Room Status after Check In **Dirty**, after Check Out **Dirty**, after N/A if occupied **Dirty**, after No Show **No Action**; kirli odaya giriş (Uyararak izin ver); Inspected kontrol listesi |
| Öğün planı | Meal plan, Display guests on mealplan forecast screen **açık**, Blocks in meal plan forecast **açık** (Include by default **kapalı**), Meal Plan defaults (giriş / çıkış / günübirlik günü öğünleri) |
| Kur | Kur yenileme (Dev1, `global.exchange`); Ask if new rate code has different currency **kapalı** |
| Misafir ve paylaşım | Multiple guest profile functionality **açık**, Number of adults must match linked guests **kapalı** (açılırsa 0 yetişkinli paylaşan ana misafiriyle girer, profili odayı ödeyen kaydın eksik yetişkini yerine sayılır; altında: Match children number, belge ve yaş uyarısı / giriş reddi), Show age column for accompanying guests **kapalı**, Do not copy multi guests to add on reservation **kapalı** (yani kopyalanır), Calculate Share Price Together |
| Fiyat ve paket | Show original rate amount **açık**, Show sum of extra charges **açık**, Calculate Rate Promotions **açık** (posting: No posting), Calculate day type rates **kapalı** |
| Blok | Block code format **CCCMMYY**, Groups Nationality Handling **açık** |
| Politikalar | Depozito / iptal / no-show uygulaması (Dev1, `global.policies`), ceza departman kodu, Add fixed charges to total amount for deposits **açık**, depozito kesinti kodu |
| Web | Web rezervasyonunun tipi, pazar ve kaynak kodu, durumu |

Davranışlar:

- **Oda durumu.** Giriş, gece kapanışı (dolu oda) ve çıkış odayı Dirty yapar; no-show dokunmaz. Kirli odaya giriş sorusu içeride misafiri
  olan odada (paylaşımın ikinci girişi) sorulmaz, "İzin verme" kipinde de engellemez: kirlilik içerideki misafirdendir. Canlıda kayıtlı ayar
  migration'la (`2027_01_01_100000`) bir kez bu değerlere getirilir, denetim kaydıyla.
- **Giriş ve çıkış saati.** Yeni rezervasyonda ETA giriş saatiyle dolu gelir, boş bırakılan ETD çıkış saatiyle kaydedilir; günübirlikte Day use
  saatleri. Çıkış günü resmî saat geçtiyse çıkışta (tekli, grup) uyarı ve "yine de" onayı çıkar. İş günü takvimden bir günden çok
  gerideyse saat karşılaştırılmaz.
- **Zorunlu oda değişim nedeni.** Açıkken içerideki misafirin odası nedensiz değişmez; oda planında sürükleyince neden sorulur.
  Fidelio eşitlemesi etkilenmez.
- **Tek odalı tip, kart, folyo.** Kartta açılan yeni rezervasyona tipin tek odası boşsa atanır. Bağlı kart yoksa girişte ileti çıkar.
  Tekli girişten sonra folyo açılır (folyo yetkisi olan kullanıcıda). Hepsi varsayılan kapalı.
- **Öğün sayıları.** Seçilen günün (tarih satırına tıklanır) öğün alan misafirleri: oda, ana misafir, kişi, pansiyon, öğünler. Ayar
  açıkken ek misafirlerin adları da yazılır. Sayılar ile liste aynı kuralı (Meal Plan defaults) kullanır.
- **Ek misafir profilleri.** Kapalıyken kartta ek misafir eklenmez (sunucu da reddeder); eklenmiş olanlar kalır. Yaş sütunu kapalıyken
  yaş alanı yok, gönderilen yaş yazılmaz. *Yetişkin = bağlı misafir* açıkken tek odalı rezervasyonda yetişkin sayısı, ana misafir + çocuk
  türü olmayan ek misafir sayısını tutmazsa giriş yapılmaz.
- **Kopyalama.** Kartta *Kopyala* ile açılan rezervasyon kaydedilince kaynağın ek misafirleri (tür ve yaşıyla) yeni rezervasyona bağlanır,
  denetim kaydına `companions_copied` yazılır.
- **Blok kodu.** Yeni blokta kod biçimden kendiliğinden dolar (C firma / acenta adı, N blok adı, B rezervasyonu yapan; D gün, M ay, Y yıl;
  harf sayısı kadar; YYYY dört hane): CCCMMYY → BBC0727. Kod değiştirilebilir; elle yazılan kod olduğu gibi denetlenir. Kılavuz çakışmada
  ne olacağını söylemiyor (kodun tekil olduğunu söylüyor); biçimden gelen kod kullanılıyorsa sunucu sonuna 2, 3 … ekler (tur serisindeki
  sıra numarası gibi). Kaydedilmiş kodu değiştirmek ayrı yetkidir.
- **Promosyon.** İndirim gece fiyatından düşülür, kalan yazılır; ayrı indirim kaydı yok (Suite8 "No posting"). Kapalıyken kartta promosyon
  alanı yok, promosyon bağlanamaz ve bağlı promosyon hesaplanmaz.
- **Gün tipi fiyatları.** Kapalıyken gün tipi takvimi düzenlenir ama hiçbir fiyat yolunda (fiyat sorgusu, kart, web API, yeniden hesaplama,
  tutarsızlık raporu; hepsi `RateCalculator`) uygulanmaz; Gün tipleri ekranında uyarı ve ayara bağlantı çıkar. Migration, fiyatı gerçekten
  etkileyen tanım varsa (silinmemiş fiyat kodunda gün tipli satır **ve** takvimde o tip) ayarı açık yazar; yalnız takvim ya da yalnız
  fiyat satırı varsa fiyat zaten değişmediğinden kapalı kalır.

Alan alan karşılaştırma, yapılmayanlar ve otelden istenen ekranlar: docs/29.

**Otelde kapalı, alınmadı.** Aşağıdakiler otelin Fidelio ayarlarında kapalı ve bizde karşılığı yok; ekranda işlevsiz kutu konmadı.
Kapalı davranışları bizim davranışımızla aynıdır.

| Fidelio ayarı (sekme) | Bizdeki davranış |
|---|---|
| Hourly rates (Rates) | Saatlik fiyat yok; günübirlik ayrı |
| BAR / rate availability levels, Rate levels (Rates) | Yok; fiyat kodu ve kısıtlamalar |
| Formula packages, Free nights (Rates) | Yok; paket elemanları sabit / kişi başı |
| Rate amount per guest, Packages per guest (Reservation 2) | Fiyat ve paketler rezervasyon başına |
| Frequency link for manual packages (Reservation 2) | Yok |
| Ask if new rate code has different currency (Reservation 2) | Soru yok; fiyat kodunun para birimi gelir |
| Print Regcard per Multiguest (Reservation 4) | Rezervasyon başına tek sicil kartı, ek misafirler listede |
| Autogroup, pickup agents, promotion codes in blocks (Reservation 4) | Yok |
| Recalculate promotions for whole stay, Warning for history days (Rates) | Yok; promosyon gece gece |
| Global rounding (Rates) | Yok; yuvarlama fiyat kodunda |
| Virtual suite, Upsell, Web check-in, Returnable items | Yok |

### Ayar listeleri (Fidelio "Setup → Configuration" düzeni)

Yapılan ekranlar: **Ayarlar → Outlet'ler**, **Ayarlar → Departman Kodları**. Bütün ayar listeleri aynı düzende olacak.

| Tuş | İşlev |
|---|---|
| `↑` / `↓` | Satırlar arasında gezin |
| `Enter` / çift tık | Seçili kaydı düzenle |
| `Alt + N` / `Insert` | Yeni |
| `Alt + E` | Düzenle |
| `Alt + C` | Kopyala |
| `Alt + D` / `Delete` | Sil (onay sorar; kullanımdaki kayıt silinmez, pasife alınır) |
| `Alt + U` / `Alt + O` | Yukarı / aşağı taşı (sıra) |
| `F10` / `Ctrl + Enter` | Düzenleme penceresinde Tamam |
| `Esc` | İptal / pencereyi kapat |

Hızlı arama kutusu yazarken listeyi anında süzer; `Enter` sunucuda arar. "Pasifleri göster" pasif kayıtları da listeler.

## 7.4 Modern ekler (Fidelio'da olmayan, personeli yormayan)

- **Bugün ekranı** (Kamra): giriş yapan kullanıcının ilk gördüğü özet. Fidelio ekranlarına kısayollarla tek tuşla geçilir.
- **Genel arama kutusu** (üst çubuk): oda no, ad, rezervasyon no, telefon — tek kutudan.
- **Çevrimiçi giriş** onay kuyruğu, **onay istekleri** (amire giden işlemler) bildirimleri.
- **Telefon/tablet ekranları:** kat görevlisi ve teknik servis için ayrı, sade ekranlar.

## 7.5 Onay sonrası ilk iş

Kodlamadan önce **Rezervasyon Navigatörü**, **Rezervasyon Kartı** ve **Oda Planı (Room Rack)** ekranlarının Fidelio yerleşiminde
tıklanabilir görsel taslakları hazırlanıp personele gösterilecek.

## 7.6 Adresler (URL) ve diller

**Adresler İngilizcedir**, arayüz dili ne olursa olsun: `/reservations/new`, `/profiles`, `/cashier`, `/folios/…`,
`/availability`, `/settings/…`, `/accounts-receivable`, `/night-audit`, `/housekeeping`, `/room-rack`, `/login` … (küçük harf,
kelimeler tire ile). Modül başına tek önek: kasa ekranları `/cashier/…` (hızlı kayıt `/cashier/postings`, passer-by), rezervasyonsuz
hesaplar (PM) `/financial-accounts/…`, cari hesaplar `/accounts-receivable/…`. Rota adları (`route('reservations.create')`) değişmedi; ekranlar ve testler adresleri `route()` ile üretir.

**Eski Türkçe adresler** (yer imleri, basılı bağlantılar, e-postalardaki bağlantılar) çalışmaya devam eder: her eski GET adresi
yeni adrese **301** ile yönlenir, parametreler ve sorgu dizesi korunur (`/rezervasyon/15/ozet?x=1` → `/reservations/15/summary?x=1`).
Tablo `config/legacy_paths.php` (eski adres → rota adı); yönlendirmeler bu tablodan üretilir (`routes/web.php` sonu,
`LegacyRedirectController`). Eski adrese POST / PUT gönderilmez (formlar yeni adresi kullanır). Dış sistemlerin çağırdığı adresler
değişmedi: Web API `/api/v1/…` zaten İngilizce; Simphony ve santral TCP üzerinden bağlanır.

**Sorgu parametreleri de İngilizcedir**: `?type=`, `?name=`, `?city=`, `?q=` (arama), `?department=`, `?date=`, `?from=` / `?to=`
(dönem), `?days=` (gün sayısı), `?window=`, `?corrections=`, `?tab=`, `?floor=`, `?block=`, `?room_type=`, `?room=`, `?selected=`,
`?inactive=`, `?show=`, `?archive=`, `?lang=` …; navigatör hızlı süzgeçleri `?f=in-house`, `upcoming`, `departing`, `departed`,
`future`, `tentative`, `cancelled`, `no-show`, `deposit`, `web`, `fa`, `fa-opening`, `fa-closing`, `fa-closed`, `fa-future`; mobil kat
hizmetleri sekmeleri `?f=dirty`, `requests`, `all`. **Eski Türkçe adlar** (`?tur=`, `?bas=`, `?gun=`, `?sekme=`, `?f=iceride` …) bir süre
okunmaya devam eder: her GET isteğinde `TranslateLegacyQuery` ara katmanı eski adı ve değeri yenisine çevirir (yeni ad varsa eski ad yok
sayılır); eski yoldan gelen istek de yeni yola yeni sorguyla 301 ile yönlenir (`/rezervasyon?f=iceride&ad=Smith` →
`/reservations?f=in-house&name=Smith`). Tablo `App\Support\Http\LegacyQuery`: genel eşleme, ekrana göre farklı olanlar
(uyandırma ve seyir defterinde `gun` → `date`, cari hesaplarda `tip` → `type`, mutabakatta `bolum` → `section`) ve değer çevirileri.
Formların POST alanları da yeni adları kullanır (ör. onay mektubu `lang`, cari ekstre `from` / `to`).

**Dil eklemek** (klasörü koymak yeterli):

1. `lang/en/` klasörünü `lang/<kod>/` olarak kopyalayın (kod: `de`, `ru`, `pt_BR` …).
2. `lang/<kod>/meta.php` içinde görünen adı yazın: `return ['name' => 'Deutsch'];`
3. `pms.php` (arayüz) ve isteğe bağlı `letter.php` (onay mektubu; varsa mektup dili olarak da sunulur) dosyalarını çevirin.
   Laravel doğrulama iletileri için `validation.php` eklenebilir (`lang/tr/validation.php` örnek).
   Tarih karşılaştırma iletilerinde (`after`, `before`, …) `:date` ya tarih / tarih sözcüğü (`date_words`: bugün, yarın) ya da diğer alanın
   adıdır. Türkçe ileti ":date tarihi / tarihinden" der; alan adı zaten "… tarihi" ile bitiyorsa ("Başlangıç tarihi") ikinci "tarihi"
   yazılmaz (AppServiceProvider). İngilizce: "End date must be on or after Start date."
4. `php artisan pms:lang-check <kod> --keys` eksik / fazla anahtarları listeler; eksik anahtar arayüzde İngilizce görünür
   (İngilizce varsayılan ve yedek dildir). Aynı dosyada aynı düzeyde iki kez yazılmış anahtar da hata sayılır (PHP sonuncuyu
   tutar, ilki sessizce ezilir). Canlıda `php artisan config:cache` yeniden çalıştırılır.

Dil seçicisi (üst çubuk, giriş ekranı, kullanıcı kartı) `config('app.locales')` listesini gösterir; liste `lang/` altındaki
`pms.php` içeren klasörlerden kurulur (`App\Support\Locales`), İngilizce hep ilk sıradadır.

## Logo ve giriş fotoğrafı

`App\Support\Branding`; ekran: *Setup → Logo ve giriş ekranı* (`setup.options`).

- **Varsayılanlar** `public/img/brand/` altındadır: `logo.svg`, koyu zemin için `logo-light.svg`, giriş fotoğrafı `login.jpg`; sekme simgesi
  `public/favicon.svg` ve `favicon.ico`.
- **Nerede görünür:** giriş ve şifre değiştirme ekranı (tam ekran fotoğraf, örtü, ortada logo ve kutu); üst çubuk; ana sayfanın arkasında çok soluk
  (yazdırılmaz); `layouts/print` kullanan bütün belgeler (folyo, fatura, proforma, depozito, makbuz, vardiya, komisyon, ekstre, kayıt kartı, rapor
  çıktısı). Onay mektubunun kendi başlığı (`public/img/letter`) vardır, ikinci logo eklenmez.
  Toplu kayıt kartında logo her kartın başındadır. Gece kapanışı arşivi rapor çıktısıyla aynı sayfadan basılır. Ekran raporlarında logo yoktur.
- **PDF:** RS PMS sunucuda PDF üretmez; çıktı tarayıcının yazdırmasıdır ve SVG'yi basar. E-postayla giden ekstre ve zamanlanmış rapor ekinde logo belgenin
  içine gömülüdür (dışarıdaki alıcı iç adrese ulaşamaz).
- **Yükleme:** JPG / PNG / WebP (SVG yok: betik taşıyabilir); fotoğraf en çok 8 MB ve en az 800 × 450, logo en çok 2 MB ve en az 100 × 100, ikisi de en çok
  25 megapiksel. Resim çözülüp yeniden kodlanır (logo PNG, en uzun kenar 1200; fotoğraf JPEG, 2560). Değişiklik denetim kaydına yazılır.
- **Dosyalar** `storage/app/private/branding/` altında sabit adladır (`logo.png`, `login-background.jpg`): gece yedeğine girer, `scripts/sifirla.sh`'tan
  sonra da kalır. Oturumsuz yalnız `/login/logo` ve `/login/background` verilir; adreste dosya adı yoktur.
