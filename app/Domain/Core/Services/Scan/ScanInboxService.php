<?php

namespace App\Domain\Core\Services\Scan;

use App\Domain\Core\Services\AttachmentService;
use App\Domain\Profiles\Services\ProfileService;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tarama kutusu (kimlik / pasaport tarayıcısı → ağ klasörü → PMS). Akış (docs/23):
 *  1. Klasör denetlenir (var mı, okunur mu, _rejected yazılır mı). Durum değişince log + denetim kaydı (her dakika değil).
 *  2. 30 sn'dir değişmeyen (yazımı bitmiş) dosyalar alınır; içerikten tür (PDF / JPG / PNG), en çok 10 MB, sha256 ile tekrar denetimi.
 *     Uygun dosya storage/app/private altına taşınır ve klasörden kalkar; uygun olmayan _rejected klasörüne nedeniyle (.txt) taşınır.
 *  3. MRZ sunucuda okunur (MrzReader). OCR yoksa / başarısızsa tarama "okunamadı" olarak elle eşleştirme kuyruğunda kalır.
 *  4. Aday profil / rezervasyon önerilir (belge no 100, ad + soyad + doğum tarihi 80, soyad + doğum tarihi 60). Otomatik eşleştirme
 *     yalnız ayarla açıkken, kontrol haneleri tutuyorsa, skor ≥ 95 ve tek adayda yapılır. Hiçbir tarama silinmez.
 */
class ScanInboxService
{
    public const STABLE_SECONDS = 30;

    public const REJECTED_DIR = '_rejected';

    public const KINDS = ['pdf', 'jpg', 'png'];

    public function __construct(private readonly AttachmentService $attachments, private readonly MrzReader $reader) {}

    /**
     * Güvenlik G-3: okunan MRZ (belge no, ad, doğum tarihi) veritabanında şifreli durur (pms_scan_inbox.mrz, APP_KEY ile).
     *
     * @param  array<string, mixed>|null  $mrz
     */
    public static function sealMrz(?array $mrz): ?string
    {
        return $mrz ? Crypt::encryptString(json_encode($mrz, JSON_UNESCAPED_UNICODE)) : null;
    }

    /**
     * Taramanın MRZ'si (şifre çözülür; göç öncesi düz JSON da okunur).
     *
     * @return array<string, mixed>|null
     */
    public static function mrzOf(?object $row): ?array
    {
        $raw = (string) ($row->mrz ?? '');
        if ($raw === '') {
            return null;
        }
        $json = str_starts_with($raw, '{') ? $raw : rescue(fn () => Crypt::decryptString($raw), '', false);
        $mrz = json_decode($json, true);

        return is_array($mrz) ? $mrz : null;
    }

    /** Klasör yolu denetimi; sorun yoksa null, varsa hata kodu (pms.scan.errors.*). */
    public function checkPath(?string $path): ?string
    {
        $path = trim((string) $path);

        return match (true) {
            $path === '' => 'empty',
            str_starts_with($path, '\\\\') || str_starts_with($path, '//') || (bool) preg_match('#^(smb|cifs|file)://#i', $path) => 'unc',
            ! str_starts_with($path, '/') => 'not_absolute',
            ! @is_dir($path) => 'missing',
            ! @is_readable($path) || @scandir($path) === false => 'unreadable',
            ! $this->rejectedWritable($path) => 'rejected_unwritable',
            default => null,
        };
    }

    private function rejectedWritable(string $path): bool
    {
        $dir = $path.'/'.self::REJECTED_DIR;
        if (! is_dir($dir) && ! @mkdir($dir, 0770)) {
            return false;
        }
        $probe = $dir.'/.rs-pms-write-test';
        $ok = @file_put_contents($probe, 'ok') !== false;
        @unlink($probe);

        return $ok;
    }

