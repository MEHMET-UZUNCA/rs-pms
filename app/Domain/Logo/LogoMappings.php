<?php

namespace App\Domain\Logo;

use App\Support\Audit\DeletedRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Logo hesap eşlemesi (docs/05 §5.2, pms_logo_account_mappings): işlem kodu (gelir ve ödeme), vergi, cari hesap ve defter → Logo hesap
 * kodu ve masraf merkezi. Cari hesapta eşleme yoksa kartın Logo cari kodu (pms_ar_accounts.logo_cari_code) kullanılır.
 */
class LogoMappings
{
    public const TYPES = ['transaction_code', 'tax', 'ar_account', 'ledger'];

    /** Defterler: misafir, depozito (alınan avans), elle cari borcun karşılığı, cari silme gideri. */
    public const LEDGERS = ['guest', 'deposit', 'ar_manual', 'ar_write_off'];

    /** @var array<string, ?object> */
    private array $cache = [];

    public function __construct(private readonly int $propertyId) {}

    /** @return object{account: string, cost_center: ?string}|null */
    public function resolve(string $type, int|string $key): ?object
    {
        $cacheKey = $type.':'.$key;
        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }
        $row = DB::table('pms_logo_account_mappings')->where('property_id', $this->propertyId)->where('mappable_type', $type)
            ->when($type === 'ledger', fn ($q) => $q->whereNull('mappable_id')->where('logo_key', (string) $key), fn ($q) => $q->where('mappable_id', (int) $key))
            ->orderByDesc('id')->first();
        $found = $row && trim((string) $row->logo_account_code) !== ''
            ? (object) ['account' => trim($row->logo_account_code), 'cost_center' => $row->logo_cost_center ?: null] : null;
        if (! $found && $type === 'ar_account') {
            $cari = DB::table('pms_ar_accounts')->where('id', (int) $key)->value('logo_cari_code');
            $found = $cari ? (object) ['account' => trim((string) $cari), 'cost_center' => null] : null;
        }

        return $this->cache[$cacheKey] = $found;
    }

    /** Eşlemeyi yazar ya da (hesap boşsa) siler. */
    public static function save(int $propertyId, string $type, int|string $key, ?string $account, ?string $costCenter): void
    {
        $where = ['property_id' => $propertyId, 'mappable_type' => $type] + ($type === 'ledger'
            ? ['mappable_id' => null, 'logo_key' => (string) $key] : ['mappable_id' => (int) $key, 'logo_key' => null]);
        $account = trim((string) $account);
        if ($account === '') {
            if ($id = DB::table('pms_logo_account_mappings')->where($where)->value('id')) {
                DeletedRows::record('logo_mapping', (int) $id, $propertyId, DB::table('pms_logo_account_mappings')->where($where));
            }

            return;
        }
        $values = ['logo_account_code' => mb_substr($account, 0, 30), 'logo_cost_center' => trim((string) $costCenter) !== '' ? mb_substr(trim($costCenter), 0, 30) : null,
            'updated_at' => now()];
        DB::table('pms_logo_account_mappings')->where($where)->exists()
            ? DB::table('pms_logo_account_mappings')->where($where)->update($values)
            : DB::table('pms_logo_account_mappings')->insert($where + $values + ['created_at' => now()]);
    }

    /**
     * Eşleme ekranının satırları: tür => [ [key, code, name, account, cost_center, used] ]. "used": iş gününden önceki 90 günde hareketi var (eksik
     * eşleme raporunda önce bunlar).
     *
     * @return array<string, Collection<int, object>>
     */
    public static function rows(int $propertyId): array
    {
        $maps = DB::table('pms_logo_account_mappings')->where('property_id', $propertyId)->get()
            ->keyBy(fn ($m) => $m->mappable_type.':'.($m->mappable_type === 'ledger' ? $m->logo_key : $m->mappable_id));
        // Logo düşük (b): otelin iş gününe göre (eksik eşleme raporu ve block_audit_on_missing_mapping de buna bakar; saat değil)
        $bd = DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date');
        $since = CarbonImmutable::parse($bd ?? now())->subDays(90)->toDateString();
        $usedCodes = DB::table('pms_postings')->where('property_id', $propertyId)->where('business_date', '>=', $since)->distinct()->pluck('transaction_code_id')->flip();
        $usedTaxes = DB::table('pms_posting_taxes as pt')->join('pms_postings as p', 'p.id', '=', 'pt.posting_id')->where('p.property_id', $propertyId)
            ->where('p.business_date', '>=', $since)->distinct()->pluck('pt.tax_id')->flip();
        $row = fn (string $type, int|string $key, string $code, string $name, bool $used, ?string $fallback = null) => (object) [
            'type' => $type, 'key' => $key, 'code' => $code, 'name' => $name, 'used' => $used, 'fallback' => $fallback,
            'account' => $maps[$type.':'.$key]->logo_account_code ?? null, 'cost_center' => $maps[$type.':'.$key]->logo_cost_center ?? null,
        ];

        return [
            'transaction_code' => DB::table('pms_transaction_codes')->where('property_id', $propertyId)->whereNull('deleted_at')
                ->whereIn('type', ['revenue', 'payment', 'deposit', 'paid_out', 'internal', 'ar_transfer'])->orderByRaw("CASE WHEN type = 'revenue' THEN 0 ELSE 1 END")
                ->orderByRaw('CAST(code AS UNSIGNED)')->get(['id', 'code', 'name', 'type', 'payment_kind'])
                // Cari aktarım (City Ledger) kodu Logo'ya cari fişiyle gider; kendi hesabı gerekmez
                ->reject(fn ($c) => $c->payment_kind === 'city_ledger')
                ->map(fn ($c) => $row('transaction_code', (int) $c->id, $c->code, $c->name.' ('.$c->type.')', isset($usedCodes[$c->id])))->values(),
            'tax' => DB::table('pms_taxes')->where('property_id', $propertyId)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name', 'rate'])
                ->map(fn ($t) => $row('tax', (int) $t->id, $t->code, $t->name, isset($usedTaxes[$t->id])))->values(),
            'ar_account' => DB::table('pms_ar_accounts')->where('property_id', $propertyId)->whereNull('deleted_at')->orderBy('account_number')
                ->get(['id', 'account_number', 'name', 'logo_cari_code', 'status'])
                ->map(fn ($a) => $row('ar_account', (int) $a->id, (string) $a->account_number, $a->name, $a->status === 'active', $a->logo_cari_code))->values(),
            'ledger' => collect(self::LEDGERS)->map(fn ($l) => $row('ledger', $l, $l, __('pms.logo.ledgers.'.$l), true))->values(),
        ];
    }

    /** Eksik eşlemeler (hesabı ve cari kodu olmayan), kullanılanlar önce. @return Collection<int, object> */
    public static function missing(int $propertyId): Collection
    {
        return collect(self::rows($propertyId))->flatten(1)->filter(fn ($r) => ! $r->account && ! $r->fallback)
            ->sortByDesc(fn ($r) => $r->used)->values();
    }
}
