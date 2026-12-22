<?php

namespace App\Domain\Profiles\Services;

use App\Domain\Profiles\Models\Profile;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Profil ekleri (Suite8 Profile → Preferences, Links, Membership Cards, Negotiated Rates, Marketing Info):
 * tercihler (özel istek kodları; rezervasyona kopyalanır), profil bağlantıları, üyelik kartları, anlaşmalı fiyatlar
 * (rezervasyonda firma / acente / misafir profiline göre önerilir ve denetlenir), pazarlama kodları.
 */
class ProfileExtrasService
{
    public const RELATIONS = ['employee_of', 'booker_for', 'family', 'spouse', 'child', 'assistant'];

    /** Firma tarafına bağlanan ilişkiler: hedef kişi profili olamaz. */
    public const FIRM_RELATIONS = ['employee_of', 'booker_for'];

    /** H2-7: bağlantı türünün kabul ettiği karşı profil türleri (null = hepsi); seçici ve kayıt aynı kuralla. */
    public static function excludedTypes(?string $relation): array
    {
        return in_array($relation, self::FIRM_RELATIONS, true) ? ProfileService::PERSON_TYPES : [];
    }

    public const MEMBERSHIP_ROLES = ['loyalty', 'ar_number', 'iata', 'vat', 'corporate_id', 'other'];

    public function data(Profile $p): array
    {
        $bd = DB::table('pms_properties')->where('id', $p->property_id)->value('current_business_date');

        return [
            'preferences' => DB::table('pms_profile_preferences as pp')->join('pms_special_requests as s', 's.id', '=', 'pp.special_request_id')
                ->where('pp.profile_id', $p->id)->orderBy('s.code')->get(['pp.id', 'pp.note', 's.code', 's.name', 's.category']),
            'relations' => $this->relations($p),
            'memberships' => DB::table('pms_profile_memberships as m')->join('pms_membership_types as t', 't.id', '=', 'm.membership_type_id')
                ->where('m.profile_id', $p->id)->orderBy('t.code')->get(['m.id', 'm.number', 'm.level', 'm.valid_until', 't.code', 't.name', 't.role'])
                ->each(function ($m) use ($bd): void {
                    $m->expired = $m->valid_until && substr((string) $m->valid_until, 0, 10) < substr((string) $bd, 0, 10);   // HATA-63: iş gününe göre
                }),
            'negotiated' => DB::table('pms_profile_negotiated_rates as n')->join('pms_rate_codes as r', 'r.id', '=', 'n.rate_code_id')
                ->where('n.profile_id', $p->id)->orderBy('n.sort')->orderBy('r.code')->orderBy('n.valid_from')
                ->get(['n.id', 'n.valid_from', 'n.valid_to', 'n.sort', 'r.code', 'r.name', 'r.is_active', 'r.is_negotiated'])
                ->each(function ($n) use ($bd): void {
                    $n->current = (! $n->valid_from || $n->valid_from <= $bd) && (! $n->valid_to || $n->valid_to >= $bd);
                }),
            'marketing' => DB::table('pms_profile_marketing_codes')->where('profile_id', $p->id)->pluck('marketing_code_id')->map(fn ($v) => (int) $v)->all(),
            'specialRequests' => DB::table('pms_special_requests')->where('property_id', $p->property_id)->where('is_active', true)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name']),
            'membershipTypes' => DB::table('pms_membership_types')->where('property_id', $p->property_id)->orderBy('code')->get(['id', 'code', 'name', 'role']),
            'rateCodes' => DB::table('pms_rate_codes')->where('property_id', $p->property_id)->where('is_active', true)->whereNull('deleted_at')->orderBy('code')->get(['id', 'code', 'name', 'is_negotiated']),
            'marketingCodes' => DB::table('pms_marketing_codes')->where('property_id', $p->property_id)->orderBy('group')->orderBy('code')->get(['id', 'code', 'name', 'group']),
        ];
    }

