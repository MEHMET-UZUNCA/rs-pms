<?php

namespace Tests\Feature\Domain;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileAnonymizer;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationGuestService;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** KVKK: rezervasyonun değişiklik kaydındaki refakatçi adı da anonimleşir (eklendi / çıkarıldı satırları). */
class AnonymizeCompanionAuditTest extends DomainTestCase
{
    private int $type;

    private int $rate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->type = $this->roomType('DBL', 5);
        $this->rate = $this->rateCode();
    }

    private function guest(string $last, string $first): Profile
    {
        return Profile::query()->create(['property_id' => $this->property, 'type' => 'individual', 'last_name' => $last, 'first_name' => $first, 'display_name' => $last.', '.$first]);
    }

    private function stay(): Reservation
    {
        $day = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);

        return Reservation::query()->findOrFail($this->reservation($this->type, $this->rate, $day, 1));
    }

    private function log(int $reservation, string $action, ?array $old, ?array $new): int
    {
        return DB::table('pms_audit_logs')->insertGetId(['property_id' => $this->property, 'auditable_type' => 'reservation', 'auditable_id' => $reservation, 'action' => $action,
            'old_values' => $old ? json_encode($old) : null, 'new_values' => $new ? json_encode($new) : null, 'created_at' => '2026-01-02 03:04:05']);
    }

    private function values(int $id, string $column = 'new_values'): array
    {
        return json_decode((string) DB::table('pms_audit_logs')->where('id', $id)->value($column), true);
    }

    public function test_companion_rows_lose_only_the_name_of_the_anonymised_chain(): void
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        $this->actingAs($user);
        [$keep, $merged, $other] = [$this->guest('KALAN', 'AYŞE'), $this->guest('ÇINAR', 'AYŞE'), $this->guest('BAŞKA', 'MEHMET')];
        $res = $this->stay();
        $service = app(ReservationGuestService::class);
        foreach ([$merged, $other, $keep] as $p) {
            $service->add($res, ['profile_id' => $p->id], $user->id);
        }
        // Çıkarılan refakatçinin rezervasyonla tek bağı bu kayıttır
        foreach ([$merged, $other] as $p) {
            $service->remove($res, (int) DB::table('pms_reservation_guests')->where('reservation_id', $res->id)->where('profile_id', $p->id)->value('id'));
        }
        app(ProfileMergeService::class)->merge($keep, $merged, $user->id);
        DB::table('pms_reservations')->where('id', $res->id)->update(['status' => 'checked_out']);
        DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->update(['created_at' => '2026-01-02 03:04:05']);
        $rows = fn () => DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->where('auditable_id', $res->id)->where('action', 'like', 'companion%')->orderBy('id')->get();
        $before = $rows();
        $this->assertCount(5, $before);

        app(ProfileAnonymizer::class)->anonymize($keep->fresh(), $user->id);
        $after = $rows();
        $name = fn ($row) => (json_decode((string) ($row->new_values ?? $row->old_values), true))['name'];
        $this->assertSame(['Anonim #'.$merged->id, 'BAŞKA, MEHMET', 'Anonim #'.$keep->id, 'Anonim #'.$merged->id, 'BAŞKA, MEHMET'], $after->map($name)->all());
        // Addan başka hiçbir şey değişmez: satır, işlem, zaman, kullanıcı, öteki değerler
        $rest = fn ($rows) => $rows->map(function ($row) {
            $row = (array) $row;
            foreach (['old_values', 'new_values'] as $c) {
                $row[$c] = array_diff_key((array) json_decode((string) $row[$c], true), ['name' => 1]);
            }

            return $row;
        })->all();
        $this->assertSame($rest($before), $rest($after));
        $this->assertSame([$user->id, '2026-01-02 03:04:05'], [(int) $after[0]->user_id, (string) $after[0]->created_at]);
        $log = json_decode((string) DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('action', 'anonymized')->value('new_values'), true);
        $this->assertSame(3, $log['deleted']['companion_audit']);
    }

    public function test_other_guests_in_the_same_row_and_similar_profile_numbers_stay(): void
    {
        [$guest, $other] = [$this->guest('YILMAZ', 'ALİ'), $this->guest('YILMAZ', 'ALİ')];   // aynı ad, başka kişi
        $res = $this->stay();
        $row = $this->log($res->id, 'companion_added', null, ['guests' => [['profile_id' => (string) $guest->id, 'name' => 'YILMAZ, ALİ'], ['profile_id' => $other->id, 'name' => 'YILMAZ, ALİ']]]);
        $similar = $this->log($res->id, 'companion_removed', ['profile_id' => (int) ($guest->id.'7'), 'name' => 'YILMAZ, ALİ'], null);
        app(ProfileAnonymizer::class)->anonymize($guest, null);
        $this->assertSame(['Anonim #'.$guest->id, 'YILMAZ, ALİ'], array_column($this->values($row)['guests'], 'name'));
        $this->assertSame('YILMAZ, ALİ', $this->values($similar, 'old_values')['name']);
    }

    /** Satırda profil no yoksa ad yalnız kişinin kendi rezervasyonunda, aynı adlı başka misafir yoksa eşleşir. */
    public function test_a_row_without_a_profile_number_is_matched_only_inside_the_guests_own_reservation(): void
    {
        [$guest, $namesake] = [$this->guest('YILMAZ', 'ALİ'), $this->guest('YILMAZ', 'ALİ')];
        [$own, $foreign, $ambiguous] = [$this->stay(), $this->stay(), $this->stay()];
        foreach ([[$own, $guest], [$ambiguous, $guest], [$ambiguous, $namesake]] as [$r, $p]) {
            DB::table('pms_reservation_guests')->insert(['reservation_id' => $r->id, 'profile_id' => $p->id, 'role' => 'accompanying', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('pms_reservations')->whereIn('id', [$own->id, $foreign->id, $ambiguous->id])->update(['status' => 'checked_out']);
        $rows = [];
        foreach ([$own, $foreign, $ambiguous] as $r) {
            $rows[] = $this->log($r->id, 'companion_added', null, ['name' => 'YILMAZ, ALİ', 'role' => 'accompanying']);
        }
        $someone = $this->log($own->id, 'companion_added', null, ['name' => 'YILMAZ, ALİYE']);
        app(ProfileAnonymizer::class)->anonymize($guest, null);
        $this->assertSame(['Anonim #'.$guest->id, 'YILMAZ, ALİ', 'YILMAZ, ALİ', 'YILMAZ, ALİYE'], array_map(fn ($id) => $this->values($id)['name'], [...$rows, $someone]));
    }
}
