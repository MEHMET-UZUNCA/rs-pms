<?php

namespace App\Domain\Profiles\Services;

use App\Domain\Core\Models\Property;
use App\Domain\Profiles\Models\Profile;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use App\Support\PlainData;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Profil kaydı (Fidelio Customer Relation → Profiles): bireysel misafir, şirket, acenta, kaynak, grup.
 * Görünen ad: bireyselde "Soyad, Ad", diğerlerinde firma adı. Birincil adres ve iletişim bilgileri (telefon, cep, e-posta) profille birlikte kaydedilir.
 */
class ProfileService
{
    public const TYPES = ['individual', 'company', 'travel_agent', 'source', 'vendor', 'meeting_planner', 'booker', 'contact', 'group'];

    /** Adı soyadıyla tutulan profil türleri (geri kalanı firma adıyla). */
    public const PERSON_TYPES = ['individual', 'booker', 'contact'];

    /** @var array<string, string>|null */
    private static ?array $typeNames = null;

    /** Profil türünün adı: Ayarlar → Kod tabloları → Profil tipleri'ndeki ad, yoksa dil dosyası. */
    public static function typeName(string $kind): string
    {
        if (self::$typeNames === null) {
            $property = app()->bound(Property::class) ? app(Property::class)->id : null;
            self::$typeNames = $property ? DB::table('pms_profile_types')->where('property_id', $property)->where('is_active', true)
                ->orderByDesc('sort')->pluck('name', 'kind')->all() : [];
        }

        return self::$typeNames[$kind] ?? __('pms.prof.types.'.$kind);
    }

    /**
     * Profil ekranının sekmeleri: etkin profil tipleri (sıralı), ayrıca listede olmayıp profili bulunan türler.
     *
     * @param  array<string, int>|Collection<string, int>  $counts
     * @return list<string>
     */
    public static function visibleTypes(int $propertyId, $counts): array
    {
        $kinds = DB::table('pms_profile_types')->where('property_id', $propertyId)->where('is_active', true)->orderBy('sort')->orderBy('id')->pluck('kind')
            ->filter(fn ($k) => in_array($k, self::TYPES, true))->unique()->values()->all();
        if (! $kinds) {
            $kinds = ['individual', 'company', 'travel_agent', 'source', 'group'];
        }
        foreach (self::TYPES as $t) {
            if (! in_array($t, $kinds, true) && (int) ($counts[$t] ?? 0) > 0) {
                $kinds[] = $t;
            }
        }

        return $kinds;
    }

    public static function forgetTypeNames(): void
    {
        self::$typeNames = null;
    }

    public const COMMUNICATIONS = ['phone', 'mobile', 'email'];

    /** Fidelio More Fields → Personal Documents belge tipleri. */
    public const DOCUMENT_TYPES = ['passport', 'id_card', 'kktc_id', 'tc_id', 'driving_license'];

    /**
     * Belge numarası aramada kullanılan özet (büyük harf, boşluksuz). Güvenlik G-4: APP_KEY'e bağlı HMAC — düz SHA-256 olsaydı 11 haneli
     * kimlik numaraları veritabanı sızarsa denenerek bulunabilirdi. APP_KEY değişirse `pms:rehash-documents` özetleri yeniden hesaplar.
     */
    public static function documentHash(string $number): string
    {
        return hash_hmac('sha256', mb_strtoupper(preg_replace('/\s+/', '', $number)), 'pms-document|'.config('app.key'));
    }

    /**
     * Ad ile başından arama + (EKSIK-51 / 54) tam TC kimlik / pasaport no eşleşmesi: numara şifreli tutulur, özeti aranır (dizinli).
     * Rezervasyon kartının ve bağlantı aramasının misafir kutusu ile profil listesi aynı kuralı kullanır.
     */
    public static function whereNameOrDocument(\Illuminate\Contracts\Database\Query\Builder $w, string $q): void
    {
        \App\Support\Like::prefix(\App\Support\Like::prefix($w, 'display_name', $q), 'last_name', $q, 'or');
        if (self::looksLikeDocument($q)) {
            $w->orWhereIn('id', DB::table('pms_profile_identities')->where('document_number_hash', self::documentHash($q))->select('profile_id'));
        }
    }

