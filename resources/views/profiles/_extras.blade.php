{{-- Profil kartı sekmeleri (Suite8 Profile → Preferences, Links, Membership Cards, Negotiated Rates, Marketing Info).
     Profil formunun içinde: alanlar form="pext-…" ile formun dışındaki gizli formlara bağlı. --}}
@php
    $x = __('pms.pext');
    $d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d.m.Y') : '…';
    $del = fn (string $k, int $id) => '<button form="pext-'.$k.'-'.$id.'" class="btn !h-6 !px-2" title="'.e(__('pms.common.delete')).'">×</button>';
@endphp

{{-- Tercihler --}}
<section data-tab-panel="preference" class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-3" hidden data-pext="preference">
    <p class="text-[12px] text-muted">{{ $x['preference_hint'] }}</p>
    <table class="grid-table"><thead><tr><th class="w-24">{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th><th>{{ $x['note'] }}</th><th class="w-8"></th></tr></thead><tbody>
        @forelse ($extras['preferences'] as $r)
            <tr><td><b>{{ $r->code }}</b></td><td>{{ $r->name }}</td><td>{{ $r->note }}</td><td>{!! $del('preference', $r->id) !!}</td></tr>
        @empty<tr><td colspan="4" class="text-muted">{{ $x['none'] }}</td></tr>@endforelse
    </tbody></table>
    <div class="flex flex-wrap items-end gap-2">
        <select name="special_request_id" form="pext-preference" class="input w-64" aria-label="{{ $x['tabs']['preference'] }}" required><option value=""></option>
            @foreach ($extras['specialRequests'] as $s)<option value="{{ $s->id }}">{{ $s->code }} — {{ $s->name }}</option>@endforeach</select>
        <input name="note" form="pext-preference" maxlength="500" class="input flex-1 min-w-48" placeholder="{{ $x['note'] }}" aria-label="{{ $x['note'] }}">
        <button form="pext-preference" class="btn">{{ __('pms.common.new') }}</button>
    </div>
</section>

{{-- Bağlantılar --}}
<section data-tab-panel="relation" class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-3" hidden data-pext="relation">
    <p class="text-[12px] text-muted">{{ $x['relation_hint'] }}</p>
    <table class="grid-table"><thead><tr><th class="w-48">{{ $x['relation'] }}</th><th>{{ $x['related'] }}</th><th class="w-8"></th></tr></thead><tbody>
        @forelse ($extras['relations'] as $r)
            <tr><td>{{ $x[$r->incoming ? 'relations_in' : 'relations'][$r->relation] ?? $r->relation }}</td>
                <td><a class="text-brand-700 hover:underline" href="{{ route('profiles.edit', $r->other_id) }}">{{ $r->display_name }}</a> <span class="text-muted text-[12px]">· {{ \App\Domain\Profiles\Services\ProfileService::typeName($r->type) }}</span></td>
                <td>{!! $del('relation', $r->id) !!}</td></tr>
        @empty<tr><td colspan="3" class="text-muted">{{ $x['none'] }}</td></tr>@endforelse
    </tbody></table>
    <div class="flex flex-wrap items-end gap-2">
        <select name="relation" form="pext-relation" class="input w-48" aria-label="{{ $x['relation'] }}" data-profile-pick-relation>
            @foreach (\App\Domain\Profiles\Services\ProfileExtrasService::RELATIONS as $rel)<option value="{{ $rel }}">{{ $x['relations'][$rel] }}</option>@endforeach</select>
        <div class="relative flex-1 min-w-56" data-profile-pick-box data-relation-select="[data-profile-pick-relation]">
            <input class="input w-full" autocomplete="off" placeholder="{{ $x['related_search'] }}" aria-label="{{ $x['related'] }}" data-profile-pick="{{ route('profiles.lookup') }}">
            <input type="hidden" name="related_profile_id" form="pext-relation" data-profile-pick-id>
            <div class="absolute z-20 left-0 right-0 bg-panel border border-line rounded shadow-lg hidden max-h-60 overflow-auto" data-profile-pick-results></div>
        </div>
        <button form="pext-relation" class="btn">{{ __('pms.common.new') }}</button>
    </div>
</section>

{{-- Üyelikler --}}
<section data-tab-panel="membership" class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-3" hidden data-pext="membership">
    <p class="text-[12px] text-muted">{{ $x['membership_hint'] }}</p>
    <table class="grid-table"><thead><tr><th>{{ $x['membership_type'] }}</th><th>{{ $x['number'] }}</th><th>{{ $x['level'] }}</th><th>{{ $x['valid_until'] }}</th><th class="w-8"></th></tr></thead><tbody>
        @forelse ($extras['memberships'] as $r)
            <tr><td><b>{{ $r->code }}</b> {{ $r->name }} <span class="text-muted text-[12px]">· {{ $x['roles'][$r->role] ?? $r->role }}</span></td><td class="tabular-nums">{{ $r->number }}</td><td>{{ $r->level }}</td>
                <td @class(['text-danger' => $r->expired]) @if ($r->expired) title="{{ $x['expired'] }}" @endif>{{ $r->valid_until ? $d($r->valid_until) : '' }}</td><td>{!! $del('membership', $r->id) !!}</td></tr>
        @empty<tr><td colspan="5" class="text-muted">{{ $x['none'] }}</td></tr>@endforelse
    </tbody></table>
    <div class="flex flex-wrap items-end gap-2">
        <select name="membership_type_id" form="pext-membership" class="input w-56" aria-label="{{ $x['membership_type'] }}" required><option value=""></option>
            @foreach ($extras['membershipTypes'] as $t)<option value="{{ $t->id }}">{{ $t->code }} — {{ $t->name }}</option>@endforeach</select>
        <input name="number" form="pext-membership" maxlength="100" class="input w-44" placeholder="{{ $x['number'] }}" aria-label="{{ $x['number'] }}" required>
        <input name="level" form="pext-membership" maxlength="30" class="input w-28" placeholder="{{ $x['level'] }}" aria-label="{{ $x['level'] }}">
        <input name="valid_until" form="pext-membership" class="input w-32" placeholder="{{ $x['valid_until'] }}" aria-label="{{ $x['valid_until'] }}" autocomplete="off">
        <button form="pext-membership" class="btn">{{ __('pms.common.new') }}</button>
    </div>
    @if ($extras['membershipTypes']->isEmpty())<p class="text-[12px] text-muted">{{ $x['no_types'] }}</p>@endif
</section>

{{-- Anlaşmalı fiyatlar --}}
<section data-tab-panel="negotiated" class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-3" hidden data-pext="negotiated">
    <p class="text-[12px] text-muted">{{ $x['negotiated_hint'] }}</p>
    @php $canNeg = \Illuminate\Support\Facades\Gate::allows('permission', 'profiles.negotiated_rates'); @endphp
    <table class="grid-table"><thead><tr><th class="w-20">{{ $x['sort'] }}</th><th>{{ __('pms.res.rate_code') }}</th><th>{{ $x['valid_from'] }}</th><th>{{ $x['valid_to'] }}</th><th></th><th class="w-8"></th></tr></thead><tbody>
        @forelse ($extras['negotiated'] as $r)
            <tr @class(['text-muted' => ! $r->current])>
                <td>@if ($canNeg)<input name="sort" form="pext-nsort-{{ $r->id }}" type="number" min="0" max="999" value="{{ $r->sort }}" class="input !h-6 w-14" aria-label="{{ $x['sort'] }}" onchange="this.form.requestSubmit()">@else{{ $r->sort }}@endif</td>
                <td><b>{{ $r->code }}</b> {{ $r->name }}</td><td>{{ $d($r->valid_from) }}</td><td>{{ $d($r->valid_to) }}</td>
                <td class="text-[12px]">{{ $r->current ? $x['current'] : $x['not_current'] }}@unless ($r->is_negotiated) · {{ $x['open_rate'] }}@endunless</td><td>@if ($canNeg){!! $del('negotiated', $r->id) !!}@endif</td></tr>
        @empty<tr><td colspan="6" class="text-muted">{{ $x['none'] }}</td></tr>@endforelse
    </tbody></table>
    @if (! $canNeg)<p class="text-[12px] text-muted">{{ $x['negotiated_no_permission'] }}</p>@else
    <div class="flex flex-wrap items-end gap-2">
        <select name="rate_code_id" form="pext-negotiated" class="input w-64" aria-label="{{ __('pms.res.rate_code') }}" required><option value=""></option>
            @foreach ($extras['rateCodes'] as $rc)<option value="{{ $rc->id }}">{{ $rc->code }} — {{ $rc->name }}@if ($rc->is_negotiated) ({{ $x['negotiated_only'] }})@endif</option>@endforeach</select>
        <input name="valid_from" form="pext-negotiated" class="input w-32" placeholder="{{ $x['valid_from'] }}" aria-label="{{ $x['valid_from'] }}" autocomplete="off">
        <input name="valid_to" form="pext-negotiated" class="input w-32" placeholder="{{ $x['valid_to'] }}" aria-label="{{ $x['valid_to'] }}" autocomplete="off">
        <input name="sort" form="pext-negotiated" type="number" min="0" max="999" class="input w-20" placeholder="{{ $x['sort'] }}" aria-label="{{ $x['sort'] }}">
        <button form="pext-negotiated" class="btn">{{ __('pms.common.new') }}</button>
    </div>
    @endif
</section>

{{-- Pazarlama --}}
<section data-tab-panel="marketing" class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-3" hidden data-pext="marketing">
    <p class="text-[12px] text-muted">{{ $x['marketing_hint'] }}</p>
    @forelse ($extras['marketingCodes']->groupBy(fn ($m) => $m->group ?: '—') as $group => $codes)
        <fieldset class="border border-line rounded px-3 pb-2"><legend class="px-1 text-[12px] text-muted">{{ $group }}</legend>
            <div class="flex flex-wrap gap-x-4 gap-y-1">
                @foreach ($codes as $m)<label class="flex items-center gap-1 text-[13px]"><input type="checkbox" name="marketing_code_ids[]" value="{{ $m->id }}" form="pext-marketing" @checked(in_array($m->id, $extras['marketing'], true))> <b>{{ $m->code }}</b> {{ $m->name }}</label>@endforeach
            </div></fieldset>
    @empty
        <p class="text-muted">{{ $x['no_marketing'] }}</p>
    @endforelse
    @if ($extras['marketingCodes']->isNotEmpty())<div><button form="pext-marketing" class="btn">{{ __('pms.common.save') }}</button></div>@endif
</section>
