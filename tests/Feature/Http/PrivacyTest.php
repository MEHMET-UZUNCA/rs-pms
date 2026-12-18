<?php

namespace Tests\Feature\Http;

use App\Domain\Core\Services\Scan\ScanInboxService;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

class PrivacyTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'a@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
    }

    public function test_anonymise_on_request_keeps_stays_removes_personal_data(): void
    {
        $guest = Profile::where('last_name', 'Yılmaz')->firstOrFail();   // içeride
        $this->actingAs($this->user)->post("/profiles/{$guest->id}/anonymize")->assertSessionHas('error');   // güncel rezervasyon var

        $past = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Eski', 'first_name' => 'Misafir', 'display_name' => 'Eski, Misafir',
            'birth_date' => '1970-01-01', 'tax_number' => '12345678901', 'status' => 'active']);
        $past->communications()->create(['type' => 'email', 'value' => 'eski@example.com', 'value_normalized' => 'eski@example.com']);
        $past->addresses()->create(['type' => 'home', 'line1' => 'Sokak 1', 'city' => 'Girne', 'is_primary' => true]);
        $resId = DB::table('pms_reservations')->where('status', 'checked_out')->value('id');
        DB::table('pms_reservations')->where('id', $resId)->update(['profile_id' => $past->id]);
        $scan = DB::table('pms_scan_inbox')->insertGetId(['property_id' => $this->property, 'original_name' => 'eski.png', 'file_path' => 'scans/x.png', 'sha256' => str_repeat('a', 64),
            'mime' => 'image/png', 'size' => 1, 'received_at' => now(), 'status' => 'linked', 'profile_id' => $past->id,
            'mrz' => ScanInboxService::sealMrz(['document_number' => 'U1234567', 'surname' => 'ESKI']), 'ocr_excerpt' => 'ESKI', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->user)->get("/profiles/{$past->id}/edit")->assertSee('Anonymise (KVKK)');
        $this->actingAs($this->user)->post("/profiles/{$past->id}/anonymize")->assertSessionHas('status');
        $past->refresh();
        $this->assertSame(['Anonim', null, null, null, 'Anonim #'.$past->id], [$past->last_name, $past->first_name, $past->birth_date, $past->tax_number, $past->display_name]);
        $this->assertSame(0, $past->communications()->count() + $past->addresses()->count());
        $this->assertSame($past->id, (int) DB::table('pms_reservations')->where('id', $resId)->value('profile_id'));   // konaklama kalır
        $this->assertSame([null, null], array_values((array) DB::table('pms_scan_inbox')->where('id', $scan)->first(['mrz', 'ocr_excerpt'])));   // G-3
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', $past->id)->where('action', 'anonymized')->exists());
        $this->assertSame(0, DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', $past->id)->where('new_values', 'like', '%Eski%')->count());
    }

    /** SORU-27: anonimleştirme ayrı yetki (SUP / IT1); santral, Simphony ve giden olay kayıtlarındaki ad da silinir. */
    public function test_anonymize_needs_permission_and_cleans_interface_logs(): void
    {
        $past = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Öztürk', 'first_name' => 'Gülşen',
            'display_name' => 'Öztürk, Gülşen', 'status' => 'active']);
        $other = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Öztürk', 'first_name' => 'Ali',
            'display_name' => 'Öztürk, Ali', 'status' => 'active']);
        $resId = DB::table('pms_reservations')->where('status', 'checked_out')->value('id');
        DB::table('pms_reservations')->where('id', $resId)->update(['profile_id' => $past->id]);
        $pbx = DB::table('pms_pbx_interfaces')->insertGetId(['property_id' => $this->property, 'name' => 'PBX', 'created_at' => now(), 'updated_at' => now()]);
        $msg = fn (string $payload, ?int $res) => DB::table('pms_pbx_messages')->insertGetId(['pbx_interface_id' => $pbx, 'record_type' => 'GI',
            'payload' => $payload, 'room_number' => '101', 'reservation_id' => $res, 'status' => 'sent', 'created_at' => now(), 'updated_at' => now()]);
        $mine = $msg('GI|RN101|G#7|GNOZTURK...GULSEN|GLEA|', $resId);
        $theirs = $msg('GI|RN102|G#8|GNOZTURK...ALI|GLEA|', null);
        $pos = DB::table('pms_pos_interfaces')->insertGetId(['property_id' => $this->property, 'name' => 'SIM', 'listen_port' => 5011, 'created_at' => now(), 'updated_at' => now()]);
        $posMsg = DB::table('pms_pos_messages')->insertGetId(['property_id' => $this->property, 'interface_id' => $pos, 'direction' => 'out', 'message_type' => 'answer',
            'raw' => 'ROOM 101 Öztürk, Gülşen / ROOM 102 Öztürk, Ali', 'parsed' => json_encode(['guest' => 'Öztürk, Gülşen'])]);
        $outbox = DB::table('pms_outbox')->insertGetId(['event' => 'reservation.checked_in', 'payload' => json_encode(['name' => 'Gülşen Öztürk']), 'created_at' => now(), 'updated_at' => now()]);

        $fom = User::create(['username' => 'FOM1', 'name' => 'Fom', 'email' => 'f@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $fom->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'FOM')->value('id')]);
        $this->actingAs($fom)->get("/profiles/{$past->id}/edit")->assertOk()->assertDontSee('anonymize-form" class', false)->assertDontSee('Anonymise (KVKK)');
        $this->actingAs($fom)->post("/profiles/{$past->id}/anonymize")->assertForbidden();
        $this->assertSame('Öztürk', $past->fresh()->last_name);
        $this->assertSame(['SUP', 'IT1'], array_values(array_intersect(['SUP', 'IT1', 'FOM', 'FOS'], DB::table('pms_role_permissions as rp')
            ->join('pms_permissions as p', 'p.id', '=', 'rp.permission_id')->join('pms_roles as r', 'r.id', '=', 'rp.role_id')
            ->where('p.code', 'profiles.anonymize')->pluck('r.code')->all())));

        $this->actingAs($this->user)->post("/profiles/{$past->id}/anonymize")->assertSessionHas('status');
        $this->assertSame('GI|RN101|G#7|GN|GLEA|', DB::table('pms_pbx_messages')->where('id', $mine)->value('payload'));
        $this->assertSame('GI|RN102|G#8|GNOZTURK...ALI|GLEA|', DB::table('pms_pbx_messages')->where('id', $theirs)->value('payload'));   // başka misafir
        $row = DB::table('pms_pos_messages')->where('id', $posMsg)->first();
        $this->assertSame('ROOM 101 Anonim / ROOM 102 Öztürk, Ali', $row->raw);
        $this->assertStringNotContainsString('G\u00fcl', (string) $row->parsed);
        $this->assertStringNotContainsString('lşen', (string) json_decode((string) DB::table('pms_outbox')->where('id', $outbox)->value('payload'), true)['name']);
        $this->assertSame('Öztürk', $other->fresh()->last_name);
    }

    /** Düşük (a): Simphony "oda/SOYAD" biçimi yalnız misafirin kendi odası ve tarih aralığındaki mesajlarda maskelenir. */
    public function test_anonymize_scrubs_simphony_room_surname_only_for_own_checks(): void
    {
        $past = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Kayaşehir', 'first_name' => 'Ece',
            'display_name' => 'Kayaşehir, Ece', 'status' => 'active']);
        $room = DB::table('pms_rooms')->where('property_id', $this->property)->orderBy('number')->first(['id', 'number']);
        $otherRoom = DB::table('pms_rooms')->where('property_id', $this->property)->where('id', '!=', $room->id)->orderBy('number')->value('number');
        $resId = DB::table('pms_reservations')->where('status', 'checked_out')->value('id');
        DB::table('pms_reservations')->where('id', $resId)->update(['profile_id' => $past->id, 'room_id' => $room->id, 'arrival_date' => now()->subDays(3)->toDateString(),
            'departure_date' => now()->subDay()->toDateString()]);
        $pos = DB::table('pms_pos_interfaces')->insertGetId(['property_id' => $this->property, 'name' => 'SIM', 'listen_port' => 5011, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_pos_postings')->insert(['property_id' => $this->property, 'interface_id' => $pos, 'rvc_number' => 15, 'check_number' => '7300009',
            'business_date' => now()->subDays(2)->toDateString(), 'room_number' => $room->number, 'reservation_id' => $resId, 'total_amount' => 100,
            'status' => 'accepted', 'idempotency_key' => 'test:7300009', 'created_at' => now()->subDays(2)]);
        $msg = fn (string $raw, $at) => DB::table('pms_pos_messages')->insertGetId(['property_id' => $this->property, 'interface_id' => $pos, 'direction' => 'in',
            'message_type' => 'IFC_CHG_PST', 'raw' => $raw, 'created_at' => $at]);
        $mine = $msg("IFC_CHG_PST|{$room->number}/KAYASEHIR      |7300009|", now()->subDays(2));
        $otherRoomMsg = $msg("IFC_CHG_PST|{$otherRoom}/KAYASEHIR      |7300010|", now()->subDays(2));
        $longAgo = $msg("IFC_CHG_PST|{$room->number}/KAYASEHIR      |1000001|", now()->subYears(2));
        $prefix = $msg("IFC_CHG_PST|{$room->number}/KAYASEHIRLI    |7300011|", now()->subDays(2));

        $this->actingAs($this->user)->post("/profiles/{$past->id}/anonymize")->assertSessionHas('status');
        $raw = fn (int $id) => DB::table('pms_pos_messages')->where('id', $id)->value('raw');
        $this->assertSame("IFC_CHG_PST|{$room->number}/Anonim      |7300009|", $raw($mine));
        $this->assertSame("IFC_CHG_PST|{$otherRoom}/KAYASEHIR      |7300010|", $raw($otherRoomMsg));   // başka oda
        $this->assertSame("IFC_CHG_PST|{$room->number}/KAYASEHIR      |1000001|", $raw($longAgo));   // başka konaklama dönemi
        $this->assertSame("IFC_CHG_PST|{$room->number}/KAYASEHIRLI    |7300011|", $raw($prefix));   // tam sözcük değil
    }

    public function test_companion_or_pending_arrival_on_active_reservation_is_not_anonymized(): void
    {
        // HATA-132: refakatçi olarak konaklayan (ya da gelecek rezervasyonda refakatçi olan) profil anonimleştirilmez; elle ve süre dolunca
        $companion = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Refakat', 'display_name' => 'Refakat', 'status' => 'active']);
        DB::table('pms_profiles')->where('id', $companion->id)->update(['created_at' => now()->subYears(6)]);
        $inHouse = DB::table('pms_reservations')->where('status', 'in_house')->value('id');
        $guestRow = DB::table('pms_reservation_guests')->insertGetId(['reservation_id' => $inHouse, 'profile_id' => $companion->id, 'role' => 'accompanying', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($this->user)->post("/profiles/{$companion->id}/anonymize")->assertSessionHas('error', __('pms.kvkk.has_active'));
        // QA: ret iletisi yönlendirilen sayfada görünür (profil ekranından da, Referer olmadan da)
        $this->actingAs($this->user)->from("/profiles/{$companion->id}/edit")->followingRedirects()->post("/profiles/{$companion->id}/anonymize")
            ->assertOk()->assertSee(__('pms.kvkk.has_active'));
        $this->actingAs($this->user)->followingRedirects()->post("/profiles/{$companion->id}/anonymize")->assertOk()->assertSee(__('pms.kvkk.has_active'));
        ReservationOptions::save($this->property, ['privacy_retention_years' => 5], null);
        Artisan::call('pms:anonymize-profiles');
        $this->assertSame('Refakat', $companion->fresh()->last_name);

        // Gelecek geliş (confirmed) rezervasyonda refakatçi: yine reddedilir
        $arrival = DB::table('pms_reservations')->where('status', 'confirmed')->value('id');
        DB::table('pms_reservation_guests')->where('id', $guestRow)->update(['reservation_id' => $arrival]);
        $this->actingAs($this->user)->post("/profiles/{$companion->id}/anonymize")->assertSessionHas('error');
        $this->assertSame('Refakat', $companion->fresh()->last_name);

        // Rezervasyon kapanınca (iptal) anonimleştirilebilir
        DB::table('pms_reservations')->where('id', $arrival)->update(['status' => 'cancelled']);
        $this->actingAs($this->user)->post("/profiles/{$companion->id}/anonymize")->assertSessionHas('status');
        $this->assertSame('Anonim', $companion->fresh()->last_name);
    }

    public function test_retention_command(): void
    {
        $old = Profile::create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => 'Çokeski', 'display_name' => 'Çokeski', 'status' => 'active']);
        DB::table('pms_profiles')->where('id', $old->id)->update(['created_at' => now()->subYears(6)]);

        Artisan::call('pms:anonymize-profiles');
        $this->assertStringContainsString('atlandı', Artisan::output());   // süre ayarlanmamış
        ReservationOptions::save($this->property, ['privacy_retention_years' => 5], null);
        Artisan::call('pms:anonymize-profiles', ['--dry-run' => true]);
        $this->assertSame('Çokeski', $old->fresh()->last_name);
        Artisan::call('pms:anonymize-profiles');
        $this->assertSame('Anonim', $old->fresh()->last_name);
        $this->assertSame('Yılmaz', Profile::where('last_name', 'Yılmaz')->value('last_name'));   // yeni / güncel misafire dokunulmaz
    }
}
