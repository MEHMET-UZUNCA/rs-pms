<?php

namespace App\Domain\Migration;

use App\Support\Audit\Audit;
use App\Support\Database\ColumnLengths;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fidelio'dan gelen ama RS PMS'te olmayan kodlar (pms_legacy_missing_codes). Aktarım görülenleri yazar (record); Geçiş Merkezi
 * açılmamışları listeler (pending) ve fiyat / kaynak / pazar / VIP kodunu "Tanımı aç" ile açar (open / openAll). Oda tipi, kanal, para
 * birimi … listelenir ama elle tanımlanır (oda tipi kapasite, oda, fiyat ister; para birimi kur kuralı ister).
 *
 * Varsayılan (Suite8): açılan tanımın adı Fidelio açıklaması (yoksa kod); "Fidelio'dan açıldı" işareti (legacy_opened_at), legacy_id = kod,
 * denetim izi. Açılan fiyat kodu yeni satışa kapalı (pasif, herkese açık değil) ve fiyatsızdır: rezervasyonun gece tutarı Fidelio'dan gelir,
 * fiyat motoru o geceleri yeniden hesaplamaz (gece "eski PMS fiyatı" olarak yazılır, FidelioImporter).
 */
final class LegacyMissingCodes
{
    /** Açılabilen türler → tanım tablosu */
    public const OPENABLE = ['rate_codes' => 'pms_rate_codes', 'source_codes' => 'pms_source_codes', 'market_segments' => 'pms_market_segments',
        'vip_levels' => 'pms_vip_levels'];

    /** Listelenen türler → RS PMS tablosu (var mı denetimi); açılamayanlar elle tanımlanır */
    public const TABLES = self::OPENABLE + ['room_types' => 'pms_room_types', 'channel_codes' => 'pms_channel_codes',
        'reservation_types' => 'pms_reservation_types', 'currencies' => 'pms_currencies'];

    /** Fidelio oda geliri departman kodu: açılan fiyat kodunun oda geliri kodu (FidelioRateImporter ile aynı) */
    public const ROOM_REVENUE_CODE = '100';

    /**
     * Rezervasyonu durdurmayan türler: VIP ve kanal alanı boş kalır (kod açılınca / tanımlanınca LegacyCodeBackfill önceden aktarılmış
     * kayıtlara yazar), rezervasyon tipi yoksa varsayılan tip. Öteki türler (oda tipi, fiyat, pazar, kaynak, para birimi) rezervasyonu aktarmaz.
     */
    public const OPTIONAL = ['vip_levels', 'channel_codes', 'reservation_types'];

