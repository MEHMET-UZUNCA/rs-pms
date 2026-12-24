# 29. Suite8 Global Settings karşılaştırması (Reservation, Billing)

Kaynak: Oracle Suite8 Setup Manual V8.9 (S = metnin satırı), Reservations Manual (R = satır) ve sürüm notları (TT numarası). Karşılık:
Ayarlar → Rezervasyon seçenekleri (`ReservationOptions`) ve Genel ayarlar (`GlobalSettings`).

Durum: **var** · **düzeltildi** (bizde vardı, davranışı farklıydı) · **eklendi** (yoktu; varsayılan kapalı / boş, yani önceki davranış) ·
**farklı** (bilerek bırakıldı, nedeni yazılı) · **yok** · **kullanılmıyor** (otelde kapalı ya da kapsam dışı). Otelde kapalı bilgisi
docs/07'deki listeden (24.12.2026 ekranları); "otelin değeri?" yazan satırın değeri bilinmiyor (§5).

## 1. Reservation

### Reservation 1 (S 16948–17270)

| Suite8 alanı | Anlamı | Bizde | Durum |
|---|---|---|---|
| Default Check Out Time, Day use Default Check Out Time (S 16954, 16961) | Resmî çıkış saati; geçtiyse kasiyer çıkışta uyarılır. Kartta C/O time boşsa bu saat yazılır (R 1550) | `check_out_time`, `day_use_check_out_time`: çıkışta "Çıkış saati geçti" uyarısı ve "Yine de çıkış" (tekli ve grup); yeni rezervasyonda boş ETD bu saatle kaydedilir. "Late C/O" işareti günübirlikte Day use saatine bakar | düzeltildi (uyarı ve doldurma yoktu) |
| Default Check In Time, Day use Default Check In Time (S 16958, 16965) | Yeni rezervasyonda hazır gelir | `check_in_time`, `day_use_check_in_time`: kartta ETA dolu gelir, günübirlik işaretlenince Day use saatine geçer | düzeltildi (ayarın etkisi yoktu) |
| Default Room Rev. Department (S 16968) | Oda gelirinin varsayılan kodu | Fiyat kodunun departman kodu (zorunlu alan) | farklı: her fiyat kodunda ayrı, genel varsayılana gerek yok |
| Default Rate Code (S 16970), Default Room Type (S 16975) | Yeni rezervasyonda seçili gelir | `default_rate_code`, `default_room_type`; boşken listenin ilki seçilir | eklendi; otelin değeri? |
| Default Calc Room Type, Copy Room Type to calc room type (TT 20867) | Fiyat oda tipi (Rate Room Type) | Oda tipi değişince ikisi birlikte; odaya taşımada fiyat oda tipi kalır | var (sabit) |
| Room Status after Check In / Check Out / N/A if occupied / No Show (S 16979–17006) | Odanın yeni durumu | `status_after_*` | var |
| Message Printout / SMS Template (S 17007, 17012) | Mesaj şablonu | SMS gönderimi yok | kullanılmıyor (mesaj) |
| Default Folio Style, Confirmation Letter Storage Format, Reservation edit screen size (S 17020–17032) | Basım biçimi, ekran boyu | Tek folyo biçimi; onay mektubu şablondan | yok (gerekmiyor) |
| Meal plan functionality (S 17033) | Öğün sayıları | `meal_plan` | var |
| Show meal plan tab by default (S 17039) | Kartta öğün sekmesi | Ayrı seçenek yok; `meal_plan` açıkken görünür | farklı (önemsiz) |
| Blocks in meal plan forecast, Include by default (S 17042, 17056) | Blok odaları öğün sayısında | `blocks_in_meal_plan`, `block_meal_plan_default` | var |
| Include All / Exclude All (S 17059) | Var olan bütün blokları toplu işaretle | Blokta tek tek | yok (küçük, bir kez kullanılır) |
| First day / Departure day / Day use meals (S 17064–17074) | Hangi öğün sayılır | `meals_*` | var |
| Market Code mandatory (S 17075) | Rezervasyonda ve hesapta (FA) pazar kodu zorunlu | Rezervasyonda her zaman zorunlu (veritabanı da ister). Hesapta ayrı ayar: Billing `fa_market_mandatory` (S 11670) | farklı: kapatılamaz; ekranda yok |
| Show Advanced Billing Authorization Menu (S 17079) | Menü | Ön provizyon kartın Seçenekler sekmesinde | var (sabit) |
| Long Descriptions for single select (S 17083) | Kodun açıklaması | Listelerde her zaman kod ve ad | var (sabit) |
| Show net amount on screen (S 17089) | Net tutar | Kartın fiyat sekmesinde gece gece | var (sabit) |
| Show sum of extra charges, Show original rate amount (S 17092) | Ek ücret, asıl fiyat | `show_extra_charges`, `show_original_rate` | var |
| Tax free adult option (S 17107) | Vergisiz yetişkin kutusu | Vergi muafiyeti (docs/20 §1) | kullanılmıyor |
| Special attributes page (S 17115) | Özel alanlar sekmesi | Yok | yok (büyük, §4) |
| Edit price without packages (S 17121) | Fiyat alanı ayrı basılan paketi içermez | Kart fiyat kodunun fiyatını, ek paketleri ayrı toplam olarak gösterir | farklı: iki tutar da ekranda; otelin değeri? |
| Set nopost flag for cash departments (S 17132) | Nakit ödemede No Post kendiliğinden | Rezervasyonda ödeme yöntemi alanı yok; "Oda hesabı açık" elle | yok (§4) |
| Automatic Link Credit Cards to Profiles (S 17136) | Kartı profile bağla | 8.10'da güvenlik nedeniyle kaldırıldı (TT 23881) | kullanılmıyor |
| Ask for Credit Card at Check-In (S 17141) | Girişte kart istenir | `ask_credit_card_at_check_in`: bağlı kart yoksa girişte ileti; grup girişinde üye onay bekler. Kart kartın Garanti alanından girilir | eklendi; otelin değeri? |
| Hide deleted package question at Check-In | Silinen paket geri eklensin mi sorusu | Fiyat kodunun paketi rezervasyondan silinemez, soru doğmaz | yok (gerekmiyor) |
| Use Turnaway Functionality (S 17162) | Karşılanamayan talep | Rezervasyon → Turnaways, müsaitlikten açılır; iptal ekranından ve zorunlu değil | var (sabit açık) |
| Guest Transportation (S 17170) | Transfer | Kart → Seçenekler | var (sabit açık) |
| Always calculate full length of stay for rates (S 17174) | En az / en çok gece kuralı toplam konaklamaya bakar | Kural toplam geceyle denetlenir | var (sabit açık); otelin değeri? |
| Party functionality, Room Owner Management (S 17185, 17198) | Grup modülsüz çoklu, devre mülk | — | kullanılmıyor |
| Rates with special rhythm on the first night of the week / month / year (S 17188) | Haftalık / aylık fiyatın yazılma günü | Fiyat gece gecedir | yok (para, §4) |
| Add fixed charges to total amount for deposits (S 17194) | Yüzde depozitoda sabit ücret | `deposit_include_fixed_charges` | var |
| Booking position (S 17200) | Opsiyonlu blok odalarının bir kısmı kesin sayılır | Yok | yok (§4) |
| Queue Rooms Handling (S 17227) | Oda kuyruğu | `queue_rooms` | var |
| Add on reservation profile select first (S 17235) | Kopyalamada önce profil sorulur | Kart açılır, misafir kartta değişir | farklı (kapalı hâli gibi) |
| Display acceptable reservations automatically (S 17246) | İptalden sonra bekleme listesi | `show_acceptable_waitlist` | var |
| Assign room if room type has only one room (S 17263) | Tipin tek odası kendiliğinden atanır | `assign_only_room`: kartta açılan yeni rezervasyon; oda doluysa atanmaz | eklendi; otelin değeri? |
| Groups Nationality Handling (S 17267) | Grubun uyruğu | `group_nationality` | var |

