<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Simphony kaynağı "relay" (aktarıcı, docs/04 §4.8): bağlantının aktarılacağı IFC8 adresi. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['relay_host' => fn (Blueprint $t) => $t->string('relay_host', 45)->nullable(), 'relay_port' => fn (Blueprint $t) => $t->unsignedInteger('relay_port')->nullable()] as $column => $add) {
            if (! Schema::hasColumn('pms_pos_interfaces', $column)) {
                Schema::table('pms_pos_interfaces', $add);
            }
        }
    }

    public function down(): void
    {
        Schema::table('pms_pos_interfaces', fn (Blueprint $table) => $table->dropColumn(['relay_host', 'relay_port']));
    }
};