    /**
     * Aktarımın gördüğü eksik kodlar: tür → kod → [count, desc, currency]. Bilinmeyen tür yazılmaz (ülke / dil profil raporunda).
     *
     * Kod, eslesme.json çevirisinden sonra RS PMS'te aranan koddur; çevrilmişse Fidelio kodu source_code'da (ekranda "AAA → BBB").
     *
     * @param  array<string, array<string, array{count: int, desc?: ?string, currency?: ?string, source?: ?string}>>  $seen
     */
    public static function record(int $propertyId, array $seen, string $system = FidelioImporter::SYSTEM): void
    {
        $now = now();
        foreach (array_intersect_key($seen, self::TABLES) as $kind => $codes) {
            foreach ($codes as $code => $info) {
                $code = mb_substr(trim((string) $code), 0, 50);
                if ($code === '') {
                    continue;
                }
                $source = isset($info['source']) && trim((string) $info['source']) !== '' ? mb_substr(trim((string) $info['source']), 0, 50) : null;
                $desc = isset($info['desc']) && trim((string) $info['desc']) !== '' ? mb_substr(trim((string) $info['desc']), 0, 120) : null;
                $key = ['property_id' => $propertyId, 'legacy_system' => $system, 'kind' => $kind, 'code' => $code];
                $row = DB::table('pms_legacy_missing_codes')->where($key)->first(['id', 'description', 'currency_code', 'source_code']);
                if ($row) {
                    DB::table('pms_legacy_missing_codes')->where('id', $row->id)->update(['occurrences' => DB::raw('occurrences + '.max(1, (int) $info['count'])),
                        'description' => $row->description ?? $desc, 'currency_code' => $row->currency_code ?? ($info['currency'] ?? null),
                        'source_code' => $source ?? $row->source_code, 'last_seen_at' => $now, 'updated_at' => $now]);
                } else {
                    DB::table('pms_legacy_missing_codes')->insertOrIgnore($key + ['description' => $desc, 'currency_code' => $info['currency'] ?? null, 'source_code' => $source,
                        'occurrences' => max(1, (int) $info['count']), 'first_seen_at' => $now, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }

    /**
     * Hâlâ RS PMS'te olmayan kodlar (açılmış ya da elle tanımlanmış olanlar düşer), türe ve görülme sayısına göre.
     *
     * @return Collection<int, object>
     */
    public static function pending(int $propertyId, string $system = FidelioImporter::SYSTEM): Collection
    {
        $rows = DB::table('pms_legacy_missing_codes')->where('property_id', $propertyId)->where('legacy_system', $system)
            ->whereIn('kind', array_keys(self::TABLES))->orderBy('kind')->orderByDesc('occurrences')->orderBy('code')->get();
        $existing = [];

        return $rows->filter(function ($r) use ($propertyId, &$existing) {
            $existing[$r->kind] ??= self::codes($r->kind, $propertyId);

            return ! isset($existing[$r->kind][Str::upper($r->code)]);
        })->map(function ($r) {
            // Fidelio kod genişliği belgede yok; RS PMS kodundan uzun kod kırpılmaz, açılmaz (yanlış koda bağlanırdı): eslesme.json ile
            // kısa bir koda çevrilir (docs/06). Satır kodu tam tutar (50 karakter).
            $r->max_length = ColumnLengths::of(self::TABLES[$r->kind])['code'] ?? null;
            $r->too_long = $r->max_length !== null && mb_strlen((string) $r->code) > $r->max_length;
            $r->openable = isset(self::OPENABLE[$r->kind]) && ! $r->too_long;
            $r->label = FidelioImporter::mappedLabel((string) $r->code, $r->source_code ?? null);   // "AAA → BBB" (Fidelio → RS PMS)

            return $r;
        })->values();
    }

    /** @return array<string, true> türün RS PMS'teki kodları (büyük harf; silinmiş tanım da var sayılır, aynı kod yeniden açılmaz) */
    private static function codes(string $kind, int $propertyId): array
    {
        $q = DB::table(self::TABLES[$kind]);
        if ($kind !== 'currencies') {
            $q->where('property_id', $propertyId);
        }

        return array_fill_keys($q->pluck('code')->map(fn ($c) => Str::upper((string) $c))->all(), true);
    }

    /** Tek kodu açar; açılan tanımın id'si. Zaten varsa (bu arada elle açıldıysa) var olanın id'si, yeni satır açılmaz. */
    public static function open(int $propertyId, int $id, ?int $userId): int
    {
        return DB::transaction(function () use ($propertyId, $id, $userId) {
            $m = DB::table('pms_legacy_missing_codes')->where('property_id', $propertyId)->where('id', $id)->lockForUpdate()->first();
            if (! $m || ! isset(self::OPENABLE[$m->kind])) {
                throw new \InvalidArgumentException(__('pms.migration.missing.not_openable'));
            }
            $table = self::OPENABLE[$m->kind];
            $found = DB::table($table)->where('property_id', $propertyId)->whereRaw('UPPER(code) = ?', [Str::upper($m->code)])->value('id');
            if ($found) {
                return (int) $found;
            }
            $max = ColumnLengths::of($table)['code'] ?? null;
            if ($max !== null && mb_strlen($m->code) > $max) {
                throw new \InvalidArgumentException(__('pms.migration.missing.too_long', ['code' => $m->code, 'max' => $max]));
            }
            $name = mb_substr($m->description ?: $m->code, 0, ColumnLengths::of($table)['name'] ?? 100);
            $values = ['property_id' => $propertyId, 'code' => $m->code, 'name' => $name, 'is_active' => true, 'legacy_id' => $m->source_code ?: $m->code,
                'legacy_opened_at' => now(), 'created_at' => now(), 'updated_at' => now()];
            if ($table === 'pms_rate_codes') {
                $room = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', self::ROOM_REVENUE_CODE)->value('id');
                if (! $room) {
                    throw new \InvalidArgumentException(__('pms.migration.missing.no_room_code', ['code' => self::ROOM_REVENUE_CODE]));
                }
                $base = (string) DB::table('pms_properties')->where('id', $propertyId)->value('base_currency');
                $currency = $m->currency_code && DB::table('pms_currencies')->where('code', $m->currency_code)->exists() ? $m->currency_code : $base;
                // Yeni satışa kapalı (pasif, herkese açık değil), fiyatsız (tutar satırı yok): yalnız aktarılan rezervasyonlar taşır
                $values = array_merge($values, ['is_active' => false, 'is_public' => false, 'currency_code' => $currency, 'room_transaction_code_id' => $room,
                    'description' => __('pms.migration.missing.rate_note')]);
            }
            $newId = (int) DB::table($table)->insertGetId($values);
            DB::table('pms_legacy_missing_codes')->where('id', $m->id)->update(['opened_at' => now(), 'opened_by' => $userId, 'opened_record_id' => $newId, 'updated_at' => now()]);
            Audit::record(Str::singular(Str::after($table, 'pms_')), $newId, 'legacy_opened', null,
                array_intersect_key($values, array_flip(['code', 'name', 'is_active', 'currency_code'])), __('pms.migration.missing.audit', ['code' => $m->code]), $propertyId);

            return $newId;
        });
    }

    /** @return array{opened: list<string>, failed: array<string, string>} bütün açılabilen bekleyen kodlar */
    public static function openAll(int $propertyId, ?int $userId): array
    {
        $out = ['opened' => [], 'failed' => []];
        foreach (self::pending($propertyId)->where('openable', true) as $m) {
            try {
                self::open($propertyId, (int) $m->id, $userId);
                $out['opened'][] = $m->code;
            } catch (\InvalidArgumentException $e) {
                $out['failed'][$m->code] = $e->getMessage();
            }
        }

        return $out;
    }
}
