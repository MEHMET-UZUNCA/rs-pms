<?php

namespace App\Domain\Migration\Daily;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyGapRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Fidelio kurları → pms_exchange_rates (docs/06 §6.9). Ham satırlar pms_fidelio_daily_totals'tadır (PRO_EXCHANGERATES); buradan yazılır.
 *  - Yön: 1 yabancı para = x TL; ters çevirme yok. Yine de otelin / bankanın bilinen kuruyla karşılaştırılır; ters ya da tutarsızsa yazılmaz.
 *  - Döviz yalnız ZCUR_ISO3 ile eşlenir (Fidelio kısa kodu ISO değildir). EUP / USP kendi satırına yazılır, EUR / USD'ye asla; UST ve STR
 *    (sabit kurlu) hiçbir dövize yazılmaz, raporlanır.
 *  - Yerel para dışında tam 1 "girilmemiş kur"dur, yazılmaz.
 *  - Elle ya da bankadan girilmiş kur ezilmez. Gün kuru yalnız otelin kendi son kurundan önceki günlere yazılır: böylece bugünün geçerli
 *    kuru (o gün ya da öncesindeki son kur) hiçbir zaman Fidelio'dan gelmez. LYEAR_* türetilir, yazılmaz.
 */
class FidelioRateImport
{
    /** Otelin sabit kurlu kodları: ham kalır; ZCUR_ISO3 dolu olsa da başka dövizin kurunun üstüne yazılmaz */
    public const SPECIAL = ['UST', 'STR'];

    /** Fidelio'nun ödeme dövizleri: ZCUR_ISO3 ne olursa olsun kendi kodlarıyla (RS PMS'te para birimi açıksa) */
    public const OWN_CODE = ['EUP', 'USP'];

    public const TYPES = ['day' => 'EXCH_RATE_DAY', 'month' => 'EXCH_RATE_MONTH', 'year' => 'EXCH_RATE_YEAR'];

    /** Bilinen kurla karşılaştırmada kabul edilen oran ve en çok gün farkı */
    private const TOLERANCE = [0.8, 1.25];

    private const NEAR_DAYS = 7;

    /**
     * @param  list<array<string, mixed>>  $currencies  PRO_ISV_ZCUR satırları
     * @return list<array{legacy_id: string, short: string, iso: ?string, status: string, rate: ?float, date: ?string, written: int, own: ?float}>
     */
    public function apply(int $propertyId, array $currencies): array
    {
        $p = DB::table('pms_properties')->where('id', $propertyId)->first(['base_currency', 'current_business_date']);
        $bd = substr((string) $p->current_business_date, 0, 10);
        $map = $this->map($currencies);
        $raw = fn () => DB::table('pms_fidelio_daily_totals')->where('property_id', $propertyId)->where('source_view', 'PRO_EXCHANGERATES');
        $report = [];
        $allowed = [];   // ZCUR_ID → [ISO, gün kuru için üst sınır]
        foreach ($currencies as $c) {
            $id = trim((string) $c['ZCUR_ID']);
            $iso = $map[$id];
            $last = $raw()->where('item_legacy_id', $id)->where('business_date', '<=', $bd)->orderByDesc('business_date')->first();
            $rate = $last ? $this->value($last, 'day') : null;
            $short = trim((string) ($c['ZCUR_SHORTDESC'] ?? ''));
            $own = $iso ? DB::table('pms_exchange_rates')->where('property_id', $propertyId)->where('currency_code', $iso)->where('rate_type', 'day')
                ->where('source', '<>', 'fidelio')->where('business_date', '<=', $bd)->orderByDesc('business_date')->first(['business_date', 'posting_rate']) : null;
            $ownDate = $own ? substr((string) $own->business_date, 0, 10) : null;
            $status = match (true) {
                in_array(strtoupper($short), self::SPECIAL, true) => 'special',
                $iso === $p->base_currency => 'base',
                $rate === 1.0 => 'not_entered',
                $iso === null => 'unmapped',
                default => $own ? $this->compare($raw()->where('item_legacy_id', $id), $ownDate, (float) $own->posting_rate) : 'waiting',
            };
            if (in_array($status, ['written', 'waiting'], true) || ($status === 'not_entered' && $iso !== null)) {   // girilmemiş son kur, eski günlerin kurunu engellemez
                $allowed[$id] = [$iso, $ownDate ?? ''];
            }
            $report[$id] = ['legacy_id' => $id, 'short' => $short, 'iso' => $iso, 'status' => $status, 'rate' => $rate,
                'date' => $last ? substr((string) $last->business_date, 0, 10) : null, 'written' => 0, 'own' => $own ? (float) $own->posting_rate : null];
        }
        if ($allowed) {
            $raw()->whereIn('item_legacy_id', array_map(strval(...), array_keys($allowed)))->where('business_date', '<', $bd)
                ->chunkById(1000, function ($rows) use ($propertyId, $allowed, &$report) {
                    $this->write($propertyId, $rows, $allowed, $report);
                });
        }
        $this->fillIds($propertyId, $currencies, $map, $report);

        return array_values($report);
    }

