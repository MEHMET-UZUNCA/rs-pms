<?php

namespace Tests\Feature\Http;

use App\Models\User;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Tester senaryosu (IDOR): 1. tesisin yöneticisi, 2. tesisin kayıtlarını URL'deki numarayla açamamalı / değiştirememeli.
 * Her parametreli rota otomatik denenir; 2. tesis kayıtları 1. tesisin örnek kayıtlarından kopyalanır.
 */
class CrossPropertyAccessScenarioTest extends DomainTestCase
{
    private int $p2;

    private static ?int $userId = null;

    /** @var array<string, int> parametre => 2. tesis kaydı */
    private array $ids = [];

    /** @var array<string, string> parametre => tablo */
    private array $tables = [];

    private const PARAM_TABLES = [
        'reservation' => 'pms_reservations', 'folio' => 'pms_folios', 'invoice' => 'pms_invoices', 'profile' => 'pms_profiles', 'block' => 'pms_blocks',
        'rate' => 'pms_rate_codes', 'room' => 'pms_rooms', 'outlet' => 'pms_outlets', 'shift' => 'pms_cashier_shifts', 'exchange' => 'pms_currency_exchanges',
        'posting' => 'pms_postings', 'transfer' => 'pms_cash_transfers', 'move' => 'pms_reservation_room_moves', 'code' => 'pms_transaction_codes',
        'item' => 'pms_lost_found', 'trace' => 'pms_traces', 'outage' => 'pms_room_outages', 'deposit' => 'pms_deposit_requests', 'charge' => 'pms_fixed_charges',
        'rule' => 'pms_routing_rules', 'detail' => 'pms_rate_amounts',
    ];

    /** {id} rotaları: URI öneki => tablo */
    private const ID_TABLES = [
        'ayarlar/arayuzler' => 'pms_pbx_interfaces', 'ayarlar/departman-gruplari' => 'pms_transaction_code_groups', 'ayarlar/fiyat-kategorileri' => 'pms_rate_categories',
        'ayarlar/paketler' => 'pms_packages', 'ayarlar/sezonlar' => 'pms_seasons', 'ayarlar/vergiler' => 'pms_taxes', 'ayarlar/zamanlanmis-gorevler' => 'pms_scheduled_tasks',
        'bagaj' => 'pms_luggage', 'cari' => 'pms_ar_accounts', 'defter' => 'pms_logbook_entries', 'turnaway' => 'pms_turnaways', 'uyandirma' => 'pms_wakeup_calls', 'ayarlar/gecis-merkezi/adim' => 'pms_migration_checklist',
        'ayarlar/odeme-turleri' => 'pms_payment_types',
    ];

