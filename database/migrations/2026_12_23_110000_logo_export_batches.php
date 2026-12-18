<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Logo aktarımı, PMS tarafı (docs/05): parti durumları draft / exported / failed / cancelled (eski "pending" → draft), parti toplamları,
 * aktarım yöntemi, dosya ve dışa aktarma bilgisi, mutabakat sonucu. Eşleme tekliği uygulamada (updateOrInsert; ledger satırında
 * mappable_id boş, anahtar logo_key).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_logo_export_batches', function (Blueprint $table) {
            $table->decimal('total_debit', 14, 2)->default(0);
            $table->decimal('total_credit', 14, 2)->default(0);
            $table->unsignedInteger('line_count')->default(0);
            $table->string('transport', 10)->nullable();                     // xml / rest / lobjects
            $table->string('file_name', 100)->nullable();
            $table->timestamp('exported_at')->nullable();
            $table->foreignId('exported_by')->nullable()->constrained('pms_users')->nullOnDelete();
            $table->json('reconciliation')->nullable();                      // gece kapanışı geliri / tahsilatı ile karşılaştırma
        });
        DB::table('pms_logo_export_batches')->where('status', 'pending')->update(['status' => 'draft']);
    }

    public function down(): void
    {
        Schema::table('pms_logo_export_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('exported_by');
            $table->dropColumn(['total_debit', 'total_credit', 'line_count', 'transport', 'file_name', 'exported_at', 'reconciliation']);
        });
    }
};