### Reservation 2 (S 17272–17676)

| Suite8 alanı | Anlamı | Bizde | Durum |
|---|---|---|---|
| Exchange rates: Refresh at check in, method, Value, Day (S 17278–17328) | Sözleşme kuru | `global.exchange` (docs/20 §14) | var (ayrı denetim) |
| Lock exchange rate after group split, Constant local amount …, Increase total foreign price … (S 17329, TT 18069) | Grup kuru sabit; yerel paket tutarı | Yok | ayrı denetim (kur sekmesi) |
| Ask if new rate code has different currency, Answer No aborts (S 17335) | Döviz değişirken soru | Fiyat kodunun dövizi gelir | kullanılmıyor |
| Multiple guest profile functionality (S 17356) | Ek misafir profilleri | `multiple_guest_profile` | var |
| Number of adults must match linked guests; Allow saving, deny check in (S 17375, 17381) | Sayı tutmazsa kayıt, alt seçenekle yalnız giriş reddedilir | `adults_match_linked_guests`: kayıt olur, giriş reddedilir | farklı: her zaman "Allow saving, deny check in" gibidir; bizde ek misafir kayıttan sonra bağlanır, kaydı reddetmek yeni rezervasyonu olanaksız kılardı |
| Match children number (S 17403) | Çocuklar da sayılır | `match_children_number` | eklendi |
| Warning if guest documents are not entered; Deny check in if documents are not entered (S 17392, 17398) | Doğum tarihi, doğum yeri, uyruk | `guest_documents_warn`, `guest_documents_deny_check_in`; Suite8'deki gibi yalnız "adults must match" açıkken | eklendi |
| Show age column (S 17409); Warning if guest age is not entered; Deny check in if age is not entered (S 17413) | Ek misafirin yaşı | `show_guest_age`; `guest_age_warn`, `guest_age_deny_check_in` | var; eklendi |
| Display guests on meal plan forecast screen (S 17421) | Misafir listesi | `meal_forecast_guests` | var |
| Do not copy multi guests to add on reservation (TT 22671) | Kopyada ek misafir | `copy_guests_to_add_on` (tersi) | var |
| Rate amount per guest, Disable posting per guest, Packages per guest, Bonus Points per linked guests (S 17429–17515, TT 22526) | Kişi başı fiyat ve kayıt | Rezervasyon başına | kullanılmıyor |
| Frequency link for manual packages (S 17517) | Elle paketin sıklığı | — | kullanılmıyor |
| Amenity functionality / tab / Default Cycle / override (S 17530–17552) | İkramlar | Kart → Seçenekler, günlük / bir kez; varsayılan döngü ayarı yok | var (sabit açık) |
| Free nights, Percentage packages, Formula packages (S 17553, 17611–17668, TT 21874) | Ücretsiz gece, yüzde paket | — | kullanılmıyor |
| Police export (S 17583–17610) | Ülkeye özel aktarım | Kayıt kartı / polis formu basılır | kullanılmıyor |
| Confirmation Letter / Correspondence Control (S 17669) | Mektup müdür onayıyla gider | Mektup doğrudan gönderilir | yok; otelin değeri? |

