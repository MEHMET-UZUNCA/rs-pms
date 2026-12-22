<?php

namespace App\Domain\Profiles\Services;

use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Pbx\PbxService;
use App\Domain\Profiles\Models\Profile;
use App\Support\Audit\Audit;
use App\Support\Like;
use App\Support\SafeError;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Kişisel verilerin korunması (KVKK / KKTC 89/2007): bireysel misafir profilinin kişisel bilgileri silinir, kayıt "Anonim" olarak kalır.
 * Rezervasyon, folyo, fatura ve istatistik kayıtları (yasal saklama) korunur; yalnız kişiyi tanıtan bilgiler gider:
 * ad, soyad, unvan, hitap, doğum tarihi / yeri, meslek, pozisyon, iletişim, adres, kimlik belgeleri, garanti kartı, notlar.
 * Gelecek ya da içeride rezervasyonu olan profil anonimleştirilemez.
 */
class ProfileAnonymizer
{
    public const CLEAR = ['title', 'salutation', 'letter_greeting', 'first_name', 'middle_name', 'gender', 'birth_date', 'birth_place', 'father_name', 'mother_name',
        'marital_status', 'occupation', 'position', 'department', 'wedding_date', 'tax_office', 'tax_number', 'photo_path', 'blacklist_reason'];

    public function anonymize(Profile $profile, ?int $userId, string $reason = 'request'): void
    {
        if ($profile->type !== 'individual') {
            throw new RuntimeException(__('pms.kvkk.only_individual'));
        }
        if ($this->onActiveReservation($profile->id)) {
            throw new RuntimeException(__('pms.kvkk.has_active'));
        }
        $this->indexCompanionAudit();   // uzun olabilen ilk okuma kilitlerden önce
        // Zincir kilitten önce okunur; kilit beklenirken başka profil birleştirildiyse hiçbir şey yazılmadan yeni zincirle baştan alınır
        // (eksik profili sonradan kilitlemek id sırasını bozar, 1213 doğurur)
        for ($round = 0; $round < self::LOCK_ROUNDS; $round++) {
            if (DB::transaction(fn () => $this->anonymizeChain($profile, $userId, $reason))) {
                return;
            }
        }
        throw new RuntimeException(__('pms.kvkk.busy'));
    }

    /** Zincir kilit beklenirken değişirse en çok kaç kez baştan alınır. */
    private const LOCK_ROUNDS = 3;

    /**
     * Anonimleştirmede birlikte temizlenecek birleştirilmiş profiller (onay penceresi).
     *
     * @return Collection<int, object{id: int, display_name: string, legacy_id: ?string}>
     */
    public static function mergedProfiles(int $profileId): Collection
    {
        return DB::table('pms_profiles')->whereIn('id', array_slice(ProfileMergeService::chainIds($profileId), 1))->orderBy('id')->get(['id', 'display_name', 'legacy_id']);
    }

    /** İşlem içinde; zincir kilit beklenirken değiştiyse yazmadan false. */
    private function anonymizeChain(Profile $profile, ?int $userId, string $reason): bool
    {
        $chain = ProfileMergeService::chainIds($profile->id);
        ProfileMergeService::lockWithReservations($chain);   // birleştirilmişler de; rezervasyonlar, sonra profiller, id sırasıyla
        if (ProfileMergeService::chainIds($profile->id) !== $chain) {
            return false;
        }
        if ($this->onActiveReservation($profile->id)) {   // kilit beklenirken rezervasyon gelmiş olabilir (aktarım, eşitleme)
            throw new RuntimeException(__('pms.kvkk.has_active'));
        }
        $deleted = ['companion_audit' => $this->scrubCompanionAudit($chain), 'booker_audit' => $this->scrubBookerAudit($chain)];   // ad, profil temizlenmeden önce okunur
        // Birleştirilmiş profiller aynı kişidir: kendi kayıtları da aynı kurallarla temizlenir ("birleştirildi" bağı kalır)
        foreach (Profile::withTrashed()->whereIn('id', $chain)->where('id', '!=', $profile->id)->orderBy('id')->get() as $merged) {
            $this->scrubPerson($merged, $userId, $deleted);
        }
        $this->scrubPerson($profile, $userId, $deleted);
        // Değişiklik kaydındaki değerler (birleştirme kaydındaki ad dahil)
        DB::table('pms_audit_logs')->where('auditable_type', 'profile')->whereIn('auditable_id', $chain)->update(['old_values' => null, 'new_values' => null]);
        $this->scrubLegacyRaw($profile, $deleted);
        // Yalnız profil no'ları ve sayılar: kişisel veri yok
        Audit::record('profile', $profile->id, 'anonymized', null, ['reason' => $reason, 'merged_profiles' => array_slice($chain, 1), 'deleted' => array_filter($deleted)], null, $profile->property_id);

        return true;
    }

