<?php

namespace App\Domain\Migration\Center\Adapters;

use App\Domain\Migration\Center\PmsSourceAdapter;
use App\Domain\Migration\FidelioCurrency;
use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyMissingCodes;
use App\Domain\Migration\Sync\Connection\ConnectionCheck;
use App\Domain\Migration\Sync\FidelioSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fidelio Suite8 (Oracle 19c; JDBC köprüsü, seçenek ODBC — PROISV view'ları). Bağlantı ve parti aktarımı (yeniden eskiye) Ayarlar → Fidelio aktarımı'nda (fidelio.sync);
 * canlı eşitleme pencereyi sabit SYSDATE sınırlarıyla okur (indeks kullanılsın diye).
 */
class FidelioSuite8Adapter implements PmsSourceAdapter
{
    /** Fidelio CALCULATEDSTATUS → RS PMS durumu (iptal ve no-show RESERVATIONSTATUS / durum metninden) */
    private const STATUS = [0 => 'confirmed', 1 => 'confirmed', 7 => 'confirmed', 2 => 'in_house', 3 => 'in_house', 4 => 'in_house', 8 => 'in_house',
        5 => 'checked_out', 6 => 'checked_out', 9 => 'checked_out', 10 => 'waitlist', 11 => 'inquiry', 12 => 'cancelled', 13 => 'no_show'];

    public function __construct(private readonly FidelioSyncService $sync) {}

    public function key(): string
    {
        return 'fidelio_suite8';
    }

    public function legacySystem(): string
    {
        return FidelioImporter::SYSTEM;
    }

    public function syncSource(): string
    {
        return 'fidelio_sync';
    }

    public function setupRoute(): ?string
    {
        return route('setup.fidelio-sync');
    }

    /**
     * Oracle bağlantı sürücüsü ve Fidelio bağlantısı: CLI'nin son denetiminden (Kurulacak bileşenler, ConnectionCheck). Web süreci Java'yı
     * çalıştırmaz, Fidelio'ya bağlanmaz ($deep yalnız "Şimdi denetle" isteğinin sıraya girdiğini gösterir; sonucu zamanlayıcı yazar).
     */
    public function prerequisites(int $propertyId, bool $deep): array
    {
        $panel = app(ConnectionCheck::class)->panel($propertyId);
        $rows = collect($panel['rows'])->keyBy('key');
        $odbc = ($this->sync->settings($propertyId)['driver'] ?? 'jdbc') === 'odbc';
        $parts = $rows->only($odbc ? ['odbc'] : ['java', 'driver', 'bridge']);
        $states = $parts->pluck('state')->unique()->values()->all();
        $driverOk = $states === ['ok'] ? true : (in_array('unknown', $states, true) && count($states) === 1 ? null : false);
        $detail = $driverOk === null ? __('pms.migration.comp.not_checked')
            : $parts->map(fn ($r) => __('pms.migration.comp.rows.'.$r['key']).': '.__('pms.migration.comp.states.'.$r['state']).($r['version'] ? ' ('.$r['version'].')' : ''))->implode(' · ');
        $checks = [['key' => 'oracle_driver', 'ok' => $driverOk, 'detail' => $detail]];
        $c = $rows->get('connection');
        $checks[] = ['key' => 'source_connection', 'ok' => $c['state'] === 'ok' ? true : ($c['state'] === 'failed' ? false : null),
            'detail' => $c['state'] === 'unknown' ? (string) $c['detail'] : Str::limit(($c['version'] ? $c['version'].' — ' : '').$c['detail'], 240)];
        $checks[] = $this->mappings($propertyId);

        return $checks;
    }

    /** Eksik kodlar: Fidelio'dan gelen ama RS PMS'te olmayanlar (aktarımların gördüğü, LegacyMissingCodes; açılan / tanımlanan düşer). */
    private function mappings(int $propertyId): array
    {
        $missing = [];
        foreach (LegacyMissingCodes::pending($propertyId) as $m) {
            $missing[__('pms.migration.missing.kinds.'.$m->kind).' '.$m->code] = true;
        }
        $counts = collect(['pms_rate_codes', 'pms_room_types', 'pms_market_segments', 'pms_source_codes'])
            ->filter(fn ($t) => ! DB::table($t)->where('property_id', $propertyId)->exists());

        return ['key' => 'code_mappings', 'ok' => ! $missing && $counts->isEmpty(),
            'detail' => $missing ? __('pms.migration.missing_codes', ['codes' => implode(', ', array_slice(array_keys($missing), 0, 12))])
                : ($counts->isNotEmpty() ? __('pms.migration.empty_tables', ['tables' => $counts->implode(', ')]) : __('pms.migration.codes_ok'))];
    }

    public function transfer(int $propertyId): array
    {
        $s = $this->sync->settings($propertyId);

        return ['enabled' => (bool) $s['auto'], 'every_minutes' => (int) $s['every_minutes']];
    }

    public function setTransfer(int $propertyId, bool $enabled, int $everyMinutes, ?int $userId): void
    {
        $this->sync->save($propertyId, ['auto' => $enabled, 'every_minutes' => max(1, min(1440, $everyMinutes))], $userId);
    }

    public function liveReservations(int $propertyId, int $daysAhead): array
    {
        $source = $this->sync->source($propertyId);
        $groups = [];
        foreach ($source->live(max(0, $daysAhead), 30) as $row) {
            $id = trim((string) ($row['RESERVATION_ID'] ?? ''));
            if ($id !== '') {
                $groups[$id][] = $row;
            }
        }
        $today = now()->toDateString();
        $out = [];
        foreach ($groups as $id => $rows) {
            usort($rows, fn ($a, $b) => strcmp((string) FidelioImporter::date((string) ($a['DETAIL_DATE'] ?? '')), (string) FidelioImporter::date((string) ($b['DETAIL_DATE'] ?? ''))));
            $head = $rows[0];
            // Bugünkü (yoksa son) gecenin odası: oda değişimi gece satırına yazılır
            $current = collect($rows)->last(fn ($r) => (string) FidelioImporter::date((string) ($r['DETAIL_DATE'] ?? '')) <= $today) ?? $head;
            $room = trim((string) ($current['ROOMNUMBER'] ?? ''));
            $out[] = ['id' => (string) $id, 'status' => self::status($head), 'room' => $room !== '' ? $room : null,
                'arrival' => FidelioImporter::date((string) ($head['ARRIVALDATE'] ?? '')), 'departure' => FidelioImporter::date((string) ($head['DEPARTUREDATE'] ?? '')),
                'name' => trim((string) ($head['GUESTNAME'] ?? '')) ?: null, 'rooms' => max(1, (int) ($head['NOOFROOMS'] ?? 1)), 'raw' => $rows];
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    public static function status(array $row): string
    {
        $calc = (int) ($row['CALCULATEDSTATUS'] ?? 0);
        $text = Str::upper((string) ($row['CALCULATEDSTATUSTEXT'] ?? ''));
        if (preg_match('/NO[\s_-]?SHOW/', $text) || $calc === 13) {
            return 'no_show';
        }
        if ((int) ($row['RESERVATIONSTATUS'] ?? -1) === 3 || str_contains($text, 'CANCEL') || $calc === 12) {
            return 'cancelled';
        }
        if (in_array($calc, [0, 1, 7], true) && (int) ($row['RESERVATIONSTATUS'] ?? 1) === 0) {
            return 'tentative';
        }

        return self::STATUS[$calc] ?? 'confirmed';
    }

    public function import(int $propertyId, array $records, ?int $userId): array
    {
        $rows = [];
        $keep = [];   // alan düzeyi koruma: personelin RS PMS'te elle değiştirdiği gruplar (dates, room, pax, rate)
        foreach ($records as $r) {
            array_push($rows, ...$r['raw']);
            if (! empty($r['keep'])) {
                $keep[(string) $r['id']] = $r['keep'];
            }
        }

        if (! $rows) {
            return [];
        }
        [$stats] = $this->sync->importRows($propertyId, $rows, 'live:'.now()->format('Y-m-d H:i'), $userId, null, $keep);
        $errors = DB::table('pms_legacy_import_errors')->whereIn('batch_id', $stats['batch_ids'] ?? [$stats['batch_id'] ?? 0])->pluck('error', 'legacy_id')->all();

        return $stats + ['errors' => $errors];
    }

    public function balances(int $propertyId, array $ids): array
    {
        $out = [];
        $ids = array_values(array_unique(array_map(fn ($id) => preg_replace('/-\d+$/', '', (string) $id), $ids)));
        if (! $ids) {
            return [];
        }
        $this->skippedBalances = [];
        $fx = new FidelioCurrency;
        $base = (string) DB::table('pms_properties')->where('id', $propertyId)->value('base_currency');
        $rows = [];
        foreach ($this->sync->source($propertyId)->rowsByIds('balances', $ids) as $row) {
            if ((string) ($row['POSTING_LEDGERSTATUS'] ?? '0') !== '0') {
                continue;
            }
            $raw = trim((string) ($row['BASECURRENCY'] ?? ''));
            if ($raw !== '' && $fx->code($raw) !== $base) {   // devir aktarımıyla aynı kural: yerel birimi tutmayan rezervasyonun devri yazılmaz
                $this->skippedBalances[(string) $row['POSTING_RES_ID']] = true;
            }
            $rows[] = $row;
        }
        foreach ($rows as $row) {
            $res = (string) $row['POSTING_RES_ID'];
            if (isset($this->skippedBalances[$res])) {
                $raw = trim((string) ($row['BASECURRENCY'] ?? ''));
                $code = $raw === '' || $fx->code($raw) === $base ? $base : $raw;   // yerel birimli satır otelin koduyla (TRL → TRY; aktarımla aynı)
                $this->skippedBalances[$res] = (is_array($this->skippedBalances[$res]) ? $this->skippedBalances[$res] : []);
                $this->skippedBalances[$res][$code] = round(($this->skippedBalances[$res][$code] ?? 0.0) + self::signed($row), 2);

                continue;
            }
            $out[$res] = round(($out[$res] ?? 0.0) + self::signed($row), 2);
        }

        return $out;
    }

    /** @var list<array{dc: string, room: ?string, amount: float, currency: string, reservation: ?string}> son postings() okumasında yerel birimi tutmayan satırlar */
    public array $skippedPostings = [];

    /** @var array<string, array<string, float>|true> son balances() okumasında yerel birimi tutmayan rezervasyonlar: kaynak birim → tutar */
    public array $skippedBalances = [];

    /** @return array<string, array<string, float>> */
    public function skippedBalances(): array
    {
        return array_map(function (array $byCode) {
            ksort($byCode);   // panelle aynı sıra

            return $byCode;
        }, array_filter($this->skippedBalances, 'is_array'));
    }

    private static function signed(array $row): float
    {
        $amount = FidelioImporter::number((string) ($row['POSTING_SUMUPAMOUNT'] ?? '')) ?? 0.0;
        $cdt = $row['CDT'] ?? null;

        return $cdt !== null ? ((int) $cdt === 5 ? -$amount : $amount) : ((int) ($row['POSTING_DC_NUMBER'] ?? 0) >= 900 ? -abs($amount) : $amount);
    }

    public function postings(int $propertyId, string $date): array
    {
        $out = [];
        $this->skippedPostings = [];
        $fx = new FidelioCurrency;
        $base = (string) DB::table('pms_properties')->where('id', $propertyId)->value('base_currency');
        foreach ($this->sync->source($propertyId)->postingsOn(CarbonImmutable::parse($date)->toDateString()) as $row) {
            $raw = trim((string) ($row['BASECURRENCY'] ?? ''));
            if ($raw !== '' && $fx->code($raw) !== $base) {   // yalnız bu satır ayrılır, günün kalanı karşılaştırılır (bakiyedeki gibi)
                $this->skippedPostings[] = ['dc' => (string) ($row['POSTING_DC_NUMBER'] ?? ''), 'room' => trim((string) ($row['ROOMNUMBER'] ?? '')) ?: null,
                    'amount' => round(FidelioImporter::number((string) ($row['POSTING_SUMUPAMOUNT'] ?? '')) ?? 0.0, 2), 'currency' => $raw,
                    'reservation' => isset($row['POSTING_RES_ID']) ? (string) $row['POSTING_RES_ID'] : null];

                continue;
            }
            $comment = (string) ($row['POSTING_COMMENT'] ?? '');
            $out[] = ['dc' => (string) ($row['POSTING_DC_NUMBER'] ?? ''), 'room' => trim((string) ($row['ROOMNUMBER'] ?? '')) ?: null,
                'amount' => round(FidelioImporter::number((string) ($row['POSTING_SUMUPAMOUNT'] ?? '')) ?? 0.0, 2),
                'check' => preg_match('/(?:CHK|CHECK|CEK|ÇEK)\D{0,3}(\d{1,10})/iu', $comment, $m) ? $m[1] : null,
                'reservation' => isset($row['POSTING_RES_ID']) ? (string) $row['POSTING_RES_ID'] : null];
        }

        return $out;
    }

    public function roomRevenueCodes(): array
    {
        return ['100'];
    }
}
