<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * LIKE araması için kullanıcı girdisini kaçırır: %, _ ve kaçış karakteri jokere dönüşmez.
 * Kaçış karakteri "!" — SQLite'ta varsayılan kaçış yok, MariaDB'de ters bölü dize kaçışıyla karışır; "!" ikisinde aynı çalışır.
 * Ters bölü bu kaçışla düz karakterdir.
 */
final class Like
{
    public const ESCAPE = '!';

    public static function escape(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    /** column LIKE 'term%' (başından eşleşme) — sütun adı koddan gelir, kullanıcıdan değil. */
    public static function prefix(Builder $query, string $column, string $term, string $boolean = 'and'): Builder
    {
        return $query->whereRaw($query->getGrammar()->wrap($column)." LIKE ? ESCAPE '".self::ESCAPE."'", [self::escape($term).'%'], $boolean);
    }

    /** column LIKE '%term%' (içinde geçen) */
    public static function contains(Builder $query, string $column, string $term, string $boolean = 'and'): Builder
    {
        return $query->whereRaw($query->getGrammar()->wrap($column)." LIKE ? ESCAPE '".self::ESCAPE."'", ['%'.self::escape($term).'%'], $boolean);
    }
}
