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
        Schema::create('pms_reservation_amenity_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_amenity_id')->constrained('pms_reservation_amenities', 'id', 'pms_res_amenity_deliv_fk')->cascadeOnDelete();
            $table->date('service_date');
            $table->foreignId('delivered_by')->nullable()->constrained('pms_users', 'id', 'pms_res_amenity_deliv_user_fk')->nullOnDelete();
            $table->timestamp('delivered_at')->nullable();
            $table->unique(['reservation_amenity_id', 'service_date'], 'pms_res_amenity_deliv_unique');
        });
        DB::table('pms_reservation_amenities')->where('cycle', 'daily')->where('status', 'delivered')->orderBy('id')->each(function ($row) {
            $posted = DB::table('pms_reservation_amenity_postings')->where('reservation_amenity_id', $row->id)->max('service_date');
            $date = max(substr((string) $row->deliver_date, 0, 10), substr((string) ($posted ?? $row->delivered_at ?? $row->updated_at ?? $row->deliver_date), 0, 10));
            DB::table('pms_reservation_amenity_deliveries')->insert(['reservation_amenity_id' => $row->id, 'service_date' => $date,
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
