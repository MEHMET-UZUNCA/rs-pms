# 24. Suite8 uyum kontrolü (finans/rezervasyon)

Rezervasyon, kasa / billing, cari hesaplar (A/R), fiyat ve rapor modülleri Suite8 V8.9 davranışıyla karşılaştırıldı (Geliştirici 1, 17.12.2026).
Oda / kat hizmetleri tarafını Geliştirici 2 ayrıca kontrol ediyor. Kaynak: Suite8 kılavuzları (Cashiering, A/R, Rates, Reports), otelin
Fidelio ekranları ve docs/08 kapsam tablosu. docs/08'deki bazı ✅ işaretleri yalnız veritabanı alanına dayanıyordu; aşağıda kodda gerçekten
çalışan davranışa bakıldı.

İşaretler: ✅ Suite8 ile uyumlu · 🔧 bu kontrolde düzeltildi · ⚠️ eksik / farklı, küçük değil (müdüre listelendi) · ℹ️ bilinçli fark.

## 1. Folyo / fatura iş akışı

| Konu | Durum | Not |
|---|---|---|
| Pencereler (1–8), pencere tipi ve ödeyen | ✅ | docs/20 §8 |
| Yönlendirme (routing), fatura talimatları | ✅ | Reddedilen kayıt artık boş pencere açmaz (ac33277, 8017b2d) |
| Gelen yönlendirmede çıkış uyarısı | ✅ | HATA-113: başka misafirin harcamaları bu misafire yönlendiriliyorsa çıkışta uyarı (oda, ad, onay no) ve "Yine de çıkış"; çıkıştan sonra harcamalar kaynağın kendi folyosunda kalır. Toplu çıkışta da (blok) aynı uyarı |
| Fatura kesme, kredi fatura (credit bill), yeniden basım | ✅ | `InvoiceService::issue / credit`, `print_count` |
| Bilgi folyosu / proforma, ön fatura (advance bill) | ✅ | docs/22, docs/20 §9 |
| Çıkışta bakiye: ödeme, cari hesaba aktarım (city ledger) | ✅ | Ödeme kodu `payment_kind = city_ledger` cari fatura açar |
| Kredi limiti (rezervasyon / folyo / varsayılan, "limit yok" işareti) | ✅ | SORU-21 |
| Eksi tutarlı harcama kaydı | ✅ | SORU-33, Varsayılan (Suite8): folyoda elle kayıt ve hızlı kayıtta eksi tutar ayrı hak ister (`cashiering.post_negative`: SUP, ACC, admin; ön büro FOA'da yok). Haksız kullanıcıya "Eksi tutarlı harcama kaydı hakkı gerekir" iletisi. Ayar Genel ayarlar → Billing "Eksi tutarlı harcama kaydı ayrı hak ister" (varsayılan açık; kapatılırsa elle kayıt hakkı yeter). Düzeltme (adjust), ters kayıt, transfer ve cari hesap (A/R) kayıtları kendi haklarıyla yürür |
| İade alacak bakiyesiyle sınırlı | ✅ | SORU-35, Varsayılan (Suite8): misafir defterine eksi ödeme (iade; depozito 992 değil, onun sınırı HATA-120) iade edilebilecek tutarı aşamaz (`RefundCapService`). HATA-137: iade pencereyi hiçbir zaman sıfırın altına götürmez; sınır = en küçüğü (pencerenin bütün dövizlerdeki toplam alacağı, iadenin kuruyla iade dövizine çevrilip aşağı yuvarlanmış; alınan tutar — ödeme + misafir defterine aktarılan depozito, önceki iadeler düşülmüş: döviz iadesinde yalnız o dövizde alınan, otel para biriminde iadede bütün ödemelerin karşılığı). Ör. 2.000 TRY harcama + 100 EUR ödeme (kur 47): 100 TRY iade olur, 100 EUR iade olmaz (sınır 57,44 EUR). Aşan iade `cashiering.refund_override` hakkı (SUP, admin) ve nedenle yazılır; ödeme formunda "Amir onayı" kutusu ve neden alanı açılır, denetim kaydı `refund_cap_override`. Ayar Genel ayarlar → Billing "İade alacak bakiyesini aşamaz" (`refund_cap_credit_balance`, varsayılan açık) |
| Folyo / fatura dövizde basma (Suite8 "folio currency") | ✅ | Tutarlar otel para biriminde; fatura basım dövizini ve kesildiği günün kurunu saklar, kur faturada yazılı (docs/20 §13) |

## 2. Split ve transfer

| Konu | Durum | Not |
|---|---|---|
| Kaydı başka pencereye aktarma, bağlı indirimle birlikte | ✅🔧 | İndirim kopyası yeni harcama kopyasına bağlanır (315f750) |
| Bakiyeli çıkışta bütün kayıtları hesaba aktarma | ✅ | |
| **Split posting** (bir kaydı tutar / yüzde / adetle bölme) | 🔧 | Kasa → Böl: tutar / yüzde / adet; aynı kod ve vergi oranı, toplam aslına eşit, bağlı indirim de bölünür (docs/20 §11) |
| Başka odaya / rezervasyona / finansal hesaba (FA, PM) aktarma | 🔧 | Kasa → Transfer: hedef pencere ya da oda no / onay no / FA no; FA'dan da aktarılır, denetim kaydı `postings_transferred` |
| Çoklu seçimle aktarma | 🔧 | Satırlardaki işaret kutuları + seçili satır |
| Düzeltme (Adjust): kısmi tutar + zorunlu düzeltme nedeni | 🔧 | Kasa → Kısmi düzelt: tutar + neden kodu (Düzeltme kategorisi) zorunlu, yetki `cashiering.adjust`; ters kayda da neden seçilebilir (docs/20 §12) |

## 3. Paid-out ve iade

| Konu | Durum | Not |
|---|---|---|
| Paid-out kodu (800) ile folyoya borç, vergisiz | ✅ | Kayıt `kind = charge` (docs/08'deki `kind = paid_out` alanı kullanılmıyor) |
| Paid-out kasa kapanışında | 🔧 | Nakit satırından düşer, harcama listesinde görünür (f1a1561, docs/19) |
| İade (eksi ödeme) | ✅ | Ödeme tutarı eksi girilebilir; kasa kapanışında eksi |
| Güvence depozitosu iadesi | ✅ | docs/19 |
| Paid-out dövizde / paid-out makbuzu | ✅ | Paid-out kodunda döviz seçilir (günün Cash Rate'i, yoksa Posting Rate; kasada o dövizin nakit satırından düşer). Makbuz: satırdaki "Paid-out makbuzu", kayıttan sonra bağlantı (Global ayarlar → Billing "Print petty cash receipt", varsayılan açık) |

## 4. Döviz

| Konu | Durum | Not |
|---|---|---|
| Kurlar (cash / posting), kur ücreti, kur kaynağı | ✅ | Ayarlar → Döviz kurları. Varsayılan (Suite8): günün elle girilen kuru korunur. Otomatik çekim açık olsa da 09:05 / 15:40 çekimi o dövizi atlar; ertesi gün yine bankadan alınır (denetim 20) |
| Dövizle ödeme (folyoda döviz tutarı ve kur saklanır) | ✅ | |
| Döviz bozdurma, makbuz | ✅ | docs/19 |
| Fiyat kodu dövizi, girişte kur yenileme, yenileme yöntemi | ✅ | Sözleşme kuru (docs/20 §14): rezervasyon > fiyat kodu > genel ayar; döviz fiyatlı gece gece kapanışında sözleşme gününün fiyat kodu kuruyla (Ratecode Rate) çevrilir, döviz tutarı ve kur kayda yazılır; kur yoksa kapanış oda ücretinden önce durur |
| Kur farkı (kod 550, `kind = exchange_difference`) | ✅ | Dövizle ödeme folyonun döviz bakiyesini kapatıp TL farkı bırakırsa otomatik (docs/20 §13) |

## 5. Kasa kapanışı

| Konu | Durum | Not |
|---|---|---|
| Vardiya, ödeme kodu × döviz bazında sistem / sayılan / fark | ✅ | |
| Cari tahsilat, döviz bozdurma, kasa devri, güvence depozitosu kapanışta | ✅ | |
| Paid-out | 🔧 | Yukarıda |
| Teslim alınmamış devirle kapanmama, kilit (HATA-22, HATA-65) | ✅ | |
| Kör sayım (sistem tutarını göstermeden sayım) | ✅ | Global ayarlar → Billing "Kör kasa kapanışı", Varsayılan (Suite8): kapalı. Açıkken kasiyer (cashiering.shifts yetkisi yoksa) sistem tutarını ve açık vardiya önizlemesini görmez, nakit satırları zorunlu; farklar kapanıştan sonra raporda |
| Kapanış iletisi | ✅ | Kapanıştan sonra açılan kasa raporu sayfasının araç çubuğunda "Vardiya kapandı" görünür; yazdırılan rapora girmez |

## 6. Cari hesaplar (A/R): yaşlandırma ve ekstre

| Konu | Durum | Not |
|---|---|---|
| Hesap, tip, kredi limiti, vade günü | ✅ | docs/17 |
| Tahsilat, dağıtım, iptal, stopaj | ✅ | |
| Ekstre (açılış, yürüyen bakiye), e-posta, hatırlatma mektubu | ✅ | |
| Yaşlandırma (vadeye göre 0 / 30 / 60 / 90 / 90+, dağıtılmamış) | ✅🔧 | Geçmiş tarih seçilince o güne göre hesaplanır (3119c5e) |
| Eksi elle borç (alacak düzeltmesi) | 🔧 | Bakiye ve yaşlandırmaya girmiyordu, ekstreye giriyordu; düzeltildi, eski satırlar göçle (3119c5e) |
| Hesaplar arası aktarım (A/R transfer), silme (write-off) | 🔧 | Aktarım: transfer_out / transfer_in satırları; silme: ayrı yetki + neden kodu (docs/17 §8–9) |
| Dağıtımı geri alıp başka faturaya dağıtma (unallocate) | 🔧 | Dağıtımlar listesinde Geri al, tahsilatta Dağıt (docs/17 §7) |
| Yaşlandırma esası (vade / fatura tarihi) ayarı | ℹ️ | Vade tarihi (Varsayılan (Suite8)) |
| Dağıtım tarihi | 🔧 | `allocated_on` / `reversed_on` (eskiler tahsilat / iptal iş gününden); geçmiş tarihli yaşlandırma tam |

## 7. Fiyat kodu türetme (derived)

| Konu | Durum | Not |
|---|---|---|
| Türetilmiş fiyat hesabı (ana koddan % / tutar, yuvarlama, 5 seviye) | ✅ | `RateCalculator` |
| Ekrandan ana kod / türetme / yuvarlama girme | 🔧 | Önce yoktu; eklendi, döngü ve para birimi denetimi (d205978) |
| Fidelio'dan türetilmiş kodları aktarma | 🔧 | Suite8 fiyat tabloları okunamıyor: ilişki gece fiyatlarından önerilir (`--suggest-derived`) ya da elle verilir (`--derive`); docs/06 §6.5 |
| Farklı dövizli ana koddan türetme | ℹ️ | Reddedilir (çevrilmeden türetilir) |
| Kısıtlamaların / paketin ana koddan alınması | ℹ️ | Türetilmiş kod kendi kısıtlaması ve pansiyonuyla çalışır |

## 8. Grup ana hesabı (master folio)

| Konu | Durum | Not |
|---|---|---|
| Blok ana hesabı, üyelerin oda + pansiyonunu ana hesaba yönlendirme | ✅ | `BlockService::routeToMaster` |
| Üye bazında başka kodları ana hesaba yönlendirme | ✅ | Rezervasyonun yönlendirme kuralları (fatura talimatı) |
| Toplu giriş / çıkış | ✅ | `checkInMany / checkOutMany` |

## 9. City ledger

| Konu | Durum | Not |
|---|---|---|
| Çıkışta cari hesaba aktarım, otomatik hesap açma | ✅ | docs/17 |
| Cari faturanın folyo / fatura bağlantısı, ekstrede gösterimi | ✅ | |
| Cari hesabın kredi limiti denetimi (aktarımda) | ✅ | Genel ayarlar → A/R "check_credit_limit_on_checkout" açıksa aşan aktarım reddedilir |

## 10. Rezervasyon

| Konu | Durum | Not |
|---|---|---|
| Durumlar (opsiyon, kesin, waitlist, inquiry), iptal / reinstate, no-show | ✅ | |
| Depozito, iptal politikası, ceza | ✅ | docs/22 |
| Promosyon, gece fiyatı, fiyat sınırı, paylaşım, sabit ücret, indirim kodu | ✅ | |
| Bloklar (allotment), pickup, bırakma | ✅ | |
| Çok odalı rezervasyonu bölme (reservation split) | ⚠️ küçük | Blok pickup var; tek rezervasyon kaydında oda sayısı yok, böyle bir bölme gerekmez |

## 11. Raporlar: Suite8 standart listesi

| Suite8 raporu | Durum | RS PMS |
|---|---|---|
| Manager Report | ✅ | OC3 |
| Trial Balance | 🔧 | FI9, yeni (7109a0f): misafir / depozito / cari defteri, folyo bakiyeleriyle kontrol, gece kapanışı paketinde; kapanmış günde açılış / kapanış gece kapanışında yazılan `pms_ledger_balances`'ten |
| Journal (Posting Journal) | ✅ | FI4 |
| Revenue by Department (department code totals) | ✅ | FI1 |
| Daily Revenue | ✅ | FI2 |
| Cashier Report, Paid-outs | ✅ | FI5 (paid-out ayrı satırda) |
| Guest Ledger / Open Balances | ✅ | FI6 |
| A/R Aging | ✅🔧 | Geçmiş tarih (yukarıda) |
| Tax Report | ✅ | FI7 |
| Credit Limit Report | ✅ | FI8 |
| Statistics by Market / Source | 🔧 | RT10, yeni (0be5260) |
| Arrivals / Departures / In House / No Show / Cancellations | ✅ | FO1–FO8 |
| Rate code / rate discrepancy / rate changes | ✅ | RT1–RT9 |
| Deposit Ledger (rezervasyon bazında depozito listesi) | 🔧 | Raporlar → Kasa / Finans → Depozito defteri; gece kapanışı paketinde (docs/10 FI11) |
| Invoice Journal (dönemde kesilen faturalar listesi) | 🔧 | Raporlar → Kasa / Finans → Fatura listesi; gece kapanışı paketinde (docs/10 FI12) |
| Adjustment / Allowance Report (düzeltmeler, nedenleriyle) | 🔧 | Raporlar → Kasa / Finans → Düzeltmeler; gece kapanışı paketinde (docs/10 FI10) |
| Currency Exchange Report | ℹ️ | Kasa ekranında vardiya hareketleri; ayrı rapor yok |

## 12. Müdüre listelenen büyük eksikler

1. ~~Split posting: kaydı tutar / yüzde / adetle bölme~~ — yapıldı.
2. ~~Başka odaya / rezervasyona / finansal hesaba aktarma ve çoklu seçimle aktarma~~ — yapıldı.
3. ~~Kısmi düzeltme (Adjust) ve düzeltme neden kodları, Adjustment raporu~~ — yapıldı.
4. ~~Kur farkı: döviz fiyatlı konaklamada / dövizle ödemede kur farkı kaydı (kod 550)~~ — yapıldı.
5. ~~Folyo / fatura dövizde basma~~ — yapıldı.
6. ~~A/R: hesaplar arası aktarım, silme (write-off), dağıtımı geri alma, dağıtım tarihi~~ — yapıldı.
7. ~~Raporlar: Deposit Ledger ve Invoice Journal~~ — yapıldı.
8. ~~Fidelio aktarımı: türetilmiş fiyat kodlarının ana kod ilişkisi~~ — yapıldı.
9. ~~Defter bakiyeleri: gece kapanışı depozito ve cari defterini de yazsın, Trial Balance kullansın, geçmiş günler için backfill~~ — yapıldı (`LedgerBalanceService`, `pms:ledger-backfill`).
