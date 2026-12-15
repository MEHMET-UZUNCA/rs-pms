<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sonradan eklenen modüllerin yetkileri ve başlangıç kodları (RocksHotelReferenceSeeder sonunda çağrılır; canlıda her güncellemede çalışır).
 * Yalnız eksik olanı ekler: ekrandan değiştirilen ad, pasif yapılan kod ve rolden kaldırılan yetki korunur
 * (yetki önerisi yalnız yetki ilk kez açıldığında rollere verilir).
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
    }

    /** Parti 2: döviz bozdurma ve kasa devri (docs/19). */
    private function cashMovements(): void
    {
        // Fiyat kodu kurallarını (en az gece, satış dönemi, erken rezervasyon) geçerek kaydetme (EKSIK-29)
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
        $admin = DB::table('pms_roles')->where('code', 'admin')->value('id');
        if ($admin) {
            DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => $admin, 'permission_id' => $id]);
        }
        if ($new) {
            foreach (DB::table('pms_roles')->whereIn('code', $roles)->pluck('id') as $roleId) {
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
}
