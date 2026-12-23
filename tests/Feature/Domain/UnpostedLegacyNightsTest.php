<?php

namespace Tests\Feature\Domain;

use App\Domain\NightAudit\Services\NightAuditService;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * SORU-46: Fidelio'dan gelen rezervasyonun geçişten (RS PMS'in ilk kendi günü) önceki geceleri gece kapanışındaki "ücreti yazılmamış gece"
 * uyarısına girmez (Fidelio yazdı, bakiye 879 ile devredildi); kaç gecenin bu nedenle atlandığı uyarıda görünür. RS PMS'in kendi
 * rezervasyonları ve geçişten sonraki geceler eskisi gibi uyarılır. Veriler uydurmadır.
 */
class UnpostedLegacyNightsTest extends DomainTestCase
{
    public function test_fidelio_nights_before_the_first_own_day_are_skipped_and_counted(): void
    {
        $type = $this->roomType('ZDB', 4);
        $rate = $this->rateCode('ZBAR');
        $fidelio = $this->reservation($type, $rate, '2026-11-27', 6, 'in_house');
        $own = $this->reservation($type, $rate, '2026-11-28', 5, 'in_house');
        DB::table('pms_reservations')->where('id', $fidelio)->update(['legacy_system' => 'fidelio', 'legacy_id' => '9401']);
        foreach (['2026-11-27', '2026-11-28', '2026-11-29', '2026-11-30'] as $day) {
            DB::table('pms_business_dates')->updateOrInsert(['property_id' => $this->property, 'business_date' => $day], ['status' => 'closed']);
        }
        // RS PMS'in ilk kendi günü 29.11 (ilk gece kapanışı)
        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => '2026-11-29', 'status' => 'completed']);

        $check = app(NightAuditService::class)->preview($this->property)['unposted_nights'];
        $nights = $check['items']->mapWithKeys(fn ($r) => [$r->id => $r->nightRows->map(fn ($n) => $n->stay_date->toDateString())->sort()->values()->all()])->all();
        $this->assertSame([$fidelio => ['2026-11-29', '2026-11-30'], $own => ['2026-11-28', '2026-11-29', '2026-11-30']], $nights,
            'Fidelio rezervasyonunun 27–28.11 geceleri atlanır; RS PMS rezervasyonu ve geçişten sonraki geceler uyarılır');
        $this->assertSame(2, $check['skipped']);

        $user = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->withoutVite();
        $this->actingAs($user)->get(route('night-audit.index'))->assertOk()->assertSee('data-unposted-skipped="2"', false)
            ->assertSee('2 Fidelio nights before the cutover');

        // Yalnız atlanan geceler kaldıysa uyarı boş, sayı yine görünür
        DB::table('pms_reservation_nights')->where('reservation_id', $own)->update(['status' => 'posted']);
        DB::table('pms_reservation_nights')->where('reservation_id', $fidelio)->where('stay_date', '>=', '2026-11-29')->update(['status' => 'posted']);
        $check = app(NightAuditService::class)->preview($this->property)['unposted_nights'];
        $this->assertSame([0, 2], [$check['items']->count(), $check['skipped']]);
    }
}
