<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Veritabanında otelin gerçek kaydı var mı (rezervasyon, folyo kaydı, fatura, profil, gece kapanışı). scripts/sifirla.sh sıfırlamadan önce
 * bunu sorar: kayıt varsa sayıları gösterir ve açık onay ister (docs/15 §15.14). Tanımlar (oda, oda tipi, departman kodu, rol, kullanıcı)
 * sayılmaz; seeder'ın yazdığı tanımlar her kurulumda vardır.
 *
 * Çıkış kodu: 0 = gerçek kayıt yok, 2 = var, 1 = veritabanına ulaşılamadı.
 */
class RealRecords extends Command
{
    protected $signature = 'pms:real-records';

    protected $description = 'Gerçek kayıt sayıları (sıfırlamadan önce): rezervasyon, folyo kaydı, fatura, profil, gece kapanışı';

    /** @var array<string, string> tablo => ad */
    public const TABLES = [
        'pms_reservations' => 'Rezervasyon',
        'pms_postings' => 'Folyo kaydı',
        'pms_invoices' => 'Fatura',
        'pms_ar_invoices' => 'Cari fatura',
        'pms_profiles' => 'Profil',
        'pms_night_audit_runs' => 'Gece kapanışı',
    ];

    public function handle(): int
    {
        try {
            $counts = self::counts();
        } catch (\Throwable $e) {
            $this->error('Veritabanına ulaşılamadı: '.$e->getMessage());

            return self::FAILURE;
        }
        foreach ($counts as $name => $count) {
            $this->line(mb_str_pad($name, 16).' '.number_format($count, 0, ',', '.'));
        }
        $total = array_sum($counts);
        $this->line($total > 0 ? "Gerçek kayıt VAR ({$total})." : 'Gerçek kayıt yok.');

        return $total > 0 ? 2 : self::SUCCESS;
    }

    /** @return array<string, int> ad => sayı (tablo yoksa 0: boş veritabanı) */
    public static function counts(): array
    {
        $counts = [];
        foreach (self::TABLES as $table => $name) {
            $counts[$name] = Schema::hasTable($table) ? (int) DB::table($table)->count() : 0;
        }

        return $counts;
    }
}
