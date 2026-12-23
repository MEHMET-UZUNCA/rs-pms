<?php

use App\Support\Database\MigrationSteps;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Suite8 Waitlist Reasons: bekleme listesi rezervasyonunun nedeni (öncelik sütunu waitlist_priority zaten vardı). Sütun boş geçilebilir, dizinsiz ve
 * yabancı anahtarsızdır: MariaDB tabloyu yeniden kurmadan ekler, süren profil / rezervasyon aktarımını bekletmez. Var olan tesislere başlangıç
 * nedenleri açılır (yeni tesiste ModuleDefaultsSeeder). Yeniden çalıştırılabilir; var olan nedene dokunulmaz.
 */
return new class extends Migration
{
    public const REASONS = [['FULL', 'Hotel full / Otel dolu'], ['RTYP', 'Room type not available / Oda tipi yok'], ['RATE', 'Rate not available / Fiyat kapalı'],
        ['GRP', 'Waiting for group release / Grup bırakması bekleniyor'], ['OTH', 'Other / Diğer']];

    public function up(): void
    {
        MigrationSteps::addColumns('pms_reservations', ['waitlist_reason_code_id' => fn (Blueprint $t) => $t->unsignedBigInteger('waitlist_reason_code_id')->nullable()]);
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            foreach (self::REASONS as [$code, $name]) {
                DB::table('pms_reason_codes')->insertOrIgnore(['property_id' => $propertyId, 'category' => 'waitlist', 'code' => $code, 'name' => $name,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        MigrationSteps::dropColumns('pms_reservations', ['waitlist_reason_code_id']);
        // Neden kodları otelce değiştirilmiş olabilir: geri alınmaz
    }
};
