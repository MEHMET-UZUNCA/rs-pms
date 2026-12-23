<?php

namespace App\Domain\Migration;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fidelio geçmiş folyo hareketleri (PRO_ISV_POSTINGS → pms_legacy_postings) ve gece başına gelir (PRO_ISV_RESERVATIONREVENUE →
 * pms_legacy_revenue). Salt okunur arşiv: RS PMS'in folyosuna, defterine, gün sonuna, istatistiğine ya da Logo'ya hiçbir yoldan karışmaz
 * (bu tabloları yalnız arşiv imleci yazar, yalnız profil kartındaki "Folyo hareketleri" listesi okur). Her view kolonu tipli bir
 * tablo kolonudur (adı Fidelio kolonunun küçük harflisi; bütün *_ID değerleri Fidelio kimliğidir, RS PMS kimliği değil).
 *
 * - Tekil: hareket POSTING_ID ile; gelir satırı RESERVATION_ID (ya da FA_ID) | DETAIL_ID | DDATE ile (aynı anahtarlı satırlar sıra no ile
 *   ayrılır). Yeniden okuma satırı günceller, çift kayıt olmaz, hiçbir satır silinmez.
 * - Kart numarasına benzeyen değer (13–19 hane, Luhn) bütün metin kolonlarında maskelenir (LegacyGapRecorder::maskCards).
 * - Tipe uymayan (sayı olmayan kimlik, okunamayan tarih) ya da kolon boyunu aşan değer ve view'a sonradan eklenen kolon `extra`
 *   kolonunda ham (maskeli) değeriyle durur: hiçbir değer sessizce kaybolmaz. docs/06-fidelio-gecis.md §6.11.
 */
final class LegacyFolio
{
    public const POSTINGS = 'pms_legacy_postings';

    public const REVENUE = 'pms_legacy_revenue';

    public const VIEWS = ['postings' => 'PRO_ISV_POSTINGS', 'revenue' => 'PRO_ISV_RESERVATIONREVENUE'];

    /**
     * Kolon tipleri: id (bigint), int, qty (14,3), money (18,4), rate (18,8), date, dt (tarih-saat), sN (en çok N karakter metin).
     *
     * @var array<string, string>
     */
    public const POSTING_COLUMNS = [
        'POSTING_ID' => 'id', 'CASHIER_ID' => 'id', 'CASHIER_NUMBER' => 'int', 'CASHIER_INITIALS' => 's20', 'POSTING_DATE' => 'date',
        'POSTING_PCDATE' => 'dt', 'POSTING_QUANTITY' => 'qty', 'POSTING_UNITPRICE' => 'money', 'POSTING_SUMUPAMOUNT' => 'money',
        'POSTING_FOREIGNPRICE' => 'money', 'POSTING_FOREIGNSUMUPAMOUNT' => 'money', 'POSTING_CURRENCY' => 's10', 'POSTING_EXCHRATE' => 'rate',
        'POSTING_CURRENCY_ID' => 'id', 'CDT' => 'int', 'PAYMENT_TYPE' => 's20', 'POSTING_LEDGERSTATUS' => 's20', 'POSTING_WINDOW_ID' => 'id',
        'POSTING_DC_DESCRIPTION' => 's200', 'POSTING_DC_NUMBER' => 's20', 'POSTING_DC_ID' => 'id', 'POSTING_FA_ID' => 'id',
        'POSTING_FA_LONGDESC' => 's200', 'POSTING_FA_ACTVALIDFROM' => 'dt', 'POSTING_FA_ACTVALIDUNTIL' => 'dt', 'POSTING_FA_EXPVALIDFROM' => 'dt',
        'POSTING_FA_EXPVALIDUNTIL' => 'dt', 'ROOMNUMBER' => 's20', 'POSTING_RES_ID' => 'id', 'POSTING_RES_ACTARRTIME' => 'dt',
        'POSTING_RES_ACTDEPTIME' => 'dt', 'POSTING_RES_EXPARRTIME' => 'dt', 'POSTING_RES_EXPDEPTIME' => 'dt', 'POSTING_RES_ROOMNUMBER' => 's20',
        'POSTING_PROFILE_ID' => 'id', 'POSTING_ORG_PROFILE_ID' => 'id', 'POSTING_ORG_RES_ID' => 'id', 'POSTING_ORG_FA_ID' => 'id',
        'POSTING_COMMENT' => 's1000', 'AGENCY_NAME' => 's200', 'AGENCY_ID' => 'id', 'COMPANY_NAME' => 's200', 'COMPANY_ID' => 'id',
        'POSTING_RESSTATUS' => 's20', 'BASECURRENCY' => 's10',
    ];

