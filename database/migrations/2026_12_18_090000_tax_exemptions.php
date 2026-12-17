<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SORU-13: vergi muafiyeti (Suite8 Tax Exemption). Muafiyet = gelir kodları kümesi; profile (misafir / firma / acenta) bağlanır,
 * profilin rezervasyonlarına geçer, rezervasyonda değiştirilebilir. Muaf kodlara vergi atılmaz; fiyata dahil kodda brüt aynı kalır.
 *  - İlk şemadaki kullanılmayan yer tutucu pms_tax_exemptions (tek vergi + çok biçimli bağ) bu tasarımla değişir; boş değilse
 *    pms_tax_exemptions_old adıyla saklanır.
 *  - pms_postings korumalı tablodur (yalnız ekleme): kayıtta kullanılan muafiyet bilgi olarak tutulur (yabancı anahtar yok; tablo
 *    yeniden kurulmasın, tetikleyiciler kalsın).
 *  - SQLite yabancı anahtar eklerken tabloyu yeniden kurar, görünümler (pro_isv_*) buna izin vermez: orada yalnız sütun + indeks.
 * Tekrar çalışınca (yarım kalmış önceki çalıştırma) değişmez.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pms_tax_exemptions') && Schema::hasColumn('pms_tax_exemptions', 'exemptable_type')) {
            DB::table('pms_tax_exemptions')->exists()
                ? Schema::rename('pms_tax_exemptions', 'pms_tax_exemptions_old')
                : Schema::drop('pms_tax_exemptions');
        }
        if (! Schema::hasTable('pms_tax_exemptions')) {
            Schema::create('pms_tax_exemptions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('property_id');
                $table->string('code', 10);
                $table->string('name', 100);
                $table->string('invoice_note', 200)->nullable();    // faturaya basılan açıklama (ör. yasal dayanak)
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['property_id', 'code'], 'pms_tax_exemptions_code_unique');
                // Ad açıkça: saklanan eski tablo (_old) varsayılan adlı kısıtı taşır, MariaDB'de kısıt adları şemada tekildir
                $table->foreign('property_id', 'pms_tax_exemptions_property_fk')->references('id')->on('pms_properties');
            });
        }
        if (! Schema::hasTable('pms_tax_exemption_codes')) {
            Schema::create('pms_tax_exemption_codes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tax_exemption_id')->constrained('pms_tax_exemptions')->cascadeOnDelete();
                $table->foreignId('transaction_code_id')->constrained('pms_transaction_codes');
                $table->unique(['tax_exemption_id', 'transaction_code_id'], 'pms_tax_exemption_code_unique');
            });
        }
        $fk = DB::getDriverName() !== 'sqlite';
        foreach (['pms_profiles', 'pms_reservations', 'pms_folios'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name, $fk) {
                if (! Schema::hasColumn($name, 'tax_exemption_id')) {
                    $fk ? $table->foreignId('tax_exemption_id')->nullable()->constrained('pms_tax_exemptions')->nullOnDelete()
                        : $table->unsignedBigInteger('tax_exemption_id')->nullable()->index();
                }
                if ($name === 'pms_profiles' && ! Schema::hasColumn($name, 'tax_exemption_number')) {
                    $table->string('tax_exemption_number', 50)->nullable();   // muafiyet belgesi numarası
                }
            });
        }
        if (! Schema::hasColumn('pms_postings', 'tax_exemption_id')) {
            Schema::table('pms_postings', function (Blueprint $table) {
                $table->unsignedBigInteger('tax_exemption_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::table('pms_postings', function (Blueprint $table) {
            $table->dropIndex(['tax_exemption_id']);
            $table->dropColumn('tax_exemption_id');
        });
        $fk = DB::getDriverName() !== 'sqlite';
        foreach (['pms_folios', 'pms_reservations', 'pms_profiles'] as $name) {
            Schema::table($name, function (Blueprint $table) use ($name, $fk) {
                $fk ? $table->dropForeign(['tax_exemption_id']) : $table->dropIndex(['tax_exemption_id']);
                $table->dropColumn($name === 'pms_profiles' ? ['tax_exemption_id', 'tax_exemption_number'] : ['tax_exemption_id']);
            });
        }
        Schema::dropIfExists('pms_tax_exemption_codes');
        Schema::dropIfExists('pms_tax_exemptions');
        if (Schema::hasTable('pms_tax_exemptions_old')) {
            Schema::rename('pms_tax_exemptions_old', 'pms_tax_exemptions');

            return;
        }
        Schema::create('pms_tax_exemptions', function (Blueprint $table) {   // ilk şemadaki yer tutucu
            $table->id();
            $table->foreignId('property_id')->constrained('pms_properties');
            $table->string('code', 10);
            $table->string('name', 100);
            $table->foreignId('tax_id')->constrained('pms_taxes');
            $table->morphs('exemptable');
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->string('document_no', 60)->nullable();
            $table->timestamps();
        });
    }
};
