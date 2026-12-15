<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Credit Bill (iade faturası) neden kodları: var olan tesislere (yeni tesiste ModuleDefaultsSeeder açar). SORU-9. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            foreach ([['ERR', 'Hatalı fatura / Wrong invoice'], ['BILL', 'Fatura bilgisi değişti / Bill-to changed'], ['DISP', 'Misafir itirazı / Guest dispute'], ['SPLIT', 'Hesap bölünecek / Bill split'], ['OTHER', 'Diğer / Other']] as [$code, $name]) {
                DB::table('pms_reason_codes')->insertOrIgnore(['property_id' => $propertyId, 'category' => 'credit_bill', 'code' => $code, 'name' => $name,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // Kodlar faturalarda kullanılmış olabilir: geri alınmaz
    }
};
