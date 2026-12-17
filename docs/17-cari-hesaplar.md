# 17. Cari hesaplar (Accounts Receivable)

Fidelio Accounts Receivable karşılığı. Menü: **Cashiering → Cari hesaplar (A/R)** (yetki `cashiering.ar`: SUP, IT1, ACC, FOM, AUD, GMH).

## Akış

1. **Folyodan şehir hesabına:** Folyoda ödeme kodu "City Ledger" (payment_kind `city_ledger`, Rocks'ta 903) seçilince cari hesap sorulur.
   Seçilmezse rezervasyonun şirketi, acentası ya da folyonun ödeyicisi için hesap bulunur; yoksa ve Genel ayarlar → A/R "Account automatic creation"
   açıksa açılır (tip profil türünden: şirket CMP, acenta / kaynak AGT, bireysel IND; numara otomatik). Tutar folyoyu kapatır, cari hesaba
   **fatura** olarak düşer (vade = hesabın vade günü). Askıdaki / kapalı hesaba ve — "Check credit limit upon check out" açıksa — kredi limitini
   aşacak tutara aktarılmaz (ödeme de yazılmaz).
2. **Tahsilat:** Hesap ekranında ödeme kodu (nakit, kart, banka …), tutar, tarih, açıklama. İşaretlenen faturalar, işaret yoksa en eski açık
   faturalar kapanır; artan "dağıtılmamış" kalır. Tahsilat silinmez, **İptal** ters kayıt yazar ve faturaları yeniden açar.
   Ödeme kodu listesinde şehir hesabı, stopaj (906) ve hediye çeki türündeki kodlar yoktur; sunucu da reddeder (HATA-85: hediye çeki
   numarasıyla folyoda kullanılır). Güvence depozitosundan mahsup kodu (Rezervasyon seçenekleri → mahsup kodu, varsayılan 905) da yoktur ve
   reddedilir: bu kod yalnız folyoda depozito kesintisinde yazılır.
3. **Elle borç:** Açılış bakiyesi (Fidelio'dan devir) ya da düzeltme; folyosuz fatura. Eksi tutar alacak düzeltmesidir: açık kalır,
   bakiye, yaşlandırma (vade kovası) ve ekstre aynı sonucu verir; tahsilat dağıtımı yalnız artı tutarlı faturalara yapılır.
4. **Ekstre:** Dönem başı bakiye, faturalar ve tahsilatlar (yürüyen bakiye), dönem sonu; yaşlandırma özeti. Her basım kaydedilir
   (`pms_ar_statements`). "Print 0 balance transactions" kapalıysa sıfır tutarlı satırlar basılmaz.
5. **Hatırlatma mektubu:** Vadesi geçmiş faturalar; seviye 1 → 2 → 3 (metin sertleşir), her basım kaydedilir (`pms_ar_reminders`).
6. **Yaşlandırma:** Hesap ekranında ve Raporlar → Finans → **Cari yaşlandırma** (vadesi gelmemiş, 1–30, 31–60, 61–90, 90+ gün, dağıtılmamış);
   gece kapanışı arşivinde de saklanır. Rapordaki tarih iş gününden önceyse yaşlandırma o güne göre hesaplanır (Suite8 "as of"):
   belge tarihi o güne kadar olan faturalar, tahsilat tarihi o güne kadar olan ve o güne kadar iptal edilmemiş tahsilatlar. Dağıtımın
   tarihi tutulmadığından toplam doğrudur, kovalar arası dağılım yaklaşıktır.

Hesap listesi: bakiye, vadesi geçmiş tutar, kredi limiti (aşılmışsa kırmızı); yalnız bakiyeli / kapalılar süzgeci.
Ekranda kapanmış hareketler "Show closed transactions days" (90) gün gösterilir; "Hepsini göster" ile tamamı.

**Kasa:** cari tahsilatlar kasiyerin vardiyasına yazılır; kasa kapanışında ve kasiyer raporunda (A/R işaretli) görünür, iptal eksi tutarla.
**Ekstre e-postası:** hesapta ekstre e-postası varsa hesap ekranından gönderilir (sunucu SMTP ayarı; gönderim pms_ar_statements'ta sent_at ile).
Ek, kendi başına açılan HTML ekstredir (araç çubuğu, betik ve RS PMS iç adresi yok; yazdırılan ekstreyle aynı satırlar); metin hesabın
ilgili kişisine dönemi ve dönem sonu bakiyesini söyler, otelin adı ve iletişim bilgisiyle imzalanır (HATA-69).

Henüz yok: Fidelio'dan cari bakiye aktarımı (açılış bakiyeleri elle borçla girilebilir), Logo Tiger 3'e cari fişi.
