<?php

namespace App\Domain\Migration\Daily;

use App\Domain\Migration\FidelioImporter;
use App\Domain\Migration\LegacyGapRecorder;
use Illuminate\Support\Facades\DB;

/**
 * Fidelio oda tipi (YCAT) ve oda sınıfı (YCAD) tanımları → pms_room_types / pms_room_classes (docs/06 §6.9). Eşleme legacy_id ile; boşsa kodla
 * bulunur ve legacy_id dolar. Otelin RS PMS'teki değeri ezilmez: fark Veri farkı raporuna yazılır. Oda tipi açılmaz (odası ve fiyatı olmayan
 * tip satış ekranlarına düşer); eksik oda sınıfı açılır. Sütunu olmayan kolonlar ham haliyle pms_legacy_extras'ta durur.
 */
class FidelioRoomTypeImport
{
    /** RS PMS sütunu → [Fidelio kolonu, tür] : yalnız karşılaştırılır */
    private const TYPE_COMPARED = ['code' => ['YCAT_SHORTDESC', 'text'], 'name' => ['YCAT_LONGDESC', 'text'], 'sort' => ['YCAT_DISPLORDER', 'int'], 'is_active' => ['YCAT_DISABLED', 'not'],
        'default_adults' => ['YCAT_DEFAULTNOOFPERSONS', 'int'], 'max_occupancy' => ['YCAT_MAXNOOFPERSONS', 'int'], 'beds' => ['YCAT_NORMALBEDS', 'int'],
        'max_extra_beds' => ['YCAT_SPACEFOREXTRABEDS', 'int'], 'is_pseudo' => ['YCAT_NOTINAVL', 'bool']];

    /** Yalnız Fidelio bilgisini taşıyan sütunlar (davranışa etkisi yok, ekranda değişmez): her okumada yazılır */
    private const TYPE_MIRRORED = ['min_persons' => ['YCAT_MINNOOFPERSONS', 'int'], 'not_sold_alone' => ['YCAT_DONTSELLALONE', 'bool'], 'is_suite' => ['YCAT_SUITE', 'bool']];

    private const CLASS_COMPARED = ['code' => ['YCAD_SHORTDESC', 'text'], 'name' => ['YCAD_LONGDESC', 'text'], 'sort' => ['YCAD_DISPLORDER', 'int']];

