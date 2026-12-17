<?php

namespace App\Domain\Core\Services\Scan;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * Taranmış belgeden sunucu tarafı MRZ okuma (tarayıcı MRZ vermiyor, yalnız görüntü / PDF üretiyor). Araçlar (docs/23):
 *  - pdftoppm (poppler-utils): PDF'nin ilk iki sayfası 300 dpi görüntüye;
 *  - convert (ImageMagick, isteğe bağlı): gri ton + kontrast ön işleme;
 *  - tesseract: "mrz" (yoksa "ocrb", o da yoksa "eng") eğitim verisiyle, yalnız MRZ karakterleri.
 * Araç yoksa ya da hata verirse çökmez: sonuç durumu "unavailable" / "failed" olur ve tarama elle eşleştirme kuyruğuna düşer.
 *
 * @phpstan-type Result array{status: string, mrz: array<string, mixed>|null, text: string|null, error: string|null}
 */
class MrzReader
{
    public const TIMEOUT = 60;

    /**
     * HATA-97: tesseract / ImageMagick OpenMP ile çekirdek sayısı kadar iş parçacığı açar; yük altında bir sayfa 18–60+ sn sürüp zaman
     * aşımına düşüyordu. Tek iş parçacığıyla ~0,3 sn.
     */
    public const ENV = ['OMP_THREAD_LIMIT' => '1', 'MAGICK_THREAD_LIMIT' => '1'];

    public function __construct(private readonly MrzParser $parser) {}

    /**
     * @param  string  $kind  pdf / jpg / png (AttachmentService::detect)
     * @return array{status: string, mrz: array<string, mixed>|null, text: string|null, error: string|null}
     *                                                                                                      status: ok (MRZ, kontrol haneleri tutuyor) / invalid (MRZ var, kontrol hanesi tutmuyor) / no_mrz / failed / unavailable
     */
    public function read(string $path, string $kind): array
    {
        if (! in_array($kind, ['pdf', 'jpg', 'png'], true)) {
            return $this->result('no_mrz', error: 'kind');
        }
        if (! $this->available('tesseract') || ($kind === 'pdf' && ! $this->available('pdftoppm'))) {
            return $this->result('unavailable', error: 'tools');
        }
        $tmp = storage_path('app/private/tmp/scan-'.Str::uuid());
        File::ensureDirectoryExists($tmp, 0700);
        try {
            $images = [$path];
            if ($kind === 'pdf') {
                $r = Process::timeout(self::TIMEOUT)->run(['pdftoppm', '-r', '300', '-f', '1', '-l', '2', '-png', $path, $tmp.'/page']);
                if (! $r->successful()) {
                    return $this->result('failed', error: 'pdftoppm: '.Str::limit(trim($r->errorOutput()), 200));
                }
                $images = glob($tmp.'/page*.png') ?: [];
                sort($images);
            }
            $lang = $this->language();
            $text = '';
            $best = null;
            foreach ($images as $i => $image) {
                if ($this->available('convert')) {
                    $pre = $tmp.'/pre'.$i.'.png';
                    $c = Process::timeout(self::TIMEOUT)->env(self::ENV)->run(['convert', $image, '-colorspace', 'Gray', '-normalize', '-sharpen', '0x1', $pre]);
                    $image = $c->successful() && is_file($pre) ? $pre : $image;
                }
                $r = Process::timeout(self::TIMEOUT)->env(self::ENV)->run(['tesseract', $image, 'stdout', '-l', $lang, '--psm', '6',
                    '-c', 'tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789<']);
                if (! $r->successful()) {
                    return $this->result('failed', error: 'tesseract: '.Str::limit(trim($r->errorOutput()), 200));
                }
                $text .= $r->output()."\n";
                $mrz = $this->parser->find($r->output());
                if ($mrz && $mrz['valid']) {
                    return $this->result('ok', $mrz, $text);
                }
                $best ??= $mrz;
            }

            return $best ? $this->result('invalid', $best, $text) : $this->result('no_mrz', null, $text);
        } catch (Throwable $e) {
            Log::warning('scan-inbox: OCR hatası', ['file' => basename($path), 'error' => $e->getMessage()]);

            return $this->result('failed', error: Str::limit($e->getMessage(), 200));
        } finally {
            File::deleteDirectory($tmp);
        }
    }

    /** Kurulu tesseract dillerinden MRZ'ye en uygunu: mrz → ocrb → eng. */
    public function language(): string
    {
        $r = Process::timeout(10)->env(self::ENV)->run(['tesseract', '--list-langs']);
        $langs = $r->successful() ? array_map('trim', explode("\n", $r->output().$r->errorOutput())) : [];
        foreach (['mrz', 'ocrb', 'eng'] as $lang) {
            if (in_array($lang, $langs, true)) {
                return $lang;
            }
        }

        return 'eng';
    }

    public function available(string $binary): bool
    {
        try {
            return Process::timeout(10)->run(['which', $binary])->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{status: string, mrz: array<string, mixed>|null, text: string|null, error: string|null} */
    private function result(string $status, ?array $mrz = null, ?string $text = null, ?string $error = null): array
    {
        return ['status' => $status, 'mrz' => $mrz, 'text' => $text !== null ? Str::limit($text, 4000) : null, 'error' => $error];
    }
}