    /**
     * Bütün belge özetlerini şimdiki anahtarla yeniden hesaplar. Şifreli kalmış ve çözülemeyen satır atlanır.
     *
     * @return array{updated: int, failed: int}
     */
    public static function rehashDocuments(): array
    {
        $result = ['updated' => 0, 'failed' => 0];
        DB::table('pms_profile_identities')->orderBy('id')->select(['id', 'document_number', 'document_number_hash'])->chunkById(500, function ($rows) use (&$result) {
            foreach ($rows as $row) {
                $number = PlainData::read($row->document_number);
                if ($number === '') {   // şifreli kalmış, anahtar değişmiş
                    $result['failed']++;

                    continue;
                }
                $hash = self::documentHash($number);
                if ($hash !== $row->document_number_hash) {
                    DB::table('pms_profile_identities')->where('id', $row->id)->update(['document_number_hash' => $hash]);
                    $result['updated']++;
                }
            }
        });

        return $result;
    }

    /**
     * Dışarıdan gelen belge (Fidelio aktarımı, tarama): aynı numara varsa eklenmez; aynı türde okunamayan (anahtar değişmiş) numara
     * varsa yenisiyle değiştirilir, yoksa eklenir. Eklendi / değişti → true.
     *
     * @param  array<string, mixed>  $extra  issuing_country, expiry_date …
     */
    public static function storeDocument(int $profileId, string $type, string $number, array $extra = []): bool
    {
        $hash = self::documentHash($number);
        if (ProfileAnonymizer::isAnonymized($profileId)   // KVKK: anonimleştirilmiş profile belge yazılmaz (aktarım, tarama)
            || DB::table('pms_profile_identities')->where('profile_id', $profileId)->where('document_number_hash', $hash)->exists()) {
            return false;
        }
        $values = ['document_type' => $type, 'document_number' => $number, 'document_number_hash' => $hash, 'updated_at' => now()] + $extra;
        $lost = DB::table('pms_profile_identities')->where('profile_id', $profileId)->where('document_type', $type)->orderBy('id')->get(['id', 'document_number'])
            ->first(fn ($d) => PlainData::unreadable($d->document_number));
        $lost
            ? DB::table('pms_profile_identities')->where('id', $lost->id)->update($values)
            : DB::table('pms_profile_identities')->insert($values + ['profile_id' => $profileId, 'created_at' => now()]);

        return true;
    }

    public static function looksLikeDocument(string $q): bool
    {
        return (bool) preg_match('/\d/', $q) && mb_strlen(preg_replace('/\s+/', '', $q)) >= 5;
    }

    /**
     * Profilin kişisel belgeleri (numara düz, docs/27 §27.9; özet aramada kullanılır).
     *
     * @return list<array{id: int, type: string, number: string}>
     */
    public function documents(Profile $profile): array
    {
        return DB::table('pms_profile_identities')->where('profile_id', $profile->id)->orderBy('id')->get(['id', 'document_type', 'document_number'])
            ->map(fn ($d) => ['id' => (int) $d->id, 'type' => $d->document_type, 'number' => PlainData::read($d->document_number),
                'unreadable' => PlainData::unreadable($d->document_number)])->all();
    }

    /**
     * Birincil adres ekrandaki gibi kaydedilir (Suite8): boşaltılan alan boşalır, hepsi boşsa adres silinir. Boşaltılan ya da silinen adresin
     * eski hâli silme izine yazılır. Fidelio aktarımı değişen adrese yazmaz (LegacyChildMarks), silinen geri gelmez.
     *
     * @param  array<string, mixed>  $address  ekrandan gelen alanlar; boşu null
     */
    private function saveAddress(Profile $profile, array $address): void
    {
        $primary = $profile->addresses()->where('is_primary', true)->first() ?? $profile->addresses()->first();
        $filled = array_filter($address, fn ($v) => $v !== null);
        if (! $primary) {
            $filled && $profile->addresses()->create($filled + ['type' => 'home', 'is_primary' => true]);

            return;
        }
        $row = DB::table('pms_profile_addresses')->where('id', $primary->id);
        if (! $filled) {
            DeletedRows::of('profile', $profile->id, (int) $profile->property_id, $row);

            return;
        }
        if (array_keys($filled) === ['country_code']) {
            $address += ['line3' => null];   // yalnız ülke kaldı: ekranda görünmeyen üçüncü satır da eski adrestendir
        }
        if (array_filter($address, fn ($v, $k) => $v === null && (string) $primary->{$k} !== '', ARRAY_FILTER_USE_BOTH)) {
            Audit::recordOrFail('profile', $profile->id, 'row_deleted', DeletedRows::snapshot($row), null, null, (int) $profile->property_id);
        }
        $primary->update($address + ['is_primary' => true]);
    }

