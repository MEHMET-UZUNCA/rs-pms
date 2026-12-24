{{-- Ödeme makbuzu (Suite8 payment receipt): folyo ödemesi / depozito ($p, $folio) ya da cari tahsilat ($a). Fatura değildir. --}}
@extends('layouts.print')
@php
    $m = fn ($x, $d = 2) => number_format((float) $x, $d, ',', '.');
    $a ??= null;
    $amount = $a ? (float) $p->amount : -(float) $p->amount;   // folyoda ödeme eksi yazılır
    $refund = $amount < 0;
    $base = $a ? $a->currency_code : $property->base_currency;
@endphp
@section('title', __('pms.payment_receipt.title'))
@section('back', $back)
@section('doc-title')<b>{{ \App\Support\Text::upper(__('pms.payment_receipt.title')) }}</b>#{{ $p->id }}<br>{{ $p->created_at ? \Illuminate\Support\Carbon::parse($p->created_at)->format('d.m.Y H:i') : '' }}@endsection
@section('content')
<dl class="meta">
    <div><dt>{{ __('pms.common.business_date') }}</dt><dd>{{ \Illuminate\Support\Carbon::parse($p->business_date)->format('d.m.Y') }}</dd></div>
    @if ($a)
        <div><dt>{{ __('pms.payment_receipt.account') }}</dt><dd>{{ $a->account_number }} {{ $a->name }}</dd></div>
        <div><dt>{{ __('pms.payment_receipt.payment_date') }}</dt><dd>{{ \Illuminate\Support\Carbon::parse($p->payment_date)->format('d.m.Y') }}</dd></div>
    @else
        @if ($reservation)
            <div><dt>{{ __('pms.invoice.guest') }}</dt><dd>{{ $reservation->profile?->display_name }}</dd></div>
            <div><dt>{{ __('pms.card.room') }}</dt><dd>{{ $reservation->room?->number }} · {{ $reservation->confirmation_number }}</dd></div>
        @else
            <div><dt>{{ __('pms.common.name') }}</dt><dd>{{ $folio->name }}</dd></div>
        @endif
        <div><dt>{{ __('pms.invoice.folio') }}</dt><dd>{{ $folio->folio_number }}</dd></div>
    @endif
    <div><dt>{{ __('pms.common.user') }}</dt><dd>{{ $user }}</dd></div>
</dl>
<table data-payment-receipt>
    <tbody>
        <tr><td>{{ __('pms.billing.payment_code') }}</td><td class="r">{{ $code->code }} {{ $code->name }}</td></tr>
        @if ($text = $a ? $p->reference : $p->description)<tr><td>{{ $a ? __('pms.ar.reference') : __('pms.fixed.description') }}</td><td class="r">{{ $text }}</td></tr>@endif
        @if (! $a && $p->foreign_currency)
            <tr><td>{{ __('pms.cash.foreign_amount') }}</td><td class="r">{{ $m(abs((float) $p->foreign_amount)) }} {{ $p->foreign_currency }}</td></tr>
            <tr><td>{{ __('pms.cash.rate') }}</td><td class="r">{{ $m($p->exchange_rate, 4) }}</td></tr>
        @endif
        <tr><td><b>{{ $refund ? __('pms.payment_receipt.refunded') : __('pms.payment_receipt.amount') }}</b></td><td class="r"><b>{{ $m(abs($amount)) }} {{ $base }}</b></td></tr>
        @if ($reversed ?? (bool) ($p->reversed_by_id ?? null))<tr><td colspan="2"><b style="color:#b91c1c">{{ __('pms.paid_out.reversed') }}</b></td></tr>@endif
    </tbody>
</table>
<p class="small muted">{{ __('pms.payment_receipt.note') }}</p>
<div class="sign"><span>{{ __('pms.cash.cashier_sig') }}</span><span>{{ __($refund ? 'pms.payment_receipt.received_by' : 'pms.payment_receipt.paid_by') }}</span></div>
@endsection
