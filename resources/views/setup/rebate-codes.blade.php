@extends('setup.catalog.layout', ['title' => __('pms.rbt.codes_title'), 'subtitle' => __('pms.rbt.codes_subtitle')])
@section('catalog')
@php $num = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ','); @endphp
<div class="grid lg:grid-cols-[22rem_1fr] gap-3 items-start">
    <section class="win !min-h-fit">
        <table class="grid-table" data-rebate-codes>
            <thead><tr><th class="w-20">{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['is-inactive' => ! $r->is_active, 'bg-brand-50' => $current && $current->id === $r->id && ! $new])>
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('setup.rebate-codes.index', ['id' => $r->id]) }}">{{ $r->code }}</a></td>
                    <td>{{ $r->name }}</td>
                </tr>
            @empty
                <tr><td colspan="2" class="text-muted">{{ __('pms.rbt.no_codes') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="p-2"><a class="btn" href="{{ route('setup.rebate-codes.index', ['id' => 'new']) }}" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a></div>
    </section>

    @php $row = $new ? null : $current; @endphp
    <section class="win !min-h-fit p-3 grid gap-3">
        <form method="POST" action="{{ $row ? route('setup.rebate-codes.update', $row->id) : route('setup.rebate-codes.store') }}" class="grid grid-cols-[9rem_1fr] gap-x-2 gap-y-1.5 items-center max-w-2xl">
            @csrf @if ($row) @method('PUT') @endif
            <label for="code">{{ __('pms.common.code') }} *</label><input id="code" name="code" value="{{ old('code', $row?->code) }}" maxlength="10" class="input uppercase w-32" required>
            <label for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ old('name', $row?->name) }}" maxlength="100" class="input" required>
            <label for="is_active">{{ __('pms.common.active') }}</label><label class="flex items-center gap-2"><input type="checkbox" id="is_active" name="is_active" value="1" @checked(old('is_active', $row?->is_active ?? true))></label>
            <span></span><div class="flex gap-2"><button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd">F10</span></button></div>
        </form>
        @if ($row)
            <form method="POST" action="{{ route('setup.rebate-codes.destroy', $row->id) }}" data-confirm="{{ __('pms.catalog.confirm_delete', ['code' => $row->code]) }}">@csrf @method('DELETE')<button class="btn">{{ __('pms.common.delete') }}</button></form>
            <p class="text-[12.5px] text-muted">{{ __('pms.rbt.reservations_using', ['count' => $reservations]) }}</p>
            <fieldset class="border border-line rounded p-2">
                <legend class="px-1 font-semibold">{{ __('pms.rbt.rules') }}</legend>
                <table class="grid-table" data-rebate-rules>
                    <thead><tr><th>{{ __('pms.rbt.charge_code') }}</th><th>{{ __('pms.rbt.group') }}</th><th>{{ __('pms.rbt.type') }}</th><th class="text-right">{{ __('pms.rbt.value') }}</th>
                        <th class="text-right">{{ __('pms.rbt.max_count') }}</th><th>{{ __('pms.rbt.discount_code') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($rules as $ru)
                        <tr><td>{{ $ru->tc_code ? $ru->tc_code.' '.$ru->tc_name : '' }}</td><td>{{ $ru->group_code ? $ru->group_code.' '.$ru->group_name : '' }}</td>
                            <td>{{ __('pms.rbt.types.'.$ru->type) }}</td><td class="text-right">{{ $ru->type === 'free_count' ? '' : $num($ru->value) }}</td>
                            <td class="text-right">{{ $ru->max_count }}</td><td>{{ $ru->dc_code ?? __('pms.rbt.auto_code') }}</td>
                            <td><form method="POST" action="{{ route('setup.rebate-codes.rules.destroy', [$row->id, $ru->id]) }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form></td></tr>
                    @endforeach
                    <tr class="bg-brand-50/40">
                        <td><select form="rule-new" name="transaction_code_id" class="input" aria-label="{{ __('pms.rbt.charge_code') }}"><option value=""></option>@foreach ($codes as $c)<option value="{{ $c->id }}" @selected((string) old('transaction_code_id') === (string) $c->id)>{{ $c->code }} {{ $c->name }}</option>@endforeach</select></td>
                        <td><select form="rule-new" name="transaction_code_group_id" class="input" aria-label="{{ __('pms.rbt.group') }}"><option value=""></option>@foreach ($groups as $g)<option value="{{ $g->id }}" @selected((string) old('transaction_code_group_id') === (string) $g->id)>{{ $g->code }} {{ $g->name }}</option>@endforeach</select></td>
                        <td><select form="rule-new" name="type" class="input" aria-label="{{ __('pms.rbt.type') }}">@foreach (\App\Domain\Cashiering\Services\RebateService::TYPES as $t)<option value="{{ $t }}" @selected(old('type') === $t)>{{ __('pms.rbt.types.'.$t) }}</option>@endforeach</select></td>
                        <td><input form="rule-new" name="value" value="{{ old('value') }}" inputmode="decimal" class="input text-right w-24" aria-label="{{ __('pms.rbt.value') }}"></td>
                        <td><input form="rule-new" name="max_count" value="{{ old('max_count') }}" inputmode="numeric" class="input text-right w-16" aria-label="{{ __('pms.rbt.max_count') }}"></td>
                        <td><select form="rule-new" name="discount_transaction_code_id" class="input" aria-label="{{ __('pms.rbt.discount_code') }}"><option value="">{{ __('pms.rbt.auto_code') }}</option>@foreach ($codes as $c)<option value="{{ $c->id }}" @selected((string) old('discount_transaction_code_id') === (string) $c->id)>{{ $c->code }} {{ $c->name }}</option>@endforeach</select></td>
                        <td><form method="POST" id="rule-new" action="{{ route('setup.rebate-codes.rules.store', $row->id) }}">@csrf<button class="btn btn-primary !h-7">{{ __('pms.common.new') }}</button></form></td>
                    </tr>
                    </tbody>
                </table>
                <p class="text-[12.5px] text-muted mt-1">{{ __('pms.rbt.rules_hint') }}</p>
            </fieldset>
        @endif
    </section>
</div>
@endsection
