<?php

namespace App\Console\Commands;

use App\Domain\Core\Services\Scan\ScanInboxSettings;
use App\Support\GlobalSettings;
use App\Support\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Canlıya geçiş öncesi denetim (docs/28 §28.1): .env / yapılandırma, yedek, sürekli çalışan işlemler (kalp atışı, Ayarlar → Servisler ile
 * aynı süreler), rota izin matrisi, kullanıcılar, arayüzler, Logo. HATA varsa çıkış kodu 1; UYARI geçişi durdurmaz ama bakılır.
 */
class GoLiveCheck extends Command
{
    protected $signature = 'pms:golive-check {--property= : Tesis kimliği (boşsa ilk tesis)}';

    protected $description = 'Canlıya geçiş denetimi: .env, yedek, servisler, izin matrisi, kullanıcılar, arayüzler';

    public const OK = 'OK';

    public const WARN = 'UYARI';

    public const FAIL = 'HATA';

    public function handle(): int
    {
        $propertyId = (int) ($this->option('property') ?: DB::table('pms_properties')->orderBy('id')->value('id'));
        $rows = self::checks($propertyId);
        $this->table(['Durum', 'Denetim', 'Ayrıntı'], array_map(fn ($r) => [$r['status'], $r['check'], $r['detail']], $rows));
        $fails = count(array_filter($rows, fn ($r) => $r['status'] === self::FAIL));
        $warns = count(array_filter($rows, fn ($r) => $r['status'] === self::WARN));
        $fails ? $this->error("{$fails} hata, {$warns} uyarı — canlıya geçmeden düzeltin (docs/28).") : $this->info("Hata yok, {$warns} uyarı.");

        return $fails ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<array{status: string, check: string, detail: string}> */
    public static function checks(int $propertyId): array
    {
        $rows = [];
        $add = function (string $check, ?bool $ok, string $detail, bool $warnOnly = false) use (&$rows) {
            $rows[] = ['status' => $ok ? self::OK : ($warnOnly ? self::WARN : self::FAIL), 'check' => $check, 'detail' => $detail];
        };

        // .env / yapılandırma (docs/15 §15.2, §15.8)
        $add('APP_ENV', app()->environment('production'), (string) config('app.env'));
        $add('APP_DEBUG', ! config('app.debug'), config('app.debug') ? 'true — hata ekranları dosya yolu ve sorgu gösterir' : 'false');
        $add('APP_KEY', (string) config('app.key') !== '', config('app.key') ? 'var' : 'yok — php artisan key:generate (yalnız ilk kurulumda!)');
        $https = str_starts_with((string) config('app.url'), 'https://');
        $add('APP_URL https', $https, (string) config('app.url'));
        $add('Oturum çerezi Secure', (bool) config('session.secure'), config('session.secure') ? 'açık' : 'kapalı (SESSION_SECURE_COOKIE)');
        $add('CSP', (bool) config('security.csp_enforce'), config('security.csp_enforce') ? 'uygulanıyor' : 'yalnız rapor (Report-Only); log temizse CSP_ENFORCE=true (docs/27 §27.7)', true);
        $mailer = (string) config('mail.default');
        $add('E-posta (MAIL_MAILER)', ! in_array($mailer, ['log', 'array'], true), $mailer.(in_array($mailer, ['log', 'array'], true) ? ' — onay mektupları gönderilmez' : ''));
        $cache = (string) config('cache.stores.'.config('cache.default').'.driver', config('cache.default'));
        $shared = ! in_array($cache, ['array', 'null'], true);   // Geçiş Merkezi ön koşuluyla aynı
        $add('Ortak önbellek', $shared, $cache.($shared ? '' : ' — giriş sınırı / kilit için redis ya da database'));
        $queue = (string) config('queue.default');
        $add('Kuyruk', $queue !== 'sync', $queue, true);

        // Yedek (docs/15 §15.6)
        $dir = rtrim((string) config('backup.path'), '/');
        $files = glob($dir.'/rs-pms_*') ?: [];
        $latest = $files ? max(array_map('filemtime', $files)) : null;
        $add('Son yedek (26 saat)', $latest !== null && $latest >= now()->subHours(26)->getTimestamp(),
            $latest ? $dir.' · '.date('d.m.Y H:i', $latest) : $dir.' — yedek yok (php artisan pms:backup)');
        $copy = (string) config('backup.copy_path');
        $add('Yedeğin ikinci kopyası', $copy !== '' && is_dir($copy) && is_writable($copy), $copy !== '' ? $copy : 'BACKUP_COPY_PATH boş');

        // Sürekli çalışan işlemler — Ayarlar → Servisler ile aynı kalp atışı süreleri
        $beat = function (string $key, string $label, int $minutes) use ($add) {
            $last = Heartbeat::last($key);
            $add($label, $last && $last->gt(now()->subMinutes($minutes)), $last ? 'son: '.$last->format('d.m.Y H:i') : 'hiç çalışmadı');
        };
        $beat('scheduler', 'Zamanlayıcı (cron)', 3);
        $beat('queue', 'Kuyruk işçisi', 12);
        if (DB::table('pms_pos_interfaces')->where('system', 'simphony')->where('is_active', true)->exists()) {
            $beat('simphony', 'Simphony', 2);
        } else {
            $add('Simphony', false, 'etkin Simphony arayüzü yok (docs/04)');
        }
        foreach (['pbx' => 'Santral (FIAS)', 'tv' => 'TV (FIAS)'] as $kind => $label) {
            DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->where('kind', $kind)->where('is_active', true)->exists()
                ? $beat('interface-'.$kind, $label, 2) : $add($label, false, 'etkin arayüz yok (docs/16)', true);
        }
        $scan = ScanInboxSettings::get($propertyId);
        $scanError = ScanInboxSettings::pathError($propertyId);
        $add('Kimlik tarama klasörü', $scan['enabled'] && ! $scanError, ! $scan['enabled'] ? 'kapalı (docs/23)' : ($scanError ?: (string) $scan['inbox_path']), true);

        // Yetki ve kullanıcılar (docs/27)
        $open = array_filter(RoutePermissions::rows(), fn ($r) => $r['guard'] === '');
        $add('Rota izin matrisi', $open === [], $open ? count($open).' rotada yetki denetimi yok (pms:route-permissions)' : 'bütün rotalarda yetki denetimi var');
        $users = DB::table('pms_users as u')->join('pms_user_properties as up', 'up.user_id', '=', 'u.id')->where('up.property_id', $propertyId)->where('u.is_active', true);
        $count = (clone $users)->distinct()->count('u.id');
        $add('Etkin kullanıcılar', $count > 1, "{$count} kullanıcı (pms:import-users, Ayarlar → Kullanıcılar)");
        $pending = (clone $users)->where('u.must_change_password', true)->distinct()->count('u.id');
        $add('İlk şifre değişikliği', $pending === 0, $pending ? "{$pending} kullanıcı henüz şifresini değiştirmedi" : 'herkes değiştirdi', true);

        // Logo (docs/05): otel bilgileri verene kadar uyarı
        $logo = GlobalSettings::get($propertyId, 'logo');
        $add('Logo firma / dönem', ($logo['firm_no'] ?? null) && ($logo['period_no'] ?? null), ($logo['firm_no'] ?? null) ? 'firma '.$logo['firm_no'].', dönem '.($logo['period_no'] ?? '—') : 'girilmedi (Genel ayarlar → Logo)', true);

        return $rows;
    }
}
