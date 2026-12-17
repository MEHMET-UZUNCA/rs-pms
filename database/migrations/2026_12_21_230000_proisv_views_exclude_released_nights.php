<?php

use App\Support\Database\ProisvViews;
use Illuminate\Database\Migrations\Migration;

/**
 * HATA-102 / Suite8 uyumu: pro_isv_reservationinfo gece satırlarında gece durumu sütunu yok; tüketiciler RESERVATIONSTATUS'a bakarak
 * sayar. Etkin rezervasyonda kısaltmayla geri alınan (cancelled) geceler görünümden çıkarılır (iptal / no-show rezervasyonun
 * gecelerine dokunulmaz). down() eski tanımı kurar.
 */
return new class extends Migration
{
    public function up(): void
    {
        ProisvViews::$excludeReleasedNights = true;
        (new ProisvViews)->create();
    }

    public function down(): void
    {
        ProisvViews::$excludeReleasedNights = false;
        try {
            (new ProisvViews)->create();
        } finally {
            ProisvViews::$excludeReleasedNights = true;
        }
    }
};
