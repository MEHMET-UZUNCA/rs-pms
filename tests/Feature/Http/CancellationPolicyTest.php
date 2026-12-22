<?php

namespace Tests\Feature\Http;

use App\Domain\Core\Services\TaxCalculator;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\CancellationPenaltyService;
use App\Domain\Reservations\Services\DepositService;
use App\Domain\Reservations\Services\NoShowPenalty;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Domain\DomainTestCase;

/** SORU-19/1: iptal ve depozito politikaları — tanım ekranı, kayıtta depozito talebi, iptal penceresinde ceza (folyoya yazma, değiştirme). */
class CancellationPolicyTest extends DomainTestCase
{
    private User $admin;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // iş günü 01.12.2026
        $this->admin = $this->user('ADMIN', 'admin');
        $this->clerk = $this->user('KATIP', 'FOA');
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function id(string $table, string $code): int
    {
        return (int) DB::table($table)->where('property_id', $this->property)->where('code', $code)->value('id');
    }

    /** Ekrandan politika + kurallar; BAR fiyat koduna bağlanır. */
    private function policies(): void
    {
        $this->actingAs($this->admin)->post('/settings/policies/cancellation', ['code' => 'cx7', 'name' => '7 gün'])->assertSessionHas('status');
        $cx = $this->id('pms_cancellation_policies', 'CX7');
        $this->actingAs($this->admin)->post("/settings/policies/cancellation/{$cx}/rules", ['days_before_arrival' => 7, 'penalty_type' => 'nights', 'penalty_value' => '1'])->assertSessionHas('status');
        $this->actingAs($this->admin)->post("/settings/policies/cancellation/{$cx}/rules", ['days_before_arrival' => 1, 'hour' => '18:00', 'penalty_type' => 'percent', 'penalty_value' => '100', 'applies_to_no_show' => 1])->assertSessionHas('status');
        $this->actingAs($this->admin)->post("/settings/policies/cancellation/{$cx}/rules", ['days_before_arrival' => 1, 'penalty_type' => 'percent', 'penalty_value' => '150'])->assertSessionHasErrors('penalty_value');
        $this->actingAs($this->admin)->post('/settings/policies/deposit', ['code' => 'dp', 'name' => 'Ön ödeme'])->assertSessionHas('status');
        $dp = $this->id('pms_deposit_policies', 'DP');
        $this->actingAs($this->admin)->post("/settings/policies/deposit/{$dp}/rules", ['due_type' => 'on_booking', 'amount_type' => 'nights', 'amount_value' => '1'])->assertSessionHas('status');
        $this->actingAs($this->admin)->post("/settings/policies/deposit/{$dp}/rules", ['due_type' => 'days_before_arrival', 'due_days' => 3, 'amount_type' => 'percent', 'amount_value' => '50'])->assertSessionHas('status');
        DB::table('pms_rate_codes')->where('id', $this->id('pms_rate_codes', 'BAR'))->update(['cancellation_policy_id' => $cx, 'deposit_policy_id' => $dp]);

        $this->actingAs($this->admin)->get('/settings/policies?type=deposit')->assertOk()->assertSee('DP')->assertSee('BAR');
        $this->actingAs($this->clerk)->get('/settings/policies')->assertForbidden();
        $this->actingAs($this->admin)->delete("/settings/policies/cancellation/{$cx}")->assertSessionHas('error');   // fiyat kodunda kullanılıyor
    }

    private function book(string $last = 'Politika'): Reservation
    {
        $this->actingAs($this->admin)->post('/reservations', [
            'last_name' => $last, 'first_name' => 'Test', 'arrival_date' => '10.12.2026', 'departure_date' => '13.12.2026', 'adults' => 2, 'children' => 0,
            'room_type_id' => $this->id('pms_room_types', 'YSU'), 'rate_code_id' => $this->id('pms_rate_codes', 'BAR'), 'manual_amount' => '1000', 'manual_reason_code_id' => $this->rateReason(),
            'reservation_type_id' => $this->id('pms_reservation_types', 'GTD'), 'market_segment_id' => $this->id('pms_market_segments', 'IND'),
            'source_code_id' => $this->id('pms_source_codes', 'DIR'), 'guarantee_type' => 'none',
        ])->assertSessionHasNoErrors();

        return Reservation::whereHas('profile', fn ($q) => $q->where('last_name', $last))->firstOrFail();
    }

