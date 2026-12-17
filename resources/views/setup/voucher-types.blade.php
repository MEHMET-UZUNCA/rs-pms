@extends('setup.catalog.layout', ['title' => __('pms.vch.types_title'), 'subtitle' => __('pms.vch.types_subtitle')])
@section('catalog')
@if ($codes->isEmpty())
    <div class="flash flash-error mb-2" role="status" data-voucher-no-code>{{ __('pms.vch.no_payment_code') }}</div>
@endif
<div class="grid lg:grid-cols-[24rem_1fr] gap-3 items-start">
    <section class="win !min-h-fit">
        <table class="grid-table" data-voucher-types>
            <thead><tr><th class="w-20">{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th><th class="w-16">{{ __('pms.vch.payment_code') }}</th><th class="w-12 text-right">#</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['is-inactive' => ! $r->is_active, 'bg-brand-50' => $current && $current->id === $r->id && ! $new])>
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('setup.voucher-types.index', ['id' => $r->id]) }}">{{ $r->code }}</a></td>
                    <td>{{ $r->name }}</td><td>{{ $r->payment_code }}</td><td class="text-right tabular-nums">{{ $counts[$r->id] ?? 0 }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-muted">{{ __('pms.vch.no_types') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="p-2"><a class="btn" href="{{ route('setup.voucher-types.index', ['id' => 'new']) }}" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a></div>
    </section>

    @php $row = $new ? null : $current; @endphp
    <section class="win !min-h-fit p-3">
        <form method="POST" action="{{ $row ? route('setup.voucher-types.update', $row->id) : route('setup.voucher-types.store') }}" class="grid grid-cols-[10rem_1fr] gap-x-2 gap-y-1.5 items-center max-w-2xl">
            @csrf @if ($row) @method('PUT') @endif
            <label for="code">{{ __('pms.common.code') }} *</label><input id="code" name="code" value="{{ old('code', $row?->code) }}" maxlength="10" class="input uppercase w-32" required>
            <label for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ old('name', $row?->name) }}" maxlength="100" class="input" required>
            <label for="barcode_prefix">{{ __('pms.vch.prefix') }}</label><input id="barcode_prefix" name="barcode_prefix" value="{{ old('barcode_prefix', $row?->barcode_prefix) }}" maxlength="20" class="input uppercase w-32" placeholder="GV">
            <label for="next_number">{{ __('pms.vch.next_number') }}</label>
            <span class="flex items-center gap-2"><input id="next_number" name="next_number" value="{{ old('next_number', $row ? \App\Domain\Cashiering\Services\VoucherService::nextCounter((int) $row->property_id, (int) $row->id) : '') }}" inputmode="numeric" class="input text-right w-32" data-voucher-next-number>
                <span class="text-[12px] text-muted">{{ __('pms.vch.next_number_hint') }}</span></span>
            <label for="transaction_code_id">{{ __('pms.vch.payment_code') }} *</label>
            <select id="transaction_code_id" name="transaction_code_id" class="input" required>
                @foreach ($codes as $c)<option value="{{ $c->id }}" @selected((int) old('transaction_code_id', $row?->transaction_code_id) === (int) $c->id)>{{ $c->code }} {{ $c->name }}{{ $c->currency_code ? ' ('.$c->currency_code.')' : '' }}</option>@endforeach
            </select>
            <label for="sale_transaction_code_id">{{ __('pms.vch.sale_code') }}</label>
            <select id="sale_transaction_code_id" name="sale_transaction_code_id" class="input" title="{{ __('pms.vch.sale_code_hint') }}"><option value="">{{ \App\Domain\Cashiering\Services\VoucherService::SALE_CODE }} Voucher sold ({{ __('pms.vch.sale_code_default') }})</option>
                @foreach ($saleCodes as $c)@if ($c->code !== \App\Domain\Cashiering\Services\VoucherService::SALE_CODE)<option value="{{ $c->id }}" @selected((int) old('sale_transaction_code_id', $row?->sale_transaction_code_id) === (int) $c->id)>{{ $c->code }} {{ $c->name }}</option>@endif @endforeach
            </select>
            <label for="default_amount">{{ __('pms.vch.default_amount') }}</label><input id="default_amount" name="default_amount" value="{{ old('default_amount', $row?->default_amount !== null && $row ? number_format((float) $row->default_amount, 2, ',', '.') : '') }}" inputmode="decimal" class="input text-right w-32">
            <label for="valid_days">{{ __('pms.vch.valid_days') }}</label><input id="valid_days" name="valid_days" value="{{ old('valid_days', $row?->valid_days) }}" inputmode="numeric" class="input text-right w-32">
            <label for="is_active">{{ __('pms.common.active') }}</label><label class="flex items-center gap-2"><input type="checkbox" id="is_active" name="is_active" value="1" @checked(old('is_active', $row?->is_active ?? true))></label>
            <div></div><div class="flex gap-2"><button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd">F10</span></button></div>
        </form>
        @if ($row)
            <form method="POST" action="{{ route('setup.voucher-types.destroy', $row->id) }}" class="mt-2" data-confirm="{{ __('pms.catalog.confirm_delete', ['code' => $row->code]) }}">@csrf @method('DELETE')<button class="btn">{{ __('pms.common.delete') }}</button></form>
        @endif
    </section>
</div>
<p class="text-[12.5px] text-muted mt-2 max-w-5xl">{{ __('pms.vch.types_hint') }}</p>
@endsection
