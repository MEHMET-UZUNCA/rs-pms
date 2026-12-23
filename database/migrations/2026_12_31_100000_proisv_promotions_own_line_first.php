<?php

use App\Support\Database\ProisvViews;
use Illuminate\Database\Migrations\Migration;

/**
 * Paralel dönem kararı (gece promosyonu): RS PMS'te yeniden fiyatlanan Fidelio gecesinde iki satır birlikte kalır; pro_isv_promotions
 * gecede RS PMS'in kendi geçerli satırı (legacy_system boş) varsa yalnız onu, yoksa Fidelio satırını verir. Veri değişmez, yalnız view
 * yeniden kurulur. down() eski tanımı kurar. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        ProisvViews::$ownPromotionFirst = true;
        (new ProisvViews)->create();
    }

    public function down(): void
    {
        ProisvViews::$ownPromotionFirst = false;
        try {
            (new ProisvViews)->create();
        } finally {
            ProisvViews::$ownPromotionFirst = true;
        }
    }
};
