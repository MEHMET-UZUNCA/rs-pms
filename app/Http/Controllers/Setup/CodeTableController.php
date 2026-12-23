<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Kod tabloları (Fidelio Configuration → Reservation / Rooms / Cashiering kod listeleri): pazar grupları ve segmentleri,
 * kaynak ve kanal kodları, rezervasyon tipleri, VIP seviyeleri, sebep kodları, oda özellikleri ve sınıfları, blok / kat / kat hizmetleri
 * bölümü, hesap grupları, kat hizmetleri durum kodları, fatura talimatları, iptal kuralları.
 * Alan uzunlukları veritabanındakiyle aynı (Fidelio: pazar, kaynak, kanal, VIP kodu 3 karakter).
 * Satır içinde düzenlenir. Kullanılan kod silinmez (bütün tablolarda ilgili kolon aranır); etkin alanı olan tabloda pasif yapılır.
 */
class CodeTableController extends Controller
{
    /**
     * anahtar => [tablo, alanlar (ad => tür), kullanıldığı kolonlar, sıralama]. Tür: text:N, int, money (ondalık), bool, color, time (SS:DD), select:tablo, enum:a|b|c, long:N.
     *
     * @var array<string, array{table: string, fields: array<string, string>, used: list<string>, unique?: list<string>, delete?: bool}>
     */
    public const TABLES = [
        'market_groups' => ['table' => 'pms_market_groups', 'fields' => ['code' => 'text:3', 'name' => 'text:100', 'sort' => 'int', 'is_active' => 'bool'], 'used' => ['market_group_id']],
        'market_segments' => ['table' => 'pms_market_segments', 'fields' => ['code' => 'text:3', 'name' => 'text:100', 'market_group_id' => 'select:pms_market_groups', 'sort' => 'int', 'is_active' => 'bool'],
            'used' => ['market_segment_id', 'default_market_segment_id']],
        'source_codes' => ['table' => 'pms_source_codes', 'fields' => ['code' => 'text:3', 'name' => 'text:100', 'sort' => 'int', 'is_active' => 'bool'], 'used' => ['source_code_id', 'default_source_code_id']],
        'channel_codes' => ['table' => 'pms_channel_codes', 'fields' => ['code' => 'text:3', 'name' => 'text:100', 'type' => 'enum:direct|web|ota|gds|phone|email|walk_in|other', 'sort' => 'int', 'is_active' => 'bool'],
            'used' => ['channel_code_id']],
        'reservation_types' => ['table' => 'pms_reservation_types', 'fields' => ['code' => 'text:30', 'name' => 'text:100', 'deducts_inventory' => 'bool', 'is_guaranteed' => 'bool',
            'requires_deposit' => 'bool', 'release_hour' => 'time', 'sort' => 'int', 'is_active' => 'bool'], 'used' => ['reservation_type_id']],
        'vip_levels' => ['table' => 'pms_vip_levels', 'fields' => ['code' => 'text:3', 'name' => 'text:100', 'color' => 'color', 'sort' => 'int', 'is_active' => 'bool'], 'used' => ['vip_level_id']],
        'reason_codes' => ['table' => 'pms_reason_codes', 'fields' => ['category' => 'enum:cancellation|room_move|room_status|outage|rate_override|correction|lost_found_group|public_place|no_show|turnaway|credit_bill|ar_write_off|manual_statistic|waitlist',
            'code' => 'text:10', 'name' => 'text:100', 'requires_note' => 'bool', 'is_active' => 'bool'], 'unique' => ['category', 'code'],
            'used' => ['reason_code_id', 'cancel_reason_code_id', 'override_reason_code_id', 'lost_reason_code_id', 'move_reason_id', 'waitlist_reason_code_id']],
        'room_features' => ['table' => 'pms_room_features', 'fields' => ['code' => 'text:10', 'name' => 'text:100'], 'used' => ['room_feature_id']],
        'room_classes' => ['table' => 'pms_room_classes', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'sort' => 'int'], 'used' => ['room_class_id']],
        'buildings' => ['table' => 'pms_buildings', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'sort' => 'int'], 'used' => ['building_id']],
        'floors' => ['table' => 'pms_floors', 'fields' => ['building_id' => 'select:pms_buildings', 'code' => 'text:10', 'name' => 'text:100', 'sort' => 'int'],
            'unique' => ['building_id', 'code'], 'used' => ['floor_id']],
        'hk_sections' => ['table' => 'pms_hk_sections', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'sort' => 'int'], 'used' => ['hk_section_id']],
        'hk_status_codes' => ['table' => 'pms_hk_status_codes', 'fields' => ['code' => 'text:10', 'name' => 'text:60', 'kind' => 'enum:status|flag',
            'maps_to' => 'enum:|clean|dirty|inspected|pickup', 'sort' => 'int', 'is_active' => 'bool'], 'used' => [], 'delete' => false],
        // B7: Suite8 Room Status Reasons — OOO / OOS sebepleri (sebep kodlarının room_status kategorisi; OOO ve OOS için tek liste)
        'room_status_reasons' => ['table' => 'pms_reason_codes', 'scope' => ['category' => 'room_status'], 'unique' => ['category'],
            'fields' => ['code' => 'text:10', 'name' => 'text:100', 'requires_note' => 'bool', 'is_active' => 'bool'], 'used' => ['reason_code_id']],
        'folio_groups' => ['table' => 'pms_folio_groups', 'fields' => ['code' => 'text:10', 'name' => 'text:100'], 'used' => ['folio_group_id']],
        'arrangement_codes' => ['table' => 'pms_arrangement_codes', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'sort' => 'int'], 'used' => []],
        'article_groups' => ['table' => 'pms_article_groups', 'fields' => ['code' => 'text:10', 'name' => 'text:100'], 'used' => ['article_group_id']],
        'petty_cash_codes' => ['table' => 'pms_petty_cash_codes', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'sort' => 'int', 'is_active' => 'bool'], 'used' => ['petty_cash_code_id']],
        'pos_discounts' => ['table' => 'pms_pos_discounts', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'sort' => 'int', 'is_active' => 'bool'], 'used' => []],
        'ar_account_types' => ['table' => 'pms_ar_account_types', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'payment_terms_days' => 'int'], 'used' => ['ar_account_type_id']],
        'membership_types' => ['table' => 'pms_membership_types', 'fields' => ['code' => 'text:3', 'name' => 'text:100',
            'role' => 'enum:loyalty|ar_number|iata|vat|corporate_id|other'], 'used' => ['membership_type_id']],
        'marketing_codes' => ['table' => 'pms_marketing_codes', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'group' => 'text:50'], 'used' => ['marketing_code_id']],
        'profile_types' => ['table' => 'pms_profile_types', 'fields' => ['code' => 'text:10', 'name' => 'text:100',
            'kind' => 'enum:individual|company|travel_agent|source|vendor|meeting_planner|booker|contact|group', 'sort' => 'int', 'is_active' => 'bool'], 'used' => []],
        'pbx_rights' => ['table' => 'pms_pbx_rights', 'unique' => ['kind'], 'fields' => ['kind' => 'enum:cos|ml|dnd|tv|rs', 'code' => 'text:10', 'name' => 'text:100', 'ifc_value' => 'text:10',
            'sort' => 'int', 'is_active' => 'bool'], 'used' => []],
        'lost_found_groups' => ['table' => 'pms_reason_codes', 'scope' => ['category' => 'lost_found_group'], 'unique' => ['category'],
            'fields' => ['code' => 'text:10', 'name' => 'text:100', 'keep_days' => 'int', 'is_active' => 'bool'], 'used' => ['group_id']],
        'turnaway_reasons' => ['table' => 'pms_reason_codes', 'scope' => ['category' => 'turnaway'], 'unique' => ['category'],
            'fields' => ['code' => 'text:10', 'name' => 'text:100', 'is_active' => 'bool'], 'used' => ['reason_code_id']],
        // Suite8 Waitlist Reasons (Reservation → Waitlist ve rezervasyon kartı)
        'waitlist_reasons' => ['table' => 'pms_reason_codes', 'scope' => ['category' => 'waitlist'], 'unique' => ['category'],
            'fields' => ['code' => 'text:10', 'name' => 'text:100', 'is_active' => 'bool'], 'used' => ['waitlist_reason_code_id']],
        // Suite8 Manual Statistics sayaçları (docs/10 §10.6): girilen değer kod ve adıyla saklanır, kod silinmez (pasif yapılır)
        'manual_statistic_codes' => ['table' => 'pms_reason_codes', 'scope' => ['category' => 'manual_statistic'], 'unique' => ['category'],
            'fields' => ['code' => 'text:10', 'name' => 'text:100', 'is_active' => 'bool'], 'used' => [], 'delete' => false],
        'lost_found_categories' => ['table' => 'pms_lost_found_categories', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'for_lost' => 'bool',
            'for_found' => 'bool', 'for_both' => 'bool', 'sort' => 'int', 'is_active' => 'bool'], 'used' => ['category_id']],
        'block_statuses' => ['table' => 'pms_block_statuses', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'reservation_status' => 'enum:none|tentative|definite|cancelled',
            'can_start' => 'bool', 'open_for_pickup' => 'bool', 'sort' => 'int', 'is_active' => 'bool'], 'used' => [], 'delete' => false],
        'child_age_bands' => ['table' => 'pms_child_age_bands', 'fields' => ['code' => 'text:10', 'name' => 'text:60', 'band' => 'int', 'age_from' => 'int', 'age_to' => 'int',
            'free_of_charge' => 'bool', 'is_active' => 'bool'], 'used' => [], 'delete' => false],
        'trace_types' => ['table' => 'pms_trace_types', 'unique' => ['name'], 'fields' => ['code' => 'text:10', 'name' => 'text:200',
            'department' => 'enum:front_office|housekeeping|technical|fnb|concierge|spa|guest_relations|security|reservations|accounting', 'sort' => 'int', 'is_active' => 'bool'], 'used' => []],
        'billing_instructions' => ['table' => 'pms_billing_instruction_codes', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'department_codes' => 'text:500', 'text' => 'long:500'], 'used' => ['billing_instruction_code_id']],
        // Rezervasyon seçenekleri (Alt+O)
        'note_categories' => ['table' => 'pms_note_categories', 'fields' => ['code' => 'text:10', 'name' => 'text:100',
            'area' => 'enum:general|front_office|housekeeping|accounting|sales', 'is_active' => 'bool'], 'used' => ['note_category_id']],
        'special_requests' => ['table' => 'pms_special_requests', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'category' => 'text:30', 'sort' => 'int', 'is_active' => 'bool'],
            'used' => ['special_request_id']],
        'amenities' => ['table' => 'pms_amenities', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'department' => 'enum:housekeeping|fnb|front_office',
            'transaction_code_id' => 'select:pms_transaction_codes:revenue', 'price' => 'money', 'is_active' => 'bool'],
            'used' => ['amenity_id']],
        'transport_types' => ['table' => 'pms_transport_types', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'transaction_code_id' => 'select:pms_transaction_codes:revenue',
            'price' => 'money', 'is_active' => 'bool'], 'used' => ['transport_type_id']],
        // B4: minibar ürünleri (Fidelio Articles) — kat hizmetleri minibar girişi ve santral MA kodu; departman kodu ve fiyat zorunlu
        'articles' => ['table' => 'pms_articles', 'fields' => ['code' => 'text:20', 'name' => 'text:100', 'article_group_id' => 'select:pms_article_groups',
            'transaction_code_id' => 'select:pms_transaction_codes:revenue', 'price' => 'money', 'barcode' => 'text:50', 'is_active' => 'bool'],
            'required' => ['transaction_code_id', 'price'], 'used' => []],
        // SORU-19 / 6: folyo pencere tipleri (Suite8 Billing Window Types) — pencere numarası ve ödeyen; pencere açılınca uygulanır
        'window_types' => ['table' => 'pms_window_types', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'window' => 'int', 'payee' => 'enum:guest|company|travel_agent'],
            'used' => ['window_type_id']],
        'cancellation_policies' => ['table' => 'pms_cancellation_policies', 'fields' => ['code' => 'text:10', 'name' => 'text:100', 'description' => 'long:1000'], 'used' => ['cancellation_policy_id']],
    ];

    public function index(?string $key = null): View
    {
        $key ??= array_key_first(self::TABLES);
        abort_unless(isset(self::TABLES[$key]), 404);
        $def = self::TABLES[$key];
        $p = app(Property::class)->id;
        $query = DB::table($def['table'])->where('property_id', $p)->where($def['scope'] ?? []);
        if (Schema::hasColumn($def['table'], 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        foreach (['category', 'building_id', 'sort', 'code'] as $order) {
            if (array_key_exists($order, $def['fields'])) {
                $query->orderBy($order);
            }
        }

        return view('setup.codes', [
            'key' => $key, 'def' => $def, 'rows' => $query->get(),
            'options' => collect($def['fields'])->filter(fn ($t) => str_starts_with($t, 'select:'))
                ->map(fn ($t) => self::selectQuery(substr($t, 7), $p)->orderBy('code')->get(['id', 'code', 'name'])),
            'counts' => collect(self::TABLES)->map(fn ($d) => DB::table($d['table'])->where('property_id', $p)->where($d['scope'] ?? [])->count()),
        ]);
    }

    /**
     * Seçim alanının kaynak tablosu. "tablo:revenue" (HATA-56): yalnız etkin, silinmemiş gelir kodları — ikram / transfer
     * ücreti ödeme ya da depozito koduyla yazılamaz (teslimde 500, gece kapanışında durma).
     */
    private static function selectQuery(string $arg, int $propertyId): \Illuminate\Database\Query\Builder
    {
        [$table, $filter] = array_pad(explode(':', $arg, 2), 2, null);
        $query = DB::table($table)->where('property_id', $propertyId);
        if ($filter === 'revenue') {
            $query->where('type', 'revenue')->where('is_active', true)->whereNull('deleted_at');
        }

        return $query;
    }

    public function save(Request $request, string $key, ?int $id = null): RedirectResponse
    {
        abort_unless(isset(self::TABLES[$key]), 404);
        $def = self::TABLES[$key];
        $p = app(Property::class)->id;
        $old = $id ? DB::table($def['table'])->where('id', $id)->where('property_id', $p)->where($def['scope'] ?? [])->first() : null;
        $id && abort_unless($old, 404);
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        foreach ($def['fields'] as $field => $type) {
            if ($type === 'money' && $request->filled($field)) {
                $request->merge([$field => str_replace(',', '.', (string) $request->input($field))]);
            }
        }

        $rules = [];
        foreach ($def['fields'] as $field => $type) {
            [$kind, $arg] = array_pad(explode(':', $type, 2), 2, null);
            $rules[$field] = match ($kind) {
                'text' => [$field === 'code' || $field === 'name' ? 'required' : 'nullable', 'string', 'max:'.$arg],
                'long' => ['nullable', 'string', 'max:'.$arg],
                'int' => ['nullable', 'integer', 'between:0,99999'],
                'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
                'time' => ['nullable', 'date_format:H:i'],
                'money' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
                'select' => [$field === 'building_id' ? 'required' : 'nullable', 'integer',
                    function (string $attribute, mixed $value, \Closure $fail) use ($arg, $p) {
                        if (! self::selectQuery((string) $arg, $p)->where('id', (int) $value)->exists()) {
                            $fail(str_ends_with((string) $arg, ':revenue') ? __('pms.codes.err_revenue_code') : __('validation.exists', ['attribute' => $attribute]));
                        }
                    }],
                'enum' => [str_starts_with((string) $arg, '|') ? 'nullable' : 'required', Rule::in(array_filter(explode('|', (string) $arg), fn ($v) => $v !== ''))],
                default => [],
            };
            if ($kind === 'bool') {
                unset($rules[$field]);
            } elseif (in_array($field, $def['required'] ?? [], true)) {
                $rules[$field] = array_map(fn ($r) => $r === 'nullable' ? 'required' : $r, $rules[$field]);
            }
        }
        $unique = Rule::unique($def['table'], 'code')->where('property_id', $p)->ignore($id);
        foreach (array_diff($def['unique'] ?? [], ['code']) as $scope) {
            $unique->where($scope, $def['scope'][$scope] ?? $request->input($scope));
        }
        $rules['code'][] = $unique;
        $data = $request->validate($rules, [], ['code' => __('pms.common.code'), 'name' => __('pms.common.name')]);
        foreach ($def['fields'] as $field => $type) {
            if ($type === 'bool') {
                $data[$field] = $request->boolean($field);
            } elseif ($type === 'int' && $field === 'sort') {
                $data[$field] = (int) ($data[$field] ?? 0);
            } elseif ($type === 'money') {
                $data[$field] = ($data[$field] ?? '') === '' ? null : round((float) $data[$field], 2);
            } elseif (str_starts_with($type, 'enum:|') && ($data[$field] ?? '') === '') {
                $data[$field] = null;
            }
        }
        $stamp = Schema::hasColumn($def['table'], 'updated_at') ? ['updated_at' => now()] : [];
        if ($id) {
            DB::table($def['table'])->where('id', $id)->update($data + $stamp);
            Audit::record('code:'.$key, $id, 'updated', array_intersect_key((array) $old, $data), $data, null, $p);
        } else {
            $created = Schema::hasColumn($def['table'], 'created_at') ? ['created_at' => now()] : [];
            $id = DB::table($def['table'])->insertGetId($data + ($def['scope'] ?? []) + ['property_id' => $p] + $stamp + $created);
            Audit::record('code:'.$key, $id, 'created', null, $data, null, $p);
        }

        return redirect()->route('setup.codes', $key)->with('status', __('pms.common.saved', ['name' => $data['code']]));
    }

    public function destroy(string $key, int $id): RedirectResponse
    {
        abort_unless(isset(self::TABLES[$key]) && (self::TABLES[$key]['delete'] ?? true), 404);
        $def = self::TABLES[$key];
        $p = app(Property::class)->id;
        $row = DB::table($def['table'])->where('id', $id)->where('property_id', $p)->where($def['scope'] ?? [])->first();
        abort_unless($row, 404);
        if ($where = $this->usedIn($def['used'], $id)) {
            $hint = array_key_exists('is_active', $def['fields']) ? ' '.__('pms.codes.make_inactive') : '';

            return back()->with('error', __('pms.codes.in_use', ['code' => $row->code, 'where' => $where]).$hint);
        }
        DB::table($def['table'])->where('id', $id)->delete();
        Audit::record('code:'.$key, $id, 'deleted', (array) $row, null, null, $p);

        return back()->with('status', __('pms.catalog.deleted', ['code' => $row->code]));
    }

    /** Kodun kullanıldığı ilk tablo (yoksa null): veritabanındaki bütün tablolarda ilgili kolonlar aranır. */
    private function usedIn(array $columns, int $id): ?string
    {
        foreach (Schema::getTableListing() as $table) {
            $table = preg_replace('/^[^.]+\./', '', $table);
            if (! str_starts_with($table, 'pms_')) {
                continue;
            }
            foreach (array_intersect($columns, Schema::getColumnListing($table)) as $column) {
                if (DB::table($table)->where($column, $id)->exists()) {
                    return $table;
                }
            }
        }

        return null;
    }
}