    /**
     * @param  list<array<string, mixed>>  $classes  YCAD
     * @param  list<array<string, mixed>>  $types  YCAT
     * @return list<array{code: string, name: string, matched: bool, differences: list<array{column: string, fidelio: string, rs: string}>}>
     */
    public function import(int $propertyId, array $classes, array $types): array
    {
        $gaps = new LegacyGapRecorder;
        foreach ($classes as $c) {
            $id = trim((string) $c['YCAD_ID']);
            $code = trim((string) ($c['YCAD_SHORTDESC'] ?? ''));
            $row = $this->match('pms_room_classes', $propertyId, $id, $code);
            if (! $row && $code !== '' && ! $this->taken('pms_room_classes', $propertyId, $code) && ! $this->value($c, 'YCAD_INACTIVE', 'bool')) {
                DB::table('pms_room_classes')->insert(['property_id' => $propertyId, 'code' => $code, 'name' => trim((string) ($c['YCAD_LONGDESC'] ?? '')) ?: $code,
                    'sort' => max(0, (int) $this->value($c, 'YCAD_DISPLORDER', 'int')), 'legacy_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
                $row = $this->match('pms_room_classes', $propertyId, $id, $code);
            }
            $diffs = $row ? $this->differences($row, $c, self::CLASS_COMPARED) : [];
            $gaps->record($propertyId, 'room_classes', 'YCAD', $id, [$c], $this->touched('YCAD_ID', self::CLASS_COMPARED) + ['YCAD_INACTIVE' => true], false,
                $row ? $this->issues($diffs) : [['YCAD_SHORTDESC', 'unknown_code', $code]]);
        }

        $report = [];
        foreach ($types as $t) {
            $id = trim((string) $t['YCAT_ID']);
            $code = trim((string) ($t['YCAT_SHORTDESC'] ?? ''));
            $row = $this->match('pms_room_types', $propertyId, $id, $code);
            if ($row) {
                $mirror = [];
                foreach (self::TYPE_MIRRORED as $column => [$f, $kind]) {
                    $mirror[$column] = $this->value($t, $f, $kind);
                }
                $changed = array_filter($mirror, fn ($v, $k) => $v !== ($row->$k === null ? null : (int) $row->$k), ARRAY_FILTER_USE_BOTH);
                if ($changed) {
                    DB::table('pms_room_types')->where('id', $row->id)->update($changed);
                }
            }
            $diffs = $row ? $this->differences($row, $t, self::TYPE_COMPARED) : [];
            $gaps->record($propertyId, 'room_types', 'YCAT', $id, [$t], $this->touched('YCAT_ID', self::TYPE_COMPARED + self::TYPE_MIRRORED), false,
                $row ? $this->issues($diffs) : [['YCAT_SHORTDESC', 'unknown_code', $code]]);
            $report[] = ['code' => $code, 'name' => trim((string) ($t['YCAT_LONGDESC'] ?? '')), 'matched' => (bool) $row, 'differences' => $diffs];
        }
        $gaps->flush();

        return $report;
    }

    /** legacy_id ile; yoksa legacy_id'si boş aynı kodlu kayıt (legacy_id dolar). */
    private function match(string $table, int $propertyId, string $id, string $code): ?object
    {
        $q = fn () => DB::table($table)->where('property_id', $propertyId)->whereNull('deleted_at');
        $row = $q()->where('legacy_id', $id)->first();
        if ($row || $code === '') {
            return $row;
        }
        $row = $q()->whereNull('legacy_id')->where('code', $code)->first();
        if ($row) {
            DB::table($table)->where('id', $row->id)->update(['legacy_id' => $id]);
        }

        return $row;
    }

    private function taken(string $table, int $propertyId, string $code): bool
    {
        return DB::table($table)->where('property_id', $propertyId)->where('code', $code)->exists();   // silinmiş kayıt da (tekil kod)
    }

    /** @param array<string, mixed> $r */
    private function value(array $r, string $column, string $kind): string|int|null
    {
        $v = trim((string) ($r[$column] ?? ''));
        if ($v === '') {
            return null;
        }
        if ($kind === 'text') {
            return $v;
        }
        $n = FidelioImporter::number($v);

        return $n === null ? null : ($kind === 'int' ? (int) round($n) : (int) (($n != 0.0) !== ($kind === 'not')));
    }

    /**
     * @param  array<string, mixed>  $f
     * @param  array<string, array{0: string, 1: string}>  $map
     * @return list<array{column: string, fidelio: string, rs: string}>
     */
    private function differences(object $row, array $f, array $map): array
    {
        $out = [];
        foreach ($map as $column => [$source, $kind]) {
            $v = $this->value($f, $source, $kind);
            if ($v !== null && ($kind === 'text' ? $v !== trim((string) $row->$column) : $v !== (int) $row->$column)) {
                $out[] = ['column' => $source, 'fidelio' => trim((string) $f[$source]), 'rs' => $column.' = '.$row->$column];
            }
        }

        return $out;
    }

    /** @param list<array{column: string, fidelio: string, rs: string}> $diffs @return list<array{0: string, 1: string, 2: string}> */
    private function issues(array $diffs): array
    {
        return array_map(fn ($d) => [$d['column'], 'kept_rs_pms', $d['fidelio']], $diffs);
    }

    /** @param array<string, array{0: string, 1: string}> $map @return array<string, true> */
    private function touched(string $id, array $map): array
    {
        return [$id => true] + array_fill_keys(array_column($map, 0), true);
    }
}
