@extends('layouts.print')
@php $m = fn ($x, $d = 2) => number_format((float) $x, $d, ',', '.'); @endphp
@section('title', __('pms.paid_out.receipt'))
@section('back', $back)
@section('doc-title')<b>{{ \App\Support\Text::upper(__('pms.paid_out.receipt')) }}</b>#{{ $p->id }}<br>{{ $p->created_at?->format('d.m.Y H:i') }}@endsection
@section('content')
<dl class="meta">
    <div><dt>{{ __('pms.common.business_date') }}</dt><dd>{{ \Illuminate\Support\Carbon::parse($p->business_date)->format('d.m.Y') }}</dd></div>
    @if ($reservation)
        <div><dt>{{ __('pms.invoice.guest') }}</dt><dd>{{ $reservation->profile?->display_name }}</dd></div>
        <div><dt>{{ __('pms.card.room') }}</dt><dd>{{ $reservation->room?->number }} · {{ $reservation->confirmation_number }}</dd></div>
    @else
        <div><dt>{{ __('pms.common.name') }}</dt><dd>{{ $folio->name }}</dd></div>
    @endif
    <div><dt>{{ __('pms.invoice.folio') }}</dt><dd>{{ $folio->folio_number }}</dd></div>
    <div><dt>{{ __('pms.common.user') }}</dt><dd>{{ $user }}</dd></div>
</dl>
<table data-paid-out-receipt>
    <tbody>
        <tr><td>{{ __('pms.billing.department_code') }}</td><td class="r">{{ $code->code }} {{ $code->name }}</td></tr>
        @if ($p->description)<tr><td>{{ __('pms.fixed.description') }}</td><td class="r">{{ $p->description }}</td></tr>@endif
        @if ($p->foreign_currency)
            <tr><td>{{ __('pms.cash.foreign_amount') }}</td><td class="r">{{ $m($p->foreign_amount) }} {{ $p->foreign_currency }}</td></tr>
            <tr><td>{{ __('pms.cash.rate') }}</td><td class="r">{{ $m($p->exchange_rate, 4) }}</td></tr>
        @endif
        <tr><td><b>{{ __('pms.paid_out.amount') }}</b></td><td class="r"><b>{{ $m($p->amount) }} {{ $property->base_currency }}</b></td></tr>
        @if ($p->reversed_by_id)<tr><td colspan="2"><b style="color:#b91c1c">{{ __('pms.paid_out.reversed') }}</b></td></tr>@endif
    </tbody>
</table>
<p class="small muted">{{ __('pms.paid_out.note') }}</p>
<div class="sign"><span>{{ __('pms.cash.cashier_sig') }}</span><span>{{ __('pms.paid_out.received_by') }}</span></div>
@endsection
