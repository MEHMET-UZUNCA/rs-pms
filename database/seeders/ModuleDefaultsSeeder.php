<?php

namespace Database\Seeders;

use App\Domain\Cashiering\Services\FolioService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sonradan eklenen modüllerin yetkileri ve başlangıç kodları (RocksHotelReferenceSeeder sonunda çağrılır; canlıda her güncellemede çalışır).
 * Yalnız eksik olanı ekler: ekrandan değiştirilen ad, pasif yapılan kod ve rolden kaldırılan yetki korunur
 * (yetki önerisi, admin dahil, yalnız yetki ilk kez açıldığında rollere verilir).
 */
class ModuleDefaultsSeeder extends Seeder
{
    private int $propertyId;

    public function run(): void
    {
        $this->propertyId = (int) DB::table('pms_properties')->where('code', 'RCK')->value('id');
        if (! $this->propertyId) {
            return;
        }
        $this->frontOfficeBooks();
        $this->migrationCenter();
        $this->cashMovements();
        $this->packageB();
        $this->batch5();
        $this->batch6();
        $this->soru19();
        $this->statistics();
        $this->housekeepingInspect();
    }

    /**
     * Düşük s — Varsayılan (Suite8): odaya Inspected (INS) vermek ayrı amir yetkisi. Kat şefi (HKS), kat amiri tableti (HKT), Supervisor ve
     * IT Manager; kat görevlisi (HKA) ve ön büro yalnız Clean / Dirty verir. Var olan rollere de ilk açılışta verilir (canlıda seed ile).
     */
    private function housekeepingInspect(): void
    {
        $this->permission('housekeeping.inspect', 'Oda kontrolü — Inspected verme', 'housekeeping', ['SUP', 'IT1', 'HKS', 'HKT']);
    }

    /** Parti 7 — bütçe, manuel istatistikler, favori raporlar (Developer 2; docs/10 §10.5–10.7). */
    private function statistics(): void
    {
        // Bütçe girişi: yönetim ve muhasebe (bütçe / gerçekleşen raporu reports.occupancy ile görülür)
        $this->permission('statistics.budget', 'Bütçe girişi', 'reports', ['SUP', 'IT1', 'FOM', 'GMH', 'ACC']);
        // Manuel istatistik: iş gününe ön büro amirleri, gece müdürü, muhasebe; kapanmış güne yalnız yönetim / muhasebe
        $this->permission('statistics.manual', 'Manuel istatistik girişi (iş günü)', 'reports', ['SUP', 'IT1', 'FOM', 'FOS', 'AUD', 'GMH', 'ACC']);
        $this->permission('statistics.manual_closed', 'Kapanmış güne manuel istatistik girişi', 'reports', ['SUP', 'IT1', 'FOM', 'ACC']);
        $this->permission('reports.saved_share', 'Favori raporu paylaşma (bütün kullanıcılara)', 'reports', ['SUP', 'IT1', 'FOM', 'GMH', 'ACC']);
        // Varsayılan sayaçlar (otel Kod tablolarından değiştirir)
        $this->codes('manual_statistic', [['BFC', 'Kahvaltı kuver / Breakfast covers'], ['LUC', 'Öğle kuver / Lunch covers'], ['DIC', 'Akşam kuver / Dinner covers'],
            ['SPA', 'Spa misafiri / Spa guests']]);
    }

