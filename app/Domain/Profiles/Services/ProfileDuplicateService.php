<?php

namespace App\Domain\Profiles\Services;

use App\Support\GlobalSettings;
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
    /** Ayar: yeni profilde ($editing = false) ya da düzenlemede kopya araması açık mı. */
    public static function enabled(int $propertyId, bool $editing): bool
    {
        return (bool) GlobalSettings::value($propertyId, 'profile', $editing ? 'check_duplicates_after_edit' : 'duplicate_search');
    }

    /**
     * @param  array{last_name?: ?string, first_name?: ?string, birth_date?: ?string, email?: ?string, phone?: ?string, mobile?: ?string, documents?: array}  $data
     * @return Collection<int, object{id: int, display_name: string, birth_date: ?string, nationality_code: ?string, reasons: list<string>}>
     */
    public function find(int $propertyId, string $type, array $data, ?int $exceptId = null): Collection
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
        $contacts = collect([Str::lower(trim((string) ($data['email'] ?? '')))])
            ->merge(collect([$data['phone'] ?? null, $data['mobile'] ?? null])->map(fn ($v) => preg_replace('/[^\d+]/', '', (string) $v))->filter(fn ($v) => strlen($v) >= 6))
            ->filter()->unique()->values();
        if ($contacts->isNotEmpty()) {
            $add($base()->whereIn('id', DB::table('pms_profile_communications')->whereIn('value_normalized', $contacts)->select('profile_id'))->limit(20)->get($cols), 'contact');
        }

        return $found->values();
    }
}
