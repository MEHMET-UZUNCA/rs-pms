@extends('setup.catalog.layout', ['title' => __('pms.pol.title'), 'subtitle' => __('pms.pol.subtitle')])
@section('catalog')
@php
    $num = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    $row = $new ? null : $current;
    $cancel = $type === 'cancellation';
    $fee = $type === 'early_late';
@endphp
<nav class="flex gap-1 mb-3" aria-label="{{ __('pms.pol.title') }}">
    @foreach (['cancellation', 'deposit', 'early_late'] as $t)
        <a href="{{ route('setup.policies.index', ['type' => $t]) }}" @class(['btn', 'btn-primary' => $type === $t]) @if ($type === $t) aria-current="page" @endif>{{ __('pms.pol.types.'.$t) }}</a>
    @endforeach
</nav>
<div @class(['grid gap-3 items-start', $fee ? 'lg:grid-cols-[14rem_minmax(0,1fr)]' : 'lg:grid-cols-[22rem_1fr]'])>
    <section class="win !min-h-fit">
        <table class="grid-table" data-policies>
            <thead><tr><th class="w-20">{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['bg-brand-50' => $row && $row->id === $r->id])>
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('setup.policies.index', ['type' => $type, 'id' => $r->id]) }}">{{ $r->code }}</a></td>
                    <td>{{ $r->name }}@if ($fee) @if ($r->is_default)<span class="kbd">{{ __('pms.elf.default') }}</span>@endif @if ($r->is_group_default)<span class="kbd">{{ __('pms.elf.group_default') }}</span>@endif @endif</td>
                </tr>
            @empty
                <tr><td colspan="2" class="text-muted">{{ __('pms.pol.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="p-2"><a class="btn" href="{{ route('setup.policies.index', ['type' => $type, 'id' => 'new']) }}" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a></div>
    </section>

    <section class="win !min-h-fit p-3 grid gap-3">
        <form method="POST" action="{{ $row ? route('setup.policies.update', [$type, $row->id]) : route('setup.policies.store', $type) }}" class="grid grid-cols-[9rem_1fr] gap-x-2 gap-y-1.5 items-center max-w-2xl">
            @csrf @if ($row) @method('PUT') @endif
            <label for="code">{{ __('pms.common.code') }} *</label><input id="code" name="code" value="{{ old('code', $row?->code) }}" maxlength="10" class="input uppercase w-32" required>
            <label for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ old('name', $row?->name) }}" maxlength="100" class="input" required>
            @if ($cancel || $fee)
                <label for="description">{{ __('pms.common.description') }}</label><textarea id="description" name="description" maxlength="1000" rows="2" class="input">{{ old('description', $row?->description) }}</textarea>
            @endif
            @if ($fee)
                <span></span><div class="grid gap-1">
                    <label class="flex items-center gap-2"><input type="checkbox" name="is_default" value="1" @checked(old('_token') ? old('is_default') : $row?->is_default)> {{ __('pms.elf.default_hint') }}</label>
                    <label class="flex items-center gap-2"><input type="checkbox" name="is_group_default" value="1" @checked(old('_token') ? old('is_group_default') : $row?->is_group_default)> {{ __('pms.elf.group_default_hint') }}</label></div>
            @endif
            <span></span><div class="flex gap-2"><button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd">F10</span></button></div>
        </form>
        @if ($row)
            <form method="POST" action="{{ route('setup.policies.destroy', [$type, $row->id]) }}" data-confirm="{{ __('pms.catalog.confirm_delete', ['code' => $row->code]) }}">@csrf @method('DELETE')<button class="btn">{{ __('pms.common.delete') }}</button></form>
            <p class="text-[12.5px] text-muted">{{ __('pms.pol.rate_codes_using', ['codes' => $rateCodes->isEmpty() ? '—' : $rateCodes->implode(', ')]) }}</p>
            <fieldset class="border border-line rounded p-2 min-w-0 overflow-x-auto">
                <legend class="px-1 font-semibold">{{ __('pms.pol.rules') }}</legend>
                <table class="grid-table" data-policy-rules>
                    @if ($cancel)
                        <thead><tr><th class="text-right">{{ __('pms.pol.days_before') }}</th><th>{{ __('pms.pol.hour') }}</th><th>{{ __('pms.pol.penalty_type') }}</th>
                            <th class="text-right">{{ __('pms.pol.value') }}</th><th>{{ __('pms.pol.no_show') }}</th><th></th></tr></thead>
                    @elseif ($fee)
                        <thead><tr><th>{{ __('pms.elf.type') }}</th><th>{{ __('pms.elf.basis') }}</th><th class="text-right">{{ __('pms.elf.hours') }}</th><th>{{ __('pms.pol.amount_type') }}</th>
                            <th class="text-right">{{ __('pms.pol.value') }}</th><th class="text-right">{{ __('pms.elf.max_nights') }}</th><th></th></tr></thead>
                    @else
                        <thead><tr><th>{{ __('pms.pol.due_type') }}</th><th class="text-right">{{ __('pms.pol.due_days') }}</th><th>{{ __('pms.pol.amount_type') }}</th>
                            <th class="text-right">{{ __('pms.pol.value') }}</th><th></th></tr></thead>
                    @endif
                    <tbody>
                    @foreach ($rules as $ru)
                        <tr>
                            @if ($cancel)
                                <td class="text-right">{{ $ru->days_before_arrival }}</td><td>{{ $ru->hour ? substr($ru->hour, 0, 5) : '' }}</td>
                                <td>{{ __('pms.pol.penalty_types.'.$ru->penalty_type) }}</td><td class="text-right">{{ $num($ru->penalty_value) }}</td>
                                <td>{{ $ru->applies_to_no_show ? '✓' : '' }}</td>
                            @elseif ($fee)
                                <td>{{ __('pms.elf.types.'.$ru->rule_type) }}</td><td>{{ __('pms.elf.bases.'.$ru->fee_basis) }}</td><td class="text-right">{{ $ru->hours }}</td>
                                <td>{{ __('pms.pol.penalty_types.'.$ru->amount_type) }}</td><td class="text-right">{{ $num($ru->amount_value) }}</td><td class="text-right">{{ $ru->max_nights }}</td>
                            @else
                                <td>{{ __('pms.pol.due_types.'.$ru->due_type) }}</td><td class="text-right">{{ $ru->due_type === 'days_before_arrival' ? $ru->due_days : '' }}</td>
                                <td>{{ __('pms.pol.penalty_types.'.$ru->amount_type) }}</td><td class="text-right">{{ $num($ru->amount_value) }}</td>
                            @endif
                            <td><form method="POST" action="{{ route('setup.policies.rules.destroy', [$type, $row->id, $ru->id]) }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form></td>
                        </tr>
                    @endforeach
                    <tr class="bg-brand-50/40">
                        @if ($cancel)
                            <td><input form="rule-new" name="days_before_arrival" value="{{ old('days_before_arrival') }}" inputmode="numeric" class="input text-right w-20" aria-label="{{ __('pms.pol.days_before') }}" required></td>
                            <td><input form="rule-new" name="hour" value="{{ old('hour') }}" placeholder="{{ __('pms.pol.hour_placeholder') }}" class="input w-20" aria-label="{{ __('pms.pol.hour') }}"></td>
                            <td><select form="rule-new" name="penalty_type" class="input" aria-label="{{ __('pms.pol.penalty_type') }}">@foreach (\App\Domain\Reservations\Services\CancellationPenaltyService::TYPES as $t)<option value="{{ $t }}" @selected(old('penalty_type') === $t)>{{ __('pms.pol.penalty_types.'.$t) }}</option>@endforeach</select></td>
                            <td><input form="rule-new" name="penalty_value" value="{{ old('penalty_value') }}" inputmode="decimal" class="input text-right w-24" aria-label="{{ __('pms.pol.value') }}" required></td>
                            <td><input form="rule-new" type="checkbox" name="applies_to_no_show" value="1" @checked(old('applies_to_no_show')) aria-label="{{ __('pms.pol.no_show') }}"></td>
                        @elseif ($fee)
                            <td><select form="rule-new" name="rule_type" class="input" aria-label="{{ __('pms.elf.type') }}">@foreach (\App\Domain\Reservations\Services\EarlyLateFeeService::TYPES as $t)<option value="{{ $t }}" @selected(old('rule_type') === $t)>{{ __('pms.elf.types.'.$t) }}</option>@endforeach</select></td>
                            <td><select form="rule-new" name="fee_basis" class="input" aria-label="{{ __('pms.elf.basis') }}">@foreach (\App\Domain\Reservations\Services\EarlyLateFeeService::BASES as $t)<option value="{{ $t }}" @selected(old('fee_basis') === $t)>{{ __('pms.elf.bases.'.$t) }}</option>@endforeach</select></td>
                            <td><input form="rule-new" name="hours" value="{{ old('hours') }}" inputmode="numeric" class="input text-right w-16" aria-label="{{ __('pms.elf.hours') }}"></td>
                            <td><select form="rule-new" name="amount_type" class="input" aria-label="{{ __('pms.pol.amount_type') }}">@foreach (\App\Domain\Reservations\Services\EarlyLateFeeService::AMOUNT_TYPES as $t)<option value="{{ $t }}" @selected(old('amount_type') === $t)>{{ __('pms.pol.penalty_types.'.$t) }}</option>@endforeach</select></td>
                            <td><input form="rule-new" name="amount_value" value="{{ old('amount_value') }}" inputmode="decimal" class="input text-right w-24" aria-label="{{ __('pms.pol.value') }}" required></td>
                            <td><input form="rule-new" name="max_nights" value="{{ old('max_nights') }}" inputmode="numeric" class="input text-right w-16" aria-label="{{ __('pms.elf.max_nights') }}"></td>
                        @else
                            <td><select form="rule-new" name="due_type" class="input" aria-label="{{ __('pms.pol.due_type') }}">@foreach (\App\Domain\Reservations\Services\DepositPolicyService::DUE_TYPES as $t)<option value="{{ $t }}" @selected(old('due_type') === $t)>{{ __('pms.pol.due_types.'.$t) }}</option>@endforeach</select></td>
                            <td><input form="rule-new" name="due_days" value="{{ old('due_days') }}" inputmode="numeric" class="input text-right w-20" aria-label="{{ __('pms.pol.due_days') }}"></td>
                            <td><select form="rule-new" name="amount_type" class="input" aria-label="{{ __('pms.pol.amount_type') }}">@foreach (\App\Domain\Reservations\Services\DepositPolicyService::AMOUNT_TYPES as $t)<option value="{{ $t }}" @selected(old('amount_type') === $t)>{{ __('pms.pol.penalty_types.'.$t) }}</option>@endforeach</select></td>
                            <td><input form="rule-new" name="amount_value" value="{{ old('amount_value') }}" inputmode="decimal" class="input text-right w-24" aria-label="{{ __('pms.pol.value') }}" required></td>
                        @endif
                        <td><form method="POST" id="rule-new" action="{{ route('setup.policies.rules.store', [$type, $row->id]) }}">@csrf<button class="btn btn-primary !h-7">{{ __('pms.common.new') }}</button></form></td>
                    </tr>
                    </tbody>
                </table>
                <p class="text-[12.5px] text-muted mt-1">{{ __('pms.pol.rules_hint_'.$type) }}</p>
            </fieldset>
        @endif
    </section>
</div>
@endsection
