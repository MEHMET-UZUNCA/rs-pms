# 19 — Kasa hareketleri: döviz bozdurma ve kasa devri

Ekran: **Cashiering → Kasa** (`/kasa`), kasa kapanışının altında. Kayıt kullanıcının açık vardiyasına gider; açık vardiya yoksa açılır.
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
- Misafire döviz satışı yapılmaz (Suite8 davranışı soruldu).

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
