<?php

namespace Tests\Feature\Domain;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/** Paket B küçük düzeltmeler: eksik çeviri anahtarları, dizinler, Simphony dinleyici sınırları. */
class SmallFixesBTest extends DomainTestCase
{
    public function test_missing_translation_keys_exist(): void   // HATA-70
    {
        foreach (['en', 'tr'] as $locale) {
            app()->setLocale($locale);
            foreach (['pms.pbx.states.suppressed', 'pms.codes.values.credit_bill'] as $key) {
                $this->assertNotSame($key, __($key), "$locale: $key");
            }
        }
    }

    public function test_reservation_business_date_indexes(): void   // EKSIK-74
    {
        $this->assertTrue(Schema::hasIndex('pms_reservations', 'pms_res_checkin_bd_idx'));
        $this->assertTrue(Schema::hasIndex('pms_reservations', 'pms_res_checkout_bd_idx'));
    }

    public function test_simphony_listener_has_restart_limits(): void   // EKSIK-75
    {
        $definition = Artisan::all()['pms:simphony-listen']->getDefinition();
        $this->assertSame('0', $definition->getOption('max-messages')->getDefault());
        $this->assertSame('128', $definition->getOption('max-memory')->getDefault());
        $this->assertStringContainsString('Restart=always', file_get_contents(base_path('scripts/rs-pms-simphony.service')));
    }
}