    /**
     * Klasörün durumunu kaydeder; değiştiyse log ve denetim kaydı yazar.
     *
     * @return ?string hata kodu
     */
    public function updateHealth(int $propertyId, ?string $error, ?int $userId = null): ?string
    {
        if ($error === 'empty') {   // yol tanımlanmamış: yapılandırılmamış özellik "erişilemiyor" sayılmaz (sağlık / denetim kaydı yok)
            return $error;
        }
        $old = ScanInboxSettings::health($propertyId);
        $ok = $error === null;
        $changed = $old['ok'] !== $ok || ($old['error'] ?? null) !== $error;
        ScanInboxSettings::storeHealth($propertyId, ['ok' => $ok, 'error' => $error, 'since' => $changed ? now()->toIso8601String() : $old['since'],
            'checked_at' => now()->toIso8601String()]);
        if ($changed && ($old['ok'] !== null || ! $ok)) {   // ilk başarılı denetim "düzeldi" sayılmaz
            $path = ScanInboxSettings::get($propertyId)['inbox_path'];
            if ($ok) {
                Log::info('scan-inbox: tarama klasörüne yeniden erişiliyor', ['property' => $propertyId, 'path' => $path]);
            } else {
                Log::warning('scan-inbox: tarama klasörü hatalı / erişilemiyor', ['property' => $propertyId, 'path' => $path, 'error' => $error]);
            }
            Audit::record('settings', $propertyId, $ok ? 'scan_inbox_up' : 'scan_inbox_down', ['error' => $old['error']], ['error' => $error, 'path' => $path],
                null, $propertyId);
        }

        return $error;
    }

    /**
     * Bir tesisin klasörünü tarar.
     *
     * @return array{status: string, error?: string, imported: int, rejected: int, linked: int}
     */
    public function poll(int $propertyId): array
    {
        $summary = ['status' => 'ok', 'imported' => 0, 'rejected' => 0, 'linked' => 0];
        $settings = ScanInboxSettings::get($propertyId);
        if (! $settings['enabled']) {
            return ['status' => 'disabled'] + $summary;
        }
        $path = rtrim((string) $settings['inbox_path'], '/');
        if ($error = $this->updateHealth($propertyId, $this->checkPath($path))) {
            return ['status' => 'path_error', 'error' => $error] + $summary;
        }
        foreach (scandir($path) ?: [] as $name) {
            $file = $path.'/'.$name;
            if ($name[0] === '.' || $name === self::REJECTED_DIR || ! is_file($file)) {
                continue;
            }
            clearstatcache(true, $file);
            if (@filemtime($file) > time() - self::STABLE_SECONDS || @filesize($file) === 0) {
                continue;   // tarayıcı henüz yazıyor
            }
            $result = $this->ingest($propertyId, $file, $settings['auto_link']);
            $summary[$result === 'rejected' ? 'rejected' : 'imported']++;
            $summary['linked'] += $result === 'linked' ? 1 : 0;
        }

        return $summary;
    }

