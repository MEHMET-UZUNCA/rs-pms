# 17. Cari hesaplar (Accounts Receivable)

Fidelio Accounts Receivable karşılığı. Menü: **Cashiering → Cari hesaplar (A/R)** (yetki `cashiering.ar`: SUP, IT1, ACC, FOM, AUD, GMH).

## Akış

1. **Folyodan şehir hesabına:** Folyoda ödeme kodu "City Ledger" (payment_kind `city_ledger`, Rocks'ta 903) seçilince cari hesap sorulur.
   Seçilmezse rezervasyonun şirketi, acentası ya da folyonun ödeyicisi için hesap bulunur; yoksa ve Genel ayarlar → A/R "Account automatic creation"
   açıksa açılır (tip profil türünden: şirket CMP, acenta / kaynak AGT, bireysel IND; numara otomatik). Tutar folyoyu kapatır, cari hesaba
   **fatura** olarak düşer (vade = hesabın vade günü). Askıdaki / kapalı hesaba ve — "Check credit limit upon check out" açıksa — kredi limitini
   aşacak tutara aktarılmaz (ödeme de yazılmaz).
   **Folyodaki ödemeyi düzeltme (FD-4):** ödeme kaydı ile cari fatura bağlıdır (`pms_ar_invoices.posting_id`). Ödeme folyoda düzeltilince
   fatura da aynı işlemde kapanır: eksi satır (`kind reversal`, "Folyoda çevrildi") yazılır, fatura `reversed` olur. Faturaya tahsilat ya da
   alacak uygulanmış, bir kısmı silinmiş veya fatura başka hesaba aktarılmışsa düzeltme reddedilir; önce cari hesapta o işlem geri alınır.
   **Para birimi (FD-5):** cari hesap yalnız otel para biriminde açılır; dövizli hesap seçilemez. Eskiden dövizli açılmış hesap düzenlenebilir
   ama şehir hesabı aktarımı kabul etmez (tutar çevrilmeden geçiyordu).
2. **Tahsilat:** Hesap ekranında ödeme kodu (nakit, kart, banka …), tutar, tarih, açıklama. İşaretlenen faturalar, işaret yoksa en eski açık
   faturalar kapanır; artan "dağıtılmamış" kalır. Tahsilat silinmez, **İptal** ters kayıt yazar ve faturaları yeniden açar.
   Bir tahsilat yalnız bir kez iptal edilir (FD-13: satır kilitlenir, `reversal_of_id` tekildir).
   Ödeme kodu listesinde şehir hesabı, stopaj (906) ve hediye çeki türündeki kodlar yoktur; sunucu da reddeder (HATA-85: hediye çeki
   numarasıyla folyoda kullanılır). Güvence depozitosundan mahsup kodu (Rezervasyon seçenekleri → mahsup kodu, varsayılan 905) da yoktur ve
   reddedilir: bu kod yalnız folyoda depozito kesintisinde yazılır.
3. **Elle borç:** Açılış bakiyesi (Fidelio'dan devir) ya da düzeltme; folyosuz fatura. Eksi tutar alacak düzeltmesidir: açık kalır,
   bakiye, yaşlandırma (vade kovası) ve ekstre aynı sonucu verir; tahsilat dağıtımı yalnız artı tutarlı faturalara yapılır.
   **Tek bakiye kaynağı (HATA-110):** hesap bakiyesi = bütün cari satırların tutarı − bütün tahsilatlar (ekstre kapanışıyla aynı formül,
   durum alanına bakmaz). Liste, kredi limiti denetimi bunu kullanır; yaşlandırma açık tutarı olan her satırı (eski "paid" durumlu eksi
   elle borç dahil) kovasına koyar, toplamı bakiyeye eşittir.
4. **Ekstre:** Dönem başı bakiye, faturalar ve tahsilatlar (yürüyen bakiye), dönem sonu. Suite8 gibi eksi tutarlı satır (alacak
   düzeltmesi, kredi notu) Alacak sütununda pozitif, eksi tahsilat (iade) Borç sütununda görünür; bakiye değişmez; yaşlandırma özeti (dönem sonuna göre; eşlenmemiş tahsilat ayrı kova, toplamı kapanış bakiyesine eşit). Her basım kaydedilir
   (`pms_ar_statements`). "Print 0 balance transactions" kapalıysa sıfır tutarlı satırlar basılmaz.
5. **Hatırlatma mektubu:** Vadesi geçmiş faturalar (alacaklar ve net tutar ayrıca, madde 10); seviye 1 → 2 → 3 (metin sertleşir), her basım kaydedilir (`pms_ar_reminders`).
6. **Yaşlandırma:** Hesap ekranında ve Raporlar → Finans → **Cari yaşlandırma** (vadesi gelmemiş, 1–30, 31–60, 61–90, 90+ gün, dağıtılmamış);
   gece kapanışı arşivinde de saklanır. Rapordaki tarih iş gününden önceyse yaşlandırma o güne göre hesaplanır (Suite8 "as of"):
   belge tarihi o güne kadar olan faturalar, tahsilat tarihi o güne kadar olan ve o güne kadar iptal edilmemiş tahsilatlar. Dağıtım ve
   geri alma iş günü tutulur (`allocated_on` / `reversed_on`): her fatura o gün geçerli dağıtımlarla, silme ve aktarım o günden itibaren düşer.
7. **Dağıtımı geri alma (Suite8 un-allocation):** hesap ekranında **Dağıtımlar** listesinde **Geri al**: fatura yeniden açılır, tutar
   tahsilatta dağıtılmamış kalır. Tahsilat satırındaki **Dağıt** dağıtılmamış tutarı işaretli faturalara (işaret yoksa en eski açık
   faturadan) dağıtır. Yetki `cashiering.ar`.
8. **Hesaplar arası aktarım (Suite8 A/R transfer):** faturalar işaretlenir, hedef hesap no yazılır, **Hesaba aktar**: açık tutar kaynakta
   eksi satırla (`kind transfer_out`) kapanır, fatura "aktarıldı" olur; hedefte aynı vade ve belgeyle açık satır açılır (`transfer_in`).
   Hedef etkin ve aynı para biriminde olmalı. Kısmen ödenmiş faturada yalnız açık tutar geçer.
9. **Silme (Suite8 write-off):** ayrı yetki `cashiering.ar_write_off` (varsayılan SUP, IT1, ACC). İşaretli faturaların açık tutarı ya da
   (tek faturada) girilen tutar silinir; **neden kodu zorunlu** (Kod tabloları → Neden kodları, kategori Cari silme; varsayılan (Suite8)
   BAD tahsil edilemeyen, SMALL küçük bakiye, DISC indirim, OTHER diğer; kodda not zorunluysa not da). Eksi satır (`kind write_off`)
   faturaya bağlanır, tamamı silinen fatura "silindi" olur; ekstrede alacak, defter bakiyesinde ve Trial Balance'ta ayrı satırda görünür.
   Geri alınmaz. Silme, aktarım ve dağıtım geri alma değişiklik kaydına yazılır.
10. **Alacak uygulama (EKSIK-111, Suite8 credit allocation):** açık alacak satırında (eksi elle borç ya da eksi şehir hesabı aktarımı)
   **Alacağı uygula**: alacak işaretli faturalara (işaret yoksa en eski açık faturadan) uygulanır; dağıtım satırı alacağa bağlanır
   (`pms_ar_allocations.credit_ar_invoice_id`, `ar_payment_id` boş). Fatura ve alacağın açığı birlikte düşer; bakiye değişmez.
   Dağıtımlar listesinde "Alacak" olarak görünür, **Geri al** ile alacak yeniden açılır. Dağıtılmamış tahsilat **Dağıt** ile sonradan
   gelen faturaya da uygulanır (madde 7). **Hatırlatma mektubu** açık alacakları ve dağıtılmamış tahsilatları ayrı tabloda gösterir ve
   "Net ödenecek" (vadesi geçmiş − alacaklar) satırını basar.

Hesap listesi: bakiye, vadesi geçmiş tutar, kredi limiti (aşılmışsa kırmızı); yalnız bakiyeli / kapalılar süzgeci.
Ekranda kapanmış hareketler "Show closed transactions days" (90) gün gösterilir; "Hepsini göster" ile tamamı.

**Kasa:** cari tahsilatlar kasiyerin vardiyasına yazılır; kasa kapanışında ve kasiyer raporunda (A/R işaretli) görünür, iptal eksi tutarla.
**Ekstre e-postası:** hesapta ekstre e-postası varsa hesap ekranından gönderilir (sunucu SMTP ayarı; gönderim pms_ar_statements'ta sent_at ile).
Ek, kendi başına açılan HTML ekstredir (araç çubuğu, betik ve RS PMS iç adresi yok; yazdırılan ekstreyle aynı satırlar); metin hesabın
ilgili kişisine dönemi ve dönem sonu bakiyesini söyler, otelin adı ve iletişim bilgisiyle imzalanır (HATA-69).

Henüz yok: Fidelio'dan cari bakiye aktarımı (açılış bakiyeleri elle borçla girilebilir), Logo Tiger 3'e cari fişi.