### Reservation 3 (S 17677–18162)

| Suite8 alanı | Anlamı | Bizde | Durum |
|---|---|---|---|
| Transponder, kart bağlama ve kart hesapları (S 17683–17747) | Turnike / indirim kartı | — | kullanılmıyor |
| Reservation colour defaults (S 17748) | Renk VIP ya da garanti koduna göre | Yok | yok (§4) |
| Number Cycle for Registration Cards, Same number for shares (S 17754, 17775) | Kayıt kartı numarası | Yok | yok; otelin değeri? |
| Using Allgau Interface (S 17762) | Almanya arayüzü | — | kullanılmıyor |
| Offers, Option date (S 17782, 17799) | Teklif durumu | Opsiyon (tentative) ve opsiyon tarihi | yok (§4) |
| Allow checkin without room for next day (S 17803) | Yalnız ilk gece odalı giriş | Oda bütün konaklamaya atanır | yok (§4) |
| Allow making profile inactive if only cancelled reservations linked (S 17816) | Pasifleştirme koşulu | Profil koşulsuz pasif olabilir | farklı (kısıt yok) |
| Show acceptable desired rooms (S 17825) | İstenen oda boşalınca liste | Yok | yok (§4) |
| Trend chart (S 17840), RFM history (S 18063), Assign rate code interest code (S 17849) | Pazarlama | — | kullanılmıyor |
| Read only profile details on reservation edit (S 17854) | Kartta profil değişmez | Kartta profil salt okunur, profil ekranı ayrı yetki | var (sabit) |
| Object Scripting, Availability custom view, View name for filtering guests (S 17860, 18006, 18131) | Özelleştirme | — | kullanılmıyor |
| Link booker to company, source or travel agent (S 17924) | Rezervasyonu yapan firmaya bağlansın mı | Yok | yok (§4) |
| Don't allow local pickup from web enabled blocks, Availability limit usage, Use Promotion Codes in Blocks, Use Block Pickup Agents (S 17940, 17962, 18089, TT 15386) | Web / kanal | — | kullanılmıyor (kanal) |
| Use multi res edit (S 17945) | Birden çok rezervasyon tek ekranda | Yok | yok (büyük, §4) |
| Post daily charges after check-in (S 17975) | Oda ücreti girişte yazılır | Gece kapanışında yazılır | yok (para, §4); otelin değeri? |
| Show billing after check-in (S 17992) | Girişten sonra folyo; grup girişinde yok | `show_billing_after_check_in`: tekli giriş, folyo yetkisi olan kullanıcı. Girişi sorulacak paylaşan varsa önce o sorulur | eklendi; otelin değeri? |
| Calculate share price together (S 18042) | Paylaşım fiyatı | `calculate_share_price_together` | var |
| Block code format (S 18048) | Blok kodu | `block_code_format` | var |
| Post master / sub packages as one amount (S 18084) | Paket tek tutar | Paket elemanı başına kayıt | yok (para); otelin değeri? |
| Registration Card Template, Batch, Print Regcard per Multiguest (S 18106–18162) | Şablon | Tek şablon; ek misafirler listede | kullanılmıyor |
| Mandatory room move reason for checked in guests (TT 18531, 21096, 22391) | İçerideki misafir nedensiz taşınmaz, neden paylaşana da yazılır | `room_move_reason_mandatory`: kartta ve oda planında (sürükleyince neden sorulur) | eklendi; otelin değeri? |
| Autogroup on by default (TT 21125), Child Ages (TT 15126), Link Calendar Events (TT 23668), Room relations / Connecting doors (TT 24493) | — | Bağlantılı odalar var; ötekiler yok | kullanılmıyor |
| Allow editing a new reservation without Profile Search in Rate Query (TT 22419) | Fiyat sorgusundan profilsiz kart | Kartta misafir adı yazılır, arama zorunlu değil | var (sabit) |
| Sale date is current date instead of hotel date (TT 22423) | Kayıt günü sistem tarihi | İş günü | var (kapalı hâli) |
| Quick profile link screen for reservations (TT 2817) | Yeni rezervasyonda bağlı profiller | Yok | yok (§4) |

