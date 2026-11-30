<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fidelio Miscellaneous → Scheduled tasks: raporun belli zamanlarda e-postayla ya da dosya olarak otomatik gönderilmesi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_scheduled_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('name', 100);
            $table->string('report', 40);                          // ReportCatalog anahtarı
            $table->string('date_mode', 20)->default('business_date');   // business_date / today / tomorrow / yesterday / month_start / closed_day
            $table->unsignedSmallInteger('range_days')->nullable();  // aralıklı raporda gün sayısı (boş: raporun varsayılanı)
            $table->string('format', 10)->default('excel');          // excel (CSV) / html / both
            $table->string('destination', 10)->default('email');     // email / file
            $table->string('recipients', 1000)->nullable();          // virgülle
            $table->string('subject', 200)->nullable();
            $table->text('body')->nullable();
            $table->string('file_name', 150)->nullable();            // {date}, {time} kullanılabilir
            $table->string('rhythm', 15)->default('daily');          // daily / weekly / monthly / after_audit
            $table->string('run_time', 5)->nullable();               // HH:MM (otelin saati)
            $table->json('weekdays')->nullable();                    // haftalık: 1 (Pzt) … 7 (Paz)
            $table->unsignedTinyInteger('month_day')->nullable();    // aylık: 1 … 28
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->string('last_status', 10)->nullable();           // ok / error
            $table->foreignId('created_by')->nullable()->constrained('pms_users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'next_run_at']);
        });

        Schema::create('pms_scheduled_task_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('scheduled_task_id')->constrained('pms_scheduled_tasks')->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->string('status', 10);                            // ok / error
            $table->unsignedInteger('rows')->default(0);
            $table->string('message', 1000)->nullable();
            $table->json('files')->nullable();                       // dosya yolları (storage/app/private)
            $table->foreignId('user_id')->nullable()->constrained('pms_users')->nullOnDelete();   // elle çalıştıran
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_scheduled_task_runs');
        Schema::dropIfExists('pms_scheduled_tasks');
    }
};
