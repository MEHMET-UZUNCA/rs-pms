# 23. Kimlik / pasaport tarama kutusu

Otelin belge tarayıcısı (tam sayfa tarayıcı) kimlik ve pasaportları ağ klasörüne PDF ya da görüntü olarak bırakır. Tarayıcı MRZ verisi
vermez. RS PMS klasörü her dakika okur, MRZ'yi sunucuda okur (OCR), misafiri önerir ve taramayı kimlik eki olarak bağlar.

## 23.1 Kurulum (sunucu, bir kez — IT)

1. OCR araçları:

```bash
sudo apt install tesseract-ocr poppler-utils imagemagick
```

2. MRZ eğitim verisi (OCR-B yazı tipi). Tesseract dil klasörüne `mrz.traineddata` kopyalanır. Klasör `tesseract --list-langs` çıktısının
   ilk satırında yazar (Ubuntu 24.04: `/usr/share/tesseract-ocr/5/tessdata`). Dosya yoksa sırasıyla `ocrb`, sonra `eng` kullanılır; `eng`
   ile okuma daha az güvenilirdir, kontrol haneleri tutmayan tarama otomatik eşleşmez.

```bash
tesseract --list-langs
```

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
- Sayfa sunucudaki araçları (tesseract, pdftoppm, convert) ve son denetim zamanını gösterir.

## 23.3 Akış (`pms:scan-inbox`, dakikada bir)

1. Klasör denetlenir. Erişilemezse komut başarısız döner; durum **değişince** log (`storage/logs`) ve denetim kaydı yazılır
   (`scan_inbox_down` / `scan_inbox_up`, her dakika değil).
   Yol hiç tanımlanmamışsa (boş) özellik yapılandırılmamış sayılır: test düğmesi "yol girilmemiş" der, sağlık durumu ve
   `scan_inbox_down` yazılmaz.
2. Son 30 saniyede değişmemiş dosyalar alınır (tarayıcı yazmayı bitirmiş). Gizli dosyalar ve `_rejected` atlanır.
3. Tür içerikten belirlenir (PDF, JPG, PNG), en çok 10 MB. sha256 aynı olan dosya ikinci kez alınmaz.
4. Uygun dosya `storage/app/private/scans/<tesis>/<yıl>/<ay>/<uuid>` altına kopyalanır, özet doğrulanır, klasörden kalkar.
   Uygun olmayan dosya `_rejected` klasörüne taşınır; yanında aynı adla `.txt` neden dosyası durur (size / type / duplicate / copy).
5. MRZ okunur: PDF'nin ilk iki sayfası `pdftoppm` ile 300 dpi görüntüye, `convert` ile gri ton + kontrast, `tesseract` yalnız MRZ
   karakterleriyle. TD3 (pasaport), TD2 ve TD1 (kimlik kartı) çözülür; sayısal alanlardaki O/I gibi karışmalar düzeltilir, bütün kontrol
   haneleri denetlenir.
   - Okuma durumları: MRZ okundu, kontrol hanesi tutmuyor, MRZ bulunamadı, okunamadı (OCR hatası), okunamadı (OCR kurulu değil).
   - OCR yoksa ya da hata verirse sistem çökmez; tarama "okunamadı" olarak elle eşleştirme kuyruğuna düşer.
6. Öneri: belge numarası profildeki kimlik belgesiyle aynı (özet) → 100; soyad + ad + doğum tarihi → 80; soyad + doğum tarihi → 60.
   Her adaya o tesisteki rezervasyonu: içeride, yoksa bugün / yarın gelecek, yoksa ilk gelecek.
7. Otomatik eşleştirme yalnız ayar açıkken, MRZ geçerliyken, en yüksek skor ≥ 95 ve tek adayda yapılır.

## 23.4 Ön büro → Eşleşmeyen taramalar

- Yetki: `attachments.manage` + `attachments.sensitive` (kimlik belgesi). Önizleme denetime yazılır (`scan_viewed`).
- Sekmeler: Bekleyen / Eşleşen / Yoksayılan. Satırda dosya, okuma durumu, MRZ verisi, öneriler.
- **Bağla**: öneri ya da elle onay no / profil no. Tarama kimlik kategorisinde ek olur (rezervasyona, rezervasyon yoksa profile; dosya
  kopyalanmaz). İsteğe bağlı "Belgeyi profilin kimlik bilgilerine ekle" (yalnız MRZ geçerliyse; profilde aynı belge yoksa şifreli
  eklenir). Denetim: `attachment_added` (`via: scan_inbox`), `scan_linked`, `identity_from_scan`.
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
(JSON), öneriler (JSON), skor, durum, bağlanan profil / rezervasyon / ek, otomatik mi, bağlayan ve zaman. Ayarlar `pms_settings`
`scan.inbox`, klasörün son durumu `scan.inbox_health`.
