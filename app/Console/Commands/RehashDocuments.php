<?php

namespace App\Console\Commands;

use App\Domain\Profiles\Services\ProfileService;
use Illuminate\Console\Command;

/** Güvenlik G-4: kimlik / pasaport numarası arama özetlerini (HMAC, APP_KEY) yeniden hesaplar — APP_KEY değiştiyse çalıştırılır. */
class RehashDocuments extends Command
{
    protected $signature = 'pms:rehash-documents';

    protected $description = 'Kimlik belgesi arama özetlerini şimdiki APP_KEY ile yeniden hesaplar';

    public function handle(): int
    {
        $r = ProfileService::rehashDocuments();
        $this->info("Belge özetleri: {$r['updated']} güncellendi, {$r['failed']} çözülemedi.");

        return $r['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
