<?php

namespace Tests\Feature\Simphony;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Pos\Simphony\Frame;
use App\Domain\Pos\Simphony\MessageHandler;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\AllowanceService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Paket harcama hakkı (Suite8 allowance): gece kapanışı hakkı açar, Simphony çeki haktan düşer (aşan kısım misafire), iptal hakkı geri
 * verir, kullanılmayan kısım sonraki gece kapanışında otelde kalır (forfeit) ya da misafire alacak (credit).
 */
class PackageAllowanceTest extends DomainTestCase
{
    private const SRC = '000000006MF_ENH          ';

    private int $interface;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->interface = (int) DB::table('pms_pos_interfaces')->where('system', 'simphony')->value('id');
    }

    private function check(array $sales, array $discounts, string $check, float $amount): Frame
    {
        $pad = fn (array $v, int $n) => array_map(fn ($i) => number_format((float) ($v[$i] ?? 0), 2, '.', ''), range(1, $n));
        $body = [number_format($amount, 2, '.', ''), '16', ...$pad($sales, 16), '16', ...$pad($discounts, 16), '14', ...$pad([], 14),
            '63', ...$pad([1 => array_sum($sales) + array_sum($discounts)], 63), $check, '1010', '1', '15', '2', '20261201', '11:36:46', '0.00'];
        $seq = str_pad((string) (++$this->seq % 100), 2, '0', STR_PAD_LEFT);
        $raw = (new Frame(self::SRC, $seq, false, 'IFC_CHG_PST', ['1102', str_pad('1102/YILMAZ', 40), 'S1', '601', ...$body]))->encode();

        return Frame::decode(app(MessageHandler::class)->handleRaw($this->interface, $raw));
    }

    private function guest(): Reservation
    {
        return Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail();
    }

    private function balance(): float
    {
        return round((float) $this->guest()->folios()->sum('balance'), 2);
    }

    /** RVC 15'in outlet'ine 300 TL oda başı hak; gecenin pansiyonu bu paket. */
    private function grant(string $unused): object
    {
        $outlet = (int) DB::table('pms_outlets')->where('property_id', $this->property)->where('simphony_rvc_number', 15)->value('id');
        $this->assertGreaterThan(0, $outlet);
        $package = DB::table('pms_packages')->insertGetId(['property_id' => $this->property, 'code' => 'ALW', 'name' => 'Allowance', 'type' => 'board',
            'posting_rhythm' => 'every_night', 'is_included_in_rate' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_package_elements')->insert(['package_id' => $package, 'transaction_code_id' => $this->code('820'), 'calc' => 'per_room',
            'amount_adult' => 300, 'amount_child' => 0, 'is_allowance' => true, 'outlet_id' => $outlet, 'allowance_unused' => $unused]);
        $night = ReservationNight::query()->where('reservation_id', $this->guest()->id)->where('stay_date', '2026-12-01')->where('status', 'expected')->firstOrFail();
        $night->update(['package_id' => $package]);
        app(NightAuditService::class)->postNight(Property::query()->findOrFail($this->property), $night->fresh(), null);

        return DB::table('pms_reservation_allowances')->where('reservation_id', $this->guest()->id)->sole();
    }

    public function test_check_uses_allowance_overspend_is_charged_and_void_gives_it_back(): void
    {
        $allowance = $this->grant('forfeit');
        $this->assertSame([300.0, 0.0, 'open'], [(float) $allowance->amount, (float) $allowance->used, $allowance->status]);
        $before = $this->balance();

        // 600 net çek (670 yiyecek, −70 indirim): 300 hak, 300 misafire
        $this->assertSame(['N', 'P'], array_slice($this->check([1 => 670], [1 => -70], '9101', 600)->fields, 0, 2));
        $this->assertSame(round($before + 300, 2), $this->balance());
        $this->assertSame(300.0, (float) DB::table('pms_reservation_allowances')->where('id', $allowance->id)->value('used'));
        $this->assertSame([-300.0], DB::table('pms_postings')->where('kind', 'allowance')->pluck('amount')->map(fn ($a) => (float) $a)->all());

        // Çek iptali: kullanılan hak geri gelir, misafirin borcu eski hâline döner
        $this->check([1 => -670], [1 => 70], '9101', -600);
        $this->assertSame($before, $this->balance());
        $this->assertSame(0.0, (float) DB::table('pms_reservation_allowances')->where('id', $allowance->id)->value('used'));

        // Hak içinde kalan çek: misafire borç yok
        $this->check([1 => 200], [], '9102', 200);
        $this->assertSame($before, $this->balance());

        // Sonraki gece kapanışı: kullanılmayan 100 otelde kalır (forfeit), kayıt yazılmaz
        app(AllowanceService::class)->settle('2026-12-02', null, $this->property);
        $row = DB::table('pms_reservation_allowances')->where('id', $allowance->id)->first();
        $this->assertSame(['settled', 100.0, null], [$row->status, (float) $row->settled_amount, $row->settled_posting_id]);
        $this->assertSame($before, $this->balance());
        $this->assertTrue(DB::table('pms_audit_logs')->where('action', 'allowance_forfeited')->exists());

        // Kapanan hak artık kullanılmaz
        $this->check([1 => 50], [], '9103', 50);
        $this->assertSame(round($before + 50, 2), $this->balance());
    }

    /** HATA-129 (Suite8 çek bazında): kısmi iptal önce o çekte misafirin ödediği kısmı azaltır, kalanı hakka döner. */
    public function test_void_reduces_guest_paid_part_of_the_check_before_returning_allowance(): void
    {
        $allowance = $this->grant('forfeit');
        $before = $this->balance();
        $used = fn () => (float) DB::table('pms_reservation_allowances')->where('id', $allowance->id)->value('used');

        // 400 çek: 300 hak + 100 misafir
        $this->check([1 => 400], [], '7300002', 400);
        $this->assertSame([300.0, round($before + 100, 2)], [$used(), $this->balance()]);

        // 150 iptal: 100 misafirin payından, 50 hakka
        $this->check([1 => -150], [], '7300002', -150);
        $this->assertSame([250.0, $before], [$used(), $this->balance()]);

        // Kalan 250 iptal: çekte misafir payı kalmadı, tümü hakka döner
        $this->check([1 => -250], [], '7300002', -250);
        $this->assertSame([0.0, $before], [$used(), $this->balance()]);
        $this->assertSame(0.0, round((float) DB::table('pms_postings')->where('kind', 'allowance')->sum('amount'), 2));

        // Hak içinde kalan çekin iptali (misafir payı yok) hakkı aynen geri verir
        $this->check([1 => 120], [], '7300003', 120);
        $this->check([1 => -120], [], '7300003', -120);
        $this->assertSame([0.0, $before], [$used(), $this->balance()]);
    }

    public function test_unused_allowance_credited_to_guest_when_element_says_so(): void
    {
        $allowance = $this->grant('credit');
        $before = $this->balance();
        $this->check([1 => 120], [], '9201', 120);
        $this->assertSame($before, $this->balance());

        app(AllowanceService::class)->settle('2026-12-02', null, $this->property);
        $row = DB::table('pms_reservation_allowances')->where('id', $allowance->id)->first();
        $this->assertSame(['settled', 180.0], [$row->status, (float) $row->settled_amount]);
        $this->assertSame(-180.0, (float) DB::table('pms_postings')->where('id', $row->settled_posting_id)->value('amount'));
        $this->assertSame(round($before - 180, 2), $this->balance());

        // Yeniden kapatma çift alacak yazmaz
        app(AllowanceService::class)->settle(null, $this->guest()->id);
        $this->assertSame(round($before - 180, 2), $this->balance());
    }

    /** HATA-127: "credit" hakkı olan misafir kasadan çıkabilir — alacak çıkıştan önce ayrı yazılır, reddedilen çıkışta kalır, iade tutarı iletide. */
    public function test_billing_check_out_with_credit_allowance_shows_refund_and_succeeds_after_refund(): void
    {
        $this->withoutVite();
        $user = User::create(['username' => 'FOM1', 'name' => 'FOM', 'email' => 'fom@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'SUP')->value('id')]);
        $allowance = $this->grant('credit');
        $this->check([1 => 120], [], '9202', 120);
        $cash = TransactionCode::query()->findOrFail($this->code('910'));
        foreach ($this->guest()->folios()->where('status', 'open')->get() as $folio) {
            if (abs((float) $folio->balance) >= 0.005) {
                app(PostingService::class)->payment($folio, $cash, (float) $folio->balance);
            }
        }
        $this->assertSame(0.0, $this->balance());
        $r = $this->guest();
        $checkOut = fn () => $this->actingAs($user)->post("/folios/reservations/{$r->id}/check-out", ['alerts_seen' => '1']);

        $checkOut()->assertSessionHas('error', fn ($e) => str_contains($e, __('pms.billing.allowance_credited_refund', ['amount' => '180,00', 'currency' => 'TRY', 'balance' => '180,00'])));
        $this->assertSame(['in_house', -180.0], [$r->fresh()->status, $this->balance()]);
        $this->assertSame('settled', DB::table('pms_reservation_allowances')->where('id', $allowance->id)->value('status'));

        // Yeniden deneme ikinci alacak yazmaz; iade sonrası çıkış
        $checkOut()->assertSessionHas('error');
        $this->assertSame(-180.0, $this->balance());
        $folio = Folio::query()->whereKey(DB::table('pms_reservation_allowances')->where('id', $allowance->id)->value('folio_id'))->firstOrFail();
        app(PostingService::class)->payment($folio, $cash, -180);
        $checkOut()->assertRedirect(route('reservations.navigator', ['f' => 'departed']));
        $this->assertSame('checked_out', $r->fresh()->status);
    }
}
