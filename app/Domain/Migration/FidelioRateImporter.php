<?php

namespace App\Domain\Migration;

use App\Domain\Rates\Services\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fidelio fiyatları, PROISV rezervasyon gecelerinden (V8LIVE.PRO_ISV_RESERVATIONINFO) çıkarılır — Suite8 fiyat tablolarına erişim olmadığı için.
 * Girdi CSV (docs/06-fidelio-gecis.md §6.5): RATECODE, ROOMTYPE, NOOFADULTS, CHILDREN, CURRENCY, GECE (YYYY-MM-DD), TUTAR, ADET.
 *
 *  - Her fiyat kodu × oda tipi × yetişkin sayısı için her gecenin fiyatı = o gece en çok kullanılan tutar (elle değiştirilmiş fiyatlar elenir).
 *  - Çocuklu satırlar ve 0 / 5+ yetişkin alınmaz; 1–4 yetişkin price_1..price_4'e gider.
 *  - Geceler hafta içi (Paz–Per gecesi) ve hafta sonu (Cuma, Cumartesi gecesi) diye ayrılır; aynı fiyatın sürdüğü günler bir aralık olur,
 *    gözlem olmayan günler bir sonraki gözleme kadar önceki fiyatla doldurulur.
 *  - Seçenekle: hedef yıla taşıma (tarihler aynı gün / ay), kod eşleme (26IND → 27IND), yüzde artış, yuvarlama.
 *  - Türetilmiş kodlar (Suite8 "derived rate"): fiyat tabloları okunamadığı için ilişki gece fiyatlarından önerilir (derivations():
 *    kod, başka kodun fiyatlarının sabit yüzdesi ya da sabit fazlası / eksiğiyse) ya da elle verilir; apply() türetilmiş koda üst kod,
 *    yüzde / tutar ve yuvarlamayı yazar, kendi tutar satırlarını yazmaz (fiyat üst koddan hesaplanır).
 */
class FidelioRateImporter
{
    public const WEEKDAY = 1 | 2 | 4 | 8 | 64;   // Pzt, Sal, Çar, Per, Paz gecesi

    public const WEEKEND = 16 | 32;              // Cuma, Cumartesi gecesi

    /** Yerel para birimi (Fidelio TRL); başka para birimli kodun tutarı dövizli kolondan alınır, fiyat kodu o para birimiyle açılır. */
    public const LOCAL = 'TRY';

    private ?FidelioCurrency $fx = null;

    /** Başlık satırı yoksa (Oracle çıktısının yapıştırılması) kolon sırası. */
    public const DEFAULT_COLUMNS = ['RATECODE', 'ROOMTYPE', 'NOOFADULTS', 'CHILDREN', 'CURRENCY', 'GECE', 'TUTAR', 'ADET', 'TUTAR_DOVIZ'];

    /** @var list<string> */
    public array $warnings = [];

    /** @var array<string, string> fiyat kodu → para birimi (TRY / USD / EUR) */
    public array $currencies = [];

    /** @param array<string, mixed> $r */
    private function currencyOf(array $r): ?string
    {
        $raw = trim((string) ($r['CURRENCY'] ?? ''));
        $this->fx ??= new FidelioCurrency;

        return $raw === '' ? self::LOCAL : $this->fx->code($raw);
    }

    /**
     * Kodların özeti (eşleme için): gece sayısı, ilk / son gece, para birimi.
     *
     * @return array<string, array{nights: int, first: string, last: string, currency: string}>
     */
    public function summary(string $csv): array
    {
        $out = [];
        foreach ($this->rows($csv) as $r) {
            $c = strtoupper(trim($r['RATECODE']));
            $out[$c] ??= ['nights' => 0, 'first' => $r['GECE'], 'last' => $r['GECE'], 'currency' => $this->currencyOf($r) ?? strtoupper(trim($r['CURRENCY'] ?? ''))];
            $out[$c]['nights'] += max(1, (int) ($r['ADET'] ?? 1));
            $out[$c]['first'] = min($out[$c]['first'], $r['GECE']);
            $out[$c]['last'] = max($out[$c]['last'], $r['GECE']);
        }
        ksort($out);

        return $out;
    }