    private function requests(Reservation $r): array
    {
        return DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->orderBy('id')->get()
            ->map(fn ($d) => [$d->due_date, (float) $d->amount, $d->status])->all();
    }

    public function test_deposit_requests_follow_policy_and_keep_paid(): void
    {
        $this->assertTrue(Schema::hasColumn('pms_deposit_requests', 'deposit_rule_id'));
        $this->policies();
        $r = $this->book();   // 3 gece × 1000
        $this->assertSame([['2026-12-01', 1000.0, 'pending'], ['2026-12-07', 1500.0, 'pending']], $this->requests($r));
        $this->assertSame(2500.0, (float) $r->fresh()->deposit_required);

        // Elle açılan talep politikadan bağımsız kalır; ilk talep ödenir
        app(DepositService::class)->request($r, '2026-12-05', 200, 'TRY');
        $first = DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->orderBy('id')->value('id');
        app(DepositService::class)->setStatus($r, $first, 'paid');

        // Tarih değişikliği (4 gece, geliş 08.12): ödenmiş talebe dokunulmaz, bekleyen yeniden hesaplanır
        app(ReservationService::class)->changeDates($r->fresh(), '2026-12-08', '2026-12-12', $this->admin->id);
        $this->assertSame([['2026-12-01', 1000.0, 'paid'], ['2026-12-05', 2000.0, 'pending'], ['2026-12-05', 200.0, 'pending']], $this->requests($r));
        $this->assertSame(2200.0, (float) $r->fresh()->deposit_required);

        // Aynı veriyle yeniden kayıt: değişiklik yok (denetim kaydı yazılmaz)
        $audits = DB::table('pms_audit_logs')->where('action', 'deposit_policy_applied')->count();
        app(ReservationService::class)->update($r->fresh(), ['adults' => 2], $this->admin->id);
        $this->assertSame($audits, DB::table('pms_audit_logs')->where('action', 'deposit_policy_applied')->count());
    }

