<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Otelin logosu ve giriş fotoğrafı (Ayarlar → Logo ve giriş ekranı). Varsayılanlar public/img/brand altındadır; yüklenenler
 * storage/app/private/branding altında sabit adla durur: gece yedeği (pms:backup --files) alır, scripts/sifirla.sh silmez ve veritabanında
 * yol tutulmadığından sıfırlamadan sonra da görünür. Oturumsuz yalnız bu iki dosya verilir; adreste dosya adı ya da yol yoktur.
 * Yüklenen resim olduğu gibi saklanmaz: çözülüp yeniden kodlanır (gizli içerik ve EXIF kalmaz). SVG yüklenemez (betik taşıyabilir).
 */
final class Branding
{
    public const DISK = 'local';

    public const DIR = 'branding';

    /** Tür → [diskteki adlar (ilki yeni yüklenen; ötekiler önceki sürümden), herkese açık rota, en uzun kenar] */
    private const KINDS = [
        'logo' => [['logo.png'], 'login.logo', 1200],
        'background' => [['login-background.jpg', 'login-background.jpeg', 'login-background.png', 'login-background.webp'], 'login.background', 2560],
    ];

    /** Çözülürken belleği koruyan sınır (genişlik × yükseklik) */
    public const MAX_PIXELS = 25_000_000;

    /** Yüklenmiş dosyanın diskteki yolu; yoksa null (varsayılan kullanılır). */
    public static function stored(string $kind): ?string
    {
        foreach (self::KINDS[$kind][0] as $name) {
            if (Storage::disk(self::DISK)->exists(self::DIR.'/'.$name)) {
                return self::DIR.'/'.$name;
            }
        }

        return null;
    }

    /** Dosya değişince değişen kısa sürüm (tarayıcı önbelleği ve denetim kaydı için). */
    public static function version(string $kind): ?string
    {
        $path = self::stored($kind);

        return $path ? substr(md5(Storage::disk(self::DISK)->lastModified($path).'|'.Storage::disk(self::DISK)->size($path)), 0, 10) : null;
    }

    private static function url(string $kind, string $default): string
    {
        $version = self::version($kind);

        return $version ? route(self::KINDS[$kind][1], ['v' => $version]) : asset($default);
    }

    public static function logo(): string
    {
        return self::url('logo', 'img/brand/logo.svg');
    }

    /** Koyu zemin: varsayılan logonun açık tonu; yüklenen logo olduğu gibi (ekran beyaz zemine koyar). */
    public static function logoOnDark(): string
    {
        return self::url('logo', 'img/brand/logo-light.svg');
    }

    public static function background(): string
    {
        return self::url('background', 'img/brand/login.jpg');
    }

    public static function icon(): string
    {
        return self::url('logo', 'favicon.svg');
    }

    /** Belgenin içine gömülen logo (e-posta eki: sunucuya bağlanmadan açılır). */
    public static function logoData(): string
    {
        $path = self::stored('logo');

        return $path ? 'data:image/png;base64,'.base64_encode((string) Storage::disk(self::DISK)->get($path))
            : 'data:image/svg+xml;base64,'.base64_encode((string) file_get_contents(public_path('img/brand/logo.svg')));
    }

    /** @return bool yeniden kodlanıp yazıldı mı; bozuk ya da çok büyük resimde false (eski dosya durur) */
    public static function store(string $kind, UploadedFile $file): bool
    {
        $size = @getimagesize($file->getRealPath());
        if (! $size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return false;
        }
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $image) {
            return false;
        }
        $turn = $size[2] === IMAGETYPE_JPEG && function_exists('exif_read_data') ? (@exif_read_data($file->getRealPath())['Orientation'] ?? 1) : 1;
        if ($angle = [3 => 180, 6 => -90, 8 => 90][$turn] ?? 0) {   // telefon fotoğrafı: yön bilgisi yeniden kodlamada kaybolur
            $image = imagerotate($image, $angle, 0);
        }
        [$names, , $limit] = self::KINDS[$kind];
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, $limit / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
        $out = imagecreatetruecolor($nw, $nh);
        if ($kind === 'logo') {   // saydamlık korunur
            imagealphablending($out, false);
            imagesavealpha($out, true);
        }
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        $ok = $kind === 'logo' ? imagepng($out, null, 9) : imagejpeg($out, null, 86);
        $data = (string) ob_get_clean();
        if (! $ok || $data === '' || ! Storage::disk(self::DISK)->put(self::DIR.'/'.$names[0], $data)) {
            return false;
        }
        Storage::disk(self::DISK)->delete(array_map(fn ($n) => self::DIR.'/'.$n, array_slice($names, 1)));

        return true;
    }

    /** Varsayılana dön. */
    public static function reset(string $kind): void
    {
        Storage::disk(self::DISK)->delete(array_map(fn ($n) => self::DIR.'/'.$n, self::KINDS[$kind][0]));
    }

    /** Oturumsuz adres: yalnız yüklenmiş dosya (varsayılanlar public klasöründen gelir). */
    public static function response(string $kind): BinaryFileResponse
    {
        $path = self::stored($kind) ?? abort(404);

        return response()->file(Storage::disk(self::DISK)->path($path), ['Cache-Control' => 'public, max-age=86400']);
    }
}