    /**
     * @param  array{to_year?: ?int, map?: array<string, string>, increase?: float, round?: int, only?: list<string>}  $options
     * @return list<array{rate: string, room_type: string, weekdays: int, from: string, to: string, prices: array<int, float>}>
     */
    public function plan(string $csv, array $options = []): array
    {
        $nights = [];   // [rate][type][adults][date] => [amount => count]
        foreach ($this->rows($csv) as $r) {
            $adults = (int) $r['NOOFADULTS'];
            if ((int) ($r['CHILDREN'] ?? 0) > 0 || $adults < 1 || $adults > 4) {
                continue;
            }
            // Tek para birimi eşlemesi (FidelioCurrency): TRL yerel, EUP / USP kendi kodlarıyla. Bilinmeyen kod tahmin edilmez: satır atlanır, uyarı.
            $currency = $this->currencyOf($r);
            if ($currency === null) {
                $code = strtoupper(trim($r['RATECODE']));
                $this->warnings[$code.':currency'] = "{$code}: para birimi {$r['CURRENCY']} RS PMS'te yok; satırları atlandı (para birimi tanımlanıp yeniden aktarılır).";

                continue;
            }
            // Dövize bağlı kod: TL tutarı her gün kurla değişir; dövizli tutar (TUTAR_DOVIZ) alınır. Kolon yoksa TL'de kalır (uyarı).
            $raw = $currency !== self::LOCAL && ($r['TUTAR_DOVIZ'] ?? '') !== '' ? $r['TUTAR_DOVIZ'] : $r['TUTAR'];
            if ($currency !== self::LOCAL && ($r['TUTAR_DOVIZ'] ?? '') === '') {
                $this->warnings[strtoupper(trim($r['RATECODE'])).':fx'] = strtoupper(trim($r['RATECODE'])).": dövize bağlı ({$r['CURRENCY']}) ama dövizli tutar kolonu yok; TL tutarı kurla her gün değişir, yeni sorguyla TUTAR_DOVIZ alınmalı.";
                $currency = self::LOCAL;
            }
            $amount = (float) str_replace(',', '.', (string) $raw);
            if ($amount <= 0) {
                continue;
            }
            $rate = strtoupper(trim($r['RATECODE']));
            $rate = $options['map'][$rate] ?? $rate;
            if (in_array($rate, $options['exclude'] ?? [], true) || in_array(strtoupper(trim($r['RATECODE'])), $options['exclude'] ?? [], true)) {
                continue;
            }
            $this->currencies[$rate] = $currency;
            if (! empty($options['only']) && ! in_array($rate, $options['only'], true)) {
                continue;
            }
            $key = number_format($amount, 2, '.', '');
            $nights[$rate][strtoupper(trim($r['ROOMTYPE']))][$adults][$r['GECE']][$key] = ($nights[$rate][strtoupper(trim($r['ROOMTYPE']))][$adults][$r['GECE']][$key] ?? 0) + max(1, (int) ($r['ADET'] ?? 1));
        }

        $toYear = isset($options['to_year']) && $options['to_year'] ? (int) $options['to_year'] : null;
        $rows = [];
        foreach ($nights as $rate => $types) {
            foreach ($types as $type => $byAdults) {
                // Her kişi sayısı için gece → fiyat (o gece en çok kullanılan); hafta içi ve Cuma–Cmt ayrı basamak fonksiyonu
                $steps = [self::WEEKDAY => [], self::WEEKEND => []];
                foreach ($byAdults as $adults => $dates) {
                    foreach ($dates as $date => $amounts) {
                        arsort($amounts);
                        $d = CarbonImmutable::parse($date);
                        $target = $toYear ? $this->shiftYear($d, $toYear) : $d;
                        $mask = (self::WEEKEND & (1 << ($d->dayOfWeekIso - 1))) ? self::WEEKEND : self::WEEKDAY;
                        $steps[$mask][$adults][$target->toDateString()] = $this->adjust((float) array_key_first($amounts), $options);
                    }
                }
                // Bir gün tipinde hiç gözlem yoksa (ör. hiç hafta sonu satılmamış) diğerinin fiyatı kullanılır
                foreach ([self::WEEKDAY => self::WEEKEND, self::WEEKEND => self::WEEKDAY] as $mask => $other) {
                    if (! $steps[$mask] && $steps[$other]) {
                        $steps[$mask] = $steps[$other];
                        $this->warnings[] = "{$rate} / {$type}: ".($mask === self::WEEKEND ? 'Cuma–Cmt' : 'hafta içi').' gözlemi yok, diğer günlerin fiyatı kullanıldı.';
                    }
                }
                // Bir kişi sayısı yalnız bir gün tipinde görüldüyse diğerine, ikisinde de görülen kişi sayısının hafta sonu / hafta içi oranıyla taşınır
                foreach ([self::WEEKDAY => self::WEEKEND, self::WEEKEND => self::WEEKDAY] as $mask => $other) {
                    $common = array_intersect(array_keys($steps[$mask]), array_keys($steps[$other]));
                    $ratio = $common ? (array_sum(array_map(fn ($a) => array_sum($steps[$mask][$a]) / count($steps[$mask][$a]), $common))
                        / max(0.01, array_sum(array_map(fn ($a) => array_sum($steps[$other][$a]) / count($steps[$other][$a]), $common)))) : 1.0;
                    foreach (array_diff(array_keys($steps[$other]), array_keys($steps[$mask])) as $a) {
                        $steps[$mask][$a] = array_map(fn ($p) => $this->adjust($p * $ratio, ['round' => $options['round'] ?? 0]), $steps[$other][$a]);
                    }
                }
                foreach ($steps as $mask => $byA) {
                    if (! $byA) {
                        continue;
                    }
                    foreach ($byA as &$series) {
                        ksort($series);
                    }
                    unset($series);
                    // Değişim noktaları: her kişi sayısının fiyatının değiştiği günlerin birleşimi
                    $points = [];
                    foreach ($byA as $series) {
                        $prev = null;
                        foreach ($series as $date => $price) {
                            if ($price !== $prev) {
                                $points[$date] = true;
                            }
                            $prev = $price;
                        }
                    }
                    ksort($points);
                    $points = array_keys($points);
                    $all = array_merge(...array_map('array_keys', array_values($byA)));
                    $first = min($all);
                    $last = max($all);
                    if ($toYear) {   // hedef yıl eksiksiz: 1 Ocak – 31 Aralık
                        $first = sprintf('%04d-01-01', $toYear);
                        $last = sprintf('%04d-12-31', $toYear);
                        $points[0] = $first;
                    }
                    $price = function (array $series, string $date) {
                        $value = reset($series);   // ilk gözlemden önce: ilk fiyat
                        foreach ($series as $d => $p) {
                            if ($d > $date) {
                                break;
                            }
                            $value = $p;
                        }

                        return $value;
                    };
                    $segments = [];
                    foreach ($points as $k => $start) {
                        $end = isset($points[$k + 1]) ? CarbonImmutable::parse($points[$k + 1])->subDay()->toDateString() : $last;
                        $prices = [];
                        foreach ($byA as $adults => $series) {
                            $prices[$adults] = $price($series, $start);
                        }
                        ksort($prices);
                        if ($segments && end($segments)['prices'] == $prices) {
                            $segments[array_key_last($segments)]['to'] = $end;

                            continue;
                        }
                        $segments[] = ['rate' => $rate, 'room_type' => $type, 'weekdays' => $mask, 'from' => $start, 'to' => $end, 'prices' => $prices];
                    }
                    array_push($rows, ...$segments);
                }
            }
        }
        usort($rows, fn ($a, $b) => [$a['rate'], $a['room_type'], $a['weekdays'], $a['from']] <=> [$b['rate'], $b['room_type'], $b['weekdays'], $b['from']]);

        return $rows;
    }