### Reservation 4 (S 18164–18256)

| Suite8 alanı | Bizde | Durum |
|---|---|---|
| Returnable Items, Hotel segmentation, Virtual Suite Handling, Vacation sharing, Upsell (S 18170–18256) | — | kullanılmıyor |
| Hide Group functionality (S 18232) | Grup her zaman görünür, yetkiyle | var (kapalı hâli) |
| Default search criteria on Block Search (TT 11078) | Blok listesinde süzgeç, hazır süzgeç ayarı yok | yok (küçük) |
| Automatic Cancel by Guarantee Code (TT 18227) | Yalnız gelişi geçen bekleme listesi iptal edilir | yok (§4) |
| Enable Group Apply Changes outside the Group edit window (TT 15930) | Grup değişikliği blok ekranından | yok |
| Early Arrival / Late Departure Room status records (TT 24470) | — | ayrı iş (Early Arrival / Late Departure) |
| Bed Management (ayrı kılavuz) | — | kullanılmıyor |

### Rates (S 18261–18348)

| Suite8 alanı | Bizde | Durum |
|---|---|---|
| Calculate Rate Promotions; Posting rules, Department (S 18268–18288) | `calculate_rate_promotions`; yalnız "No posting" | var; Internal split / Separate posting yok (para) |
| Recalculate Promotions for the whole stay, Warning for History days (TT 21848) | Gece gece | kullanılmıyor |
| Hourly Rates, Rate Availability Levels, Rate Levels, Global Rounding (S 18289, 18327, TT 15255, 21945) | — | kullanılmıyor |
| Calculate day type rates (S 18293) | `day_type_rates` | var |
| Day type rates turn to manual, Average day type rate, Apply first day price, Number of adults (S 18303–18326) | — | kullanılmıyor (gün tipi kapalı) |
| Suppress Rates (S 18338) | Yok | yok; otelin değeri? |
| Apply rate linkage from master company accounts (S 18343) | Yok | yok; otelin değeri? |
| Enable favourite rates functionality (TT 20097) | Yok | yok (küçük, fiyat kodu çoksa yararlı) |

