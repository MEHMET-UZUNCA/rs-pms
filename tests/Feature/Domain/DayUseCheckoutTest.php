<?php

namespace Tests\Feature\Domain;

use App\Console\Commands\LangCheck;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\AdvanceBillService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Inventory\Models\Room;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** HATA-116: günübirlik çıkışta oda ücreti yazılır (ön faturası geri alınmaz), oda geliri ve günübirlik oda istatistiğinde sayılır. */
class DayUseCheckoutTest extends DomainTestCase
{
    private ReservationService $service;

    private int $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(ReservationService::class);
        $this->type = $this->roomType('DUS', 2);
        $this->rateCode('DAY');
        $this->flatRate('DAY', 1500, '2026-12-01', '2026-12-31');
    }

    private function book(string $arrival, string $departure, bool $dayUse): Reservation
    {
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Gunubirlik, Misafir', 'nationality_code' => 'TR']);

        return $this->service->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $this->type, 'adults' => 2, 'is_day_use' => $dayUse,
            'rate_code_id' => (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->where('code', 'DAY')->value('id'),
            'arrival_date' => $arrival, 'departure_date' => $departure,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->where('property_id', $this->property)->value('id')
                ?? DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'IND', 'name' => 'Bireysel']),
            'source_code_id' => DB::table('pms_source_codes')->where('property_id', $this->property)->value('id')
                ?? DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'DIR', 'name' => 'Doğrudan']),
        ]);
    }

    private function room(string $number): Room
    {
        return Room::query()->where('number', $number)->firstOrFail();
    }

    private function dayUse(string $room): Reservation
    {
        $r = $this->book('2026-12-01', '2026-12-01', true);
        $this->service->assignRoom($r, $this->room($room));

        return $this->service->checkIn($r->fresh());
    }

    private function pay(Reservation $r): Folio
    {
        $folio = Folio::query()->where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->payment($folio, TransactionCode::find($this->code('910')), (float) $folio->fresh()->balance);

        return $folio;
    }

    /** HATA-117: günübirlik oda çakışması iki yönde de denetlenir; aynı gün geceleyecek misafir (ayar açık, Varsayılan (Suite8)) uyarıyla kabul. */
    public function test_day_use_room_conflict_is_symmetric(): void
    {
        $stay = $this->book('2026-12-05', '2026-12-08', false);
        $this->service->assignRoom($stay, $this->room('DUS1'));
        $refused = function (Reservation $r, string $room) {
            try {
                $this->service->assignRoom($r->fresh(), $this->room($room));
                $this->fail('Dolu odaya günübirlik / konaklama atandı');
            } catch (ReservationException $e) {
                $this->assertStringContainsString($room, $e->getMessage());
            }
        };
        $refused($this->book('2026-12-06', '2026-12-06', true), 'DUS1');                 // konaklamanın ortasında günübirlik
        $this->service->assignRoom($this->book('2026-12-08', '2026-12-08', true), $this->room('DUS1'));   // çıkış günü: serbest
        $this->assertSame([], $this->service->takeWarnings());

        // Günübirlik günü aynı odaya geceleyecek misafir: uyarıyla kabul (iki yönde)
        $this->service->assignRoom($this->book('2026-12-10', '2026-12-10', true), $this->room('DUS1'));
        $this->service->assignRoom($this->book('2026-12-10', '2026-12-12', false), $this->room('DUS1'));
        $this->assertCount(1, $this->service->takeWarnings());
        $refused($this->book('2026-12-10', '2026-12-10', true), 'DUS1');                 // aynı gün ikinci günübirlik
        $refused($this->book('2026-12-11', '2026-12-13', false), 'DUS1');
        $this->service->assignRoom($this->book('2026-12-15', '2026-12-17', false), $this->room('DUS2'));
        $this->service->assignRoom($this->book('2026-12-15', '2026-12-15', true), $this->room('DUS2'));
        $this->assertCount(1, $this->service->takeWarnings());

        // Ayar kapalı: aynı gün geliş de reddedilir
        ReservationOptions::save($this->property, ['day_use_same_day_arrival' => false], null);
        $this->service->assignRoom($this->book('2026-12-20', '2026-12-20', true), $this->room('DUS2'));
        $refused($this->book('2026-12-20', '2026-12-21', false), 'DUS2');
    }

    /** HATA-117 incelemesi: uyarı anahtarı doğrulama metnini ezmesin (aynı dosyada tekrarlanan anahtar). */
    public function test_day_use_validation_and_shared_room_warning_keep_their_own_text(): void
    {
        try {
            $this->book('2026-12-01', '2026-12-02', true);
            $this->fail('Çıkışı girişten farklı günübirlik kabul edildi');
        } catch (ReservationException $e) {
            $this->assertSame('A day-use reservation departs on its arrival day.', $e->getMessage());
        }
        $this->service->assignRoom($this->book('2026-12-10', '2026-12-10', true), $this->room('DUS1'));
        $this->service->assignRoom($this->book('2026-12-10', '2026-12-12', false), $this->room('DUS1'));
        $this->assertStringStartsWith('Warning: room DUS1', $this->service->takeWarnings()[0]);
        $this->assertSame([], LangCheck::duplicateKeys((string) file_get_contents(lang_path('en/pms.php'))));
        $this->assertSame([['err.a', 3]], LangCheck::duplicateKeys("<?php return ['err' => ['a' => 1, 'b' => ['a' => 2],\n\n 'a' => 3], 'a' => 4];"));
    }

    /** HATA-119: iptal edilen günübirlik (çıkış = giriş) geri alınabilir; giriş günü geçmişse geri alınamaz. */
    public function test_cancelled_day_use_can_be_reinstated(): void
    {
        $reason = (int) DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $r = $this->book('2026-12-05', '2026-12-05', true);
        $this->service->cancel($r->fresh(), $reason);
        $back = $this->service->reinstate($r->fresh());
        $this->assertSame(['confirmed', '2026-12-05', '2026-12-05', 1], [$back->status, $back->arrival_date->toDateString(), $back->departure_date->toDateString(),
            $back->nightRows->where('status', 'expected')->count()]);

        $past = $this->book('2026-12-01', '2026-12-01', true);
        $this->service->cancel($past->fresh(), $reason);
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-02']);
        $this->expectExceptionMessage(__('pms.res.err_reinstate_dates'));
        $this->service->reinstate($past->fresh());
    }

    public function test_day_use_room_charge_is_posted_at_check_out_and_counted(): void
    {
        $r = $this->dayUse('DUS1');
        try {
            $this->service->checkOut($r->fresh());
            $this->fail('Ödenmemiş günübirlik ücretiyle çıkış yapıldı');
        } catch (ReservationException) {
        }
        // Ücret çıkış denemesinde yazıldı ve kaldı; ödeme sonrası çıkış
        $folio = $this->pay($r);
        $this->assertSame(1500.0, (float) DB::table('pms_postings')->where('folio_id', $folio->id)->where('kind', 'charge')->sum('amount'));
        $this->service->checkOut($r->fresh());
        $this->assertSame(['checked_out', 'posted'], [$r->fresh()->status, $r->nightRows()->value('status')]);
        $this->assertSame(1, DB::table('pms_postings')->where('folio_id', $folio->id)->where('kind', 'charge')->count());

        // Ön faturalı günübirlik: çıkışta ön fatura geri alınmaz
        $b = $this->dayUse('DUS2');
        app(AdvanceBillService::class)->post($b->fresh());
        $folioB = $this->pay($b);
        $this->service->checkOut($b->fresh());
        $this->assertSame(['checked_out', 'posted', 0.0], [$b->fresh()->status, $b->nightRows()->value('status'), (float) $folioB->fresh()->balance]);
        $this->assertSame(0, DB::table('pms_postings')->where('folio_id', $folioB->id)->whereNotNull('reversal_of_id')->count());

        app(NightAuditService::class)->run($this->property);
        $stats = DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'total')->first();
        $this->assertSame([0, 2], [(int) $stats->rooms_sold, (int) $stats->rooms_day_use]);
        $typeRevenue = (float) DB::table('pms_daily_statistics')->where('business_date', '2026-12-01')->where('dimension', 'room_type')->where('dimension_key', 'DUS')->value('room_revenue');
        $this->assertGreaterThan(0, $typeRevenue);   // günübirlik net oda geliri oda tipinde
        $this->assertGreaterThan(0, (float) $stats->room_revenue);
    }

    /** HATA-125: aynı gün geceleyecek misafir odaya girmişse (içeride) günübirlik o odaya verilemez; henüz gelmemişse uyarıyla verilir. */
    public function test_day_use_cannot_take_a_room_whose_same_day_guest_is_in_house(): void
    {
        $stay = $this->book('2026-12-01', '2026-12-03', false);
        $this->service->assignRoom($stay, $this->room('DUS1'));
        $this->service->checkIn($stay->fresh());
        $dayUse = $this->book('2026-12-01', '2026-12-01', true);
        try {
            $this->service->assignRoom($dayUse->fresh(), $this->room('DUS1'));
            $this->fail('İçeride misafiri olan odaya günübirlik atandı');
        } catch (ReservationException $e) {
            $this->assertStringContainsString('DUS1', $e->getMessage());
        }
        $this->assertNull($dayUse->fresh()->room_id);

        $arriving = $this->book('2026-12-01', '2026-12-02', false);   // gelmemiş aynı gün konaklama: uyarıyla kabul (HATA-117)
        $this->service->assignRoom($arriving, $this->room('DUS2'));
        $this->service->assignRoom($dayUse->fresh(), $this->room('DUS2'));
        $this->assertCount(1, $this->service->takeWarnings());
    }

    /** HATA-124: kasadan (BillingController) boş folyolu günübirlik çıkış — ücret yazılır ve reddedilen çıkışla geri alınmaz, ödenecek tutar iletide. */
    public function test_billing_check_out_keeps_day_use_charge_when_balance_refuses(): void
    {
        $this->withoutVite();
        $user = User::create(['username' => 'FOM1', 'name' => 'FOM', 'email' => 'fom@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'SUP')->value('id')]);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Europe/Nicosia'));   // resmî çıkış saatinden önce
        $r = $this->dayUse('DUS1');
        $folio = Folio::query()->where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        $this->assertSame(0.0, (float) $folio->balance);

        $this->actingAs($user)->post("/folios/reservations/{$r->id}/check-out")
            ->assertSessionHas('error', fn ($e) => str_contains($e, __('pms.billing.day_use_posted', ['amount' => '1.500,00', 'currency' => 'TRY', 'balance' => '1.500,00'])));
        $this->assertSame([1500.0, 'in_house', 'posted'], [(float) $folio->fresh()->balance, $r->fresh()->status, $r->nightRows()->value('status')]);

        // Yeniden deneme ikinci kez yazmaz; ödeme sonrası çıkış
        $this->actingAs($user)->post("/folios/reservations/{$r->id}/check-out")->assertSessionHas('error');
        $this->assertSame(1, DB::table('pms_postings')->where('folio_id', $folio->id)->where('kind', 'charge')->count());
        $this->pay($r);
        $this->actingAs($user)->post("/folios/reservations/{$r->id}/check-out")->assertRedirect(route('reservations.navigator', ['f' => 'departed']));
        $this->assertSame('checked_out', $r->fresh()->status);
    }

    /** Düşük o: günübirlik ücreti yazıldıktan sonra bakiye eksiyse (ön ödeme fazla) ileti "iade edilecek tutar" der. */
    public function test_day_use_refusal_uses_refund_wording_for_credit_balance(): void
    {
        $this->withoutVite();
        $user = User::create(['username' => 'FOM1', 'name' => 'FOM', 'email' => 'fom@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'SUP')->value('id')]);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Europe/Nicosia'));   // resmî çıkış saatinden önce
        $r = $this->dayUse('DUS1');
        $folio = Folio::query()->where('reservation_id', $r->id)->where('window', 1)->firstOrFail();
        app(PostingService::class)->payment($folio, TransactionCode::find($this->code('910')), 6600);   // ön ödeme; ücret 1.500

        $this->actingAs($user)->post("/folios/reservations/{$r->id}/check-out")
            ->assertSessionHas('error', fn ($e) => str_contains($e, __('pms.billing.day_use_posted_refund', ['amount' => '1.500,00', 'currency' => 'TRY', 'balance' => '5.100,00']))
                && ! str_contains($e, '-5.100'));
        $this->assertSame(-5100.0, (float) $folio->fresh()->balance);
    }
}