    /** @return string imported / linked / rejected */
    public function ingest(int $propertyId, string $file, bool $autoLink): string
    {
        $name = basename($file);
        if (filesize($file) > AttachmentService::MAX_KB * 1024) {
            return $this->reject($file, 'size');
        }
        $kind = $this->attachments->detect($file);
        if (! in_array($kind, self::KINDS, true)) {
            return $this->reject($file, 'type');
        }
        $sha = hash_file('sha256', $file);
        if (DB::table('pms_scan_inbox')->where('property_id', $propertyId)->where('sha256', $sha)->exists()) {
            return $this->reject($file, 'duplicate');
        }
        $stored = sprintf('scans/%d/%s/%s.%s', $propertyId, now()->format('Y/m'), (string) Str::uuid(), $kind);
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($stored));
        if (! @copy($file, $disk->path($stored)) || hash_file('sha256', $disk->path($stored)) !== $sha) {
            $disk->delete($stored);
            Log::warning('scan-inbox: dosya kopyalanamadı', ['file' => $name]);

            return $this->reject($file, 'copy');
        }
        // Denetim 18: önce kayıt, sonra kaynağın silinmesi. Kayıt yazılamazsa kopya geri alınır, taranan dosya klasörde kalır ve sonraki
        // turda yeniden denenir. Silme başarısız olursa sonraki turda aynı sha256 "duplicate" olarak ret klasörüne taşınır (kayıt var).
        try {
            $id = DB::table('pms_scan_inbox')->insertGetId([
                'property_id' => $propertyId, 'original_name' => mb_substr($name, 0, 190), 'file_path' => $stored, 'sha256' => $sha,
                'mime' => AttachmentService::mimeOf($kind), 'size' => (int) filesize($disk->path($stored)), 'status' => 'pending', 'ocr_status' => 'pending',
                'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            $disk->delete($stored);

            throw $e;
        }
        @unlink($file);
        Audit::record('scan_inbox', $id, 'scan_received', null, ['file_name' => $name, 'sha256' => $sha], null, $propertyId);

        return $this->recognize($id, $autoLink) ? 'linked' : 'imported';
    }

    /** OCR + öneri; otomatik eşleştirme yapıldıysa true. */
    public function recognize(int $id, bool $autoLink = false): bool
    {
        $row = DB::table('pms_scan_inbox')->where('id', $id)->first();
        try {
            $ocr = $this->reader->read(Storage::disk('local')->path($row->file_path), AttachmentService::kindOf($row) ?? 'pdf');
        } catch (Throwable $e) {
            $ocr = ['status' => 'failed', 'mrz' => null, 'text' => null, 'error' => Str::limit($e->getMessage(), 200)];
        }
        $candidates = $ocr['mrz'] ? $this->candidates((int) $row->property_id, $ocr['mrz']) : [];
        $top = $candidates[0]['score'] ?? null;
        DB::table('pms_scan_inbox')->where('id', $id)->update([
            'ocr_status' => $ocr['status'], 'ocr_error' => $ocr['error'],
            'ocr_excerpt' => in_array($ocr['status'], ['no_mrz', 'invalid'], true) ? self::excerpt($ocr['text'] ?? null) : null, 'mrz' => self::sealMrz($ocr['mrz']),
            'suggestions' => $candidates ? json_encode(array_slice($candidates, 0, 5)) : null, 'score' => $top, 'updated_at' => now(),
        ]);
        $best = array_values(array_filter($candidates, fn ($c) => $c['score'] === $top));
        if ($autoLink && $ocr['status'] === 'ok' && $top !== null && $top >= ScanInboxSettings::AUTO_LINK_SCORE && count($best) === 1) {
            $this->link(DB::table('pms_scan_inbox')->where('id', $id)->first(), $best[0]['profile_id'], $best[0]['reservation_id'], null, false, true);

            return true;
        }

        return false;
    }

    /**
     * Aday profiller (skora göre azalan): belge no + (soyad ya da doğum tarihi) 100; belge no tutup ad / doğum tutmazsa en çok 70 (yalnız
     * öneri, `unverified`; HATA-99); soyad + ad + doğum 80, soyad + doğum 60. Her adaya o tesiste en uygun rezervasyon (içeride → bugün /
     * yarın gelecek → ilk gelecek) eklenir.
     *
     * @param  array<string, mixed>  $mrz
     * @return list<array{profile_id: int, reservation_id: ?int, score: int, name: string, unverified?: bool}>
     */
    public function candidates(int $propertyId, array $mrz): array
    {
        $scores = [];
        $unverified = [];
        $norm = fn (?string $s) => preg_replace('/[^A-Z]/', '', strtoupper(Str::ascii((string) $s)));
        $own = fn ($q) => $q->where(fn ($w) => $w->where('p.property_id', $propertyId)->orWhereNull('p.property_id'))->whereNull('p.deleted_at')->whereNull('p.merged_into_id');
        if (($mrz['document_number'] ?? '') !== '') {
            $rows = DB::table('pms_profile_identities as i')->join('pms_profiles as p', 'p.id', '=', 'i.profile_id')->where($own)
                ->where('i.document_number_hash', ProfileService::documentHash((string) $mrz['document_number']))->get(['p.id', 'p.last_name', 'p.birth_date']);
            foreach ($rows as $p) {
                $nameOk = $norm($p->last_name) !== '' && $norm($p->last_name) === $norm($mrz['last_name'] ?? '');
                $birthOk = $p->birth_date && ! empty($mrz['birth_date']) && substr((string) $p->birth_date, 0, 10) === $mrz['birth_date'];
                $scores[(int) $p->id] = $nameOk || $birthOk ? 100 : 70;
                if (! $nameOk && ! $birthOk) {
                    $unverified[(int) $p->id] = true;
                }
            }
        }
        if (! empty($mrz['birth_date']) && ($mrz['last_name'] ?? '') !== '') {
            $rows = DB::table('pms_profiles as p')->where($own)->where('p.type', 'individual')->whereDate('p.birth_date', $mrz['birth_date'])
                ->get(['p.id', 'p.first_name', 'p.last_name']);
            foreach ($rows as $p) {
                if ($norm($p->last_name) !== $norm($mrz['last_name'])) {
                    continue;
                }
                $score = $norm($p->first_name) !== '' && $norm($p->first_name) === $norm($mrz['first_name'] ?? '') ? 80 : 60;
                if ($score > ($scores[(int) $p->id] ?? 0)) {
                    $scores[(int) $p->id] = $score;
                    unset($unverified[(int) $p->id]);
                }
            }
        }
        arsort($scores);
        $names = DB::table('pms_profiles')->whereIn('id', array_keys($scores) ?: [0])->pluck('display_name', 'id');
        $out = [];
        foreach ($scores as $pid => $score) {
            $out[] = ['profile_id' => $pid, 'reservation_id' => $this->reservationFor($propertyId, $pid), 'score' => $score, 'name' => (string) ($names[$pid] ?? '')]
                + (isset($unverified[$pid]) ? ['unverified' => true] : []);
        }

        return $out;
    }

    /**
     * Ham OCR metninden 3 satır (en çok 120 karakter): '<' içeren satırlar (MRZ adayları) öncelikli, yoksa boş olmayan ilk 3 satır
     * (belgenin başlığı yerine MRZ'nin neden okunamadığı görünsün). En az 4 rakam içeren her harf / rakam dizisinin (belge no, tarih)
     * yalnız son 3 karakteri görünür. Ekran zaten kimlik belgesi yetkisi (attachments.sensitive) ister.
     */
    public static function excerpt(?string $text): ?string
    {
        $all = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $text) ?: []), fn ($l) => $l !== ''));
        $mrz = array_values(array_filter($all, fn ($l) => str_contains($l, '<')));
        $lines = array_slice($mrz ?: $all, 0, 3);
        if (! $lines) {
            return null;
        }
        $masked = array_map(fn ($l) => preg_replace_callback('/[A-Z0-9]*\d[A-Z0-9]*/i', fn ($m) => preg_match_all('/\d/', $m[0]) >= 4
            ? str_repeat('*', max(0, strlen($m[0]) - 3)).substr($m[0], -3) : $m[0], mb_substr($l, 0, 120)), $lines);

        return mb_substr(implode("\n", $masked), 0, 400);
    }

    public function reservationFor(int $propertyId, int $profileId): ?int
    {
        $bd = CarbonImmutable::parse(DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date'));
        $base = fn () => DB::table('pms_reservations')->where('property_id', $propertyId)->where('profile_id', $profileId);
        $id = $base()->where('status', 'in_house')->orderBy('arrival_date')->value('id')
            ?? $base()->whereIn('status', ['confirmed', 'tentative', 'waitlist'])->whereBetween('arrival_date', [$bd->toDateString(), $bd->addDay()->toDateString()])->orderBy('arrival_date')->value('id')
            ?? $base()->whereIn('status', ['confirmed', 'tentative', 'waitlist'])->where('arrival_date', '>=', $bd->toDateString())->orderBy('arrival_date')->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Taramayı profile (ve varsa rezervasyona) bağlar: kimlik kategorisinde ek olur (dosya kopyalanmaz). İsteğe bağlı olarak MRZ'deki belge
     * profilde yoksa kimlik bilgisine eklenir (yalnız kontrol haneleri tutuyorsa).
     */
    public function link(object $row, int $profileId, ?int $reservationId, ?int $userId, bool $fillIdentity = false, bool $auto = false): int
    {
        return DB::transaction(function () use ($row, $profileId, $reservationId, $userId, $fillIdentity, $auto) {
            $locked = DB::table('pms_scan_inbox')->where('id', $row->id)->lockForUpdate()->first();
            abort_if($locked->status !== 'pending', 409);
            [$type, $owner] = $reservationId ? ['reservation', $reservationId] : ['profile', $profileId];
            $kind = AttachmentService::kindOf($locked) ?? 'pdf';
            $attachment = DB::table('pms_attachments')->insertGetId([
                'property_id' => $locked->property_id, 'attachable_type' => $type, 'attachable_id' => $owner, 'category' => 'identity',
                'file_path' => $locked->file_path, 'file_name' => AttachmentService::cleanName($locked->original_name, $kind), 'mime' => $locked->mime,
                'size' => $locked->size, 'description' => __('pms.scan.attachment_note'), 'uploaded_by' => $userId, 'created_at' => now(),
            ]);
            Audit::record('attachment', $attachment, 'attachment_added', null, ['on' => $type.' #'.$owner, 'category' => 'identity',
                'file_name' => $locked->original_name, 'via' => 'scan_inbox'], null, (int) $locked->property_id);
            DB::table('pms_scan_inbox')->where('id', $locked->id)->update(['status' => 'linked', 'attachment_id' => $attachment, 'profile_id' => $profileId,
                'reservation_id' => $reservationId, 'linked_by' => $userId, 'linked_at' => now(), 'auto_linked' => $auto, 'updated_at' => now()]);
            Audit::record('scan_inbox', (int) $locked->id, 'scan_linked', null, ['profile_id' => $profileId, 'reservation_id' => $reservationId,
                'auto' => $auto, 'score' => $locked->score], null, (int) $locked->property_id);
            $mrz = self::mrzOf($locked);
            if ($fillIdentity && is_array($mrz) && ($mrz['valid'] ?? false) && ($mrz['document_number'] ?? '') !== '') {
                $this->fillIdentity($profileId, $mrz);
            }

            return $attachment;
        });
    }

    /** @param array<string, mixed> $mrz */
    private function fillIdentity(int $profileId, array $mrz): void
    {
        $hash = ProfileService::documentHash((string) $mrz['document_number']);
        if (DB::table('pms_profile_identities')->where('profile_id', $profileId)->where('document_number_hash', $hash)->exists()) {
            return;
        }
        $country = $mrz['issuing_country'] ? DB::table('pms_countries')->where('iso3', $mrz['issuing_country'])->value('code') : null;
        DB::table('pms_profile_identities')->insert([
            'profile_id' => $profileId, 'document_type' => $mrz['document_type'] === 'passport' ? 'passport' : 'id_card',
            'document_number' => Crypt::encryptString((string) $mrz['document_number']), 'document_number_hash' => $hash,
            'issuing_country' => $country, 'expiry_date' => $mrz['expiry_date'] ?? null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::record('profile', $profileId, 'identity_from_scan', null, ['document_type' => $mrz['document_type'], 'issuing_country' => $country,
            'expiry_date' => $mrz['expiry_date'] ?? null], null, null);
    }

    public function ignore(object $row, ?int $userId): void
    {
        DB::table('pms_scan_inbox')->where('id', $row->id)->where('status', 'pending')->update(['status' => 'ignored', 'linked_by' => $userId, 'linked_at' => now(), 'updated_at' => now()]);
        Audit::record('scan_inbox', (int) $row->id, 'scan_ignored', null, ['file_name' => $row->original_name], null, (int) $row->property_id);
    }

    /** Uygun olmayan dosya _rejected klasörüne, nedeniyle (aynı adda .txt). Silinmez. */
    private function reject(string $file, string $reason): string
    {
        $dir = dirname($file).'/'.self::REJECTED_DIR;
        $target = $dir.'/'.now()->format('Ymd-His').'_'.basename($file);
        if (! @rename($file, $target) && @copy($file, $target)) {
            @unlink($file);
        }
        @file_put_contents($target.'.txt', __('pms.scan.reject_reasons.'.$reason, [], 'tr').' ('.$reason.') '.now()->toDateTimeString()."\n");
        Log::notice('scan-inbox: dosya reddedildi', ['file' => basename($file), 'reason' => $reason]);

        return 'rejected';
    }

    /**
     * Profil kimlik alanı için tarama durumu: data (eşleşmiş tarama, dosyası duruyor), path_error (veri yok ve ağ yolu hatalı), no_data.
     *
     * @return array{state: string, scan: ?object, path_error: ?string}
     */
    public static function profileState(int $propertyId, int $profileId): array
    {
        $scan = DB::table('pms_scan_inbox')->where('property_id', $propertyId)->where('profile_id', $profileId)->where('status', 'linked')
            ->orderByDesc('linked_at')->first();
        $pathError = ScanInboxSettings::pathError($propertyId);
        if ($scan && Storage::disk('local')->exists($scan->file_path)) {
            return ['state' => 'data', 'scan' => $scan, 'path_error' => $pathError];
        }

        return ['state' => $pathError ? 'path_error' : 'no_data', 'scan' => null, 'path_error' => $pathError];
    }
}