### Policies (S 18349–18381) ve Luggage (S 18382 ve sonrası)

| Suite8 alanı | Bizde | Durum |
|---|---|---|
| Deposit / Cancellation / No show action, department, text, Disable deposit for existing (S 18349) | `global.policies`, docs/22 | var |
| Early Arrival / Late Departure (TT 18695, 19345) | — | ayrı iş |
| Financial account group for fees (S 18375) | Ceza rezervasyonun kendi folyosuna | farklı (docs/22) |
| Luggage label: numara, basım, giriş / çıkışta pencere (S 18390) | Bagaj ekranı var; etiket ve giriş / çıkış sorusu yok | yok (küçük–orta); otelin değeri? |

## 2. Etkisiz ayarlar (temizlendi)

Genel ayarlar ekranında görünüp hiçbir kodun okumadığı alan kalmadı; `GlobalSettingsEffectTest` her alanın okunduğunu denetler.
Ekrandan kaldırılan alanın `pms_settings`'teki kayıtlı değeri silinmez (`GlobalSettings::save` korur).

**İşlevi yazılanlar**

| Alan (varsayılan) | Kılavuz | İşlev |
|---|---|---|
| `payment_receipts` (açık) | S 11782 | Folyo ödemesinden ve depozitodan sonra ve satırda makbuz bağlantısı. Cari hesaba aktarım ve depozito mahsubunda yok. Kapalıyken bağlantı ve sayfa yok |
| `foreign_currency_cards` (açık) | S 11794 | Kapalıyken kartla dövizli tahsilat reddedilir; dövizli iade yapılabilir |
| `telephone_details_on_invoice` (açık) | S 11543, Cashier 2697 | Basılan folyo ve faturada aranan numara ve süre; kapalıyken yalnız "Tel". Basım sayfasında o basım için değiştirilir. Kayıt ve tutar değişmez. Aramanın saati metinde tutulmadığından basılmaz |
| `print_payment_receipt` (açık) | S 11110, Cashier 8189 | Cari tahsilattan sonra "makbuz yazdırılsın mı"; tahsilat satırından yeniden basılır. Var olan tahsilatın dağıtımında sorulmaz |
| `create_new_invoice` (açık) | S 11100 | Kapalıyken cari hesapta elle borç / alacak kaydı yok (form gizli, sunucu reddeder) |
| `check_imbalance_accounts` (kapalı, yeni anahtar) | S 16194, Misc. 970 | Açıkken çıkışı yapılmış rezervasyonda ya da kapanmış hesapta bakiye varsa gece kapanışı durur; öteki kontroller gibi amir onayıyla geçilir. Eski `check_imbalance` açık kayıtlı olduğundan okunmaz: kapanış kendiliğinden durmasın |
| `show_more_fields` (açık) | S 16401 | Kapalıyken profil ekranında More Fields bölümü yok; kayıtlı değerler korunur. Suite8'de kişi ve firma için ayrı, bizde tek |
| `startup_language` (boş = uygulama dili) | S 13176 | Giriş ekranının dili; kullanıcının dili önceliklidir |
| `first_day_of_week` (pazartesi) | S 13181 | Gün tipi takviminin ilk günü (tek haftalık takvim) |
| `zip`, `mobile`, `fax`, `bank_*` | S 13150 | Belge şablonlarında `{hotel_zip}`, `{hotel_mobile}`, `{hotel_fax}`, `{bank_name}`, `{bank_account}`, `{bank_clearing}`, `{bank_iban}`, `{bank_bic}`; hazır şablonlara eklenmedi |

