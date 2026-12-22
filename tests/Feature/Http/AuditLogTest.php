<?php

namespace Tests\Feature\Http;

use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Audit\AuditText;
use App\Support\Audit\DeletedRows;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Domain\DomainTestCase;

class AuditLogTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    public function test_reservation_changes_are_logged_with_user_and_shown_on_card(): void
    {
        $r = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Arslan'))->firstOrFail();
        $this->actingAs($this->user)->put("/reservations/{$r->id}", [
            'arrival_date' => $r->arrival_date->format('d.m.Y'), 'departure_date' => $r->departure_date->format('d.m.Y'), 'adults' => $r->adults, 'children' => $r->children,
            'room_type_id' => $r->room_type_id, 'rate_code_id' => $r->rate_code_id, 'reservation_type_id' => $r->reservation_type_id,
            'market_segment_id' => $r->market_segment_id, 'source_code_id' => $r->source_code_id, 'guarantee_type' => 'none', 'guest_comments' => 'Havaalanı transferi',
        ])->assertSessionHasNoErrors();
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $r->id)->where('action', 'updated')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame((int) $this->user->id, (int) $log->user_id);
        $this->assertSame('Havaalanı transferi', json_decode($log->new_values, true)['guest_comments']);
        $this->assertArrayNotHasKey('updated_at', json_decode($log->new_values, true));
        $this->actingAs($this->user)->get("/reservations/{$r->id}")->assertSee('data-card-changes', false)->assertSee('Havaalanı transferi');

        // İptal: durum değişikliği
        $reason = DB::table('pms_reason_codes')->where('category', 'cancellation')->value('id');
        $this->actingAs($this->user)->post("/reservations/{$r->id}/cancel", ['reason_code_id' => $reason]);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_id', $r->id)->where('auditable_type', 'reservation')->where('action', 'status_changed')->exists());
    }

    public function test_role_permission_and_user_changes_are_logged_and_listed(): void
    {
        $role = (int) DB::table('pms_roles')->where('code', 'HKS')->value('id');
        $ids = DB::table('pms_permissions')->whereIn('code', ['housekeeping.view', 'cashiering.billing'])->pluck('id')->all();
        $this->actingAs($this->user)->put("/settings/roles/{$role}", ['code' => 'HKS', 'name' => 'Housekeeping Supervisor', 'permissions' => $ids])->assertSessionHasNoErrors();
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'role')->where('action', 'permissions_changed')->sole();
        $this->assertContains('cashiering.billing', json_decode($log->new_values, true)['added']);

        $this->actingAs($this->user)->post('/settings/users', ['username' => 'ayse', 'name' => 'Ayşe', 'locale' => 'tr', 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id'), 'is_active' => '1']);
        $ayse = User::where('username', 'AYSE')->firstOrFail();
        $this->actingAs($this->user)->post("/settings/users/{$ayse->id}/password");
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'user')->where('auditable_id', $ayse->id)->where('action', 'password_reset')->exists());
        $this->assertNull(DB::table('pms_audit_logs')->where('auditable_type', 'user')->where('new_values', 'like', '%$2y$%')->value('id'));   // şifre özeti yazılmaz

        $this->actingAs($this->user)->get('/settings/audit-log')->assertOk()->assertSee('Audit Log')->assertSee('Permissions changed')->assertSee('Password reset');
        $this->actingAs($this->user)->get('/settings/audit-log?type=role')->assertSee('Permissions changed')->assertDontSee('Password reset');
        $clerk = User::create(['username' => 'ON', 'name' => 'Ön', 'email' => 'on@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $clerk->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
        $this->actingAs($clerk)->get('/settings/audit-log')->assertForbidden();
    }

    /** HATA-148: silinen satırın eski hâli kesilmeden okunur; tablo ve alan adları ekran dilinde, JSON ve sınıf adı görünmez. */
    public function test_deleted_rows_and_long_values_are_shown_in_full_with_readable_names(): void
    {
        $long = 'Uzun Mahalle Adı, '.str_repeat('Çiçek Sokağı ', 12).'No: 5/A "Köşk"';
        $profile = (int) DB::table('pms_profiles')->value('id');
        DB::table('pms_profile_addresses')->where('profile_id', $profile)->delete();
        DB::table('pms_profile_addresses')->insert(['profile_id' => $profile, 'type' => 'home', 'line1' => $long, 'city' => 'Girne', 'is_primary' => 1]);
        DB::table('pms_profile_identities')->insert(['profile_id' => $profile, 'document_type' => 'passport', 'document_number' => 'U7654321', 'document_number_hash' => str_repeat('a', 64),
            'registry' => '{"il":"Lefkoşa","cilt":"12/3"}']);
        DeletedRows::of('profile', $profile, $this->property, DB::table('pms_profile_addresses')->where('profile_id', $profile), DB::table('pms_profile_identities')->where('profile_id', $profile));
        Audit::record('reservation', 1, 'updated', ['notable_type' => Reservation::class, 'guest_comments' => $long], ['notable_type' => null, 'guest_comments' => 'kısa', 'bilinmeyen_alan' => 'a/b'], null, $this->property);

        foreach (['en' => ['Address:', 'Address line 1', 'Identity documents:', 'Document number', 'Reservation', 'Yes'], 'tr' => ['Adres:', 'Adres satırı 1', 'Kimlik belgeleri:', 'Belge numarası', 'Rezervasyon', 'Evet']] as $locale => $texts) {
            $this->user->update(['locale' => $locale]);
            $html = $this->actingAs($this->user->fresh())->get('/settings/audit-log')->assertOk()->assertSeeInOrder([$texts[0], $texts[1], $long])
                ->assertSee($texts[2])->assertSeeInOrder([$texts[3], 'U7654321'])->assertSee($texts[4])->assertSee($texts[5])->assertSee('bilinmeyen_alan')->assertSee('a/b')
                ->assertSee('cilt: 12/3')->getContent();
            $this->assertSame(2, substr_count($html, 'data-audit-rows="1"'));
            $this->assertSame(2, substr_count($html, e($long)), 'silinen adres ve değişen not tam metin');
            foreach (['pms_profile_addresses:', 'App\\Domain', '\\/', '&quot;il&quot;'] as $raw) {
                $this->assertStringNotContainsString($raw, $html);
            }
        }
    }

    /** Silme izine giren her tablonun adı iki dilde de var. */
    public function test_every_traced_table_has_a_readable_name(): void
    {
        foreach (['en', 'tr'] as $locale) {
            app()->setLocale($locale);
            foreach (array_keys(__('pms.audit_log.tables')) as $table) {
                $this->assertTrue(Schema::hasTable($table), $table);
                $this->assertNotSame($table, AuditText::label($table));
            }
        }
        $this->assertSame('Adres · Profil', AuditText::label('pms_profile_addresses.profile_id'));
        $this->assertSame('bilinmeyen_alan', AuditText::label('bilinmeyen_alan'));
    }
}
