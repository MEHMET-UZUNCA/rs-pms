<?php

namespace App\Support\Audit;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * İz bırakarak silme: satırlar (ve verilen alt satırları) silinmeden önce bütün kolonlarıyla değişiklik kaydının eski değerlerine yazılır.
 * Okuma, iz ve silme tek işlemdedir; iz yazılamazsa silme de geri alınır (Audit::record'dan farkı budur). Parola, kart ve anahtar
 * kolonları (Audit::SECRET) yazılmaz. Sorgular tek tablodan ve verilen sırayla silinir: önce alt satırlar, en son kaydın kendisi.
 */
class DeletedRows
{
    /** Eski değerleri silinen verinin kendisi olan işlemler: saklama süresi dolunca da silinmez (except). */
    private const ACTIONS = ['deleted', 'row_deleted', 'merged', 'negotiated_rate_removed', 'companion_removed', 'attachment_deleted', 'day_type_deleted'];

    /**
     * Var olan bir kaydın alt satırlarını siler (ör. rezervasyonun notu): {"tablo": [satır, …]}, işlem row_deleted.
     *
     * @return int son sorguda silinen satır sayısı
     */
    public static function of(string $type, int $id, ?int $propertyId, Builder ...$queries): int
    {
        return DB::transaction(function () use ($type, $id, $propertyId, $queries) {
            if ($rows = self::snapshot(...$queries)) {
                Audit::recordOrFail($type, $id, 'row_deleted', $rows, null, null, $propertyId);
            }

            return self::delete($queries);
        });
    }

    /**
     * Kaydın kendisini alt satırlarıyla siler: kaydın kolonları düz, alt satırlar {"tablo": [satır, …]}, işlem deleted. Dizi verilen
     * parça (ör. bağı kopacak kayıtların no'ları) eski değerlere olduğu gibi eklenir.
     *
     * @param  Builder|array<string, mixed>  ...$parts  son parça kaydın kendi sorgusu
     */
    public static function record(string $type, int $id, ?int $propertyId, Builder|array ...$parts): int
    {
        return DB::transaction(function () use ($type, $id, $propertyId, $parts) {
            $queries = array_values(array_filter($parts, fn ($p) => $p instanceof Builder));
            $extra = array_filter(array_merge([], ...array_filter($parts, 'is_array')));
            $own = $queries[count($queries) - 1];
            $row = self::snapshot($own)[$own->from][0] ?? null;
            if ($row === null) {
                return 0;
            }
            Audit::recordOrFail($type, $id, 'deleted', $row + self::snapshot(...array_slice($queries, 0, -1)) + $extra, null, null, $propertyId);

            return self::delete($queries);
        });
    }

    /** @return array<string, list<array<string, mixed>>> tablo => satırlar (kilitlenerek okunur); satırı olmayan tablo yok */
    public static function snapshot(Builder ...$queries): array
    {
        $out = [];
        foreach ($queries as $q) {
            foreach ((clone $q)->lockForUpdate()->get() as $row) {
                $out[$q->from][] = self::safe((array) $row);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function safe(array $row): array
    {
        return array_diff_key($row, array_flip(Audit::SECRET));
    }

    /**
     * Değişiklik kaydı sorgusundan, silinen satırın verisini taşıyan kayıtları çıkarır: eski kayıt temizliği (DailyHousekeeping) onları
     * silmez, çünkü verinin tek kopyasıdır. Silme işlemleri adıyla; toplu yazımda ezilen satırlar (snapshot: "pms_…": [{…}]) içeriğiyle tanınır.
     */
    public static function except(Builder $logs): Builder
    {
        return $logs->whereNotIn('action', self::ACTIONS)
            ->where(fn ($q) => $q->whereNull('old_values')->orWhere(fn ($w) => $w->where('old_values', 'not like', '%"pms_%":[{%')->where('old_values', 'not like', '%"pms_%": [{%')));
    }

    /** @param  list<Builder>  $queries */
    private static function delete(array $queries): int
    {
        $n = 0;
        foreach ($queries as $q) {
            $n = $q->delete();
        }

        return $n;
    }
}