**Ekrandan kaldırılanlar**

| Alan | Neden |
|---|---|
| `max_open_windows` | Aynı anda açık kasa penceresi sayısı (S 11249); tarayıcıda karşılığı yok |
| `fiscal_year_start_month`, `fiscal_year_start_day` | İstatistik yılı (S 11255). Yıl toplamları ve bütçe takvim yılıyla; değiştirmek geçmiş karşılaştırmaları etkiler |
| `store_unprinted_folios` | Folyolar zaten saklanır ve her zaman açılır (S 11375, Cashier 5770) |
| `new_invoice_number_after_reinstate` | Bugün hep yeni numara (açık hâli). Kapalı hâli kesilmiş numarayı yeniden kullanır: fatura numarası düzeni (S 11380) |
| `ar_account_mandatory` | Cari hesapsız city ledger çıkışı bizde yok, yani hep zorunlu (S 11043). İsteğe bağlı olsa tutar cari defterde karşılıksız kalırdı |
| `credit_card_account_type` | Kart tahsilatını cari hesapta toplama (S 11062); büyük, para düzeni |
| `folio_style` | Cari fatura şablonu (S 11098); tek fatura biçimi var |
| `separate_reminder_letters` | Seviye başına ayrı mektup (S 11132). Seviye bizde hesapta, faturada değil; açık kayıtlı değer mektupları kendiliğinden değiştirirdi |
| `check_imbalance` | Yerine `check_imbalance_accounts` |
| `automatic_start` | Otomatik gece kapanışı (S 16150): gün, saat, kullanıcı ve sorulara yanıt ister; büyük ve para etkili |

## 3. Billing ve kasa (yalnız tablo, düzeltme yapılmadı)

Kılavuzda ayrı bir "Cashiering" genel ayar sekmesi yok; kasa alanları Billing 1–3 içinde. **Para** = davranışı folyo / kasa tutarını değiştirir.

### Billing 1 (S 11243–11437)

| Suite8 alanı | Bizde | Durum |
|---|---|---|
| Maximum Number of open Billing Windows (S 11249) | — | kaldırıldı (§2) |
| Fiscal Year Start Month / Day, used for statistics (S 11255) | İstatistik takvim yılı | kaldırıldı (§2) |
| Imported Deposits Cashier / Department, Number Cycle for Automatic FAs (S 11263–11281) | FA numarası tek seri | kullanılmıyor |
| Lost Posting Financial Account (S 11282) | Yazılamayan arayüz kaydı reddedilir / kuyrukta kalır | farklı (para) |
| Report Template for Guest Checks, Invoice History Print Job (S 11293) | — | yok (gerekmiyor) |
| Billing guest search filter defaults (S 11303–11336) | Varsayılan süzgeç ayarı yok | yok |
| Enable Proforma Invoice: Type 1 Advance, Type 2 Proforma (S 11337) | `proforma_invoice` (Type 2 gibi, kayıtsız); Type 1 = ön fatura (docs/20 §9), her zaman açık | var |
| Enhanced Proforma Handling (TT 19348), Store Proforma like normal invoices (TT 24119) | Yok | yok |
| Print Information folios only once, Don't use 'Invoice Copy', no. of copies on payment type (S 11355, 11395) | Kopya sayısı ayarı yok | yok |
| Default start date of billing instructions to system date (S 11367) | Yönlendirme tarihi elle | yok (para) |
| Store unprinted folios during N/A (S 11375) | Folyolar silinmez, her zaman erişilir | var (sabit açık) |
| New Invoice Number after Reinstate (S 11380) | İade faturasından sonra yeni fatura her zaman yeni numara | var (sabit açık) |
| Print Invoice when Balance is zero (S 11386) | Faturasız harcama varsa bakiye sıfırken de basılır | var (sabit açık) |
| Arrangement codes on payments / paid outs (S 11389) | Yalnız departman kodu tanımında | farklı |
| Fixed bill number per stay (S 11401) | Her fatura yeni numara | farklı (mali belge) |
| Advance Package Handling, allowance ayarları (S 11405–11416) | Paket hakkı (allowance) her zaman açık; FA'ya yönlenmez | var / farklı (para) |
| Enable Advance Postings (S 11417) | Ön fatura (docs/20 §9) | var (sabit açık) |
| Tour Operator Invoice, fixed charges, proforma (S 11420–11432) | Cari ve blok ana hesabı | yok |

