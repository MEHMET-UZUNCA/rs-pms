<?php

namespace App\Domain\Migration;

use App\Support\Database\ColumnLengths;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rezervasyona ve güne bağlı PROISV view'ları (proisv-tam, docs/06 §6.10): gece promosyonları, sanal dahili numaralar, oda tipi × gün
 * oda / yatak ve OOO / OOS. Her satır bütün kolonlarıyla ham kayıtta (LegacyRawRecords) ve veri farkında (LegacyGapRecorder) kalır.
 * Yeniden çalıştırma aynı satırları günceller (çift kayıt yok). RS PMS'te var olan değerin üstüne yazılmaz.
 */
class FidelioProisvExtras
{
    public function __construct(private readonly LegacyGapRecorder $gaps) {}

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $issues = [];

    /**
     * PRO_ISV_PROMOTIONS (gece başına promosyon satırı, RESDETAIL_ID = pms_reservation_nights.legacy_id). Promosyon Fidelio kodunun tamamıyla
     * (legacy_id) bulunur; yoksa RS PMS'in aynı kodlu promosyonuna bağlanır (dokunulmaz); o da yoksa pasif açılır (yeni rezervasyona
     * uygulanmaz, değer 0). Kod kesilmez (20 karakter); ayrı Fidelio kodları birleşmez. Gecede aynı promosyonun her kuralı ayrı satırdır
     * (kural kodu / adı / türü gece satırında aynen; eşleme doğrulanmadığı için veri farkında "doğrulanacak"); kural + promosyon aynıysa
     * tutarlar toplanır: hiçbir tutar kaybolmaz. Gecenin tutarları olduğu gibi yazılır; gece fiyatı ve folyo değişmez. Kilit sırası ortak:
     * önce gecelerin rezervasyonları (FidelioImporter::lockReservations), sonra geceler id sırasıyla (inceleme Dev3).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{read: int, nights: int, added: int, updated: int, promotions_created: int, unknown_night: int}
     */
    public function promotions(int $propertyId, array $rows): array
    {
        $stats = ['read' => count($rows), 'nights' => 0, 'added' => 0, 'updated' => 0, 'promotions_created' => 0, 'unknown_night' => 0];
        $groups = [];
        foreach ($rows as $row) {
            $key = self::v($row, 'RESDETAIL_ID');
            if ($key !== null) {
                $groups[$key][] = $row;
            }
        }
        DB::transaction(function () use ($propertyId, $groups, &$stats) {
            $nights = $groups ? DB::table('pms_reservation_nights')->where('property_id', $propertyId)->whereIn('legacy_id', array_map('strval', array_keys($groups)))
                ->get(['id', 'reservation_id', 'legacy_id'])->keyBy(fn ($n) => (string) $n->legacy_id) : collect();
            FidelioImporter::lockReservations($nights->pluck('reservation_id')->map(fn ($v) => (int) $v)->unique()->values()->all());
            DB::table('pms_reservation_nights')->whereIn('id', $nights->pluck('id')->all())->orderBy('id')->lockForUpdate()->pluck('id');
            foreach ($groups as $legacy => $list) {
                $legacy = (string) $legacy;
                $this->issues = [];
                $night = $nights[$legacy]->id ?? null;
                if ($night === null) {
                    $stats['unknown_night']++;
                } else {
                    $stats['nights']++;
                    $lines = [];
                    foreach ($list as $row) {
                        $promotion = $this->promotion($propertyId, $row, $stats);
                        if ($promotion === null) {
                            continue;
                        }
                        $rule = ['rule_code' => ($r = self::v($row, 'RULE_SHORTDESC')) !== null ? $this->cut('pms_reservation_night_promotions', 'rule_code', $r, 'RULE_SHORTDESC', 20) : null,
                            'rule_name' => ($r = self::v($row, 'RULE_LONGDESC')) !== null ? $this->cut('pms_reservation_night_promotions', 'rule_name', $r, 'RULE_LONGDESC', 100) : null,
                            'rule_type' => ($r = self::v($row, 'RULE_TYPE')) !== null ? $this->cut('pms_reservation_night_promotions', 'rule_type', $r, 'RULE_TYPE', 20) : null];
                        $k = $promotion."\0".implode("\0", array_map('strval', $rule));
                        $foreign = FidelioImporter::number(self::v($row, 'FOREIGN_AMOUNT'));
                        $lines[$k] ??= ['promotion_id' => $promotion] + $rule + ['amount' => 0.0, 'foreign_amount' => null];
                        $lines[$k]['amount'] = round($lines[$k]['amount'] + (FidelioImporter::number(self::v($row, 'LOCAL_AMOUNT')) ?? 0.0), 2);
                        if ($foreign !== null) {
                            $lines[$k]['foreign_amount'] = round(($lines[$k]['foreign_amount'] ?? 0.0) + $foreign, 2);
                        }
                    }
                    foreach ($lines as $line) {
                        $match = DB::table('pms_reservation_night_promotions')->where('reservation_night_id', $night)->where('promotion_id', $line['promotion_id']);
                        foreach (['rule_code', 'rule_name', 'rule_type'] as $c) {
                            $line[$c] === null ? $match->whereNull($c) : $match->where($c, $line[$c]);
                        }
                        $existing = $match->value('id');
                        $values = ['amount' => $line['amount'], 'foreign_amount' => $line['foreign_amount']];
                        if ($existing) {
                            $stats['updated'] += DB::table('pms_reservation_night_promotions')->where('id', $existing)->update($values);
                        } else {
                            DB::table('pms_reservation_night_promotions')->insert($line + ['reservation_night_id' => $night]);
                            $stats['added']++;
                        }
                    }
                }
                foreach ($list as $row) {   // kural eşlemesi Fidelio belgesiyle doğrulanmadı: değer aynen saklanır, raporda doğrulanacak
                    foreach (['RULE_SHORTDESC', 'RULE_LONGDESC', 'RULE_TYPE'] as $column) {
                        if (($v = self::v($row, $column)) !== null) {
                            $this->issues[] = [$column, 'to_verify', $v];
                        }
                    }
                }
                LegacyRawRecords::store($propertyId, 'promotions', 'PRO_ISV_PROMOTIONS', $legacy, $list);
                $this->gaps->record($propertyId, 'promotions', 'PRO_ISV_PROMOTIONS', $legacy, $list,
                    array_fill_keys(['RESDETAIL_ID', 'RESDETAIL_DATE', 'PROM_SHORTDESC', 'PROM_LONGDESC', 'RULE_SHORTDESC', 'RULE_LONGDESC', 'RULE_TYPE', 'LOCAL_AMOUNT', 'FOREIGN_AMOUNT'], true),
                    false, $this->issues);
            }
            $this->gaps->flush();
        });

        return $stats;
    }

