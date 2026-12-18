<?php

namespace App\Console\Commands;

use App\Domain\Core\Services\Scan\ScanInboxSettings;
use App\Support\GlobalSettings;
use App\Support\Health\SystemHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Canlıya geçiş denetimi (docs/28 §28.1). Önce `pms:health`'in bütün satırları (SystemHealth: servis sinyalleri, gece kapanışı, disk,
 * yedek, tarama paylaşımı), sonra yalnız geçişe özgü satırlar: .env / yapılandırma, CSP, arayüzlerin tanımlı olması, rota izin matrisi,
 * kullanıcılar, Logo. HATA varsa çıkış kodu 1; UYARI geçişi durdurmaz ama bakılır.
 */
class GoLiveCheck extends Command
{
    protected $signature = 'pms:golive-check {--property= : Tesis kimliği (boşsa ilk tesis)} {--min-free-gb=5 : pms:health disk sınırı}';

    protected $description = 'Canlıya geçiş denetimi: pms:health + .env, CSP, arayüzler, izin matrisi, kullanıcılar, Logo';

    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    public function handle(SystemHealth $health): int
    {
        $propertyId = (int) ($this->option('property') ?: DB::table('pms_properties')->orderBy('id')->value('id'));
        $rows = [...$health->run((float) $this->option('min-free-gb')), ...self::checks($propertyId)];
        $this->table(['Denetim', 'Durum', 'Ayrıntı'], array_map(fn ($r) => [$r['check'], HealthCheck::LABELS[$r['status']], $r['detail']], $rows));
        $fails = count(array_filter($rows, fn ($r) => $r['status'] === self::FAIL));
        $warns = count(array_filter($rows, fn ($r) => $r['status'] === self::WARN));
        $fails ? $this->error("{$fails} hata, {$warns} uyarı — canlıya geçmeden düzeltin (docs/28).") : $this->info("Hata yok, {$warns} uyarı.");

        return $fails ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Yalnız geçişe özgü satırlar (servis, yedek, disk ve tarama klasörü sağlığı SystemHealth'te).
     *
     * @return list<array{check: string, status: 'ok'|'warn'|'fail', detail: string}>
     */
    public static function checks(int $propertyId): array
    {
        $rows = [];
        $add = function (string $check, ?bool $ok, string $detail, bool $warnOnly = false) use (&$rows) {
            $rows[] = ['check' => $check, 'status' => $ok ? self::OK : ($warnOnly ? self::WARN : self::FAIL), 'detail' => $detail];
        };

        // .env / yapılandırma (docs/15 §15.2, §15.8)
        $add('APP_ENV', app()->environment('production'), (string) config('app.env'));
        $add('APP_DEBUG', ! config('app.debug'), config('app.debug') ? 'true — hata ekranları dosya yolu ve sorgu gösterir' : 'false');
        $add('APP_KEY', (string) config('app.key') !== '', config('app.key') ? 'var' : 'yok — php artisan key:generate (yalnız ilk kurulumda!)');
        $add('APP_URL https', str_starts_with((string) config('app.url'), 'https://'), (string) config('app.url'));
        $add('Oturum çerezi Secure', (bool) config('session.secure'), config('session.secure') ? 'açık' : 'kapalı (SESSION_SECURE_COOKIE)');
        $add('CSP', (bool) config('security.csp_enforce'), config('security.csp_enforce') ? 'uygulanıyor' : 'yalnız rapor (Report-Only); log temizse CSP_ENFORCE=true (docs/27 §27.7)', true);
        $mailer = (string) config('mail.default');
        $mailOk = ! in_array($mailer, ['log', 'array'], true);
        $add('E-posta (MAIL_MAILER)', $mailOk, $mailer.($mailOk ? '' : ' — onay mektupları gönderilmez'));
        $cache = (string) config('cache.stores.'.config('cache.default').'.driver', config('cache.default'));
        $shared = ! in_array($cache, ['array', 'null'], true);   // Geçiş Merkezi ön koşuluyla aynı
        $add('Ortak önbellek', $shared, $cache.($shared ? '' : ' — giriş sınırı / kilit için redis ya da database'));
        $queue = (string) config('queue.default');
        $add('Kuyruk', $queue !== 'sync', $queue, true);
        $copy = (string) config('backup.copy_path');
        $add('Yedeğin ikinci yeri (BACKUP_COPY_PATH)', $copy !== '', $copy !== '' ? $copy : 'boş — yedek yalnız sunucu diskinde kalır (docs/15 §15.6)');

        // Arayüzler tanımlı mı (çalışıp çalışmadıkları pms:health'te)
        // Düşük (c): ayrıntı sonuca göre ("etkin kayıt var" / "etkin kayıt yok")
        $simphony = DB::table('pms_pos_interfaces')->where('system', 'simphony')->where('is_active', true)->exists();
        $add('Simphony arayüzü', $simphony, ($simphony ? 'etkin kayıt var' : 'etkin kayıt yok').' (docs/04)');
        foreach (['pbx' => 'Santral arayüzü (FIAS)', 'tv' => 'TV arayüzü (FIAS)'] as $kind => $label) {
            $active = DB::table('pms_pbx_interfaces')->where('property_id', $propertyId)->where('kind', $kind)->where('is_active', true)->exists();
            $add($label, $active, ($active ? 'etkin kayıt var' : 'etkin kayıt yok').' (docs/16)', true);
        }
        $scan = (bool) ScanInboxSettings::get($propertyId)['enabled'];
        $add('Kimlik tarama klasörü', $scan, 'Ayarlar → Tarama klasörü '.($scan ? 'açık' : 'kapalı').' (docs/23)', true);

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
        $add('Logo firma / dönem', ($logo['firm_no'] ?? null) && ($logo['period_no'] ?? null),
            ($logo['firm_no'] ?? null) ? 'firma '.$logo['firm_no'].', dönem '.($logo['period_no'] ?? '—') : 'girilmedi (Genel ayarlar → Logo)', true);

        return $rows;
    }
}
