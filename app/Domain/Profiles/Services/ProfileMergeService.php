<?php

namespace App\Domain\Profiles\Services;

use App\Domain\Profiles\Models\Profile;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Profil birleştirme (Fidelio Merge, Elektraweb mükerrer profil): aynı kişinin / firmanın iki kaydı tek kayıtta toplanır.
 *  - Adaylar: aynı tipte, aynı ad-soyad (büyük/küçük harf farkı yok), aynı soyad + doğum tarihi, aynı e-posta / telefon ya da aynı kimlik belgesi.
 *  - Birleştirme: bütün bağlantılar (rezervasyonlar — misafir / şirket / acenta / kaynak / grup, bloklar, folyo ödeyeni, faturalar, kayıtlar …)
 *    kalan profile taşınır; iletişim, adres ve belgelerden kalan profilde olmayanlar eklenir; kalan profildeki boş alanlar diğerinden doldurulur.
 *    Silinen profil "merged" olur ve merged_into_id ile kalan profili gösterir (listelerde görünmez, geri izlenebilir).
 */
class ProfileMergeService
{
    /** Profil alanları: kalan profilde boşsa diğerinden alınır. */
    private const FILL = ['title', 'salutation', 'letter_greeting', 'first_name', 'middle_name', 'gender', 'birth_date', 'birth_place', 'occupation', 'position',
        'department', 'wedding_date', 'nationality_code', 'language_code', 'vip_level_id', 'tax_office', 'tax_number', 'iata_code', 'commission_pct',
        'default_rate_code_id', 'default_market_segment_id', 'default_source_code_id', 'rsone_client_id', 'tax_exemption_id', 'commission_code_id'];

    /**
     * Özel işlenen tablolar (genel taşımaya girmez). Fidelio izleri kaynak profil başınadır ve kaynakta kalır (docs/06): kalan profilin
     * özeti kendisine birleşen bütün kaynakların toplamıdır (pms_legacy_profile_stats, pms_legacy_late_stays); alt kayıt izi kaynak
     * profilin son aktarımdaki hâlidir (pms_legacy_child_marks); taşınsaydı yinelenen satır silinir, toplam düşerdi.
     */
    private const SPECIAL = ['pms_profiles', 'pms_profile_communications', 'pms_profile_addresses', 'pms_profile_identities',
        'pms_legacy_profile_stats', 'pms_legacy_late_stays', 'pms_legacy_child_marks'];

    /**
     * Genel taşımayla (yinelenen satır silinerek) kalan profile geçtiği gözden geçirilmiş tablolar. pms_profiles'a bağlanan yeni tablo
     * bu listeye ya da SPECIAL'a bilinçli eklenir (test: test_every_table_referencing_profiles_is_reviewed_for_merge).
     */
    public const MOVE = ['pms_ar_accounts', 'pms_blocks', 'pms_bookings', 'pms_commissions', 'pms_currency_exchanges', 'pms_event_bookings', 'pms_folios',
        'pms_guest_registrations', 'pms_invoices', 'pms_legacy_stays', 'pms_lost_found', 'pms_luggage', 'pms_payment_tokens', 'pms_postings', 'pms_profile_marketing_codes',
        'pms_profile_memberships', 'pms_profile_negotiated_rates', 'pms_profile_preferences', 'pms_profile_relations', 'pms_profile_stats',
        'pms_reservation_guests', 'pms_reservations', 'pms_scan_inbox', 'pms_security_deposits', 'pms_turnaways', 'pms_vouchers'];

