<?php

namespace Tests\Feature\Domain;

use App\Support\GlobalSettings;
use Illuminate\Support\Facades\DB;

/** Performans: GlobalSettings::remember kapsamında grup bir kez okunur; kapsam içindeki save() belleği tazeler, kapsam dışında bellek yok. */
class GlobalSettingsMemoTest extends DomainTestCase
{
    public function test_group_is_read_once_inside_remember_and_save_refreshes_it(): void
    {
        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'pms_settings') && str_starts_with(strtolower($q->sql), 'select')) {
                $queries++;
            }
        });
        GlobalSettings::remember(function () use (&$queries) {
            for ($i = 0; $i < 5; $i++) {
                $this->assertFalse(GlobalSettings::value($this->property, 'night_audit', 'post_zero_room_charges'));
            }
            $this->assertSame(1, $queries);
            GlobalSettings::save($this->property, 'night_audit', ['post_zero_room_charges' => true], null);
            $this->assertTrue(GlobalSettings::value($this->property, 'night_audit', 'post_zero_room_charges'));
        });
        // kapsam dışında: veritabanından (doğrudan yazılan değer görünür)
        DB::table('pms_settings')->where('property_id', $this->property)->where('key', 'global.night_audit')
            ->update(['value' => json_encode(['post_zero_room_charges' => false])]);
        $this->assertFalse(GlobalSettings::value($this->property, 'night_audit', 'post_zero_room_charges'));
    }
}
