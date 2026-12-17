<?php

namespace App\Domain\Core\Services;

use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Ekler (Suite8 Linked Documents, SORU-19/5): rezervasyon ve profile dosya. Güvenlik kuralları:
 *  - Dosya yalnız "local" diskte (storage/app/private) rastgele adla (uuid) durur; özgün ad yalnız veritabanında.
 *  - Tür dosya içeriğinden belirlenir (finfo + imza); izinli türler pdf, jpg, png, heic, docx, xlsx. Uzantı içerikle uyuşmalı. SVG, HTML,
 *    makrolu Office dosyası kabul edilmez. En çok 10 MB.
 *  - Kimlik / pasaport (category = identity) ayrı hassas yetkiyle (attachments.sensitive) görülür ve eklenir; görüntülemesi denetime yazılır.
 *  - Silme soft delete + denetim kaydı. KVKK: kimlik türündeki ekler çıkıştan N gün sonra fiziksel silinir (ayar, varsayılan kapalı).
 */
class AttachmentService
{
    public const MAX_KB = 10240;

    /** URL'deki tür → [tablo, denetim / attachable_type adı] */
    public const TYPES = ['reservations' => ['pms_reservations', 'reservation'], 'profiles' => ['pms_profiles', 'profile']];

    public const CATEGORIES = ['identity', 'contract', 'payment', 'correspondence', 'other'];

    public const SENSITIVE = ['identity'];

