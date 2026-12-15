<?php

namespace Tests\Feature\Http;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Profil birleştirme — QA: rezervasyon, folyo ödeyeni, fatura, eşlik eden misafir geçmişi kalan profile taşınır; hiçbir satır kaybolmaz. */
class ProfileMergeScenarioTest extends DomainTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
    }

    private function profile(string $last): Profile
    {
        $id = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'last_name' => $last, 'first_name' => 'Ali',
            'display_name' => $last.', Ali', 'created_at' => now(), 'updated_at' => now()]);

        return Profile::findOrFail($id);
    }

    public function test_merge_keeps_accompanying_guest_history_when_both_were_on_same_reservation(): void
    {
        $keep = $this->profile('Yilmaz');
        $drop = $this->profile('Yilmaz');
        $res = DB::table('pms_reservations')->where('property_id', $this->property)->orderBy('id')->limit(3)->pluck('id')->all();
        // A: ikisi de aynı rezervasyonda (yinelenen kişi); B, C: yalnız düşen profil eşlik eden misafir
        DB::table('pms_reservation_guests')->insert([
            ['reservation_id' => $res[0], 'profile_id' => $keep->id, 'role' => 'additional', 'created_at' => now(), 'updated_at' => now()],
            ['reservation_id' => $res[0], 'profile_id' => $drop->id, 'role' => 'additional', 'created_at' => now(), 'updated_at' => now()],
            ['reservation_id' => $res[1], 'profile_id' => $drop->id, 'role' => 'additional', 'created_at' => now(), 'updated_at' => now()],
            ['reservation_id' => $res[2], 'profile_id' => $drop->id, 'role' => 'additional', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // Düşen profil: kendi rezervasyonu, folyo ödeyeni
        DB::table('pms_reservations')->where('id', $res[2])->update(['profile_id' => $drop->id]);
        $folio = DB::table('pms_folios')->where('reservation_id', $res[2])->value('id');
        if ($folio) {
            DB::table('pms_folios')->where('id', $folio)->update(['payee_profile_id' => $drop->id]);
        }

        app(ProfileMergeService::class)->merge($keep, $drop, $this->user->id);

        $this->assertSame(0, DB::table('pms_reservations')->where('profile_id', $drop->id)->count());
        $this->assertSame($keep->id, (int) DB::table('pms_reservations')->where('id', $res[2])->value('profile_id'));
        if ($folio) {
            $this->assertSame($keep->id, (int) DB::table('pms_folios')->where('id', $folio)->value('payee_profile_id'));
        }
        $guestOf = DB::table('pms_reservation_guests')->where('profile_id', $keep->id)->orderBy('reservation_id')->pluck('reservation_id')->map(fn ($v) => (int) $v)->all();
        $this->assertSame($res, $guestOf, 'eşlik eden misafir geçmişi (B, C) kalan profile taşınmalı; yalnız A’daki yinelenen satır düşmeli');
    }

    /** keep ↔ drop bağlantısı silinir (keep → keep olmaz); başka bağlantılar taşınır; istatistikler toplanır. */
    public function test_merge_relations_and_stats(): void
    {
        $keep = $this->profile('Kaya');
        $drop = $this->profile('Kaya');
        $other = $this->profile('Demir');
        $row = fn ($a, $b, $rel) => ['profile_id' => $a, 'related_profile_id' => $b, 'relation' => $rel, 'created_at' => now(), 'updated_at' => now()];
        DB::table('pms_profile_relations')->insert([$row($keep->id, $drop->id, 'family'), $row($drop->id, $keep->id, 'family'),
            $row($drop->id, $other->id, 'family'), $row($keep->id, $other->id, 'family'), $row($drop->id, $other->id, 'booker_for')]);
        DB::table('pms_profile_stats')->insert([
            ['profile_id' => $keep->id, 'first_stay_date' => '2025-05-01', 'last_stay_date' => '2025-05-04', 'stays' => 1, 'nights' => 3, 'room_revenue' => 100, 'other_revenue' => 0, 'total_revenue' => 100, 'cancellations' => 0, 'no_shows' => 0],
            ['profile_id' => $drop->id, 'first_stay_date' => '2024-01-01', 'last_stay_date' => '2024-01-03', 'stays' => 2, 'nights' => 2, 'room_revenue' => 50, 'other_revenue' => 10, 'total_revenue' => 60, 'cancellations' => 1, 'no_shows' => 0],
        ]);

        app(ProfileMergeService::class)->merge($keep, $drop, $this->user->id);

        $this->assertSame(0, DB::table('pms_profile_relations')->whereColumn('profile_id', 'related_profile_id')->count(), 'keep → keep bağlantısı kalmamalı');
        $this->assertSame(0, DB::table('pms_profile_relations')->where('profile_id', $drop->id)->orWhere('related_profile_id', $drop->id)->count());
        $this->assertSame(['booker_for', 'family'], DB::table('pms_profile_relations')->where('profile_id', $keep->id)->where('related_profile_id', $other->id)
            ->orderBy('relation')->pluck('relation')->all(), 'çakışmayan booker_for taşınmalı, yineleyen family tek kalmalı');
        $stats = DB::table('pms_profile_stats')->where('profile_id', $keep->id)->first();
        $this->assertSame([3, 5, 160.0, 1, '2024-01-01', '2025-05-04'], [(int) $stats->stays, (int) $stats->nights, (float) $stats->total_revenue,
            (int) $stats->cancellations, substr((string) $stats->first_stay_date, 0, 10), substr((string) $stats->last_stay_date, 0, 10)]);
        $this->assertFalse(DB::table('pms_profile_stats')->where('profile_id', $drop->id)->exists());
    }
}