    /**
     * @param  array<string, mixed>  $data  profil alanları + address[...] + phone / mobile / email
     */
    public function save(int $propertyId, array $data, ?Profile $profile, ?int $userId): Profile
    {
        return DB::transaction(function () use ($propertyId, $data, $profile, $userId) {
            if ($profile) {   // Fidelio aktarımıyla aynı sıra: önce profil satırı, sonra alt kayıtlar (inceleme A2)
                DB::table('pms_profiles')->where('id', $profile->id)->lockForUpdate()->value('id');
            }
            $address = array_map(fn ($v) => $v === '' ? null : $v, (array) ($data['address'] ?? []));
            $comms = array_intersect_key($data, array_flip(self::COMMUNICATIONS));
            $documents = array_key_exists('documents', $data) ? $data['documents'] : null;
            unset($data['address'], $data['phone'], $data['mobile'], $data['email'], $data['documents']);

            $data['display_name'] = in_array($data['type'], self::PERSON_TYPES, true)
                ? trim(($data['last_name'] ?? '').(($data['first_name'] ?? '') !== '' ? ', '.$data['first_name'] : ''), ', ')
                : (string) ($data['company_name'] ?? '');
            if (($data['marketing_consent'] ?? false) && ! $profile?->marketing_consent) {
                $data['marketing_consent_at'] = now();
                $data['marketing_consent_source'] = 'front_office';
            }

            if ($profile) {
                $profile->update($data + ['updated_by' => $userId]);
            } else {
                $profile = Profile::create($data + ['property_id' => $propertyId, 'created_by' => $userId]);
            }

            // Birincil adres
            $this->saveAddress($profile, $address);

            // Birincil iletişim bilgileri: her tür için bir kayıt
            foreach (self::COMMUNICATIONS as $type) {
                $value = trim((string) ($comms[$type] ?? ''));
                $row = $profile->communications()->where('type', $type)->orderByDesc('is_primary')->orderBy('id')->first();
                if ($value === '') {
                    $row && DeletedRows::of('profile', $profile->id, (int) $profile->property_id, DB::table('pms_profile_communications')->where('id', $row->id));

                    continue;
                }
                $values = ['value' => $value, 'value_normalized' => $type === 'email' ? Str::lower($value) : \App\Support\Phone::normalize($value, $profile->property_id), 'is_primary' => true];
                $row ? $row->update($values) : $profile->communications()->create($values + ['type' => $type]);
            }

            if ($documents !== null) {
                $this->saveDocuments($profile, $documents);
            }

            return $profile->fresh(['addresses', 'communications']);
        });
    }

    /**
     * Personal Documents: satırda id varsa güncellenir, listede olmayan eski belgeler silinir, boş numaralı satır atlanır.
     *
     * @param  list<array{id?: int|string|null, type?: string|null, number?: string|null}>  $rows
     */
    private function saveDocuments(Profile $profile, array $rows): void
    {
        $keep = [];
        foreach ($rows as $row) {
            $number = trim((string) ($row['number'] ?? ''));
            $existing = (int) ($row['id'] ?? 0);
            if ($number === '' && $existing && PlainData::unreadable(DB::table('pms_profile_identities')->where('id', $existing)->where('profile_id', $profile->id)->value('document_number'))) {
                $keep[] = $existing;   // okunamayan numara boş form değeriyle silinmez (docs/27 §27.9)

                continue;
            }
            if ($number === '' || ! in_array($row['type'] ?? null, self::DOCUMENT_TYPES, true)) {
                continue;
            }
            $values = ['document_type' => $row['type'], 'document_number' => $number, 'document_number_hash' => self::documentHash($number), 'updated_at' => now()];
            $id = (int) ($row['id'] ?? 0);
            if ($id && DB::table('pms_profile_identities')->where('id', $id)->where('profile_id', $profile->id)->exists()) {
                DB::table('pms_profile_identities')->where('id', $id)->update($values);
            } else {
                $id = DB::table('pms_profile_identities')->insertGetId($values + ['profile_id' => $profile->id, 'created_at' => now()]);
            }
            $keep[] = $id;
        }
        DeletedRows::of('profile', $profile->id, (int) $profile->property_id, DB::table('pms_profile_identities')->where('profile_id', $profile->id)->whereNotIn('id', $keep ?: [0]));
    }
}
