<?php

namespace Tests\Feature\Http;

use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** B4: kat hizmetlerinde minibar girişi — folyoya ürün koduyla, santral kaydı varsa onay, çift gönderimde tek kayıt, çıkış günü geç ücret. */
class MinibarTest extends DomainTestCase
{
    private User $admin;

    private Reservation $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026; 1102'de Yılmaz içeride
        $this->admin = $this->user('ADMIN', 'admin');
        $this->guest = Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->where('status', 'in_house')->firstOrFail();
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    /** Ürünler ekrandan (Kod tabloları → Ürünler): grup MIN, departman kodu 356. */
    private function articles(): array
    {
        $group = DB::table('pms_article_groups')->where('property_id', $this->property)->where('code', 'MIN')->value('id');
        $code = DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '356')->value('id');
        foreach ([['COLA', 'Cola', '3,50'], ['WATER', 'Su', '1,00']] as [$c, $n, $price]) {
            $this->actingAs($this->admin)->post('/settings/codes/articles', ['code' => $c, 'name' => $n, 'article_group_id' => $group, 'transaction_code_id' => $code,
                'price' => $price, 'is_active' => '1'])->assertSessionHasNoErrors();
        }
        $this->actingAs($this->admin)->post('/settings/codes/articles', ['code' => 'X', 'name' => 'Fiyatsız', 'article_group_id' => $group])->assertSessionHasErrors(['price', 'transaction_code_id']);

