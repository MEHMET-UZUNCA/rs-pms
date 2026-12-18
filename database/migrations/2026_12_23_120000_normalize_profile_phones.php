<?php

use App\Support\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Düşük (c): kayıtlı telefon / cep / faks numaralarının karşılaştırma biçimi yeniden hesaplanır ("0555 111 22 33" ve "+905551112233"
 * aynı "+905551112233"); kopya araması ve profil birleştirme yerel / uluslararası biçimi eşleştirir. Görünen numara (value) değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pms_profile_communications as c')->join('pms_profiles as p', 'p.id', '=', 'c.profile_id')
            ->whereIn('c.type', ['phone', 'mobile', 'fax'])->select(['c.id', 'c.value', 'c.value_normalized', 'p.property_id'])->orderBy('c.id')
            ->chunk(1000, function ($rows) {
                foreach ($rows as $row) {
                    $normalized = Phone::normalize($row->value, (int) $row->property_id);
                    if ($normalized !== (string) $row->value_normalized) {
                        DB::table('pms_profile_communications')->where('id', $row->id)->update(['value_normalized' => mb_substr($normalized, 0, 190)]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Eski biçim (yalnız rakam ve +) geri üretilebilir ama gerekmez; numara (value) değişmedi
    }
};
