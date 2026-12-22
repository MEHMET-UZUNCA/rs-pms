<?php

namespace App\Support;

use App\Domain\Migration\Center\MigrationNote;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Kişisel veri taşımayan hata metni (inceleme A4): aktarım hata kayıtlarına, isteklerin sonucuna, imlece ve günlüğe yazılır.
 *  - Sorgu istisnası: SQLSTATE, sürücü kodu, tablo ve kolon / anahtar adı; SQL ve bağlı değerler yazılmaz.
 *  - Diğerleri: ileti, tırnak içindeki değerler, e-posta ve uzun sayılar (TC, telefon, kart) "…" ile.
 *  - Metin UTF-8 değilse (Oracle / ODBC sürücüsü) Windows-1254'ten çevrilir; of() hiçbir zaman boş dönmez (boş = genel metin).
 */
final class SafeError
{
    public static function of(Throwable $e): string
    {
        if ($e instanceof NotedError) {   // HATA-146: anahtar + parametre saklanır, ekranın dilinde gösterilir
            return self::text($e->note());
        }
        $q = $e instanceof QueryException ? $e : ($e->getPrevious() instanceof QueryException ? $e->getPrevious() : null);
        if ($q === null) {
            $text = self::text($e->getMessage());

            return $text !== '' ? $text : self::unknown($e);
        }
        $info = $q->errorInfo ?? [];
        $state = (string) ($info[0] ?? $q->getCode());
        $driver = $info[1] ?? null;
        $table = preg_match('/^\s*(?:insert\s+(?:or\s+\w+\s+)?into|update|delete\s+from|replace\s+into|select\s.*?\sfrom)\s+[`"\[]?([\w.]+)/is', $q->getSql(), $m) ? $m[1] : null;
        $detail = self::values(self::utf8((string) ($info[2] ?? $q->getPrevious()?->getMessage() ?? '')));
        $column = preg_match("/(?:column|key|for key)\\s+['`\"]?([\\w.]+)['`\"]?/i", $detail, $c) ? $c[1] : null;

        return trim('SQLSTATE['.$state.']'.($driver !== null ? ' '.$driver : '').($table ? ' tablo '.$table : '').($column ? ' kolon '.$column : '')
            .' — '.self::text($detail));
    }

    private static function unknown(?Throwable $e = null): string
    {
        return MigrationNote::make('pms.fidelio_sync.unknown_error', ['type' => $e ? class_basename($e) : '?']);   // HATA-146: ekranın dilinde
    }

    private static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1254');
    }

    /** MariaDB'nin değeri kaçışsız tırnakladığı iletiler: değerde kesme işareti olabilir, son tırnağa (yarım kalmış metinde sona) dek gizlenir. */
    private static function values(string $text): string
    {
        return preg_replace(["/(Duplicate entry )'(?:.*'(?= for key)|.*)/isu", "/(value:? )'(?:.*'(?= for (?:column|function)| at row)|.*)/isu"], "$1'…'", $text) ?? '';
    }

    /** Var olan (eski) metin: SQL bölümü atılır, değerler gizlenir. */
    public static function text(string $message): string
    {
        if (trim($message) === '') {
            return '';
        }
        $message = self::utf8($message);
        // Çevrilebilir not (MigrationNote: @{"k":"pms.…","p":{…}}) olduğu gibi kalır: anahtar ve parametreleri kod / numara taşır
        $notes = [];
        $message = preg_replace_callback('/@\{"k":"pms\.[A-Za-z0-9_.]+","p":(?:\{[^{}]*\}|\[\])\}/u', function ($m) use (&$notes) {
            $notes[] = $m[0];

            return "\u{E000}".(count($notes) - 1)."\u{E000}";
        }, $message) ?? '';
        $message = preg_replace('/\s*\((?:Connection:|SQL:).*$/s', '', $message) ?? '';
        $message = preg_replace('/\bSQL:\s.*$/s', '', $message) ?? '';
        $message = self::values($message);
        $message = preg_replace([
            // Tırnağın içindeki kesme işareti (O'Brien, Ali'nin) kapanış değildir: ardından harf gelir
            "/'(?:[^'\\\\]|\\\\.|'(?=\p{L}))*'/u", '/"(?:[^"\\\\]|\\\\.)*"/u', '/“[^”]*”/u',
            '/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '/\b\d{9,}\b/', '/\+\d[\d ]{8,}\d/',
        ], ["'…'", '"…"', '“…”', '…@…', '…', '…'], $message) ?? '';

        $message = trim(preg_replace_callback('/\x{E000}(\d+)\x{E000}/u', fn ($m) => $notes[(int) $m[1]] ?? '', $message) ?? '');

        return $message !== '' ? $message : self::unknown();
    }
}