    /** @var array<string, string> */
    public const REVENUE_COLUMNS = [
        'RESERVATION_ID' => 'id', 'FA_ID' => 'id', 'DDATE' => 'date', 'CDAY' => 'int', 'CMONTH' => 'int', 'CYEAR' => 'int', 'PROFILE_ID' => 'id',
        'DETAIL_ID' => 'id', 'ROOMTYPE_ID' => 'id', 'ROOMTYPE' => 's20', 'RATEROOMTYPE' => 's20', 'ROOMTYPE_SEGMENT' => 's20',
        'RATEROOMTYPE_SEGMENT' => 's20', 'CURRENCY' => 's10', 'EXCHANGERATE' => 'rate', 'GUESTNAME' => 's200', 'ARRDATE' => 'date',
        'ARRTIME' => 's20', 'DEPDATE' => 'date', 'DEPTIME' => 's20', 'ARRIVALTIME' => 's20', 'DEPARTURETIME' => 's20', 'ARRIVALDATETIME' => 'dt',
        'DEPARTUREDATETIME' => 'dt', 'RESERVATION_STATUS' => 'int', 'RESERVATIONSTATUSTEXT' => 's50', 'CALCSTATUS' => 'int',
        'CALCULATEDSTATUSTEXT' => 's50', 'NOOFROOMS' => 'int', 'NOOFADULTS' => 'int', 'CHILDREN' => 'int', 'FREECHILD' => 'int', 'CA1' => 'int',
        'CA2' => 'int', 'CA3' => 'int', 'OTHERCA' => 'int', 'CH' => 'int', 'MARKETCODE' => 's20', 'MAINMARKETCODE' => 's20', 'SOURCECODE' => 's20',
        'CHANNELCODE' => 's20', 'RATECODE' => 's20', 'ROOMNUMBER' => 's20', 'AGENTNAME' => 's200', 'COMPANYNAME' => 's200', 'SOURCENAME' => 's200',
        'GROUPNAME' => 's200', 'BLOCK_ID' => 'id', 'BLOCK_NAME' => 's100', 'NATION' => 's10', 'NATION_LONGDESC' => 's100', 'VIPCODE' => 's20',
        'BOARDTYPE' => 's20', 'BOARDTYPETEXT' => 's100', 'POSDISCOUNT' => 'money', 'POSTAMOUNT' => 'money', 'NETPOSTAMOUNT' => 'money',
        'RATECODEAMOUNT' => 'money', 'NETRATECODEAMOUNT' => 'money', 'GROSSROOM' => 'money', 'GROSSFB' => 'money', 'GROSSMINIBAR' => 'money',
        'GROSSTELEPHONE' => 'money', 'GROSSMISC' => 'money', 'GROSSBREAKFAST' => 'money', 'GROSSLUNCH' => 'money', 'GROSSDINNER' => 'money',
        'GROSSALLINCFOOD' => 'money', 'GROSSALLINCBVRG' => 'money', 'NETROOM' => 'money', 'NETFB' => 'money', 'NETMINIBAR' => 'money',
        'NETTELEPHONE' => 'money', 'NETMISC' => 'money', 'NETBREAKFAST' => 'money', 'NETLUNCH' => 'money', 'NETDINNER' => 'money',
        'NETALLINCFOOD' => 'money', 'NETALLINCBVRG' => 'money', 'CREATED_DATE' => 'dt', 'BOOKING_DATE' => 'dt', 'CREATED_USER_ID' => 'id',
        'CREATED_USER' => 's100', 'COUNTRY' => 's10', 'COUNTRY_LONGDESC' => 's100', 'PROFILE_TYPE' => 's20',
    ];

    /** Yazma dilimi (bir upsert sorgusu) */
    public const CHUNK = 200;

    /** Ondalık kolonların tam sayı hanesi (18,4 → 14; 14,3 → 11; 18,8 → 10) */
    private const DIGITS = ['money' => [14, 4], 'qty' => [11, 3], 'rate' => [10, 8]];

    public static function column(string $fidelio): string
    {
        return Str::lower($fidelio);
    }

