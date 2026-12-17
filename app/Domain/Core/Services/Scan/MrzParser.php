<?php

namespace App\Domain\Core\Services\Scan;

use Carbon\CarbonImmutable;

/**
 * ICAO 9303 makine okunur bölge (MRZ) çözümleyici: TD3 (pasaport, 2 × 44), TD2 (2 × 36) ve TD1 (kimlik kartı, 3 × 30). OCR metninde MRZ
 * satırları aranır; sayısal alanlardaki tipik OCR karışıklıkları (O→0, I→1 …) düzeltilir ve bütün kontrol haneleri (check digit) denetlenir.
 * Kontrol hanelerinden biri tutmazsa sonuç "valid = false" olur; tarama otomatik eşleştirilmez (yalnız elle).
 */
class MrzParser
{
    private const DIGIT_FIX = ['O' => '0', 'Q' => '0', 'D' => '0', 'U' => '0', 'I' => '1', 'L' => '1', 'Z' => '2', 'S' => '5', 'B' => '8', 'G' => '6', 'T' => '7'];

    /** @var array<string, array{0: int, 1: int}> biçim => [satır sayısı, satır uzunluğu] */
    private const FORMATS = ['TD3' => [2, 44], 'TD2' => [2, 36], 'TD1' => [3, 30]];

    /** HATA-98: ad satırının sırası (TD3 / TD2 1. satır, TD1 3. satır); kontrol hanesine girmez, OCR'da '<' dolgusu kısa çıkabilir. */
    private const NAME_LINE = ['TD3' => 0, 'TD2' => 0, 'TD1' => 2];

    /** Ad satırının en kısa hali (tür + ülke + en az birkaç harf). */
    private const NAME_MIN = 10;

