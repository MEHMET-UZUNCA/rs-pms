<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Her gün tekrarlanan ikramın gün başına teslimi. Önceden ilk teslim bütün satırı "teslim edildi" yapıyor, sonraki günler hiç
 * listelenmiyordu. Eski teslimler son kaydedilen hizmet gününe (yoksa teslim anının gününe) yazılır, satır yeniden "bekliyor" olur.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MariaDB DDL'i geri almaz: yarıda kalan göç yeniden çalıştırılınca yapılmış adım atlanır
        $table = 'pms_reservation_amenity_deliveries';
        if (! Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('reservation_amenity_id');
                $t->date('service_date');
                $t->unsignedBigInteger('delivered_by')->nullable();
                $t->timestamp('delivered_at')->nullable();
            });
        }
        $foreign = array_column(Schema::getForeignKeys($table), 'columns');
        if (! in_array(['reservation_amenity_id'], $foreign, true)) {
            Schema::table($table, fn (Blueprint $t) => $t->foreign('reservation_amenity_id', 'pms_res_amenity_deliv_fk')->references('id')->on('pms_reservation_amenities')->cascadeOnDelete());
        }
        if (! in_array(['delivered_by'], $foreign, true)) {
            Schema::table($table, fn (Blueprint $t) => $t->foreign('delivered_by', 'pms_res_amenity_deliv_user_fk')->references('id')->on('pms_users')->nullOnDelete());
        }
        if (! Schema::hasIndex($table, 'pms_res_amenity_deliv_unique')) {
            Schema::table($table, fn (Blueprint $t) => $t->unique(['reservation_amenity_id', 'service_date'], 'pms_res_amenity_deliv_unique'));
        }
        DB::table('pms_reservation_amenities')->where('cycle', 'daily')->where('status', 'delivered')->orderBy('id')->each(function ($row) {
            $posted = DB::table('pms_reservation_amenity_postings')->where('reservation_amenity_id', $row->id)->max('service_date');
            $date = max(substr((string) $row->deliver_date, 0, 10), substr((string) ($posted ?? $row->delivered_at ?? $row->updated_at ?? $row->deliver_date), 0, 10));
            DB::table('pms_reservation_amenity_deliveries')->insertOrIgnore(['reservation_amenity_id' => $row->id, 'service_date' => $date,
                'delivered_by' => $row->delivered_by, 'delivered_at' => $row->delivered_at]);
        });
        DB::table('pms_reservation_amenities')->where('cycle', 'daily')->where('status', 'delivered')
            ->update(['status' => 'pending', 'delivered_by' => null, 'delivered_at' => null]);
    }

    public function down(): void
    {
        DB::table('pms_reservation_amenity_deliveries')->orderBy('service_date')->orderBy('id')->each(fn ($d) => DB::table('pms_reservation_amenities')
            ->where('id', $d->reservation_amenity_id)->where('status', 'pending')
            ->update(['status' => 'delivered', 'delivered_by' => $d->delivered_by, 'delivered_at' => $d->delivered_at]));
        Schema::dropIfExists('pms_reservation_amenity_deliveries');
    }
};
