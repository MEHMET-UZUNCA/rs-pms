@extends('layouts.print')
@php $m = fn ($x) => number_format((float) $x, 2, ',', '.'); $d = fn ($v) => \Illuminate\Support\Carbon::parse($v)->format('d.m.Y'); @endphp
@section('title', __('pms.vch.document'))
@section('back', $back)
@section('doc-title')<b>{{ \App\Support\Text::upper(__('pms.vch.document')) }}</b>{{ $v->number }}<br>{{ $d($v->issued_at) }}@endsection
@section('content')
<table data-voucher-print>
    <tbody>
        <tr><td>{{ $type?->name }}</td><td class="r"><b>{{ $m($v->amount) }} {{ $v->currency_code }}</b></td></tr>
        @if ($v->issued_to_name)<tr><td>{{ __('pms.vch.issued_to') }}</td><td class="r">{{ $v->issued_to_name }}</td></tr>@endif
        <tr><td>{{ __('pms.vch.valid_until') }}</td><td class="r">{{ $v->valid_until ? $d($v->valid_until) : '—' }}</td></tr>
        @if ($status !== 'active')<tr><td>{{ __('pms.res.status') }}</td><td class="r"><b>{{ __('pms.vch.statuses.'.$status) }}</b></td></tr>@endif
        @if ($v->note)<tr><td colspan="2">{{ $v->note }}</td></tr>@endif
    </tbody>
</table>
<p>{{ __('pms.vch.document_note', ['hotel' => $property->name]) }}</p>
<div class="sign"><span>{{ __('pms.cash.cashier_sig') }}</span></div>
@endsection
