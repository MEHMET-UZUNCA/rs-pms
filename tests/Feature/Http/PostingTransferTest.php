<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 Transfer: çoklu seçimle başka odaya / onay noya / finansal hesaba (FA) ve FA'dan aktarım, denetim kaydı. */
class PostingTransferTest extends DomainTestCase
{
    private User $user;

    private Reservation $res;

    private Reservation $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'KASA', 'name' => 'Kasa', 'email' => 'kasa@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
        $this->other = Reservation::where('property_id', $this->property)->where('status', 'in_house')->whereKeyNot($this->res->id)->whereNotNull('room_id')
            ->get()->first(fn ($r) => Reservation::where('status', 'in_house')->where('room_id', $r->room_id)->count() === 1);
    }

    private function charge(float $amount): int
    {
        $this->actingAs($this->user)->post('/folios/postings', ['reservation_id' => $this->res->id, 'window' => 1, 'code' => '510', 'amount' => (string) $amount])->assertSessionHas('status');

        return (int) DB::table('pms_postings')->where('reservation_id', $this->res->id)->where('kind', 'charge')->max('id');
    }

    public function test_ticked_postings_move_to_another_room_with_audit(): void
    {
        $a = $this->charge(40);
        $b = $this->charge(60);
        $this->actingAs($this->user)->get("/folios/reservations/{$this->res->id}")->assertOk()->assertSee('data-transfer-pick', false)->assertSee('name="target_type"', false);

        $this->actingAs($this->user)->post("/folios/postings/{$a}/transfer", ['window' => 2, 'target_type' => 'room', 'target' => $this->other->room->number, 'posting_ids' => [$b]])
            ->assertSessionHas('status', fn ($m) => str_contains($m, '2 posting(s)'));
        $target = DB::table('pms_folios')->where('reservation_id', $this->other->id)->where('window', 1)->value('id');
        $moved = DB::table('pms_postings')->whereIn('transfer_from_id', [$a, $b])->get();
        $this->assertSame([(int) $target, (int) $target], $moved->pluck('folio_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([(int) $this->res->id], $moved->pluck('origin_reservation_id')->unique()->map(fn ($v) => (int) $v)->values()->all());
        $audit = json_decode((string) DB::table('pms_audit_logs')->where('action', 'postings_transferred')->value('new_values'), true);
        $this->assertSame([2, 100.0, (int) $target], [$audit['count'], (float) $audit['amount'], $audit['to_folio_id']]);
    }

    public function test_to_financial_account_and_back_by_confirmation_number(): void
    {
        $a = $this->charge(25);
        $fa = app(FolioService::class)->saveAccount($this->property, ['folio_number' => '98765', 'name' => 'Bar hesabı', 'valid_from' => null], null, null);
        $this->actingAs($this->user)->post("/folios/postings/{$a}/transfer", ['target_type' => 'account', 'target' => '98765'])->assertSessionHas('status');
        $onFa = (int) DB::table('pms_postings')->where('folio_id', $fa->id)->where('transfer_from_id', $a)->value('id');
        $this->assertGreaterThan(0, $onFa);
        $this->assertSame(25.0, (float) Folio::find($fa->id)->balance);

        // FA ekranından da aktarılır: onay no ile içerideki rezervasyona
        $this->actingAs($this->user)->get("/folios/account/{$fa->id}")->assertOk()->assertSee('data-transfer-form', false);
        $this->actingAs($this->user)->post("/folios/postings/{$onFa}/transfer", ['target_type' => 'confirmation', 'target' => $this->other->confirmation_number])->assertSessionHas('status');
        $this->assertSame(0.0, (float) Folio::find($fa->id)->balance);
        $this->assertSame(1, DB::table('pms_postings')->where('transfer_from_id', $onFa)->where('reservation_id', $this->other->id)->count());

        // FA'da pencere seçimi yok: hedef yazılmazsa reddedilir; bulunamayan hedef, kapalı / no-post hesap
        $b = $this->charge(10);
        $this->actingAs($this->user)->post("/folios/postings/{$b}/transfer", ['target_type' => 'account', 'target' => '0000'])->assertSessionHas('error', fn ($m) => str_contains($m, '0000'));
        DB::table('pms_folios')->where('id', $fa->id)->update(['no_post' => true]);
        $this->actingAs($this->user)->post("/folios/postings/{$b}/transfer", ['target_type' => 'account', 'target' => '98765'])->assertSessionHas('error');
        $this->assertNull(DB::table('pms_postings')->where('id', $b)->value('reversed_by_id'));
    }

    public function test_shared_room_needs_confirmation_and_foreign_rows_are_refused(): void
    {
        $a = $this->charge(15);
        $sharer = Reservation::where('status', 'in_house')->whereKeyNot($this->other->id)->whereKeyNot($this->res->id)->firstOrFail();
        $sharer->update(['room_id' => $this->other->room_id]);
        $this->actingAs($this->user)->post("/folios/postings/{$a}/transfer", ['target_type' => 'room', 'target' => $this->other->room->number])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'confirmation'));

        $foreign = (int) DB::table('pms_postings')->where('reservation_id', $this->other->id)->value('id');
        $this->actingAs($this->user)->post("/folios/postings/{$a}/transfer", ['window' => 2, 'posting_ids' => [$foreign]])->assertSessionHas('error');
        $this->assertNull(DB::table('pms_postings')->where('id', $a)->value('reversed_by_id'));
    }
}
