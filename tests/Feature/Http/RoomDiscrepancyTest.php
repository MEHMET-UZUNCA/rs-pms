<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** EKSIK-20: Discrepant Rooms (Suite8) — ön büro doluluğu ile kat hizmetinin gördüğü karşılaştırılır: skip, sleep, kişi sayısı. */
class RoomDiscrepancyTest extends DomainTestCase
{
    private User $hk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);   // 1102 içeride (1 kişi), 1104 içeride (2+1), 1106 / 1107 boş
        $this->hk = $this->user('HKS1', 'HKS');
    }

    private function user(string $name, string $role): User
    {
        $u = User::create(['username' => $name, 'name' => $name, 'email' => strtolower($name).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $u->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $u;
    }

    private function id(string $no): int
    {
        return (int) DB::table('pms_rooms')->where('number', $no)->value('id');
    }

    /** @param array<string, array{0: string, 1?: int|string|null}> $entries */
    private function report(array $entries, ?User $as = null)
    {
        $hk = [];
        foreach ($entries as $no => $e) {
            $hk[$this->id($no)] = ['status' => $e[0], 'persons' => $e[1] ?? ''];
        }

        return $this->actingAs($as ?? $this->hk)->post('/room-discrepancies/hk-status', ['hk' => $hk]);
    }

    public function test_skip_sleep_and_person_discrepancies(): void
    {
        $persons = fn (string $no) => (int) DB::table('pms_reservations')->where('room_id', $this->id($no))->where('status', 'in_house')->selectRaw('SUM(adults + children) AS n')->value('n');
        $this->assertSame(3, $persons('1104'));
        $this->report(['1102' => ['vacant'], '1107' => ['occupied', 2], '1104' => ['occupied', 2], '1103' => ['occupied', $persons('1103')], '1106' => ['vacant']])
            ->assertSessionHas('status', '5 rooms updated.');

        $html = $this->actingAs($this->hk)->get('/room-discrepancies')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-room="1102" data-discrepancy="skip"/', $html);    // ön büro dolu, kat boş
        $this->assertMatchesRegularExpression('/data-room="1107" data-discrepancy="sleep"/', $html);   // ön büro boş, kat dolu
        $this->assertMatchesRegularExpression('/data-room="1104" data-discrepancy="person"/', $html);  // 3 kişi ↔ 2
        $this->assertStringNotContainsString('data-room="1103"', $html);   // uyuşuyor
        $this->assertStringNotContainsString('data-room="1106"', $html);
        // SORU-17: tanımlar ekranda açıkça yazılı (Suite8 / Opera)
        $this->assertStringContainsString(e(__('pms.hk2.disc_def.skip')), $html);
        $this->assertStringContainsString(e(__('pms.hk2.disc_def.sleep')), $html);
        $this->assertSame(1, substr_count($this->actingAs($this->hk)->get('/room-discrepancies?type=sleep')->getContent(), 'data-discrepancy='));

        // Rapor: yazdırma ve CSV (Rooms / Housekeeping)
        $csv = $this->actingAs($this->hk)->get('/reports?r=discrepant_rooms&show=1&format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('1102', $csv);
        $this->assertStringContainsString('Skip', $csv);
        $this->assertStringContainsString('Sleep', $csv);
        $this->actingAs($this->hk)->get('/reports?r=discrepant_rooms&show=1&format=print')->assertOk()->assertSee('Discrepant Rooms');

        // Geçmiş: bildirim oda durum geçmişine
        $this->assertSame('occupied:2', DB::table('pms_room_status_logs')->where('room_id', $this->id('1107'))->where('field', 'hk_reported')->value('to_value'));
    }

    public function test_report_is_per_business_date_and_note_is_kept(): void
    {
        $this->report(['1102' => ['vacant']]);
        $this->actingAs($this->hk)->post('/room-discrepancies/note', ['room_id' => $this->id('1102'), 'note' => 'Misafir bagajı odada, dışarıda'])->assertSessionHas('status');
        $this->assertSame(['type' => 'skip', 'note' => 'Misafir bagajı odada, dışarıda', 'fo_status' => 'occupied', 'hk_reported_status' => 'vacant'], (array) DB::table('pms_room_discrepancies')
            ->select('type', 'note', 'fo_status', 'hk_reported_status')->first());
        $this->actingAs($this->hk)->get('/room-discrepancies')->assertSee('Misafir bagajı odada, dışarıda');

        // QA (g): ikinci not birincinin üstüne yazmaz, geçmişte ikisi de görünür
        $this->actingAs($this->hk)->post('/room-discrepancies/note', ['room_id' => $this->id('1102'), 'note' => 'Misafir 14:00 döndü'])->assertSessionHas('status');
        $html = $this->actingAs($this->hk)->get('/room-discrepancies')->getContent();
        $this->assertStringContainsString('value="Misafir 14:00 döndü"', $html);
        $this->assertStringContainsString('data-note-history="1102"', $html);
        $this->assertStringContainsString('Misafir bagajı odada, dışarıda', $html);
        $this->assertSame(2, DB::table('pms_audit_logs')->where('auditable_type', 'room_discrepancy')->where('auditable_id', $this->id('1102'))->count());
        $this->actingAs($this->hk)->post('/room-discrepancies/note', ['room_id' => $this->id('1103'), 'note' => 'x'])->assertSessionHas('error');

        // Ertesi iş günü: dünkü bildirim uyuşmazlık üretmez
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-02']);
        $this->assertStringNotContainsString('data-discrepancy=', $this->actingAs($this->hk)->get('/room-discrepancies')->getContent());

        // "—" bildirimi siler; boş odada kişi sayısı tutulmaz
        $this->report(['1107' => ['vacant', 3]]);
        $this->assertNull(DB::table('pms_rooms')->where('id', $this->id('1107'))->value('hk_reported_persons'));
        $this->report(['1107' => ['']]);
        $this->assertNull(DB::table('pms_rooms')->where('id', $this->id('1107'))->value('hk_reported_status'));
        $this->report(['1104' => ['occupied', 99]])->assertSessionHasErrors();
    }

    public function test_entry_screen_and_permissions(): void
    {
        $this->actingAs($this->hk)->get('/room-discrepancies?tab=entry')->assertOk()->assertSee('name="hk['.$this->id('1102').'][status]"', false)->assertSee('data-hotkey="f10"', false);
        $this->actingAs($this->hk)->get('/housekeeping')->assertSee(route('rooms.discrepancies'), false);

        // Ön büro: listeyi görür, kat durumu giremez (giriş sekmesi açılmaz), not yazabilir
        $fo = $this->user('FOA1', 'FOA');
        $this->actingAs($fo)->get('/room-discrepancies?tab=entry')->assertOk()->assertDontSee('name="hk[', false);
        $this->report(['1102' => ['vacant']], $fo)->assertForbidden();
        $this->report(['1102' => ['vacant']]);
        $this->actingAs($fo)->post('/room-discrepancies/note', ['room_id' => $this->id('1102'), 'note' => 'Çıkış unutulmuş'])->assertSessionHas('status');

        // Ne kat hizmetleri ne rezervasyon yetkisi: göremez
        $this->actingAs($this->user('ACC1', 'IFC'))->get('/room-discrepancies')->assertForbidden();
        $this->assertContains('HKA', DB::table('pms_role_permissions as rp')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.code', 'housekeeping.hk_occupancy')->pluck('r.code')->all());
    }
}