    /**
     * Hareketleri yazar (POSTING_ID ile tekil). Kimliksiz satır atlanır. $range verilirse bu kimlik aralığı Fidelio'da bütünüyle okunmuştur:
     * aralıkta olup bu okumada gelmeyen hareket silinmez, removed_at ile "Fidelio'da artık yok" işaretlenir (gelen satırın işareti kalkar).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array{0: int, 1: int}|null  $range  [alt (dahil), üst (hariç)]
     * @return array{written: int, skipped: int, removed: int, extra: list<string>} extra: view'da olup bilinmeyen kolonlar
     */
    public static function storePostings(int $propertyId, array $rows, ?array $range = null, int $run = 0): array
    {
        $out = [];
        $skipped = 0;
        $unknown = [];
        foreach ($rows as $row) {
            [$values, $new] = self::convert($row, self::POSTING_COLUMNS);
            $unknown += array_fill_keys($new, true);
            if ($values['posting_id'] === null) {
                $skipped++;

                continue;
            }
            $out[(int) $values['posting_id']] = ['property_id' => $propertyId] + $values + ['read_run' => $run, 'removed_at' => null];   // aynı partide iki kez gelen: sonuncusu
        }
        self::upsert(self::POSTINGS, array_values($out), ['property_id', 'posting_id']);
        $removed = $range === null ? 0 : self::markRemoved(self::POSTINGS, $propertyId, $run,
            fn ($q) => $q->where('posting_id', '>=', $range[0])->where('posting_id', '<', $range[1]));

        return ['written' => count($out), 'skipped' => $skipped, 'removed' => $removed, 'extra' => array_keys($unknown)];
    }

    /**
     * Gelir satırlarını yazar. Anahtar: sahip (RESERVATION_ID; yoksa F + FA_ID; ikisi de yoksa -) | DETAIL_ID | DDATE | satırın bütün
     * kolonlarının özeti; bütünüyle aynı satırlar okuma sırasıyla #2, #3 … alır. Değişmeyen satır her okumada aynı anahtarı alır; değişen satır
     * yeni anahtarla yazılır, eskisi silinmez. $scope okunan bütün aralığı süzer (sahibin bütün satırları birlikte okunur): aralıkta olup bu
     * okumada gelmeyen satır removed_at ile ayrılır, ekranda ve toplamlarda yer almaz.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  (\Closure(Builder): mixed)|null  $scope
     * @return array{written: int, skipped: int, removed: int, extra: list<string>}
     */
    public static function storeRevenue(int $propertyId, array $rows, ?\Closure $scope = null, int $run = 0): array
    {
        $out = [];
        $seen = [];
        $unknown = [];
        foreach ($rows as $row) {
            [$values, $new] = self::convert($row, self::REVENUE_COLUMNS);
            $unknown += array_fill_keys($new, true);
            $owner = (int) $values['reservation_id'] > 0 ? (string) $values['reservation_id'] : ((int) $values['fa_id'] > 0 ? 'F'.$values['fa_id'] : '-');
            $key = $owner.'|'.($values['detail_id'] ?? '').'|'.($values['ddate'] ?? '').'|'.self::digest($values);
            $n = $seen[$key] = ($seen[$key] ?? 0) + 1;
            $out[] = ['property_id' => $propertyId, 'row_key' => $n === 1 ? $key : $key.'#'.$n] + $values + ['read_run' => $run, 'removed_at' => null];
        }
        self::upsert(self::REVENUE, $out, ['property_id', 'row_key']);
        $removed = $scope === null ? 0 : self::markRemoved(self::REVENUE, $propertyId, $run, $scope);

        return ['written' => count($out), 'skipped' => 0, 'removed' => $removed, 'extra' => array_keys($unknown)];
    }