        return DB::table('pms_articles')->where('property_id', $this->property)->pluck('id', 'code')->all();
    }

    private function minibar(User $u, string $room, array $qty, string $token, array $extra = [])
    {
        $roomId = DB::table('pms_rooms')->where('property_id', $this->property)->where('number', $room)->value('id');

        return $this->actingAs($u)->post('/housekeeping/minibar', ['room_id' => $roomId, 'qty' => $qty, 'token' => $token] + $extra);
    }

    private function minibarPostings(): array
    {
        return DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->where('p.source', 'minibar')
            ->orderBy('p.id')->get(['p.folio_id', 't.code', 'p.description', 'p.quantity', 'p.amount'])
            ->map(fn ($p) => [(int) $p->folio_id, $p->code, $p->description, (float) $p->quantity, (float) $p->amount])->all();
    }

    public function test_entry_posts_to_guest_folio_once_and_needs_permission(): void
    {
        $ids = $this->articles();
        $hka = $this->user('KAT', 'HKA');
        $this->actingAs($hka)->get('/housekeeping/minibar?room=1102&from=mobile')->assertOk()->assertSee('data-minibar-article="COLA"', false)
            ->assertSee('data-minibar-target="in_house"', false);
        $this->actingAs($hka)->get('/housekeeping/mobile')->assertOk()->assertSee('data-minibar-link', false);
        $this->actingAs($this->admin)->get('/housekeeping')->assertOk()->assertSee('data-minibar-link', false);
        $this->actingAs($this->admin)->get('/settings/codes/articles')->assertOk()->assertSee('COLA');

        $token = '5f0c7c1e-1b7a-4a39-9d3c-2a7f1c9b1a01';
        $this->minibar($hka, '1102', [$ids['COLA'] => 2, $ids['WATER'] => 0], $token)->assertSessionHas('status');
        $folio = (int) DB::table('pms_folios')->where('reservation_id', $this->guest->id)->where('window', 1)->value('id');
        $this->assertSame([[$folio, '356', 'Minibar Cola', 2.0, 7.0]], $this->minibarPostings());
        // Aynı form ikinci kez: kayıt yok
        $this->minibar($hka, '1102', [$ids['COLA'] => 2], $token)->assertSessionHas('status', __('pms.minibar.already'));
        $this->assertCount(1, $this->minibarPostings());
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $this->guest->id)->where('action', 'minibar_posted')->exists());

        // Boş oda ve yetkisiz kullanıcı
        $vacant = DB::table('pms_rooms as r')->where('r.property_id', $this->property)
            ->whereNotExists(fn ($q) => $q->from('pms_reservations as x')->whereColumn('x.room_id', 'r.id')->whereIn('x.status', ['in_house', 'checked_out']))->value('number');
        $this->minibar($hka, $vacant, [$ids['COLA'] => 1], '5f0c7c1e-1b7a-4a39-9d3c-2a7f1c9b1a02')->assertSessionHas('error');
        $this->actingAs($this->user('ONBURO', 'FOA'))->get('/housekeeping/minibar')->assertForbidden();
        $this->assertCount(1, $this->minibarPostings());
    }

    public function test_pbx_posting_of_same_article_requires_confirmation(): void
    {
        $ids = $this->articles();
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->update(['is_active' => true]);
        $interface = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->first();
        app(PbxService::class)->handle($interface, new FiasRecord('PS', ['RN' => '1102', 'PT' => 'M', 'MA' => 'COLA', 'M#' => '1', 'TA' => '350', 'DA' => '261201', 'TI' => '110000', 'P#' => '91']));

        $token = '5f0c7c1e-1b7a-4a39-9d3c-2a7f1c9b1a03';
        $this->minibar($this->admin, '1102', [$ids['COLA'] => 1, $ids['WATER'] => 1], $token)->assertSessionHas('error', __('pms.minibar.pbx_warning'))
            ->assertSessionHas('minibar_duplicates');
        $this->assertSame([], $this->minibarPostings());
        $this->actingAs($this->admin)->withSession(['minibar_duplicates' => [['code' => 'COLA', 'name' => 'Cola', 'count' => 1, 'amount' => 3.5]]])
            ->get('/housekeeping/minibar?room=1102')->assertSee('data-minibar-pbx', false);
        // Yalnız su: santral kaydı yok, onaysız yazılır
        $this->minibar($this->admin, '1102', [$ids['WATER'] => 1], '5f0c7c1e-1b7a-4a39-9d3c-2a7f1c9b1a04')->assertSessionHas('status');
        // Onayla yazılır
        $this->minibar($this->admin, '1102', [$ids['COLA'] => 1], $token, ['confirm_pbx' => '1'])->assertSessionHas('status');
        $this->assertSame(['Minibar Su', 'Minibar Cola'], array_column($this->minibarPostings(), 2));
    }

    public function test_checked_out_today_goes_to_late_charge_account(): void
    {
        $ids = $this->articles();
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $this->guest->update(['status' => 'checked_out', 'check_out_business_date' => $bd, 'checked_out_at' => now()]);

        $this->actingAs($this->admin)->get('/housekeeping/minibar?room=1102')->assertOk()->assertSee('data-minibar-late', false);
        $this->minibar($this->admin, '1102', [$ids['COLA'] => 1], '5f0c7c1e-1b7a-4a39-9d3c-2a7f1c9b1a05')->assertSessionHas('status');
        $this->minibar($this->admin, '1102', [$ids['WATER'] => 2], '5f0c7c1e-1b7a-4a39-9d3c-2a7f1c9b1a06')->assertSessionHas('status');
        $folios = array_unique(array_column($this->minibarPostings(), 0));
        $this->assertCount(1, $folios);   // aynı gün aynı misafir: tek geç ücret hesabı
        $late = DB::table('pms_folios')->find($folios[0]);
        $this->assertSame(['passer_by', 'open', (int) $this->guest->profile_id, null], [$late->type, $late->status, (int) $late->payee_profile_id, $late->reservation_id]);
        $this->assertSame(5.5, (float) $late->balance);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $this->guest->id)->where('action', 'minibar_late_charge')->exists());

        // Ertesi gün çıkış yapmış oda artık "boş"
        DB::table('pms_reservations')->where('id', $this->guest->id)->update(['check_out_business_date' => '2026-11-30']);
        $this->minibar($this->admin, '1102', [$ids['COLA'] => 1], '5f0c7c1e-1b7a-4a39-9d3c-2a7f1c9b1a07')->assertSessionHas('error');
    }
}
