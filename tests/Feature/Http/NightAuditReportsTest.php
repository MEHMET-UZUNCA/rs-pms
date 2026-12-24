<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\CreditLimitService;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Gece kapanışı raporları (SORU-18 A serisi): no-show listesi, kalan geliş / çıkış, Room & Rate Check, kapanış paketi. */
class NightAuditReportsTest extends DomainTestCase
{
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; bugün gelmesi gereken 4 rezervasyon henüz gelmedi
        $this->manager = User::create(['username' => 'MUDUR', 'name' => 'Müdür', 'email' => 'mudur@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->manager->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    /** Bütün kontroller "devam" cevabıyla gece kapanışı; kapanan günün paketi döner. */
    private function audit(): array
    {
        $bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
        $codes = array_keys(NightAuditAnswers::get($this->property));
        NightAuditAnswers::save($this->property, array_fill_keys($codes, 'continue'), null);
        app(NightAuditService::class)->run($this->property, $this->manager->id, array_fill_keys($codes, 'test'));

        return json_decode((string) DB::table('pms_night_audit_runs')->where('business_date', $bd)->value('report_pack'), true);
    }

    public function test_no_show_report_live_and_in_night_audit_pack(): void
    {
        $expected = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('r.property_id', $this->property)
            ->whereIn('r.status', ['confirmed', 'tentative'])->where('r.arrival_date', '2026-12-01')->pluck('p.display_name')->sort()->values()->all();
        $this->assertNotEmpty($expected);

        $pack = $this->audit();
        $rows = $pack['reports']['no_shows']['rows'];
        $this->assertSame($expected, collect($rows)->pluck('guest')->sort()->values()->all());
        $this->assertSame(count($expected), $pack['reports']['no_shows']['totals']['guest']);
        $this->assertNotEmpty($rows[0]['res_type']);

        // canlı rapor: tarih süzgeciyle aynı liste; başka günde boş
        $html = $this->actingAs($this->manager)->get('/reports?r=no_shows&show=1&from=01.12.2026')->assertOk()->getContent();
        foreach ($expected as $guest) {
            $this->assertStringContainsString(e($guest), $html);
        }
        $csv = $this->actingAs($this->manager)->get('/reports?r=no_shows&format=csv&from=30.11.2026')->assertOk()->streamedContent();
        $this->assertStringNotContainsString($expected[0], $csv);
        // arşivden kapanan günün haliyle açılır
        $this->actingAs($this->manager)->get('/reports?r=no_shows&archive=01.12.2026')->assertOk()->assertSee('data-archive-banner', false)->assertSee(e($expected[0]), false);
    }

    public function test_pending_arrivals_and_departures_are_frozen_at_close(): void
    {
        $live = $this->actingAs($this->manager)->get('/reports?r=pending_movements&show=1&from=01.12.2026')->assertOk()->getContent();
        foreach (['Cohen, David', 'Smith, John', 'Petrov, Sergei'] as $guest) {
            $this->assertStringContainsString($guest, $live);
        }

        $pack = $this->audit();
        $rows = collect($pack['reports']['pending_movements']['rows']);
        // kontroller geçtiği anki hali: gelmeyenler hâlâ "geliş" (no-show adımından önce), çıkmayanlar "çıkış"
        $this->assertContains('Petrov, Sergei', $rows->where('kind', 'Arrival')->pluck('guest')->all());
        $this->assertEqualsCanonicalizing(['Cohen, David', 'Smith, John'], $rows->where('kind', 'Departure')->pluck('guest')->all());
        $this->assertNotSame(__('pms.res.statuses.no_show'), $rows->firstWhere('guest', 'Petrov, Sergei')['status']);
        $this->assertSame('no_show', DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Petrov')->value('r.status'));

        // sonradan yapılan değişiklik arşivi değiştirmez
        DB::table('pms_profiles')->where('last_name', 'Petrov')->update(['display_name' => 'Değişti, Ad']);
        $this->actingAs($this->manager)->get('/reports?r=pending_movements&archive=01.12.2026')->assertOk()
            ->assertSee('data-archive-banner', false)->assertSee('Petrov, Sergei')->assertDontSee('Değişti, Ad');
    }

    public function test_in_house_day_use_is_a_pending_departure_and_blocks_audit_check(): void
    {
        // Suite8 "Departures not checked out": günübirlik misafir de çıkış yapmadan gün kapanmaz
        $id = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Yılmaz')->value('r.id');
        DB::table('pms_reservations')->where('id', $id)->update(['is_day_use' => true, 'arrival_date' => '2026-12-01', 'departure_date' => '2026-12-01']);

        $check = app(NightAuditService::class)->preview($this->property)['departures_pending'];
        $this->assertContains($id, $check['items']->pluck('id')->all());
        $this->actingAs($this->manager)->get('/reports?r=pending_movements&show=1&from=01.12.2026')->assertOk()->assertSee('Yılmaz, Ahmet');
    }

    public function test_daily_statistics_fill_walk_ins_cancellations_day_use_gross_and_blocks(): void
    {
        // L2: önceden hep 0 kalan sütunlar
        $byName = fn (string $last) => DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', $last)->value('r.id');
        DB::table('pms_reservations')->where('id', $byName('Ivanova'))->update(['is_walk_in' => true, 'check_in_business_date' => '2026-12-01']);
        DB::table('pms_reservations')->where('id', $byName('Müller'))->update(['is_day_use' => true, 'check_in_business_date' => '2026-12-01']);
        $future = Reservation::query()->where('property_id', $this->property)->where('status', 'confirmed')->where('arrival_date', '>', '2026-12-01')->firstOrFail();
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id')
            ?? DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'cancellation', 'code' => 'CX', 'name' => 'İptal']);
        app(ReservationService::class)->cancel($future, (int) $reason, $this->manager->id);

        $this->audit();
        $s = DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'total')->first();
        $cancelled = DB::table('pms_reservation_status_logs')->where('to_status', 'cancelled')->where('business_date', '2026-12-01')->distinct()->count('reservation_id');
        $this->assertGreaterThanOrEqual(1, $cancelled);   // demo verisindeki o günün iptalleri + bu iptal
        $this->assertSame([1, 1, $cancelled], [(int) $s->walk_ins, (int) $s->rooms_day_use, (int) $s->cancellations]);
        $this->assertGreaterThan(0, (float) $s->room_revenue_gross);
        $this->assertGreaterThanOrEqual((float) $s->room_revenue, (float) $s->room_revenue_gross);   // brüt = net + vergi
        $this->assertGreaterThanOrEqual((float) $s->total_revenue, (float) $s->total_revenue_gross);
        $this->assertSame($cancelled, (int) DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'room_type')->sum('cancellations'));
        $inv = DB::table('pms_inventory_daily')->where('property_id', $this->property)->where('date', '2026-12-01');   // blok kalanları müsaitlikten (kapanışta yeniden kurulur)
        $this->assertSame([(int) (clone $inv)->sum('block_remaining_definite'), (int) (clone $inv)->sum('block_remaining_tentative'), (int) (clone $inv)->sum('sold_tentative')],
            [(int) $s->blocks_definite, (int) $s->blocks_tentative, (int) $s->rooms_sold_tentative]);
    }

    public function test_room_and_rate_check_lists_zero_manual_and_comp_nights(): void
    {
        $night = fn (string $last) => DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', $last)->where('n.stay_date', '2026-12-01')->value('n.id');
        DB::table('pms_reservation_nights')->where('stay_date', '2026-12-01')->update(['is_overridden' => false]);   // örnek veride fiyatlar elle girilmiş
        DB::table('pms_reservation_nights')->where('id', $night('Yılmaz'))->update(['amount' => 0]);
        DB::table('pms_reservation_nights')->where('id', $night('Müller'))->update(['is_overridden' => true]);
        DB::table('pms_reservation_nights')->where('id', $night('Demir'))->update(['amount' => 0, 'is_house_use' => true]);

        $html = $this->actingAs($this->manager)->get('/reports?r=room_rate_check&show=1&from=01.12.2026')->assertOk()->getContent();
        $this->assertStringContainsString('rate 0', $html);
        $this->assertStringContainsString('manual rate', $html);
        $this->assertStringContainsString('house use', $html);

        $pack = $this->audit();
        $rows = collect($pack['reports']['room_rate_check']['rows'])->keyBy('guest');
        $this->assertSame('rate 0', $rows['Yılmaz, Ahmet']['check']);
        $this->assertSame('manual rate', $rows['Müller, Thomas']['check']);
        $this->assertSame('house use', $rows['Demir, Ayşe']['check']);   // HU: fiyat 0 sayılmaz
        // sorunsuz geceler listelenmez; SORU-31: amir onayıyla bir gece uzatılan çıkışı yapılmamış misafirlerin (Cohen, Smith) yeni gecesi
        // sabit (elle) fiyatla uzadığından listelenir
        $this->assertSame('manual rate', $rows['Smith, John']['check']);
        $this->assertSame(['Cohen, David', 'Demir, Ayşe', 'Müller, Thomas', 'Smith, John', 'Yılmaz, Ahmet'], $rows->keys()->sort()->values()->all());
    }

    public function test_pack_holds_next_day_arrivals_departures_cancellations_and_room_snapshots(): void
    {
        $future = DB::table('pms_reservations')->where('property_id', $this->property)->where('status', 'confirmed')->where('arrival_date', '>', '2026-12-01')->orderBy('arrival_date')->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(2, $future->count());
        DB::table('pms_reservations')->where('id', $future[0]->id)->update(['arrival_date' => '2026-12-02']);   // yarın gelecek biri olsun
        $tomorrow = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('r.property_id', $this->property)
            ->whereIn('r.status', ['confirmed', 'tentative', 'waitlist'])->where('r.arrival_date', '2026-12-02')->pluck('p.display_name')->sort()->values()->all();
        $this->assertNotEmpty($tomorrow);
        $cancelled = $future[1];
        DB::table('pms_reservations')->where('id', $cancelled->id)->update(['status' => 'cancelled', 'cancelled_at' => '2026-12-01 15:00:00']);
        $free = DB::table('pms_rooms')->where('property_id', $this->property)->where('fo_status', 'vacant')->whereNull('current_reservation_id')->orderBy('number')->first();
        DB::table('pms_reservations')->whereIn('profile_id', DB::table('pms_profiles')->where('last_name', 'Petrov')->pluck('id'))->update(['room_id' => $free->id]);

        $pack = $this->audit();
        foreach (['arrivals', 'departures', 'cancellations', 'discrepant_rooms', 'room_status'] as $key) {
            $this->assertArrayHasKey($key, $pack['reports']);
        }
        // yarının geliş listesi (Suite8 kapanış paketi), rapor tarihi ertesi gün
        $this->assertSame('2026-12-02', $pack['reports']['arrivals']['report_date']);
        $this->assertSame($tomorrow, collect($pack['reports']['arrivals']['rows'])->pluck('guest')->sort()->values()->all());
        $this->assertArrayNotHasKey('report_date', $pack['reports']['departures']);
        $this->assertContains($cancelled->confirmation_number, collect($pack['reports']['cancellations']['rows'])->pluck('confirmation')->all());
        // oda durumu kontroller anındaki haliyle: no-show adımından önce Petrov'un odası hâlâ "geliş"
        $this->assertStringContainsString('Arrival', collect($pack['reports']['room_status']['rows'])->firstWhere('room', $free->number)['movement']);

        $this->actingAs($this->manager)->get('/reports?r=arrivals&archive=01.12.2026')->assertOk()
            ->assertSee('data-report-date', false)->assertSee('02.12.2026')->assertSee(e($tomorrow[0]), false);
        $this->actingAs($this->manager)->get('/reports?r=room_status&archive=01.12.2026')->assertOk()->assertDontSee('data-report-date', false);
    }

    public function test_credit_limit_report_uses_credit_limit_service(): void
    {
        $yilmaz = DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Yılmaz')->where('r.status', 'in_house')->value('r.id');
        DB::table('pms_reservations')->where('id', $yilmaz)->update(['credit_limit' => 1]);   // oda ücreti yazılınca aşar

        $pack = $this->audit();
        $report = $pack['reports']['credit_limit'];
        $expected = app(CreditLimitService::class)->overLimit($this->property);
        $this->assertSame($expected->pluck('folio_number')->all(), collect($report['rows'])->pluck('folio')->all());
        $row = collect($report['rows'])->firstWhere('guest', 'Yılmaz, Ahmet');
        $this->assertNotNull($row);
        $this->assertSame('Reservation', $row['source']);
        $this->assertEqualsWithDelta($row['balance'] - 1, $row['over_limit'], 0.01);
        $this->assertGreaterThan(0, $row['over_limit']);

        $this->actingAs($this->manager)->get('/reports?r=credit_limit&show=1')->assertOk()->assertSee('Yılmaz, Ahmet')->assertSee('Credit Limit Report');
        $this->actingAs($this->manager)->get('/reports?r=credit_limit&archive=01.12.2026')->assertOk()->assertSee('data-archive-banner', false)->assertSee('Yılmaz, Ahmet');
    }

    /** Petrov'a (01.12 gelişli) no-show kuralı olan iptal politikası. */
    private function noShowPolicy(): int
    {
        $this->actingAs($this->manager)->post('/settings/policies/cancellation', ['code' => 'NSP', 'name' => 'No-show 1 gece'])->assertSessionHas('status');
        $id = (int) DB::table('pms_cancellation_policies')->where('property_id', $this->property)->where('code', 'NSP')->value('id');
        $this->actingAs($this->manager)->post("/settings/policies/cancellation/{$id}/rules", ['days_before_arrival' => 0, 'penalty_type' => 'nights', 'penalty_value' => '1',
            'applies_to_no_show' => 1])->assertSessionHas('status');
        $res = (int) DB::table('pms_reservations as r')->join('pms_profiles as p', 'p.id', '=', 'r.profile_id')->where('p.last_name', 'Petrov')->value('r.id');
        DB::table('pms_reservations')->where('id', $res)->update(['cancellation_policy_id' => $id]);

        return $res;
    }

    private function penalties(int $reservationId): Collection
    {
        return DB::table('pms_postings as po')->join('pms_folios as f', 'f.id', '=', 'po.folio_id')->where('f.reservation_id', $reservationId)
            ->where('po.source', 'no_show_penalty')->get(['po.amount', 'po.posted_by']);
    }

    public function test_night_audit_posts_no_show_penalty_once_and_report_shows_it(): void
    {
        // Policies 6 → No show = Automatic (otelin ayarı Do nothing; ayrı testte)
        GlobalSettings::save($this->property, 'policies', ['no_show_action' => 'automatic', 'no_show_text' => ''], null);
        $petrov = $this->noShowPolicy();
        $first = (float) DB::table('pms_reservation_nights')->where('reservation_id', $petrov)->orderBy('stay_date')->value('amount');
        $this->assertGreaterThan(0, $first);

        $pack = $this->audit();
        $posted = $this->penalties($petrov);
        $this->assertCount(1, $posted);
        $this->assertEqualsWithDelta($first, (float) $posted[0]->amount, 0.01);
        $this->assertSame($this->manager->id, (int) $posted[0]->posted_by);   // kapanışı yapan
        $step = json_decode((string) DB::table('pms_night_audit_steps')->where('code', 'no_shows')->value('result'), true);
        $this->assertSame(1, $step['penalties']);

        $row = collect($pack['reports']['no_shows']['rows'])->firstWhere('guest', 'Petrov, Sergei');
        $this->assertEqualsWithDelta($first, $row['penalty'], 0.01);
        $this->assertEqualsWithDelta($first, $pack['reports']['no_shows']['totals']['penalty'], 0.01);
        $this->assertSame(0.0, (float) collect($pack['reports']['no_shows']['rows'])->where('guest', '!=', 'Petrov, Sergei')->sum('penalty'));

        // no-show adımı yeniden çalışırsa (yarıda kalıp devam eden kapanış) çift ceza yazılmaz
        $service = app(NightAuditService::class);
        $step = (new \ReflectionMethod($service, 'noShows'))->invoke($service, Property::query()->find($this->property), '2026-12-01', $this->manager->id);
        $this->assertSame(0, $step['penalties']);
        $this->assertCount(1, $this->penalties($petrov));
    }

    public function test_no_show_penalty_only_for_guaranteed_types_unless_setting_on(): void
    {
        // SORU-22 Varsayılan (Suite8): ceza yalnız garantili rezervasyon tipine
        GlobalSettings::save($this->property, 'policies', ['no_show_action' => 'automatic'], null);
        $petrov = $this->noShowPolicy();
        $type = DB::table('pms_reservation_types')->where('property_id', $this->property)->where('is_guaranteed', false)->value('id')
            ?? DB::table('pms_reservation_types')->insertGetId(['property_id' => $this->property, 'code' => 'NG', 'name' => 'Garantisiz', 'is_guaranteed' => false]);
        DB::table('pms_reservations')->where('id', $petrov)->update(['reservation_type_id' => $type]);
        $this->assertFalse((bool) GlobalSettings::value($this->property, 'billing', 'no_show_penalty_non_guaranteed'));
        $service = app(NightAuditService::class);
        $noShows = fn () => (new \ReflectionMethod($service, 'noShows'))->invoke($service, Property::query()->find($this->property), '2026-12-01', $this->manager->id);

        $step = $noShows();
        $this->assertSame(0, $step['penalties']);
        $this->assertGreaterThanOrEqual(1, $step['penalty_not_guaranteed']);
        $this->assertCount(0, $this->penalties($petrov));

        GlobalSettings::save($this->property, 'billing', ['no_show_penalty_non_guaranteed' => true], null);
        $this->assertSame(1, $noShows()['penalties']);
        $this->assertCount(1, $this->penalties($petrov));
    }

    /** Policies 6 → No show: otelin ayarı Do nothing (gece kapanışı ceza yazmaz); Automatic'te yazar, kayıt metni ayardan ("No Show amount"). */
    public function test_no_show_penalty_setting_off_and_earlier_no_show_is_covered(): void
    {
        $petrov = $this->noShowPolicy();
        $service = app(NightAuditService::class);
        $noShows = fn () => (new \ReflectionMethod($service, 'noShows'))->invoke($service, Property::query()->find($this->property), '2026-12-01', $this->manager->id);

        $this->assertSame('none', GlobalSettings::value($this->property, 'policies', 'no_show_action'));   // otelin Fidelio ayarı: Do nothing
        $this->assertSame(0, $noShows()['penalties']);
        $this->assertSame('no_show', DB::table('pms_reservations')->where('id', $petrov)->value('status'));
        $this->assertCount(0, $this->penalties($petrov));

        // Automatic: önceki çalışmada no-show'a çevrilmiş ama cezası yazılmamış rezervasyon da kapsanır; metin "No Show amount"
        GlobalSettings::save($this->property, 'policies', ['no_show_action' => 'automatic'], null);
        $this->assertSame(1, $noShows()['penalties']);
        $this->assertCount(1, $this->penalties($petrov));
        $this->assertSame('No Show amount', DB::table('pms_postings')->where('source', 'no_show_penalty')->value('description'));
    }
}
