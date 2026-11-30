<?php

namespace App\Console\Commands;

use App\Domain\Profiles\Services\BirthdayService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Doğum günü istekleri (Fidelio otomatik trace BIR): her sabah, konaklaması sırasında doğum günü olan misafirler için. */
class BirthdayTraces extends Command
{
    protected $signature = 'pms:birthday-traces';

    protected $description = 'Konaklaması sırasında doğum günü olan misafirler için resepsiyon isteği açar';

    public function handle(BirthdayService $birthdays): int
    {
        foreach (DB::table('pms_properties')->pluck('id') as $propertyId) {
            $this->info("Tesis {$propertyId}: ".$birthdays->createTraces((int) $propertyId).' istek');
        }

        return self::SUCCESS;
    }
}
