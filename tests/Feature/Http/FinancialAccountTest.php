<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\CreditLimitService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class FinancialAccountTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property,
            'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    public function test_new_pm_account_opens_today_with_fidelio_fields(): void
    {
        $this->actingAs($this->user)->get('/financial-accounts/new')->assertOk()
            ->assertSee('New Financial Account')->assertSee('PM — PM Accounts')->assertSee('No Post');

        $response = $this->actingAs($this->user)->post('/financial-accounts', [
            'folio_group_id' => $this->id('pms_folio_groups', 'PM'), 'valid_from' => 't', 'valid_until' => '+30',
            'name' => 'Casino hospitality', 'market_segment_id' => $this->id('pms_market_segments', 'COR'), 'credit_limit' => '99.999,00',
            'currency_code' => 'TRY', 'billing_info' => 'Monthly invoice', 'notes' => 'GM approval', 'no_post' => '0',
        ]);

        $fa = Folio::where('name', 'Casino hospitality')->firstOrFail();
        $response->assertRedirect(route('billing.account', $fa));
        $this->assertSame(['2026-12-01', '2026-12-31', '2026-12-01', 'open', 'house_account'],
            [$fa->valid_from->toDateString(), $fa->valid_until->toDateString(), $fa->actual_from->toDateString(), $fa->status, $fa->type]);
        $this->assertSame('99999.00', (string) $fa->credit_limit);
        $this->assertSame($this->user->id, (int) $fa->opened_by);
        $this->assertNull($fa->reservation_id);

        $this->actingAs($this->user)->get('/reservations?f=fa')->assertSee('Casino hospitality')->assertSee(route('accounts.create'), false);
        $this->actingAs($this->user)->get(route('billing.account', $fa))->assertSee(route('accounts.edit', $fa), false);
    }

    public function test_future_account_is_expected_and_custom_number_is_unique(): void
    {
        $this->actingAs($this->user)->post('/financial-accounts', ['folio_number' => '9950', 'valid_from' => '+2', 'name' => 'Wedding group'])->assertSessionHasNoErrors();
        $fa = Folio::where('folio_number', '9950')->firstOrFail();
        $this->assertSame('2026-12-03', $fa->valid_from->toDateString());
        $this->assertNull($fa->actual_from);                                         // beklenen hesap

        $this->actingAs($this->user)->post('/financial-accounts', ['folio_number' => '9950', 'name' => 'x'])->assertSessionHasErrors('folio_number');
        $this->actingAs($this->user)->post('/financial-accounts', ['valid_from' => '+5', 'valid_until' => '+1', 'name' => 'x'])->assertSessionHasErrors('valid_until');
        $this->actingAs($this->user)->post('/financial-accounts', ['valid_from' => 'abc', 'name' => 'x'])->assertSessionHasErrors('valid_from');
    }

    public function test_edit_and_no_post_blocks_charges_but_not_payments(): void
    {
        $fa = Folio::where('folio_number', 'FA-DEMO-1')->firstOrFail();
        $this->actingAs($this->user)->get("/financial-accounts/{$fa->id}/edit")->assertOk()->assertSee('value="FA-DEMO-1"', false);
        $this->actingAs($this->user)->put("/financial-accounts/{$fa->id}", ['folio_number' => 'FA-DEMO-1', 'name' => 'Front office cash', 'no_post' => '1',
            'valid_from' => $fa->valid_from->format('d.m.Y'), 'valid_until' => $fa->valid_until->format('d.m.Y')])->assertSessionHasNoErrors();
        $fa->refresh();
        $this->assertTrue($fa->no_post);
        $this->assertSame('Front office cash', $fa->name);

        $postings = app(PostingService::class);
        $code = fn (string $c) => TransactionCode::where('property_id', $this->property)->where('code', $c)->firstOrFail();
        $postings->payment($fa, $code('900'), 100);
        $this->expectException(PostingException::class);
        $postings->charge($fa, $code('630'), 50);
    }

    public function test_reservation_folio_cannot_be_edited_here_and_permission_needed(): void
    {
        $guestFolio = Folio::whereNotNull('reservation_id')->firstOrFail();
        $this->actingAs($this->user)->get("/financial-accounts/{$guestFolio->id}/edit")->assertNotFound();

        $clerk = User::create(['username' => 'FOA1', 'name' => 'Clerk', 'email' => 'c@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $clerk->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($clerk)->get('/financial-accounts/new')->assertForbidden();
    }

    /** HATA-91: kredi limiti yalnız cashiering.credit_limit_edit ile (kart ve finansal hesap); yetkisizin değeri yok sayılır, 0 = limit yok, denetim. */
    public function test_credit_limit_needs_permission_on_card_and_account(): void
    {
        $role = fn (string $name, string $code) => tap(User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]),
            fn ($u) => DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $code)->value('id')]));
        $clerk = $role('KATIP', 'FOA');
        $fom = $role('MUDUR', 'FOM');
        DB::table('pms_role_permissions')->insertOrIgnore(['role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id'),
            'permission_id' => DB::table('pms_permissions')->where('code', 'cashiering.accounts')->value('id')]);

        // Finansal hesap
        $this->actingAs($fom)->post('/financial-accounts', ['name' => 'Limitli', 'credit_limit' => '5.000,00'])->assertSessionHasNoErrors();
        $fa = Folio::where('name', 'Limitli')->firstOrFail();
        $this->assertSame('5000.00', (string) $fa->credit_limit);
        $this->actingAs($clerk)->get(route('accounts.edit', $fa))->assertOk()->assertSee('data-credit-limit', false)->assertSee('disabled data-credit-limit', false);
        $this->actingAs($clerk)->put(route('accounts.update', $fa), ['name' => 'Limitli', 'credit_limit' => '99.999,00'])->assertSessionHasNoErrors();
        $this->assertSame('5000.00', (string) $fa->fresh()->credit_limit);
        $this->actingAs($fom)->put(route('accounts.update', $fa), ['name' => 'Limitli', 'credit_limit' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([null, true], [$fa->fresh()->credit_limit, $fa->fresh()->credit_limit_unlimited]);   // SORU-21: 0 = "limit yok" işareti
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'folio')->where('auditable_id', $fa->id)->where('action', 'credit_limit_changed')->orderByDesc('id')->first();
        $this->assertSame([['credit_limit' => 5000, 'unlimited' => false], ['credit_limit' => null, 'unlimited' => true]], [json_decode($log->old_values, true), json_decode($log->new_values, true)]);
        $this->actingAs($fom)->put(route('accounts.update', $fa), ['name' => 'Limitli', 'credit_limit' => '2.000,00'])->assertSessionHasNoErrors();
        $this->assertSame(['2000.00', false], [(string) $fa->fresh()->credit_limit, $fa->fresh()->credit_limit_unlimited]);

        // Rezervasyon kartı
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $put = fn (array $extra) => $this->put("/reservations/{$r->id}", [
            'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'adults' => $r->adults, 'children' => $r->children,
            'room_type_id' => $r->room_type_id, 'rate_code_id' => $r->rate_code_id, 'reservation_type_id' => $r->reservation_type_id,
            'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id, 'guarantee_type' => 'none',
        ] + $extra);
        $this->actingAs($clerk)->get("/reservations/{$r->id}")->assertSee('disabled data-credit-limit', false);
        $this->actingAs($clerk);
        $put(['credit_limit' => '7000'])->assertSessionHasNoErrors();
        $this->assertNull($r->fresh()->credit_limit);
        $this->actingAs($fom);
        $put(['credit_limit' => '7.000,00'])->assertSessionHasNoErrors();
        $this->assertSame(7000.0, (float) $r->fresh()->credit_limit);
        $put(['credit_limit' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([null, true], [$r->fresh()->credit_limit, $r->fresh()->credit_limit_unlimited]);
        $this->get("/reservations/{$r->id}")->assertSee('data-credit-unlimited', false);
        // SORU-21: boş = varsayılan limit; işaret = varsayılandan muaf
        $put(['credit_limit' => '', 'credit_limit_unlimited' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([null, false], [$r->fresh()->credit_limit, $r->fresh()->credit_limit_unlimited]);
        GlobalSettings::save($this->property, 'billing', ['default_credit_limit' => 100], null);
        $folio = app(FolioService::class)->window($r->fresh(), 1);
        $limits = app(CreditLimitService::class);
        $this->assertSame(['limit' => 100.0, 'source' => 'default'], $limits->limit($folio->fresh()));
        $put(['credit_limit' => '', 'credit_limit_unlimited' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($limits->limit($folio->fresh()));
        $this->actingAs($clerk);
        $put(['credit_limit' => '', 'credit_limit_unlimited' => '0'])->assertSessionHasNoErrors();   // yetkisiz: işaret değişmez
        $this->assertTrue($r->fresh()->credit_limit_unlimited);
        $this->assertSame(4, DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'credit_limit_changed')->count());
    }
}