    /**
     * Tek profilin kişisel alanları ve alt kayıtları (kilit ve denetim çağıranda).
     *
     * @param  array<string, int>  $deleted  silinen / temizlenen kayıt sayıları (eklenir)
     */
    private function scrubPerson(Profile $profile, ?int $userId, array &$deleted): void
    {
        $count = function (string $key, int $n) use (&$deleted) {
            $deleted[$key] = ($deleted[$key] ?? 0) + $n;
        };
        $count('interface_logs', $this->scrubInterfaceLogs($profile));   // SORU-27: ad, profil temizlenmeden önce okunur
        $profile->update(array_fill_keys(self::CLEAR, null) + ['last_name' => 'Anonim', 'display_name' => 'Anonim #'.$profile->id,
            'store_private_data' => false, 'marketing_consent' => false, 'no_mailing' => true, 'no_emailing' => true, 'updated_by' => $userId,
            'anonymized_at' => now()]);   // aktarım, eşitleme, tarama bir daha doldurmaz (isAnonymized)
        foreach (['communications' => 'pms_profile_communications', 'addresses' => 'pms_profile_addresses', 'identities' => 'pms_profile_identities',
            'payment_tokens' => 'pms_payment_tokens'] as $key => $table) {
            $count($key, DB::table($table)->where('profile_id', $profile->id)->delete());
        }
        // Güvenlik G-3: profile bağlı taramaların okunan MRZ'si, tanı metni ve önerileri (belge no, ad, doğum tarihi) silinir
        $count('scans', DB::table('pms_scan_inbox')->where('profile_id', $profile->id)->update(['mrz' => null, 'ocr_excerpt' => null, 'suggestions' => null, 'updated_at' => now()]));
        DB::table('pms_reservations')->where('profile_id', $profile->id)->update(['booker_name' => null]);
    }

    /**
     * Rezervasyonun değişiklik kaydındaki "refakatçi eklendi / çıkarıldı" satırlarında ad "Anonim #no" olur; satır, zamanı ve yapan kullanıcı
     * kalır, öteki misafirler değişmez. Eşleşme profil no iledir. Satırda no yoksa ad yalnız bu kişinin kendi rezervasyonlarında aranır;
     * aynı rezervasyonda aynı adlı başka misafir varsa kime ait olduğu belli değildir, dokunulmaz.
     *
     * @param  list<int>  $chain
     */
    private function scrubCompanionAudit(array $chain): int
    {
        $this->indexCompanionAudit();
        $reservations = DB::table('pms_reservations')->whereIn('profile_id', $chain)->pluck('id')
            ->merge(DB::table('pms_reservation_guests')->whereIn('profile_id', $chain)->pluck('reservation_id'))
            ->merge(array_keys(array_replace([], ...array_values(array_intersect_key($this->companionAudit, array_flip($chain))))))
            ->map(fn ($v) => (int) $v)->unique()->values();
        $names = [];
        foreach (Profile::withTrashed()->whereIn('id', $chain)->orderBy('id')->get() as $p) {
            foreach ([(string) $p->display_name, ...$this->nameVariants($p)] as $name) {
                $names[self::fold($name)] ??= (int) $p->id;
            }
        }
        unset($names['']);

        $changed = 0;
        foreach ($reservations->chunk(500) as $ids) {
            foreach (self::companionLogs()->whereIn('auditable_id', $ids)->orderBy('id')->get(['id', 'auditable_id', 'old_values', 'new_values'])->groupBy('auditable_id') as $reservationId => $logs) {
                $others = null;
                $mask = function (?int $id, string $name) use ($chain, $names, $logs, $reservationId, &$others): ?int {
                    if ($id !== null) {
                        return in_array($id, $chain, true) ? $id : null;
                    }
                    if (($member = $names[self::fold($name)] ?? null) === null) {
                        return null;
                    }
                    $others ??= $this->otherGuestNames((int) $reservationId, $chain, $logs);

                    return isset($others[self::fold($name)]) ? null : $member;
                };
                foreach ($logs as $row) {
                    $update = [];
                    foreach (['old_values', 'new_values'] as $column) {
                        $values = json_decode((string) $row->{$column}, true);
                        if (is_array($values) && ($clean = self::maskGuests($values, $mask)) !== $values) {
                            $update[$column] = json_encode($clean, JSON_UNESCAPED_UNICODE);
                        }
                    }
                    if ($update) {
                        $changed += DB::table('pms_audit_logs')->where('id', $row->id)->update($update);
                    }
                }
            }
        }

        return $changed;
    }

