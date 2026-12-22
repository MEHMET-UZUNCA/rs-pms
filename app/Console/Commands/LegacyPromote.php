<?php

namespace App\Console\Commands;

use App\Domain\Core\Models\Property;
use App\Domain\Migration\FidelioCurrency;
use App\Domain\Migration\FidelioImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Veri farkı → alan (docs/06 §6.8): sonradan açılan alana, aktarımda saklanan ham Fidelio değerini taşır. Yalnız boş alanlar doldurulur
 * (RS PMS'te girilmiş değer ezilmez); yeniden çalıştırmak güvenli. Kimlik / bağ / denetim kolonlarına yazılmaz.
 */
class LegacyPromote extends Command
{
    protected $signature = 'pms:legacy-promote {--field= : RS PMS kolonu (ör. occupation)} {--from= : Fidelio kolonu (ör. PROFESSION)}
        {--entity=profiles : profiles | reservations} {--property=RCK} {--dry-run : Yalnız say}';

    protected $description = 'Veri farkında saklanan ham Fidelio değerini yeni açılan alana taşır (yalnız boş alanlar)';

    private const TABLES = ['profiles' => 'pms_profiles', 'reservations' => 'pms_reservations'];

    private const PROTECTED = ['id', 'property_id', 'created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'merged_into_id', 'merged_at',
        'legacy_system', 'legacy_id', 'legacy_global_id', 'status', 'type'];

    /**
     * Değeri kolona uydurur: tarih → Y-m-d, sayı → nokta ondalık. Uymuyorsa [değer, neden].
     *
     * @param  array<string, mixed>|null  $meta  Schema::getColumns satırı
     * @return array{0: string, 1: ?string}
     */
    public static function fit(string $value, ?array $meta): array
    {
        $type = strtolower((string) ($meta['type_name'] ?? ''));
        if (in_array($type, ['date', 'datetime', 'timestamp'], true)) {
            $date = $type === 'date' ? FidelioImporter::date($value) : FidelioImporter::dateTime($value);

            return $date !== null ? [$date, null] : [$value, 'tarih değil'];
        }
        if (preg_match('/int|numeric|decimal|double|float|real/', $type)) {
            $n = FidelioImporter::number($value);

            return $n !== null && (! str_contains($type, 'int') || floor($n) === $n) ? [(string) $n, null] : [$value, 'sayı değil'];
        }
        if (preg_match('/\((\d+)\)/', (string) ($meta['type'] ?? ''), $m) && mb_strlen($value) > (int) $m[1]) {
            return [$value, 'uzun ('.mb_strlen($value).' > '.$m[1].')'];
        }

        return [$value, null];
    }

    public function handle(): int
    {
        $entity = (string) $this->option('entity');
        $field = (string) $this->option('field');
        $from = strtoupper((string) $this->option('from'));
        $table = self::TABLES[$entity] ?? null;
        if (! $table || $field === '' || $from === '' || in_array($field, self::PROTECTED, true) || ! Schema::hasColumn($table, $field)) {
            $this->error(__('pms.fidelio_gaps.promote_invalid', ['table' => $table ?? $entity, 'field' => $field]));

            return self::FAILURE;
        }
        $property = Property::query()->where('code', $this->option('property'))->firstOrFail();
        $dry = (bool) $this->option('dry-run');
        $stats = ['seen' => 0, 'filled' => 0, 'kept' => 0, 'missing' => 0, 'invalid' => 0];
        $invalid = [];
        $meta = collect(Schema::getColumns($table))->firstWhere('name', $field);
        // Para birimi alanı: Fidelio kodu tek eşlemeyle çevrilir (TRL → TRY …); bilinmeyen kod tahmin edilmez, geçersiz satır olur
        $fx = str_ends_with($field, 'currency_code') || str_ends_with($field, '_currency') ? new FidelioCurrency : null;
        DB::table('pms_legacy_extras')->where('property_id', $property->id)->where('entity', $entity)->orderBy('id')
            ->chunkById(500, function ($extras) use ($table, $field, $from, $property, $dry, $meta, $fx, &$stats, &$invalid) {
                foreach ($extras as $x) {
                    $value = ((array) json_decode((string) $x->data, true))[$from] ?? null;
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $stats['seen']++;
                    $q = DB::table($table)->where('property_id', $property->id)->where('legacy_system', FidelioImporter::SYSTEM)
                        ->where(fn ($w) => $w->where('legacy_id', $x->legacy_id)->orWhere('legacy_id', 'like', $x->legacy_id.'-%'));   // çok odalı kardeşler
                    if (! (clone $q)->exists()) {
                        $stats['missing']++;

                        continue;
                    }
                    // Uzun ya da türü uymayan değer sayılır, listelenir, atlanır (sıkı MariaDB'de yarıda durmaz)
                    [$value, $why] = self::fit((string) $value, $meta);
                    if ($fx && $why === null) {
                        $code = $fx->code($value);
                        [$value, $why] = $code !== null ? [$code, null] : [$value, __('pms.migration.currency_unknown', ['code' => $value])];
                    }
                    $empty = (clone $q)->where(fn ($w) => $w->whereNull($field)->orWhere($field, ''));
                    try {
                        if ($why !== null) {
                            throw new \InvalidArgumentException($why);
                        }
                        $n = $dry ? (clone $empty)->count() : $empty->update([$field => $value]);
                        $stats[$n ? 'filled' : 'kept']++;
                    } catch (\Throwable $e) {
                        $stats['invalid']++;
                        $invalid[] = [$x->legacy_id, mb_strimwidth((string) $value, 0, 60, '…'), mb_strimwidth($e->getMessage(), 0, 120, '…')];
                    }
                }
            });
        $this->info(__('pms.fidelio_gaps.promote_done', $stats + ['field' => $field, 'from' => $from, 'dry' => $dry ? __('pms.fidelio_gaps.dry') : '']));
        if ($invalid) {
            $this->warn(__('pms.fidelio_gaps.promote_invalid_rows', ['count' => count($invalid)]));
            $this->table(['legacy_id', 'value', 'reason'], $invalid);
        }
        if (! $dry) {
            DB::table('pms_legacy_field_gaps')->where('property_id', $property->id)->where('entity', $entity)->where('column_name', $from)
                ->where('kind', 'unmapped')->update(['decision' => 'open']);
        }

        return self::SUCCESS;
    }
}