    /**
     * Promosyon: Fidelio kodunun tamamıyla (legacy_id) açılmış olan; yoksa RS PMS'in aynı kodlu promosyonu (silinmiş dahil, dokunulmaz);
     * yoksa pasif açılır. Kod 20 karakteri aşarsa kesilir ("kesildi") ve kesilmiş kod başka promosyona aitse sonuna ~2, ~3 … eklenir:
     * ayrı Fidelio kodları birleşmez.
     */
    private function promotion(int $propertyId, array $row, array &$stats): ?int
    {
        $raw = self::v($row, 'PROM_SHORTDESC');
        if ($raw === null) {
            return null;
        }
        $legacy = Str::limit($raw, 50, '');
        $id = DB::table('pms_promotions')->where('property_id', $propertyId)->where('legacy_id', $legacy)->value('id')
            ?? DB::table('pms_promotions')->where('property_id', $propertyId)->where('code', Str::upper($raw))->whereNull('legacy_id')->value('id');
        if ($id !== null) {
            return (int) $id;
        }
        $code = Str::upper($this->cut('pms_promotions', 'code', $raw, 'PROM_SHORTDESC', 20));
        $max = ColumnLengths::of('pms_promotions')['code'] ?? 20;
        for ($n = 2; DB::table('pms_promotions')->where('property_id', $propertyId)->where('code', $code)->exists(); $n++) {
            $code = mb_substr(Str::upper($raw), 0, $max - strlen('~'.$n)).'~'.$n;
        }
        $stats['promotions_created']++;

        return (int) DB::table('pms_promotions')->insertGetId([
            'property_id' => $propertyId, 'code' => $code, 'name' => $this->cut('pms_promotions', 'name', self::v($row, 'PROM_LONGDESC') ?? $raw, 'PROM_LONGDESC', 100),
            'rule_code' => ($r = self::v($row, 'RULE_SHORTDESC')) !== null ? $this->cut('pms_promotions', 'rule_code', $r, 'RULE_SHORTDESC', 20) : null,
            'rule_name' => ($r = self::v($row, 'RULE_LONGDESC')) !== null ? $this->cut('pms_promotions', 'rule_name', $r, 'RULE_LONGDESC', 100) : null,
            'rule_type' => $this->cut('pms_promotions', 'rule_type', self::v($row, 'RULE_TYPE') ?? '', 'RULE_TYPE', 20),
            'value' => 0, 'is_active' => false, 'legacy_id' => $legacy, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * PRO_ISV_VIRTUALNUMBERS (rezervasyon başına sanal dahili numara). Numara tesiste tekildir; atama rezervasyon + numara başına bir satır,
     * ISINUSE olduğu gibi (1 kullanımda). Rezervasyonu RS PMS'te olmayan satır yalnız ham kayıtta kalır. Dilimin rezervasyonları önce,
     * ortak sırayla (id sırası, paylaşım grubu ve odalarıyla) kilitlenir (inceleme Dev3).
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{read: int, added: int, updated: int, numbers_created: int, unknown_reservation: int}
     */
    public function virtualNumbers(int $propertyId, array $rows): array
    {
        $stats = ['read' => count($rows), 'added' => 0, 'updated' => 0, 'numbers_created' => 0, 'unknown_reservation' => 0];
        $groups = [];
        foreach ($rows as $row) {
            if (($key = self::v($row, 'RESERVATION_ID')) !== null) {
                $groups[$key][] = $row;
            }
        }
        DB::transaction(function () use ($propertyId, $groups, &$stats) {
            $reservations = $groups ? DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', FidelioImporter::SYSTEM)
                ->whereIn('legacy_id', array_map('strval', array_keys($groups)))->pluck('id', 'legacy_id')->map(fn ($v) => (int) $v)->all() : [];
            FidelioImporter::lockReservations(array_values($reservations));
            foreach ($groups as $legacy => $list) {
                $legacy = (string) $legacy;
                $this->issues = [];
                $reservation = $reservations[$legacy] ?? null;
                if ($reservation === null) {
                    $stats['unknown_reservation']++;
                }
                foreach ($reservation !== null ? $list : [] as $row) {
                    $raw = self::v($row, 'VIRTUALNUMBER');
                    if ($raw === null) {
                        continue;
                    }
                    $number = $this->cut('pms_virtual_numbers', 'number', $raw, 'VIRTUALNUMBER', 10);
                    $vn = DB::table('pms_virtual_numbers')->where('property_id', $propertyId)->where('number', $number)->value('id');
                    if ($vn === null) {
                        $vn = DB::table('pms_virtual_numbers')->insertGetId(['property_id' => $propertyId, 'number' => $number, 'is_active' => true]);
                        $stats['numbers_created']++;
                    }
                    $active = self::v($row, 'ISINUSE') === '1';
                    $existing = DB::table('pms_virtual_number_assignments')->where('virtual_number_id', $vn)->where('reservation_id', $reservation)->value('id');
                    if ($existing) {
                        $stats['updated'] += DB::table('pms_virtual_number_assignments')->where('id', $existing)->where('is_active', ! $active)->update(['is_active' => $active]);
                    } else {
                        DB::table('pms_virtual_number_assignments')->insert(['virtual_number_id' => $vn, 'reservation_id' => $reservation, 'is_active' => $active]);
                        $stats['added']++;
                    }
                    if (! in_array(self::v($row, 'ISINUSE'), [null, '0', '1'], true)) {
                        $this->issues[] = ['ISINUSE', 'unknown_code', (string) self::v($row, 'ISINUSE')];
                    }
                }
                LegacyRawRecords::store($propertyId, 'virtual_numbers', 'PRO_ISV_VIRTUALNUMBERS', $legacy, $list);
                $this->gaps->record($propertyId, 'virtual_numbers', 'PRO_ISV_VIRTUALNUMBERS', $legacy, $list,
                    array_fill_keys(['RESERVATION_ID', 'VIRTUALNUMBER', 'ISINUSE'], true), false, $this->issues);
            }
            $this->gaps->flush();
        });

        return $stats;
    }

    /**
     * Geçmiş günlerin oda tipi envanteri (PRO_ISV_DAILY_ROOMBED_RMTYP oda sayısı, PRO_ISV_OOOROOMBEDS_ROOMTYPE OOO / OOS oda) →
     * pms_inventory_daily. Yalnız $before'dan (RS PMS'in ilk kendi günü) önceki ve satırı olmayan gün × oda tipi yazılır: RS PMS'in
     * envanteri, müsaitliği ve kapattığı günün istatistiği değişmez. İstatistik bu envanterden pms:statistics-backfill ile hesaplanır.
     * Yatak kolonları ham kayıtta kalır; oda tipinin yatak sayısıyla hesaplanandan farklıysa veri farkında "farklı".
     *
     * @param  list<array<string, mixed>>  $beds  PRO_ISV_DAILY_ROOMBED_RMTYP
     * @param  list<array<string, mixed>>  $ooo  PRO_ISV_OOOROOMBEDS_ROOMTYPE
     * @return array{days: int, written: int, kept: int, unknown_room_type: int}
     */
    public function inventory(int $propertyId, array $beds, array $ooo, string $before): array
    {
        $stats = ['days' => 0, 'written' => 0, 'kept' => 0, 'unknown_room_type' => 0];
        $types = DB::table('pms_room_types')->where('property_id', $propertyId)->get(['id', 'code', 'legacy_id', 'beds']);
        $byLegacy = $types->filter(fn ($t) => $t->legacy_id !== null && $t->legacy_id !== '')->keyBy(fn ($t) => (string) $t->legacy_id);
        $byCode = $types->keyBy(fn ($t) => Str::upper((string) $t->code));
        $type = fn (array $row) => $byLegacy->get((string) self::v($row, 'ROOMTYPE_ID')) ?? $byCode->get(Str::upper((string) self::v($row, 'ROOMTYPE_SHORTDESC')));
        $day = fn (array $row) => FidelioImporter::date(self::v($row, 'DDATE'));

        $plan = [];   // gün → oda tipi → [oda, ooo, oos]
        $raw = ['room_beds' => [], 'ooo_beds' => []];
        foreach (['room_beds' => $beds, 'ooo_beds' => $ooo] as $entity => $rows) {
            foreach ($rows as $row) {
                $d = $day($row);
                if ($d === null) {
                    continue;
                }
                $raw[$entity][$d][] = $row;
                $t = $type($row);
                if ($t === null || $d >= $before) {
                    continue;
                }
                $plan[$d][(int) $t->id] ??= ['rooms' => null, 'ooo' => 0, 'oos' => 0];
                if ($entity === 'room_beds') {
                    $plan[$d][(int) $t->id]['rooms'] = (int) (FidelioImporter::number(self::v($row, 'NOOFROOMS')) ?? 0);
                } else {
                    $plan[$d][(int) $t->id]['ooo'] = (int) (FidelioImporter::number(self::v($row, 'OOOROOMS')) ?? 0);
                    $plan[$d][(int) $t->id]['oos'] = (int) (FidelioImporter::number(self::v($row, 'OOSROOMS')) ?? 0);
                }
            }
        }
        DB::transaction(function () use ($propertyId, $plan, $raw, $type, $before, &$stats) {
            foreach ($plan as $d => $perType) {
                $have = DB::table('pms_inventory_daily')->where('property_id', $propertyId)->where('date', $d)->pluck('room_type_id')->map(fn ($v) => (int) $v)->flip();
                foreach ($perType as $typeId => $v) {
                    if (isset($have[$typeId]) || $v['rooms'] === null) {   // RS PMS'in satırı (ya da oda sayısı gelmeyen tip) korunur
                        $stats['kept']++;

                        continue;
                    }
                    DB::table('pms_inventory_daily')->insert(['property_id' => $propertyId, 'room_type_id' => $typeId, 'date' => $d,
                        'physical_rooms' => max(0, $v['rooms']), 'out_of_order' => max(0, $v['ooo']), 'out_of_service' => max(0, $v['oos']),
                        'available' => $v['rooms'] - $v['ooo'], 'updated_at' => now()]);
                    $stats['written']++;
                }
            }
            $views = ['room_beds' => 'PRO_ISV_DAILY_ROOMBED_RMTYP', 'ooo_beds' => 'PRO_ISV_OOOROOMBEDS_ROOMTYPE'];
            foreach ($raw as $entity => $perDay) {
                foreach ($perDay as $d => $rows) {
                    $this->issues = [];
                    foreach ($rows as $row) {
                        $t = $type($row);
                        if ($t === null) {
                            $this->issues[] = ['ROOMTYPE_ID', 'unknown_code', (string) (self::v($row, 'ROOMTYPE_SHORTDESC') ?? self::v($row, 'ROOMTYPE_ID'))];
                            $stats['unknown_room_type']++;

                            continue;
                        }
                        // Yatak: RS PMS oda × oda tipinin yatağıyla hesaplar; Fidelio'nun yatak sayısı farklıysa raporlanır
                        $pairs = $entity === 'room_beds' ? ['NOOFBEDS' => 'NOOFROOMS'] : ['OOOBEDS' => 'OOOROOMS', 'OOSBEDS' => 'OOSROOMS'];
                        foreach ($pairs as $bedColumn => $roomColumn) {
                            $bedValue = self::v($row, $bedColumn);
                            if ($bedValue !== null && (int) FidelioImporter::number($bedValue) !== (int) (FidelioImporter::number(self::v($row, $roomColumn)) ?? 0) * (int) $t->beds) {
                                $this->issues[] = [$bedColumn, 'differs', $bedValue];
                            }
                        }
                    }
                    if ($d >= $before) {   // RS PMS'in kendi günü: yalnız ham kayıt (karşılaştırma için), envantere yazılmaz
                        $this->issues = [];
                    }
                    LegacyRawRecords::store($propertyId, $entity, $views[$entity], $d, $rows);
                    $this->gaps->record($propertyId, $entity, $views[$entity], $d, $rows,
                        array_fill_keys(['ROOMTYPE_ID', 'DDATE', 'HOTELSEGMENT', 'ROOMTYPE_SHORTDESC', 'NOOFROOMS', 'NOOFBEDS', 'OOOROOMS', 'OOSROOMS', 'OOOBEDS', 'OOSBEDS'], true),
                        false, $this->issues);
                }
            }
            $this->gaps->flush();
            $stats['days'] = count(array_unique(array_merge(array_keys($raw['room_beds']), array_keys($raw['ooo_beds']))));
        });

        return $stats;
    }

    /** Uzun değer kesilir ve veri farkına "kesildi" yazılır (sessiz kısaltma yok). */
    private function cut(string $table, string $column, string $value, string $source, int $default): string
    {
        $max = ColumnLengths::of($table)[$column] ?? $default;
        if (mb_strlen($value) <= $max) {
            return $value;
        }
        $this->issues[] = [$source, 'truncated', $value];

        return mb_substr($value, 0, $max);
    }

    private static function v(array $row, string $column): ?string
    {
        $v = isset($row[$column]) ? trim((string) $row[$column]) : '';

        return $v === '' || Str::upper($v) === 'NULL' ? null : $v;
    }
}
