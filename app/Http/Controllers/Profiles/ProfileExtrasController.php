<?php

namespace App\Http\Controllers\Profiles;

use App\Domain\Core\Models\Property;
use App\Domain\Profiles\Models\Profile;
use App\Domain\Profiles\Services\ProfileExtrasService as Extras;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Profil kartı sekmeleri: Tercihler, Bağlantılar, Üyelikler, Anlaşmalı fiyatlar, Pazarlama (Suite8 Profile options). */
class ProfileExtrasController extends Controller
{
    public const KINDS = ['preference', 'relation', 'membership', 'negotiated', 'negotiated_sort', 'marketing'];

    public function __construct(private readonly Extras $extras) {}

    public function store(Request $request, Profile $profile, string $kind): RedirectResponse
    {
        $p = $this->own($profile);
        $date = fn (string $f) => $request->merge([$f => BusinessDateInput::parse((string) $request->input($f), $p->current_business_date->toImmutable())?->toDateString() ?? ($request->filled($f) ? 'x' : null)]);
        try {
            match ($kind) {
                'preference' => (function () use ($request, $profile) {
                    $d = $request->validate(['special_request_id' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:500']]);
                    $this->extras->addPreference($profile, (int) $d['special_request_id'], $d['note'] ?? null);
                })(),
                'relation' => (function () use ($request, $profile) {
                    $d = $request->validate(['related_profile_id' => ['required', 'integer'], 'relation' => ['required', Rule::in(Extras::RELATIONS)]],
                        [], ['related_profile_id' => __('pms.pext.related')]);
                    $this->extras->addRelation($profile, (int) $d['related_profile_id'], $d['relation']);
                })(),
                'membership' => (function () use ($request, $profile, $date) {
                    $date('valid_until');
                    $d = $request->validate(['membership_type_id' => ['required', 'integer'], 'number' => ['required', 'string', 'max:100'], 'level' => ['nullable', 'string', 'max:30'],
                        'valid_until' => ['nullable', 'date']], [], ['number' => __('pms.pext.number'), 'valid_until' => __('pms.pext.valid_until')]);
                    $this->extras->addMembership($profile, (int) $d['membership_type_id'], $d['number'], $d['level'] ?? null, $d['valid_until'] ?? null);
                })(),
                'negotiated' => (function () use ($request, $profile, $date) {
                    $this->negotiatedAllowed();
                    $date('valid_from');
                    $date('valid_to');
                    $d = $request->validate(['rate_code_id' => ['required', 'integer'], 'valid_from' => ['nullable', 'date'], 'valid_to' => ['nullable', 'date'],
                        'sort' => ['nullable', 'integer', 'between:0,999']], [], ['valid_from' => __('pms.pext.valid_from'), 'valid_to' => __('pms.pext.valid_to')]);
                    $this->extras->addNegotiated($profile, (int) $d['rate_code_id'], $d['valid_from'] ?? null, $d['valid_to'] ?? null, $request->user()->id, (int) ($d['sort'] ?? 0));
                })(),
                'negotiated_sort' => (function () use ($request, $profile) {
                    $this->negotiatedAllowed();
                    $d = $request->validate(['id' => ['required', 'integer'], 'sort' => ['required', 'integer', 'between:0,999']]);
                    $this->extras->sortNegotiated($profile, (int) $d['id'], (int) $d['sort']);
                })(),
                'marketing' => (function () use ($request, $profile) {
                    $d = $request->validate(['marketing_code_ids' => ['nullable', 'array'], 'marketing_code_ids.*' => ['integer']]);
                    $this->extras->setMarketing($profile, array_map('intval', $d['marketing_code_ids'] ?? []));
                })(),
                default => abort(404),
            };
        } catch (ReservationException $e) {
            return $this->back($profile, $kind)->withInput()->with('error', $e->getMessage());
        }

        return $this->back($profile, $kind)->with('status', __('pms.pext.saved'));
    }

    public function destroy(Request $request, Profile $profile, string $kind, int $id): RedirectResponse
    {
        $this->own($profile);
        abort_unless(in_array($kind, ['preference', 'relation', 'membership', 'negotiated'], true), 404);
        $kind === 'negotiated' && $this->negotiatedAllowed();
        try {
            $this->extras->remove($profile, $kind, $id, $request->user()->id);
        } catch (ReservationException $e) {
            return $this->back($profile, $kind)->with('error', $e->getMessage());
        }

        return $this->back($profile, $kind)->with('status', __('pms.pext.removed'));
    }

    /** Bağlantı için profil arama (bütün tipler). */
    public function lookup(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q'));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        // H2-7 — Varsayılan (Suite8): bağlantı türü firma istiyorsa (çalışanı, rezervasyon yapan) kişi profilleri önerilmez
        $excluded = \App\Domain\Profiles\Services\ProfileExtrasService::excludedTypes((string) $request->query('relation'));

        return response()->json(Profile::query()->where('property_id', app(Property::class)->id)->whereNull('merged_into_id')->where('status', '!=', 'inactive')
            ->when($excluded, fn ($w) => $w->whereNotIn('type', $excluded))
            ->where(fn ($w) => \App\Domain\Profiles\Services\ProfileService::whereNameOrDocument($w, $q))   // EKSIK-54
            ->orderBy('display_name')->limit(15)->get(['id', 'display_name', 'type'])
            ->map(fn ($p) => ['id' => $p->id, 'display_name' => $p->display_name.' · '.\App\Domain\Profiles\Services\ProfileService::typeName($p->type)]));
    }

    /** SORU-16: anlaşmalı fiyat ekleme / silme / sıralama ayrı yetki (profiles.negotiated_rates). */
    private function negotiatedAllowed(): void
    {
        abort_unless(\Illuminate\Support\Facades\Gate::allows('permission', 'profiles.negotiated_rates'), 403);
    }

    private function back(Profile $profile, string $kind): RedirectResponse
    {
        return redirect()->route('profiles.edit', ['profile' => $profile, 'tab' => $kind === 'negotiated_sort' ? 'negotiated' : $kind]);
    }

    private function own(Profile $profile): Property
    {
        $p = app(Property::class);
        abort_unless((int) $profile->property_id === (int) $p->id, 404);
        ProfileController::assertNotMerged($profile);   // Düşük w: birleştirilmiş profil salt okunur

        return $p;
    }
}
