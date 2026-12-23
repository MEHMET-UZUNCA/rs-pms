# Fidelio Suite8 — kaynak view'lar ve eşleme

## Kaynak

| Kaynak | İçerik |
|---|---|
| **PROISV view'ları** (otelden alınan `Help.zip`) | Protel'in Suite8 veritabanı (`V8`) üzerinde `PROISV` şemasında hazırladığı 12 view. Belge tarihi 12.05.2010, Oracle 10.2. |
| Oracle *Suite8 Demand 360 BI Interface* | Suite8'in kendi dışa aktarım view'ları: `V8_EXP_TCDEMAND_PROP_BASE`, `V8_EXP_TCDEMAND_RES_BASE`, `V8_EXP_TCDEMAND_BLOCK_BASE`. Suite8 rezervasyon tablosunun kolon öneki `YRES_`, sistem tarihi fonksiyonu `v8_sys_fideliodate`. |

### Canlı veritabanındaki view'lar (otelden alınan liste)

Suite8'in ana şeması **`V8LIVE`**. `PROISV`'deki view'lar `V8LIVE`'da da var; ek olarak:

| View | Şema | Durum |
|---|---|---|
| PRO_ISV_POSTINGS | PROISV, V8LIVE | **Folyo kayıtları** — eşlendi (bkz. eslesme.md §11) |
| PRO_EXCHANGERATES | V8LIVE | Döviz kurları — eşlendi (§12) |
| PRO_ISV_ZCUR | V8LIVE | Para birimleri (Suite8 `ZCUR`) — eşlendi (§12) |
| PRO_DAILYROOMRATETOTAL | V8LIVE | Günlük oda geliri, pansiyon/paket kırılımı — eşlendi (§13) |
| PRO_DAILY_NOF_ROOM_BED_YCAT | V8LIVE | Oda tipine göre günlük oda/yatak — eşlendi (§13) |
| PRO_OOOROOMBEDS_YCAT | V8LIVE | Oda tipine göre OOO/OOS — eşlendi (§13) |
| PRO_YRMS_BEDS_COUNT_BY_YCAT | V8LIVE | Oda tipine göre doluluk ve blok — eşlendi (§13) |
| PRO_YEARVIEW_NEW | V8LIVE | Günlük ev durumu (house status) — eşlendi (§13) |

Fatura, cari, depozito ve tanımlar (oda, fiyat kodu, işlem kodu) için view yok; bunlar `V8LIVE` tablolarından okunacak.

## Karar: aktarım kaynağı PROISV şeması

Otelin kararıyla profil, rezervasyon ve folyo aktarımının kaynağı `PROISV` şemasındaki 13 view'dır.

**Karar genişletildi (Aralık 2026):** `V8LIVE`'daki ek kaynaklar üç iş için okunur: günlük doluluk karşılaştırması (5 özet view'ı), kurlar
(`PRO_EXCHANGERATES`, `PRO_ISV_ZCUR`) ve oda tipi / sınıfı tanımları (`YCAT`, `YCAD`). Asıl aktarım kaynağı yine `PROISV`'dir; bu okumalarda
şema ayardan bağımsız `V8LIVE`'dır. Özet view'larının sayıları RS PMS istatistiklerine yazılmaz. Ayrıntı: docs/06 §6.9.

