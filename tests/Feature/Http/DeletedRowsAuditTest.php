<?php

namespace Tests\Feature\Http;

use App\Domain\Housekeeping\Models\LostFoundItem;
use App\Domain\Housekeeping\Services\LostFoundService;
use App\Domain\Housekeeping\Services\TurndownService;
use App\Domain\Logo\LogoMappings;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Pos\Models\Outlet;
use App\Domain\Pos\Services\OutletService;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileExtrasService;
use App\Domain\Profiles\Services\ProfileMergeService;
use App\Domain\Profiles\Services\ProfileService;
use App\Domain\Rates\Models\RateAmount;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Rates\Services\RateCodeService;
use App\Domain\Rates\Services\RateRestrictionService;
use App\Domain\Rates\Services\TransactionCodeService;
use App\Domain\Reservations\Models\Block;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\BlockService;
use App\Domain\Reservations\Services\FixedChargeService;
use App\Domain\Reservations\Services\ReservationExtrasService;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Domain\DomainTestCase;

/** Silinen satırın izi: silmeden önce satırın (ve alt satırlarının) tamamı değişiklik kaydının eski değerlerinde, aynı işlemde. */
class DeletedRowsAuditTest extends DomainTestCase
{
    private User $admin;

    private Reservation $res;

    private int $type;

