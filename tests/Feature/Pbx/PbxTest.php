<?php

namespace Tests\Feature\Pbx;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Inventory\Models\Room;
use App\Domain\Pbx\FiasBuffer;
use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Santral (LG-Ericsson iPECS eMG800) — FIAS. Örnek veri: oda 1102 Yılmaz içeride. */
class PbxTest extends DomainTestCase
{
    private object $interface;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->update(['is_active' => true]);
        $this->interface = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->first();
    }

    private function out(): array
    {
        return DB::table('pms_pbx_messages')->where('direction', 'out')->orderBy('id')->pluck('payload')->all();
    }

    private function guest(): Reservation
    {
        return Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->where('status', 'in_house')->firstOrFail();
    }

    public function test_fias_record_round_trip_and_buffer(): void
    {
        $raw = (new FiasRecord('GI', ['RN' => '1102', 'GN' => 'YILMAZ|AHMET', 'CS' => '3']))->encode();
        $this->assertSame("\x02GI|RN1102|GNYILMAZ AHMET|CS3|\x03", $raw);
        $buffer = new FiasBuffer;
        $this->assertSame([], $buffer->push(substr($raw, 0, 7)));
        $records = $buffer->push(substr($raw, 7)."\x02LA|DA261201|\x03");
        $this->assertCount(2, $records);
        $this->assertSame(['GI', '1102', 'YILMAZ AHMET'], [FiasRecord::decode($records[0])->type, FiasRecord::decode($records[0])->get('RN'), FiasRecord::decode($records[0])->get('GN')]);
    }

    public function test_check_in_check_out_room_move_and_right_are_queued(): void
    {
        $r = $this->guest();
        $r->update(['status' => 'confirmed']);   // check-in geri alma → GO + check-out yetkisi
        $r->update(['status' => 'in_house']);    // check-in → GI, ad ve yetki
        $new = Room::where('number', '1103')->firstOrFail();
        $r->update(['room_id' => $new->id]);     // oda değişimi → GC, eski oda RO
        // Sıra IFC8 loglarındaki gibi (FIAS_IPN 19.11–01.12.2026)
        $out = $this->out();
        $this->assertCount(7, $out);
        $this->assertStringStartsWith('RE|RN1102|CS0|', $out[0]);                          // check-out / geri alma: önce yetki kısılır
        $this->assertMatchesRegularExpression('/^GO\|RN1102\|G#\d+\|GSN\|/', $out[1]);
        $this->assertMatchesRegularExpression('/^GI\|RN1102\|G#\d+\|GSN\|GNYILMAZ\.\.\.AHMET\|GLEA\|/', $out[2]);   // ad Fidelio biçiminde
        $this->assertStringStartsWith('RE|RN1102|CS3|', $out[3]);                          // check-in: ardından hat açılır
        $this->assertMatchesRegularExpression('/^GC\|RN1103\|.*\|RO1102\|/', $out[4]);
        $this->assertStringStartsWith('RE|RN1103|CS3|', $out[5]);
        $this->assertStringStartsWith('RE|RN1102|CS0|', $out[6]);
        $r->update(['pbx_cos' => 'LOC']);
        $this->assertStringStartsWith('RE|RN1103|CS1|', collect($this->out())->last());
    }

    public function test_link_handshake_and_declared_fields_like_ifc8(): void
    {
        $pbx = app(PbxService::class);
        $pbx->handle($this->interface, FiasRecord::decode("\x02LD|DA261124|TI134533|V#1.01|IFPB|\x03"));
        foreach (['LR|RIGI|FLRNG#GSGNGLSF|', 'LR|RIRE|FLRNCSRSVMMLDN|', 'LR|RIGO|FLRNG#GSSF|'] as $lr) {
            $pbx->handle($this->interface, FiasRecord::decode($lr));
        }
        $row = DB::table('pms_pbx_interfaces')->where('id', $this->interface->id)->first();
        $this->assertSame('starting', $row->link_status);
        $declared = json_decode($row->link_records, true);
        $this->assertSame(['RN', 'G#', 'GS', 'GN', 'GL', 'SF'], $declared['GI']);
        $gi = new FiasRecord('GI', ['RN' => '1102', 'G#' => '7', 'GS' => 'N', 'GN' => 'YILMAZ...AHMET', 'GL' => 'EA', 'GF' => 'Ahmet', 'GA' => '261201']);
        $this->assertSame('GI|RN1102|G#7|GSN|GNYILMAZ...AHMET|GLEA|', PbxService::conform($gi, $declared)->text());   // santralin bilmediği alan gitmez
        DB::table('pms_pbx_interfaces')->where('id', $this->interface->id)->update(['link_status' => 'up']);
        $this->assertSame([], $pbx->handle($this->interface, new FiasRecord('LA', ['DA' => '261201', 'TI' => '120000'])));   // açık bağlantıda LA'ya cevap yok
        $this->assertSame('LE', $pbx->handle($this->interface, new FiasRecord('LE'))[0]->type);
    }

    public function test_financial_account_with_extension_number_opens_and_closes_on_exchange(): void
    {
        $f = Folio::create(['property_id' => $this->property, 'folio_number' => '9054', 'name' => 'Muhasebe Ofis', 'type' => 'house_account',
            'window' => 1, 'status' => 'open', 'opened_business_date' => '2026-12-01']);
        $f->update(['status' => 'closed']);
        $out = $this->out();
        $this->assertSame(['GI|RN9054|G#'.$f->id.'|GSN|GNMUHASEBE OFIS...|GLEA|', 'RE|RN9054|CS3|', 'RE|RN9054|CS0|', 'GO|RN9054|G#'.$f->id.'|GSN|'], $out);
    }

    public function test_nothing_is_queued_when_interface_is_inactive(): void
    {
        DB::table('pms_pbx_interfaces')->update(['is_active' => false]);
        $this->guest()->update(['status' => 'confirmed']);
        $this->assertSame([], $this->out());
    }

    public function test_call_charge_is_posted_once_and_unknown_room_rejected(): void
    {
        $pbx = app(PbxService::class);
        $r = $this->guest();
        $before = (float) $r->folios()->sum('balance');
        $ps = new FiasRecord('PS', ['RN' => '1102', 'PTC' => '', 'TA' => '1250', 'DD' => '05331234567', 'DU' => '000215', 'DA' => '261201', 'TI' => '101500', 'P#' => '77']);
        $answer = $pbx->handle($this->interface, $ps);
        $this->assertSame(['PA', 'OK', '77'], [$answer[0]->type, $answer[0]->get('AS'), $answer[0]->get('P#')]);
        $this->assertSame('OK', $pbx->handle($this->interface, $ps)[0]->get('AS'));   // tekrar gelen kayıt
        $this->assertSame($before + 12.5, (float) $r->folios()->sum('balance'));
        $posting = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.source', 'pbx')->get(['t.code', 'p.description', 'p.amount']);
        $this->assertCount(1, $posting);
        $this->assertSame(['400', 'Tel 05331234567 02:15'], [$posting[0]->code, $posting[0]->description]);

        $unknown = $pbx->handle($this->interface, new FiasRecord('PS', ['RN' => '9999', 'TA' => '100', 'P#' => '78', 'DA' => '261201', 'TI' => '101600']));
        $this->assertSame('UR', $unknown[0]->get('AS'));
        $this->assertSame(['posted', 'rejected'], DB::table('pms_pbx_calls')->orderBy('id')->pluck('status')->all());
    }

    public function test_database_resync_and_link_records(): void
    {
        $pbx = app(PbxService::class);
        $this->assertSame('LA', $pbx->handle($this->interface, new FiasRecord('LA'))[0]->type);
        $this->assertSame('up', DB::table('pms_pbx_interfaces')->where('id', $this->interface->id)->value('link_status'));
        $reply = $pbx->handle($this->interface, new FiasRecord('DR'));
        $types = array_map(fn ($r) => $r->type, $reply);
        $this->assertSame('DS', $types[0]);
        $this->assertSame('DE', end($types));
        $rooms = array_map(fn ($r) => $r->get('RN'), array_filter($reply, fn ($r) => $r->type === 'GI'));
        $this->assertContains('1102', $rooms);
        $accounts = DB::table('pms_folios')->whereNull('reservation_id')->where('status', 'open')->pluck('folio_number')->filter(fn ($n) => PbxService::isExtension($n))->count();
        $this->assertSame(Reservation::where('status', 'in_house')->whereNotNull('room_id')->count() + $accounts, count($rooms));   // dolu odalar + sanal odalar
        $this->assertTrue(collect($reply)->contains(fn ($r) => $r->type === 'GO' && $r->get('RN') === '1101' && array_key_exists('SF', $r->fields)));   // boş oda: GO (SF)
    }

    public function test_wake_up_request_from_exchange(): void
    {
        app(PbxService::class)->handle($this->interface, new FiasRecord('WR', ['RN' => '1102', 'DA' => '261202', 'TI' => '070000']));
        $this->assertSame(['2026-12-02 07:00:00', 'pbx'], [(string) DB::table('pms_wakeup_calls')->value('call_at'), DB::table('pms_wakeup_calls')->value('source')]);
    }

    public function test_setup_screen_save_resync_and_room_right(): void
    {
        $user = $this->admin();
        $id = $this->interface->id;
        $this->actingAs($user)->get('/settings/interfaces')->assertOk()->assertSee('LG-Ericsson iPECS eMG800')->assertSee('Playroom IPTV')->assertSee('data-pbx-status', false);
        $this->actingAs($user)->post("/settings/interfaces/{$id}", ['name' => 'iPECS', 'mode' => 'client', 'host' => '192.168.200.30', 'port' => 5021, 'allowed_ips' => '',
            'transaction_code_id' => $this->interface->transaction_code_id, 'checkin_right' => 'NAC', 'checkout_right' => 'HOT', 'send_names' => 1, 'is_active' => 1])->assertSessionHas('status');
        $row = DB::table('pms_pbx_interfaces')->where('id', $id)->first();
        $this->assertSame(['client', '192.168.200.30', 'NAC', 0], [$row->mode, $row->host, $row->checkin_right, (int) $row->room_status_from_phone]);
        $this->actingAs($user)->post("/settings/interfaces/{$id}/sync")->assertSessionHas('status');
        $this->actingAs($user)->post("/settings/interfaces/{$id}/room", ['room' => '1102', 'kind' => 'ml', 'code' => 'ON'])->assertSessionHas('status');
        $out = $this->out();
        $this->assertStringStartsWith('DS|', $out[0]);
        $this->assertStringStartsWith('RE|RN1102|MLY|', end($out));   // Fidelio: Y / N
        $this->actingAs($user)->get('/settings/codes/pbx_rights')->assertOk()->assertSee('NO RESTRICTIONS');
        $this->actingAs($user)->get('/reservations/'.$this->guest()->id)->assertOk()->assertSee('name="pbx_cos"', false);
    }

    public function test_room_status_and_dnd_from_room_phone(): void
    {
        $pbx = app(PbxService::class);
        $room = fn () => DB::table('pms_rooms')->where('number', '1102')->first();
        $pbx->handle($this->interface, new FiasRecord('RE', ['RN' => '1102', 'RS' => '1']));
        $this->assertSame('dirty', $room()->hk_status);
        $pbx->handle($this->interface, new FiasRecord('RE', ['RN' => '1102', 'RS' => '6']));
        $this->assertSame('inspected', $room()->hk_status);
        $pbx->handle($this->interface, new FiasRecord('RE', ['RN' => '1102', 'DN' => '1']));
        $this->assertSame(['dnd', 'interface', null], [$room()->service_flag, $room()->service_flag_source, $room()->hk_flag]);   // Parti 7: oda servis işareti
        $pbx->handle($this->interface, new FiasRecord('RE', ['RN' => '1102', 'DN' => '0']));
        $this->assertNull($room()->service_flag);
        $this->assertSame(['on', 'off'], DB::table('pms_room_service_flag_logs')->where('room_id', $room()->id)->orderBy('id')->pluck('state')->all());
    }

    public function test_minibar_from_room_phone_posts_to_minibar_code(): void
    {
        $r = $this->guest();
        $answer = app(PbxService::class)->handle($this->interface, new FiasRecord('PS', ['RN' => '1102', 'PT' => 'M', 'MA' => 'COLA', 'M#' => '2', 'TA' => '300', 'DA' => '261201', 'TI' => '110000', 'P#' => '90']));
        $this->assertSame('OK', $answer[0]->get('AS'));
        $p = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.reservation_id', $r->id)->where('p.source', 'pbx')->first(['t.code', 'p.description', 'p.amount']);
        $this->assertSame(['356', 'Minibar COLA x2', 3.0], [$p->code, $p->description, (float) $p->amount]);
    }

    public function test_playroom_tv_gets_guest_name_and_language_as_separate_interface(): void
    {
        DB::table('pms_pbx_interfaces')->where('kind', 'tv')->update(['is_active' => true]);
        DB::table('pms_pbx_rights')->insert(['property_id' => $this->property, 'kind' => 'tv', 'code' => 'STD', 'name' => 'Standard TV', 'ifc_value' => '1', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_pbx_interfaces')->where('kind', 'tv')->update(['checkin_right' => 'STD']);
        $r = $this->guest();
        $r->profile->update(['language_code' => 'de']);
        $r->update(['status' => 'confirmed']);
        $r->update(['status' => 'in_house']);
        $tv = DB::table('pms_pbx_interfaces')->where('kind', 'tv')->value('id');
        $tvOut = DB::table('pms_pbx_messages')->where('pbx_interface_id', $tv)->where('direction', 'out')->orderBy('id')->pluck('payload')->all();
        $gi = collect($tvOut)->first(fn ($m) => str_starts_with($m, 'GI|'));
        $this->assertStringContainsString('GNYILMAZ...AHMET|', $gi);
        $this->assertStringContainsString('GLDE|', $gi);
        $this->assertStringContainsString('TV1|', $gi);
        $this->assertStringNotContainsString('CS', $gi);
        $this->assertTrue(collect($tvOut)->contains(fn ($m) => str_starts_with($m, 'GO|RN1102|')));
        $this->assertFalse(collect($tvOut)->contains(fn ($m) => str_starts_with($m, 'WR|')));
    }

    public function test_wake_up_from_reception_goes_to_exchange_and_result_comes_back(): void
    {
        $user = $this->admin();
        $this->travelTo(now()->setTime(20, 0));
        $tomorrow = now()->addDay();
        $this->actingAs($user)->post('/wake-up', ['room' => '1102', 'date' => $tomorrow->format('d.m.Y'), 'time' => '06:30', 'note' => 'Call twice, breakfast to room'])->assertSessionHas('status');
        $this->assertStringStartsWith('WR|RN1102|DA'.$tomorrow->format('ymd').'|TI063000', collect($this->out())->last());
        $this->actingAs($user)->get('/wake-up?date='.$tomorrow->format('d.m.Y'))->assertOk()->assertSee('06:30')->assertSee('data-wakeups', false)->assertSee('Call twice, breakfast to room');
        app(PbxService::class)->handle($this->interface, new FiasRecord('WA', ['RN' => '1102', 'AS' => 'OK', 'DA' => $tomorrow->format('ymd'), 'TI' => '063000']));
        $this->assertSame('done', DB::table('pms_wakeup_calls')->value('status'));

        $this->actingAs($user)->post('/wake-up', ['room' => '1102', 'date' => $tomorrow->format('d.m.Y'), 'time' => '07:30']);
        $id = DB::table('pms_wakeup_calls')->where('status', 'pending')->value('id');
        $this->actingAs($user)->post("/wake-up/{$id}/cancel")->assertSessionHas('status');
        $this->assertStringStartsWith('WC|RN1102|', collect($this->out())->last());
        $this->actingAs($user)->post('/wake-up', ['room' => '9999', 'date' => $tomorrow->format('d.m.Y'), 'time' => '07:30'])->assertSessionHasErrors('room');
        // Düşük h: boş form iletisinde alan adı etiketli ("date zorunlu" değil)
        $this->app->setLocale('tr');
        $this->actingAs($user)->post('/wake-up', [])->assertSessionHasErrors(['date' => 'Tarih zorunlu.', 'room' => 'Oda zorunlu.']);
    }

    private function admin(): User
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        return $user;
    }
}
