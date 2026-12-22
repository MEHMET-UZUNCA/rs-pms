<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileAnonymizer;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** KVKK: anonimleştirme, profile birleştirilmiş bütün profillerin (zincir; RS PMS'te ya da Fidelio'da) eski PMS ham verisini de siler. */
class AnonymizeMergedChainTest extends DomainTestCase
{
    /** 3001 → 3002 → 3003 RS PMS'te, 3004 → 3003 Fidelio'da birleşik; 3005 başka misafir. */
    private const CHAIN = ['3001', '3002', '3003', '3004'];

    private string $bd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->roomType('DBL', 2);
        $this->rateCode();
        $this->bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
    }

    /** @return list<array<string, mixed>> */
    private function profileRow(string $id, array $extra = []): array
    {
        return [array_merge(['PROFILE_ID' => $id, 'NAME1' => 'SOYAD'.$id, 'NAME2' => 'AD'.$id, 'PROFILE_INTERNALCATEGORY' => '4', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2024-01-15 10:00:00',
            'MERGEDTO_PROFILE_ID' => $id === '3004' ? '3003' : null, 'YENIKOLON' => 'PROFILNOTU'.$id], $extra)];
    }

    /** Geçmiş (çıkmış) rezervasyon: RS PMS'e alınmaz, yalnız ham kaydı yazılır. @return list<array<string, mixed>> */
    private function stayRow(string $profile): array
    {
        $day = fn (int $n) => date('Y-m-d', strtotime($this->bd." {$n} day"));

        return [['RESERVATION_ID' => '8'.$profile, 'DETAIL_ID' => '8'.$profile.'1', 'DETAIL_DATE' => $day(-30), 'ARRIVALDATE' => $day(-30), 'DEPARTUREDATE' => $day(-29),
            'ROOMTYPE' => 'DBL', 'NOOFROOMS' => 1, 'NOOFADULTS' => 1, 'RATECODE' => 'BAR', 'CURRENCY' => 'TRY', 'RATECODEAMOUNT' => '100', 'PROFILE_ID' => $profile,
            'GUESTNAME' => 'SOYAD'.$profile.' AD'.$profile, 'RESERVATIONSTATUS' => 1, 'CALCULATEDSTATUS' => 6]];
    }

    private function import(string $entity, array $rows): array
    {
        return app(FidelioImporter::class)->importFrom($entity, $this->property, $rows, 'test');
    }

    private function profile(string $legacy): Profile
    {
        return Profile::query()->where('legacy_id', $legacy)->firstOrFail();
    }

    /** @return list<string> ham kayıt, veri farkı ve örneklerde değeri kalan Fidelio profilleri (tablo:profil) */
    private function left(): array
    {
        $out = [];
        foreach (['pms_legacy_raw_records' => 'data', 'pms_legacy_extras' => 'data', 'pms_legacy_field_gaps' => 'examples'] as $table => $column) {
            $text = DB::table($table)->pluck($column)->implode(' ');
            foreach ([...self::CHAIN, '3005'] as $id) {
                if (preg_match('/(SOYAD|PROFILNOTU)'.$id.'/', $text)) {
                    $out[] = $table.':'.$id;
                }
            }
        }

        return $out;
    }

    public function test_raw_data_of_the_whole_merge_chain_is_erased_and_does_not_come_back(): void
    {
        foreach (['3005', '3003', '3001', '3002', '3004'] as $id) {
            $this->import('profiles', $this->profileRow($id));
            $this->import('reservations', $this->stayRow($id));
        }
        $merge = app(ProfileMergeService::class);
        $merge->merge($this->profile('3002'), $this->profile('3001'), null);
        $merge->merge($this->profile('3003'), $this->profile('3002'), null);
        $this->assertSame($this->profile('3003')->id, (int) $this->profile('3004')->merged_into_id, 'Fidelio birleştirmesi');
        foreach ([...self::CHAIN, '3005'] as $id) {
            $this->assertContains('pms_legacy_raw_records:'.$id, $this->left());
            $this->assertContains('pms_legacy_extras:'.$id, $this->left());
        }
        $this->assertNotEmpty(array_filter($this->left(), fn ($l) => preg_match('/field_gaps:300[124]/', $l)), 'örnekte birleştirilmiş profilin değeri var');

        app(ProfileAnonymizer::class)->anonymize($this->profile('3003'), null);
        $keep = ['pms_legacy_raw_records:3005', 'pms_legacy_extras:3005', 'pms_legacy_field_gaps:3005'];
        $this->assertSame($keep, $this->left(), 'yalnız başka misafirin verisi kalır');
        $this->assertSame(['83005'], DB::table('pms_legacy_raw_records')->where('entity', 'reservations')->pluck('legacy_id')->map(fn ($v) => (string) $v)->all());

        // Yeniden okunan birleştirilmiş profil ve rezervasyonu ham veriyi geri getirmez
        foreach (self::CHAIN as $id) {
            $this->assertSame(1, $this->import('profiles', $this->profileRow($id))['skipped_reasons']['anonymized'] ?? 0, $id);
            $this->import('reservations', $this->stayRow($id));
        }
        $this->assertSame($keep, $this->left(), 'yeniden aktarım');
    }

    /** Birleştirilmiş profilin kendi satırında, alt kayıtlarında ve birleştirme denetim kaydında ad kalmaz; bağ ve başka misafir korunur. */
    public function test_merged_profiles_and_the_merge_audit_lose_the_name_too(): void
    {
        foreach (['3005', '3003', '3001', '3002', '3004'] as $id) {
            $this->import('profiles', $this->profileRow($id));
            DB::table('pms_profiles')->where('legacy_id', $id)->update(['birth_date' => '1980-05-05', 'father_name' => 'BABA'.$id]);
        }
        $merge = app(ProfileMergeService::class);
        $merge->merge($this->profile('3002'), $this->profile('3001'), null);
        $merge->merge($this->profile('3003'), $this->profile('3002'), null);
        // Fidelio birleştirmesi alt kayıtları taşımaz
        DB::table('pms_profile_communications')->insert(['profile_id' => $this->profile('3004')->id, 'type' => 'email', 'value' => 'soyad3004@example.test',
            'value_normalized' => 'soyad3004@example.test', 'created_at' => now()]);
        DB::table('pms_profile_addresses')->insert(['profile_id' => $this->profile('3004')->id, 'type' => 'home', 'line1' => 'SOYAD3004 SOKAK', 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pms_outbox')->insert(['event' => 'test', 'payload' => json_encode(['guest' => 'SOYAD3004, AD3004', 'other' => 'SOYAD3005, AD3005']), 'created_at' => now()]);
        $audit = fn () => DB::table('pms_audit_logs')->where('auditable_type', 'profile')->get()->map(fn ($r) => $r->old_values.$r->new_values.$r->note)->implode(' ');
        $this->assertStringContainsString('SOYAD3001', $audit(), 'birleştirme kaydında ad var');
        $links = DB::table('pms_profiles')->orderBy('id')->pluck('merged_into_id', 'id')->all();

        app(ProfileAnonymizer::class)->anonymize($this->profile('3003'), null);
        $chain = DB::table('pms_profiles')->whereIn('legacy_id', self::CHAIN)->get();
        $this->assertCount(4, $chain);
        foreach ($chain as $p) {
            $this->assertSame(['Anonim #'.$p->id, 'Anonim', null, null, null], [$p->display_name, $p->last_name, $p->first_name, $p->birth_date, $p->father_name], $p->legacy_id);
            $this->assertNotNull($p->anonymized_at);
        }
        $this->assertDoesNotMatchRegularExpression('/SOYAD300[1-4]|AD300[1-4]|BABA300[1-4]/', $audit());
        $this->assertSame(0, DB::table('pms_profile_communications')->whereIn('profile_id', $chain->pluck('id'))->count());
        $this->assertSame(0, DB::table('pms_profile_addresses')->whereIn('profile_id', $chain->pluck('id'))->count());
        $this->assertSame(['guest' => 'Anonim', 'other' => 'SOYAD3005, AD3005'], json_decode((string) DB::table('pms_outbox')->where('event', 'test')->value('payload'), true), 'arayüz kaydında birleştirilmiş profilin adı');
        // Denetim kaydı: zincirin profil no'ları ve sayılar, kişisel veri yok
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('action', 'anonymized')->get();
        $this->assertCount(1, $log);
        $new = json_decode((string) $log[0]->new_values, true);
        $this->assertEqualsCanonicalizing(array_map(fn ($l) => $this->profile($l)->id, ['3001', '3002', '3004']), $new['merged_profiles']);
        $this->assertSame(['raw_profiles' => 4, 'legacy_extras' => 4, 'communications' => 1, 'addresses' => 1, 'interface_logs' => 1],
            array_replace(array_flip(['raw_profiles', 'legacy_extras', 'communications', 'addresses', 'interface_logs']), $new['deleted']));
        $this->assertSame($links, DB::table('pms_profiles')->orderBy('id')->pluck('merged_into_id', 'id')->all(), 'birleştirme bağı kalır');
        $this->assertSame('merged', $this->profile('3001')->status);
        $this->assertSame('SOYAD3005', $this->profile('3005')->last_name);
    }

    /** Fidelio'da birleştirilenin rezervasyonu kendi profilinde kalır: etkinse anonimleştirilmez, yakın tarihliyse toplu işleme girmez. */
    public function test_a_reservation_left_on_a_merged_profile_protects_the_chain(): void
    {
        foreach (['3003', '3004'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        DB::table('pms_profiles')->update(['created_at' => now()->subYears(20)]);
        $service = app(ProfileAnonymizer::class);
        $keep = $this->profile('3003');
        $this->assertContains($keep->id, $service->candidates($this->property, 5)->all());
        $type = (int) DB::table('pms_room_types')->where('property_id', $this->property)->value('id');
        $rate = (int) DB::table('pms_rate_codes')->where('property_id', $this->property)->value('id');
        $res = $this->reservation($type, $rate, $this->bd, 1);
        $other = (int) DB::table('pms_reservations')->where('id', $res)->value('profile_id');
        DB::table('pms_reservations')->where('id', $res)->update(['profile_id' => $this->profile('3004')->id]);
        try {
            $service->anonymize($keep, null);
            $this->fail('etkin rezervasyon');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('pms.kvkk.has_active'), $e->getMessage());
        }
        $this->assertSame('SOYAD3004', $this->profile('3004')->last_name);
        // Birleştirilmiş profil yalnız refakatçiyse de
        DB::table('pms_reservations')->where('id', $res)->update(['profile_id' => $other]);
        DB::table('pms_reservation_guests')->insert(['reservation_id' => $res, 'profile_id' => $this->profile('3004')->id, 'role' => 'accompanying', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($service->onActiveReservation($keep->id));
        DB::table('pms_reservation_guests')->where('reservation_id', $res)->delete();
        DB::table('pms_reservations')->where('id', $res)->update(['profile_id' => $this->profile('3004')->id, 'status' => 'checked_out']);
        $this->assertNotContains($keep->id, $service->candidates($this->property, 5)->all(), 'yakın tarihli konaklama');
        DB::table('pms_reservations')->where('id', $res)->update(['departure_date' => now()->subYears(6)->toDateString()]);
        $this->assertContains($keep->id, $service->candidates($this->property, 5)->all());
    }

    /** Kilit beklenirken başka profil birleştirildiyse o da temizlenir (zincir kilitten sonra yeniden denetlenir). */
    public function test_a_profile_merged_while_waiting_for_the_lock_is_erased_too(): void
    {
        foreach (['3003', '3005'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        [$keep, $late] = [$this->profile('3003'), $this->profile('3005')];
        $merged = false;
        DB::listen(function ($q) use (&$merged, $keep, $late) {   // profil kilidi sorgusu: o sırada başka işlemin birleştirmesi görünür olur
            if (! $merged && preg_match('/^select .?id.? from .?pms_profiles.? where .?id.? in \(\?\) order by .?id.? asc/', $q->sql)) {
                $merged = true;
                DB::table('pms_profiles')->where('id', $late->id)->update(['merged_into_id' => $keep->id]);
            }
        });
        app(ProfileAnonymizer::class)->anonymize($keep, null);
        $this->assertTrue($merged);
        $this->assertSame(['Anonim', 'Anonim'], [$this->profile('3003')->last_name, $this->profile('3005')->last_name]);
        $this->assertSame([], $this->left());
    }

    /** Zincir her turda büyürse en çok 3 tur denenir; sonra anlaşılır hata, hiçbir şey silinmez. */
    public function test_a_chain_that_keeps_growing_stops_after_three_rounds(): void
    {
        $this->import('profiles', $this->profileRow('3003'));
        $keep = $this->profile('3003');
        $rounds = 0;
        DB::listen(function ($q) use (&$rounds, $keep) {
            if (preg_match('/^select .?id.? from .?pms_profiles.? where .?id.? in \([?, ]+\) order by .?id.? asc/', $q->sql)) {
                $rounds++;
                DB::table('pms_profiles')->insert(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'YENI'.$rounds, 'merged_into_id' => $keep->id]);
            }
        });
        try {
            app(ProfileAnonymizer::class)->anonymize($keep, null);
            $this->fail('zincir büyüyor');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('pms.kvkk.busy'), $e->getMessage());
        }
        $this->assertSame([3, 'SOYAD3003'], [$rounds, $this->profile('3003')->last_name]);
    }

    /** Yanlış birleştirilmiş şirket (ve altındakiler) zincire girmez; onay penceresi etkilenecek profilleri ad ve no ile listeler. */
    public function test_a_company_is_not_part_of_the_chain_and_the_confirmation_lists_the_merged_profiles(): void
    {
        $this->import('profiles', $this->profileRow('3003'));
        $this->import('profiles', $this->profileRow('3004'));
        $this->import('profiles', $this->profileRow('3001', ['PROFILE_INTERNALCATEGORY' => '1', 'MERGEDTO_PROFILE_ID' => '3003']));
        $this->import('profiles', $this->profileRow('3002', ['MERGEDTO_PROFILE_ID' => '3001']));
        $keep = $this->profile('3003');
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $html = $this->actingAs($user)->get(route('profiles.edit', $keep))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="anonymize-form" hidden data-confirm="([^"]+)"/', $html, $m));
        $this->assertStringContainsString("\n- SOYAD3004, AD3004 (#".$this->profile('3004')->id.', Fidelio 3004)', html_entity_decode($m[1]));
        $this->assertStringNotContainsString('3001', $m[1]);
        $this->assertStringNotContainsString('3002', $m[1]);

        $this->post(route('profiles.anonymize', $keep))->assertSessionHasNoErrors();
        $this->assertSame(['Anonim', 'Anonim'], [$this->profile('3003')->last_name, $this->profile('3004')->last_name]);
        $this->assertSame(['SOYAD3001', 'SOYAD3002, AD3002'], [$this->profile('3001')->display_name, $this->profile('3002')->display_name]);
        $this->assertContains('pms_legacy_raw_records:3001', $this->left());
        $again = $this->import('profiles', $this->profileRow('3001', ['PROFILE_INTERNALCATEGORY' => '1', 'MERGEDTO_PROFILE_ID' => '3003']));
        $this->assertSame([1, 0], [$again['updated'], $again['skipped']], 'şirket aktarılmayı sürdürür');
    }

    /** Fidelio birleştirmeyi geri alır ya da hedefini değiştirirse bağ güncellenir, özet ayrılır; RS PMS'te yapılan ya da kaynağı belirsiz bağ kalır. */
    public function test_a_changed_fidelio_merge_updates_the_link_but_never_a_merge_made_in_rs_pms(): void
    {
        foreach (['3005', '3003', '3004', '3001', '3002'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        $into = fn (string $l) => ($id = $this->profile($l)->merged_into_id) === null ? null : (string) DB::table('pms_profiles')->where('id', $id)->value('legacy_id');
        $stays = fn (string $l) => (int) DB::table('pms_profile_stats')->where('profile_id', $this->profile($l)->id)->value('stays');
        foreach (['3003' => 2, '3004' => 5] as $id => $n) {
            $this->import('stats', [['PROFILE_ID' => (string) $id, 'STAYS' => $n, 'NIGHTS' => $n, 'ROOM_REVENUE' => 0, 'OTHER_REVENUE' => 0]]);
        }
        $this->assertSame(['3003', 7], [$into('3004'), $stays('3003')]);
        $this->import('profiles', $this->profileRow('3004'));
        $this->assertSame('3003', $into('3004'), 'değişmeyen birleştirme kalır');
        $this->assertSame(1, $this->import('profiles', $this->profileRow('3004', ['MERGEDTO_PROFILE_ID' => '3005']))['unmerged']);
        $this->assertSame(['3005', 2], [$into('3004'), $stays('3003')], 'hedef değişti');
        $this->import('profiles', $this->profileRow('3004', ['MERGEDTO_PROFILE_ID' => '']));
        $this->assertSame([null, 'active', 5, 0], [$into('3004'), $this->profile('3004')->status, $stays('3004'), $stays('3005')], 'geri alındı');

        // RS PMS'te elle: Fidelio aynı hedefi gösterip sonra boşaltsa da, başka hedef gösterse de dokunulmaz
        app(ProfileMergeService::class)->merge($this->profile('3003'), $this->profile('3001'), null);
        foreach (['3003', '', '3005', ''] as $target) {
            $this->import('profiles', $this->profileRow('3001', ['MERGEDTO_PROFILE_ID' => $target]));
            $this->assertSame('3003', $into('3001'), 'elle birleştirme, MERGEDTO "'.$target.'"');
        }
        // Kaynağı belirsiz (iz de ham kayıtta hedef de yok): dokunulmaz
        DB::table('pms_profiles')->where('legacy_id', '3002')->update(['merged_into_id' => $this->profile('3005')->id]);
        $this->import('profiles', $this->profileRow('3002'));
        $this->assertSame('3005', $into('3002'));
    }

    /** Birleştirmenin kaynağı merged_at ile ayırt edilir: değişiklik kaydı saklama süresi dolup silinse de elle birleştirme geri alınmaz. */
    public function test_the_merge_source_is_known_after_the_audit_log_is_pruned(): void
    {
        $time = '2025-03-01 09:30:00';
        foreach (['3003', '3005', '3001', '3002'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        $merge = fn (string $l, ?string $to, ?string $at) => $this->import('profiles', $this->profileRow($l, ['MERGEDTO_PROFILE_ID' => $to, 'MERGETIME' => $at]));
        $into = fn (string $l) => $this->profile($l)->merged_into_id;
        app(ProfileMergeService::class)->merge($this->profile('3003'), $this->profile('3001'), null);
        $mergedAt = (string) $this->profile('3001')->merged_at;
        DB::table('pms_audit_logs')->delete();
        // Fidelio aynı hedefi kendi MERGETIME değeriyle gösterir (işaret ezilmez), sonra değiştirir, sonra boşaltır
        foreach ([['3003', $time], ['3003', null], ['3005', $time], [null, null]] as [$to, $at]) {
            $merge('3001', $to, $at);
            $this->assertSame([$this->profile('3003')->id, $mergedAt, 'merged'], [$into('3001'), (string) $this->profile('3001')->merged_at, $this->profile('3001')->status]);
        }

        // Fidelio birleştirmesi, MERGETIME dolu: hedef ve zaman değişir, sonra geri alınır
        $merge('3002', '3003', $time);
        $this->assertSame([$this->profile('3003')->id, $time], [$into('3002'), (string) $this->profile('3002')->merged_at]);
        $merge('3002', '3003', '2025-03-02 10:00:00');
        $merge('3002', '3005', '2025-03-03 10:00:00');
        $this->assertSame($this->profile('3005')->id, $into('3002'));
        $merge('3002', null, null);
        $this->assertSame([null, null, 'active'], [$into('3002'), $this->profile('3002')->merged_at, $this->profile('3002')->status]);

        // 1. yayınla aktarılmış, merged_at boş (MERGETIME yok), değişiklik kaydı yok: Fidelio birleştirmesi sayılır
        $merge('3002', '3003', null);
        $this->assertSame([$this->profile('3003')->id, null], [$into('3002'), $this->profile('3002')->merged_at]);
        $this->assertSame(1, $merge('3002', null, null)['unmerged']);
        $this->assertNull($into('3002'));
    }

    /** CSV yolunda birleştirme hedefi kilitlenir, anonimlik sonra okunur: kilit beklenirken anonimleşen profile bağ kurulmaz. */
    public function test_csv_import_does_not_link_to_a_target_anonymised_while_waiting_for_its_lock(): void
    {
        foreach (['3003', '3005'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        $target = $this->profile('3003')->id;
        $locked = false;
        DB::listen(function ($q) use (&$locked, $target) {
            if (! $locked && preg_match('/^select .?id.? from .?pms_profiles.? where .?id.? in \([?, ]+\) order by .?id.? asc/', $q->sql) && array_map('intval', $q->bindings) === [$target]) {
                $locked = true;
                DB::table('pms_profiles')->where('id', $target)->update(['anonymized_at' => now()]);
            }
        });
        $row = $this->profileRow('3005', ['MERGEDTO_PROFILE_ID' => '3003'])[0];
        $dir = sys_get_temp_dir().'/rk-csv-t-'.getmypid();
        @mkdir($dir);
        try {
            file_put_contents($dir.'/PRO_ISV_PROFILEINFO.csv', implode(';', array_keys($row))."\n".implode(';', $row)."\n");
            app(FidelioImporter::class)->run($this->property, $dir, ['only' => ['profiles']]);
        } finally {
            @unlink($dir.'/PRO_ISV_PROFILEINFO.csv');
            @rmdir($dir);
        }
        $this->assertSame([true, null], [$locked, $this->profile('3005')->merged_into_id]);
    }

    /** Anonim profil kalan profil olamaz: ekranda anlaşılır hata, aktarımda bağ kurulmaz. */
    public function test_an_anonymous_profile_cannot_be_the_kept_profile(): void
    {
        foreach (['3003', '3005'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        $stale = $this->profile('3003');
        app(ProfileAnonymizer::class)->anonymize($this->profile('3003'), null);
        foreach (['en' => 'An anonymised profile cannot', 'tr' => 'Anonimleştirilmiş profil kalan'] as $locale => $text) {
            app()->setLocale($locale);
            try {
                app(ProfileMergeService::class)->merge($stale, $this->profile('3005'), null);
                $this->fail('anonim profil kalan olamaz');
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith($text, $e->getMessage());
            }
        }
        $this->import('profiles', $this->profileRow('3005', ['MERGEDTO_PROFILE_ID' => '3003']));
        $this->assertSame([null, 'SOYAD3005', 'Anonim'], [$this->profile('3005')->merged_into_id, $this->profile('3005')->last_name, $this->profile('3003')->last_name]);
    }

    /** CSV yolunda (dilim kilidi yok) profil ve kalan profili tek sorguyla, id sırasıyla kilitlenir. */
    public function test_csv_import_locks_the_profile_and_its_survivor_together_in_id_order(): void
    {
        foreach (['3003', '3005', '3004'] as $id) {
            $this->import('profiles', $this->profileRow($id));
        }
        // Kalan profilin id'si küçük (3004 → 3003) ve büyük (3005 → 3004) iki durum
        DB::table('pms_profiles')->where('legacy_id', '3005')->update(['merged_into_id' => $this->profile('3004')->id]);
        $dir = sys_get_temp_dir().'/rk-csv-'.getmypid();
        @mkdir($dir);
        $locks = [];
        DB::listen(function ($q) use (&$locks) {
            if (preg_match('/^select .?id.? from .?pms_profiles.? where .?id.? in \([?, ]+\) order by .?id.? asc/', $q->sql)) {
                $locks[] = array_map('intval', $q->bindings);
            }
        });
        try {
            foreach (['3004' => ['3003', '3004'], '3005' => ['3003', '3005', '3004']] as $legacy => $expected) {
                $row = $this->profileRow((string) $legacy)[0];
                $file = $dir.'/PRO_ISV_PROFILEINFO.csv';
                file_put_contents($file, implode(';', array_keys($row))."\n".implode(';', $row)."\n");
                $locks = [];
                app(FidelioImporter::class)->run($this->property, $dir, ['only' => ['profiles']]);
                $ids = array_map(fn ($l) => $this->profile($l)->id, $expected);
                sort($ids);
                $this->assertSame([$ids], array_slice($locks, 0, 1), (string) $legacy);
            }
        } finally {
            @unlink($dir.'/PRO_ISV_PROFILEINFO.csv');
            @rmdir($dir);
        }
    }
}