| Veri | PROISV kaynağı | Not |
|---|---|---|
| Profiller, ilişkiler, üyelik kartları | PRO_ISV_PROFILEINFO, PRO_ISV_IND_FAM_LINKS, PRO_ISV_MEMBERCARDINFO | |
| Rezervasyonlar ve gecelik satırlar | PRO_ISV_RESERVATIONINFO | |
| Ek misafirler | PRO_ISV_MULTIGUEST_LIST | Ham kayıt rezervasyon başına; `pms:legacy-stays` geçmiş konaklamanın ek misafirini buradan kurar |
| Promosyonlar | PRO_ISV_PROMOTIONS | Tamamlama imleci (docs/06 §6.10): geceye bağlanır, yeni kod pasif |
| Folyo kayıtları | PRO_ISV_POSTINGS | Para birimi ve kur bilgisi kayıtlardan (`POSTING_CURRENCY`, `POSTING_EXCHRATE`); geçmiş hareketlerin hepsi bütün kolonlarıyla salt okunur arşivde (`pms_legacy_postings`, docs/06 §6.11) |
| Kimlik bilgileri | PRO_GIYKIMBIL | |
| Gelir geçmişi | PRO_ISV_RESERVATIONREVENUE | Gece başına bütün satırlar bütün kolonlarıyla salt okunur arşivde (`pms_legacy_revenue`, docs/06 §6.11) |
| Oda/yatak ve OOO/OOS geçmişi | PRO_ISV_DAILY_ROOMBED_RMTYP, PRO_ISV_OOOROOMBEDS_ROOMTYPE | RS PMS'in ilk kendi gününden önceki günlerin envanteri (docs/06 §6.10); istatistik bundan hesaplanır. V8LIVE'daki YEARVIEW yalnız karşılaştırma içindir |
| Sanal dahili numaralar | PRO_ISV_VIRTUALNUMBERS | Tamamlama imleci aktarır (docs/06 §6.10); santral entegrasyonuna kadar kullanılmaz |
| — | PRO_ISV_SAMPLE_INHOUSE | Geçersiz (INVALID), kullanılmaz |

PROISV'de **olmayan** ve geçişte başka yoldan (Suite8 ekranlarından dışa aktarma / geçiş gecesi raporları) alınacak veriler:
oda listesi (para birimi, kur ve oda tipi tanımları V8LIVE'dan, yukarıda), fiyat kodları ve fiyat tablosu, departman kodları (kod listesi postings'ten çıkarıldı, bkz. eslesme.md §15),
faturalar, cari hesap açık kalemleri, depozitolar, misafir tercihleri, bloklar/allotmanlar, izler.

## Suite8 kod değerleri (view açıklamalarından)

| Alan | Değerler |
|---|---|
| Rezervasyon durumu (`RESERVATIONSTATUS`) | 0 Tentative · 1 Definite · 3 İptal / müsaitliği etkilemeyen |
| Hesaplanan durum (`CALCULATEDSTATUS`) | 0 beklenen (ileri) · 1 bugün gelecek · 2 bugün giriş yaptı · 3 içeride · 4 bugün çıkacak · 5 bugün çıktı · 6 geçmiş · 7 günübirlik beklenen · 8 günübirlik içeride · 9 günübirlik geçmiş · 10 bekleme listesi · 11 teklif · 12 iptal · 13 no-show |
| Profil tipi (`PROFILE_TYPE`) | 1 Company · 2 Individual |
| Profil iç kategorisi (`PROFILE_INTERNALCATEGORY`) | 1 Company · 2 Travel Agent · 3 Source · 4 Individual · 5 Vendors · 6 Meeting Planner |
| Profil durumu (`ACTIVE_STATUS`) | 1 Aktif · 0 Pasif · 3 Sonlandırılmış (personel) · 4 Birleştirilmiş |
| Cinsiyet (`SEX`) | 1 Erkek · 2 Kadın · 3 Bilinmiyor |
| Ücretsiz/ev kullanımı (`CH`) | 1 Complimentary · 2 House Use |
| Çocuk kategorileri | `FREECHILD`, `CA1`, `CA2`, `CA3`, `OTHERCA` |
| Kart rolü (`CARDROLE`) | 1 A/R No · 2 IATA No · 3 Vergi No · 4 Sadakat/uçuş kartı · 5 Kurumsal ID · … |
| Promosyon kural tipi | 1 Aksiyon (gün indirimi) · 2 Erken rezervasyon (yüzde) |

## Önemli tespit: Suite8 de gecelik satır kullanıyor

Rezervasyon view'ları **rezervasyon × gün** satırı döner (`DETAIL_ID`, `DETAIL_DATE`, `CURRENT_DETAIL_ID`, `LAST_DETAIL_ID`).
Her günün kendi oda tipi, oda numarası, fiyat kodu, tutarı ve kişi sayısı var. Bu, RS PMS'teki `pms_reservation_nights` tasarımıyla birebir örtüşüyor.

Ayrıntılı eşleme: [eslesme.md](eslesme.md) · Kolon kolon tam liste (canlı PROISV, 391 kolon): [kolon-kolon.md](kolon-kolon.md)