    /** İki yönlü: bu profilden çıkan ve bu profile gelen bağlantılar (Suite8 Links her iki kartta görünür). */
    public function relations(Profile $p): Collection
    {
        $out = DB::table('pms_profile_relations as l')->join('pms_profiles as o', 'o.id', '=', 'l.related_profile_id')->where('l.profile_id', $p->id)
            ->get(['l.id', 'l.relation', 'o.id as other_id', 'o.display_name', 'o.type'])->each(function ($r): void {
                $r->incoming = false;
            });
        $in = DB::table('pms_profile_relations as l')->join('pms_profiles as o', 'o.id', '=', 'l.profile_id')->where('l.related_profile_id', $p->id)
            ->get(['l.id', 'l.relation', 'o.id as other_id', 'o.display_name', 'o.type'])->each(function ($r): void {
                $r->incoming = true;
            });

        return $out->concat($in)->sortBy('display_name')->values();
    }

    public function addPreference(Profile $p, int $specialId, ?string $note): void
    {
        $this->own('pms_special_requests', $p, $specialId);
        $row = ['note' => $note, 'updated_at' => now()];
        $id = DB::table('pms_profile_preferences')->where('profile_id', $p->id)->where('special_request_id', $specialId)->value('id');
        $id ? DB::table('pms_profile_preferences')->where('id', $id)->update($row)
            : DB::table('pms_profile_preferences')->insert($row + ['profile_id' => $p->id, 'special_request_id' => $specialId, 'created_at' => now()]);
    }

