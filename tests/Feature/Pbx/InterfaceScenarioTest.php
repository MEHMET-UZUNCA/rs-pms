<?php

namespace Tests\Feature\Pbx;

use App\Domain\Core\Models\Property;
use App\Domain\Inventory\Models\Room;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Tester senaryoları: ön büro işlemlerinin santral / TV arayüzüne uçtan uca yansıması (Suite8 / IFC8 davranışı).
 * Örnek veri: oda 1102 Yılmaz içeride.
 */
class InterfaceScenarioTest extends DomainTestCase
{
    private object $pbx;

    private object $tv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->whereIn('kind', ['pbx', 'tv'])->update(['is_active' => true]);
        $this->pbx = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->first();
        $this->tv = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'tv')->first();
        DB::table('pms_pbx_messages')->delete();
    }

    /** @return list<string> */
    private function out(object $interface, ?string $status = null): array
    {
        return DB::table('pms_pbx_messages')->where('pbx_interface_id', $interface->id)->where('direction', 'out')
            ->when($status, fn ($q) => $q->where('status', $status))->orderBy('id')->pluck('payload')->all();
    }

    private function guest(): Reservation
    {
        return Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->where('status', 'in_house')->firstOrFail();
    }

    private function svc(): ReservationService
    {
        return app(ReservationService::class);
    }

    /** Çıkış için bakiyeleri sıfırla (test kısayolu: ödeme yerine kayıtlar silinir). */
    private function settle(Reservation ...$rs): void
    {
        foreach ($rs as $r) {
            $ids = DB::table('pms_folios')->where('reservation_id', $r->id)->pluck('id');
            DB::table('pms_folios')->whereIn('id', $ids)->update(['balance' => 0]);
        }
    }

    private function checkOut(Reservation $r): void
    {
        $this->settle($r);
        $this->svc()->checkOut($r->fresh());
    }

    /** İkinci misafir aynı odaya paylaşımla girer. */
    private function sharer(Reservation $main): Reservation
    {
        $partner = $main->replicate(['confirmation_number', 'share_group_id', 'status', 'checked_in_at', 'checked_in_by', 'check_in_business_date']);
        $partner->confirmation_number = 'QA'.random_int(10000, 99999);
        $partner->status = 'confirmed';
        $partner->arrival_date = Property::query()->findOrFail($this->property)->current_business_date;
        $partner->save();
        $this->svc()->share($main->fresh(), $partner);
        $partner = $partner->fresh();
        $this->assertSame((int) $main->room_id, (int) $partner->room_id);
        $this->svc()->checkIn($partner);

        return $partner->fresh();
    }

    public function test_tv_gets_guest_in_and_out_too(): void
    {
        $r = $this->guest();
        $this->checkOut($r);
        $tv = $this->out($this->tv);
        $this->assertNotEmpty($tv, 'TV arayüzüne check-out gitmedi');
        $this->assertMatchesRegularExpression('/^GO\|RN1102\|/', end($tv));
        foreach ($tv as $m) {
            $this->assertStringNotContainsString('CS', explode('|', $m)[0] === 'RE' ? $m : '', 'TV\'ye santral hat yetkisi (CS) gitmemeli');
        }
    }

    public function test_share_partner_checkout_keeps_the_line_open_for_the_one_still_in_house(): void
    {
        $main = $this->guest();
        $partner = $this->sharer($main);
        DB::table('pms_pbx_messages')->delete();

        $this->checkOut($partner);
        $out = $this->out($this->pbx);
        // Suite8 / IFC8: paylaşımda biri çıkınca GO GS=Y gider, odadaki diğer misafirin hattı kapanmaz
        $this->assertNotEmpty(array_filter($out, fn ($m) => str_starts_with($m, 'GO|RN1102|') && str_contains($m, '|GSY|')), implode("\n", $out));
        $this->assertEmpty(array_filter($out, fn ($m) => str_starts_with($m, 'RE|RN1102|CS0')),
            "Paylaşımdaki diğer misafir içeride, oda hattı kapatıldı:\n".implode("\n", $out));
        $this->assertSame('in_house', $main->fresh()->status);
    }

    public function test_last_share_partner_checkout_closes_the_line(): void
    {
        $main = $this->guest();
        $partner = $this->sharer($main);
        $this->checkOut($partner);
        DB::table('pms_pbx_messages')->delete();
        $this->checkOut($main->fresh());
        $out = $this->out($this->pbx);
        $this->assertStringStartsWith('RE|RN1102|CS0', $out[0] ?? '');
    }

    public function test_room_move_through_service_goes_to_both_interfaces(): void
    {
        $r = $this->guest();
        // Boş oda (HATA-46: dolu odaya taşıma reddedilir; demo verisinde 1103 dolu olabilir)
        $new = Room::where('property_id', $this->property)->where('room_type_id', $r->room_type_id)->where('fo_status', 'vacant')->whereNull('current_reservation_id')
            ->where('is_active', true)->where('id', '<>', $r->room_id)
            ->whereNotIn('id', DB::table('pms_reservation_nights')->where('stay_date', '>=', Property::query()->findOrFail($this->property)->current_business_date)
                ->whereNotNull('room_id')->pluck('room_id'))->orderBy('number')->firstOrFail();
        $this->svc()->assignRoom($r, $new);
        $pbx = $this->out($this->pbx);
        $this->assertMatchesRegularExpression('/^GC\|RN'.$new->number.'\|.*\|RO1102\|/', $pbx[0] ?? '');
        $this->assertStringStartsWith('RE|RN'.$new->number.'|CS3', $pbx[1] ?? '');
        $this->assertStringStartsWith('RE|RN1102|CS0', $pbx[2] ?? '');
        $this->assertMatchesRegularExpression('/^GC\|RN'.$new->number.'\|.*\|RO1102\|/', $this->out($this->tv)[0] ?? '');
    }

    public function test_guest_name_change_while_in_house_sends_gc(): void
    {
        $r = $this->guest();
        $r->profile->update(['last_name' => 'Yıldız', 'display_name' => 'Yıldız, Ahmet']);
        $out = $this->out($this->pbx);
        $this->assertNotEmpty($out);
        $this->assertMatchesRegularExpression('/^GC\|RN1102\|.*GNYILDIZ/', $out[0]);
    }

    public function test_parallel_period_suppresses_everything_and_resync_after_cutover_sends(): void
    {
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        MigrationSettings::forget($this->property);
        $r = $this->guest();
        $this->checkOut($r);
        $this->assertSame([], $this->out($this->pbx, 'pending'));
        $this->assertSame([], $this->out($this->tv, 'pending'));
        $this->assertNotEmpty($this->out($this->pbx, 'suppressed'));

        MigrationSettings::for($this->property)->update(['mode' => 'done'], null);
        MigrationSettings::forget($this->property);
        app(PbxService::class)->resync($this->pbx);
        $pending = $this->out($this->pbx, 'pending');
        $this->assertStringStartsWith('DS|', $pending[0]);
        $this->assertNotEmpty(array_filter($pending, fn ($m) => str_starts_with($m, 'GO|RN1102|')), 'resync: çıkan odanın GO\'su yok');
    }

    /** Paralel dönem: santral / TV ücreti RS PMS folyosuna yazılmaz (asıl folyo eski PMS'te); geçiş tamamlanınca yazılır. */
    public function test_parallel_period_does_not_post_call_charges_to_rs_folios(): void
    {
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        MigrationSettings::forget($this->property);
        $n = DB::table('pms_postings')->count();
        $call = fn (string $seq) => app(PbxService::class)->handle($this->pbx, new FiasRecord('PS', ['RN' => '1102', 'TA' => '500', 'DD' => '0212', 'DU' => '000100',
            'DA' => now()->format('ymd'), 'TI' => '101800', 'P#' => $seq]));
        $this->assertSame('NG', $call('904')[0]->get('AS'));
        $this->assertSame($n, DB::table('pms_postings')->count());
        $this->assertSame(['rejected', 'parallel_period'], [DB::table('pms_pbx_calls')->where('sequence', '904')->value('status'), DB::table('pms_pbx_calls')->where('sequence', '904')->value('reject_reason')]);

        MigrationSettings::for($this->property)->update(['mode' => 'done'], null);
        MigrationSettings::forget($this->property);
        $this->assertSame('OK', $call('905')[0]->get('AS'));
        $this->assertSame($n + 1, DB::table('pms_postings')->count());
    }

    public function test_call_after_checkout_is_rejected_and_not_posted(): void
    {
        $r = $this->guest();
        $this->checkOut($r);
        $n = DB::table('pms_postings')->count();
        $a = app(PbxService::class)->handle($this->pbx, new FiasRecord('PS', ['RN' => '1102', 'TA' => '500', 'DD' => '0212', 'DU' => '000100', 'DA' => now()->format('ymd'), 'TI' => '101500', 'P#' => '901']));
        $this->assertSame('UR', $a[0]->get('AS'));
        $this->assertSame($n, DB::table('pms_postings')->count());
    }

    public function test_call_for_guest_with_post_restriction_is_rejected(): void
    {
        $r = $this->guest();
        $r->update(['room_charges_allowed' => false]);
        $a = app(PbxService::class)->handle($this->pbx, new FiasRecord('PS', ['RN' => '1102', 'TA' => '500', 'DD' => '0212', 'DU' => '000100', 'DA' => now()->format('ymd'), 'TI' => '101600', 'P#' => '902']));
        $this->assertSame('NG', $a[0]->get('AS'));
    }

    public function test_call_charge_for_share_room_goes_to_one_folio_only(): void
    {
        $main = $this->guest();
        $partner = $this->sharer($main);
        $sum = fn () => (float) DB::table('pms_postings')->whereIn('folio_id', DB::table('pms_folios')->whereIn('reservation_id', [$main->id, $partner->id])->pluck('id'))->sum('amount');
        $before = $sum();
        $a = app(PbxService::class)->handle($this->pbx, new FiasRecord('PS', ['RN' => '1102', 'TA' => '700', 'DD' => '0212', 'DU' => '000100', 'DA' => now()->format('ymd'), 'TI' => '101700', 'P#' => '903']));
        $this->assertSame('OK', $a[0]->get('AS'));
        $this->assertEqualsWithDelta($before + 7, $sum(), 0.001);
    }

    public function test_check_in_today_then_undo_closes_line(): void
    {
        $main = $this->guest();
        $r = $main->replicate(['confirmation_number', 'share_group_id', 'status', 'checked_in_at', 'checked_in_by', 'check_in_business_date']);
        $r->confirmation_number = 'QA'.random_int(10000, 99999);
        $r->status = 'confirmed';
        $r->arrival_date = Property::query()->findOrFail($this->property)->current_business_date;
        $free = Room::where('property_id', $this->property)->where('room_type_id', $main->room_type_id)->where('fo_status', 'vacant')->whereNull('current_reservation_id')
            ->whereNotIn('id', Reservation::query()->whereIn('status', ['confirmed', 'in_house'])->whereNotNull('room_id')->where('arrival_date', '<=', $r->arrival_date)->where('departure_date', '>', $r->arrival_date)->pluck('room_id'))
            ->firstOrFail();
        $r->room_id = $free->id;
        $r->save();
        DB::table('pms_rooms')->where('id', $r->room_id)->update(['hk_status' => 'inspected']);
        $this->svc()->checkIn($r);
        $in = $this->out($this->pbx);
        $this->assertMatchesRegularExpression('/^GI\|RN'.$free->number.'\|/', $in[0] ?? '');
        $this->assertStringStartsWith('RE|RN'.$free->number.'|CS3', $in[1] ?? '');
        DB::table('pms_pbx_messages')->delete();
        $this->svc()->undoCheckIn($r->fresh());
        $out = $this->out($this->pbx);
        $this->assertStringStartsWith('RE|RN'.$free->number.'|CS0', $out[0] ?? '');
        $this->assertMatchesRegularExpression('/^GO\|RN'.$free->number.'\|/', $out[1] ?? '');
    }

    public function test_room_status_code_from_phone_for_vacant_room_and_unknown_room(): void
    {
        $pbx = app(PbxService::class);
        $pbx->handle($this->pbx, new FiasRecord('RE', ['RN' => '1103', 'RS' => '1']));
        $this->assertSame('dirty', DB::table('pms_rooms')->where('property_id', $this->property)->where('number', '1103')->value('hk_status'));
        $answer = $pbx->handle($this->pbx, new FiasRecord('RE', ['RN' => '99999', 'RS' => '1']));   // olmayan oda: hata vermeden geçmeli
        $this->assertIsArray($answer);
    }

    /** EKSIK-38: Reinstate Departed Guest — aynı iş günü, izinle; folyo açılır, oda dolu, santrale GI + RE CS3. */
    public function test_undo_check_out_same_day_reopens_folio_and_line(): void
    {
        $r = $this->guest();
        $this->checkOut($r);
        $this->assertSame('closed', DB::table('pms_folios')->where('reservation_id', $r->id)->orderBy('id')->value('status'));
        DB::table('pms_pbx_messages')->delete();
        $role = fn (string $code) => DB::table('pms_roles')->where('code', $code)->value('id');
        $user = function (string $name, string $code) use ($role) {
            $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
            DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => $role($code)]);

            return $u;
        };
        $foa = $user('QFOA', 'FOA');
        $fom = $user('QFOM', 'FOM');
        $this->actingAs($foa)->get('/reservations?f=departed')->assertOk()->assertDontSee('data-url-undo-checkout', false);
        $this->actingAs($fom)->get('/reservations?f=departed')->assertOk()->assertSee(route('reservations.undo-check-out', $r))->assertSee(__('pms.res.undo_check_out_short'));
        $this->actingAs($foa)->post("/reservations/{$r->id}/undo-check-out")->assertForbidden();

        $this->actingAs($fom)->post("/reservations/{$r->id}/undo-check-out")->assertSessionHas('status');
        $r->refresh();
        $this->assertSame(['in_house', null], [$r->status, $r->check_out_business_date]);
        $this->assertSame(0, DB::table('pms_folios')->where('reservation_id', $r->id)->where('status', 'closed')->count());
        $this->assertSame(['occupied', $r->id], array_values((array) DB::table('pms_rooms')->where('id', $r->room_id)->first(['fo_status', 'current_reservation_id'])));
        $out = $this->out($this->pbx);
        $this->assertMatchesRegularExpression('/^GI\|RN1102\|/', $out[0] ?? '', implode("\n", $out));
        $this->assertStringStartsWith('RE|RN1102|CS3', $out[1] ?? '');
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'check_out_undone')->exists());

        // Odaya başkası girdiyse geri alınamaz; ertesi iş günü geri alınamaz
        $this->checkOut($r->fresh());
        DB::table('pms_reservations')->where('id', '<>', $r->id)->where('status', 'in_house')->limit(1)->update(['room_id' => $r->room_id]);
        $this->actingAs($fom)->post("/reservations/{$r->id}/undo-check-out")->assertSessionHas('error');
        $this->assertSame('checked_out', $r->fresh()->status);
        DB::table('pms_reservations')->where('id', '<>', $r->id)->where('room_id', $r->room_id)->update(['room_id' => null]);
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => date('Y-m-d', strtotime(substr($bd, 0, 10).' +1 day'))]);
        $this->actingAs($fom)->post("/reservations/{$r->id}/undo-check-out")->assertSessionHas('error', __('pms.res.err_undo_checkout_day'));
    }

    /**
     * Denetim 12: bozuk kayıt (geçersiz UTF-8, uzun oda / sıra / numara alanı) temizlenip kısaltılarak saklanır; MariaDB katı kipte
     * ekleme hatası dinleyiciyi düşürmez. Türkçe karakterler (Windows-1254) okunur.
     */
    public function test_bad_pbx_record_is_cleaned_and_shortened(): void
    {
        $bad = FiasRecord::decode("\x02PS|RN1102ABCDEFGHIJKL|P#".str_repeat('9', 30).'|DD'.str_repeat('0', 60)."|TA150|GN\xdeAH\xfe\x80\x01|DA261201|TI120000|\x03");
        $this->assertTrue(mb_check_encoding($bad->get('GN'), 'UTF-8'));
        $this->assertSame('ŞAHş€', $bad->get('GN'));   // Windows-1254; denetim karakteri atılır

        app(PbxService::class)->handle($this->pbx, $bad);
        $in = DB::table('pms_pbx_messages')->where('pbx_interface_id', $this->pbx->id)->where('direction', 'in')->latest('id')->first();
        $this->assertTrue(mb_check_encoding($in->payload, 'UTF-8'));
        $this->assertLessThanOrEqual(10, mb_strlen((string) $in->room_number));
        $call = DB::table('pms_pbx_calls')->where('pbx_interface_id', $this->pbx->id)->latest('id')->first();
        $this->assertSame('rejected', $call->status);   // böyle oda yok
        $this->assertLessThanOrEqual(10, mb_strlen($call->room_number));
        $this->assertLessThanOrEqual(20, mb_strlen((string) $call->sequence));
        $this->assertLessThanOrEqual(40, mb_strlen((string) $call->dialed));
    }
}
