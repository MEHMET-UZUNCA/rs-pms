# 19 — Kasa hareketleri: döviz bozdurma ve kasa devri

Ekran: **Cashiering → Kasa** (`/cashier`), kasa kapanışının altında. Kayıt kullanıcının açık vardiyasına gider; açık vardiya yoksa açılır.
Bu işlemler folyoya yazılmaz, yalnız kasiyerin kasasını (kapanıştaki sistem tutarını) değiştirir.

## 1. Döviz bozdurma (Fidelio Currency Exchange)

Yetki `cashiering.exchange`.

- Misafirden döviz alınır, karşılığı TL ödenir.
- Kur: günün otel **Cash Rate** kuru (Ayarlar → Döviz kurları). Cash Rate yoksa posting kuru. Kur yoksa işlem yapılmaz.
- Komisyon: kurdaki **Exchange Rate Fee** (`exchange_fee_pct`). Misafire ödenen TL'den düşer.
  Örnek: 100 EUR × 39 = 3.900; %1 komisyon 39 → misafire 3.861 TL.
- Belge numarası `EX000001` biçimindedir. Makbuz (Alt+P) misafire imzalatılır.
- Kasa kapanışında nakit kodunun (900) döviz satırı artar (900 | EUR +100), TL satırı azalır (900 | TRY −3.861).
  Dövizli nakit ödemelerle aynı satırdır; kasiyer her dövizi tek satırda sayar.
- **Otel döviz satmaz, yalnız alır** (SORU-3, otel kararı): ekranda ve serviste yalnız alış yönü vardır; istekte `direction=sell` gönderilse de kayıt alıştır.

## 2. Kasa devri ve para çekme

Yetki `cashiering.cash_transfer`.

| İşlem | Kasaya etkisi |
|---|---|
| Açılış avansı (float) | Vardiyaya hemen girer |
| Kasaya bırakma (drop) — merkez kasaya / kasaya | Vardiyadan hemen düşer |
| Bankaya yatırma | Vardiyadan hemen düşer |
| Başka kasiyere devir | Gönderenin vardiyasından hemen düşer. Alan kasiyer **Teslim al** deyince onun vardiyasına girer |

- Devir yalnız açık vardiyası olan kasiyere yapılabilir.
- Devir alıcının **o an açık vardiyasına** girer (hangi vardiyasına gönderilmiş olursa olsun).
- Teslim alınmamış devir varken alıcı vardiyasını **kapatamaz**: "Teslim alınmamış N kasa devri var".
- Teslim alınmamış devri gönderen (ya da bütün vardiyaları gören amir, yetki `cashiering.shifts`) **geri alır**. Gönderenin vardiyası açıksa
  devir iptal olur; kapanmışsa "gönderene iade" olur ve tutar gönderenin şu an açık vardiyasına girer — açık vardiyası yoksa yeni vardiyasında
  **Teslim al** ile alır (o zamana kadar vardiyasını kapatamaz). Kapanmış vardiyanın raporu değişmez. Teslim alınmış devir geri alınmaz.
- Kasa kapanış raporunda vardiyanın bozdurmaları ve devirleri ayrıca listelenir.

## 3. Güvence (hasar) depozitosu kasada (SORU-11b)

Suite8'deki gibi depozito **yükümlülüktür, gelir değildir**: alım / iade folyoya gelir olarak yazılmaz, kasadan geçer.

- Nakit / kart / havale ile **al** ve **iade et** açık kasa vardiyası ister; yoksa "Önce kasa vardiyası açın". Hareket
  `pms_security_deposit_movements` tablosuna `security_deposit_in` / `security_deposit_out` olarak, vardiya ve para birimiyle yazılır.
- Tutar yöntemin ödeme koduna (nakit 900; kart ve havale için para birimine uyan ilk kart / havale kodu) ve para birimine göre kasa kapanış toplamına girer (döviz nakit
  `900|EUR` gibi), böylece sayılan kasa tutar. Kasa ekranında ve vardiya raporunda "Güvence depozitoları" ayrı satırlar + para birimi
  başına giriş / çıkış / net toplamı görünür.
