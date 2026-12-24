<?php

namespace Tests\Feature\Http;

use App\Http\Controllers\Setup\CodeTableController;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Audit\AuditText;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Değişiklik kaydına giren her tablo, alan, kayıt türü ve işlemin adı iki dilde var (HATA-148 kalanı, QA am). Kod taranır: Audit::record /
 * DeletedRows çağrıları, Audited modelleri, kod tabloları, birleştirmenin dokunduğu tablolar ve genel ayarlar. Yeni alan adsız kalırsa hangi
 * alan olduğunu yazarak kırılır: adı lang/{en,tr}/pms.php audit_log.fields'e eklenir.
 */
class AuditFieldNamesTest extends DomainTestCase
{
    /** Adı çalışırken seçilen tablolar (PolicyController, silmenin alt satırları) */
    private const TABLES = ['pms_cancellation_policy_rules', 'pms_deposit_policy_rules', 'pms_early_late_policy_rules', 'pms_day_types', 'pms_reservation_items', 'pms_reservation_rebates',
        'pms_reservation_amenity_deliveries', 'pms_reservation_features', 'pms_profile_preferences', 'pms_profile_addresses', 'pms_profile_memberships', 'pms_profile_stats'];

    /** Değişkenle verilen alanlar: işlem özetleri ve Geçiş Merkezi, tarama, giriş ekranı, rezervasyon ayarları */
    private const KEYS = ['reversed', 'corrected', 'used', 'unused', 'closed', 'unlimited', 'night_amount', 'ratio', 'basis_amount', 'floor', 'ceiling', 'rule_id', 'requested',
        'inbox_path', 'auto_link', 'logo', 'background', 'overlay', 'queue_rooms', 'day_use_same_day_arrival', 'meals_first_day', 'meals_departure_day', 'meals_day_use',
        'breakfast', 'lunch', 'dinner', 'enabled', 'live_sync.enabled', 'live_sync.every_minutes', 'live_sync.days_ahead', 'fidelio_daily.enabled', 'silence_pbx.enabled',
        'silence_tv.enabled', 'night_audit.enabled', 'recon_email.enabled', 'recon_email.recipients', 'recon_email.run_time', 'checklist.last_audit', 'pms_attachments',
        '2026-12-01 rooms_sold', '2026-12-01 room_revenue', '2026-12-01 fnb_revenue', 'pms_profile_negotiated_rates.dropped'];

    /** Adı parçalardan kurulan işlemler ve satırsız kayıt türleri */
    private const ACTIONS = ['created', 'updated', 'deleted', 'status_changed', 'row_deleted', 'cancellation_penalty', 'cancellation_penalty_exists', 'no_show_penalty',
        'no_show_penalty_exists', 'deposit_paid', 'deposit_cancelled', 'fidelio_sync_start', 'fidelio_sync_resume', 'fidelio_sync_pause', 'fidelio_sync_restart',
        'fidelio_sync_catchup', 'fidelio_sync_skip_in_house'];

