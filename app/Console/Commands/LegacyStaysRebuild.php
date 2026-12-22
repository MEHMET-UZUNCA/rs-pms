<?php

namespace App\Console\Commands;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\LegacyStays;
use Illuminate\Console\Command;

/**
 * Fidelio geçmiş konaklamalarını (pms_legacy_stays) var olan ham kayıtlardan kurar: Fidelio'ya bağlanmaz, yeniden okuma gerekmez.
 * Bu sürümden önce aktarılmış geçmiş / çıkmış / no-show / iptal rezervasyonlar için bir kez çalıştırılır; yeniden çalıştırmak güvenli
 * (satır güncellenir; RS PMS'te rezervasyonu olan ya da profili anonim olan kaydın satırı silinir).
 */
class LegacyStaysRebuild extends Command
{
    protected $signature = 'pms:legacy-stays {--property=RCK}';

    protected $description = 'Fidelio geçmiş konaklamalarını ham kayıtlardan kurar (Fidelio\'dan okumadan)';

    public function handle(): int
    {
        $property = Property::query()->where('code', $this->option('property'))->firstOrFail();
        $out = LegacyStays::rebuild($property->id);
        $this->info(__('pms.legacy_stays.rebuilt', $out));

        return self::SUCCESS;
    }
}