- Her alım / iade için döviz makbuzu tarzında **makbuz** basılır (belge no `SD000123`; Kasa → depozito makbuzu).
- **Kesinti** (hasar vb.) kasaya girmez: seçilen gelir koduyla (ödeme / depozito / paid-out / iç kodlar seçilemez) tutarın TL
  karşılığı folyoya yazılır, depozito aynı tutar azalır. **HATA-55:** aynı tutarda "depozitodan mahsup" alacağı da yazılır (varsayılan
  **905**, ödeme tipi, vardiyasız; Ayarlar → Rezervasyon seçenekleri → Güvence depozitosu): para depozito alınırken kasaya girdiği
  için misafir ikinci kez ödemez, folyo bakiyesi değişmez. Vardiya raporu: alınan 500 / iade 400 / mahsup 100, elde kalan 0; kasada
  100 nakit. Gelir ya da mahsup kaydının ters kaydı ikisini birlikte çevirir, kesinti geri alınır (depozito yeniden elde). Kalan tutar
  iade edilir. Çıkış uyarısı elde kalanı döviz bazında gösterir (HATA-58: "100,00 EUR, 500,00 TRY").
- Kart provizyonu (onay kodu) değişmedi.

### Ücretli ikram ve transfer

Kod tablosunda (İkramlar, Transfer tipleri) isteğe bağlı **işlem kodu + fiyat** girilir (`12,50` yazılabilir). Fiyatlıysa hizmet günü
folyoya (pencere 1) bir kez yazılır: ikram "teslim edildi" ya da gece kapanışında (her gün ikramı o gün için), transfer "yapıldı" ya da
hizmet günü gece kapanışında. Tekrar teslim / gece kapanışı ikinci kayıt yapmaz. Fiyat yoksa ikramdır, kayıt yapılmaz.

İşlem kodu yalnız **etkin, silinmemiş gelir kodu** olabilir (HATA-56; seçim listesi de buna göre süzülür). Eski tanımda ödeme /
depozito / pasif kod kalmışsa teslim "kod geçersiz" iletisiyle reddedilir; gece kapanışında o satır atlanır, kapanış sürer ve oda
gece kapanışı ekranındaki "Oda ücretleri" adımının altında atlanan satırlar (oda · hizmet: neden) listelenir. Kod düzeltilince sonraki kapanış yazar.

## Paid-out (Suite8 Paid Outs)

Misafir adına kasadan verilen nakit (ör. taksi, kargo) paid-out tipindeki departman koduyla (Fidelio 800) folyoya borç yazılır
(Kasa → Harcama; vergisiz). Kasa kapanışında ayrı sayılacak satır açılmaz: tutar nakit ödeme kodunun (900) TL satırından düşer
ve vardiyanın harcama listesinde görünür. Kasiyer raporu (Raporlar → Kasa) paid-out kodunu ayrı satırda gösterir.

## Kasaya girmiş kaydın iptali ve düzeltmesi (FD-1)

- Vardiyalı bir ödeme, depozito ya da paid-out ters kayıtla çevrilince ters kayıt **işlemi yapan kullanıcının açık vardiyasına** yazılır
  (yoksa açılır) ve beklenen kasadan döviziyle düşer. Aslının vardiyası kapanmışsa da böyledir: kapanış raporu değişmez, para bugün çıkar.
- Başka pencereye aktarılmış ödemenin kopyası çevrilince de kasadan düşer (aktarım zincirindeki asla bakılır). Aktarımın kendisi kasayı değiştirmez.
- Paid-out bölme ve kısmi düzeltme (Adjust) aynı kurala uyar. Vardiyasız kayıtlar (gece kapanışı, Simphony, eski sistem) vardiyasız çevrilir.
