<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Otel kararı (docs/27 §27.9 "Veriler şifresiz"): misafir ve profil verisi veritabanında düz durur. Şifreli kalanlar: kullanıcı şifre
 * özetleri, ODBC / SMTP / Logo / arayüz şifreleri, API anahtarları, APP_KEY ve kart saklama (maskeli, ReservationExtrasService).
 *
 * Göç (2026_12_27_150000) şifreli misafir kolonlarını yerinde çözer. Çözülemeyen satır (APP_KEY değişmiş) olduğu gibi kalır, sayılır ve
 * raporlanır (pms_settings "plain_data_report"); asla boşaltılmaz. Yarıda kesilirse yeniden çalıştırılabilir: düz değere dokunulmaz.
 * Okuyucular read() ile her iki biçimi okur (çözülemeyen satır boş döner, ekran "okunamadı" yerine boş gösterir).
 */
class PlainData
{
    /** tablo → kolon: şifresiz tutulan misafir / profil kolonları */
    public const COLUMNS = ['pms_profile_identities' => 'document_number', 'pms_scan_inbox' => 'mrz'];

    public const REPORT_KEY = 'plain_data_report';

    /** Laravel Crypt çıktısı mı (base64 JSON: iv, value, mac)? Düz belge numarası ve MRZ JSON'u buna benzemez. */
    public static function isEncrypted(?string $value): bool
    {
        if ($value === null || $value === '' || str_starts_with($value, '{') || ! preg_match('/^[A-Za-z0-9+\/=]{40,}$/', $value)) {
            return false;
        }
        $payload = json_decode((string) base64_decode($value, true), true);

        return is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac']);
    }

    /** Saklanan değeri düz okur: şifreli kalmış (göç çözemediyse) değer çözülmeye çalışılır, olmazsa boş. */
    public static function read(?string $value): string
    {
        if (! self::isEncrypted($value)) {
            return (string) $value;
        }

        return (string) rescue(fn () => Crypt::decryptString((string) $value), '', false);
    }

    /** Göçün çözemediği (anahtar değişmiş) değer: boş form değeriyle ezilmez / silinmez, ekranda "okunamadı" yazar. */
    public static function unreadable(?string $value): bool
    {
        return self::isEncrypted($value) && self::read($value) === '';
    }

    /**
     * Şifreli misafir kolonlarını yerinde çözer (true) ya da yeniden şifreler (false: göç geri alma). Yeniden çalıştırmak güvenli.
     *
     * @return array{converted: array<string, int>, undecryptable: array<string, list<int>>}
     */
    public static function convert(bool $toPlain = true): array
    {
        $report = ['converted' => [], 'undecryptable' => []];
        foreach (self::COLUMNS as $table => $column) {
            $report['converted'][$table] = 0;
            DB::table($table)->whereNotNull($column)->orderBy('id')->select(['id', $column])->chunkById(500, function ($rows) use ($table, $column, $toPlain, &$report) {
                foreach ($rows as $row) {
                    $value = (string) $row->{$column};
                    $encrypted = self::isEncrypted($value);
                    if ($toPlain && $encrypted) {
                        $plain = rescue(fn () => Crypt::decryptString($value), null, false);
                        if ($plain === null) {
                            $report['undecryptable'][$table][] = (int) $row->id;   // olduğu gibi kalır

                            continue;
                        }
                        DB::table($table)->where('id', $row->id)->update([$column => $plain]);
                        $report['converted'][$table]++;
                    } elseif (! $toPlain && ! $encrypted && $value !== '') {
                        DB::table($table)->where('id', $row->id)->update([$column => Crypt::encryptString($value)]);
                        $report['converted'][$table]++;
                    }
                }
            });
        }
        if ($toPlain) {
            DB::table('pms_settings')->whereNull('property_id')->where('key', self::REPORT_KEY)->delete();
            DB::table('pms_settings')->insert(['property_id' => null, 'key' => self::REPORT_KEY,
                'value' => json_encode($report + ['at' => now()->toDateTimeString()]), 'created_at' => now(), 'updated_at' => now()]);
            if ($report['undecryptable']) {
                Log::warning('Şifresiz veri göçü: çözülemeyen satırlar olduğu gibi bırakıldı', array_map('count', $report['undecryptable']));
            }
        }

        return $report;
    }
}
