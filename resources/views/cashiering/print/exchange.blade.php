@extends('layouts.print')
@php $m = fn ($x, $d = 2) => number_format((float) $x, $d, ',', '.'); @endphp
@section('title', __('pms.cash.receipt'))
@section('back', route('cashier.index'))
@section('doc-title')<b>{{ \App\Support\Text::upper(__('pms.cash.receipt')) }}</b>{{ $x->document_no }}<br>{{ \Illuminate\Support\Carbon::parse($x->created_at)->format('d.m.Y H:i') }}@endsection
@section('content')
<dl class="meta">
    <div><dt>{{ __('pms.common.business_date') }}</dt><dd>{{ \Illuminate\Support\Carbon::parse($x->business_date)->format('d.m.Y') }}</dd></div>
    @if ($x->display_name)<div><dt>{{ __('pms.cash.guest') }}</dt><dd>{{ $x->display_name }}</dd></div>@endif
    <div><dt>{{ __('pms.common.user') }}</dt><dd>{{ $user }}</dd></div>
</dl>
<table data-exchange-receipt>
    <tbody>
        <tr><td>{{ __('pms.cash.foreign_amount') }}</td><td class="r">{{ $m($x->foreign_amount) }} {{ $x->currency_code }}</td></tr>
        <tr><td>{{ __('pms.cash.rate') }}</td><td class="r">{{ $m($x->exchange_rate, 4) }}</td></tr>
        <tr><td>{{ __('pms.cash.fee') }}</td><td class="r">{{ $m($x->fee_amount) }} {{ $property->base_currency }}</td></tr>
        <tr><td><b>{{ __('pms.cash.local') }}</b></td><td class="r"><b>{{ $m($x->local_amount) }} {{ $property->base_currency }}</b></td></tr>
    </tbody>
</table>
<div class="sign"><span>{{ __('pms.cash.cashier_sig') }}</span><span>{{ __('pms.cash.signature') }}</span></div>
@endsection