    /** İçerikten belirlenen tür → [MIME, izinli uzantılar]; ilk uzantı diskteki addır. */
    private const KINDS = [
        'pdf' => ['application/pdf', ['pdf']],
        'jpg' => ['image/jpeg', ['jpg', 'jpeg']],
        'png' => ['image/png', ['png']],
        'heic' => ['image/heic', ['heic', 'heif']],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['docx']],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['xlsx']],
    ];

    /** Tarayıcıda açılabilen (inline) türler; diğerleri yalnız indirilir. */
    public const INLINE = ['pdf', 'jpg', 'png'];

    /** Dosya içeriğinden tür; izinli değilse null. */
    public function detect(string $path): ?string
    {
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
        $head = (string) file_get_contents($path, false, null, 0, 16);
        $kind = match ($mime) {
            'application/pdf' => str_starts_with($head, '%PDF-') ? 'pdf' : null,
            'image/jpeg' => str_starts_with($head, "\xFF\xD8\xFF") ? 'jpg' : null,
            'image/png' => str_starts_with($head, "\x89PNG\r\n\x1A\n") ? 'png' : null,
            'image/heic', 'image/heif', 'application/octet-stream' => $this->isHeic($head) ? 'heic' : null,
            self::KINDS['docx'][0], self::KINDS['xlsx'][0], 'application/zip' => $this->office($path),
            default => null,
        };
        // finfo zip'i Office türü diye bildirse de içerik doğrulanır (makrolu ya da başka zip değil)
        if (in_array($kind, ['docx', 'xlsx'], true) && $this->office($path) !== $kind) {
            return null;
        }

        return $kind;
    }

    /** HEIF / HEIC: ISO BMFF "ftyp" kutusu ve HEIF markası. */
    private function isHeic(string $head): bool
    {
        return substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'mif1', 'msf1'], true);
    }

    /** Office Open XML: [Content_Types].xml ve ana belge; makrolu (macroEnabled) içerik reddedilir. */
    private function office(string $path): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            $types = $zip->getFromName('[Content_Types].xml');
            if ($types === false || stripos($types, 'macroEnabled') !== false || $zip->locateName('word/vbaProject.bin') !== false || $zip->locateName('xl/vbaProject.bin') !== false) {
                return null;
            }

            return match (true) {
                $zip->locateName('word/document.xml') !== false => 'docx',
                $zip->locateName('xl/workbook.xml') !== false => 'xlsx',
                default => null,
            };
        } finally {
            $zip->close();
        }
    }

    /**
     * Dosyayı denetleyip kaydeder.
     *
     * @return array{id?: int, error?: string}
     */
    public function store(int $propertyId, string $type, int $attachableId, UploadedFile $file, string $category, ?string $description, ?int $userId): array
    {
        if (! $file->isValid() || $file->getSize() > self::MAX_KB * 1024) {
            return ['error' => __('pms.attach.err_size', ['mb' => self::MAX_KB / 1024])];
        }
        $kind = $this->detect($file->getRealPath());
        if (! $kind) {
            return ['error' => __('pms.attach.err_type')];
        }
        $ext = mb_strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        if (! in_array($ext, self::KINDS[$kind][1], true)) {
            return ['error' => __('pms.attach.err_mismatch', ['kind' => strtoupper($kind)])];
        }
        $name = self::cleanName($file->getClientOriginalName(), $kind);
        $path = sprintf('attachments/%d/%s/%s.%s', $propertyId, now()->format('Y/m'), (string) Str::uuid(), self::KINDS[$kind][1][0]);
        Storage::disk('local')->putFileAs(dirname($path), $file, basename($path));
        $id = DB::table('pms_attachments')->insertGetId([
            'property_id' => $propertyId, 'attachable_type' => self::TYPES[$type][1], 'attachable_id' => $attachableId, 'category' => $category,
            'file_path' => $path, 'file_name' => $name, 'mime' => self::KINDS[$kind][0], 'size' => (int) $file->getSize(),
            'description' => $description !== null && trim($description) !== '' ? mb_substr(trim($description), 0, 200) : null,
            'uploaded_by' => $userId, 'created_at' => now(),
        ]);
        Audit::record('attachment', $id, 'attachment_added', null, ['on' => self::TYPES[$type][1].' #'.$attachableId, 'category' => $category,
            'file_name' => $name, 'mime' => self::KINDS[$kind][0], 'size' => (int) $file->getSize()], null, $propertyId);

        return ['id' => $id];
    }

    /**
     * Özgün addan güvenli indirme adı: yol, denetim karakteri, tırnak ve başlığı bozabilecek karakterler atılır; uzantı içerikten.
     */
    public static function cleanName(string $original, string $kind): string
    {
        $base = pathinfo(str_replace('\\', '/', $original), PATHINFO_FILENAME);
        $base = preg_replace('/[\x00-\x1F\x7F"\'\/\\\\:*?<>|;%`]+/u', ' ', $base) ?? '';
        $base = trim(preg_replace('/\s+/u', ' ', $base) ?? '', ' .-');
        $base = mb_substr($base === '' ? 'belge' : $base, 0, 120);

        return $base.'.'.self::KINDS[$kind][1][0];
    }

    public static function kindOf(object $row): ?string
    {
        foreach (self::KINDS as $kind => [$mime]) {
            if ($row->mime === $mime) {
                return $kind;
            }
        }

        return null;
    }

    /** Karttaki "Ekler (N)" düğmesi için silinmemiş ek sayısı. */
    public static function countFor(int $propertyId, string $attachableType, int $id): int
    {
        return DB::table('pms_attachments')->where('property_id', $propertyId)->where('attachable_type', $attachableType)->where('attachable_id', $id)
            ->whereNull('deleted_at')->count();
    }

    public static function canSee(object $row): bool
    {
        return ! in_array($row->category, self::SENSITIVE, true) || Gate::allows('permission', 'attachments.sensitive');
    }

    public function delete(object $row, ?int $userId): void
    {
        DB::table('pms_attachments')->where('id', $row->id)->whereNull('deleted_at')->update(['deleted_at' => now(), 'deleted_by' => $userId]);
        Audit::record('attachment', (int) $row->id, 'attachment_deleted', ['on' => $row->attachable_type.' #'.$row->attachable_id, 'category' => $row->category,
            'file_name' => $row->file_name], null, null, (int) $row->property_id);
    }

    /** Fiziksel silme: dosya diskten kalkar, satır soft delete + purged_at (kim, ne zaman denetimde kalır). */
    public function purge(object $row, string $reason): void
    {
        Storage::disk('local')->delete($row->file_path);
        DB::table('pms_attachments')->where('id', $row->id)->update(['purged_at' => now(), 'deleted_at' => $row->deleted_at ?? now()]);
        Audit::record('attachment', (int) $row->id, 'attachment_purged', ['on' => $row->attachable_type.' #'.$row->attachable_id, 'category' => $row->category,
            'file_name' => $row->file_name], null, $reason, (int) $row->property_id);
    }

    /**
     * KVKK: saklama süresi dolan kimlik / pasaport ekleri (silinmişler dahil, fiziksel silinmemişler). Rezervasyon eki: rezervasyon
     * kapanmış (çıkış, iptal, no-show) ve çıkış tarihi + N gün geçmiş. Profil eki: profilin açık rezervasyonu yok ve son çıkıştan N gün geçmiş
     * (hiç rezervasyonu yoksa eklenme tarihinden).
     *
     * @return list<object>
     */
    public function retentionCandidates(int $propertyId, int $days, CarbonImmutable $businessDate): array
    {
        $limit = $businessDate->subDays($days)->toDateString();
        $closed = ['checked_out', 'cancelled', 'no_show'];
        $rows = DB::table('pms_attachments')->where('property_id', $propertyId)->whereIn('category', self::SENSITIVE)->whereNull('purged_at')->get();

        return $rows->filter(function ($a) use ($limit, $closed) {
            if ($a->attachable_type === 'reservation') {
                $r = DB::table('pms_reservations')->where('id', $a->attachable_id)->first(['status', 'departure_date']);

                return ! $r || (in_array($r->status, $closed, true) && substr((string) $r->departure_date, 0, 10) <= $limit);
            }
            $res = DB::table('pms_reservations')->where('profile_id', $a->attachable_id);
            if ((clone $res)->whereNotIn('status', $closed)->exists()) {
                return false;
            }
            $last = (clone $res)->max('departure_date');

            return substr((string) ($last ?? $a->created_at), 0, 10) <= $limit;
        })->values()->all();
    }
}