    /**
     * Türetilmiş kod önerileri: aynı para birimindeki iki kodun aynı oda tipi / gün tipi / kişi sayısı ve çakışan tarihlerdeki fiyatları
     * karşılaştırılır; oran (yüzde) ya da fark (tutar) her karşılaştırmada tolerans içinde sabitse öneri olur. En az 3 karşılaştırma ve
     * türetilen kodun satırlarının en az %80'i kapsanmalı. Yön: satırı (gözlemi) çok olan üst koddur; eşitse alfabetik önce gelen.
     *
     * @param  list<array<string, mixed>>  $plan
     * @return list<array{child: string, parent: string, type: string, value: float, checked: int}>
     */
    public function derivations(array $plan, float $tolerance = 1.0): array
    {
        $byRate = collect($plan)->groupBy('rate');
        $out = [];
        foreach ($byRate as $child => $rows) {
            $best = null;
            foreach ($byRate as $parent => $parentRows) {
                if ($parent === $child || ($this->currencies[$parent] ?? self::LOCAL) !== ($this->currencies[$child] ?? self::LOCAL)
                    || [count($parentRows), strcmp($child, $parent)] <= [count($rows), 0]) {
                    continue;
                }
                $pairs = [];
                $covered = 0;
                foreach ($rows as $r) {
                    $hit = false;
                    foreach ($parentRows as $q) {
                        if ($q['room_type'] !== $r['room_type'] || $q['weekdays'] !== $r['weekdays'] || $q['from'] > $r['to'] || $q['to'] < $r['from']) {
                            continue;
                        }
                        foreach ($r['prices'] as $a => $price) {
                            if (isset($q['prices'][$a]) && $q['prices'][$a] > 0) {
                                $pairs[] = [(float) $price, (float) $q['prices'][$a]];
                                $hit = true;
                            }
                        }
                    }
                    $covered += $hit ? 1 : 0;
                }
                if (count($pairs) < 3 || $covered < 0.8 * count($rows)) {
                    continue;
                }
                $median = function (array $v) {
                    sort($v);

                    return $v[intdiv(count($v), 2)];
                };
                $ratio = $median(array_map(fn ($p) => $p[0] / $p[1], $pairs));
                $diff = $median(array_map(fn ($p) => $p[0] - $p[1], $pairs));
                $candidate = null;
                if (abs($diff) >= 0.01 && collect($pairs)->every(fn ($p) => abs($p[0] - $p[1] - $diff) <= $tolerance)) {
                    $candidate = ['type' => 'amount', 'value' => round($diff, 2)];
                } elseif (abs($ratio - 1) >= 0.0001) {
                    $percent = round(($ratio - 1) * 100, 2);
                    if (collect($pairs)->every(fn ($p) => abs($p[0] - $p[1] * (1 + $percent / 100)) <= $tolerance)) {
                        $candidate = ['type' => 'percent', 'value' => $percent];
                    }
                }
                if ($candidate && (! $best || count($pairs) > $best['checked'])) {
                    $best = ['child' => (string) $child, 'parent' => (string) $parent] + $candidate + ['checked' => count($pairs)];
                }
            }
            if ($best) {
                $out[] = $best;
            }
        }

        return $out;
    }