    /** SORU-19 yetkileri — Geliştirici 1. */
    private function soru19(): void
    {
        $this->permission('setup.policies', 'İptal ve depozito politikaları', 'setup', ['SUP', 'IT1', 'FOM', 'SLM']);
        // İptal / no-show cezasını değiştirme ya da sıfırlama (neden zorunlu); hesaplanan cezayı yazmak rezervasyon düzenleme yetkisiyle
        $this->permission('reservations.cancel_penalty', 'İptal cezasını değiştirme / sıfırlama', 'reservations', ['SUP', 'IT1', 'FOM']);
        // Suite8 Rights → Early Arrival / Late Departure: Allow overwrite calculated amount ve Allow cancel posting (ayrı haklar; ikisi de
        // yoksa hesaplanan ücret yazılmak zorunda). Dağılım iptal cezası yetkisi gibi
        $this->permission('reservations.early_late_overwrite', 'Erken geliş / geç ayrılış ücretini değiştirme', 'reservations', ['SUP', 'IT1', 'FOM']);
        $this->permission('reservations.early_late_cancel', 'Erken geliş / geç ayrılış ücretini yazmadan geçme', 'reservations', ['SUP', 'IT1', 'FOM']);
        // Kredi limitini aşan kaydı amir onayıyla geçirme (neden zorunlu, denetim kaydı)
        $this->permission('cashiering.credit_override', 'Kredi limiti aşımını onaylama', 'cashiering', ['SUP', 'IT1', 'FOM', 'ACC']);
        $this->permission('cashiering.post_negative', 'Eksi tutarlı harcama kaydı (SORU-33)', 'cashiering', ['SUP', 'ACC']);
        $this->permission('cashiering.refund_override', 'Alacak bakiyesini aşan iadeyi onaylama (SORU-35)', 'cashiering', ['SUP']);
        // Gece bazlı fiyat değişikliği nedenleri (Suite8 Rate Change Reasons); yetki reservations.rate_override
        $this->codes('rate_override', [['NEG', 'Pazarlık / Negotiated'], ['UPG', 'Ücretsiz upgrade / Free upgrade'], ['COMP', 'Şikâyet telafisi / Complaint'],
            ['MGR', 'Müdür kararı / Manager decision'], ['OTH', 'Diğer / Other']]);
        // Fiyat sınırı (3d): tanım fiyat kodu yetkisi olanlar gibi; sınır dışı elle fiyatı onaylama amirler
        $this->permission('setup.rate_guardrails', 'Fiyat sınırları (elle fiyat alt / üst sınırı)', 'setup', ['SUP', 'IT1', 'FOM', 'SLM']);
        $this->permission('setup.occupancy_rates', 'Doluluğa göre fiyat kuralları', 'setup', ['SUP', 'IT1', 'FOM', 'SLM']);
        $this->permission('reservations.guardrail_override', 'Fiyat sınırı dışındaki elle fiyatı onaylama', 'reservations', ['SUP', 'IT1', 'FOM']);
        // Ekler (5): görme ön büro, ekleme / silme ön büro amirleri ve resepsiyon; kimlik / pasaport ekleri ayrıca hassas yetkiyle
        $this->permission('attachments.view', 'Ekleri görme (rezervasyon / profil)', 'reservations', ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'REA', 'ACC']);
        $this->permission('attachments.manage', 'Ek ekleme / silme', 'reservations', ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'REA']);
        // B4: kat hizmetlerinde minibar girişi (folyoya yazar; santral kaydıyla çakışırsa onay)
        $this->permission('housekeeping.minibar', 'Minibar girişi', 'housekeeping', ['SUP', 'IT1', 'FOM', 'HKS', 'HKT', 'HKA']);
        $this->permission('attachments.sensitive', 'Kimlik / pasaport eklerini görme ve ekleme', 'reservations', ['SUP', 'IT1', 'FOM', 'FOS']);
        // HATA-91: rezervasyon kartı ve finansal hesapta kredi limitini değiştirme
        $this->permission('cashiering.credit_limit_edit', 'Kredi limitini değiştirme (rezervasyon / finansal hesap)', 'cashiering', ['SUP', 'IT1', 'FOM', 'ACC']);
        // HATA-94: kirli (dirty / pickup) odaya girişi onaylama ("uyar" kipinde; yetkisiz kullanıcı giremez)
        $this->permission('reservations.dirty_check_in', 'Kirli odaya girişi onaylama', 'reservations', ['SUP', 'IT1', 'FOM', 'FOS']);
        // Suite8 Adjust: kısmi düzeltme (neden kodu zorunlu) ayrı yetki; düzeltme neden kodları
        $this->permission('cashiering.adjust', 'Kısmi düzeltme (Adjust)', 'cashiering', ['SUP', 'IT1', 'FOM', 'FOS', 'ACC', 'AUD']);
        $this->codes('correction', [['PRICE', 'Fiyat hatası / Price error'], ['POST', 'Hatalı kayıt / Posting error'], ['COMP', 'Şikâyet telafisi / Complaint'],
            ['GOOD', 'Jest / Goodwill'], ['OTHER', 'Diğer / Other']]);
        // Suite8 A/R write-off: ayrı yetki (muhasebe) ve silme neden kodları
        $this->permission('cashiering.ar_write_off', 'Cari hesapta silme (write-off)', 'cashiering', ['SUP', 'IT1', 'ACC']);
        $this->codes('ar_write_off', [['BAD', 'Tahsil edilemeyen / Bad debt'], ['SMALL', 'Küçük bakiye / Small balance'], ['DISC', 'İndirim / Discount'], ['OTHER', 'Diğer / Other']]);
        // SORU-19 / 6: pencere tipleri (Suite8 varsayılanı): 1 misafir, 2 şirket, 3 ekstra, 4 acente — yalnız eksikler
        if (! DB::table('pms_window_types')->where('property_id', $this->propertyId)->whereNotNull('window')->exists()) {
            $t = FolioService::DEFAULT_WINDOW_TYPES;   // ekranda dil dosyasındaki ad (düşük m)
            $this->rows('pms_window_types', [['GST', $t['GST'], 1, 'guest'], ['CMP', $t['CMP'], 2, 'company'], ['EXT', $t['EXT'], 3, 'guest'],
                ['AGT', $t['AGT'], 4, 'travel_agent']], ['code', 'name', 'window', 'payee']);
        }
        // Kayıt kartı standart metni (ödeme sorumluluğu, otel kuralları, kişisel veriler) TR / EN — Ayarlar → Belge şablonlarından
        // düzenlenir; o dilde kayıt kartı şablonu varsa dokunulmaz
        foreach (['tr' => 'Standart', 'en' => 'Standard'] as $lang => $name) {
            if (! DB::table('pms_document_templates')->where('property_id', $this->propertyId)->where('type', 'registration_card')->where('language_code', $lang)->exists()) {
                DB::table('pms_document_templates')->insert(['property_id' => $this->propertyId, 'type' => 'registration_card', 'language_code' => $lang,
                    'name' => $name, 'body' => (string) __('pms.regc.default_body', [], $lang), 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** Parti 6 (fiyat kısıtlamaları) yetkileri — Geliştirici 1. Gelir / satış rolü (RSM) yok; fiyat kodu yetkisi gibi SLM. */
    private function batch6(): void
    {
        $this->permission('setup.rate_restrictions', 'Fiyat kısıtlamaları (kapalı, CTA, CTD, gece sınırı)', 'setup', ['SUP', 'IT1', 'FOM', 'SLM']);
    }

    /** Parti 5 (finans) yetkileri — Geliştirici 1. */
    private function batch5(): void
    {
        // SORU-13: vergi muafiyeti — tanım muhasebe / amir, uygulama kasada amir ve muhasebe, profil ve rezervasyonda ön büro amirleri
        $this->permission('setup.tax_exemption', 'Vergi muafiyeti tanımları', 'setup', ['SUP', 'IT1', 'ACC']);
        $this->permission('cashiering.tax_exemption_apply', 'Kasada vergi muafiyeti uygulama', 'cashiering', ['SUP', 'IT1', 'FOM', 'ACC']);
        $this->permission('profiles.tax_exemption', 'Profilde vergi muafiyeti', 'profiles', ['SUP', 'IT1', 'FOM', 'ACC', 'SLM']);
        $this->permission('reservations.tax_exemption', 'Rezervasyonda vergi muafiyeti', 'reservations', ['SUP', 'IT1', 'FOM', 'FOS', 'ACC']);
        // Acenta komisyonu: kod tanımı muhasebe, komisyon işlemleri (hesap, onay, ödeme) muhasebe ve ön büro müdürü
        $this->permission('setup.commission', 'Komisyon kodları', 'setup', ['SUP', 'IT1', 'ACC']);
        $this->permission('cashiering.commission', 'Acenta komisyonları (hesap, onay, ödeme)', 'cashiering', ['SUP', 'IT1', 'FOM', 'ACC']);
        // Hediye çeki: tür tanımı muhasebe, çek kesme / iptal ön büro amirleri ve muhasebe (kullanım folyoda normal ödeme yetkisiyle)
        $this->permission('setup.voucher', 'Hediye çeki türleri', 'setup', ['SUP', 'IT1', 'ACC']);
        $this->permission('setup.rebate', 'İndirim kodları (rebate)', 'setup', ['SUP', 'IT1', 'ACC', 'FOM']);
        $this->permission('setup.document_templates', 'Belge şablonları (kayıt kartı)', 'setup', ['SUP', 'IT1', 'FOM']);
        $this->permission('setup.api_clients', 'Web API anahtarları', 'setup', ['SUP', 'IT1']);
        $this->permission('cashiering.voucher', 'Hediye çeki kesme / iptal', 'cashiering', ['SUP', 'IT1', 'FOM', 'FOS', 'ACC']);
        // Logo aktarımı (docs/05) — Varsayılan: eşleme ve aktarım muhasebe, geçmiş günü yeniden üretme yalnız SUP / IT1
        $this->permission('setup.logo', 'Logo hesap eşlemesi', 'setup', ['SUP', 'IT1', 'ACC']);
        $this->permission('cashiering.logo', 'Logo aktarımı (üretme, indirme, gönderme)', 'cashiering', ['SUP', 'IT1', 'ACC']);
        $this->permission('cashiering.logo_regenerate', 'Geçmiş günün Logo partisini yeniden üretme', 'cashiering', ['SUP', 'IT1']);
        $this->roomsBatch7();
    }

    /** Parti 7 — odalar (Developer 2): oda servis işaretleri MUR / DND, Discrepant Rooms için kat durumu girişi. */
    private function roomsBatch7(): void
    {
        // MUR / DND: kat hizmetleri ve ön büro (Suite8'de iki taraf da işaretler)
        $this->permission('housekeeping.service_flags', 'Oda servis işaretleri (MUR / DND)', 'housekeeping', ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'FOG', 'AUD', 'HKS', 'HKT', 'HKA']);
        // Kat hizmetinin gördüğü doluluk (dolu / boş, kişi) — uyuşmazlık listesinin girdisi
        $this->permission('housekeeping.hk_occupancy', 'Kat durumu girişi (uyuşmazlıklar)', 'housekeeping', ['SUP', 'IT1', 'FOM', 'HKS', 'HKT', 'HKA']);
    }

    /** Paket B yetkileri. */
    private function packageB(): void
    {
        // SORU-16: anlaşmalı fiyatlar ayrı yetki — ilk açılışta profil düzenleyebilen bütün rollere verilir
        $editors = DB::table('pms_role_permissions as rp')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')
            ->where('p.code', 'profiles.edit')->pluck('r.code')->all();
        $this->permission('profiles.negotiated_rates', 'Profil anlaşmalı fiyatları', 'profiles', $editors);
        // SORU-48 (Varsayılan (Suite8)): profil birleştirme ayrı yetki; ön büro çalışanında yok. Otelin rezervasyon müdürü rolü varsa ona da verilir
        $managers = DB::table('pms_roles')->get(['code', 'name'])->filter(fn ($r) => preg_match('/reserv\w*\s+manager|rezervasyon\s+m[üu]d[üu]r/iu', (string) $r->name))->pluck('code')->all();
        $this->permission('profiles.merge', 'Profil birleştirme', 'profiles', ['SUP', 'IT1', 'FOM', ...$managers]);
        // EKSIK-73: ikram teslim listesi — kat hizmetleri ve misafir ilişkileri (F&B rolü tanımlanınca ona da verilir)
        $this->permission('reservations.amenity_deliver', 'İkram teslim listesi', 'reservations', ['SUP', 'IT1', 'FOM', 'FOS', 'FOG', 'HKS', 'HKT', 'HKA']);
    }

    /** Parti 2: döviz bozdurma ve kasa devri (docs/19). */
    private function cashMovements(): void
    {
        // Fiyat kodu kurallarını (en az gece, satış dönemi, erken rezervasyon) geçerek kaydetme (EKSIK-29)
        $this->permission('reservations.authorization', 'Kart ön provizyonu isteme / onaylama', 'reservations', ['SUP', 'FOM', 'FOS', 'FOA', 'REA']);
        $this->permission('reservations.security_deposit', 'Güvence depozitosu (alma, iade, kesinti)', 'reservations', ['SUP', 'FOM', 'FOS', 'FOA']);
        $this->permission('reservations.rate_override', 'Fiyat kodu kurallarını geçerek kaydetme', 'reservations', ['SUP', 'FOM', 'FOS', 'REA']);
        $cashiers = ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'FOG', 'AUD', 'REA', 'GMH', 'ACC'];
        $this->permission('cashiering.exchange', 'Döviz bozdurma', 'cashiering', $cashiers);
        $this->permission('cashiering.cash_transfer', 'Kasa devri ve para çekme', 'cashiering', $cashiers);
        // Credit Bill (fatura iptali / iade faturası): amir ve muhasebe
        $this->permission('cashiering.credit_bill', 'Fatura iptali (iade faturası)', 'cashiering', ['SUP', 'IT1', 'FOM', 'AUD', 'ACC']);
    }

    /** Geçiş Merkezi ve mutabakat (docs/18). */
    private function migrationCenter(): void
    {
        $this->permission('setup.users.unlock', 'Kilitli kullanıcıyı açma', 'setup', ['SUP', 'IT1']);
        $this->permission('setup.migration', 'Geçiş Merkezi (eski PMS, paralel dönem)', 'setup', ['SUP', 'IT1']);
        $this->permission('migration.reconcile', 'Eski PMS ile mutabakat', 'setup', ['SUP', 'IT1', 'FOM', 'ACC', 'AUD', 'GMH']);
        // Rezervasyon seçenekleri: varsayılan kodlar (tesis değiştirebilir)
        $this->rows('pms_note_categories', [['GEN', 'Genel / General', 'general'], ['FO', 'Ön büro / Front office', 'front_office'], ['HK', 'Kat hizmetleri / Housekeeping', 'housekeeping'],
            ['ACC', 'Muhasebe / Accounting', 'accounting']], ['code', 'name', 'area']);
        $this->rows('pms_special_requests', [['HFL', 'Yüksek kat / High floor'], ['QUI', 'Sessiz oda / Quiet room'], ['NSM', 'Sigara içilmeyen / Non smoking'],
            ['BAB', 'Bebek yatağı / Baby cot'], ['HON', 'Balayı / Honeymoon'], ['BIR', 'Doğum günü / Birthday'], ['ALL', 'Alerji / Allergy']], ['code', 'name']);
        $this->rows('pms_amenities', [['FRT', 'Meyve tabağı / Fruit basket', 'fnb'], ['WIN', 'Şarap / Wine', 'fnb'], ['CAK', 'Pasta / Cake', 'fnb'], ['FLW', 'Çiçek / Flowers', 'housekeeping']],
            ['code', 'name', 'department']);
        $this->rows('pms_transport_types', [['CAR', 'Otomobil / Car'], ['VAN', 'Minibüs / Van'], ['VIP', 'VIP araç / VIP car'], ['BUS', 'Otobüs / Bus']], ['code', 'name']);
        // Credit Bill (iade faturası) nedenleri — Suite8'de neden zorunlu (SORU-9)
        $this->codes('credit_bill', [['ERR', 'Hatalı fatura / Wrong invoice'], ['BILL', 'Fatura bilgisi değişti / Bill-to changed'], ['DISP', 'Misafir itirazı / Guest dispute'], ['SPLIT', 'Hesap bölünecek / Bill split'], ['OTHER', 'Diğer / Other']]);
        $this->codes('cancellation', [['SYNC', 'Cancelled in legacy PMS / Eski PMS\'te iptal']]);
    }

    /** Parti 1: Logbook, Bagaj, Turnaway. */
    private function frontOfficeBooks(): void
    {
        $front = ['SUP', 'IT1', 'FOM', 'FOS', 'FOA', 'FOG', 'AUD', 'REA', 'GMH'];
        $this->permission('front_office.logbook', 'Logbook (devir defteri)', 'front_office', array_merge($front, ['HKS', 'HKT', 'ACC', 'SLM', 'SPA']));
        $this->permission('front_office.undo_checkout', 'Çıkışı geri al (Reinstate Departed Guest)', 'front_office', ['SUP', 'FOM', 'FOS']);
        $this->permission('front_office.luggage', 'Bagaj emanet', 'front_office', $front);
        // Suite8 "Waitlist Reasons" (var olan tesislerde: 2026_12_31_110000_waitlist_reasons)
        $this->codes('waitlist', [['FULL', 'Hotel full / Otel dolu'], ['RTYP', 'Room type not available / Oda tipi yok'], ['RATE', 'Rate not available / Fiyat kapalı'],
            ['GRP', 'Waiting for group release / Grup bırakması bekleniyor'], ['OTH', 'Other / Diğer']]);
        // Fidelio "Turnaway Reasons"
        $this->codes('turnaway', [['NOAV', 'No availability / Yer yok'], ['RATE', 'Rate too high / Fiyat yüksek'], ['RTYP', 'Room type not available / Oda tipi yok'],
            ['LOC', 'Location / Konum'], ['RES', 'Restrictions (min. stay) / Kısıt'], ['COMP', 'Booked competitor / Rakip otel'], ['OTH', 'Other / Diğer']]);
    }

    /** @param list<string> $roles */
    private function permission(string $code, string $name, string $group, array $roles): void
    {
        $new = ! DB::table('pms_permissions')->where('code', $code)->exists();
        DB::table('pms_permissions')->updateOrInsert(['code' => $code], ['name' => $name, 'group' => $group, 'updated_at' => now()]);
        $id = (int) DB::table('pms_permissions')->where('code', $code)->value('id');
        // Yetki yalnız sisteme ilk eklendiğinde rollere (admin dahil) verilir; otelin rolden kaldırdığı yetki geri gelmez
        if ($new) {
            foreach (DB::table('pms_roles')->whereIn('code', [...$roles, 'admin'])->pluck('id') as $roleId) {
                DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $id]);
            }
        }
    }

    /** @param list<array{0: string, 1: string}> $items */
    private function codes(string $category, array $items): void
    {
        foreach ($items as [$code, $name]) {
            DB::table('pms_reason_codes')->insertOrIgnore(['property_id' => $this->propertyId, 'category' => $category, 'code' => $code, 'name' => $name,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Kod listesi: yoksa eklenir (var olana dokunulmaz). @param list<list<string>> $items @param list<string> $columns */
    private function rows(string $table, array $items, array $columns): void
    {
        foreach ($items as $item) {
            DB::table($table)->insertOrIgnore(array_combine($columns, $item) + ['property_id' => $this->propertyId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
