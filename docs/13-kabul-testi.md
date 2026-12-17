# 13. Ekran ve klavye kabul testi

PHPUnit testleri iş kurallarını denetler; bu bölüm ekranların **farklı genişliklerde** ve **yalnız klavyeyle** kullanılabildiğini denetler.
Betikler `tests/browser/` altında; gerçek tarayıcıda (Playwright / Chromium) çalışır, PMS'in çalışan bir kopyasına bağlanır.

```bash
PMS_URL=http://127.0.0.1:8000 PMS_USER=KULLANICI PMS_PASS=SIFRE node tests/browser/sweep.cjs
```
```bash
PMS_URL=http://127.0.0.1:8000 PMS_USER=KULLANICI PMS_PASS=SIFRE node tests/browser/keys.cjs
```

Kullanıcı yönetici rolünde olmalı (bütün ekranlar). Giriş sınırı dakikada 20 olduğundan iki betik arasında bir dakika beklenir.

## Genişlik taraması (`sweep.cjs`)

30 ekran × 3 genişlik (1280×720, 1366×768, 1920×1080): sayfa yatay taşması, kendi kutusuna sığmayan düğme, JavaScript hatası,
200 dışı cevap. Sorun yoksa yalnız `sweep done` yazar.

| Tarih | Sonuç |
|---|---|
| 27.11.2026 | İlk çalıştırmada 5 ekranda yan düğme etiketi sığmıyordu (Conf. Letter, New allotment, Room History, Assign room); yan düğmeler sıkılaştırıldı, ikinci çalıştırmada sorun yok. Sayfa taşması ve JS hatası yok. |

1093×614 (1366 px dizüstü, Windows ekran ölçeği %125) ayrıca tarandı: sorun yok. Telefon genişliği (390 px) ana sayfa için denendi; tek sütun, yatay taşma yok. Diğer ekranlar masaüstü / dizüstü içindir.

## Klavye akışı (`keys.cjs`)

Fareye dokunmadan: giriş (Tab, Enter) → Ctrl+U navigatör → Alt+2 gelecekler → ↓ Enter rezervasyon kartı → Ctrl+5 fiyat sekmesi →
Esc → Ctrl+L oda planı → Alt+T tipe göre grupla → Ctrl+P profiller → Alt+N tip penceresi, Enter → Esc → Ctrl+H House Status →
F1 kısayollar → Ctrl+B içeridekiler → ↓ Alt+B folyo → Alt+I fatura penceresi → Esc yalnız pencereyi kapatır.
Bugün gelen rezervasyon yoksa test girişten sonra kendisi açar ("KLAVYE TEST", bugün → yarın, elle fiyat 1.000 ve ilk neden kodu;
kullanıcının rezervasyon açma ve elle fiyat yetkisi olmalı). Bu yüzden canlı veride değil, deneme veritabanında çalıştırılır.

| Tarih | Sonuç |
|---|---|
| 27.11.2026 | 17 adımın 17'si geçti, sayfa hatası yok. |

## Bütün ekranlar (`allpages.cjs`)

```bash
PMS_URL=http://127.0.0.1:8000 PMS_USER=KULLANICI PMS_PASS=SIFRE PMS_LOCALE=tr node tests/browser/allpages.cjs
```

Ana sayfadan başlayıp sayfalardaki bütün bağlantıları izler ve her ekranı Chromium'da (1366×768) açar.
Her ekranda şunlar denetlenir:

- 200 dışı cevap
- JavaScript ya da konsol hatası, başarısız istek
- sayfanın yatay taşması, sığmayan düğme
- ekranda kalmış çeviri anahtarı (`pms.…`)

Aynı ekranın tarih ve süzgeç çeşitlerinden en çok 3'ü açılır. Yazdırma sayfaları ve indirmeler atlanır.
Sorun yoksa çıkış kodu 0'dır. Türkçe ve İngilizce için ayrı ayrı çalıştırılır (`PMS_LOCALE=en`).

### Baştan sona tarama — 10.12.2026

Temiz kurulumda yapıldı: MariaDB, bütün migration'lar, otel başlangıç verisi ve örnek veri (17 rezervasyon, 20 profil).

| Ne | Sonuç |
|---|---|
| Otomatik testler (SQLite ve MariaDB) | 336 test geçti |
| Temiz kurulum (`migrate:fresh --seed`) | Hatasız |
| Bütün GET adresleri (rotalardaki her parametre veritabanındaki kayıtlarla doldurularak) + sayfalardaki bağlantılar, TR ve EN | 528 sayfa açıldı. 500 hatası yok, sunucu logunda uyarı yok. 404 veren tek adres giriş ekranı görseli (görsel yüklenmemiş, beklenen) |
| Aynı sayfalar gerçek tarayıcıda (460 ekran), TR ve EN | JavaScript hatası, başarısız istek ve taşma yok. Navigatörde 3 yan düğme sığmıyordu: Yeni hesap (EN), Onay Mektubu ve Geri al (TR). Kısaltıldı |
| `allpages.cjs`, TR ve EN | 229 ekran, sorun yok |
| `sweep.cjs`, `keys.cjs` | Sorun yok; klavye akışının 17 adımı geçti |
| Çeviri | en / tr dosyaları eşit; koddaki 1.739 anahtarın hepsi iki dilde var. Ekranlarda ve sunucu mesajlarında çevrilmemiş sabit Türkçe metin yok. Eksik bir çeviri bulundu (trace bölümü "housekeeping"), eklendi |
| Komutlar ve zamanlayıcı | `schedule:list` ve `pms:*` komutları çalışıyor. `pms:fetch-exchange-rates --file=` olmayan dosyada yığın dökümü veriyordu; artık anlaşılır hata veriyor ve bankaya gitmiyor |
| Kayıt yapan adresler (150 POST / PUT / DELETE) | 147'sine en az bir test dokunuyor. Kalan 3 adres servis düzeyinde test ediliyor (Fidelio bakiyeleri ve yeniden aktarım; cari elle borç) |

Bulunan ve düzeltilen hatalar (tutar girişi):

- Folyoya kayıt ve ödemede tutar hiç dönüştürülmüyordu:
  - "1.250,50" ve "1250,50" yazılınca "sayı değil" hatası veriliyordu.
  - "1.000" yazılınca sessizce **1 TL** olarak kaydediliyordu.
- Cari hesap ve FA kredi limitinde noktalar koşulsuz siliniyordu: "1500.50" → 150.050.
- Fiyat kodu fiyatlarında da noktalar koşulsuz siliniyordu: "620.50" → 62.050.

Artık bütün ekran formlarında tek kural geçerli (`App\Support\AmountInput`, `NormalizeAmountInput` ara katmanı):

- Virgül ondalık ayırıcıdır.
- Noktadan sonra tam 3 rakam geliyorsa nokta binlik ayırıcıdır ("1.000" = bin; "0.125" ondalık kalır).
- İkisi birlikteyse sondaki ondalıktır ("1.250,50" ve "1,250.50").
- Diğer durumlarda nokta ondalıktır ("12.50").

## Elle bakılacaklar

- Windows'ta Alt+Shift dil değiştirir; navigatörün yeni görünümlerine (Opsiyon, İptal, No-show, Web) bu yüzden kısayol verilmedi.
- Otel bilgisayarlarında ekran ölçeği %125 ise 1366 px dizüstü fiilen ~1093 px'tir; tarandı, taşma yok. Navigatörde gerekirse Kolonlar (Alt+K) ile az kullanılan kolonlar kapatılır.