    /**
     * ZCUR_ID → RS PMS para birimi kodu. EUP / USP dışında yalnız ZCUR_ISO3'ten; RS PMS'te olmayan ISO ve özel kod eşlenmez. Aynı ISO'yu birden çok döviz taşıyorsa kısa kodu
     * ISO'nun kendisi olan alınır, öyle biri yoksa hiçbiri.
     *
     * @param  list<array<string, mixed>>  $currencies
     * @return array<string, ?string>
     */
    private function map(array $currencies): array
    {
        $known = DB::table('pms_currencies')->pluck('code')->flip();
        $map = $claims = [];
        foreach ($currencies as $c) {
            $id = trim((string) $c['ZCUR_ID']);
            $short = strtoupper(trim((string) ($c['ZCUR_SHORTDESC'] ?? '')));
            $iso = strtoupper(trim((string) ($c['ZCUR_ISO3'] ?? '')));
            $map[$id] = null;
            if (in_array($short, self::OWN_CODE, true)) {
                $map[$id] = isset($known[$short]) ? $short : null;
            } elseif (isset($known[$iso]) && ! in_array($short, self::SPECIAL, true)) {
                $claims[$iso][] = [$short, $id];
            }
        }
        foreach ($claims as $iso => $rows) {
            $exact = count($rows) === 1 ? $rows : array_values(array_filter($rows, fn ($r) => $r[0] === $iso));
            if (count($exact) === 1) {
                $map[$exact[0][1]] = $iso;
            }
        }

        return $map;
    }

    private function value(object $row, string $type): ?float
    {
        $data = (array) json_decode((string) $row->data, true);
        $v = FidelioImporter::number((string) ($data[self::TYPES[$type]] ?? ''));

        return $v !== null && $v > 0 ? $v : null;
    }

    /** Otelin son kuru ile Fidelio'nun aynı (ya da en çok 7 gün önceki) gününün kuru. */
    private function compare($raw, string $date, float $own): string
    {
        $near = $raw->where('business_date', '<=', $date)->where('business_date', '>=', date('Y-m-d', strtotime($date.' -'.self::NEAR_DAYS.' days')))->orderByDesc('business_date')->first();
        $f = $near ? $this->value($near, 'day') : null;
        if ($f === null || $f === 1.0 || $own <= 0) {
            return 'written';   // karşılaştırılacak gün yok; yön canlı veriyle doğrulandı
        }
        $within = fn (float $ratio) => $ratio >= self::TOLERANCE[0] && $ratio <= self::TOLERANCE[1];

        return $within($f / $own) ? 'written' : ($within($f * $own) ? 'inverted' : 'inconsistent');
    }

    /** @param array<string, array{0: string, 1: string}> $allowed @param array<string, array<string, mixed>> $report */
    private function write(int $propertyId, $rows, array $allowed, array &$report): void
    {
        $dates = $rows->map(fn ($r) => substr((string) $r->business_date, 0, 10));
        $have = DB::table('pms_exchange_rates')->where('property_id', $propertyId)->whereBetween('business_date', [$dates->min(), $dates->max()])
            ->whereIn('currency_code', array_column($allowed, 0))->get(['id', 'currency_code', 'business_date', 'rate_type', 'posting_rate', 'source'])
            ->keyBy(fn ($r) => $r->currency_code.'|'.substr((string) $r->business_date, 0, 10).'|'.$r->rate_type);
        $new = [];
        foreach ($rows as $r) {
            [$iso, $ownDate] = $allowed[$r->item_legacy_id];
            $date = substr((string) $r->business_date, 0, 10);
            foreach (array_keys(self::TYPES) as $type) {
                $v = $this->value($r, $type);
                if ($v === null || $v === 1.0 || ($type === 'day' && $date >= $ownDate)) {
                    continue;
                }
                $old = $have[$iso.'|'.$date.'|'.$type] ?? null;
                if (! $old) {
                    $new[] = ['property_id' => $propertyId, 'currency_code' => $iso, 'business_date' => $date, 'rate_type' => $type, 'posting_rate' => $v,
                        'source' => 'fidelio', 'created_at' => now(), 'updated_at' => now()];
                } elseif ($old->source === 'fidelio' && abs((float) $old->posting_rate - $v) > 0.000000005) {
                    DB::table('pms_exchange_rates')->where('id', $old->id)->where('source', 'fidelio')->update(['posting_rate' => $v, 'updated_at' => now()]);
                } else {
                    continue;
                }
                $report[$r->item_legacy_id]['written']++;
            }
        }
        foreach (array_chunk($new, 200) as $chunk) {
            DB::table('pms_exchange_rates')->insertOrIgnore($chunk);   // bu arada elle girilmiş kur kalır
        }
    }

    /**
     * Eksik legacy_id dolar, dolu olana dokunulmaz. Eşlenmeyen döviz Veri farkı raporunda "tanınmayan kod"dur.
     *
     * @param  list<array<string, mixed>>  $currencies
     * @param  array<string, ?string>  $map
     * @param  array<string, array<string, mixed>>  $report
     */
    private function fillIds(int $propertyId, array $currencies, array $map, array $report): void
    {
        DB::transaction(function () use ($propertyId, $currencies, $map, $report) {
            $gaps = new LegacyGapRecorder;
            foreach ($currencies as $c) {
                $id = trim((string) $c['ZCUR_ID']);
                $issues = [];
                if ($map[$id] !== null) {
                    DB::table('pms_currencies')->where('code', $map[$id])->whereNull('legacy_id')->update(['legacy_id' => $id, 'updated_at' => now()]);
                } else {
                    $issues[] = ['ZCUR_SHORTDESC', 'unknown_code', $report[$id]['short']];
                }
                $gaps->record($propertyId, 'currencies', 'PRO_ISV_ZCUR', $id, [$c],
                    array_fill_keys(['ZCUR_ID', 'ZCUR_SHORTDESC', 'ZCUR_LONGDESC', 'ZCUR_ISO3', 'CURRENT_RATE'], true), false, $issues);
            }
            $gaps->flush();
        });
    }
}
