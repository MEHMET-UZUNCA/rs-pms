<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fidelio'dan aktarılan profil alt kayıtlarının (adres, iletişim türleri, belgeler, üyelikler, bağlar) son aktarımdaki izi
 * (docs/06): RS PMS'teki hâlin özeti. Özet tutmazsa (personel, tarama, birleştirme ya da API değiştirmiş, eklemiş ya da silmiş)
 * yeniden aktarım o türe dokunmaz.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_legacy_child_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('pms_profiles')->cascadeOnDelete();
            $table->string('kind', 20);   // address · comm_email · comm_phone · comm_mobile · comm_fax · comm_web · documents · memberships · relations
            $table->char('hash', 40);
            $table->timestamp('updated_at')->nullable();
            $table->unique(['profile_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_legacy_child_marks');
    }
};