    /** @var array<int, array<int, true>> refakatçi kayıtlarında no ile geçen profil → rezervasyonlar */
    private array $companionAudit = [];

    private int $companionAuditUpTo = 0;

    /**
     * Rezervasyondan çıkarılmış refakatçinin rezervasyonla tek bağı değişiklik kaydıdır. Toplu çalışmada kayıt misafir başına yeniden taranmaz:
     * refakatçi satırları bir kez okunur, sonra yalnız yeni satırlara bakılır (son 1000 no da: geç tamamlanan işlemin satırı).
     */
    private function indexCompanionAudit(): void
    {
        $max = (int) DB::table('pms_audit_logs')->max('id');
        foreach (self::companionLogs()->where('id', '>', max(0, $this->companionAuditUpTo - 1000))->where('id', '<=', $max)->get(['auditable_id', 'old_values', 'new_values']) as $row) {
            foreach (self::auditGuests($row) as $guest) {
                if ($guest['id'] !== null) {
                    $this->companionAudit[$guest['id']][(int) $row->auditable_id] = true;
                }
            }
        }
        $this->companionAuditUpTo = $max;
    }

    private static function companionLogs(): Builder
    {
        return DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->whereIn('action', ['companion_added', 'companion_removed']);
    }

    /**
     * booker_name'i boşaltılan rezervasyonların (scrubPerson) değişiklik kaydında da yalnız o alanın eski / yeni değeri boşalır.
     *
     * @param  list<int>  $chain
     */
    private function scrubBookerAudit(array $chain): int
    {
        $changed = 0;
        foreach (DB::table('pms_reservations')->whereIn('profile_id', $chain)->pluck('id')->chunk(500) as $ids) {
            $rows = DB::table('pms_audit_logs')->where('auditable_type', 'reservation')->whereIn('auditable_id', $ids)
                ->where(fn ($w) => $w->where('old_values', 'like', '%"booker_name"%')->orWhere('new_values', 'like', '%"booker_name"%'))->get(['id', 'old_values', 'new_values']);
            foreach ($rows as $row) {
                $update = [];
                foreach (['old_values', 'new_values'] as $column) {
                    $values = json_decode((string) $row->{$column}, true);
                    if (is_array($values) && isset($values['booker_name'])) {
                        $update[$column] = json_encode(array_replace($values, ['booker_name' => null]), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
                    }
                }
                if ($update) {
                    $changed += DB::table('pms_audit_logs')->where('id', $row->id)->update($update);
                }
            }
        }

        return $changed;
    }

    /** Aynı rezervasyondaki öteki misafirlerin (ana misafir, refakatçi, kayıtta no ile geçen) adları. @param list<int> $chain @return array<string, true> */
    private function otherGuestNames(int $reservationId, array $chain, Collection $logs): array
    {
        $ids = DB::table('pms_reservations')->where('id', $reservationId)->pluck('profile_id')
            ->merge(DB::table('pms_reservation_guests')->where('reservation_id', $reservationId)->pluck('profile_id'))->map(fn ($v) => (int) $v)->diff($chain);
        $out = [];
        foreach (Profile::withTrashed()->whereIn('id', $ids)->get() as $p) {
            foreach ([(string) $p->display_name, ...$this->nameVariants($p)] as $name) {
                $out[self::fold($name)] = true;
            }
        }
        foreach ($logs as $row) {
            foreach (self::auditGuests($row) as $guest) {
                if ($guest['id'] !== null && ! in_array($guest['id'], $chain, true)) {
                    $out[self::fold($guest['name'])] = true;
                }
            }
        }

        return $out;
    }

    /** Değişiklik kaydı satırında adı geçen misafirler. @return list<array{id: ?int, name: string}> */
    private static function auditGuests(object $row): array
    {
        $out = [];
        foreach ([$row->old_values, $row->new_values] as $json) {
            self::maskGuests((array) json_decode((string) $json, true), function (?int $id, string $name) use (&$out) {
                $out[] = ['id' => $id, 'name' => $name];

                return null;
            });
        }

        return $out;
    }

    /** "name" taşıyan her misafir (iç içe liste dahil) için $mask(no, ad); no dönerse ad "Anonim #no" olur. */
    private static function maskGuests(array $values, callable $mask): array
    {
        if (is_string($values['name'] ?? null)) {
            $id = is_numeric($values['profile_id'] ?? null) ? (int) $values['profile_id'] : null;
            if (($member = $mask($id, $values['name'])) !== null) {
                $values['name'] = 'Anonim #'.$member;
            }
        }

        return array_map(fn ($v) => is_array($v) ? self::maskGuests($v, $mask) : $v, $values);
    }

    private static function fold(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * Eski PMS veri farkı raporundaki ham değerler (docs/06 §6.8): profilin, ona birleştirilmiş profillerin ve rezervasyonlarının
     * ham kaydı ile pms_legacy_extras.data değerleri silinir
     * (fark listesi ve "görüldü" izi kalır, sayım değişmez), bu değerler pms_legacy_field_gaps.examples'tan çıkarılır.
     *
     * @param  array<string, int>  $deleted  silinen kayıt sayıları (eklenir)
     */
    private function scrubLegacyRaw(Profile $profile, array &$deleted): void
    {
        $refs = [];
        $chain = ProfileMergeService::chainIds($profile->id);   // aynı kişi: Fidelio numarası birleştirilen profilde kalır
        $legacyIds = [];
        foreach (DB::table('pms_profiles')->whereIn('id', $chain)->whereNotNull('legacy_system')->whereNotNull('legacy_id')->get(['legacy_system', 'legacy_id']) as $p) {
            $legacyIds[(string) $p->legacy_system][] = (string) $p->legacy_id;
            $refs[] = ['profiles', (string) $p->legacy_id];
        }
        foreach (DB::table('pms_reservations')->whereIn('profile_id', $chain)->whereNotNull('legacy_id')->pluck('legacy_id') as $legacy) {
            $refs[] = ['reservations', preg_replace('/-\d+$/', '', (string) $legacy)];
        }
        // RS PMS'e alınmamış (geçmiş, çıkmış, no-show, iptal) rezervasyonların yalnız ham kaydı vardır: misafir profilinden bulunur
        foreach ($legacyIds as $system => $ids) {
            foreach (LegacyRawRecords::reservationsOf((int) $profile->property_id, $ids, (string) $system) as $legacy) {
                $refs[] = ['reservations', $legacy];
            }
        }
        // Önceki sürümün aktarım hata kayıtları: iletideki SQL / değerler ve ham satır atılır (kod, tablo, eski kimlik kalır; inceleme A4)
        foreach (array_chunk(array_values(array_unique(array_column($refs, 1))), 500) as $ids) {
            DB::table('pms_legacy_import_errors')->where(fn ($q) => $q->whereIn('legacy_id', $ids)
                ->orWhere(fn ($w) => collect($ids)->each(fn ($id) => $w->orWhere('legacy_id', 'like', $id.'/%'))))
                ->orderBy('id')->get(['id', 'error'])->each(fn ($row) => DB::table('pms_legacy_import_errors')->where('id', $row->id)
                ->update(['error' => SafeError::text((string) $row->error), 'payload' => null]));
        }
        $values = [];
        // Ham kayıt (LegacyRawRecords): değerleri rapor örneklerinden de çıkarılır, kayıt silinir
        foreach (['profiles', 'reservations'] as $entity) {
            $ids = array_values(array_unique(array_column(array_filter($refs, fn ($r) => $r[0] === $entity), 1)));
            foreach (LegacyRawRecords::values((int) $profile->property_id, $entity, $ids) as $v) {
                if (trim($v) !== '') {
                    $values[trim($v)] = true;
                }
            }
            $deleted['raw_'.$entity] = LegacyRawRecords::forget((int) $profile->property_id, $entity, $ids);
        }
        foreach ($refs as [$entity, $legacy]) {
            $q = DB::table('pms_legacy_extras')->where('property_id', $profile->property_id)->where('entity', $entity)->where('legacy_id', $legacy);
            foreach ((clone $q)->pluck('data') as $data) {
                foreach ((array) json_decode((string) $data, true) as $v) {
                    if (is_scalar($v) && trim((string) $v) !== '') {
                        $values[trim((string) $v)] = true;
                    }
                }
            }
            $deleted['legacy_extras'] = ($deleted['legacy_extras'] ?? 0) + (clone $q)->whereNotIn('data', ['{}', '[]'])->update(['data' => '{}', 'updated_at' => now()]);
        }
        if (! $values) {
            return;
        }
        DB::table('pms_legacy_field_gaps')->where('property_id', $profile->property_id)->where('kind', '!=', 'columns')->whereNotNull('examples')->orderBy('id')
            ->chunkById(500, function ($rows) use ($values) {
                foreach ($rows as $row) {
                    $examples = (array) json_decode((string) $row->examples, true);
                    $kept = array_values(array_filter($examples, fn ($e) => ! isset($values[trim((string) $e)]) && ! self::containsAny((string) $e, array_keys($values))));
                    if (count($kept) !== count($examples)) {
                        DB::table('pms_legacy_field_gaps')->where('id', $row->id)->update(['examples' => json_encode($kept, JSON_UNESCAPED_UNICODE)]);
                    }
                }
            });
    }

    /** Örnek 200 karakterde kesilmiş olabilir: kesik örnek ham değerin başıysa da çıkar. @param list<string> $values */
    private static function containsAny(string $example, array $values): bool
    {
        $head = rtrim(Str::before($example, '...'));
        foreach ($values as $v) {
            if ($head !== '' && str_starts_with($v, $head)) {
                return true;
            }
        }

        return false;
    }

    public static function isAnonymized(int $profileId): bool
    {
        return DB::table('pms_profiles')->where('id', $profileId)->whereNotNull('anonymized_at')->exists();
    }

    /** Arayüz kayıtlarında ad yerine yazılan değer. */
    public const MASK = 'Anonim';

    /**
     * SORU-27: arayüz kayıtlarındaki misafir adı silinir — santral mesajları (pms_pbx_messages.payload; misafirin rezervasyonlarına
     * bağlı kayıtlarda FIAS GN alanı boşaltılır), Simphony mesajları (pms_pos_messages.raw / parsed), giden olaylar (pms_outbox,
     * pms_webhook_deliveries) ve eski PMS aktarım hataları (pms_legacy_import_errors). Yanlışlıkla başka misafirin kaydına dokunmamak için
     * yalnız tam ad biçimleri aranır (soyad + ad; tek başına soyad değil).
     */
    /** Etkin durumlar: gelecek / bekleyen geliş ve konaklayan (HATA-132). */
    public const ACTIVE_STATUSES = ['confirmed', 'tentative', 'waitlist', 'inquiry', 'in_house'];

    /** HATA-132: profil (ya da ona birleştirilmiş profil) etkin bir rezervasyonda ana misafir ya da refakatçi (pms_reservation_guests) mi. */
    public function onActiveReservation(int $profileId): bool
    {
        $chain = ProfileMergeService::chainIds($profileId);   // Fidelio'da birleştirilenin rezervasyonu kendi profilinde kalır

        return DB::table('pms_reservations')->whereIn('profile_id', $chain)->whereIn('status', self::ACTIVE_STATUSES)->exists()
            || DB::table('pms_reservation_guests as g')->join('pms_reservations as r', 'r.id', '=', 'g.reservation_id')
                ->whereIn('g.profile_id', $chain)->whereIn('r.status', self::ACTIVE_STATUSES)->exists();
    }

    public function scrubInterfaceLogs(Profile $profile): int
    {
        $names = $this->nameVariants($profile);
        $resIds = DB::table('pms_reservations')->where('profile_id', $profile->id)->pluck('id');
        $changed = 0;
        $scrub = function (string $table, string $key, array $columns, $query) use ($names, &$changed) {
            if ($names === []) {
                return;
            }
            $query->where(function ($w) use ($columns, $names) {
                foreach ($columns as $c) {
                    foreach ($names as $n) {
                        Like::contains($w, $c, $n, 'or');
                    }
                }
            })->orderBy($key)->chunkById(200, function ($rows) use ($table, $key, $columns, $names, &$changed) {
                foreach ($rows as $row) {
                    $update = [];
                    foreach ($columns as $c) {
                        $clean = $row->{$c} === null ? null : str_ireplace($names, self::MASK, (string) $row->{$c});
                        if ($clean !== $row->{$c}) {
                            $update[$c] = $clean;
                        }
                    }
                    if ($update) {
                        $changed += DB::table($table)->where($key, $row->{$key})->update($update);
                    }
                }
            }, $key);
        };

        // Santral: misafirin rezervasyonlarına bağlı kayıtlarda GN (ad) alanı boşaltılır, kalan yerlerde ad aranır
        $interfaces = DB::table('pms_pbx_interfaces')->where('property_id', $profile->property_id)->pluck('id');
        DB::table('pms_pbx_messages')->whereIn('reservation_id', $resIds)->where('payload', 'like', '%GN%')->orderBy('id')
            ->chunkById(200, function ($rows) use (&$changed) {
                foreach ($rows as $row) {
                    $clean = (string) preg_replace('/\|GN[^|]*/', '|GN', (string) $row->payload);
                    if ($clean !== $row->payload) {
                        $changed += DB::table('pms_pbx_messages')->where('id', $row->id)->update(['payload' => $clean]);
                    }
                }
            });
        $scrub('pms_pbx_messages', 'id', ['payload'], DB::table('pms_pbx_messages')->whereIn('pbx_interface_id', $interfaces));
        $scrub('pms_pos_messages', 'id', ['raw', 'parsed'], DB::table('pms_pos_messages')->where('property_id', $profile->property_id));
        $changed += $this->scrubPosChecks($profile, $resIds);
        $scrub('pms_outbox', 'id', ['payload'], DB::table('pms_outbox'));
        $scrub('pms_webhook_deliveries', 'id', ['payload'], DB::table('pms_webhook_deliveries'));
        $scrub('pms_legacy_import_errors', 'id', ['payload'], DB::table('pms_legacy_import_errors'));

        return $changed;
    }

    /**
     * Simphony çeklerindeki "oda/SOYAD" biçimi (tam ad aramasına girmez): yalnız misafirin kendi rezervasyonlarının odalarında ve
     * tarih aralığında (konaklama ± 1 gün, o rezervasyona yazılan Simphony çeklerinin zamanı dahil) oda numarasını içeren mesajlarda
     * soyad (tam sözcük, harf duyarsız, ASCII biçimi dahil) maskelenir. Başka oda ya da tarihteki aynı soyada dokunulmaz.
     */
    private function scrubPosChecks(Profile $profile, Collection $resIds): int
    {
        $last = trim((string) $profile->last_name);
        if (mb_strlen($last) < 2 || $last === self::MASK || $resIds->isEmpty()) {
            return 0;
        }
        $variants = array_unique(array_filter([$last, Str::ascii($last, 'tr'), substr((string) json_encode($last), 1, -1)]));
        $pattern = '/(?<![\p{L}\p{N}])('.implode('|', array_map(fn ($v) => preg_quote($v, '/'), $variants)).')(?![\p{L}\p{N}])/iu';
        $changed = 0;
        foreach (DB::table('pms_reservations')->whereIn('id', $resIds)->get(['id', 'room_id', 'arrival_date', 'departure_date']) as $r) {
            $checks = DB::table('pms_pos_postings')->where('reservation_id', $r->id)->get(['room_number', 'created_at']);
            $roomIds = DB::table('pms_reservation_nights')->where('reservation_id', $r->id)->where('status', '!=', 'cancelled')->whereNotNull('room_id')->distinct()->pluck('room_id')->push($r->room_id)->filter();
            $rooms = DB::table('pms_rooms')->whereIn('id', $roomIds)->pluck('number')->merge($checks->pluck('room_number'))->map(fn ($n) => trim((string) $n))
                ->filter()->unique()->values();
            if ($rooms->isEmpty()) {
                continue;
            }
            $dates = $checks->pluck('created_at')->map(fn ($d) => substr((string) $d, 0, 10))->push((string) $r->arrival_date, (string) $r->departure_date)->filter()->sort()->values();
            $from = Carbon::parse($dates->first())->subDay()->startOfDay();
            $to = Carbon::parse($dates->last())->addDays(2)->startOfDay();
            DB::table('pms_pos_messages')->where('property_id', $profile->property_id)->whereBetween('created_at', [$from, $to])
                ->where(function ($w) use ($rooms) {
                    foreach ($rooms as $room) {
                        Like::contains($w, 'raw', $room.'/', 'or');
                    }
                })->orderBy('id')->chunkById(200, function ($rows) use ($pattern, &$changed) {
                    foreach ($rows as $row) {
                        $update = [];
                        foreach (['raw', 'parsed'] as $c) {
                            $clean = $row->{$c} === null ? null : (string) preg_replace($pattern, self::MASK, (string) $row->{$c});
                            if ($clean !== $row->{$c}) {
                                $update[$c] = $clean;
                            }
                        }
                        if ($update) {
                            $changed += DB::table('pms_pos_messages')->where('id', $row->id)->update($update);
                        }
                    }
                });
        }

        return $changed;
    }

    /** @return list<string> tam ad biçimleri (uzundan kısaya; JSON kaçışlı ve ASCII büyük harf biçimleri dahil) */
    private function nameVariants(Profile $profile): array
    {
        $first = trim((string) $profile->first_name);
        $last = trim((string) $profile->last_name);
        $base = array_filter([trim((string) $profile->display_name), $first !== '' && $last !== '' ? "{$first} {$last}" : null,
            $first !== '' && $last !== '' ? "{$last}, {$first}" : null, $first !== '' && $last !== '' ? "{$last} {$first}" : null,
            $last !== '' ? PbxService::formattedName($last, $first) : null]);
        $out = [];
        foreach ($base as $v) {
            foreach ([$v, Str::ascii($v, 'tr'), substr((string) json_encode($v), 1, -1)] as $x) {
                if (mb_strlen($x) >= 5 && ! str_starts_with($x, self::MASK)) {
                    $out[$x] = mb_strlen($x);
                }
            }
        }
        arsort($out);

        return array_map('strval', array_keys($out));
    }

    /**
     * Toplu anonimleştirme adayları: son konaklaması (ya da kaydı) $years yıldan eski, etkin rezervasyonu olmayan bireysel profiller.
     *
     * @return Collection<int, int>
     */
    public function candidates(int $propertyId, int $years): Collection
    {
        $limit = now()->subYears($years)->toDateString();
        $keeps = DB::table('pms_profiles')->where('property_id', $propertyId)->whereNotNull('merged_into_id')->distinct()->pluck('merged_into_id')->flip();

        return DB::table('pms_profiles as p')->where('p.property_id', $propertyId)->where('p.type', 'individual')->whereNull('p.merged_into_id')
            ->where('p.last_name', '!=', 'Anonim')->where('p.created_at', '<', $limit)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('pms_reservations as r')->whereColumn('r.profile_id', 'p.id')
                ->where(fn ($w) => $w->where('r.departure_date', '>=', $limit)->orWhereIn('r.status', self::ACTIVE_STATUSES)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('pms_reservation_guests as g')->join('pms_reservations as r', 'r.id', '=', 'g.reservation_id')
                ->whereColumn('g.profile_id', 'p.id')
                ->where(fn ($w) => $w->where('r.departure_date', '>=', $limit)->orWhereIn('r.status', self::ACTIVE_STATUSES)))
            ->orderBy('p.id')->pluck('p.id')
            ->reject(function ($id) use ($limit, $keeps) {   // birleştirilmiş profilde kalmış yakın tarihli konaklama da korur
                if (! $keeps->has($id)) {
                    return false;   // birleştirilmiş profili yok: aday başına sorgu yapılmaz
                }
                $merged = array_slice(ProfileMergeService::chainIds((int) $id), 1);
                $recent = fn ($q) => $q->where(fn ($w) => $w->where('r.departure_date', '>=', $limit)->orWhereIn('r.status', self::ACTIVE_STATUSES));

                return $merged && ($recent(DB::table('pms_reservations as r')->whereIn('r.profile_id', $merged))->exists()
                    || $recent(DB::table('pms_reservation_guests as g')->join('pms_reservations as r', 'r.id', '=', 'g.reservation_id')->whereIn('g.profile_id', $merged))->exists());
            })->values();
    }
}