### Billing 2 (S 11438–11709)

| Suite8 alanı | Bizde | Durum |
|---|---|---|
| Use house bank, profile, cashier (S 11444) | Kasa devri / merkez kasa hareketi (docs/19), FA kaydı olmadan | farklı (para) |
| Enhanced pre-arrival posting handling, FA groups (S 11452) | İptal / no-show'da ön kayıtlar rezervasyonun folyosunda kalır | farklı (para) |
| Use automated invoicing, colour coding for window types (S 11465, 11474) | Pencere tipi var, renk yok | kullanılmıyor |
| Rebate cards; posting rebate functionality, Master Posting Only, barcode (S 11486, 11586–11631) | İndirim kodları (docs/20 §5) | var / kart yok |
| Post net amount for tax free adults (S 11498) | Vergi muafiyeti `tax_exemption_handling` | farklı (para) |
| Negative article counters (minibar) (S 11503) | Eksi harcama ayrı yetki (`negative_post_requires_permission`) | farklı (para) |
| Show 0 postings (S 11507) | `show_zero_postings` | var |
| Hints on postings, department code display order, custom colours, grid lines (S 11524, 11554, 11632–11659) | — | yok (görünüm) |
| Switch way of entering exchange rates (S 11530) | 1 döviz = x otel parası (sabit) | var (kapalı hâli) |
| Default to display telephone details on invoice (S 11543) | `telephone_details_on_invoice` | var |
| Enable modify button on cashier closure (S 11551) | Kapanan vardiyanın sayımı değişmez | farklı (para; kapalı hâli) |
| Print petty cash receipt by default (S 11560) | `petty_cash_receipt` | var |
| Enable City Ledger Authorisation (S 11567) | Cari ödeme, cari hesap ve limit denetimiyle; rezervasyonda "Direct Billing" onayı yok | farklı (para) |
| Default Market / Source for FA's, mandatory (S 11661–11677) | `fa_default_*`, `fa_*_mandatory` | var |
| Default Channel, mandatory (S 11667, 11678) | — | kullanılmıyor (kanal) |
| Rounding Value for tax postings (S 11682) | 2 hane (sabit) | farklı (para) |
| Cashier for AutoCheckout FAs (S 11684) | Gece kapanışı hesabı kapatmaz, uzatır | farklı (para) |
| Balance Transfer Department (S 11688) | Bakiye tek satırla değil, kayıtlar tek tek aktarılır | farklı (para) |
| Folio Supplement 1 / 2 (S 11695) | Yok | yok |

### Billing 3 (S 11710–11860)

| Suite8 alanı | Bizde | Durum |
|---|---|---|
| Checkout without closing folio, automatic FA creation (S 11716, 11747) | `checkout_without_closing_folio` + `auto_fa_on_checkout`: ikisi birlikte; bakiye hesaba geçer. FA'sız "Vacant" durumu yok | farklı (para) |
| Vacate departing guest automatically at check in, Never show message (S 11733, 11742) | Dolu odaya giriş reddedilir; önce çıkış | farklı |
| Notify about Guest Messages before Check out (S 11758) | `notify_messages_before_checkout` | var |
| Send Invoices as Email from Billing History / Folio (S 11771, TT 15877) | Yok (ekstre ve onay mektubu e-postayla gider) | yok |
| Enable Payment Receipts, Store in Billing History (S 11782, TT 22380) | `payment_receipts`; makbuz saklanmaz, kayıttan yeniden basılır | var |
| Enable Monthly Exchange Rates (S 11784) | Günlük kur | yok (para) |
| Enable Foreign Currency Credit Cards (S 11794) | `foreign_currency_cards`; döviz her ödeme kodunda girilir | var |
| Enable Billing Instruction Limits (S 11799) | Yönlendirmede tutar sınırı yok | yok (para) |
| Warning On Posting Amount Limit (S 11802) | `posting_warning_limit` | var |
| Pre arrival / Post departure keys, FA groups (S 11814–11843) | — | kullanılmıyor (kapı kilidi) |
| Allow Separate Folio Numbers for City Ledger (S 11844) | Tek fatura serisi | farklı (mali belge) |
| Post all days' charges on early checkout (S 11853) | Kalınmayan geceler iptal edilir, soru yok | farklı (para) |
| Group Postings belonging to the same Checknumber (S 11856, TT 12907) | Çek numarası satırda, gruplanmaz | yok |
| Second confirmation on Cashier Closure (TT 20087) | Kapanış onayı bir kez | yok |
| Advanced Posting Split, contact details on window, arrangement code to tax posting (TT 21413, 22596, 18594) | — | yok |