    /** @return array{tables: array<string, bool>, keys: array<string, bool>, types: array<string, bool>, actions: array<string, bool>} tables: true = satırı kayda girer */
    private function scan(): array
    {
        [$tables, $keys, $types, $actions] = [array_fill_keys(self::TABLES, true), array_fill_keys(self::KEYS, true), [], array_fill_keys(self::ACTIONS, true)];
        foreach (File::allFiles(app_path()) as $file) {
            $code = $file->getContents();
            if (str_contains($code, 'use Audited;')) {
                $class = 'App\\'.strtr(substr($file->getRelativePathname(), 0, -4), '/', '\\');
                $tables[(new $class)->getTable()] = $types[Audit::typeOf($class)] = true;
            }
            preg_match_all('/(DeletedRows::(?:of|record|snapshot)|Audit::record(?:OrFail)?)\((.*?);\n/s', $code, $calls, PREG_SET_ORDER);
            foreach ($calls as [, $method, $args]) {
                preg_match_all('/pms_[a-z_]+/', $args, $m);
                $tables += array_fill_keys(array_filter($m[0], Schema::hasTable(...)), true);
                preg_match_all("/'([a-z][a-zA-Z0-9_.]*)' =>/", $args, $m);
                $keys += array_fill_keys($m[1], true);
                if (! str_ends_with($method, 'snapshot') && preg_match("/^'([a-z_]+)', /", $args, $m)) {
                    $types[$m[1]] = true;
                }
                if (str_starts_with($method, 'Audit::') && preg_match('/^[^,]+, [^,]+, ([^,]+)/', $args, $m) && ! str_contains($m[1], "'.") && ! str_contains($m[1], ".'")) {
                    preg_match_all("/(?:^|[?:] )'([a-z_]+)'/", $m[1], $m);
                    $actions += array_fill_keys($m[1], true);
                }
            }
        }
        foreach (array_keys($types) as $type) {
            if ($type !== 'migration' && Schema::hasTable($table = 'pms_'.Str::plural($type))) {   // 'migration' Geçiş Merkezi'dir, tablo değil
                $tables[$table] = true;
            }
        }
        foreach ((new \ReflectionClass(CodeTableController::class))->getConstant('TABLES') as $def) {
            $tables[$def['table']] = true;
        }
        foreach (GlobalSettings::GROUPS as $fields) {
            $keys += array_fill_keys(array_keys($fields), true);
        }
        // Birleştirme: profile bağlı bütün tablolar "tablo.kolon" ile yazılır; benzersiz anahtarında profil olanın yineleyen satırları da
        foreach (Schema::getTableListing() as $table) {
            $table = Str::afterLast($table, '.');
            foreach (Schema::getForeignKeys($table) as $fk) {
                if ($fk['foreign_table'] === 'pms_profiles') {
                    $keys[$table.'.'.$fk['columns'][0]] = true;
                    foreach (Schema::getIndexes($table) as $index) {
                        if ($index['unique'] && in_array($fk['columns'][0], $index['columns'], true)) {
                            $tables[$table] = true;
                        }
                    }
                }
            }
        }
        ksort($tables);

        return compact('tables', 'keys', 'types', 'actions');
    }

    public function test_every_audited_table_field_type_and_action_has_a_name_in_both_languages(): void
    {
        $scan = $this->scan();
        $this->assertGreaterThan(60, count($scan['tables']));
        $this->assertGreaterThan(100, count($scan['keys']));
        foreach (['en', 'tr'] as $locale) {
            app()->setLocale($locale);
            $missing = [];
            foreach (array_keys($scan['tables']) as $table) {
                $missing[] = AuditText::label($table) === $table ? 'tablo '.$table : null;
                foreach ($this->columns($table) as $column) {
                    $missing[] = AuditText::label($column) === $column ? 'alan '.$table.'.'.$column : null;
                }
            }
            foreach (array_keys($scan['keys']) as $key) {
                $label = AuditText::label($key);
                $missing[] = $label === $key || str_contains($label, 'pms_') || preg_match('/(^|· )[a-z]+(_[a-z0-9]+)+$/', $label) ? 'alan '.$key : null;
            }
            foreach (array_keys($scan['types']) as $type) {
                $missing[] = AuditText::type($type) === $type ? 'tür '.$type : null;
            }
            foreach (array_keys((new \ReflectionClass(CodeTableController::class))->getConstant('TABLES')) as $key) {
                $missing[] = AuditText::type('code:'.$key) === 'code:'.$key ? 'tür code:'.$key : null;
            }
            foreach (array_keys($scan['actions']) as $action) {
                $missing[] = AuditText::action($action) === $action ? 'işlem '.$action : null;
            }
            $this->assertSame([], array_values(array_unique(array_filter($missing))), $locale.': adı olmayanlar');
        }
    }

    /** Aynı satırda iki alanın adı aynı olmaz (ekranda ham kolon adı parantezle görünürdü, ör. "Record no. (notable_id)"). */
    public function test_two_fields_of_one_row_never_share_a_name(): void
    {
        $tables = array_keys($this->scan()['tables']);
        foreach (['en', 'tr'] as $locale) {
            app()->setLocale($locale);
            $same = [];
            foreach ($tables as $table) {
                foreach (collect($this->columns($table))->groupBy(AuditText::label(...)) as $label => $columns) {
                    if ($columns->count() > 1) {
                        $same[] = $table.': '.$label.' = '.$columns->implode(', ');
                    }
                }
            }
            $this->assertSame([], $same, $locale);
        }
    }

