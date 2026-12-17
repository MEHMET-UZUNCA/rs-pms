@extends('setup.catalog.layout', ['title' => __('pms.comm.codes_title'), 'subtitle' => __('pms.comm.codes_subtitle')])
@section('catalog')
@php $d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d.m.Y') : ''; $num = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ','); @endphp
<div class="grid lg:grid-cols-[22rem_1fr] gap-3 items-start">
    <section class="win !min-h-fit">
        <table class="grid-table" data-commission-codes>
            <thead><tr><th class="w-20">{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th><th class="w-14">{{ __('pms.comm.currency') }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['is-inactive' => ! $r->is_active, 'bg-brand-50' => $current && $current->id === $r->id && ! $new])>
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('setup.commission-codes.index', ['id' => $r->id]) }}">{{ $r->code }}</a></td>
                    <td>{{ $r->name }}</td><td>{{ $r->currency_code }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="text-muted">{{ __('pms.comm.no_codes') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="p-2"><a class="btn" href="{{ route('setup.commission-codes.index', ['id' => 'new']) }}" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a></div>
    </section>

    @php $row = $new ? null : $current; @endphp
    <section class="win !min-h-fit p-3 grid gap-3">
        <form method="POST" action="{{ $row ? route('setup.commission-codes.update', $row->id) : route('setup.commission-codes.store') }}" class="grid grid-cols-[9rem_1fr] gap-x-2 gap-y-1.5 items-center max-w-2xl">
            @csrf @if ($row) @method('PUT') @endif
            <label for="code">{{ __('pms.common.code') }} *</label><input id="code" name="code" value="{{ old('code', $row?->code) }}" maxlength="10" class="input uppercase w-32" required>
            <label for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ old('name', $row?->name) }}" maxlength="100" class="input" required>
            <label for="currency_code">{{ __('pms.comm.currency') }}</label>
            <select id="currency_code" name="currency_code" class="input w-32">@foreach ($currencies as $c)<option value="{{ $c }}" @selected(old('currency_code', $row?->currency_code ?? $base) === $c)>{{ $c }}</option>@endforeach</select>
            <label for="is_active">{{ __('pms.common.active') }}</label><label class="flex items-center gap-2"><input type="checkbox" id="is_active" name="is_active" value="1" @checked(old('is_active', $row?->is_active ?? true))></label>
            <span></span><div class="flex gap-2"><button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd">F10</span></button></div>
        </form>
        @if ($row)
            <form method="POST" action="{{ route('setup.commission-codes.destroy', $row->id) }}" data-confirm="{{ __('pms.catalog.confirm_delete', ['code' => $row->code]) }}">@csrf @method('DELETE')<button class="btn">{{ __('pms.common.delete') }}</button></form>
            <p class="text-[12.5px] text-muted">{{ __('pms.comm.agents_using', ['count' => $agents]) }}</p>
            <fieldset class="border border-line rounded p-2">
                <legend class="px-1 font-semibold">{{ __('pms.comm.rules') }}</legend>
                <table class="grid-table" data-commission-rules>
                    <thead><tr><th>{{ __('pms.comm.basis') }}</th><th class="text-right">{{ __('pms.comm.percent') }}</th><th class="text-right">{{ __('pms.comm.per_night') }}</th>
                        <th>{{ __('pms.res.rate_code') }}</th><th>{{ __('pms.ooo.from') }}</th><th>{{ __('pms.ooo.to') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($rules as $ru)
                        <tr><td>{{ __('pms.comm.bases.'.$ru->basis) }}</td><td class="text-right">{{ $num($ru->percent) }}</td><td class="text-right">{{ $num($ru->amount_per_night) }}</td>
                            <td>{{ $ru->rate_code ?? __('pms.comm.all_rates') }}</td><td>{{ $d($ru->valid_from) }}</td><td>{{ $d($ru->valid_to) }}</td>
                            <td><form method="POST" action="{{ route('setup.commission-codes.rules.destroy', [$row->id, $ru->id]) }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form></td></tr>
                    @endforeach
                    <tr class="bg-brand-50/40">
                        <td><select form="rule-new" name="basis" class="input" aria-label="{{ __('pms.comm.basis') }}">@foreach (\App\Domain\Cashiering\Services\CommissionService::BASES as $b)<option value="{{ $b }}" @selected(old('basis') === $b)>{{ __('pms.comm.bases.'.$b) }}</option>@endforeach</select></td>
                        <td><input form="rule-new" name="percent" value="{{ old('percent') }}" inputmode="decimal" class="input text-right w-20" aria-label="{{ __('pms.comm.percent') }}"></td>
                        <td><input form="rule-new" name="amount_per_night" value="{{ old('amount_per_night') }}" inputmode="decimal" class="input text-right w-24" aria-label="{{ __('pms.comm.per_night') }}"></td>
                        <td><select form="rule-new" name="rate_code_id" class="input" aria-label="{{ __('pms.res.rate_code') }}"><option value="">{{ __('pms.comm.all_rates') }}</option>@foreach ($rateCodes as $rc)<option value="{{ $rc->id }}">{{ $rc->code }}</option>@endforeach</select></td>
                        <td><input form="rule-new" name="valid_from" value="{{ old('valid_from') }}" class="input w-28" autocomplete="off" aria-label="{{ __('pms.ooo.from') }}"></td>
                        <td><input form="rule-new" name="valid_to" value="{{ old('valid_to') }}" class="input w-28" autocomplete="off" aria-label="{{ __('pms.ooo.to') }}"></td>
                        <td><form method="POST" id="rule-new" action="{{ route('setup.commission-codes.rules.store', $row->id) }}">@csrf<button class="btn btn-primary !h-7">{{ __('pms.common.new') }}</button></form></td>
                    </tr>
                    </tbody>
                </table>
                <p class="text-[12.5px] text-muted mt-1">{{ __('pms.comm.rules_hint') }}</p>
            </fieldset>
        @endif
    </section>
</div>
@endsection
