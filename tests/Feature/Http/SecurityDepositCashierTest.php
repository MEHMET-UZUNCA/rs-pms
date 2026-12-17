<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\CashierService;
use App\Domain\Cashiering\Services\CashMovementService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * SORU-11b (kasa kontrolü): güvence depozitosu kasa vardiyasından geçer (gelir değil, ayrı satır, makbuz); kesinti folyoya;
 * ücretli ikram / transfer hizmet günü folyoya bir kez, fiyatsız ikram kayıtsız.
 */
class SecurityDepositCashierTest extends DomainTestCase
{
    private Reservation $res;

    private User $fom;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
        $this->fom = User::create(['username' => 'AMIR', 'name' => 'AMIR', 'email' => 'amir@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->fom->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOM')->value('id')]);
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        DB::table('pms_exchange_rates')->insert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => $bd, 'rate_type' => 'day',
            'buy_rate' => 40, 'sell_rate' => 41, 'posting_rate' => 41, 'cash_rate' => 39, 'exchange_fee_pct' => 1, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function url(string $kind, ?int $id = null): string
    {
        return "/reservations/{$this->res->id}/options/{$kind}".($id ? "/{$id}" : '');
    }

    private function revenue(): int
    {
        return (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'revenue')->orderBy('id')->value('id');
    }

    public function test_deposit_goes_through_cashier_shift_with_receipt_and_withhold_posts_to_folio(): void
    {
        $as = $this->actingAs($this->fom);
        $as->post($this->url('deposit'), ['method' => 'cash', 'amount' => '100', 'currency_code' => 'EUR']);
        $dep = DB::table('pms_security_deposits')->sole();
        $folioRevenue = fn () => (float) DB::table('pms_postings')->where('reservation_id', $this->res->id)->sum('amount');
        $before = $folioRevenue();

        // Açık vardiya yokken alınamaz
        $as->post($this->url('deposit', $dep->id), ['action' => 'collect', 'amount' => '100'])->assertSessionHas('error', __('pms.opt.err_no_shift'));
        $this->assertSame(0, DB::table('pms_security_deposit_movements')->count());

        $shift = app(CashierService::class)->shiftFor($this->property, $this->fom);
        $as->post($this->url('deposit', $dep->id), ['action' => 'collect', 'amount' => '100', 'text' => 'Nakit'])->assertSessionHas('deposit_receipt');
        $in = DB::table('pms_security_deposit_movements')->sole();
        $this->assertSame(['security_deposit_in', (int) $shift->id, 'EUR', 4100.0, 'SD'.str_pad((string) $in->id, 6, '0', STR_PAD_LEFT)],
            [$in->kind, (int) $in->cashier_shift_id, $in->currency_code, (float) $in->base_amount, $in->document_no]);
        $this->assertSame($before, $folioRevenue(), 'Depozito gelir değil: folyoya yazılmaz');

        // Kasa kapanışı: nakit kodunun EUR satırına girer; ekranda ve vardiya raporunda ayrı satır
        $totals = app(CashierService::class)->totals($shift)->firstWhere('currency_code', 'EUR');
        $this->assertSame([100.0, 4100.0], [$totals->system_amount, $totals->base_amount]);
        $as->get('/cashier')->assertOk()->assertSee('data-deposit-move', false)->assertSee($in->document_no)->assertSee(__('pms.opt.deposits_cash').' EUR');
        $as->get("/cashier/shifts/{$shift->id}")->assertOk()->assertSee('data-deposit-total', false);
        $as->get(route('cashier.deposit.receipt', $in->id))->assertOk()->assertSee('data-deposit-receipt', false)->assertSee('100,00 EUR')->assertSee('4.100,00');

        // Kesinti: folyoya seçilen kodla (TL karşılığı), depozito azalır; kasaya girmez
        $as->post($this->url('deposit', $dep->id), ['action' => 'withhold', 'amount' => '20', 'text' => 'Kırık bardak'])->assertSessionHas('error', __('pms.opt.err_withhold_code'));
        $as->post($this->url('deposit', $dep->id), ['action' => 'withhold', 'amount' => '20', 'text' => 'Kırık bardak', 'transaction_code_id' => $this->revenue()])->assertSessionHas('status');
        $w = DB::table('pms_security_deposit_movements')->where('kind', 'withhold')->sole();
        $posting = DB::table('pms_postings')->where('id', $w->posting_id)->first();
        $this->assertSame([820.0, $this->revenue()], [(float) $posting->amount, (int) $posting->transaction_code_id]);
        $this->assertStringContainsString('Kırık bardak', $posting->description);
        $this->assertSame((int) $shift->id, (int) $w->cashier_shift_id);   // HATA-55: vardiya raporunda mahsup satırı (kasa toplamına girmez)
        $credit = DB::table('pms_postings')->where('id', $w->applied_posting_id)->first();
        $this->assertSame([-820.0, '905', null], [(float) $credit->amount, DB::table('pms_transaction_codes')->where('id', $credit->transaction_code_id)->value('code'), $credit->cashier_shift_id]);

        // İade: kalan 80 EUR kasadan çıkar; fazlası reddedilir
        $as->post($this->url('deposit', $dep->id), ['action' => 'refund', 'amount' => '90'])->assertSessionHas('error');
        $as->post($this->url('deposit', $dep->id), ['action' => 'refund', 'amount' => '80'])->assertSessionHas('deposit_receipt');
        $this->assertSame('withheld', DB::table('pms_security_deposits')->value('status'));
        $eur = app(CashierService::class)->totals($shift)->firstWhere('currency_code', 'EUR');
        $this->assertSame(20.0, $eur->system_amount);
        $this->assertSame(['in' => 100.0, 'out' => 80.0, 'applied' => 20.0], app(CashMovementService::class)->depositMovements($shift)['totals']['EUR']);
    }

    /** HATA-55: 500 alınır, 100 kesilir, 400 iade → misafir iki kez ödemez (folyo net 0), vardiya: alınan 500 / iade 400 / mahsup 100. */
    public function test_withhold_is_paid_from_the_deposit_and_reversal_undoes_both(): void
    {
        $as = $this->actingAs($this->fom);
        $shift = app(CashierService::class)->shiftFor($this->property, $this->fom);
        $as->post($this->url('deposit'), ['method' => 'cash', 'amount' => '500', 'currency_code' => 'TRY']);
        $dep = DB::table('pms_security_deposits')->sole();
        $folio = DB::table('pms_folios')->where('reservation_id', $this->res->id)->where('window', 1)->first();
        $balance = fn () => (float) DB::table('pms_folios')->where('id', $folio->id)->value('balance');
        $before = $balance();

        $as->post($this->url('deposit', $dep->id), ['action' => 'collect', 'amount' => '500'])->assertSessionHas('deposit_receipt');
        $as->post($this->url('deposit', $dep->id), ['action' => 'withhold', 'amount' => '100', 'text' => 'Kırık lamba', 'transaction_code_id' => $this->revenue()])->assertSessionHas('status');
        $as->post($this->url('deposit', $dep->id), ['action' => 'refund', 'amount' => '400'])->assertSessionHas('deposit_receipt');

        $this->assertSame($before, $balance(), 'Kesinti depozitodan karşılandı: folyo bakiyesi değişmez');
        $this->assertSame(0.0, (float) DB::table('pms_postings')->where('folio_id', $folio->id)->where('note', 'security_deposit:'.$dep->id)->sum('amount'));
        $this->assertSame(['in' => 500.0, 'out' => 400.0, 'applied' => 100.0], app(CashMovementService::class)->depositMovements($shift)['totals']['TRY']);
        $this->assertSame(100.0, app(CashierService::class)->totals($shift)->firstWhere('code', '900')->system_amount);   // kasada kalan nakit: 500 − 400
        $this->assertSame([], app(ReservationOptionsService::class)->depositHeld($this->res));
        $as->get('/cashier')->assertOk()->assertSee(__('pms.opt.deposit_applied_row'));

        // Gelir kaydının ters kaydı mahsubu da çevirir; kesinti geri alınır, depozito yeniden elde
        $w = DB::table('pms_security_deposit_movements')->where('kind', 'withhold')->sole();
        app(PostingService::class)->reverse(Posting::findOrFail($w->posting_id), null, 'Yanlış', $this->fom->id);
        $this->assertNotNull(DB::table('pms_postings')->where('id', $w->applied_posting_id)->value('reversed_by_id'));
        $this->assertSame($before, $balance());
        $this->assertNotNull(DB::table('pms_security_deposit_movements')->where('id', $w->id)->value('reversed_at'));
        $this->assertSame(['TRY' => 100.0], app(ReservationOptionsService::class)->depositHeld($this->res));
        $this->assertSame(['in' => 500.0, 'out' => 400.0], app(CashMovementService::class)->depositMovements($shift)['totals']['TRY']);
        // HATA-80: ters çevrilen mahsup satırı vardiya listesinde işaretli görünür
        $as->get("/cashier/shifts/{$shift->id}")->assertOk()->assertSee('data-deposit-reversed', false);
    }

    /** HATA-58: elde kalan depozito döviz bazında (toplanmaz) */
    public function test_held_deposit_is_listed_per_currency(): void
    {
        $as = $this->actingAs($this->fom);
        app(CashierService::class)->shiftFor($this->property, $this->fom);
        foreach (['EUR' => '100', 'TRY' => '500'] as $cur => $amount) {
            $as->post($this->url('deposit'), ['method' => 'cash', 'amount' => $amount, 'currency_code' => $cur]);
            $as->post($this->url('deposit', DB::table('pms_security_deposits')->where('currency_code', $cur)->value('id')), ['action' => 'collect', 'amount' => $amount]);
        }
        $held = app(ReservationOptionsService::class)->depositHeld($this->res);
        ksort($held);
        $this->assertSame(['EUR' => 100.0, 'TRY' => 500.0], $held);
        $this->assertSame('100,00 EUR, 500,00 TRY', ReservationOptionsService::formatHeld($held));
    }

    public function test_priced_amenity_and_transport_post_once_and_free_ones_do_not(): void
    {
        $as = $this->actingAs($this->fom);
        $code = $this->revenue();
        $wine = (int) DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'T11W', 'name' => 'Şarap', 'transaction_code_id' => $code, 'price' => 750]);
        $fruit = (int) DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'T11F', 'name' => 'Meyve']);
        $bd = DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $svc = app(ReservationOptionsService::class);
        $as->post($this->url('amenity'), ['amenity_id' => $wine, 'deliver_date' => Carbon::parse($bd)->format('d.m.Y'), 'cycle' => 'once', 'quantity' => 2])->assertSessionHas('status');
        $as->post($this->url('amenity'), ['amenity_id' => $fruit, 'deliver_date' => Carbon::parse($bd)->format('d.m.Y'), 'cycle' => 'daily', 'quantity' => 1])->assertSessionHas('status');
        $w = DB::table('pms_reservation_amenities')->where('amenity_id', $wine)->value('id');
        $postings = fn () => DB::table('pms_postings')->where('reservation_id', $this->res->id)->where('transaction_code_id', $code)->where('description', 'like', 'Şarap%');

        $as->post($this->url('amenity', $w), ['status' => 'delivered'])->assertSessionHas('status');
        $this->assertSame([1, 1500.0], [$postings()->count(), (float) $postings()->sum('amount')]);
        // Gece kapanışı aynı günü tekrar yazmaz; fiyatsız ikram yazılmaz
        $this->assertSame(['amenities_posted' => 0, 'transports_posted' => 0], $svc->postServicesForDate($this->property, (string) $bd, null));
        $this->assertSame(1, $postings()->count());
        $this->assertSame(0, DB::table('pms_reservation_amenity_postings')->join('pms_reservation_amenities as x', 'x.id', '=', 'reservation_amenity_id')->where('x.amenity_id', $fruit)->count());

        // Transfer: ücretli tip, "yapıldı" ile bir kez; gece kapanışı tekrar yazmaz
        $car = (int) DB::table('pms_transport_types')->insertGetId(['property_id' => $this->property, 'code' => 'T11V', 'name' => 'VIP araç', 'transaction_code_id' => $code, 'price' => 1200]);
        $as->post($this->url('transport'), ['direction' => 'departure', 'transport_type_id' => $car, 'persons' => 2])->assertSessionHas('status');
        $t = DB::table('pms_reservation_transports')->value('id');
        $as->post($this->url('transport', $t), ['status' => 'done'])->assertSessionHas('status');
        $tp = DB::table('pms_reservation_transports')->where('id', $t)->value('posting_id');
        $this->assertSame(1200.0, (float) DB::table('pms_postings')->where('id', $tp)->value('amount'));
        $svc->postServicesForDate($this->property, (string) $this->res->departure_date->toDateString(), null);
        $this->assertSame(1, DB::table('pms_postings')->where('reservation_id', $this->res->id)->where('description', 'like', 'VIP araç%')->count());
    }

    public function test_code_table_takes_transaction_code_and_price(): void
    {
        $admin = User::create(['username' => 'ADM', 'name' => 'ADM', 'email' => 'adm@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'SUP')->value('id')]);
        $this->actingAs($admin)->get('/settings/codes/amenities')->assertOk()->assertSee('name="price"', false)->assertSee('name="transaction_code_id"', false);
        $this->actingAs($admin)->post('/settings/codes/transport_types', ['code' => 'T11B', 'name' => 'Otobüs', 'transaction_code_id' => $this->revenue(), 'price' => '350,50', 'is_active' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame([350.5, $this->revenue()], [(float) DB::table('pms_transport_types')->where('code', 'T11B')->value('price'), (int) DB::table('pms_transport_types')->where('code', 'T11B')->value('transaction_code_id')]);
    }

    /** HATA-56: ikram / transfer tipine yalnız etkin gelir kodu; eski tanımdaki ödeme kodu 500 vermez, gece kapanışını durdurmaz */
    public function test_service_types_take_only_active_revenue_codes_and_bad_lines_are_skipped(): void
    {
        $admin = User::create(['username' => 'ADM', 'name' => 'ADM', 'email' => 'adm@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'SUP')->value('id')]);
        $payment = (int) DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('type', 'payment')->orderBy('id')->value('id');
        $paymentCode = DB::table('pms_transaction_codes')->where('id', $payment)->value('code');
        $as = $this->actingAs($admin);
        $as->post('/settings/codes/amenities', ['code' => 'H56A', 'name' => 'Ödeme', 'department' => 'fnb', 'transaction_code_id' => $payment, 'price' => '10', 'is_active' => 1])
            ->assertSessionHasErrors('transaction_code_id');
        $as->post('/settings/codes/transport_types', ['code' => 'H56T', 'name' => 'Ödeme', 'transaction_code_id' => $payment, 'price' => '10', 'is_active' => 1])
            ->assertSessionHasErrors('transaction_code_id');
        $inactive = (int) DB::table('pms_transaction_codes')->insertGetId(['property_id' => $this->property, 'group_id' => DB::table('pms_transaction_codes')->where('id', $this->revenue())->value('group_id'),
            'code' => 'H56X', 'name' => 'Pasif gelir', 'type' => 'revenue', 'is_active' => false]);
        $as->post('/settings/codes/transport_types', ['code' => 'H56T', 'name' => 'Pasif', 'transaction_code_id' => $inactive, 'price' => '10', 'is_active' => 1])
            ->assertSessionHasErrors('transaction_code_id');
        $as->get('/settings/codes/amenities')->assertOk()->assertDontSee('value="'.$payment.'"', false)->assertDontSee('H56X Pasif gelir');
        $this->assertSame(0, DB::table('pms_amenities')->where('code', 'H56A')->count() + DB::table('pms_transport_types')->where('code', 'H56T')->count());

        // Eski veri: ödeme koduyla tanımlı ücretli ikram ve transfer — teslim 500 değil, anlaşılır hata
        $fo = $this->actingAs($this->fom);
        $bad = (int) DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'H56B', 'name' => 'Bozuk ikram', 'transaction_code_id' => $payment, 'price' => 100]);
        $good = (int) DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'H56G', 'name' => 'Şampanya', 'transaction_code_id' => $this->revenue(), 'price' => 300]);
        $car = (int) DB::table('pms_transport_types')->insertGetId(['property_id' => $this->property, 'code' => 'H56C', 'name' => 'Bozuk araç', 'transaction_code_id' => $payment, 'price' => 900]);
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $day = Carbon::parse($bd)->format('d.m.Y');
        $fo->post($this->url('amenity'), ['amenity_id' => $bad, 'deliver_date' => $day, 'cycle' => 'once', 'quantity' => 1])->assertSessionHas('status');
        $fo->post($this->url('amenity'), ['amenity_id' => $good, 'deliver_date' => $day, 'cycle' => 'once', 'quantity' => 1])->assertSessionHas('status');
        $fo->post($this->url('transport'), ['direction' => 'arrival', 'transport_type_id' => $car, 'persons' => 1])->assertSessionHas('status');
        $b = DB::table('pms_reservation_amenities')->where('amenity_id', $bad)->value('id');
        $fo->post($this->url('amenity', $b), ['status' => 'delivered'])->assertSessionHas('error', __('pms.opt.err_service_code', ['code' => $paymentCode]));
        $this->assertSame('pending', DB::table('pms_reservation_amenities')->where('id', $b)->value('status'));
        $t = DB::table('pms_reservation_transports')->value('id');
        $fo->post($this->url('transport', $t), ['status' => 'done'])->assertSessionHas('error');
        $this->assertNull(DB::table('pms_reservation_transports')->where('id', $t)->value('posting_id'));

        // Gece kapanışı: bozuk satırlar atlanır ve raporlanır, sağlam ikram yazılır
        $result = app(ReservationOptionsService::class)->postServicesForDate($this->property, substr($bd, 0, 10), null);
        $this->assertSame([1, 0], [$result['amenities_posted'], $result['transports_posted']]);
        $this->assertCount(2, $result['services_skipped']);
        $this->assertStringContainsString('Bozuk ikram', $result['services_skipped'][0]);
        $this->assertStringContainsString('Bozuk araç', $result['services_skipped'][1]);
        $this->assertSame(1, DB::table('pms_postings')->where('reservation_id', $this->res->id)->where('description', 'like', 'Şampanya%')->count());
    }

    /** EKSIK-73: kat hizmetleri / F&B ikram teslim listesi (rezervasyon yetkisi olmadan); teslim ücretliyse folyoya yazar */
    public function test_amenity_delivery_list_for_housekeeping(): void
    {
        $code = $this->revenue();
        $cake = (int) DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'E73C', 'name' => 'Doğum günü pastası', 'department' => 'fnb',
            'transaction_code_id' => $code, 'price' => 400]);
        $flowers = (int) DB::table('pms_amenities')->insertGetId(['property_id' => $this->property, 'code' => 'E73F', 'name' => 'Çiçek', 'department' => 'housekeeping']);
        $bd = (string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date');
        $day = Carbon::parse($bd)->format('d.m.Y');
        foreach ([$cake, $flowers] as $a) {
            $this->actingAs($this->fom)->post($this->url('amenity'), ['amenity_id' => $a, 'deliver_date' => $day, 'cycle' => 'once', 'quantity' => 1])->assertSessionHas('status');
        }
        $hk = User::create(['username' => 'HKT1', 'name' => 'HKT', 'email' => 'hkt@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $hk->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'HKT')->value('id')]);
        $this->actingAs($hk)->get('/amenities')->assertOk()->assertSee('Doğum günü pastası')->assertSee('Çiçek')->assertSee($this->res->room->number);
        $this->actingAs($hk)->get('/amenities?department=housekeeping')->assertOk()->assertSee('Çiçek')->assertDontSee('Doğum günü pastası');
        $this->actingAs($hk)->get('/housekeeping')->assertSee('href="'.route('amenities.index').'"', false);   // menüde

        $row = (int) DB::table('pms_reservation_amenities')->where('amenity_id', $cake)->value('id');
        $this->actingAs($hk)->post("/amenities/{$row}", ['status' => 'delivered'])->assertSessionHas('status');
        $this->assertSame('delivered', DB::table('pms_reservation_amenities')->where('id', $row)->value('status'));
        $this->assertSame(400.0, (float) DB::table('pms_postings')->where('reservation_id', $this->res->id)->where('description', 'like', 'Doğum günü pastası%')->sum('amount'));

        // Yetkisiz rol görmez
        $acc = User::create(['username' => 'ACC1', 'name' => 'ACC', 'email' => 'acc@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $acc->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'ACC')->value('id')]);
        $this->actingAs($acc)->get('/amenities')->assertForbidden();
    }
}
