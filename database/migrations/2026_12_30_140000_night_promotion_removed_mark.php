<?php

use App\Support\Database\MigrationSteps;
use App\Support\Database\ProisvViews;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Fidelio'dan gelen gece promosyonu satırı (tamamlama imleci, docs/06 §6.10; inceleme Dev2): aktarımın yazdığı satır işaretlidir; gecenin
 * okuması başarılıyken Fidelio'da artık olmayan satır silinmez, "Fidelio'da artık yok" (removed_at) işaretlenir ve toplama girmez; geri
 * gelirse işaret kalkar. Elle girilen (RS PMS) satıra dokunulmaz. Yeniden çalıştırılabilir.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ProisvViews)->drop();   // PROISV promosyon view'ı işaretli satırı dışarıda bırakır
        MigrationSteps::addColumns('pms_reservation_night_promotions', [
            'legacy_system' => fn (Blueprint $t) => $t->string('legacy_system', 20)->nullable(),   // 'fidelio': tamamlama imleci yazdı
            'removed_at' => fn (Blueprint $t) => $t->timestamp('removed_at')->nullable(),          // Fidelio'da artık yok
        ]);
        (new ProisvViews)->create();
    }

    public function down(): void
    {
        (new ProisvViews)->drop();
        MigrationSteps::dropColumns('pms_reservation_night_promotions', ['legacy_system', 'removed_at']);
        (new ProisvViews)->create();
    }
};
