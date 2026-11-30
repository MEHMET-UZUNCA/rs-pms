<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Uyandırmaya not (ör. "kahvaltı odaya", "iki kez arayın"); santrale gitmez, resepsiyonda görünür. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pms_wakeup_calls', function (Blueprint $table) {
            $table->string('note', 200)->nullable()->after('source');
            $table->foreignId('created_by')->nullable()->after('note')->constrained('pms_users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pms_wakeup_calls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('note');
        });
    }
};