    /** @var array<string, int> tablo => 2. tesis kopyası */
    private array $copies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DemoDataSeeder::class);
        $row = (array) DB::table('pms_properties')->where('id', $this->property)->first();
        unset($row['id']);
        $row['code'] = 'P2X';
        $row['name'] = 'Diğer Otel';
        $this->p2 = DB::table('pms_properties')->insertGetId($row);
    }

    /** 1. tesisten bir satırı 2. tesise kopyalar; tablo yoksa / boşsa null. */
    private function copy(string $table): ?int
    {
        if (array_key_exists($table, $this->copies)) {
            return $this->copies[$table];
        }
        if (! Schema::hasTable($table)) {
            return $this->copies[$table] = null;
        }
        $cols = Schema::getColumnListing($table);
        $q = DB::table($table);
        if (in_array('property_id', $cols, true)) {
            $q->where('property_id', $this->property);
        } elseif (in_array('folio_id', $cols, true)) {
            $q->whereIn('folio_id', DB::table('pms_folios')->where('property_id', $this->property)->pluck('id'));
        } elseif (in_array('reservation_id', $cols, true)) {
            $q->whereIn('reservation_id', DB::table('pms_reservations')->where('property_id', $this->property)->pluck('id'));
        }
        $src = $q->orderByDesc('id')->first();
        $row = $src ? (array) $src : $this->blank($table);
        if ($row === null) {
            return $this->copies[$table] = null;
        }
        unset($row['id']);
        foreach ($row as $k => $v) {
            if (in_array($k, ['code', 'number', 'confirmation_number', 'folio_number', 'invoice_number', 'booking_number', 'account_number', 'username', 'email', 'name'], true) && is_string($v)) {
                $row[$k] = substr($v, 0, 4).'X'.random_int(100, 999);
            }
        }
        if (in_array('property_id', $cols, true)) {
            $row['property_id'] = $this->p2;
        }
        // Alt kayıtlar 2. tesisin üst kaydına bağlanır
        foreach (['folio_id' => 'pms_folios', 'reservation_id' => 'pms_reservations', 'rate_code_id' => 'pms_rate_codes', 'profile_id' => 'pms_profiles'] as $fk => $parent) {
            if (array_key_exists($fk, $row) && $row[$fk] !== null && $table !== $parent && ($p = $this->copy($parent))) {
                $row[$fk] = $p;
            }
        }

        try {
            Schema::disableForeignKeyConstraints();   // IDOR denemesi: bütünlük gerekmez (SQLite ve MariaDB)
            try {
                return $this->copies[$table] = DB::table($table)->insertGetId($row);
            } finally {
                Schema::enableForeignKeyConstraints();
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, "kopyalanamadı $table: ".substr($e->getMessage(), 0, 700)."\n");

            return $this->copies[$table] = null;
        }
    }

    /** Kaynak satır yoksa zorunlu sütunlarla en küçük satır. */
    private function blank(string $table): ?array
    {
        $row = [];
        foreach (Schema::getColumns($table) as $c) {
            if ($c['name'] === 'id' || $c['nullable'] || $c['default'] !== null) {
                continue;
            }
            $t = strtolower($c['type_name']);
            $row[$c['name']] = match (true) {
                $c['name'] === 'property_id' => $this->p2,
                str_contains($c['name'], 'currency') => 'TRY',
                $c['name'] === 'cashier_id' => DB::table('pms_cashiers')->value('id') ?? DB::table('pms_cashiers')->insertGetId(['property_id' => $this->property, 'number' => 99, 'name' => 'QA', 'user_id' => DB::table('pms_users')->value('id')]),
                in_array($c['name'], ['cashier_shift_id', 'from_shift_id'], true) => $this->copy('pms_cashier_shifts') ?? 1,
                in_array($c['name'], ['user_id', 'posted_by', 'issued_by', 'requested_by', 'created_by'], true) => DB::table('pms_users')->value('id'),
                str_ends_with($c['name'], '_id') => 1,
                str_contains($t, 'int') || str_contains($t, 'numeric') || str_contains($t, 'decimal') || str_contains($t, 'real') => 1,
                str_contains($t, 'date') || str_contains($t, 'time') => now()->toDateTimeString(),
                str_contains($t, 'json') => '{}',
                default => 'X'.random_int(100, 999),
            };
        }
        foreach (['created_at', 'updated_at'] as $ts) {
            if (Schema::hasColumn($table, $ts)) {
                $row[$ts] = now();
            }
        }

        return $row;
    }

    private function target(string $uri, string $param): ?array
    {
        if ($param === 'id') {
            foreach (self::ID_TABLES as $prefix => $table) {
                if (str_starts_with($uri, $prefix.'/')) {
                    return ($id = $this->copy($table)) ? [$table, $id] : null;
                }
            }

            return null;
        }
        if ($param === 'user') {   // yalnız 2. tesise bağlı kullanıcı
            if (self::$userId && DB::table('pms_users')->where('id', self::$userId)->exists()) {
                return ['pms_users', self::$userId];
            }
            $u = DB::table('pms_users')->insertGetId(['username' => 'P2USER', 'name' => 'P2', 'email' => 'p2@x.test', 'password' => 'x', 'is_active' => true, 'locale' => 'en']);
            DB::table('pms_user_properties')->insert(['user_id' => $u, 'property_id' => $this->p2, 'role_id' => DB::table('pms_roles')->where('code', 'FOA')->value('id')]);
            self::$userId = $u;

            return ['pms_users', $u];
        }
        $table = self::PARAM_TABLES[$param] ?? null;

        return $table && ($id = $this->copy($table)) ? [$table, $id] : null;
    }

    public function test_admin_of_property_1_cannot_reach_property_2_records_by_url(): void
    {
        $admin = User::create(['username' => 'QAP1', 'name' => 'P1 admin', 'email' => 'p1@rocks.test', 'password' => 'Gizli-sifre1', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $admin->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($admin);

        $leaks = [];
        $tried = 0;
        $skipped = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            preg_match_all('/\{(\w+)\??\}/', $uri, $m);
            if (! $m[1] || str_starts_with($uri, 'api/') || str_starts_with($uri, '_') || in_array('auth', $route->gatherMiddleware(), true) === false) {
                continue;
            }
            $url = $uri;
            $targets = [];
            foreach ($m[1] as $param) {
                if (in_array($param, ['locale', 'direction', 'tab', 'key', 'type', 'kind', 'range', 'file', 'run', 'path', 'currency', 'element', 'payment', 'confirmation'], true)) {
                    $skipped[$param] = true;

                    continue 2;
                }
                $t = $this->target($uri, $param);
                if (! $t) {
                    $skipped[$param.' '.$uri] = true;

                    continue 2;
                }
                $targets[] = $t;
                $url = preg_replace('/\{'.$param.'\??\}/', (string) $t[1], $url);
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $before = array_map(fn ($t) => json_encode(DB::table($t[0])->where('id', $t[1])->first()), $targets);
                $tried++;
                $res = $this->call($method, '/'.$url, ['_token' => csrf_token()]);
                $after = array_map(fn ($t) => json_encode(DB::table($t[0])->where('id', $t[1])->first()), $targets);
                $changed = $before !== $after;
                if ($changed || ($method === 'GET' && $res->status() === 200)) {
                    $leaks[] = sprintf('%s /%s → %d%s', $method, $url, $res->status(), $changed ? ' (2. tesis kaydı DEĞİŞTİ)' : '');
                }
            }
        }
        fwrite(STDERR, "\ndenenen istek: $tried; atlanan: ".implode(', ', array_slice(array_keys($skipped), 0, 40))."\n");
        $this->assertSame([], $leaks, "2. tesisin kayıtlarına erişildi:\n".implode("\n", $leaks));
    }
}
