<?php

namespace App\Domain\Migration;

use Illuminate\Support\Facades\DB;

/**
 * Profil alt kayıtlarının aktarım izi (inceleme 3). Aktarım bir türü yazdıktan sonra RS PMS'teki hâlin özetini saklar; bir sonraki
 * aktarımda özet tutmuyorsa tür RS PMS'te değişmiştir (personel düzenlemesi, silme, tarama, birleştirme, API) ve yazılmaz. Yazma
 * yerlerinin işaret koymasına dayanmaz: hangi yoldan değişirse değişsin yakalanır.
 */
class LegacyChildMarks
{
    /** tür → [tablo, süzgeç kolonu, süzgeç değeri, özetlenen kolonlar] */
    private const KINDS = [
        'address' => ['pms_profile_addresses', null, null, ['id', 'type', 'is_primary', 'line1', 'line2', 'line3', 'city', 'postal_code', 'state', 'country_code']],
        'documents' => ['pms_profile_identities', null, null, ['id', 'document_type', 'document_number_hash', 'issuing_country', 'expiry_date']],
        'memberships' => ['pms_profile_memberships', null, null, ['id', 'membership_type_id', 'number', 'level']],
        'relations' => ['pms_profile_relations', null, null, ['id', 'related_profile_id', 'relation']],
    ];

    /** Aktarım bu türü yazabilir mi: iz yoksa (ilk aktarım) ya da RS PMS'teki hâl son aktarımla aynıysa. */
    public function writable(int $profileId, string $kind): bool
    {
        $mark = $this->mark($profileId, $kind);

        return $mark === null || $mark === $this->hash($profileId, $kind);
    }

    /** Yazdıktan sonra: RS PMS'teki hâli iz olarak sakla. */
    public function save(int $profileId, string $kind): void
    {
        $hash = $this->hash($profileId, $kind);
        DB::table('pms_legacy_child_marks')->updateOrInsert(['profile_id' => $profileId, 'kind' => $kind], ['hash' => $hash, 'updated_at' => now()]);
    }

    /** Bu tür için iz var mı (yoksa: ilk aktarım ya da iz öncesi aktarılmış profil). */
    public function marked(int $profileId, string $kind): bool
    {
        return $this->mark($profileId, $kind) !== null;
    }

    /**
     * İz yoksa şimdiki hâli iz yap (yeni profil: aktarım bu türü yazmasa da sonradan personelin eklediği korunur). İz öncesi aktarılmış
     * profilde ($fresh false) yalnız tür RS PMS'te boşsa: dolu değer Fidelio'yla karşılaştırılmadan iz olmaz (eski 3).
     */
    public function init(int $profileId, string $kind, bool $fresh = true): void
    {
        if ($this->mark($profileId, $kind) === null && ($fresh || $this->hash($profileId, $kind) === sha1('[]'))) {
            $this->save($profileId, $kind);
        }
    }

    public function hash(int $profileId, string $kind): string
    {
        [$table, $column, $value, $columns] = str_starts_with($kind, 'comm_')
            ? ['pms_profile_communications', 'type', substr($kind, 5), ['id', 'type', 'value', 'is_primary']]
            : self::KINDS[$kind];
        $q = DB::table($table)->where('profile_id', $profileId)->orderBy('id');
        if ($column) {
            $q->where($column, $value);
        }

        return sha1(json_encode($q->get($columns)->map(fn ($r) => array_map(fn ($v) => $v === null ? null : (string) $v, (array) $r))->all()));
    }

    /** Önbelleksiz: parti geri alınırsa iz de geri alınır, yeniden denemede bayat iz kalmaz. */
    private function mark(int $profileId, string $kind): ?string
    {
        return DB::table('pms_legacy_child_marks')->where('profile_id', $profileId)->where('kind', $kind)->value('hash');
    }
}
