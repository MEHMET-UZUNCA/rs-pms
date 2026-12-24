<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Services\HouseStatusService;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Services\CancellationPenaltyService;
use App\Domain\Reservations\Services\ContractExchangeRate;
use App\Domain\Reservations\Services\DepositPolicyService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Services\StayAmounts;
use App\Models\User;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Suite8 Reservation 2 → Exchange rates (otelin ayarı: girişte yenile açık, Not automatic): dövizli rezervasyonun kuru sözleşme gününün
 * fiyat kodu kurudur; gece kapanışı, proforma, ceza, depozito ve raporlar aynı kuru kullanır. Kurlar (Ratecode Rate, EUR → TRY):
 * 28.11.2026 = 40, 01.12.2026 = 44. Gece 100 EUR: sözleşme 28.11 → 4.000,00 TRY; günün kuruyla 4.400,00 olurdu.
 */
class ContractExchangeRateTest extends DomainTestCase
{
    private User $user;

    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($this->user);
        $this->rate('2026-11-28', 40);
        $this->rate('2026-12-01', 44);
        $this->res = Reservation::query()->whereHas('room', fn ($q) => $q->where('number', '1102'))->where('status', 'in_house')->firstOrFail();
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', '<', '2026-12-01')->update(['status' => 'cancelled']);
        $this->res->update(['currency_code' => 'EUR', 'fx_contract_date' => '2026-11-28']);
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'expected')->update(['currency_code' => 'EUR', 'amount' => 100, 'exchange_rate' => null]);
    }

    private function rate(string $date, float $rate): void
    {
        DB::table('pms_exchange_rates')->updateOrInsert(['property_id' => $this->property, 'currency_code' => 'EUR', 'business_date' => $date, 'rate_type' => 'day'],
            ['buy_rate' => $rate, 'sell_rate' => $rate, 'posting_rate' => $rate + 1, 'ratecode_rate' => $rate, 'cash_rate' => $rate, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function postNight(string $date = '2026-12-01'): void
    {
        $night = ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', $date)->with('reservation')->firstOrFail();
        app(NightAuditService::class)->postNight(Property::query()->findOrFail($this->property), $night, null);
    }

    private function balance(): float
    {
        return round((float) $this->res->folios()->sum('balance'), 2);
    }

    private function sqlRate(string $date): ?float
    {
        $v = DB::table('pms_reservation_nights as n')->where('n.reservation_id', $this->res->id)->where('n.stay_date', $date)
            ->selectRaw('('.ContractExchangeRate::nightSql($this->property, 'n').') AS r')->value('r');

        return $v === null ? null : (float) $v;
    }

    public function test_night_audit_proforma_penalty_deposit_and_reports_use_the_contract_rate(): void
    {
        $nights = ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'expected')->count();
        $this->assertGreaterThanOrEqual(2, $nights);

        // Proforma: 100 EUR × 40 = 4.000,00 (günün kuru 44 değil)
        $pro = app(ProformaService::class)->nightTotals($this->res->fresh());
        $this->assertSame(4000.0, $pro['2026-12-01']['amount']);
        // Depozito (1 gece) ve ceza (%100 = bütün geceler): sözleşme kuruyla
        $deposit = DB::table('pms_deposit_policies')->insertGetId(['property_id' => $this->property, 'code' => 'FX', 'name' => 'x']);
        DB::table('pms_deposit_policy_rules')->insert(['policy_id' => $deposit, 'due_type' => 'on_booking', 'due_days' => 0, 'amount_type' => 'nights', 'amount_value' => 1]);
        DB::table('pms_rate_codes')->where('id', $this->res->rate_code_id)->update(['deposit_policy_id' => $deposit]);
        $this->assertSame(4000.0, app(DepositPolicyService::class)->required($this->res->fresh())[0]['amount']);
        $policy = DB::table('pms_cancellation_policies')->insertGetId(['property_id' => $this->property, 'code' => 'FX', 'name' => 'x']);
        DB::table('pms_cancellation_policy_rules')->insert(['policy_id' => $policy, 'days_before_arrival' => 365, 'penalty_type' => 'percent', 'penalty_value' => 100, 'applies_to_no_show' => true]);
        $this->res->update(['cancellation_policy_id' => $policy]);
        $this->assertSame($nights * 4000.0, app(CancellationPenaltyService::class)->penalty($this->res->fresh())['amount']);
        // Raporların SQL'i ve House Status aynı kur
        $this->assertSame(40.0, $this->sqlRate('2026-12-01'));

        // Gece kapanışı 4.000,00 yazar; gece kuru 40 olarak saklanır
        $before = $this->balance();
        $this->postNight();
        $this->assertSame(4000.0, round($this->balance() - $before, 2));
        $this->assertSame(40.0, (float) DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-01')->value('exchange_rate'));

        // Yazılmış gece asla değişmez: sözleşme sonradan yenilense de 40 kalır; yazılmamış gece yeni kurla (44)
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => '2026-12-01']);
        $this->assertSame(40.0, $this->sqlRate('2026-12-01'));
        $this->assertSame(44.0, $this->sqlRate('2026-12-02'));
        $this->assertSame(4400.0, app(ProformaService::class)->nightTotals($this->res->fresh())['2026-12-02']['amount']);

        // Günün kuru kapanıştan önce düzeltilirse sözleşmesi bugün olan rezervasyon düzeltilmiş kuru kullanır (44 → 45)
        $this->rate('2026-12-01', 45);
        $this->assertSame(45.0, ContractExchangeRate::rate($this->res->fresh(), 'EUR', '2026-12-02'));
        $this->assertIsArray(app(HouseStatusService::class)->compute($this->property));
    }

    /** Kartın ek ücretleri (StayAmounts) ve gece kapanışı aynı kurla: sözleşme 40, günün kuru 44. */
    public function test_extra_charges_on_the_card_use_the_contract_rate_like_the_night_audit(): void
    {
        $package = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'FXEX', 'name' => 'Ek', 'type' => 'addon', 'is_included_in_rate' => false]);
        DB::table('pms_package_elements')->insert(['package_id' => $package, 'transaction_code_id' => $this->code('100'), 'amount_adult' => 10, 'calc' => 'per_room']);
        DB::table('pms_reservation_packages')->insert(['reservation_id' => $this->res->id, 'package_id' => $package, 'quantity' => 1, 'date_from' => '2026-12-01', 'date_to' => '2026-12-01']);

        $card = app(StayAmounts::class)->for($this->res->fresh())['extras']['2026-12-01'];
        $this->assertSame(400.0, $card);   // 10 EUR × 40; günün kuruyla 440 olurdu
        $this->postNight();
        $this->assertSame($card, round((float) DB::table('pms_postings')->where('package_id', $package)->sum('amount'), 2));
    }

    public function test_imported_fidelio_night_keeps_its_own_rate_until_a_contract_is_made_in_rs_pms(): void
    {
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => null]);
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'expected')->update(['exchange_rate' => 38.5]);

        // 100 EUR × 38,5 (gecenin aktarılmış kuru; günün kuru 44 uydurulmaz) = 3.850,00
        $this->assertSame(38.5, $this->sqlRate('2026-12-01'));
        $before = $this->balance();
        $this->postNight();
        $this->assertSame(3850.0, round($this->balance() - $before, 2));

        // Fidelio'dan gelmiş geceler arasında kur değişmişse her gece kendi kuruyla
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-02')->update(['exchange_rate' => 39]);
        $this->assertSame(3900.0, app(ProformaService::class)->nightTotals($this->res->fresh())['2026-12-02']['amount']);
    }

    public function test_contract_date_on_booking_and_check_in_follows_reservation_rate_code_and_global_settings(): void
    {
        $service = app(ContractExchangeRate::class);
        $this->assertSame(['refresh_at_check_in' => true, 'refresh_method' => 'not_automatic', 'refresh_value' => 0, 'refresh_day' => 1], ContractExchangeRate::settings($this->res));

        // Kayıtta sözleşme günü = iş günü
        $new = app(ReservationService::class)->create([
            'property_id' => $this->property, 'profile_id' => $this->res->profile_id, 'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-12', 'adults' => 2,
            'room_type_id' => $this->res->room_type_id, 'rate_code_id' => $this->res->rate_code_id, 'reservation_type_id' => $this->res->reservation_type_id,
            'market_segment_id' => $this->res->market_segment_id, 'source_code_id' => $this->res->source_code_id,
            'manual_amount' => 100, 'manual_reason_code_id' => DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'rate_override')->value('id'),
        ], $this->user->id);
        $this->assertSame('2026-12-01', ContractExchangeRate::date($new->fresh(), null));

        // Girişte yenile açık: giriş günü (01.12)
        $at = fn () => ContractExchangeRate::date($this->res->fresh(), null);
        $service->onCheckIn($this->res->fresh(), $this->user->id);
        $this->assertSame('2026-12-01', $at());
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_id', $this->res->id)->where('action', 'fx_contract_refreshed')->count());

        // Fiyat kodunda kapalı (refresh_exchange_at_checkin): kayıttaki kalır; açık: yenilenir; rezervasyonda kapalı: fiyat kodunu ezer
        DB::table('pms_rate_codes')->where('id', $this->res->rate_code_id)->update(['refresh_exchange_at_checkin' => false]);
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => '2026-11-28']);
        $service->onCheckIn($this->res->fresh());
        $this->assertSame('2026-11-28', $at());
        DB::table('pms_rate_codes')->where('id', $this->res->rate_code_id)->update(['refresh_exchange_at_checkin' => true]);
        $service->onCheckIn($this->res->fresh());
        $this->assertSame('2026-12-01', $at());
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => '2026-11-28', 'fx_refresh_at_check_in' => false]);
        $service->onCheckIn($this->res->fresh());
        $this->assertSame('2026-11-28', $at());

        // No contracted rate: sözleşme yok, her gece kendi gününün kuru (bugünkü davranış)
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_refresh_method' => 'no_contracted_rate']);
        $service->onCheckIn($this->res->fresh());
        $this->assertNull($at());
        $this->assertSame(44.0, $this->sqlRate('2026-12-01'));
    }

    /** Girişte yenile kapalıyken sözleşmesiz rezervasyon: yalnız iptal (proforma "cancelled") gecesinde kalmış kur aktarılmış kur sayılmaz. */
    public function test_cancelled_night_rate_does_not_block_the_contract_on_check_in(): void
    {
        $service = app(ContractExchangeRate::class);
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => null, 'fx_refresh_at_check_in' => false]);
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'cancelled')->update(['currency_code' => 'EUR', 'exchange_rate' => 38.5]);
        $service->onCheckIn($this->res->fresh());
        $this->assertSame('2026-12-01', ContractExchangeRate::date($this->res->fresh(), null));

        // Etkin gecede aktarılmış kur varsa sözleşme kurulmaz (gece kendi kuruyla kalır)
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => null]);
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('status', 'expected')->update(['exchange_rate' => 39]);
        $service->onCheckIn($this->res->fresh());
        $this->assertNull(ContractExchangeRate::date($this->res->fresh(), null));
    }

    public function test_refresh_methods_and_night_audit_refresh(): void
    {
        $due = fn (string $method, string $arrival, string $bd, int $value = 0, int $day = 1) => app(ContractExchangeRate::class)
            ->refreshDue(['refresh_method' => $method, 'refresh_value' => $value, 'refresh_day' => $day], $arrival, $bd);
        $this->assertFalse($due('not_automatic', '2026-11-01', '2026-12-01'));
        $this->assertTrue($due('monthly', '2026-01-31', '2026-02-28'));    // ayın son günü
        $this->assertTrue($due('monthly', '2026-01-31', '2026-03-31'));
        $this->assertFalse($due('monthly', '2026-01-31', '2026-03-30'));
        $this->assertFalse($due('monthly', '2026-01-31', '2026-01-31'));   // giriş günü yenileme değil
        $this->assertTrue($due('day_of_month', '2026-11-20', '2026-12-15', 15));
        $this->assertFalse($due('day_of_month', '2026-11-20', '2026-12-15', 0));
        $this->assertTrue($due('day_of_week', '2026-11-20', '2026-12-07', 0, 1));   // 07.12.2026 pazartesi
        $this->assertFalse($due('day_of_week', '2026-11-20', '2026-12-01', 0, 1));  // salı
        $this->assertTrue($due('x_days_after_arrival', '2026-12-01', '2026-12-08', 7));
        $this->assertTrue($due('x_days_after_arrival', '2026-12-01', '2026-12-15', 7));
        $this->assertFalse($due('x_days_after_arrival', '2026-12-01', '2026-12-09', 7));

        // Fiyat kodunda Monthly, giriş 01.11 → 01.12 kapanışında sözleşme 01.12 olur; gece 100 × 44 = 4.400,00 yazılır
        $this->res->update(['check_in_business_date' => '2026-11-01']);
        DB::table('pms_rate_codes')->where('id', $this->res->rate_code_id)->update(['fx_refresh_method' => 'monthly']);
        $this->assertSame(1, app(ContractExchangeRate::class)->refreshForNightAudit($this->property, '2026-12-01'));
        $this->assertSame('2026-12-01', ContractExchangeRate::date($this->res->fresh(), null));
        $before = $this->balance();
        $this->postNight();
        $this->assertSame(4400.0, round($this->balance() - $before, 2));
        // Not automatic (otelin ayarı): kapanış sözleşmeye dokunmaz
        DB::table('pms_rate_codes')->where('id', $this->res->rate_code_id)->update(['fx_refresh_method' => null]);
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => '2026-11-28']);
        $this->assertSame(0, app(ContractExchangeRate::class)->refreshForNightAudit($this->property, '2026-12-02'));
        $this->assertSame('2026-11-28', ContractExchangeRate::date($this->res->fresh(), null));
    }

    public function test_migration_sets_the_hotel_exchange_values_and_contract_of_in_house_reservations(): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $this->property, 'key' => 'global.exchange'],
            ['value' => json_encode(['refresh_at_check_in' => false, 'refresh_method' => 'no_contracted_rate']), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => null, 'check_in_business_date' => '2026-11-29']);
        $migration = require database_path('migrations/2026_12_31_160000_contract_exchange_rate.php');
        $migration->up();
        $this->assertSame(['refresh_at_check_in' => true, 'refresh_method' => 'not_automatic'],
            array_intersect_key(GlobalSettings::get($this->property, 'exchange'), ['refresh_at_check_in' => 1, 'refresh_method' => 1]));
        $this->assertSame('2026-11-29', ContractExchangeRate::date($this->res->fresh(), null));
        $audits = DB::table('pms_audit_logs')->where('auditable_type', 'settings')->where('source', 'migration')->where('note', 'like', 'global.exchange%')->count();
        $this->assertSame(1, $audits);
        $migration->up();   // bir kez
        $this->assertSame(1, DB::table('pms_audit_logs')->where('auditable_type', 'settings')->where('source', 'migration')->where('note', 'like', 'global.exchange%')->count());
    }

    /** Fiyat kodu ve rezervasyon kartında ayar: yöntemle doğrulama, yetki, denetim kaydı; genel ayar yeni fiyat kodunun varsayılanı. */
    public function test_rate_code_and_reservation_level_settings_are_editable_with_permission_and_audit(): void
    {
        GlobalSettings::save($this->property, 'exchange', ['refresh_at_check_in' => false], null);
        $this->get('/settings/rate-codes/new')->assertOk()->assertDontSee('name="refresh_exchange_at_checkin" value="1" checked', false);
        // Fiyat kodu ekranı: yöntem ve değer (ayın günü 1–31); yönteme ait olmayan gün boşaltılır
        $fields = ['name' => 'FX', 'room_transaction_code_id' => DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '100')->value('id'),
            'currency_code' => 'EUR', 'is_active' => '1', 'code' => 'FXM', 'fx_refresh_method' => 'day_of_month', 'fx_refresh_day' => 3];
        $this->post('/settings/rate-codes', $fields + ['fx_refresh_value' => 0])->assertSessionHasErrors('fx_refresh_value');
        $this->post('/settings/rate-codes', $fields + ['fx_refresh_value' => 15])->assertSessionHasNoErrors();
        $this->assertSame(['day_of_month', 15, null], array_values((array) DB::table('pms_rate_codes')->where('code', 'FXM')->first(['fx_refresh_method', 'fx_refresh_value', 'fx_refresh_day'])));
        $this->assertFalse((bool) DB::table('pms_rate_codes')->where('code', 'FXM')->value('refresh_exchange_at_checkin'));

        // Kart: sözleşme günü ve kuru (28.11.2026 · EUR = 40,0000 TRY)
        $this->get("/reservations/{$this->res->id}")->assertOk()->assertSee('data-fx-contract', false)->assertSee('28.11.2026')->assertSee('40,0000');
        $this->post("/reservations/{$this->res->id}/fx-refresh", ['fx_refresh_method' => 'day_of_month', 'fx_refresh_value' => 32])->assertSessionHasErrors('fx_refresh_value');
        $this->post("/reservations/{$this->res->id}/fx-refresh", ['fx_refresh_method' => 'day_of_week', 'fx_refresh_value' => 5, 'fx_refresh_day' => 1, 'fx_refresh_at_check_in' => '0'])
            ->assertSessionHas('status', __('pms.fxr.saved'));
        $this->assertSame(['day_of_week', null, 1, false], [$this->res->fresh()->fx_refresh_method, $this->res->fresh()->fx_refresh_value,
            (int) $this->res->fresh()->fx_refresh_day, (bool) $this->res->fresh()->fx_refresh_at_check_in]);
        $log = DB::table('pms_audit_logs')->where('auditable_id', $this->res->id)->where('action', 'fx_refresh_changed')->first();
        $this->assertSame('day_of_week', json_decode($log->new_values, true)['fx_refresh_method']);
        $this->assertSame('day_of_week', ContractExchangeRate::settings($this->res->fresh())['refresh_method']);

        // Yetkisiz kullanıcı (reservations.rate_override yok) değiştiremez
        $clerk = User::create(['username' => 'KATIP', 'name' => 'KATIP', 'email' => 'katip@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $clerk->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($clerk)->post("/reservations/{$this->res->id}/fx-refresh", ['fx_refresh_method' => 'monthly'])->assertForbidden();
    }

    /**
     * Fidelio'dan aktarılmış içerideki misafir (sözleşme günü yok, geceler 38,5): RS PMS'te 1 gece uzatılınca yeni gecenin aktarılmış kuru
     * yoktur; günün kuru (44) değil önceki gecenin kuru 38,5 kullanılır (Fidelio Not automatic: giriş kuru çıkışa dek). Kapanış, proforma ve
     * tahmin raporu aynı tutar; aynı dövizdeki ek paket de oda ile aynı kurla.
     */
    public function test_extended_night_of_an_imported_in_house_guest_keeps_the_imported_rate(): void
    {
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_contract_date' => null, 'arrival_date' => '2026-11-29', 'departure_date' => '2026-12-02']);
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', '>=', '2026-12-02')->delete();
        ReservationNight::query()->where('reservation_id', $this->res->id)->whereIn('stay_date', ['2026-11-29', '2026-11-30'])->update(['status' => 'posted', 'currency_code' => 'EUR', 'amount' => 100, 'exchange_rate' => 38.5]);
        ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-01')->update(['exchange_rate' => 38.5]);
        $this->assertSame(3, ReservationNight::query()->where('reservation_id', $this->res->id)->where('exchange_rate', 38.5)->count());

        // 1 gece uzatma (çıkış 02.12 → 03.12): yeni gece RS PMS'te kurulur, kendi kuru yok
        app(ReservationService::class)->changeDates($this->res->fresh(), '2026-11-29', '2026-12-03', $this->user->id, allowPast: true);
        $night = fn () => ReservationNight::query()->where('reservation_id', $this->res->id)->where('stay_date', '2026-12-02')->firstOrFail();
        $night()->update(['currency_code' => 'EUR', 'amount' => 100, 'exchange_rate' => null]);
        $this->assertNull($night()->exchange_rate);

        // 100 EUR × 38,5 = 3.850,00 (günün kuruyla 4.400,00 olurdu); PHP ve SQL aynı
        $this->assertSame(38.5, ContractExchangeRate::rate($this->res->fresh(), 'EUR', '2026-12-02', $night()));
        $this->assertSame(38.5, $this->sqlRate('2026-12-02'));
        // Aynı dövizde ek paket 5 EUR: (100 + 5) × 38,5 = 4.042,50
        $addon = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'FXA', 'name' => 'FX', 'type' => 'extra', 'posting_rhythm' => 'every_night', 'is_included_in_rate' => false]);
        DB::table('pms_package_elements')->insert(['package_id' => $addon, 'transaction_code_id' => DB::table('pms_transaction_codes')->where('property_id', $this->property)->where('code', '400')->value('id'),
            'calc' => 'per_room', 'amount_adult' => 5, 'amount_child' => 0, 'currency_code' => 'EUR']);
        PackagePosting::attach($this->res->fresh(), ['package_id' => $addon, 'date_from' => '2026-12-02', 'date_to' => '2026-12-02']);
        $this->assertSame(4042.5, app(ProformaService::class)->nightTotals($this->res->fresh())['2026-12-02']['amount']);

        // Tahmin raporu: gecenin geliri 3.850,00 (gecenin tutarı 0 yapılınca fark)
        $revenue = fn () => collect(app(ReportBuilder::class)->run('forecast', Property::query()->findOrFail($this->property),
            ['from' => CarbonImmutable::parse('2026-12-02'), 'to' => CarbonImmutable::parse('2026-12-02')])['rows'])->firstWhere('date', '2026-12-02')['revenue'];
        $with = $revenue();
        DB::table('pms_reservation_nights')->where('id', $night()->id)->update(['amount' => 0]);
        $this->assertEqualsWithDelta(3850.0, $with - $revenue(), 0.001);
        DB::table('pms_reservation_nights')->where('id', $night()->id)->update(['amount' => 100]);

        // Gece kapanışı da 4.042,50 yazar ve gece kuru 38,5 saklanır
        $before = $this->balance();
        $this->postNight('2026-12-02');
        $this->assertSame(4042.5, round($this->balance() - $before, 2));
        $this->assertSame(38.5, (float) $night()->exchange_rate);

        // No contracted rate: önceki gecenin kuru alınmaz, gecenin gününün kuru
        DB::table('pms_reservation_nights')->where('id', $night()->id)->update(['status' => 'expected', 'exchange_rate' => null]);
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['fx_refresh_method' => 'no_contracted_rate']);
        $this->assertSame(44.0, ContractExchangeRate::rate($this->res->fresh(), 'EUR', '2026-12-02', $night()));
        $this->assertSame(44.0, $this->sqlRate('2026-12-02'));
    }

    /** Rezervasyon seçenekleri → Kur ve Politikalar sekmeleri: kaydet, yeniden aç; Day of month değeri genel ayarda da 1–31. */
    public function test_exchange_and_policies_tabs_save_and_validate_the_value_by_method(): void
    {
        $put = fn (array $data) => $this->put('/settings/reservation-options', $data);
        $put(['tab' => 'exchange', 'refresh_at_check_in' => '1', 'refresh_method' => 'day_of_month', 'refresh_value' => '32', 'refresh_day' => '1'])->assertSessionHasErrors('refresh_value');
        $put(['tab' => 'exchange', 'refresh_at_check_in' => '1', 'refresh_method' => 'day_of_month', 'refresh_value' => '', 'refresh_day' => '1'])->assertSessionHasErrors('refresh_value');
        $put(['tab' => 'exchange', 'refresh_at_check_in' => '1', 'refresh_method' => 'day_of_month', 'refresh_value' => '15', 'refresh_day' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['refresh_at_check_in' => true, 'refresh_method' => 'day_of_month', 'refresh_value' => 15, 'refresh_day' => '1'], GlobalSettings::get($this->property, 'exchange'));
        // Gizlenen değer yönteme ait değilse 0 (Not automatic'te 99 gönderilse de)
        $put(['tab' => 'exchange', 'refresh_at_check_in' => '1', 'refresh_method' => 'not_automatic', 'refresh_value' => '99', 'refresh_day' => '3'])->assertSessionHasNoErrors();
        $this->assertSame(0, GlobalSettings::value($this->property, 'exchange', 'refresh_value'));
        $this->get('/settings/reservation-options?tab=exchange')->assertOk()->assertSee(__('pms.global.o.refresh_method.not_automatic'));

        $put(['tab' => 'policies', 'deposit_action' => 'none', 'cancellation_action' => 'automatic', 'cancellation_text' => 'Iptal', 'no_show_action' => 'automatic', 'no_show_text' => '',
            'penalty_transaction_code' => '105'])->assertSessionHasNoErrors();
        $this->assertSame(['deposit_action' => 'none', 'deposit_disable_existing' => false, 'cancellation_action' => 'automatic', 'cancellation_text' => 'Iptal',
            'no_show_action' => 'automatic', 'no_show_text' => null], GlobalSettings::get($this->property, 'policies'));
        $this->get('/settings/reservation-options?tab=policies')->assertOk()->assertSee('Iptal')->assertDontSee('night_audit_no_show_penalty');
    }
}