    /**
     * Planı yazar: eksik fiyat kodu başlığı açılır (TRY, 100 Room), oda tipi bağlantısı eklenir; --replace ile kodun o tarih aralığındaki eski tutarları silinir.
     *
     * Türetme kuralı (elle ya da derivations() önerisi): {child, parent, type percent|amount, value, rounding?: 1|5|10}. Türetilen kodun
     * plan satırları yazılmaz (replace ile o aralıktaki eski tutarları silinir); üst kod yoksa ve planda da yoksa kural atlanır.
     *
     * @param  list<array<string, mixed>>  $plan
     * @param  list<array{child: string, parent: string, type: string, value: float, rounding?: ?string}>  $derive
     * @return array{rates: int, amounts: int, created_codes: list<string>, skipped: list<string>, derived: list<string>}
     */
    public function apply(int $propertyId, array $plan, bool $replace, ?int $userId, array $derive = []): array
    {
        return DB::transaction(function () use ($propertyId, $plan, $replace, $userId, $derive) {
            $created = [];
            $skipped = [];
            $derived = [];
            $links = [];
            $count = 0;
            $types = DB::table('pms_room_types')->where('property_id', $propertyId)->pluck('id', 'code');
            $room = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', '100')->value('id');
            $byRate = collect($plan)->groupBy('rate');
            $rules = collect($derive)->keyBy(fn ($d) => strtoupper($d['child']));
            $header = function (string $code, ?string $currency = null) use ($propertyId, $room, &$created) {
                $id = DB::table('pms_rate_codes')->where('property_id', $propertyId)->where('code', $code)->value('id');
                if (! $id) {
                    $id = DB::table('pms_rate_codes')->insertGetId(['property_id' => $propertyId, 'code' => $code, 'name' => $code.' (Fidelio)',
                        'currency_code' => $currency ?? $this->currencies[$code] ?? self::LOCAL, 'room_transaction_code_id' => $room, 'is_active' => true,
                        'created_at' => now(), 'updated_at' => now()]);
                    $created[] = $code;
                }

                return (int) $id;
            };
            foreach ($byRate->keys() as $code) {   // başlıklar önce: türetme kuralı plandaki üst koda bağlanabilsin
                $header((string) $code);
            }
            foreach ($rules as $child => $rule) {
                $parent = strtoupper($rule['parent']);
                $parentId = DB::table('pms_rate_codes')->where('property_id', $propertyId)->where('code', $parent)->value('id');
                if (! $parentId) {
                    $this->warnings[] = "{$child}: üst kod {$parent} yok, türetme atlandı.";

                    continue;
                }
                $parentRow = DB::table('pms_rate_codes')->where('id', $parentId)->first(['currency_code']);
                $childId = $header($child, $parentRow->currency_code);
                if (DB::table('pms_rate_codes')->where('id', $childId)->value('currency_code') !== $parentRow->currency_code) {
                    $this->warnings[] = "{$child}: para birimi {$parent} ile aynı değil, türetme atlandı.";

                    continue;
                }
                for ($id = (int) $parentId, $n = 0; $id && $n < 10; $n++) {   // döngü olmasın
                    if ($id === $childId) {
                        $this->warnings[] = "{$child}: {$parent} zaten {$child}'dan türetilmiş (döngü), türetme atlandı.";

                        continue 2;
                    }
                    $id = (int) DB::table('pms_rate_codes')->where('id', $id)->value('parent_rate_code_id');
                }
                DB::table('pms_rate_codes')->where('id', $childId)->update(['parent_rate_code_id' => $parentId, 'derive_type' => $rule['type'],
                    'derive_value' => round((float) $rule['value'], 2), 'rounding' => in_array($rule['rounding'] ?? null, ['1', '5', '10'], true) ? $rule['rounding'] : null,
                    'updated_at' => now()]);
                $links[$childId] = (int) $parentId;
                $derived[] = (string) $child;
            }
            foreach ($byRate as $code => $rows) {
                $rateId = $header((string) $code);
                if ($replace) {
                    DB::table('pms_rate_amounts')->where('rate_code_id', $rateId)->where('date_to', '>=', $rows->min('from'))->where('date_from', '<=', $rows->max('to'))->delete();
                }
                if (in_array((string) $code, $derived, true)) {
                    continue;   // türetilmiş: fiyat üst koddan
                }
                foreach ($rows as $row) {
                    $typeId = $types[$row['room_type']] ?? null;
                    if (! $typeId) {
                        $skipped[] = $code.' / '.$row['room_type'];

                        continue;
                    }
                    DB::table('pms_rate_code_room_types')->insertOrIgnore(['rate_code_id' => $rateId, 'room_type_id' => $typeId]);
                    $prices = [];
                    foreach (range(1, 4) as $n) {
                        $prices['price_'.$n] = $row['prices'][$n] ?? null;
                    }
                    DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rateId, 'room_type_id' => $typeId, 'date_from' => $row['from'], 'date_to' => $row['to'],
                        'weekdays' => $row['weekdays'], 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()] + $prices);
                    $count++;
                }
            }
            foreach ($links as $childId => $parentId) {   // türetilen kod üst kodun oda tiplerinde satılır
                DB::table('pms_rate_code_room_types')->insertUsing(['rate_code_id', 'room_type_id'],
                    DB::table('pms_rate_code_room_types as t')->where('t.rate_code_id', $parentId)
                        ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('pms_rate_code_room_types as x')->where('x.rate_code_id', $childId)->whereColumn('x.room_type_id', 't.room_type_id'))
                        ->selectRaw('?, t.room_type_id', [$childId]));
            }
            if ($plan) {
                app(AvailabilityService::class)->rebuild($propertyId, CarbonImmutable::parse(collect($plan)->min('from')), CarbonImmutable::parse(collect($plan)->max('to')));
            }