    public function test_cancel_penalty_shown_posted_and_overridden(): void
    {
        $this->policies();
        $r = $this->book();   // geliş 10.12, iş günü 01.12: 7 gün kuralı (son an 03.12) henüz geçmedi
        $svc = app(CancellationPenaltyService::class);
        $this->assertNull($svc->penalty($r));
        $this->assertSame(3000.0, $svc->penalty($r, true)['amount']);   // no-show: %100
        DB::table('pms_reservations')->where('id', $r->id)->update(['arrival_date' => '2026-12-05', 'departure_date' => '2026-12-08']);
        $r->refresh();
        $this->assertSame(1000.0, $svc->penalty($r)['amount']);   // 7 gün kuralı: 1 gece

        $this->actingAs($this->clerk)->get("/reservations/{$r->id}/cancel-penalty")->assertOk()->assertSee('1.000,00')->assertDontSee('penalty_reason');
        $this->actingAs($this->admin)->get('/reservations?f=upcoming&arrival=05.12.2026')->assertOk();
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');

        // Yetkisiz kullanıcının girdiği tutar dikkate alınmaz: hesaplanan ceza yazılır
        $this->actingAs($this->clerk)->post("/reservations/{$r->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1, 'post_penalty' => 1, 'penalty_amount' => '0'])
            ->assertSessionHas('status');
        $posting = DB::table('pms_postings')->where('reservation_id', $r->id)->where('source', 'cancellation_penalty')->first();
        $this->assertSame([1000.0, '105'], [(float) $posting->amount, DB::table('pms_transaction_codes')->where('id', $posting->transaction_code_id)->value('code')]);
        $this->assertSame('cancelled', $r->fresh()->status);
        $this->assertSame([], DB::table('pms_deposit_requests')->where('reservation_id', $r->id)->where('status', 'pending')->pluck('id')->all());
    }

    public function test_override_requires_reason_and_unchecked_is_logged(): void
    {
        $this->policies();
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $a = $this->book();
        DB::table('pms_reservations')->where('id', $a->id)->update(['arrival_date' => '2026-12-05', 'departure_date' => '2026-12-08']);

        $this->actingAs($this->admin)->get("/reservations/{$a->id}/cancel-penalty")->assertSee('penalty_reason');
        $this->actingAs($this->admin)->post("/reservations/{$a->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1, 'post_penalty' => 1, 'penalty_amount' => '0'])
            ->assertSessionHasErrors('penalty_reason');
        $this->assertNotSame('cancelled', $a->fresh()->status);
        $this->actingAs($this->admin)->post("/reservations/{$a->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1, 'post_penalty' => 1,
            'penalty_amount' => '0', 'penalty_reason' => 'Müdür onayı'])->assertSessionHas('status');
        $this->assertFalse(DB::table('pms_postings')->where('reservation_id', $a->id)->exists());
        // kutu işaretli + tutar 0 + neden = sıfırlama: eylem _skipped (ceza kaydı ve "cancellation_penalty" eylemi yok)
        $log = DB::table('pms_audit_logs')->where('auditable_id', $a->id)->where('action', 'cancellation_penalty_skipped')->first();
        $this->assertSame('Müdür onayı', $log->note);
        $this->assertFalse(DB::table('pms_audit_logs')->where('auditable_id', $a->id)->where('action', 'cancellation_penalty')->exists());

        // Yetkili kullanıcı "folyoya yaz"ı kaldırırsa = cezayı sıfırlar: neden zorunlu, neden ve kullanıcı denetim kaydında
        $b = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // geliş 03.12, 7 gün kuralı
        $this->actingAs($this->admin)->post("/reservations/{$b->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1])->assertSessionHasErrors('penalty_reason');
        $this->assertNotSame('cancelled', $b->fresh()->status);
        $this->actingAs($this->admin)->post("/reservations/{$b->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1, 'penalty_reason' => 'Sadık misafir'])
            ->assertSessionHas('status');
        $this->assertFalse(DB::table('pms_postings')->where('reservation_id', $b->id)->where('source', 'cancellation_penalty')->exists());
        $log = DB::table('pms_audit_logs')->where('auditable_id', $b->id)->where('action', 'cancellation_penalty_skipped')->first();
        $this->assertSame(['Sadık misafir', $this->admin->id, 'ADMIN'], [$log->note, (int) $log->user_id, json_decode($log->new_values, true)['user']]);
    }

    public function test_clerk_cannot_skip_penalty_and_zero_penalty_hides_box(): void
    {
        $this->policies();
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // geliş 03.12, 7 gün kuralı

        // Yetkisizde kutu kilitli ve işaretli
        $this->actingAs($this->clerk)->get("/reservations/{$r->id}/cancel-penalty")->assertSee('data-post-penalty', false)->assertSee('disabled', false);
        $this->actingAs($this->admin)->get("/reservations/{$r->id}/cancel-penalty")->assertSee('data-post-penalty', false)->assertDontSee('disabled', false);
        // Kutu gönderilmese de (kaldırılmış gibi) ceza yazılır; neden istenmez
        $this->actingAs($this->clerk)->post("/reservations/{$r->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1])->assertSessionHas('status');
        $night = (float) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->value('amount');
        $this->assertSame($night, (float) DB::table('pms_postings')->where('reservation_id', $r->id)->where('source', 'cancellation_penalty')->value('amount'));

        // Ceza 0: kutu gösterilmez, kayıt atılmaz
        $z = $this->book();   // geliş 10.12: henüz kural geçerli değil
        $this->actingAs($this->clerk)->get("/reservations/{$z->id}/cancel-penalty")->assertDontSee('data-post-penalty', false)->assertSee(__('pms.pol.no_penalty'));
        $this->actingAs($this->admin)->get("/reservations/{$z->id}/cancel-penalty")->assertDontSee('data-post-penalty', false);
        $this->actingAs($this->clerk)->post("/reservations/{$z->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1, 'post_penalty' => 1])->assertSessionHas('status');
        $this->assertFalse(DB::table('pms_postings')->where('reservation_id', $z->id)->exists());
    }

    /** pms_audit_logs.action VARCHAR(30): MariaDB'de uzun eylem adı eklemeyi bozar ve Audit::record hatayı yutar (SQLite uzunluğa bakmaz). */
    /** HATA-118: geri alımda ceza sorulur (varsayılan geri al, neden zorunlu, kasa düzeltme yetkisi); ceza aynı rezervasyona iki kez yazılmaz. */
    public function test_reinstate_asks_to_reverse_penalty_and_penalty_is_never_charged_twice(): void
    {
        $this->policies();
        $r = $this->book();
        DB::table('pms_reservations')->where('id', $r->id)->update(['arrival_date' => '2026-12-05', 'departure_date' => '2026-12-08']);
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $cancel = fn () => $this->actingAs($this->admin)->post("/reservations/{$r->id}/cancel", ['reason_code_id' => $reason])->assertSessionHas('status');
        $live = fn () => app(CancellationPenaltyService::class)->livePostings($r->fresh())->pluck('amount')->map(fn ($a) => (float) $a)->all();
        $cancel();
        $this->assertSame([1000.0], $live());
        $this->flatRate('BAR', 1000);   // geri alımda geceler fiyat kodundan yeniden kurulur

        // Önce sorulur; yetkisi olmayan kullanıcıya geri alma seçeneği gösterilmez
        $this->actingAs($this->clerk)->post("/reservations/{$r->id}/reinstate")->assertSessionHas('reinstate_penalty', fn ($p) => $p['can_reverse'] === false && $p['amount'] === '1.000,00');
        $this->assertSame('cancelled', $r->fresh()->status);
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/reinstate")->assertSessionHas('reinstate_penalty', fn ($p) => $p['can_reverse'] === true);
        $this->actingAs($this->admin)->get('/reservations')->assertSee('data-reinstate-penalty', false);

        // Ceza bırakılarak geri alınır; ikinci iptal yeniden ceza yazmaz
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/reinstate", ['penalty_decision' => 1])->assertSessionHas('status');
        $this->assertSame([1000.0], $live());
        $cancel();
        $this->assertSame([1000.0], $live());
        $this->assertSame(1, DB::table('pms_postings')->where('reservation_id', $r->id)->where('source', 'cancellation_penalty')->count());

        // Geri alırken ceza da geri alınır: neden zorunlu
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/reinstate", ['penalty_decision' => 1, 'reverse_penalty' => 1])
            ->assertSessionHas('error', 'Enter a reason or a note to reverse the penalty.');
        $this->assertSame('cancelled', $r->fresh()->status);
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/reinstate", ['penalty_decision' => 1, 'reverse_penalty' => 1, 'penalty_note' => 'Misafir geri döndü'])
            ->assertSessionHas('status');
        $this->assertSame([], $live());
        $this->assertNotSame('cancelled', $r->fresh()->status);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('action', 'penalty_reversed_on_reinstate')->exists());
    }

    public function test_audit_action_names_fit_the_column(): void
    {
        $long = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->getExtension() === 'php' && preg_match_all("/Audit::record\\([^;]*?,[^;]*?,\\s*'([a-z_]+)'/s", file_get_contents($file->getPathname()), $m)) {
                $long = array_merge($long, array_filter($m[1], fn ($a) => strlen($a) > 30));
            }
        }
        $this->assertSame([], $long);
    }

    /**
     * HATA-145: ceza gecenin vergi dahil tutarıdır; ceza kodu "vergi hariç" olsa da vergi ikinci kez eklenmez (net + KDV olarak ayrışır).
     * İptal penceresi, elle ceza, gece kapanışının no-show cezası ve sabit tutarlı kural aynı yoldan: ekranda görünen = folyoya yazılan.
     */
    public function test_tax_exclusive_penalty_code_does_not_add_tax_twice(): void
    {
        $this->policies();
        $reason = DB::table('pms_reason_codes')->where('property_id', $this->property)->where('category', 'cancellation')->value('id');
        $penalties = app(CancellationPenaltyService::class);
        $code = $penalties->code($this->property);
        $code->update(['is_tax_inclusive' => false]);
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();   // geliş 03.12, 7 gün kuralı: ilk gece
        $night = (float) DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->orderBy('stay_date')->value('amount');
        $split = app(TaxCalculator::class)->split($code->fresh(), $night, CarbonImmutable::parse('2026-12-01'));
        $this->assertGreaterThan(0.0, (float) $split['tax']);
        $shown = number_format($night, 2, ',', '.');
        $this->actingAs($this->admin)->get("/reservations/{$r->id}/cancel-penalty")->assertOk()->assertSee('value="'.$shown.'"', false)->assertSee(__('pms.pol.tax_included'));
        $posting = fn (Reservation $r, string $source) => DB::table('pms_postings')->where('reservation_id', $r->id)->where('source', $source)->sole();

        // iptal penceresi, değiştirilmeden: folyoda gecenin vergi dahil tutarı, net + KDV
        $this->actingAs($this->admin)->post("/reservations/{$r->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1, 'post_penalty' => 1, 'penalty_amount' => $shown])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $p = $posting($r, 'cancellation_penalty');
        $this->assertSame($night, (float) $p->amount);
        $this->assertGreaterThan(0.0, (float) $p->tax_amount);
        $this->assertEqualsWithDelta($night, (float) $p->net_amount + (float) $p->tax_amount, 0.005);

        // elle yazılan tutar da vergi dahildir
        $b = $this->book();
        $this->actingAs($this->admin)->post("/reservations/{$b->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1, 'post_penalty' => 1, 'penalty_amount' => '500,00',
            'penalty_reason' => 'Anlaşma'])->assertSessionHas('status');
        $this->assertSame(500.0, (float) $posting($b, 'cancellation_penalty')->amount);

        // gece kapanışının no-show cezası (kural: konaklamanın %100'ü): gecelerin vergi dahil toplamı
        $c = $this->book('Noshow');
        $sum = (float) DB::table('pms_reservation_nights')->where('reservation_id', $c->id)->sum('amount');
        DB::table('pms_reservations')->where('id', $c->id)->update(['status' => 'no_show']);
        $this->assertSame($sum, $penalties->penalty($c->fresh(), true)['amount']);
        app(NoShowPenalty::class)->apply($c->fresh());
        $this->assertSame($sum, (float) $posting($c, 'no_show_penalty')->amount);

        // sabit tutarlı kural: ekranda görünen = folyoya yazılan
        DB::table('pms_cancellation_policy_rules')->where('days_before_arrival', 7)->update(['days_before_arrival' => 30, 'penalty_type' => 'amount', 'penalty_value' => 750]);
        $d = $this->book('Sabit');   // geliş 10.12: 30 gün kuralı geçerli
        $this->assertSame(750.0, $penalties->penalty($d)['amount']);
        $this->actingAs($this->admin)->get("/reservations/{$d->id}/cancel-penalty")->assertSee('value="750,00"', false);
        $this->actingAs($this->admin)->post("/reservations/{$d->id}/cancel", ['reason_code_id' => $reason, 'penalty_shown' => 1, 'post_penalty' => 1, 'penalty_amount' => '750,00'])
            ->assertSessionHasNoErrors();
        $this->assertSame(750.0, (float) $posting($d, 'cancellation_penalty')->amount);
    }
}
