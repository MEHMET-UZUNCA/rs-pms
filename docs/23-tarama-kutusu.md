# 23. Kimlik / pasaport tarama kutusu

Otelin belge tarayıcısı (tam sayfa tarayıcı) kimlik ve pasaportları ağ klasörüne PDF ya da görüntü olarak bırakır. Tarayıcı MRZ verisi
vermez. RS PMS klasörü her dakika okur, MRZ'yi sunucuda okur (OCR), misafiri önerir ve taramayı kimlik eki olarak bağlar.

## 23.1 Kurulum (sunucu, bir kez — IT)

1. OCR araçları:

```bash
sudo apt install tesseract-ocr poppler-utils imagemagick
```

2. **MRZ eğitim verisi — gerekli** (HATA-98; OCR-B yazı tipi). Yalnız `eng` ile ad satırı ve `<` dolgusu güvenilir okunmaz, tarama
   çoğunlukla "MRZ bulunamadı" kalır. Biri kurulur (öncelik sırası `mrz` → `ocrb` → `eng`):
   - `mrz.traineddata`: https://raw.githubusercontent.com/DoubangoTelecom/tesseractMRZ/master/tessdata_best/mrz.traineddata
   - `ocrb.traineddata`: https://raw.githubusercontent.com/Shreeshrii/tessdata_ocrb/master/ocrb.traineddata

   Hedef klasör `tesseract --list-langs` çıktısının ilk satırında yazar (Ubuntu'da genelde `/usr/share/tesseract-ocr/5/tessdata/`).
   Sunucuda internet yoksa dosyayı başka bir bilgisayarda indirip aynı klasöre kopyalayın.

```bash
cd /tmp && wget https://raw.githubusercontent.com/DoubangoTelecom/tesseractMRZ/master/tessdata_best/mrz.traineddata
```
```bash
sudo cp /tmp/mrz.traineddata /usr/share/tesseract-ocr/5/tessdata/ && sudo chmod 644 /usr/share/tesseract-ocr/5/tessdata/mrz.traineddata
```
```bash
tesseract --list-langs
```

   Ayarlar → Tarama klasörü sayfası kurulu olanı gösterir; yalnız `eng` varsa kırmızı uyarı verir.

   Hız (HATA-97): tesseract ve ImageMagick `OMP_THREAD_LIMIT=1` (ve `MAGICK_THREAD_LIMIT=1`) ile tek iş parçacığında çalıştırılır.
   OpenMP ile yük altında bir sayfa 18–60+ sn sürüp 60 sn zaman aşımına düşüyordu; tek iş parçacığıyla ~0,3 sn.

3. Ağ paylaşımı (SMB / CIFS) sunucuya **fstab ile** bağlanır. Kullanıcı adı / şifre uygulamada tutulmaz; yalnız root'un okuyabildiği bir
   dosyada durur. Örnek (`/etc/fstab`, tek satır):

```
//tarayici-pc/scan  /mnt/scan-inbox  cifs  credentials=/root/.scan-smb,uid=pms,gid=www-data,file_mode=0660,dir_mode=0770,_netdev,nofail  0  0
```

```bash
sudo mkdir -p /mnt/scan-inbox && sudo mount -a && ls /mnt/scan-inbox
```

   `/root/.scan-smb` (izin 600): `username=…`, `password=…`, `domain=…` satırları. PMS kullanıcısı (`pms`) klasörü okuyabilmeli ve
   `_rejected` alt klasörüne yazabilmelidir.

4. `scripts/guncelle.sh` her güncellemede araçları denetler; eksikse uyarır (güncelleme durmaz).

## 23.2 Ayarlar → Tarama klasörü (`setup.options`)

- **Tarama klasörü yolu** (`scan.inbox_path`): sunucuda bağlı klasör, ör. `/mnt/scan-inbox`. `\\sunucu\paylasim` gibi bir UNC yolu ya da
  göreli yol kabul edilmez: "sunucuda bağlı (mount) klasör yolu girin" (UNC'de "ağ yolu kullanılamaz", göreli yolda "/ ile başlamalı";
  kayıtta ve test düğmesinde aynı ileti).
- **Bağlantıyı test et**: klasör var mı, okunuyor mu, `_rejected` klasörüne yazılabiliyor mu. Kaydedilmemiş yol da denenebilir.
- **Tarama klasörünü her dakika al**: `pms:scan-inbox` bu tesisi tarar.
- **Otomatik eşleştir**: Varsayılan KAPALI (otel kararı). Açıkken yalnız MRZ kontrol haneleri tutan, skoru ≥ 95 ve tek adaylı tarama
  bağlanır.
- Sayfa sunucudaki araçları (tesseract, pdftoppm, convert), kullanılan MRZ eğitim verisini (yalnız `eng` ise uyarı) ve son denetim
  zamanını gösterir.

## 23.3 Akış (`pms:scan-inbox`, dakikada bir)

1. Klasör denetlenir. Erişilemezse komut başarısız döner; durum **değişince** log (`storage/logs`) ve denetim kaydı yazılır
   (`scan_inbox_down` / `scan_inbox_up`, her dakika değil).
   Yol hiç tanımlanmamışsa (boş) özellik yapılandırılmamış sayılır: test düğmesi "yol girilmemiş" der, sağlık durumu ve
   `scan_inbox_down` yazılmaz.
2. Son 30 saniyede değişmemiş dosyalar alınır (tarayıcı yazmayı bitirmiş). Gizli dosyalar ve `_rejected` atlanır.
3. Tür içerikten belirlenir (PDF, JPG, PNG), en çok 10 MB. sha256 aynı olan dosya ikinci kez alınmaz.
4. Uygun dosya `storage/app/private/scans/<tesis>/<yıl>/<ay>/<uuid>` altına kopyalanır ve özeti doğrulanır. Kayıt yazıldıktan **sonra** klasörden
   kalkar (denetim 18). Kayıt yazılamazsa kopya silinir, dosya klasörde kalır ve sonraki turda yeniden alınır.
   Uygun olmayan dosya `_rejected` klasörüne taşınır; yanında aynı adla `.txt` neden dosyası durur (size / type / duplicate / copy).
5. MRZ okunur: PDF'nin ilk iki sayfası `pdftoppm` ile 300 dpi görüntüye, `convert` ile gri ton + kontrast, `tesseract` yalnız MRZ
   karakterleriyle. TD3 (pasaport), TD2 ve TD1 (kimlik kartı) çözülür; sayısal alanlardaki O/I gibi karışmalar düzeltilir, bütün kontrol
   haneleri denetlenir. Ad satırı (TD3 / TD2 1. satır, TD1 3. satır) kontrol hanesine girmez ve OCR'da `<` dolgusu kısa çıkabilir: bu
   satıra yalnız üst sınır uygulanır, kısa satır `<` ile tamamlanır; satır sırasını diğer satırların uzunluğu (±2) ve kontrol haneleri
   belirler. Dolgu içindeki OCR çöpü atılır (ör. `ANNA<<KK` → ad "ANNA"; soyaddan sonra 3+ `<` varsa ardından gelen harfler) (HATA-98).
   - Okuma durumları: MRZ okundu, kontrol hanesi tutmuyor, MRZ bulunamadı, okunamadı (OCR hatası), okunamadı (OCR kurulu değil).
   - OCR yoksa ya da hata verirse sistem çökmez; tarama "okunamadı" olarak elle eşleştirme kuyruğuna düşer.
   - "MRZ bulunamadı" / "kontrol hanesi tutmuyor" taramada ham OCR metninden 3 satır saklanır: `<` içeren satırlar (MRZ adayları)
     öncelikli, yoksa ilk 3 satır (`ocr_excerpt`, en az 4 rakamlı her
     dizinin yalnız son 3 karakteri görünür); okuma hatasında hata metni (`ocr_error`). Yalnız tarama ekranında (hassas yetki) görünür.
6. Öneri (HATA-99): belge numarası profildeki kimlik belgesiyle aynı (özet) **ve** soyad ya da doğum tarihi tutuyor → 100; belge no tutup
   ad ve doğum tutmuyorsa en çok 70, yalnız öneri ve ekranda "Belge no tuttu, ad / doğum tutmadı" uyarısı; soyad + ad + doğum tarihi →
   80; soyad + doğum tarihi → 60.
   Her adaya o tesisteki rezervasyonu: içeride, yoksa bugün / yarın gelecek, yoksa ilk gelecek.
7. Otomatik eşleştirme yalnız ayar açıkken, MRZ geçerliyken, en yüksek skor ≥ 95 ve tek adayda yapılır.

## 23.4 Ön büro → Eşleşmeyen taramalar

- Yetki: `attachments.manage` + `attachments.sensitive` (kimlik belgesi). Önizleme denetime yazılır (`scan_viewed`).
- Sekmeler: Bekleyen / Eşleşen / Yoksayılan. Satırda dosya, okuma durumu, MRZ verisi, öneriler.
- **Bağla**: öneri ya da elle onay no / profil no. Tarama kimlik kategorisinde ek olur (rezervasyona, rezervasyon yoksa profile; dosya
  kopyalanmaz). İsteğe bağlı "Belgeyi profilin kimlik bilgilerine ekle" (yalnız MRZ geçerliyse görünür; kontrol hanesi tutmuyorsa kutu
  yerine "Kontrol hanesi tutmadı; belge kimlik bilgilerine eklenmez" yazar; profilde aynı belge yoksa şifreli eklenir). Denetim: `attachment_added` (`via: scan_inbox`), `scan_linked`, `identity_from_scan`.
- **Yeniden oku**: OCR yeniden çalışır (araçlar sonradan kurulduysa).
- **Yoksay**: tarama silinmez, Yoksayılan sekmesinde kalır. Otel kararı: ekler ve taramalar hiçbir zaman otomatik silinmez.

## 23.5 Uyarılar

- Klasör erişilemezse: tarama ekranında ve Ayarlar sayfasında kırmızı "Ağ yolu hatalı / erişilemiyor", ana sayfada uyarı.
- Profil kartı → Belgeler altında **Kimlik taraması**:
  - eşleşmiş tarama varsa belge türü, numara, son geçerlilik ve tarih (numara yalnız hassas yetkiyle);
  - yoksa ya da dosyaya ulaşılamıyorsa "Veri yok";
  - veri yoksa ve ağ yolu hatalıysa onun yerine kırmızı "Ağ yolu hatalı / erişilemiyor" (iki durum ayrı: `data-scan-identity`).

## 23.6 Veri

`pms_scan_inbox` (docs/03): özgün ad, dosya yolu, sha256 (tesis başına tekil), MIME, boyut, alınma zamanı, okuma durumu ve hatası, MRZ
(JSON, APP_KEY ile şifreli — Güvenlik G-3; KVKK anonimleştirmesinde silinir), öneriler (JSON), skor, durum, bağlanan profil / rezervasyon / ek, otomatik mi, bağlayan ve zaman. Ayarlar `pms_settings`
`scan.inbox`, klasörün son durumu `scan.inbox_health`.
