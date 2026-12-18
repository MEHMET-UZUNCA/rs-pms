<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Düşük h: doğrulama iletisinde alan adı ham çıkmasın ("date zorunlu"). app/ içindeki her `validate([...])`, `validateWithBag('x', [...])`
 * ve `Validator::make($veri, [...])` çağrısında kurala yazılan her alanın etiketi ya çağrının üçüncü (öznitelik) dizisinde ya da
 * lang/{tr,en}/validation.php 'attributes' içinde (aynı anahtarla; `rooms.*` gibi yıldızlı biçim dahil) olmalı. Öznitelik dizisi
 * değişkense ya da kurallar değişkende kuruluyorsa çağrı atlanır. Web API (Api/V1) alan adlarını olduğu gibi döndürür, sayılmaz.
 * PHP belirteçleriyle aranır.
 */
class ValidationAttributeLabelsTest extends TestCase
{
    public function test_every_validated_field_has_a_label(): void
    {
        $root = dirname(__DIR__, 2);
        $labels = [];
        foreach (['tr', 'en'] as $lang) {
            $labels[$lang] = (include $root."/lang/$lang/validation.php")['attributes'];
        }
        $missing = [];
        $checked = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Api/')) {
                continue;
            }
            $tokens = array_values(array_filter(token_get_all((string) file_get_contents($file->getPathname())),
                fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
            foreach ($tokens as $i => $t) {
                if (! is_array($t) || $t[0] !== T_STRING || ($tokens[$i + 1] ?? null) !== '(') {
                    continue;
                }
                $make = $t[1] === 'make' && is_array($tokens[$i - 2] ?? null) && $tokens[$i - 2][1] === 'Validator';
                if (! $make && ! in_array($t[1], ['validate', 'validateWithBag'], true)) {
                    continue;
                }
                $args = $this->arguments($tokens, $i + 1);
                if ($make || $t[1] === 'validateWithBag') {
                    array_shift($args);
                }
                if (($args[0][0] ?? null) !== '[') {
                    continue;   // kurallar değişkende
                }
                $attributes = $args[2] ?? [];
                if ($attributes !== [] && $attributes[0] !== '[') {
                    continue;   // öznitelikler değişkende / yöntemde
                }
                $given = $this->keys($attributes);
                foreach ($this->keys($args[0]) as $field) {
                    $checked++;
                    foreach (['tr', 'en'] as $lang) {
                        if (! in_array($field, $given, true) && ! isset($labels[$lang][$field])) {
                            $missing[] = substr($file->getPathname(), strlen($root) + 1).':'.$t[2]." $field ($lang)";
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(500, $checked, 'Tarayıcı doğrulama çağrılarını bulamadı.');
        $this->assertSame([], $missing, "Etiketsiz doğrulama alanı: denetleyicideki öznitelik dizisine ya da lang/*/validation.php 'attributes' içine ekleyin.");
    }

    /** Düşük j: genel etiketler ekrandaki alan adları gibi büyük harfle başlar ve kısadır (açıklama cümlesi değil). */
    public function test_shared_labels_are_short_screen_style_names(): void
    {
        $root = dirname(__DIR__, 2);
        $bad = [];
        foreach (['tr', 'en'] as $lang) {
            foreach ((include $root."/lang/$lang/validation.php")['attributes'] as $field => $label) {
                if (mb_strlen($label) > 45 || mb_strtoupper(mb_substr($label, 0, 1)) !== mb_substr($label, 0, 1) || str_ends_with($label, '.')) {
                    $bad[] = "$lang $field: $label";
                }
            }
        }
        $this->assertSame([], $bad);
    }

    /** @return list<list<mixed>> çağrının argümanları (ilk düzey virgüllerden bölünmüş belirteçler) */
    private function arguments(array $tokens, int $open): array
    {
        $args = [];
        $current = [];
        $depth = 0;
        for ($j = $open, $n = count($tokens); $j < $n; $j++) {
            $tk = $tokens[$j];
            $opens = in_array($tk, ['(', '[', '{'], true) || (is_array($tk) && in_array($tk[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true));
            if ($opens && ++$depth === 1) {
                continue;
            }
            if (in_array($tk, [')', ']', '}'], true) && --$depth === 0) {
                $args[] = $current;
                break;
            }
            if ($depth === 1 && $tk === ',') {
                $args[] = $current;
                $current = [];

                continue;
            }
            $current[] = $tk;
        }

        return $args;
    }

    /** @return list<string> dizi değişmezinin ilk düzey metin anahtarları */
    private function keys(array $tokens): array
    {
        $keys = [];
        $depth = 0;
        foreach ($tokens as $k => $tk) {
            if (in_array($tk, ['(', '['], true)) {
                $depth++;
            } elseif (in_array($tk, [')', ']'], true)) {
                $depth--;
            } elseif ($depth === 1 && is_array($tk) && $tk[0] === T_CONSTANT_ENCAPSED_STRING && is_array($tokens[$k + 1] ?? null) && $tokens[$k + 1][0] === T_DOUBLE_ARROW) {
                $keys[] = trim($tk[1], '\'"');
            }
        }

        return $keys;
    }
}