    public function addRelation(Profile $p, int $relatedId, string $relation): void
    {
        $other = Profile::query()->where('property_id', $p->property_id)->whereNull('merged_into_id')->find($relatedId);
        if (! $other || $other->id === $p->id) {
            throw new ReservationException(__('pms.pext.err_related'));
        }
        if (in_array($other->type, self::excludedTypes($relation), true)) {
            throw new ReservationException(__('pms.pext.err_firm_relation'));
        }
        $exists = DB::table('pms_profile_relations')->where('relation', $relation)
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('profile_id', $p->id)->where('related_profile_id', $other->id))
                ->orWhere(fn ($w) => $w->where('profile_id', $other->id)->where('related_profile_id', $p->id)))->exists();
        if ($exists) {
            throw new ReservationException(__('pms.pext.err_duplicate'));
        }
        DB::table('pms_profile_relations')->insert(['profile_id' => $p->id, 'related_profile_id' => $other->id, 'relation' => $relation, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** HATA-63: üyelik numarası boşluksuz, büyük harf ("tk 123 456" = "TK123456"). */
    public static function normalizeMembership(string $number): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $number));
    }

    /** Üyelik kartı: numara normalleştirilir; aynı tipte aynı numara başka profilde olamaz (hangi profilde olduğu söylenir). */
    public function addMembership(Profile $p, int $typeId, string $number, ?string $level, ?string $validUntil): void
    {
        $this->own('pms_membership_types', $p, $typeId);
        $number = self::normalizeMembership($number);
        if ($number === '') {
            throw new ReservationException(__('pms.pext.err_number'));
        }
        $owner = DB::table('pms_profile_memberships as m')->join('pms_profiles as o', 'o.id', '=', 'm.profile_id')
            ->where('m.membership_type_id', $typeId)->where('m.number', $number)->first(['o.id', 'o.display_name']);
        if ($owner) {
            throw new ReservationException((int) $owner->id === (int) $p->id ? __('pms.pext.err_duplicate')
                : __('pms.pext.err_membership_taken', ['number' => $number, 'profile' => $owner->display_name.' (#'.$owner->id.')']));
        }
        DB::table('pms_profile_memberships')->insert(['profile_id' => $p->id, 'membership_type_id' => $typeId, 'number' => $number, 'level' => $level,
            'valid_until' => $validUntil, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Anlaşmalı fiyat: aynı fiyat kodu için tarih aralıkları çakışamaz (Suite8 Negotiated Rates). */
    public function addNegotiated(Profile $p, int $rateCodeId, ?string $from, ?string $to, ?int $userId, int $sort = 0): void
    {
        $this->own('pms_rate_codes', $p, $rateCodeId);
        if ($from && $to && $from > $to) {
            throw new ReservationException(__('pms.pext.err_dates'));
        }
        $overlap = DB::table('pms_profile_negotiated_rates')->where('profile_id', $p->id)->where('property_id', $p->property_id)->where('rate_code_id', $rateCodeId)
            ->when($from, fn ($q) => $q->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $from)))
            ->when($to, fn ($q) => $q->where(fn ($w) => $w->whereNull('valid_from')->orWhere('valid_from', '<=', $to)))->exists();
        if ($overlap) {
            throw new ReservationException(__('pms.pext.err_overlap'));
        }
        $id = DB::table('pms_profile_negotiated_rates')->insertGetId(['profile_id' => $p->id, 'property_id' => $p->property_id, 'rate_code_id' => $rateCodeId,
            'valid_from' => $from, 'valid_to' => $to, 'sort' => max(0, $sort), 'created_at' => now(), 'updated_at' => now()]);
        Audit::record('profile', $p->id, 'negotiated_rate_added', null, ['id' => $id, 'rate_code_id' => $rateCodeId, 'from' => $from, 'to' => $to, 'sort' => $sort], null, $p->property_id);
    }

    /** SORU-12: anlaşmalı fiyatın gösterim (öneri) sırası. */
    public function sortNegotiated(Profile $p, int $id, int $sort): void
    {
        $row = DB::table('pms_profile_negotiated_rates')->where('profile_id', $p->id)->where('id', $id)->first() ?? throw new ReservationException(__('pms.opt.not_found'));
        DB::table('pms_profile_negotiated_rates')->where('id', $id)->update(['sort' => max(0, $sort), 'updated_at' => now()]);
        Audit::record('profile', $p->id, 'negotiated_rate_sorted', ['id' => $id, 'sort' => (int) $row->sort], ['id' => $id, 'sort' => $sort], null, $p->property_id);
    }

    /** @param  int[]  $ids */
    public function setMarketing(Profile $p, array $ids): void
    {
        $ids = DB::table('pms_marketing_codes')->where('property_id', $p->property_id)->whereIn('id', $ids ?: [0])->pluck('id')->all();
        DB::transaction(function () use ($p, $ids) {
            DeletedRows::of('profile', $p->id, (int) $p->property_id, DB::table('pms_profile_marketing_codes')->where('profile_id', $p->id)->whereNotIn('marketing_code_id', $ids));
            $new = array_diff($ids, DB::table('pms_profile_marketing_codes')->where('profile_id', $p->id)->pluck('marketing_code_id')->all());
            DB::table('pms_profile_marketing_codes')->insert(array_values(array_map(fn ($id) => ['profile_id' => $p->id, 'marketing_code_id' => $id], $new)));
        });
    }

    public function remove(Profile $p, string $kind, int $id, ?int $userId): void
    {
        $table = ['preference' => 'pms_profile_preferences', 'membership' => 'pms_profile_memberships', 'negotiated' => 'pms_profile_negotiated_rates', 'relation' => 'pms_profile_relations'][$kind];
        $q = DB::table($table)->where('id', $id);
        $kind === 'relation' ? $q->where(fn ($w) => $w->where('profile_id', $p->id)->orWhere('related_profile_id', $p->id)) : $q->where('profile_id', $p->id);
        $row = (clone $q)->first() ?? throw new ReservationException(__('pms.opt.not_found'));
        if ($kind !== 'negotiated') {
            DeletedRows::of('profile', $p->id, (int) $p->property_id, $q);

            return;
        }
        DB::transaction(function () use ($q, $p, $row) {
            Audit::recordOrFail('profile', $p->id, 'negotiated_rate_removed', (array) $row, null, null, $p->property_id);
            $q->delete();
        });
    }

    /**
     * Profillerin (misafir, firma, acente) verilen tarihte geçerli anlaşmalı fiyat kodları: [profile_id => [rate_code_id, …]].
     *
     * @param  int[]  $profileIds
     */
    public function negotiatedFor(int $propertyId, array $profileIds, string $date): array
    {
        $profileIds = array_values(array_filter($profileIds));
        if (! $profileIds) {
            return [];
        }

        return DB::table('pms_profile_negotiated_rates')->where('property_id', $propertyId)->whereIn('profile_id', $profileIds)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $date))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))
            ->orderBy('sort')->orderBy('id')->get(['profile_id', 'rate_code_id'])
            ->groupBy('profile_id')->map(fn ($g) => $g->pluck('rate_code_id')->map(fn ($v) => (int) $v)->unique()->values()->all())->all();
    }

    public static function date(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : Carbon::createFromFormat(str_contains($value, '.') ? 'd.m.Y' : 'Y-m-d', $value)->toDateString();
    }

    private function own(string $table, Profile $p, int $id): void
    {
        DB::table($table)->where('property_id', $p->property_id)->where('id', $id)->exists() ?: throw new ReservationException(__('pms.opt.not_found'));
    }
}