    /** @return list<string> pms_profiles'a bağlanan ama SPECIAL / MOVE'da olmayan tablolar */
    public static function unreviewedReferences(): array
    {
        $out = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (! str_starts_with($name, 'pms_') || in_array($name, self::SPECIAL, true) || in_array($name, self::MOVE, true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($name) as $fk) {
                if (($fk['foreign_table'] ?? '') === 'pms_profiles' || str_ends_with((string) ($fk['foreign_table'] ?? ''), '.pms_profiles')) {
                    $out[] = $name;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** Onay penceresinde sayılan bağlantılar: etiket => [[tablo, sütun], …] (SORU-48). Birleştirme bunların dışındaki bağlantıları da taşır. */
    private const PREVIEW = [
        'reservations' => [['pms_reservations', 'profile_id'], ['pms_reservations', 'company_profile_id'], ['pms_reservations', 'agent_profile_id'],
            ['pms_reservations', 'source_profile_id'], ['pms_reservations', 'group_profile_id']],
        'accompanying' => [['pms_reservation_guests', 'profile_id']],
        'blocks' => [['pms_blocks', 'profile_id'], ['pms_blocks', 'group_profile_id']],
        'folios' => [['pms_folios', 'payee_profile_id']],
        'invoices' => [['pms_invoices', 'bill_to_profile_id']],
        'ar_accounts' => [['pms_ar_accounts', 'profile_id']],
        'commissions' => [['pms_commissions', 'agent_profile_id']],
        'vouchers' => [['pms_vouchers', 'issued_to_profile_id']],
        'negotiated' => [['pms_profile_negotiated_rates', 'profile_id']],
        'memberships' => [['pms_profile_memberships', 'profile_id']],
        'preferences' => [['pms_profile_preferences', 'profile_id']],
        'communications' => [['pms_profile_communications', 'profile_id']],
        'addresses' => [['pms_profile_addresses', 'profile_id']],
        'identities' => [['pms_profile_identities', 'profile_id']],
        'legacy_stays' => [['pms_legacy_stays', 'profile_id']],
    ];

    /**
     * Birleşecek profilden taşınacak kayıt sayıları (yalnız sıfırdan büyükler).
     *
     * @param  list<int>  $profileIds
     * @return array<int, array<string, int>> profil => [etiket => sayı]
     */
    public static function preview(array $profileIds): array
    {
        $out = array_fill_keys($profileIds, []);
        $add = function ($counts, string $label) use (&$out) {
            foreach ($counts as $id => $n) {
                $out[$id][$label] = ($out[$id][$label] ?? 0) + (int) $n;
            }
        };
        foreach (self::PREVIEW as $label => $columns) {
            foreach ($columns as [$table, $column]) {
                $add(DB::table($table)->whereIn($column, $profileIds)->groupBy($column)->selectRaw("{$column} AS pid, COUNT(*) AS n")->pluck('n', 'pid'), $label);
            }
        }
        $add(DB::table('pms_attachments')->where('attachable_type', 'profile')->whereIn('attachable_id', $profileIds)->groupBy('attachable_id')
            ->selectRaw('attachable_id AS pid, COUNT(*) AS n')->pluck('n', 'pid'), 'attachments');

        return $out;
    }

    /** Cari (A/R) hesabı olan profiller. @param list<int> $profileIds @return list<int> */
    public static function withArAccount(array $profileIds): array
    {
        return DB::table('pms_ar_accounts')->whereIn('profile_id', $profileIds)->distinct()->pluck('profile_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return Collection<int, object> aday profiller ve eşleşme nedeni */
    public function candidates(Profile $profile): Collection
    {
        $base = fn () => DB::table('pms_profiles')->where('property_id', $profile->property_id)->where('type', $profile->type)
            ->where('id', '!=', $profile->id)->whereNull('merged_into_id')->whereNull('deleted_at');
        $found = collect();
        $add = function ($rows, string $reason) use ($found) {
            foreach ($rows as $row) {
                $found[$row->id] ??= (object) ['id' => $row->id, 'display_name' => $row->display_name, 'birth_date' => $row->birth_date, 'nationality_code' => $row->nationality_code, 'reasons' => []];
                $found[$row->id]->reasons[] = $reason;
            }
        };
        $cols = ['id', 'display_name', 'birth_date', 'nationality_code'];
        $add($base()->whereRaw('LOWER(display_name) = ?', [mb_strtolower($profile->display_name)])->limit(20)->get($cols), 'name');
        if ($profile->last_name && $profile->birth_date) {
            $add($base()->whereRaw('LOWER(last_name) = ?', [mb_strtolower($profile->last_name)])->whereDate('birth_date', $profile->birth_date->toDateString())->limit(20)->get($cols), 'birth_date');
        }
        $comms = DB::table('pms_profile_communications')->where('profile_id', $profile->id)->whereNotNull('value_normalized')->where('value_normalized', '!=', '')->pluck('value_normalized');
        if ($comms->isNotEmpty()) {
            $add($base()->whereIn('id', DB::table('pms_profile_communications')->whereIn('value_normalized', $comms)->select('profile_id'))->limit(20)->get($cols), 'contact');
        }
        $docs = DB::table('pms_profile_identities')->where('profile_id', $profile->id)->pluck('document_number_hash');
        if ($docs->isNotEmpty()) {
            $add($base()->whereIn('id', DB::table('pms_profile_identities')->whereIn('document_number_hash', $docs)->select('profile_id'))->limit(20)->get($cols), 'document');
        }
        $stays = DB::table('pms_reservations')->whereIn('profile_id', $found->keys())->groupBy('profile_id')->selectRaw('profile_id, COUNT(*) AS n')->pluck('n', 'profile_id');

        return $found->values()->map(function ($c) use ($stays) {
            $c->reasons = array_values(array_unique($c->reasons));
            $c->reservations = (int) ($stays[$c->id] ?? 0);

            return $c;
        });
    }

    /**
     * Profili ve rezervasyonlarını birlikte değiştiren işlemin (birleştirme, anonimleştirme) kilit sırası, Fidelio aktarımıyla aynı:
     * rezervasyonlar, sonra profiller, her adımda id sırasıyla. Ters sıra kilitlenme (1213) doğurur. İşlem içinde çağrılır.
     *
     * @param  list<int>  $profileIds
     */
    public static function lockWithReservations(array $profileIds): void
    {
        $ids = DB::table('pms_reservations')->where(function ($q) use ($profileIds) {
            foreach (['profile_id', 'company_profile_id', 'agent_profile_id', 'source_profile_id'] as $column) {
                $q->orWhereIn($column, $profileIds);
            }
        })->orderBy('id')->pluck('id')->all();
        foreach (array_chunk($ids, 500) as $part) {
            DB::table('pms_reservations')->whereIn('id', $part)->orderBy('id')->lockForUpdate()->pluck('id');
        }
        DB::table('pms_profiles')->whereIn('id', $profileIds)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /** $drop profilini $keep içine birleştirir. @return array<string, int> tablo => taşınan satır */
    public function merge(Profile $keep, Profile $drop, ?int $userId): array
    {
        if ($keep->id === $drop->id || (int) $keep->property_id !== (int) $drop->property_id) {
            throw new RuntimeException(__('pms.merge.same'));
        }
        if ($keep->type !== $drop->type) {
            throw new RuntimeException(__('pms.merge.type'));
        }
        if ($keep->merged_into_id || $drop->merged_into_id) {
            throw new RuntimeException(__('pms.merge.already'));
        }

        return DB::transaction(function () use ($keep, $drop, $userId) {
            self::lockWithReservations([$keep->id, $drop->id]);
            $moved = [];
            // Boş alanları doldur
            $fill = [];
            foreach (self::FILL as $field) {
                if (($keep->{$field} === null || $keep->{$field} === '') && $drop->{$field} !== null && $drop->{$field} !== '') {
                    $fill[$field] = $drop->getRawOriginal($field);
                }
            }
            if (isset($fill['tax_exemption_id'])) {
                $fill['tax_exemption_number'] = $drop->tax_exemption_number;   // SORU-13: muafiyet belge numarasıyla birlikte geçer
            }
            if ($drop->status === 'blacklisted' && $keep->status !== 'blacklisted') {
                $fill += ['status' => 'blacklisted', 'blacklist_reason' => $drop->blacklist_reason];
            }
            foreach (['marketing_consent', 'no_mailing', 'no_emailing'] as $flag) {
                if ($drop->{$flag} && ! $keep->{$flag}) {
                    $fill[$flag] = true;
                }
            }
            if ($fill) {
                $keep->update($fill + ['updated_by' => $userId]);
            }

            // İletişim: kalan profilde aynı değer yoksa taşı
            $have = DB::table('pms_profile_communications')->where('profile_id', $keep->id)->pluck('value_normalized')->filter()->all();
            $moved['pms_profile_communications'] = DB::table('pms_profile_communications')->where('profile_id', $drop->id)
                ->where(fn ($q) => $q->whereNull('value_normalized')->orWhereNotIn('value_normalized', $have ?: ['']))
                ->update(['profile_id' => $keep->id, 'is_primary' => false]);
            // Adres: kalan profilin adresi yoksa birincil olarak, varsa ek adres olarak
            $keepHasAddress = DB::table('pms_profile_addresses')->where('profile_id', $keep->id)->exists();
            $moved['pms_profile_addresses'] = DB::table('pms_profile_addresses')->where('profile_id', $drop->id)
                ->update(['profile_id' => $keep->id] + ($keepHasAddress ? ['is_primary' => false] : []));
            // Belgeler: aynı belge yoksa taşı
            $docs = DB::table('pms_profile_identities')->where('profile_id', $keep->id)->pluck('document_number_hash')->all();
            $moved['pms_profile_identities'] = DB::table('pms_profile_identities')->where('profile_id', $drop->id)->whereNotIn('document_number_hash', $docs ?: [''])
                ->update(['profile_id' => $keep->id]);

            // HATA-60: anlaşmalı fiyat — kalan profilde aynı fiyat kodu için çakışan aralık varsa kalanınki geçerli, düşenin satırı silinir (denetimde)
            $moved['pms_profile_negotiated_rates.dropped'] = $this->dropOverlappingNegotiated($keep, $drop->id);

            // Diğer bütün bağlantılar: pms_profiles'a işaret eden yabancı anahtarlar
            // Kalan profilde aynı kayıt zaten varsa (aynı rezervasyonda iki kişi, aynı üyelik) yalnız o yineleyen satır silinir, gerisi taşınır
            // (HATA-14: önceden tablodaki bütün satırlar siliniyordu). İstatistikler toplanır.
            // Silinen satırların tamamı birleştirme kaydına yazılır. keep ↔ drop bağlantısı taşınınca değişeceği için önceden okunur
            $deleted = [];
            $keepDeleted = function (array $rows) use (&$deleted) {
                foreach ($rows as $table => $list) {
                    $deleted[$table] = array_values(array_unique(array_merge($deleted[$table] ?? [], $list), SORT_REGULAR));
                }
            };
            $keepDeleted(DeletedRows::snapshot(DB::table('pms_profile_relations')->whereIn('profile_id', [$keep->id, $drop->id])->whereIn('related_profile_id', [$keep->id, $drop->id])));
            foreach ($this->references() as [$table, $column]) {
                if ($table === 'pms_profile_stats') {
                    if (DB::table($table)->where('profile_id', $drop->id)->exists()) {   // toplanmadan önceki iki satır
                        $keepDeleted(DeletedRows::snapshot(DB::table($table)->whereIn('profile_id', [$keep->id, $drop->id])->orderBy('profile_id')));
                    }
                    $n = $this->mergeStats($keep->id, $drop->id);
                } else {
                    $keepDeleted($this->dropDuplicates($table, $column, $keep->id, $drop->id));
                    $n = DB::table($table)->where($column, $drop->id)->update([$column => $keep->id]);
                }
                if ($n) {
                    $moved[$table.'.'.$column] = $n;
                }
            }
            // Dosyalar (kimlik fotokopisi …) yabancı anahtarsız bağlıdır (attachable_type / id): silinmişler de taşınır
            $moved['pms_attachments'] = DB::table('pms_attachments')->where('attachable_type', 'profile')->where('attachable_id', $drop->id)->update(['attachable_id' => $keep->id]);
            // keep ↔ drop bağlantısı keep → keep olmaz
            DB::table('pms_profile_relations')->where('profile_id', $keep->id)->whereColumn('profile_id', 'related_profile_id')->delete();
            $left = [DB::table('pms_profile_communications')->where('profile_id', $drop->id), DB::table('pms_profile_identities')->where('profile_id', $drop->id)];
            $keepDeleted(DeletedRows::snapshot(...$left));   // kalan profilde aynısı olan iletişim ve belgeler
            foreach ($left as $q) {
                $q->delete();
            }

            $drop->update(['merged_into_id' => $keep->id, 'merged_at' => now(), 'status' => 'merged', 'updated_by' => $userId]);
            Audit::recordOrFail('profile', $keep->id, 'merged', ['merged_profile' => $drop->id, 'name' => $drop->display_name] + $deleted, $moved, null, $keep->property_id);

            return array_filter($moved);
        });
    }

    private function dropOverlappingNegotiated(Profile $keep, int $dropId): int
    {
        $dropped = 0;
        foreach (DB::table('pms_profile_negotiated_rates')->where('profile_id', $dropId)->orderBy('id')->get() as $row) {
            $overlap = DB::table('pms_profile_negotiated_rates')->where('profile_id', $keep->id)->where('rate_code_id', $row->rate_code_id)
                ->when($row->valid_from, fn ($q) => $q->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $row->valid_from)))
                ->when($row->valid_to, fn ($q) => $q->where(fn ($w) => $w->whereNull('valid_from')->orWhere('valid_from', '<=', $row->valid_to)))->exists();
            if ($overlap) {
                DB::table('pms_profile_negotiated_rates')->where('id', $row->id)->delete();
                Audit::recordOrFail('profile', $keep->id, 'negotiated_rate_removed', (array) $row, null, 'merge: profil '.$dropId.' (kalan profilde çakışan aralık)', $keep->property_id);
                $dropped++;
            }
        }

        return $dropped;
    }

    /**
     * Düşen profilin, kalan profilde benzersiz anahtarın geri kalanı aynı olan satırlarını siler (yalnız çakışanlar).
     *
     * @return array<string, list<array<string, mixed>>> silinen satırlar
     */
    private function dropDuplicates(string $table, string $column, int $keepId, int $dropId): array
    {
        $deleted = [];
        $drop = function ($q) use (&$deleted, $table) {
            array_push($deleted, ...(DeletedRows::snapshot($q)[$table] ?? []));
            $q->delete();
        };
        foreach (Schema::getIndexes($table) as $index) {
            if (! ($index['unique'] ?? false) || ! in_array($column, $index['columns'], true)) {
                continue;
            }
            $others = array_values(array_diff($index['columns'], [$column]));
            if (! $others) {
                if (DB::table($table)->where($column, $keepId)->exists()) {
                    $drop(DB::table($table)->where($column, $dropId));
                }

                continue;
            }
            foreach (DB::table($table)->where($column, $dropId)->get($others) as $row) {
                $key = array_combine($others, array_map(fn ($c) => $row->{$c}, $others));
                $match = fn ($q) => collect($key)->each(fn ($v, $c) => $v === null ? $q->whereNull($c) : $q->where($c, $v));
                if (DB::table($table)->where($column, $keepId)->where($match)->exists()) {
                    $drop(DB::table($table)->where($column, $dropId)->where($match));
                }
            }
        }

        return $deleted ? [$table => $deleted] : [];
    }

    /** Konaklama istatistikleri: kalan profile eklenir (ilk / son konaklama genişler), düşen profilin satırı silinir. */
    private function mergeStats(int $keepId, int $dropId): int
    {
        $drop = DB::table('pms_profile_stats')->where('profile_id', $dropId)->first();
        if (! $drop) {
            return 0;
        }
        $keep = DB::table('pms_profile_stats')->where('profile_id', $keepId)->first();
        if (! $keep) {
            return DB::table('pms_profile_stats')->where('profile_id', $dropId)->update(['profile_id' => $keepId]);
        }
        $min = fn ($a, $b) => $a && $b ? min($a, $b) : ($a ?: $b);
        $max = fn ($a, $b) => $a && $b ? max($a, $b) : ($a ?: $b);
        $sum = [];
        foreach (['stays', 'nights', 'room_revenue', 'other_revenue', 'total_revenue', 'cancellations', 'no_shows'] as $c) {
            $sum[$c] = $keep->{$c} + $drop->{$c};
        }
        DB::table('pms_profile_stats')->where('profile_id', $keepId)->update($sum + [
            'first_stay_date' => $min($keep->first_stay_date, $drop->first_stay_date), 'last_stay_date' => $max($keep->last_stay_date, $drop->last_stay_date),
            'updated_at' => now(),
        ]);
        DB::table('pms_profile_stats')->where('profile_id', $dropId)->delete();

        return 1;
    }

    /** @return list<array{0: string, 1: string}> pms_profiles'a işaret eden (tablo, kolon) çiftleri */
    private function references(): array
    {
        $refs = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            if (! str_starts_with($name, 'pms_') || in_array($name, self::SPECIAL, true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($name) as $fk) {
                if (($fk['foreign_table'] ?? '') === 'pms_profiles' || str_ends_with((string) ($fk['foreign_table'] ?? ''), '.pms_profiles')) {
                    foreach ($fk['columns'] as $column) {
                        $refs[] = [$name, $column];
                    }
                }
            }
        }
        // pms_profiles içindeki bağlantılar (ana iletişim kişisi); merged_into_id hariç
        $refs[] = ['pms_profiles', 'primary_contact_profile_id'];

        return $refs;
    }
}
