<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Database\Seeders\ModuleDefaultsSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19 / 4 — Advance Bill: kalan geceler şimdi yazılır, gece kapanışı tekrar yazmaz; erken çıkışta geri alınır / düzeltilir. */
class AdvanceBillTest extends DomainTestCase
{
    private Reservation $res;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(ModuleDefaultsSeeder::class);
        $type = $this->roomType('DBL', 2);
        $rate = $this->rateCode('ADV');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_2' => 1000]);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Ön, Fatura', 'nationality_code' => 'TR']);
        $svc = app(ReservationService::class);
        $r = $svc->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $type, 'rate_code_id' => $rate, 'arrival_date' => '2026-12-01',
            'departure_date' => '2026-12-05', 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id'),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id'),
        ]);
        $svc->assignRoom($r->fresh(), Room::query()->where('number', 'DBL1')->firstOrFail());
        $this->res = $svc->checkIn($r->fresh());
    }

    private function folio(): Folio
    {
        return Folio::query()->where('reservation_id', $this->res->id)->where('window', 1)->firstOrFail();
    }

    private function statuses(): array
    {
        return DB::table('pms_reservation_nights')->where('reservation_id', $this->res->id)->orderBy('stay_date')->pluck('status', 'stay_date')
            ->mapWithKeys(fn ($s, $d) => [substr($d, 0, 10) => $s])->all();
    }

    public function test_advance_bill_posts_remaining_nights_once_and_early_departure_reverses_unused(): void
    {
        $fom = User::create(['username' => 'MUDUR', 'name' => 'M', 'email' => 'm@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $fom->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOM')->value('id')]);
        $this->actingAs($fom)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertSee('data-advance-bill', false);
        $this->post("/folios/reservations/{$this->res->id}/advance-bill")->assertSessionHas('status', __('pms.adv.posted', ['n' => 4, 'amount' => '4.000,00']));
        $this->assertSame(4000.0, (float) $this->folio()->fresh()->balance);
        $this->assertSame(['2026-12-01' => 'posted', '2026-12-02' => 'posted', '2026-12-03' => 'posted', '2026-12-04' => 'posted'], $this->statuses());
        $this->assertSame(4, Posting::query()->where('source', 'advance_bill')->where('kind', 'charge')->count());
        $this->assertSame(1, DB::table('pms_audit_logs')->where('action', 'advance_bill')->count());
        $this->post("/folios/reservations/{$this->res->id}/advance-bill")->assertSessionHas('error', __('pms.adv.err_none'));

        // Gece kapanışı ön faturalı geceyi tekrar yazmaz
        app(NightAuditService::class)->run($this->property);
        $this->assertSame(4000.0, (float) $this->folio()->fresh()->balance);

        // Erken çıkış (iş günü 02.12): çıkış bugüne çekilmeden check-out reddedilir, hiçbir şey değişmez
        $this->expectsReject(fn () => app(ReservationService::class)->checkOut($this->res->fresh()), __('pms.adv.err_checkout_balance', ['n' => 3]));
        $this->assertSame(4000.0, (float) $this->folio()->fresh()->balance);

        // Misafir ödemiş; 03.12'de çıkacak: 03 ve 04 geceleri geri alınır, alacak iade edilir
        app(PostingService::class)->payment($this->folio()->fresh(), TransactionCode::query()->findOrFail($this->code('910')), 4000);
        app(ReservationService::class)->changeDates($this->res->fresh(), '2026-12-01', '2026-12-03');
        $this->assertSame(-2000.0, (float) $this->folio()->fresh()->balance);
        $this->assertSame(['2026-12-01' => 'posted', '2026-12-02' => 'posted', '2026-12-03' => 'cancelled', '2026-12-04' => 'cancelled'], $this->statuses());
        $log = DB::table('pms_audit_logs')->where('action', 'advance_bill_released')->sole();
        $this->assertEquals(['nights' => 2, 'reversed' => 2000, 'corrected' => 0], array_intersect_key(json_decode($log->new_values, true), ['nights' => 1, 'reversed' => 1, 'corrected' => 1]));

        // Yeniden uzatılırsa yeni geceler gece kapanışıyla (ya da yeni ön faturayla) yazılır
        app(ReservationService::class)->changeDates($this->res->fresh(), '2026-12-01', '2026-12-04');
        $this->assertSame('expected', $this->statuses()['2026-12-03']);   // iptal gecesi yeniden kullanılır
        app(AdvanceBillService::class)->post($this->res->fresh());
        $this->assertSame(-1000.0, (float) $this->folio()->fresh()->balance);
        $this->assertSame(1, Posting::query()->where('idempotency_key', 'like', 'advance:%:2:room')->count());
    }

    public function test_invoiced_advance_bill_gets_correction_lines_on_early_departure(): void
    {
        app(AdvanceBillService::class)->post($this->res);
        $folio = $this->folio();
        app(PostingService::class)->payment($folio->fresh(), TransactionCode::query()->findOrFail($this->code('910')), 4000);
        app(InvoiceService::class)->issue($folio->fresh(), ['name' => 'Ön Fatura'], null, true);
        $this->assertSame(0, Posting::query()->where('folio_id', $folio->id)->where('source', 'advance_bill')->whereNull('invoice_id')->count());

        app(ReservationService::class)->changeDates($this->res->fresh(), '2026-12-01', '2026-12-04');   // 04.12 gecesi kalınmayacak
        $fix = Posting::query()->where('folio_id', $folio->id)->where('kind', 'adjustment')->where('source', 'advance_bill')->sole();
        $this->assertSame([-1000.0, null], [(float) $fix->amount, $fix->invoice_id]);
        $this->assertSame(-1000.0, (float) $folio->fresh()->balance);
        $this->assertEquals(1000, json_decode(DB::table('pms_audit_logs')->where('action', 'advance_bill_released')->sole()->new_values, true)['corrected']);
    }

    public function test_reinstated_cancelled_reservation_gets_expected_nights_with_amounts(): void
    {
        // Müdür isteği: iptal edilmiş gecelerin yeniden kullanımı (revive) reinstate'i bozmasın; geceler expected ve doğru tutarlı gelir
        $svc = app(ReservationService::class);
        $other = $svc->create([
            'property_id' => $this->property, 'profile_id' => $this->res->profile_id, 'room_type_id' => $this->res->room_type_id, 'rate_code_id' => $this->res->rate_code_id,
            'arrival_date' => '2026-12-10', 'departure_date' => '2026-12-13', 'adults' => 2, 'reservation_type_id' => $this->res->reservation_type_id,
            'market_segment_id' => $this->res->market_segment_id, 'source_code_id' => $this->res->source_code_id,
        ]);
        DB::table('pms_reservation_nights')->where('reservation_id', $other->id)->where('stay_date', '2026-12-11')
            ->update(['amount' => 800, 'manual_amount' => 800, 'is_overridden' => true, 'override_source' => 'night', 'override_reason_code_id' => $this->rateReason()]);
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $svc->cancel($other->fresh(), $reason);
        $this->assertSame(['cancelled'], DB::table('pms_reservation_nights')->where('reservation_id', $other->id)->distinct()->pluck('status')->all());

        $svc->reinstate($other->fresh());
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $other->id)->orderBy('stay_date')->get();
        $this->assertSame([['2026-12-10', 'expected', 1000.0], ['2026-12-11', 'expected', 800.0], ['2026-12-12', 'expected', 1000.0]],
            $nights->map(fn ($n) => [substr($n->stay_date, 0, 10), $n->status, (float) $n->amount])->all());   // elle gece fiyatı korunur
        $this->assertSame(2800.0, (float) $other->fresh()->total_room_amount);
    }

    public function test_only_in_house(): void
    {
        $this->res->update(['status' => 'confirmed']);
        $this->expectException(ReservationException::class);
        app(AdvanceBillService::class)->post($this->res->fresh());
    }

    private function expectsReject(callable $f, string $message): void
    {
        try {
            $f();
            $this->fail('ReservationException bekleniyordu');
        } catch (ReservationException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /** Düşük (a): iletideki tutar yazılan toplamdır (oda fiyatı + fiyata ek paket), yalnız oda fiyatı değil. */
    public function test_advance_bill_message_shows_posted_total_with_add_ons(): void
    {
        $spa = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'SPA', 'name' => 'SPA', 'type' => 'addon', 'posting_rhythm' => 'every_night', 'is_included_in_rate' => false]);
        DB::table('pms_package_elements')->insert(['package_id' => $spa, 'transaction_code_id' => $this->code('130'), 'calc' => 'per_room', 'amount_adult' => 250, 'amount_child' => 0]);
        PackagePosting::attach($this->res, ['package_id' => $spa, 'quantity' => 1, 'date_from' => '2026-12-01', 'date_to' => '2026-12-04']);
        $fom = User::create(['username' => 'MUDUR', 'name' => 'M', 'email' => 'm@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $fom->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOM')->value('id')]);

        $this->actingAs($fom)->post("/folios/reservations/{$this->res->id}/advance-bill")->assertSessionHas('status', __('pms.adv.posted', ['n' => 4, 'amount' => '5.000,00']));
        $this->assertSame(5000.0, (float) $this->folio()->fresh()->balance);
    }
}
