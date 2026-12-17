<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SORU-19/5: ekler (Suite8 Linked Documents). Tür (category; "identity" kimlik / pasaport ayrı yetkiyle görülür ve KVKK süresi dolunca
 * fiziksel silinir), açıklama, soft delete (silen kullanıcı) ve fiziksel silme zamanı (purged_at). Dosyalar storage/app/private altında.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pms_attachments', 'category')) {
            Schema::table('pms_attachments', function (Blueprint $table) {
                $table->string('category', 20)->default('other')->after('attachable_id');
                $table->string('description', 200)->nullable()->after('size');
                $table->softDeletes();
                $table->foreignId('deleted_by')->nullable()->constrained('pms_users')->nullOnDelete();
                $table->timestamp('purged_at')->nullable();
                $table->index(['property_id', 'category']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pms_attachments', 'category')) {
            // MariaDB / MySQL: (property_id, category) dizini property_id yabancı anahtarının tek dizini olmuş olabilir; önce ayrı dizin
            if (! Schema::hasIndex('pms_attachments', 'pms_attachments_property_id_index')) {
                Schema::table('pms_attachments', fn (Blueprint $table) => $table->index('property_id', 'pms_attachments_property_id_index'));
            }
            Schema::table('pms_attachments', function (Blueprint $table) {
                $table->dropIndex(['property_id', 'category']);
                $table->dropConstrainedForeignId('deleted_by');
                $table->dropColumn(['category', 'description', 'deleted_at', 'purged_at']);
            });
        }
    }
};
