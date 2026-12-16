@extends('layouts.print')
@php $m = fn ($x, $d = 2) => number_format((float) $x, $d, ',', '.'); $in = $x->kind === 'security_deposit_in'; @endphp
@section('title', __('pms.opt.deposit_receipt'))
@section('back', route('cashier.index'))
@section('doc-title')<b>{{ \App\Support\Text::upper(__('pms.opt.deposit_receipt')) }}</b>{{ $x->document_no }}<br>{{ \Illuminate\Support\Carbon::parse($x->created_at)->format('d.m.Y H:i') }}@endsection
@section('content')
<dl class="meta">
    <div><dt>{{ __('pms.common.business_date') }}</dt><dd>{{ \Illuminate\Support\Carbon::parse($x->business_date)->format('d.m.Y') }}</dd></div>
    @if ($x->display_name)<div><dt>{{ __('pms.cash.guest') }}</dt><dd>{{ $x->display_name }}</dd></div>@endif
    <div><dt>{{ __('pms.res.conf_no') }}</dt><dd>{{ $x->confirmation_number }}@if ($x->room) · {{ $x->room }}@endif</dd></div>
    <div><dt>{{ __('pms.common.user') }}</dt><dd>{{ $user }}</dd></div>
</dl>
<table data-deposit-receipt>
    <tbody>
        <tr><td>{{ $in ? __('pms.opt.deposit_in') : __('pms.opt.deposit_out') }}</td><td class="r"><b>{{ $m($x->amount) }} {{ $x->currency_code }}</b></td></tr>
        @if ($x->currency_code !== $property->base_currency)<tr><td>{{ __('pms.cash.local') }}</td><td class="r">{{ $m($x->base_amount) }} {{ $property->base_currency }}</td></tr>@endif
        <tr><td>{{ __('pms.opt.method') }}</td><td class="r">{{ $x->method }}</td></tr>
        @if ($x->reference)<tr><td>{{ __('pms.opt.reference') }}</td><td class="r">{{ $x->reference }}</td></tr>@endif
    </tbody>
</table>
<p>{{ __('pms.opt.deposit_receipt_note') }}</p>
<div class="sign"><span>{{ __('pms.cash.cashier_sig') }}</span><span>{{ __('pms.cash.signature') }}</span></div>
@endsection
