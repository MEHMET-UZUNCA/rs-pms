<?php

namespace App\Support\Database;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * Kilit beklemesi aşımı (1205) ve kilitlenme (1213, SQLSTATE 40001): kaydın hatası değil, anlık çakışma. Aktarım bunları kayıt hatası
 * saymaz; parti geri alınır ve yeniden denenir (docs/06 §6.6).
 */
final class LockConflict
{
    public static function is(Throwable $e): bool
    {
        for ($x = $e; $x; $x = $x->getPrevious()) {
            $info = $x instanceof QueryException || $x instanceof \PDOException ? ($x->errorInfo ?? null) : null;
            if (is_array($info) && (in_array((int) ($info[1] ?? 0), [1205, 1213], true) || ($info[0] ?? null) === '40001')) {
                return true;
            }
            if (preg_match('/Deadlock found|Lock wait timeout exceeded|SQLSTATE\[40001\]/', $x->getMessage())) {
                return true;
            }
        }

        return false;
    }

    /** Kayıt döngüsündeki yakalamada: çakışmaysa yukarı fırlat (parti geri alınsın), değilse dön (kayıt hatası say). */
    public static function rethrow(Throwable $e): void
    {
        if (self::is($e)) {
            throw $e;
        }
    }
}
