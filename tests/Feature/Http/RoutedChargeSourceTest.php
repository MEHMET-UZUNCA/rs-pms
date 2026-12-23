<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\CommissionService;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Cashiering\Services\RebateService;
use App\Domain\Cashiering\Support\PostingSource;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-160: ana folyoya / başka rezervasyona yönlendirilen oda ücretinde kaynak oda ve misafir (ekran, folyo baskısı, fatura). */
class RoutedChargeSourceTest extends DomainTestCase
{
    private Folio $master;

    private Reservation $r;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);

        $type = $this->roomType('DBL', 2);
        $rate = $this->rateCode();
        $this->flatRate('BAR', 1000);
        $id = $this->reservation($type, $rate, '2026-12-01', 3, 'in_house');
        DB::table('pms_reservations')->where('id', $id)->update(['room_id' => DB::table('pms_rooms')->where('number', 'DBL2')->value('id')]);
        $this->r = Reservation::findOrFail($id);
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $day) {
            DB::table('pms_reservation_nights')->updateOrInsert(['reservation_id' => $id, 'stay_date' => $day], ['property_id' => $this->property, 'room_type_id' => $type, 'charge_room_type_id' => $type,
                'room_id' => $this->r->room_id, 'rate_code_id' => $rate, 'adults' => 1, 'amount' => 1000, 'net_amount' => 1000, 'currency_code' => 'TRY', 'status' => 'expected', 'market_segment_id' => $this->r->market_segment_id]);
        }
        $this->master = Folio::create(['property_id' => $this->property, 'window' => 1, 'type' => 'master', 'status' => 'open', 'opened_business_date' => '2026-12-01', 'folio_number' => 'M-1', 'name' => 'Grup', 'balance' => 0]);
        Folio::query()->where('reservation_id', $id)->where('window', 1)->first()
            ?? Folio::create(['property_id' => $this->property, 'reservation_id' => $id, 'window' => 1, 'type' => 'guest', 'status' => 'open', 'opened_business_date' => '2026-12-01', 'folio_number' => 'G-1', 'balance' => 0]);
        DB::table('pms_routing_rules')->insert(['property_id' => $this->property, 'source_reservation_id' => $id, 'target_type' => 'folio', 'target_folio_id' => $this->master->id, 'is_active' => true]);
    }

    private function audit(): Posting
    {
        app(NightAuditService::class)->run($this->property);
        $this->travel(1)->days();

        return Posting::query()->where('folio_id', $this->master->id)->orderByDesc('id')->firstOrFail();
    }

    public function test_new_and_old_routed_charges_show_room_and_guest(): void
    {
        $p = $this->audit();
        $this->assertSame([$this->r->id, $this->r->profile_id], [(int) $p->origin_reservation_id, (int) $p->origin_profile_id]);
        $this->assertNull($p->reservation_id);                                    // kayıt ana folyonundur
        $this->assertSame(1000.0, (float) $this->master->fresh()->balance);
        $label = 'DBL2 · Örnek, Misafir';
        $this->assertSame([$p->id => $label], PostingSource::labels([$p->id]));

        // Eski kayıt: kaynak alanı boş, yalnız gece bağı var. Kayıt değişmeden gösterilir (yeni satır eski biçimde yazılır)
        $old = app(PostingService::class)->charge($this->master->fresh(), $p->transactionCode, 700, 1, 'Eski oda',
            ['reservation_night_id' => $p->reservation_night_id, 'source' => 'night_audit', 'no_routing' => true]);
        $this->assertNull($old->origin_reservation_id);
        $this->assertSame([$old->id => $label], PostingSource::labels([$old->id]));
        // Eski kaydın aktarılmış kopyası: zincirden; misafirin kendi folyosunda gösterilmez
        $other = Folio::create(['property_id' => $this->property, 'window' => 1, 'type' => 'house_account', 'status' => 'open', 'opened_business_date' => '2026-12-01', 'folio_number' => 'H-1', 'name' => 'Diğer', 'balance' => 0]);
        $moved = app(PostingService::class)->transfer($old, $other);
        $this->assertSame([$moved->id => $label], PostingSource::labels([$moved->id]));
        $home = app(PostingService::class)->transfer($moved, Folio::query()->where('reservation_id', $this->r->id)->where('window', 1)->firstOrFail());
        $this->assertSame([], PostingSource::labels([$home->id]));

        $this->get(route('billing.account', $this->master))->assertOk()->assertSee('data-posting-source', false)->assertSee($label);
        $this->get(route('billing.print', $this->master))->assertOk()->assertSee($label);
        $invoice = app(InvoiceService::class)->issue($this->master->fresh(), ['name' => 'Şirket'], null, true);
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee($label);
        $this->assertSame($p->description, DB::table('pms_invoice_lines')->where('posting_id', $p->id)->value('description'));   // satır metni aynı
    }

    /** Bakiye, vergi, gelir ve indirim kuralı alan boşkenki gibi; oda ücreti konaklayanın acenta komisyonuna sayılır. */
    public function test_source_does_not_change_money_rules(): void
    {
        $this->rebate();
        $p = $this->audit();
        $this->assertSame(1, Posting::query()->where('folio_id', $this->master->id)->count());   // indirim kuralı folyonun rezervasyonuna bakar
        $this->assertSame(1000.0, (float) $this->master->fresh()->balance);
        $this->assertSame(1000.0, app(CommissionService::class)->base((int) $this->r->id, 'room_gross'));
        $this->assertSame(round((float) $p->net_amount, 2), app(CommissionService::class)->base((int) $this->r->id, 'room_net'));
        $this->assertSame(1000.0, (float) DB::table('pms_daily_revenue')->where('business_date', '2026-12-01')->sum('gross_amount'));
        $this->assertSame(round((float) $p->amount - (float) $p->net_amount, 2), (float) $p->tax_amount);
    }

    private function rebate(): int
    {
        $discount = DB::table('pms_rebate_codes')->insertGetId(['property_id' => $this->property, 'code' => 'R10', 'name' => 'R10', 'is_active' => true]);
        DB::table('pms_rebate_code_rules')->insert(['rebate_code_id' => $discount, 'transaction_code_id' => $this->code('100'), 'type' => 'percent', 'value' => 10]);
        DB::table('pms_reservation_rebates')->insert(['reservation_id' => $this->r->id, 'rebate_code_id' => $discount, 'apply_from' => 'now', 'used_count' => 0]);

        return $discount;
    }

    /** Hedef başka rezervasyonsa (grup liderinin odası) oda ücreti yalnız konaklayanda sayılır; aktarma, bölme, düzeltme, ters kayıt esası şişirmez. */
    public function test_commission_counts_the_routed_room_charge_once(): void
    {
        $type = $this->roomType('SGL', 2);
        $target = Reservation::findOrFail($this->reservation($type, $this->r->rate_code_id, '2026-12-01', 3, 'in_house'));
        DB::table('pms_reservation_nights')->where('reservation_id', $target->id)->delete();
        $folio = Folio::query()->where('reservation_id', $target->id)->where('window', 1)->first()
            ?? Folio::create(['property_id' => $this->property, 'reservation_id' => $target->id, 'window' => 1, 'type' => 'guest', 'status' => 'open', 'opened_business_date' => '2026-12-01', 'folio_number' => 'T-1', 'balance' => 0]);
        DB::table('pms_routing_rules')->where('source_reservation_id', $this->r->id)->update(['target_type' => 'reservation', 'target_folio_id' => null, 'target_reservation_id' => $target->id]);
        app(NightAuditService::class)->run($this->property);
        $p = Posting::query()->where('folio_id', $folio->id)->sole();
        $base = fn () => [app(CommissionService::class)->base((int) $this->r->id, 'room_gross'), app(CommissionService::class)->base((int) $target->id, 'room_gross')];
        $this->assertSame([1000.0, 0.0], $base());

        $svc = app(PostingService::class);
        $moved = $svc->transfer($p, $this->master->fresh());                       // liderin folyosundan ana folyoya
        $this->assertSame([1000.0, 0.0], $base());
        [$a, $b] = $svc->split($moved, 'amount', 400);
        $this->assertSame([1000.0, 0.0], $base());
        $reason = DB::table('pms_reason_codes')->where('category', 'correction')->value('id')
            ?? DB::table('pms_reason_codes')->insertGetId(['property_id' => $this->property, 'category' => 'correction', 'code' => 'DZ', 'name' => 'Düzeltme', 'is_active' => true]);
        $adjust = $svc->adjust($a, 100, (int) $reason);
        $this->assertSame([900.0, 0.0], $base());
        $reversal = $svc->reverse($b);
        $this->assertSame([300.0, 0.0], $base());
        $ids = [$moved->id, $a->id, $b->id, $adjust->id, $reversal->id];
        $this->assertSame(array_fill_keys($ids, 'DBL2 · Örnek, Misafir'), array_intersect_key(PostingSource::labels($ids), array_flip($ids)));

        // Eski (kaynağı yazılmamış) yönlendirme: hesap eskisi gibi hedefte kalır, aktarma ve ters kayıt hesaplanmış komisyonu değiştirmez
        $old = $svc->charge($folio->fresh(), $p->transactionCode, 700, 1, 'Eski oda', ['reservation_night_id' => $p->reservation_night_id, 'no_routing' => true]);
        $this->assertSame([300.0, 700.0], $base());
        $copy = $svc->transfer($old, $this->master->fresh());
        $this->assertSame([300.0, 700.0], $base());
        $back = $svc->reverse($copy);
        $this->assertSame([300.0, 0.0], $base());
        $this->assertSame([$copy->id => 'DBL2 · Örnek, Misafir', $back->id => 'DBL2 · Örnek, Misafir'], PostingSource::labels([$copy->id, $back->id]));
    }

    /** Gece dışı harcama (elle kayıt, minibar, sabit ücret aynı yoldan): kaynak dolar, sonraki işlemlerde kalır; indirim kuralı ve para aynı. */
    public function test_any_routed_charge_keeps_its_source(): void
    {
        $code = TransactionCode::findOrFail($this->code('100'));
        DB::table('pms_routing_rules')->where('source_reservation_id', $this->r->id)->update(['transaction_code_id' => $code->id]);
        $rebate = $this->rebate();
        $own = Folio::query()->where('reservation_id', $this->r->id)->where('window', 1)->firstOrFail();
        $svc = app(PostingService::class);
        $p = $svc->charge($own, $code, 120, 1, 'Minibar', ['source' => 'minibar']);
        $label = 'DBL2 · Örnek, Misafir';
        $this->assertSame([$this->master->id, $this->r->id, $own->id], [(int) $p->folio_id, (int) $p->origin_reservation_id, (int) $p->origin_folio_id]);
        $this->assertNull($p->reservation_id);
        $this->assertSame(120.0, (float) $this->master->fresh()->balance);          // indirim eskisi gibi yazılmaz
        // Oda sonradan değişse de o günün odası
        DB::table('pms_reservations')->where('id', $this->r->id)->update(['room_id' => DB::table('pms_rooms')->where('number', 'DBL1')->value('id')]);
        $this->assertSame([$p->id => $label], PostingSource::labels([$p->id]));

        // "Hemen" bağlanan indirim de yönlendirilmiş harcamaya dokunmaz
        DB::table('pms_reservation_rebates')->where('reservation_id', $this->r->id)->delete();
        $this->assertSame(0, app(RebateService::class)->attach($this->r, $rebate, 'now', null));

        [$a, $b] = $svc->split($p, 'percent', 50);
        $reversal = $svc->reverse($b);
        $this->assertSame(array_fill_keys([$a->id, $b->id, $reversal->id], $label), PostingSource::labels([$a->id, $b->id, $reversal->id]));
        $window2 = $svc->charge($this->master->fresh(), $code, 50, 1, 'Eski minibar', ['source' => 'minibar', 'no_routing' => true]);   // kaynağı bilinmeyen eski kayıt
        $this->assertSame([], PostingSource::labels([$window2->id]));
        $this->get(route('billing.print', $this->master))->assertOk()->assertSee($label);
        $invoice = app(InvoiceService::class)->issue($this->master->fresh(), ['name' => 'Şirket'], null, true);
        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee($label);
    }
}
