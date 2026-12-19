<?php

namespace App\Domain\Profiles\Services;

use App\Support\GlobalSettings;
use App\Support\Phone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * HATA-122: profil kopya araması (Suite8 duplicate search). Genel ayarlar → Profil: "duplicate_search" (yeni profil) ve
 * "check_duplicates_after_edit" (düzenleme). Ölçütler: kimlik / pasaport no özeti, soyad + ad + doğum tarihi, e-posta / telefon.
 * Ekranlar adayları gösterir; kullanıcı var olanı seçer ya da "yine de kaydet" der.
 */
class ProfileDuplicateService
{
    /** Baş harf adayları (aksanlı biçimler aynı harf sayılır). */
    private const INITIALS = ['i' => ['i', 'ı', 'İ', 'I'], 's' => ['s', 'ş'], 'g' => ['g', 'ğ'], 'c' => ['c', 'ç'], 'o' => ['o', 'ö'], 'u' => ['u', 'ü']];

    /** Ayar: yeni profilde ($editing = false) ya da düzenlemede kopya araması açık mı. */
    public static function enabled(int $propertyId, bool $editing): bool
    {
        return (bool) GlobalSettings::value($propertyId, 'profile', $editing ? 'check_duplicates_after_edit' : 'duplicate_search');
    }

    /** SORU-29 (Varsayılan (Suite8)): rezervasyondan yeni misafirde soyad + ad eşleşmesi de aday gösterir (Genel ayarlar → Profil). */
    public static function nameOnly(int $propertyId): bool
    {
        return (bool) GlobalSettings::value($propertyId, 'profile', 'duplicate_search_name_only');
    }

    /** Büyük / küçük harf ve Türkçe aksan duyarsız ad ("ÖZTÜRK" = "ozturk", "Işık" = "isik"). */
    public static function fold(?string $value): string
    {
        $value = strtr(trim((string) $value), ['İ' => 'i', 'I' => 'i', 'ı' => 'i']);

        return Str::lower(Str::ascii(mb_strtolower($value)));
    }

    /**
     * @param  array{last_name?: ?string, first_name?: ?string, company_name?: ?string, birth_date?: ?string, email?: ?string, phone?: ?string, mobile?: ?string, documents?: array}  $data
     * @return Collection<int, object{id: int, display_name: string, birth_date: ?string, nationality_code: ?string, reasons: list<string>}>
     */
    public function find(int $propertyId, string $type, array $data, ?int $exceptId = null, bool $byName = false): Collection
    {
        $base = fn () => DB::table('pms_profiles')->where('property_id', $propertyId)->where('type', $type)
            ->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->whereNull('merged_into_id')->whereNull('deleted_at');
        $cols = ['id', 'display_name', 'birth_date', 'nationality_code'];
        $found = collect();
        $add = function ($rows, string $reason) use ($found) {
            foreach ($rows as $row) {
                $found[$row->id] ??= (object) ['id' => (int) $row->id, 'display_name' => $row->display_name, 'birth_date' => $row->birth_date,
                    'nationality_code' => $row->nationality_code, 'reasons' => []];
                $found[$row->id]->reasons = array_values(array_unique([...$found[$row->id]->reasons, $reason]));
            }
        };

        $hashes = collect($data['documents'] ?? [])->pluck('number')->map(fn ($n) => trim((string) $n))->filter()->map(fn ($n) => ProfileService::documentHash($n))->unique();
        if ($hashes->isNotEmpty()) {
            $add($base()->whereIn('id', DB::table('pms_profile_identities')->whereIn('document_number_hash', $hashes)->select('profile_id'))->limit(20)->get($cols), 'document');
        }
        $last = mb_strtolower(trim((string) ($data['last_name'] ?? '')));
        $first = mb_strtolower(trim((string) ($data['first_name'] ?? '')));
        if ($last !== '' && ! empty($data['birth_date'])) {
            $add($base()->whereRaw('LOWER(last_name) = ?', [$last])->when($first !== '', fn ($q) => $q->whereRaw('LOWER(first_name) = ?', [$first]))
                ->whereDate('birth_date', substr((string) $data['birth_date'], 0, 10))->limit(20)->get($cols), 'birth_date');
        }
        // SORU-29: soyad + ad (ikisi de yazılmışsa), aksan / harf duyarsız; aday baş harf ve uzunlukla daraltılır, eşitlik PHP'de
        if ($byName && $last !== '' && $first !== '') {
            $len = DB::connection()->getDriverName() === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH';
            $initials = fn (string $name) => collect(self::INITIALS[self::fold(mb_substr($name, 0, 1))] ?? [mb_substr($name, 0, 1)])
                ->flatMap(fn ($c) => [$c, mb_strtoupper($c), mb_strtolower($c)])->unique()->values()->all();
            $rows = $base()->whereIn(DB::raw('SUBSTR(last_name, 1, 1)'), $initials($last))->whereRaw($len.'(last_name) = ?', [mb_strlen($last)])
                ->whereIn(DB::raw('SUBSTR(first_name, 1, 1)'), $initials($first))->whereRaw($len.'(first_name) = ?', [mb_strlen($first)])
                ->limit(200)->get([...$cols, 'last_name', 'first_name']);
            $add($rows->filter(fn ($r) => self::fold($r->last_name) === self::fold($last) && self::fold($r->first_name) === self::fold($first))->take(20), 'name');
        }
        // H2-2 (Varsayılan (Suite8)): şirket / acente / kaynak / grup profilinde ad (company_name) aynı ölçütle
        $company = trim((string) ($data['company_name'] ?? ''));
        if ($byName && $company !== '' && ! in_array($type, ProfileService::PERSON_TYPES, true)) {
            $len = DB::connection()->getDriverName() === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH';
            $first = mb_substr($company, 0, 1);
            $initials = collect(self::INITIALS[self::fold($first)] ?? [$first])->flatMap(fn ($c) => [$c, mb_strtoupper($c), mb_strtolower($c)])->unique()->values()->all();
            $rows = $base()->whereIn(DB::raw('SUBSTR(company_name, 1, 1)'), $initials)->whereRaw($len.'(company_name) = ?', [mb_strlen($company)])
                ->limit(200)->get([...$cols, 'company_name']);
            $add($rows->filter(fn ($r) => self::fold($r->company_name) === self::fold($company))->take(20), 'name');
        }
        $contacts = collect([Str::lower(trim((string) ($data['email'] ?? '')))])
            ->merge(collect([$data['phone'] ?? null, $data['mobile'] ?? null])->map(fn ($v) => Phone::normalize((string) $v, $propertyId))->filter(fn ($v) => strlen($v) >= 6))   // Düşük (c)
            ->filter()->unique()->values();
        if ($contacts->isNotEmpty()) {
            $add($base()->whereIn('id', DB::table('pms_profile_communications')->whereIn('value_normalized', $contacts)->select('profile_id'))->limit(20)->get($cols), 'contact');
        }

        return $found->values();
    }
}