            return ['rates' => $byRate->count(), 'amounts' => $count, 'created_codes' => $created, 'skipped' => array_values(array_unique($skipped)), 'derived' => $derived];
        });
    }

    /** @return list<array<string, string>> */
    private function rows(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $lines = preg_split('/\R/', trim($csv));
        $first = array_shift($lines) ?? '';
        $sep = substr_count($first, ';') >= substr_count($first, ',') && substr_count($first, ';') > 0 ? ';' : (str_contains($first, "\t") ? "\t" : ',');
        $head = array_map(fn ($h) => strtoupper(trim($h, " \"'")), str_getcsv($first, $sep, '"', ''));
        $headerless = ! in_array('RATECODE', $head, true);
        if ($headerless) {   // başlıksız (Oracle çıktısından yapıştırma): ilk satır veridir, kolonlar sorgudaki sırayla
            array_unshift($lines, $first);
            $head = self::DEFAULT_COLUMNS;
        }
        foreach (['RATECODE', 'ROOMTYPE', 'NOOFADULTS', 'GECE', 'TUTAR'] as $need) {
            if (! in_array($need, $head, true)) {
                throw new RuntimeException("CSV'de {$need} kolonu yok (docs/06-fidelio-gecis.md §6.5 sorgusu).");
            }
        }
        $rows = [];
        foreach (array_values($lines) as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, $sep, '"', '');
            if (count($cells) > count($head) && $sep === ',') {   // ondalık virgül kolonu bölmüş olabilir
                $this->warnings[] = 'Satır '.($i + 2).': fazla kolon (ondalık virgül?), atlandı. Sorgudaki TO_CHAR biçimini kullanın.';

                continue;
            }
            if ($headerless && count($cells) < count($head)) {
                $cells = array_pad($cells, count($head), '');
            }
            if (count($cells) !== count($head)) {
                $this->warnings[] = 'Satır '.($i + 2).': kolon sayısı tutmuyor, atlandı.';

                continue;
            }
            $row = array_combine($head, array_map('trim', $cells));
            $row['GECE'] = $this->date($row['GECE']) ?? '';
            if ($row['GECE'] === '') {
                $this->warnings[] = 'Satır '.($i + 2).': tarih okunamadı, atlandı.';

                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** YYYY-MM-DD, G/A/YYYY ya da G.A.YYYY (Fidelio / Excel dışa aktarımı). */
    private function date(string $v): ?string
    {
        $v = trim(explode(' ', trim($v))[0]);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m)) {
            [, $y, $mo, $d] = $m;
        } elseif (preg_match('#^(\d{1,2})[./](\d{1,2})[./](\d{4})$#', $v, $m)) {
            [, $d, $mo, $y] = $m;
        } else {
            return null;
        }

        return checkdate((int) $mo, (int) $d, (int) $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** @param array<string, mixed> $options */
    private function adjust(float $amount, array $options): float
    {
        $amount *= 1 + ((float) ($options['increase'] ?? 0)) / 100;
        $round = (int) ($options['round'] ?? 0);

        return $round > 0 ? round($amount / $round) * $round : round($amount, 2);
    }

    private function shiftYear(CarbonImmutable $d, int $year): CarbonImmutable
    {
        return $d->month === 2 && $d->day === 29 ? CarbonImmutable::create($year, 2, 28) : $d->setYear($year);
    }
}