    /**
     * OCR metninden MRZ; bulunamazsa null. Birden çok aday varsa kontrol haneleri tutan ilk aday.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $text): ?array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = strtoupper(str_replace(['«', '‹', ' ', "\t"], ['<', '<', '', ''], $line));
            $line = preg_replace('/[^A-Z0-9<]/', '', $line) ?? '';
            if (strlen($line) >= self::NAME_MIN && str_contains($line, '<')) {
                $lines[] = $line;
            }
        }
        $best = null;
        foreach (self::FORMATS as $format => [$count, $length]) {
            for ($i = 0; $i + $count <= count($lines); $i++) {
                $chunk = array_slice($lines, $i, $count);
                // Satır sırasını diğer satırların uzunluğu (±2) ve kontrol haneleri belirler; ad satırına yalnız üst sınır uygulanır,
                // kısa ad satırı '<' ile doldurulur (HATA-98)
                $name = self::NAME_LINE[$format];
                if (collect($chunk)->contains(fn ($l, $k) => $k === $name ? strlen($l) > $length + 2 : abs(strlen($l) - $length) > 2)) {
                    continue;
                }
                $parsed = $this->parse($format, array_map(fn ($l) => substr(str_pad($l, $length, '<'), 0, $length), $chunk));
                if ($parsed && $parsed['valid']) {
                    return $parsed;
                }
                $best ??= $parsed;
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $l  MRZ satırları (tam uzunlukta)
     * @return array<string, mixed>|null
     */
    public function parse(string $format, array $l): ?array
    {
        if ($format === 'TD1') {
            $doc = substr($l[0], 5, 9);
            $f = [
                'type' => substr($l[0], 0, 2), 'issuer' => substr($l[0], 2, 3), 'number' => $doc, 'number_cd' => $this->digit($l[0][14]),
                'birth' => $this->digits(substr($l[1], 0, 6)), 'birth_cd' => $this->digit($l[1][6]), 'sex' => $l[1][7],
                'expiry' => $this->digits(substr($l[1], 8, 6)), 'expiry_cd' => $this->digit($l[1][14]), 'nationality' => substr($l[1], 15, 3),
                'names' => $l[2],
            ];
            $composite = substr($l[0], 5, 25).$f['birth'].$f['birth_cd'].$f['expiry'].$f['expiry_cd'].substr($l[1], 18, 11);
            $compositeCd = $this->digit($l[1][29]);
        } else {
            $len = $format === 'TD3' ? 44 : 36;
            $f = [
                'type' => substr($l[0], 0, 2), 'issuer' => substr($l[0], 2, 3), 'names' => substr($l[0], 5),
                'number' => substr($l[1], 0, 9), 'number_cd' => $this->digit($l[1][9]), 'nationality' => substr($l[1], 10, 3),
                'birth' => $this->digits(substr($l[1], 13, 6)), 'birth_cd' => $this->digit($l[1][19]), 'sex' => $l[1][20],
                'expiry' => $this->digits(substr($l[1], 21, 6)), 'expiry_cd' => $this->digit($l[1][27]),
            ];
            $optional = substr($l[1], 28, $len - 28 - ($format === 'TD3' ? 2 : 1));
            $checks = [];
            if ($format === 'TD3') {
                $optCd = $this->digit($l[1][42]);
                $checks['personal'] = trim($optional, '<') === '' && in_array($optCd, ['0', '<'], true) || $this->check($optional) === $optCd;
                $optional .= $optCd;
            }
            $composite = $f['number'].$f['number_cd'].$f['birth'].$f['birth_cd'].$f['expiry'].$f['expiry_cd'].$optional;
            $compositeCd = $this->digit($l[1][$len - 1]);
        }
        $checks = ($checks ?? []) + [
            'number' => $this->check($f['number']) === $f['number_cd'],
            'birth' => $this->check($f['birth']) === $f['birth_cd'],
            'expiry' => $this->check($f['expiry']) === $f['expiry_cd'],
            'composite' => $this->check($composite) === $compositeCd,
        ];
        [$last, $first] = array_pad(explode('<<', trim($f['names'], '<'), 2), 2, '');
        // HATA-98: dolgu içindeki OCR çöpü ("ANNA<<KK", "SMITH<<<<<<KK") atılır: verilen adlar '<<' içermez; soyaddan sonra 3+ '<' varsa
        // ardından gelen dolgudur
        $first = str_starts_with($first, '<') ? '' : explode('<<', $first, 2)[0];

        return [
            'format' => $format,
            'document_type' => str_starts_with($f['type'], 'P') ? 'passport' : 'id_card',
            'document_number' => rtrim($f['number'], '<'),
            'issuing_country' => str_replace('<', '', $f['issuer']),
            'nationality' => str_replace('<', '', $f['nationality']),
            'last_name' => trim(str_replace('<', ' ', $last)),
            'first_name' => trim(preg_replace('/\s+/', ' ', str_replace('<', ' ', $first)) ?? ''),
            'birth_date' => $this->date($f['birth'], false),
            'expiry_date' => $this->date($f['expiry'], true),
            'sex' => in_array($f['sex'], ['M', 'F'], true) ? $f['sex'] : null,
            'checks' => $checks,
            'valid' => ! in_array(false, $checks, true),
            'raw' => implode("\n", $l),
        ];
    }

    /** ICAO 9303 kontrol hanesi (ağırlıklar 7, 3, 1; '<' = 0, A = 10 … Z = 35). */
    public function check(string $value): string
    {
        $sum = 0;
        foreach (str_split($value) as $i => $c) {
            $v = match (true) {
                ctype_digit($c) => (int) $c,
                ctype_upper($c) => ord($c) - 55,
                default => 0,
            };
            $sum += $v * [7, 3, 1][$i % 3];
        }

        return (string) ($sum % 10);
    }

    private function digit(string $c): string
    {
        return self::DIGIT_FIX[$c] ?? $c;
    }

    private function digits(string $s): string
    {
        return strtr($s, self::DIGIT_FIX);
    }

    /** YYMMDD → Y-m-d. Doğum tarihi gelecekte olamaz (yüzyıl geri alınır); son geçerlilik 20xx. */
    private function date(string $yymmdd, bool $future): ?string
    {
        if (! preg_match('/^\d{6}$/', $yymmdd) || ! checkdate((int) substr($yymmdd, 2, 2), (int) substr($yymmdd, 4, 2), 2000 + (int) substr($yymmdd, 0, 2))) {
            return null;
        }
        $date = CarbonImmutable::createFromFormat('!ymd', $yymmdd);
        if (! $future && $date->isFuture()) {
            $date = $date->subYears(100);
        }

        return $date->toDateString();
    }
}
