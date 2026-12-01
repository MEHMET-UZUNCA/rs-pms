<?php

namespace App\Domain\Pos\Simphony;

/**
 * IFC8 arayüz logunun (RTF) satırlarını çözer: "\par [MM.DD/HH:MM:SS]#a/b <= <PostRequest .../>" gibi satırlardan XML mesajları.
 * Simphony → Fidelio yönünde PostRequest (kayıt isteği), Fidelio → Simphony yönünde PostAnswer (OK / NG), ardından GuestCheckdetail (fiş).
 * RTF kaçışları çözülür: \uN? → karakter (fiş satır ayracı U+25D9 → satır sonu), \'xx → Windows-1254 karakteri.
 */
class Ifc8LogReader
{
    public const LINE_BREAK = "\u{25D9}";   // \u9689? (onluk) = ◙

    /**
     * @return list<array{type: string, attrs: array<string, string>, stamp: string}>
     */
    public function parse(string $rtf): array
    {
        $events = [];
        foreach (preg_split('/\R/', $rtf) as $line) {
            if (! str_contains($line, '<PostRequest') && ! str_contains($line, '<PostAnswer') && ! str_contains($line, '<GuestCheckdetail')) {
                continue;
            }
            $text = $this->decode($line);
            if (! preg_match('/\[(\d\d\.\d\d\/\d\d:\d\d:\d\d)\][^<]*(?:<[=-]\s*)?<(PostRequest|PostAnswer|GuestCheckdetail)\b(.*?)\/?>\s*$/s', $text, $m)) {
                continue;
            }
            preg_match_all('/(\w+)="([^"]*)"/', $m[3], $pairs, PREG_SET_ORDER);
            $attrs = [];
            foreach ($pairs as [, $k, $v]) {
                $attrs[$k] = html_entity_decode($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
            unset($attrs['xmlns']);
            $events[] = ['type' => $m[2], 'attrs' => $attrs, 'stamp' => $m[1]];
        }

        return $events;
    }

    /** RTF kaçışlarını ve biçim komutlarını temizler. */
    public function decode(string $line): string
    {
        $line = preg_replace_callback('/\\\\u(-?\d+)\??/', fn ($m) => mb_chr(((int) $m[1]) < 0 ? 65536 + (int) $m[1] : (int) $m[1], 'UTF-8'), $line);
        $line = preg_replace_callback("/\\\\'([0-9a-fA-F]{2})/", fn ($m) => mb_convert_encoding(chr(hexdec($m[1])), 'UTF-8', 'Windows-1254'), $line);
        $line = preg_replace('/\\\\[a-z]+-?\d* ?/', '', $line);

        return str_replace(['\\{', '\\}', '\\\\'], ['{', '}', '\\'], $line);
    }

    /** Fiş metni: satır ayracı → satır sonu, sağ boşluklar kırpılır. */
    public static function receipt(string $clearText): string
    {
        return trim(implode(PHP_EOL, array_map('rtrim', explode(self::LINE_BREAK, $clearText))), "\r\n");
    }
}