    /** 0/1 yalnız evet / hayır kolonunda Evet / Hayır olur; kullanıcı no tutan kolon kullanıcı adıyla görünür. */
    public function test_flags_and_user_columns_are_recognised_from_the_schema(): void
    {
        $wrong = [];
        foreach (array_keys($this->scan()['tables']) as $table) {
            $users = collect(Schema::getForeignKeys($table))->where('foreign_table', 'pms_users')->pluck('columns')->flatten()->all();
            foreach (Schema::getColumns($table) as $c) {
                if (in_array($c['name'], Audit::SECRET, true)) {
                    continue;
                }
                if (AuditText::isFlag($c['name']) !== ($c['type'] === 'tinyint(1)')) {
                    $wrong[] = ($c['type'] === 'tinyint(1)' ? 'evet/hayır değil: ' : 'evet/hayır sayılıyor: ').$table.'.'.$c['name'];
                }
                if (in_array($c['name'], $users, true) && ! AuditText::isUser($c['name'])) {
                    $wrong[] = 'kullanıcı değil: '.$table.'.'.$c['name'];
                }
            }
        }
        $this->assertSame([], $wrong);
    }

    /** Birleştirme kaydı ve rezervasyon değişikliği ekranda: ham ad, 0/1 ve kullanıcı no görünmez. */
    public function test_the_screen_shows_names_yes_no_and_user_names(): void
    {
        $this->seed(DemoDataSeeder::class);
        $this->property = (int) DB::table('pms_properties')->value('id');
        $user = User::create(['username' => 'AYSE', 'name' => 'Ayşe', 'email' => 'ayse@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        Audit::record('profile', 7, 'merged', ['merged_profile' => 9, 'pms_profile_preferences' => [['id' => 3, 'created_by' => $user->id, 'is_active' => 1]]],
            ['pms_legacy_stays.profile_id' => 4, 'pms_attachments' => 2, 'pms_notes.notable_id' => 1], null, $this->property);
        Audit::record('reservation', 1, 'check_out_undone', ['checked_in_by' => $user->id, 'credit_limit_unlimited' => 0, 'checked_out_by' => 99999, 'adults' => 1],
            ['share_group_id' => 5, 'total_room_amount' => '1.00', 'returned_to' => 'Resepsiyon', 'legacy_created_by' => '12', 'notable_id' => 6, 'id' => 1], null, $this->property);

        $this->assertSame(['01.12.2026 · Rooms sold', '#99999', '1', '12', 'Resepsiyon'], [AuditText::label('2026-12-01 rooms_sold'), AuditText::value(99999, 'checked_out_by'),
            AuditText::value(1, 'adults'), AuditText::value('12', 'legacy_created_by'), AuditText::value('Resepsiyon', 'returned_to')]);
        foreach (['en' => ['Preferences', 'Created by', 'Past stays from Fidelio', 'Linked record no.', 'Share group', 'Check-out undone', 'No'],
            'tr' => ['Tercihler', 'Oluşturan', 'Fidelio geçmiş konaklamaları', 'Bağlı kayıt no', 'Oda paylaşım grubu', 'Çıkış geri alındı', 'Hayır']] as $locale => $texts) {
            $user->update(['locale' => $locale]);
            $html = $this->actingAs($user->fresh())->get('/settings/audit-log')->assertOk()->getContent();
            foreach ([...$texts, 'AYSE'] as $text) {
                $this->assertStringContainsString(e($text), $html);
            }
            $this->assertDoesNotMatchRegularExpression('/\(notable_id\)|pms_(profile_preferences|legacy_stays|attachments)|share_group_id|total_room_amount|merged_profile|check_out_undone/', strip_tags($html));
        }
    }

    /** @return list<string> satırı kayda girince görünen kolonlar */
    private function columns(string $table): array
    {
        return array_values(array_diff(Schema::getColumnListing($table), Audit::SECRET));
    }
}