    private int $rate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($this->admin);
        $this->type = $this->roomType();
        $this->rate = $this->rateCode();
        $this->res = Reservation::findOrFail($this->reservation($this->type, $this->rate, '2026-12-01', 3));
    }

    /** @param array<string, mixed> $values */
    private function row(string $table, array $values): int
    {
        return (int) DB::table($table)->insertGetId($values);
    }

    private function own(string $table, string $code, array $extra = []): int
    {
        return $this->row($table, ['property_id' => $this->property, 'code' => $code, 'name' => $code] + $extra);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table, string $column, mixed $value): array
    {
        return DB::table($table)->where($column, $value)->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return array<string, mixed> son izin eski değerleri; kullanıcı ve tesis de yazılı */
    private function trace(string $type, int $id, string $action = 'row_deleted'): array
    {
        $log = DB::table('pms_audit_logs')->where('auditable_type', $type)->where('auditable_id', $id)->where('action', $action)->orderByDesc('id')->first();
        $this->assertNotNull($log, "$type $action izi yok");
        $this->assertSame([$this->admin->id, null], [(int) $log->user_id, $log->new_values && $action !== 'updated' ? $log->new_values : null]);

        return json_decode($log->old_values, true);
    }

    /** İşlem tablodaki satırları siler ve hepsini bütün kolonlarıyla ize yazar. */
    private function assertRowTraced(string $type, int $id, string $table, string $column, mixed $value, Closure $delete): void
    {
        $before = $this->rows($table, $column, $value);
        $this->assertNotEmpty($before, $table);
        $delete();
        $this->assertSame([], $this->rows($table, $column, $value), "$table silinmeli");
        $this->assertEquals([$table => $before], $this->trace($type, $id), $table);
    }

    /**
     * Kaydın kendisi ve alt satırları.
     *
     * @param  array<string, string>  $children  tablo => üst kayıt kolonu
     */
    private function assertRecordTraced(string $type, string $table, int $id, array $children, Closure $delete, array $extra = []): void
    {
        $expected = $this->rows($table, 'id', $id)[0];
        foreach ($children as $child => $column) {
            $this->assertNotEmpty($expected[$child] = $this->rows($child, $column, $id), $child);
        }
        $delete();
        $this->assertDatabaseMissing($table, ['id' => $id]);
        $this->assertEquals($expected + $extra, $this->trace($type, $id, 'deleted'), $table);
    }

    public function test_reservation_rows(): void
    {
        $r = $this->res;
        $options = app(ReservationOptionsService::class);
        $extras = app(ReservationExtrasService::class);
        $note = $options->addNote($r, null, 'Geç gelecek, ışığı açık bırakın', true, true, $this->admin->id);
        $this->assertRowTraced('reservation', $r->id, 'pms_notes', 'id', $note, fn () => $options->deleteNote($r, $note));

        $options->addSpecial($r, $this->own('pms_special_requests', 'BLKY'), 'Üst kat', $this->admin->id);
        $special = (int) DB::table('pms_reservation_special_requests')->value('id');
        $this->assertRowTraced('reservation', $r->id, 'pms_reservation_special_requests', 'id', $special, fn () => $options->removeSpecial($r, $special));

        $amenity = $options->addAmenity($r, $this->own('pms_amenities', 'MEYVE'), '2026-12-01', 'daily', 1, null, $this->admin->id);
        $options->setAmenityStatus($r, $amenity, 'delivered', $this->admin->id);
        $this->assertRowTraced('reservation', $r->id, 'pms_reservation_amenity_deliveries', 'reservation_amenity_id', $amenity, fn () => $options->setAmenityStatus($r, $amenity, 'pending', $this->admin->id));

        $dates = ['reservation_id' => $r->id, 'date_from' => '2026-12-01', 'date_to' => '2026-12-03'];
        $charge = $this->row('pms_fixed_charges', $dates + ['transaction_code_id' => $this->code('100'), 'amount' => 12.5]);
        $this->assertRowTraced('reservation', $r->id, 'pms_fixed_charges', 'id', $charge, fn () => app(FixedChargeService::class)->delete($r, $charge));
        $package = $this->row('pms_reservation_packages', $dates + ['package_id' => $this->own('pms_packages', 'XPK')]);
        $this->assertRowTraced('reservation', $r->id, 'pms_reservation_packages', 'id', $package, fn () => PackagePosting::detach($r, $package));
        $item = $this->row('pms_reservation_items', $dates + ['item_id' => $this->own('pms_items', 'YATAK')]);
        $this->assertRowTraced('reservation', $r->id, 'pms_reservation_items', 'id', $item,
            fn () => $this->delete(route('reservations.items.destroy', [$r, $item]))->assertSessionHasNoErrors());
        $rebate = $this->row('pms_reservation_rebates', ['reservation_id' => $r->id, 'rebate_code_id' => $this->own('pms_rebate_codes', 'PER10')]);
        $before = $this->rows('pms_reservation_rebates', 'id', $rebate);
        $this->delete(route('reservations.rebates.destroy', [$r, $rebate]))->assertSessionHasNoErrors();
        $this->assertEquals(['rebate' => 'PER10', 'pms_reservation_rebates' => $before], $this->trace('reservation', $r->id, 'updated'));

        // Oda özellikleri: yalnız çıkarılan yazılır; değişmeyen kayıt iz bırakmaz
        [$sea, $bath] = [$this->own('pms_room_features', 'DNZ9'), $this->own('pms_room_features', 'KVT9')];
        $extras->syncFeatures($r, [$sea, $bath]);
        $extras->syncFeatures($r, [$sea]);
        $this->assertEquals(['pms_reservation_features' => [['reservation_id' => $r->id, 'room_feature_id' => $bath]]], $this->trace('reservation', $r->id));
        $n = DB::table('pms_audit_logs')->count();
        $extras->syncFeatures($r, [$sea]);
        $this->assertSame([[$sea], $n], [$extras->features($r), DB::table('pms_audit_logs')->count()]);

        DB::table('pms_reservations')->where('id', $r->id)->update(['wants_turndown' => true, 'room_id' => DB::table('pms_rooms')->where('room_type_id', $this->type)->value('id')]);
        $turndown = app(TurndownService::class);
        $turndown->mark($this->property, '2026-12-01', $r->id, 'done', $this->admin->id);
        $this->assertRowTraced('reservation', $r->id, 'pms_turndowns', 'reservation_id', $r->id, fn () => $turndown->mark($this->property, '2026-12-01', $r->id, 'clear', $this->admin->id));
        $this->get(route('reservations.edit', $r))->assertOk();
        $this->get(route('setup.audit', ['from' => '01.01.2026', 'to' => '31.12.2026']))->assertOk()->assertSee(__('pms.audit_log.actions.row_deleted'));
    }

    /** Garanti kartı silinince iz kalır ama kart ve anahtar bilgisi değişiklik kaydına girmez. */
    public function test_a_removed_card_leaves_no_card_data_in_the_audit_log(): void
    {
        $extras = app(ReservationExtrasService::class);
        $extras->saveCard($this->res, ['card_holder' => 'KART SAHIBI', 'card_brand' => 'visa', 'card_last4' => '4242', 'card_expiry' => '09/31']);
        $card = (array) DB::table('pms_payment_tokens')->first();
        $this->assertNotEmpty($card['token']);
        $extras->saveCard($this->res->fresh(), ['card_remove' => true]);
        $this->assertSame([0, null], [DB::table('pms_payment_tokens')->count(), $this->res->fresh()->payment_token_id]);
        $row = $this->trace('reservation', $this->res->id)['pms_payment_tokens'][0];
        $this->assertEqualsCanonicalizing(['id', 'profile_id', 'reservation_id', 'provider', 'created_at', 'updated_at'], array_keys($row));
        $log = DB::table('pms_audit_logs')->get()->toJson();
        foreach (['KART SAHIBI', '4242', $card['token']] as $secret) {
            $this->assertStringNotContainsString(trim(json_encode($secret), '"'), $log);
        }
    }

    public function test_profile_rows(): void
    {
        $data = ['type' => 'individual', 'last_name' => 'Yılmaz', 'first_name' => 'Ayşe'];
        $p = app(ProfileService::class)->save($this->property, $data + ['address' => ['line1' => 'Girne Cad. 5', 'city' => 'Girne'], 'phone' => '+90 392 1112233', 'email' => 'ayse@example.test',
            'documents' => [['type' => 'passport', 'number' => 'U1234567'], ['type' => 'tc_id', 'number' => '10000000146']]], null, $this->admin->id);
        $tables = ['pms_profile_addresses', 'pms_profile_communications', 'pms_profile_identities'];
        $before = array_combine($tables, array_map(fn ($t) => $this->rows($t, 'profile_id', $p->id), $tables));
        app(ProfileService::class)->save($this->property, $data + ['documents' => []], $p, $this->admin->id);
        $traced = [];
        foreach (DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', $p->id)->where('action', 'row_deleted')->orderBy('id')->pluck('old_values') as $old) {
            foreach (json_decode($old, true) as $table => $rows) {
                $traced[$table] = array_merge($traced[$table] ?? [], $rows);
            }
        }
        $this->assertSame([1, 2, 2], array_map('count', array_values($before)));
        $this->assertEquals($before, $traced);
        $this->assertSame([], array_merge(...array_map(fn ($t) => $this->rows($t, 'profile_id', $p->id), $tables)));

        $extras = app(ProfileExtrasService::class);
        $other = Profile::findOrFail($this->res->profile_id);
        $rows = ['preference' => ['pms_profile_preferences', ['special_request_id' => $this->own('pms_special_requests', 'YUKSEK'), 'note' => 'Yüksek kat']],
            'membership' => ['pms_profile_memberships', ['membership_type_id' => $this->own('pms_membership_types', 'GLD'), 'number' => 'G-1']],
            'relation' => ['pms_profile_relations', ['related_profile_id' => $other->id, 'relation' => 'spouse']],
            'negotiated' => ['pms_profile_negotiated_rates', ['property_id' => $this->property, 'rate_code_id' => $this->rate]]];
        foreach ($rows as $kind => [$table, $values]) {
            $id = $this->row($table, ['profile_id' => $p->id] + $values);
            $row = $this->rows($table, 'id', $id);
            $extras->remove($p, $kind, $id, $this->admin->id);
            $this->assertDatabaseMissing($table, ['id' => $id]);
            $this->assertEquals($kind === 'negotiated' ? $row[0] : [$table => $row], $this->trace('profile', $p->id, $kind === 'negotiated' ? 'negotiated_rate_removed' : 'row_deleted'), $kind);
        }
        [$a, $b] = [$this->own('pms_marketing_codes', 'FUAR'), $this->own('pms_marketing_codes', 'WEB')];
        $extras->setMarketing($p, [$a, $b]);
        $extras->setMarketing($p, [$b]);
        $this->assertSame([$b], DB::table('pms_profile_marketing_codes')->where('profile_id', $p->id)->pluck('marketing_code_id')->all());
        $this->assertEquals(['pms_profile_marketing_codes' => [['profile_id' => $p->id, 'marketing_code_id' => $a]]], $this->trace('profile', $p->id));
    }

    /** Alt satır izi profil alanı değişikliği değildir: Fidelio'dan yeniden okuma eskisi gibi sürer; profil alanı değişince durur. */
    public function test_a_child_row_trace_does_not_stop_the_fidelio_update(): void
    {
        $import = fn (string $name) => app(FidelioImporter::class)->importFrom('profiles', $this->property,
            [['PROFILE_ID' => '8001', 'NAME1' => $name, 'NAME2' => 'A', 'PROFILE_INTERNALCATEGORY' => '4', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => '2024-01-15 10:00:00']], 'test');
        $import('ILK');
        $p = Profile::where('legacy_id', '8001')->firstOrFail();
        $id = $this->row('pms_profile_preferences', ['profile_id' => $p->id, 'special_request_id' => $this->own('pms_special_requests', 'SESSIZ')]);
        app(ProfileExtrasService::class)->remove($p, 'preference', $id, $this->admin->id);
        $this->trace('profile', $p->id);
        $import('IKINCI');
        $this->assertSame('IKINCI', $p->fresh()->last_name);
        $p->fresh()->update(['last_name' => 'ELLE']);
        $import('UCUNCU');
        $this->assertSame('ELLE', $p->fresh()->last_name);
    }

    /** Eski kayıt temizliği: silinen veriyi taşıyan kayıtlar (silme, birleştirme, ezilen takvim) süresiz kalır, öteki değişiklik kayıtları silinir. */
    public function test_log_cleanup_keeps_records_that_hold_deleted_rows(): void
    {
        $rows = ['pms_overbooking_limits' => [['id' => 1, 'stay_date' => '2020-01-01']]];
        $keep = [['reservation', 'row_deleted', ['pms_notes' => [['id' => 1]]]], ['room', 'deleted', ['id' => 5, 'number' => '101']], ['profile', 'merged', ['merged_profile' => 9]],
            ['profile', 'negotiated_rate_removed', ['id' => 3]], ['reservation', 'companion_removed', ['profile_id' => 4]], ['attachment', 'attachment_deleted', ['name' => 'a.pdf']],
            ['property', 'day_type_deleted', ['code' => 'A']], ['overbooking', 'updated', $rows], ['property', 'day_type_calendar', ['pms_day_type_calendar' => [['id' => 2]]]]];
        $drop = [['reservation', 'updated', ['notes' => 'eski']], ['reservation', 'created', null], ['profile', 'status_changed', ['status' => 'active']]];
        DB::table('pms_audit_logs')->delete();
        foreach ([...$keep, ...$drop] as [$type, $action, $old]) {
            Audit::record($type, 1, $action, $old, ['x' => 1], null, $this->property);
        }
        DB::table('pms_audit_logs')->update(['created_at' => now()->subDays(1200)]);
        Audit::record('reservation', 2, 'updated', ['notes' => 'yeni'], ['x' => 1], null, $this->property);

        $this->artisan('pms:daily-housekeeping')->assertSuccessful();

        $this->assertSame([...array_column($keep, 1), 'updated'], DB::table('pms_audit_logs')->orderBy('id')->pluck('action')->all());
        $this->assertSame($rows, json_decode((string) DB::table('pms_audit_logs')->where('auditable_type', 'overbooking')->value('old_values'), true));
    }

    /** Birleştirmede silinen satırlar (yineleyen iletişim, belge, tercih, aralarındaki bağlantı) ve toplanan istatistikler birleştirme kaydında; taşınanlar değil. */
    public function test_a_profile_merge_keeps_every_deleted_row(): void
    {
        $service = app(ProfileService::class);
        $data = ['type' => 'individual', 'last_name' => 'Kaya', 'documents' => [['type' => 'passport', 'number' => 'U7654321']], 'email' => 'kaya@example.test'];
        $keep = $service->save($this->property, $data + ['first_name' => 'Ali'], null, $this->admin->id);
        $drop = $service->save($this->property, $data + ['first_name' => 'A.', 'phone' => '+90 392 4445566'], null, $this->admin->id);
        [$both, $only] = [$this->own('pms_special_requests', 'YASTIK'), $this->own('pms_special_requests', 'KATLAR')];
        $this->row('pms_profile_preferences', ['profile_id' => $keep->id, 'special_request_id' => $both, 'note' => 'yumuşak']);
        $dup = $this->row('pms_profile_preferences', ['profile_id' => $drop->id, 'special_request_id' => $both, 'note' => 'sert']);
        $this->row('pms_profile_preferences', ['profile_id' => $drop->id, 'special_request_id' => $only]);
        $relation = $this->row('pms_profile_relations', ['profile_id' => $drop->id, 'related_profile_id' => $keep->id, 'relation' => 'spouse']);
        foreach ([$keep->id => 3, $drop->id => 4] as $id => $stays) {
            DB::table('pms_profile_stats')->insert(['profile_id' => $id, 'stays' => $stays]);
        }
        $expected = ['merged_profile' => $drop->id, 'name' => $drop->display_name,
            'pms_profile_relations' => $this->rows('pms_profile_relations', 'id', $relation), 'pms_profile_preferences' => $this->rows('pms_profile_preferences', 'id', $dup),
            'pms_profile_stats' => [...$this->rows('pms_profile_stats', 'profile_id', $keep->id), ...$this->rows('pms_profile_stats', 'profile_id', $drop->id)],
            'pms_profile_communications' => array_values(array_filter($this->rows('pms_profile_communications', 'profile_id', $drop->id), fn ($c) => $c['type'] === 'email')),
            'pms_profile_identities' => $this->rows('pms_profile_identities', 'profile_id', $drop->id)];
        app(ProfileMergeService::class)->merge($keep, $drop, $this->admin->id);
        $log = DB::table('pms_audit_logs')->where('auditable_type', 'profile')->where('auditable_id', $keep->id)->where('action', 'merged')->sole();
        $this->assertEquals($expected, json_decode($log->old_values, true));
        $this->assertSame([0, 0, 0, 2, 7], [$this->left('pms_profile_relations', $keep->id), $this->left('pms_profile_preferences', $drop->id), $this->left('pms_profile_identities', $drop->id),
            $this->left('pms_profile_preferences', $keep->id), (int) DB::table('pms_profile_stats')->where('profile_id', $keep->id)->value('stays')]);
    }

    private function left(string $table, int $profile): int
    {
        return DB::table($table)->where('profile_id', $profile)->count();
    }

    public function test_block_rows(): void
    {
        $blocks = app(BlockService::class);
        $second = $this->roomType('SUI', 3);
        $data = ['code' => 'GRP1', 'name' => 'Grup', 'type' => 'group', 'status' => 'tentative', 'start_date' => '2026-12-05', 'end_date' => '2026-12-08', 'rate_code_id' => $this->rate,
            'profile_id' => $this->res->profile_id];
        $block = $blocks->save($this->property, $data, [$this->type => 1, $second => 2], null, $this->admin->id);
        $this->assertCount(6, $before = $this->rows('pms_block_inventory', 'block_id', $block->id));
        $blocks->save($this->property, ['end_date' => '2026-12-07'] + $data, [$this->type => 1], $block, $this->admin->id);
        $left = array_column($this->rows('pms_block_inventory', 'block_id', $block->id), 'id');
        $gone = array_values(array_filter($before, fn ($r) => ! in_array($r['id'], $left, true)));
        $this->assertCount(4, $gone, 'çıkan tipin üç gecesi ve kalan tipin son gecesi');
        $this->assertEqualsCanonicalizing($gone, $this->trace('block', $block->id)['pms_block_inventory']);

        DB::table('pms_reservations')->where('id', $this->res->id)->update(['block_id' => $block->id]);
        $blocks->routeToMaster($block->fresh(), [$this->res->id], $this->admin->id);
        $this->assertRowTraced('block', $block->id, 'pms_routing_rules', 'source_reservation_id', $this->res->id,
            fn () => $this->assertSame(1, $blocks->removeRouting(Block::findOrFail($block->id), [$this->res->id])));
    }

    public function test_front_office_records(): void
    {
        $item = $this->row('pms_lost_found', ['property_id' => $this->property, 'found_at' => '2026-12-01', 'description' => 'Siyah şemsiye', 'status' => 'open', 'kind' => 'found']);
        app(LostFoundService::class)->note(LostFoundItem::findOrFail($item), 'Lobide bulundu', $this->admin->id);
        $this->assertRecordTraced('lost_found', 'pms_lost_found', $item, ['pms_lost_found_actions' => 'lost_found_id'], fn () => app(LostFoundService::class)->delete(LostFoundItem::findOrFail($item)));
        $this->assertSame(0, DB::table('pms_lost_found_actions')->count());

        $reason = $this->row('pms_reason_codes', ['property_id' => $this->property, 'category' => 'turnaway', 'code' => 'DOLU', 'name' => 'Otel dolu']);
        $turnaway = $this->row('pms_turnaways', ['property_id' => $this->property, 'business_date' => '2026-12-01', 'arrival_date' => '2026-12-05', 'nights' => 2, 'reason_code_id' => $reason, 'guest_name' => 'Örnek']);
        $this->assertRecordTraced('turnaway', 'pms_turnaways', $turnaway, [], fn () => $this->delete(route('turnaways.destroy', $turnaway))->assertSessionHas('status'));
        $this->delete(route('turnaways.destroy', $turnaway))->assertNotFound();
        $entry = $this->row('pms_logbook_entries', ['property_id' => $this->property, 'business_date' => '2026-12-01', 'department' => 'front_office', 'entry' => 'Asansör arızalı', 'created_by' => $this->admin->id]);
        $this->assertRecordTraced('logbook_entry', 'pms_logbook_entries', $entry, [], fn () => $this->delete(route('logbook.destroy', $entry))->assertSessionHas('status'));
        $report = $this->row('pms_saved_reports', ['property_id' => $this->property, 'user_id' => $this->admin->id, 'title' => 'Gelenler', 'dataset' => 'arrivals', 'filters' => '{"from":"2026-12-01"}']);
        $this->assertRecordTraced('saved_report', 'pms_saved_reports', $report, [], fn () => $this->delete(route('reports.saved.destroy', $report))->assertSessionHas('status'));
    }

    public function test_definition_records_with_their_child_rows(): void
    {
        $go = fn (string $route, array|int $args) => fn () => $this->delete(route($route, $args))->assertSessionHas('status');
        $feature = $this->own('pms_room_features', 'BLK9');
        $type = $this->roomType('XTP', 2);
        [$room, $next] = DB::table('pms_rooms')->where('room_type_id', $type)->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $this->row('pms_room_connections', ['room_id' => $room, 'connected_room_id' => $next]);
        DB::table('pms_room_feature_room')->insert(['room_id' => $room, 'room_feature_id' => $feature]);
        $this->assertRecordTraced('room', 'pms_rooms', $room, ['pms_room_feature_room' => 'room_id', 'pms_room_connections' => 'room_id'], $go('setup.rooms.destroy', $room));
        DB::table('pms_rooms')->where('id', $next)->delete();
        DB::table('pms_inventory_daily')->where('room_type_id', $type)->delete();
        $list = $this->row('pms_checklist_templates', ['property_id' => $this->property, 'key' => 'inspection', 'code' => 'KNT', 'name' => 'Kontrol', 'room_type_id' => $type]);
        $this->assertRecordTraced('room_type', 'pms_room_types', $type, [], $go('setup.room-types.destroy', $type), ['checklist_template_ids' => [$list]]);

        $package = $this->own('pms_packages', 'XPK');
        $element = fn () => $this->row('pms_package_elements', ['package_id' => $package, 'transaction_code_id' => $this->code('100'), 'amount_adult' => 5]);
        $first = $element();
        $this->assertRowTraced('package', $package, 'pms_package_elements', 'id', $first, $go('setup.packages.elements.destroy', [$package, $first]));
        $element();
        $this->assertRecordTraced('package', 'pms_packages', $package, ['pms_package_elements' => 'package_id'], $go('setup.packages.destroy', $package));
        $item = $this->own('pms_items', 'BESIK');
        $this->assertRecordTraced('item', 'pms_items', $item, [], $go('setup.items.destroy', $item));
        $category = $this->own('pms_rate_categories', 'KTG');
        $this->assertRecordTraced('rate_category', 'pms_rate_categories', $category, [], $go('setup.categories.destroy', $category));
        $season = $this->own('pms_seasons', 'YAZ9');
        $range = fn (string $m) => $this->row('pms_season_dates', ['season_id' => $season, 'date_from' => "2027-$m-01", 'date_to' => "2027-$m-20"]);
        $first = $range('06');
        $this->assertRowTraced('season', $season, 'pms_season_dates', 'id', $first, $go('setup.seasons.dates.destroy', [$season, $first]));
        $range('07');
        $this->assertRecordTraced('season', 'pms_seasons', $season, ['pms_season_dates' => 'season_id'], $go('setup.seasons.destroy', $season));
        $group = $this->own('pms_transaction_code_groups', 'XGR', ['type' => 'revenue']);
        $this->assertRecordTraced('transaction_code_group', 'pms_transaction_code_groups', $group, [], $go('setup.groups.destroy', $group));
        $step = $this->row('pms_migration_checklist', ['property_id' => $this->property, 'title' => 'Kasa sayımı', 'sort' => 900]);
        $this->assertRecordTraced('migration_step', 'pms_migration_checklist', $step, [], $go('setup.migration.step.delete', $step));

        $commission = $this->own('pms_commission_codes', 'KM10', ['currency_code' => 'TRY']);
        $this->row('pms_commission_rules', ['commission_code_id' => $commission, 'percent' => 10]);
        $this->assertRecordTraced('commission_code', 'pms_commission_codes', $commission, ['pms_commission_rules' => 'commission_code_id'], $go('setup.commission-codes.destroy', $commission));
        $policy = $this->own('pms_cancellation_policies', 'IP24');
        $this->row('pms_cancellation_policy_rules', ['policy_id' => $policy, 'days_before_arrival' => 1, 'penalty_type' => 'percent', 'penalty_value' => 50]);
        $this->assertRecordTraced('cancellation_policy', 'pms_cancellation_policies', $policy, ['pms_cancellation_policy_rules' => 'policy_id'], $go('setup.policies.destroy', ['cancellation', $policy]));
        $exemption = $this->own('pms_tax_exemptions', 'DIP');
        $this->row('pms_tax_exemption_codes', ['tax_exemption_id' => $exemption, 'transaction_code_id' => $this->code('100')]);
        $this->assertRecordTraced('tax_exemption', 'pms_tax_exemptions', $exemption, ['pms_tax_exemption_codes' => 'tax_exemption_id'], $go('setup.tax-exemptions.destroy', $exemption));

        $this->put(route('setup.inspection-checklists.update', $list), ['code' => 'KNT', 'name' => 'Kontrol', 'steps' => "*Yatak\nBanyo", 'is_active' => '1'])->assertSessionHasNoErrors();
        $steps = $this->rows('pms_checklist_steps', 'checklist_template_id', $list);
        $this->put(route('setup.inspection-checklists.update', $list), ['code' => 'KNT', 'name' => 'Kontrol', 'steps' => 'Balkon', 'is_active' => '1'])->assertSessionHasNoErrors();
        $this->assertEquals($steps, $this->trace('checklist_template', $list, 'updated')['pms_checklist_steps']);
        $this->assertRecordTraced('checklist_template', 'pms_checklist_templates', $list, ['pms_checklist_steps' => 'checklist_template_id'], $go('setup.inspection-checklists.destroy', $list));

        $role = $this->row('pms_roles', ['code' => 'GECICI', 'name' => 'Geçici']);
        DB::table('pms_role_permissions')->insert(['role_id' => $role, 'permission_id' => DB::table('pms_permissions')->value('id')]);
        $this->assertRecordTraced('role', 'pms_roles', $role, ['pms_role_permissions' => 'role_id'], fn () => $this->delete(route('setup.roles.destroy', $role)));
        $outlet = $this->own('pms_outlets', 'XBAR');
        DB::table('pms_transaction_codes')->where('id', $this->code('100'))->update(['outlet_id' => $outlet]);
        $this->assertRecordTraced('outlet', 'pms_outlets', $outlet, [], fn () => app(OutletService::class)->delete(Outlet::findOrFail($outlet)), ['transaction_code_ids' => [$this->code('100')]]);
        LogoMappings::save($this->property, 'transaction_code', $this->code('100'), '600.01', 'OTEL');
        $map = (int) DB::table('pms_logo_account_mappings')->where('logo_account_code', '600.01')->value('id');
        $this->assertRecordTraced('logo_mapping', 'pms_logo_account_mappings', $map, [], fn () => LogoMappings::save($this->property, 'transaction_code', $this->code('100'), '', null));
    }

    public function test_rate_code_and_department_code_child_rows(): void
    {
        $rate = $this->rateCode('XRT');
        $detail = $this->row('pms_rate_amounts', ['rate_code_id' => $rate, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_1' => 100, 'price_2' => 120]);
        $second = $this->roomType('SUI', 1);
        foreach ([$this->type, $second] as $t) {
            DB::table('pms_rate_amount_room_types')->insert(['rate_amount_id' => $detail, 'room_type_id' => $t]);
        }
        DB::table('pms_rate_code_room_types')->insert(['rate_code_id' => $rate, 'room_type_id' => $this->type]);
        app(RateCodeService::class)->saveDetail(RateCode::findOrFail($rate), ['price_2' => 130], [$this->type], RateAmount::findOrFail($detail), $this->admin->id);
        $this->assertEquals([$second], array_column($this->trace('rate_amount', $detail)['pms_rate_amount_room_types'], 'room_type_id'));
        $expected = ['pms_rate_amount_room_types' => $this->rows('pms_rate_amount_room_types', 'rate_amount_id', $detail), 'pms_rate_amounts' => $this->rows('pms_rate_amounts', 'id', $detail),
            'pms_rate_code_room_types' => $this->rows('pms_rate_code_room_types', 'rate_code_id', $rate)];
        app(RateCodeService::class)->delete(RateCode::findOrFail($rate));
        $this->assertEquals($expected, $this->trace('rate_code', $rate));
        $this->assertSame('XRT', $this->trace('rate_code', $rate, 'deleted')['code']);

        $service = app(TransactionCodeService::class);
        $tax = (int) DB::table('pms_taxes')->where('property_id', $this->property)->value('id');
        $data = ['code' => '977', 'name' => 'Deneme', 'type' => 'revenue', 'group_id' => DB::table('pms_transaction_code_groups')->where('property_id', $this->property)->value('id')];
        $code = $service->save($this->property, $data, [['tax_id' => $tax, 'valid_from' => '2026-01-01', 'valid_to' => null]]);
        $links = $this->rows('pms_transaction_code_taxes', 'transaction_code_id', $code->id);
        $service->save($this->property, ['name' => 'Yeni ad'] + $data, [['tax_id' => $tax, 'valid_from' => '2026-01-01', 'valid_to' => null]], $code);
        $this->assertSame($links, $this->rows('pms_transaction_code_taxes', 'transaction_code_id', $code->id), 'vergi değişmedi: satır ve iz yok');
        $this->assertRowTraced('transaction_code', $code->id, 'pms_transaction_code_taxes', 'transaction_code_id', $code->id, fn () => $service->save($this->property, $data, [], $code));
        $service->save($this->property, $data, [['tax_id' => $tax, 'valid_from' => null, 'valid_to' => null]], $code);
        $this->assertRowTraced('transaction_code', $code->id, 'pms_transaction_code_taxes', 'transaction_code_id', $code->id, fn () => $service->delete(TransactionCode::findOrFail($code->id)));
    }

    /** Toplu yazılan takvimler: ezilen ve silinen günlerin eski satırları tek izde. */
    public function test_calendars_keep_the_overwritten_rows(): void
    {
        $restrictions = app(RateRestrictionService::class);
        $days = [CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-12'), range(1, 7)];
        $restrictions->apply($this->property, $this->rate, null, ...[...$days, ['min_los' => 2], $this->admin->id]);
        $rows = $this->rows('pms_rate_restrictions', 'rate_code_id', $this->rate);
        $restrictions->apply($this->property, $this->rate, null, ...[...$days, ['min_los' => 4], $this->admin->id]);
        $last = fn (string $type, int $id) => json_decode(DB::table('pms_audit_logs')->where('auditable_type', $type)->where('auditable_id', $id)->orderByDesc('id')->value('old_values') ?? 'null', true);
        $this->assertEquals(['pms_rate_restrictions' => $rows], $last('rate_restriction', $this->rate));
        $rows = $this->rows('pms_rate_restrictions', 'rate_code_id', $this->rate);
        $this->assertSame(3, $restrictions->apply($this->property, $this->rate, null, ...[...$days, [], $this->admin->id]));
        $this->assertEquals([['pms_rate_restrictions' => $rows], []], [$last('rate_restriction', $this->rate), $this->rows('pms_rate_restrictions', 'rate_code_id', $this->rate)]);

        foreach (['2026-12-10' => 1, '2026-12-11' => 2, '2026-12-13' => 3] as $date => $limit) {
            $this->row('pms_overbooking_limits', ['property_id' => $this->property, 'room_type_id' => $this->type, 'date' => $date, 'limit' => $limit]);
        }
        $rows = array_slice($this->rows('pms_overbooking_limits', 'property_id', $this->property), 0, 2);
        $this->post(route('overbooking.save'), ['room_types' => [$this->type], 'from' => '10.12.2026', 'to' => '12.12.2026', 'value' => 0])->assertSessionHas('status');
        $this->assertEquals([['pms_overbooking_limits' => $rows], 1], [$last('overbooking', $this->property), DB::table('pms_overbooking_limits')->count()]);

        $type = $this->own('pms_day_types', 'BYR');
        $this->row('pms_day_type_calendar', ['property_id' => $this->property, 'date' => '2026-12-10', 'day_type_id' => $type]);
        $rows = $this->rows('pms_day_type_calendar', 'day_type_id', $type);
        $post = ['date_from' => '09.12.2026', 'date_to' => '11.12.2026', 'days' => range(0, 6)];
        $this->post(route('setup.day-types.calendar'), $post + ['day_type_id' => $type])->assertSessionHas('status');
        $this->assertEquals(['pms_day_type_calendar' => $rows], $last('property', $this->property));
        $rows = ['pms_day_type_calendar' => $this->rows('pms_day_type_calendar', 'day_type_id', $type), 'pms_day_types' => $this->rows('pms_day_types', 'id', $type)];
        $this->delete(route('setup.day-types.destroy', $type))->assertSessionHas('status');
        $this->assertEquals(['code' => 'BYR', 'name' => 'BYR', 'days' => 3] + $rows, $last('property', $this->property));
    }

    /** İz yazılamazsa silme de geri alınır; dıştaki işlem geri alınırsa ikisi de. Silinecek satır yoksa iz yok. */
    public function test_the_delete_and_its_trace_stand_or_fall_together(): void
    {
        $note = app(ReservationOptionsService::class)->addNote($this->res, null, 'Kalmalı', false, false, null);
        $q = fn () => DB::table('pms_notes')->where('id', $note);
        try {
            DeletedRows::of('reservation', $this->res->id, 999999, $q());   // olmayan tesis: iz yabancı anahtara takılır
            $this->fail('iz yazılamadı, silme sürmemeli');
        } catch (QueryException) {
            $this->assertTrue($q()->exists());
        }
        try {
            DB::transaction(function () use ($q) {
                DeletedRows::of('reservation', $this->res->id, $this->property, $q());
                throw new RuntimeException('geri al');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame([true, 0], [$q()->exists(), DB::table('pms_audit_logs')->where('action', 'row_deleted')->count()]);
        $this->assertSame(0, DeletedRows::of('reservation', $this->res->id, $this->property, DB::table('pms_notes')->where('id', 0)));
        $this->assertSame(0, DeletedRows::record('item', 1, $this->property, DB::table('pms_items')->where('id', 0)));
        $this->assertSame(0, DB::table('pms_audit_logs')->whereIn('action', ['row_deleted', 'deleted'])->count());
    }
}
