<?php

namespace App\Console\Commands;

use App\Support\Health\SystemHealth;
use Illuminate\Console\Command;

/**
 * Canlı sistem sağlık denetimi (docs/15 §15.12). İzleme (cron / Zabbix / Nagios) çağırır; HATA varsa çıkış kodu 1, yalnız UYARI ise 0.
 * Denetimler App\Support\Health\SystemHealth'te (pms:golive-check de kullanır): servisler, gece kapanışı, disk, yedek, tarama klasörü.
 */
class HealthCheck extends Command
{
    protected $signature = 'pms:health {--json : Sonucu JSON yaz} {--min-free-gb=5 : Bu kadar GB altında boş disk HATA}';

    protected $description = 'Kuyruk / zamanlayıcı, arayüzler, gece kapanışı, disk, yedek ve tarama klasörünü denetle';

    public const LABELS = ['ok' => 'TAMAM', 'warn' => 'UYARI', 'fail' => 'HATA'];

    public function handle(SystemHealth $health): int
    {
        $results = $health->run((float) $this->option('min-free-gb'));
        $failed = collect($results)->contains('status', 'fail');
        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => ! $failed, 'checked_at' => now()->toIso8601String(), 'checks' => $results],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Denetim', 'Durum', 'Ayrıntı'], array_map(fn ($r) => [$r['check'], self::LABELS[$r['status']], $r['detail']], $results));
            $failed ? $this->error('Sağlık denetimi: HATA var.') : $this->info('Sağlık denetimi: sorun yok.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