    /** Sahibi yok sayılan kimlik: boş ya da 0 / negatif (Fidelio'da 0 ile de gelebilir; OdbcFidelioSource::FILTER ile aynı kural) */
    public static function noOwner($query, string $column)
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhere($column, '<=', 0));
    }

    /** Satır içeriğinin özeti: tipli değerler ve view kolonlarının extra'daki ham değeri (sonradan eklenen kolon özeti değiştirmez). */
    private static function digest(array $values): string
    {
        $extra = array_intersect_key((array) json_decode((string) $values['extra'], true), self::REVENUE_COLUMNS);
        unset($values['extra']);
        ksort($extra);

        return substr(hash('sha256', json_encode([$values, $extra], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
    }

    /** Okunan aralıkta bu okumada gelmeyen (read_run eski) satırları işaretler; daha önce işaretlenmiş olan tarihini korur. */
    private static function markRemoved(string $table, int $propertyId, int $run, \Closure $scope): int
    {
        return DB::table($table)->where('property_id', $propertyId)->where($scope)->whereNull('removed_at')
            ->where(fn ($q) => $q->whereNull('read_run')->orWhere('read_run', '<>', $run))
            ->update(['removed_at' => now()]);
    }

    /** @param list<array<string, mixed>> $rows @param list<string> $unique */
    private static function upsert(string $table, array $rows, array $unique): void
    {
        $now = now()->toDateTimeString();
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $chunk = array_map(fn ($r) => $r + ['created_at' => $now, 'updated_at' => $now], $chunk);
            $update = array_values(array_diff(array_keys($chunk[0]), [...$unique, 'created_at']));
            DB::table($table)->upsert($chunk, $unique, $update);
        }
    }

    /**
     * Bir view satırını tipli kolonlara çevirir. Bütün kolonlar her satırda yazılır (boş → NULL), böylece upsert her satırda aynı kolonları
     * günceller.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $spec
     * @return array{0: array<string, mixed>, 1: list<string>} [kolon → değer (+ extra), bilinmeyen kolonlar]
     */
    public static function convert(array $row, array $spec): array
    {
        $values = [];
        $extra = [];
        foreach ($spec as $fidelio => $type) {
            $raw = $row[$fidelio] ?? null;
            $v = $raw === null ? '' : trim((string) $raw);
            if ($v === '' || Str::upper($v) === 'NULL') {
                $values[self::column($fidelio)] = null;

                continue;
            }
            [$value, $keep] = self::cast($v, $type);
            $values[self::column($fidelio)] = $value;
            if ($keep) {
                $extra[$fidelio] = LegacyGapRecorder::maskCards($v);
            }
        }
        $unknown = [];
        foreach ($row as $column => $raw) {
            $column = (string) $column;
            if (isset($spec[$column]) || $column === 'PAGE_RN') {
                continue;
            }
            $unknown[] = $column;
            $v = trim((string) $raw);
            if ($v !== '' && Str::upper($v) !== 'NULL') {
                $extra[$column] = LegacyGapRecorder::maskCards($v);
            }
        }
        $values['extra'] = $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null;

        return [$values, $unknown];
    }

    /** @return array{0: mixed, 1: bool} [tipli değer, ham değer extra'da da tutulsun mu] */
    private static function cast(string $v, string $type): array
    {
        if ($type === 'id' || $type === 'int') {
            if (preg_match('/^-?\d+(?:[.,]0+)?$/', $v)) {
                $n = (int) preg_replace('/[.,]0+$/', '', $v);
                $limit = $type === 'int' ? 2147483647 : PHP_INT_MAX;

                return abs($n) <= $limit ? [$n, false] : [null, true];
            }

            return [null, true];
        }
        if (isset(self::DIGITS[$type])) {
            $n = str_contains($v, '.') ? str_replace(',', '', $v) : str_replace(',', '.', $v);
            if (! is_numeric($n)) {
                return [null, true];
            }
            [$int, $scale] = self::DIGITS[$type];
            if (abs((float) $n) >= 10 ** $int) {
                return [null, true];
            }
            $lost = preg_match('/\.(\d+)$/', $n, $m) === 1 && strlen(rtrim($m[1], '0')) > $scale;   // ölçeği aşan hane: ham değer de kalır

            if (! $lost && preg_match('/^(-?)(\d*)(?:\.(\d*))?$/', $n, $p)) {   // dizgeyle: float hassasiyeti büyük tutarı bozmaz
                return [$p[1].(ltrim($p[2], '0') ?: '0').'.'.str_pad(substr(rtrim($p[3] ?? '', '0'), 0, $scale), $scale, '0'), false];
            }

            return [number_format((float) $n, $scale, '.', ''), $lost];
        }
        if ($type === 'date' || $type === 'dt') {
            $d = $type === 'date' ? FidelioImporter::date($v) : FidelioImporter::dateTime($v);

            return [$d, $d === null || preg_match('/[ T]24[:.]00/', $v) === 1];   // "24:00": o günün tarihi, ham değer de kalır
        }
        $max = (int) substr($type, 1);
        $masked = LegacyGapRecorder::maskCards($v);

        return [mb_substr($masked, 0, $max), mb_strlen($masked) > $max];
    }

    /**
     * Fidelio rezervasyonunun folyo hareketleri (profil kartı, salt okunur): pencere, iş günü, kimlik sırasıyla.
     *
     * @return Collection<int, object>
     */
    public static function postingsOf(int $propertyId, string $reservationLegacyId)
    {
        return DB::table(self::POSTINGS)->where('property_id', $propertyId)->where('posting_res_id', (int) $reservationLegacyId)
            ->orderBy('posting_window_id')->orderBy('posting_date')->orderBy('posting_id')->get();
    }

    /** Rezervasyonun arşivde hareketi ya da gelir satırı var mı (Fidelio kaydı ekranındaki bağlantı) */
    public static function has(int $propertyId, string $reservationLegacyId): bool
    {
        return DB::table(self::POSTINGS)->where('property_id', $propertyId)->where('posting_res_id', (int) $reservationLegacyId)->exists()
            || DB::table(self::REVENUE)->where('property_id', $propertyId)->where('reservation_id', (int) $reservationLegacyId)->exists();
    }

    /** @return Collection<int, object> gece başına gelir */
    public static function revenueOf(int $propertyId, string $reservationLegacyId)
    {
        return DB::table(self::REVENUE)->where('property_id', $propertyId)->where('reservation_id', (int) $reservationLegacyId)
            ->orderBy('ddate')->orderBy('row_key')->get();
    }
}
