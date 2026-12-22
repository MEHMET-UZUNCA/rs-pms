<?php

namespace App\Domain\Reservations\Support;

use Illuminate\Support\Facades\DB;

/**
 * Yalnız rezervasyon satırı kilidi: oda ya da oda tipi değiştirmeyen yollar (folyo kaydı, fatura, sabit ücret, paket) için hafif biçim.
 * Tek kilit sırası: rezervasyon(lar) → oda → oda tipi → vardiya → folyo → otel satırı. Rezervasyona yabancı anahtarla bağlı satır yazmak
 * rezervasyonda paylaşımlı kilit ister; önce folyo kilitlenirse çıkışla (rezervasyon → folyo) birbirini bekler (deadlock).
 * Oda / gece / müsaitlik değişecekse ReservationService::lockForWrite kullanılır.
 */
final class ReservationLock
{
    /** @param  iterable<int|string|null>  $ids  işlem (transaction) içinde çağrılır; id sırasıyla kilitler */
    public static function rows(iterable $ids): void
    {
        foreach (collect($ids)->filter()->map(fn ($id) => (int) $id)->unique()->sort() as $id) {
            DB::table('pms_reservations')->where('id', $id)->lockForUpdate()->value('id');
        }
    }
}
