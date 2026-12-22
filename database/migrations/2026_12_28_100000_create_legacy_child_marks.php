<?php

use App\Support\Database\MigrationSteps;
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
        if (! Schema::hasTable('pms_legacy_child_marks')) {
            Schema::create('pms_legacy_child_marks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('profile_id');
                $table->string('kind', 20);   // address · comm_email · comm_phone · comm_mobile · comm_fax · comm_web · documents · memberships · relations
                $table->char('hash', 40);
                $table->timestamp('updated_at')->nullable();
            });
        }
        MigrationSteps::index('pms_legacy_child_marks', 'pms_legacy_child_marks_profile_id_kind_unique',
            fn (Blueprint $t) => $t->unique(['profile_id', 'kind'], 'pms_legacy_child_marks_profile_id_kind_unique'));
        MigrationSteps::foreign('pms_legacy_child_marks', ['profile_id'], fn (Blueprint $t) => $t->foreign('profile_id')->references('id')->on('pms_profiles')->cascadeOnDelete());
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_legacy_child_marks');
    }
};
