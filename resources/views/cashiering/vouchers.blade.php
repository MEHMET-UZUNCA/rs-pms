@extends('layouts.app')
@section('title', __('pms.vch.title'))
@section('content')
@php
    $m = fn ($x) => number_format((float) $x, 2, ',', '.');
    $d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d.m.Y') : '';
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.vch.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.vch.subtitle') }}</span></div>
    @if ($errors->any())<div class="flash flash-error mx-3 mt-2" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    @if (session('voucher_print'))<div class="flash mx-3 mt-2" role="status"><a class="text-brand-600 hover:underline" href="{{ route('vouchers.print', session('voucher_print')) }}" target="_blank" data-voucher-print>{{ __('pms.vch.print') }}</a></div>@endif
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <div><label class="field-label" for="ara">{{ __('pms.vch.search') }}</label><input id="ara" name="ara" value="{{ $q }}" class="input w-56" autocomplete="off"></div>
        <div><label class="field-label" for="durum">{{ __('pms.res.status') }}</label>
            <select id="durum" name="durum" class="input w-40"><option value="">{{ __('pms.common.all') }}</option>@foreach (\App\Http\Controllers\Cashiering\VoucherController::FILTERS as $s)<option value="{{ $s }}" @selected($status === $s)>{{ __('pms.vch.statuses.'.$s) }}</option>@endforeach</select></div>
        <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
    </form>
    @if ($types->isEmpty())
        <p class="px-3 py-2 text-[13px] text-danger" data-voucher-no-types>{{ __('pms.vch.no_types_hint') }}</p>
    @else
        <form method="POST" action="{{ route('vouchers.store') }}" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line" data-voucher-issue>@csrf
            <b class="w-full text-[12px]">{{ __('pms.vch.issue') }}</b>
            <div><label class="field-label" for="voucher_type_id">{{ __('pms.vch.type') }}</label>
                <select id="voucher_type_id" name="voucher_type_id" class="input w-48" onchange="const o = this.selectedOptions[0]; if (o.dataset.amount) this.form.amount.value = o.dataset.amount;">
                    @foreach ($types as $t)<option value="{{ $t->id }}" data-amount="{{ $t->default_amount !== null ? number_format((float) $t->default_amount, 2, ',', '') : '' }}" @selected((int) old('voucher_type_id') === (int) $t->id)>{{ $t->code }} {{ $t->name }}</option>@endforeach</select></div>
            <div><label class="field-label" for="number">{{ __('pms.vch.number') }}</label><input id="number" name="number" value="{{ old('number') }}" maxlength="40" class="input w-36 uppercase" placeholder="{{ __('pms.vch.number_auto') }}"></div>
            <div><label class="field-label" for="amount">{{ __('pms.billing.amount') }}</label><input id="amount" name="amount" value="{{ old('amount', $types->first()->default_amount !== null ? number_format((float) $types->first()->default_amount, 2, ',', '') : '') }}" inputmode="decimal" class="input w-28 text-right" required></div>
            <div><label class="field-label" for="currency_code">{{ __('pms.cashier.currency') }}</label>
                <select id="currency_code" name="currency_code" class="input w-20">@foreach ($currencies as $c)<option value="{{ $c }}" @selected(old('currency_code', $base) === $c)>{{ $c }}</option>@endforeach</select></div>
            <div><label class="field-label" for="issued_to_name">{{ __('pms.vch.issued_to') }}</label><input id="issued_to_name" name="issued_to_name" value="{{ old('issued_to_name') }}" maxlength="150" class="input w-48"></div>
            <div><label class="field-label" for="valid_until">{{ __('pms.vch.valid_until') }}</label><input id="valid_until" name="valid_until" value="{{ old('valid_until') }}" class="input w-28" autocomplete="off" placeholder="{{ __('pms.vch.valid_auto') }}" data-date></div>
            <div class="flex-1 min-w-40"><label class="field-label" for="note">{{ __('pms.vch.note') }}</label><input id="note" name="note" value="{{ old('note') }}" maxlength="500" class="input"></div>
            <label class="flex items-center gap-1 text-[13px] h-8"><input type="checkbox" name="is_complimentary" value="1" @checked(old('is_complimentary'))
                onchange="if (this.checked) { this.form.collect.checked = false; } this.form.collect.disabled = this.checked;"> {{ __('pms.vch.complimentary') }}</label>
            <label class="flex items-center gap-1 text-[13px] h-8"><input type="checkbox" name="collect" value="1" @checked(old('collect', true)) @disabled(old('is_complimentary'))> {{ __('pms.vch.collect') }}</label>
            <div><label class="field-label" for="payment_code_id">{{ __('pms.billing.payment_code') }}</label>
                <select id="payment_code_id" name="payment_code_id" class="input w-44">@foreach ($paymentCodes as $c)<option value="{{ $c->id }}" @selected((int) old('payment_code_id') === (int) $c->id)>{{ $c->code }} {{ $c->name }}</option>@endforeach</select></div>
            <button class="btn btn-primary">{{ __('pms.vch.issue_button') }}</button>
        </form>
    @endif
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table" data-vouchers>
            <thead><tr><th>{{ __('pms.vch.number') }}</th><th>{{ __('pms.vch.type') }}</th><th>{{ __('pms.vch.issued_to') }}</th><th>{{ __('pms.vch.issued_at') }}</th><th>{{ __('pms.vch.valid_until') }}</th>
                <th class="text-right">{{ __('pms.billing.amount') }}</th><th>{{ __('pms.res.status') }}</th><th>{{ __('pms.vch.usage') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr data-voucher="{{ $r->number }}" data-voucher-status="{{ $r->shown_status }}" @class(['is-inactive' => in_array($r->shown_status, ['cancelled', 'expired'], true)])>
                    <td class="font-semibold"><a class="text-brand-600 hover:underline" href="{{ route('vouchers.print', $r->id) }}" target="_blank">{{ $r->number }}</a></td>
                    <td>{{ $r->type_code }}@if ($r->is_complimentary) <span class="text-[11px] text-muted">({{ __('pms.vch.complimentary') }})</span>@endif</td><td>{{ $r->issued_to_name }}</td><td>{{ $d($r->issued_at) }}</td><td>{{ $d($r->valid_until) }}</td>
                    <td class="text-right tabular-nums" @if ($r->sale_folio_number) title="{{ __('pms.vch.sold_on', ['folio' => $r->sale_folio_number]) }}" @endif>{{ $m($r->amount) }} {{ $r->currency_code }}</td>
                    <td @class(['text-danger' => $r->shown_status === 'expired'])>{{ __('pms.vch.statuses.'.$r->shown_status) }}</td>
                    <td class="text-[12.5px]">@if ($r->status === 'used'){{ $m($r->used_amount) }} · {{ $d($r->used_at) }}@if ($r->folio_number) · {{ __('pms.ar.folio_short') }} {{ $r->folio_number }}@endif
                        @elseif ($r->status === 'cancelled'){{ $r->cancel_reason }}@endif</td>
                    <td>@if ($r->status === 'active')
                            <form method="POST" action="{{ route('vouchers.cancel', $r->id) }}" class="flex gap-1" data-confirm="{{ __('pms.vch.cancel_confirm', ['number' => $r->number]) }}">@csrf
                                <input name="reason" maxlength="200" class="input !h-7 w-40" placeholder="{{ __('pms.vch.reason') }}" aria-label="{{ __('pms.vch.reason') }}" required>
                                <button class="btn !h-7">{{ __('pms.vch.cancel') }}</button></form>
                        @endif</td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-center text-muted py-6">{{ __('pms.vch.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <p class="px-3 py-2 text-[12.5px] text-muted border-t border-line">{{ __('pms.vch.hint') }}</p>
</div>
@endsection