Bizde olup Suite8 Billing sekmesinde olmayanlar: `default_credit_limit`, `penalty_transaction_code` (Suite8'de Policies), `pos_reject_over_limit`,
`blind_cashier_closing`, `no_show_penalty_non_guaranteed`, `deposit_request_same_currency_only`, `refund_cap_credit_balance`,
`negative_post_requires_permission`.

## 4. Yapılmayan büyük ya da para etkili eksikler

Boy: K küçük (bir ekran), O orta (birkaç ekran ve servis), B büyük (yeni kavram, geçiş ve rapor etkisi).

| Konu | Boy | Etkisi |
|---|---|---|
| Post daily charges after check-in | O | Oda ücreti girişte yazılır; gece kapanışı, erken çıkış ve paylaşım kuralları değişir. Otelde açıksa önemli |
| Set nopost for cash (rezervasyonda ödeme yöntemi) | O | Nakit misafire oda hesabı kapanır; Simphony reddi etkilenir |
| Allow check-in without room for next day | O | Dolu günde yalnız ilk gece odasıyla giriş, sonrası planlı oda değişimi |
| Scheduled room move (planlı oda değişimi) | O | Yukarıdakinin ön koşulu |
| Offers | O | Teklif durumu; bugün opsiyonla yürür |
| Use multi res edit | B | Çoklu düzenleme; bugün blok ekranındaki toplu işlemler |
| Special attributes | B | Otelin tanımladığı ek alanlar; kart, rapor, aktarım |
| Automatic cancel by guarantee code | O | Garantisiz rezervasyon belli saatte iptal olur; doluluk değişir |
| Booking position | O | Opsiyonlu blokta müsaitlik gösterimi |
| Desired rooms, Quick profile link, Link booker | K–O | Kolaylık |
| Reservation colour defaults | K | Navigatör ve oda planında renk |
| Weekly / monthly rate rhythm | B | Uzun konaklama fiyatı, para |

## 5. Otelden görülmesi gereken ekranlar

Setup → Configuration → Miscellaneous → Global Settings:

1. **Reservation → Reservation 1:** en üstten Default Folio Style'a kadar (varsayılan fiyat kodu, oda tipi, saatler) ve Show Advanced Billing
   Authorization'dan alta kadar (Edit price without packages, Set nopost, Ask for Credit Card, Always calculate full length of stay, Assign room).
2. **Reservation → Reservation 3:** tamamı (Number Cycle for Registration Cards, Offers, Post daily charges, Show billing after check-in,
   Post master / sub packages, Mandatory room move reason).
3. **Reservation → Reservation 4** ve **Rates:** Automatic Cancel by Guarantee Code, Suppress Rates, Apply rate linkage, Favourite rates.
4. **Reservation → Reservation 2:** Multi guest link altı ve Confirmation Letter Control. **Luggage** sekmesi.
5. **Billing 1, 2, 3 (varsa 4):** tamamı. Özellikle Enhanced pre-arrival posting, House bank, City Ledger Authorisation, Rounding value,
   Balance Transfer Department, Payment Receipts, Billing Instruction Limits, Separate Folio Numbers, Post all days' charges on early checkout.
