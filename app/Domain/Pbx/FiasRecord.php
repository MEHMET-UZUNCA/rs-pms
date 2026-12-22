<?php

namespace App\Domain\Pbx;

/**
 * FIAS kaydı (Fidelio Interface Application Specification): STX + "GI|RN1102|GNYILMAZ|" + ETX.
 * Kayıt tipi iki harf; alanlar iki harfli kod + değer, "|" ile ayrılır. Santral, kapı kilidi, TV gibi arayüzlerin ortak dili.
 */
final class FiasRecord
{
    public const STX = "\x02";

    public const ETX = "\x03";

    /** @param array<string, string> $fields */
    public function __construct(public readonly string $type, public readonly array $fields = []) {}

    public function get(string $key, string $default = ''): string
    {
        return $this->fields[$key] ?? $default;
    }

    public function encode(): string
    {
        $body = $this->type.'|';
        foreach ($this->fields as $key => $value) {
            $body .= $key.str_replace(['|', self::STX, self::ETX], ' ', (string) $value).'|';
        }

        return self::STX.$body.self::ETX;
    }

    /** Çerçevesiz ya da çerçeveli tek kayıt. */
    public static function decode(string $raw): self
    {
        $body = trim($raw, self::STX.self::ETX."\r\n");
        // Denetim 12: santral UTF-8 göndermez (Türkçe karakterler Windows-1254); geçersiz bayt veritabanı eklemesini düşürmesin.
        // Denetim karakterleri atılır.
        if (! mb_check_encoding($body, 'UTF-8')) {
            $body = mb_convert_encoding($body, 'UTF-8', 'Windows-1254');
        }
        $body = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $body);
        $parts = explode('|', $body);
        $type = strtoupper(substr(array_shift($parts) ?? '', 0, 2));
        $fields = [];
        foreach ($parts as $part) {
            if (strlen($part) >= 2) {
                $fields[substr($part, 0, 2)] = substr($part, 2);
            }
        }

        return new self($type, $fields);
    }

    /** Okunur hali (log ve ekran için). */
    public function text(): string
    {
        return trim($this->encode(), self::STX.self::ETX);
    }
}
