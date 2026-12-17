@extends('layouts.print')
@php $m = fn ($x) => number_format((float) $x, 2, ',', '.'); $d = fn ($v) => \Illuminate\Support\Carbon::parse($v)->format('d.m.Y'); @endphp
@section('title', __('pms.comm.statement'))
@section('back', $back)
@section('doc-title')<b>{{ \App\Support\Text::upper(__('pms.comm.statement')) }}</b>{{ $profile->display_name }}<br>{{ $d($from) }} – {{ $d($to) }}@endsection
@section('content')
<table data-commission-statement>
    <thead><tr><th>{{ __('pms.res.conf_no') }}</th><th>{{ __('pms.comm.voucher') }}</th><th>{{ __('pms.invoice.guest') }}</th><th>{{ __('pms.res.arrival') }}</th><th>{{ __('pms.res.departure') }}</th>
        <th class="r">{{ __('pms.comm.nights') }}</th><th class="r">{{ __('pms.comm.base') }}</th><th class="r">%</th><th class="r">{{ __('pms.comm.amount') }}</th><th>{{ __('pms.comm.status') }}</th></tr></thead>
    <tbody>
    @forelse ($rows as $r)
        <tr><td>{{ $r->confirmation_number }}</td><td>{{ $r->external_reference }}</td><td>{{ $r->guest }}</td><td>{{ $d($r->arrival_date) }}</td><td>{{ $d($r->departure_date) }}</td>
            <td class="r">{{ $r->nights }}</td><td class="r">{{ $m($r->base_amount) }}</td><td class="r">{{ $r->percent !== null ? rtrim(rtrim(number_format((float) $r->percent, 2, ',', ''), '0'), ',') : '' }}</td>
            <td class="r">{{ $m($r->commission_amount) }} {{ $r->currency_code }}</td><td>{{ __('pms.comm.statuses.'.$r->status) }}@if ($r->paid_reference) ({{ $r->paid_reference }})@endif</td></tr>
    @empty
        <tr><td colspan="10" class="muted">{{ __('pms.comm.none') }}</td></tr>
    @endforelse
    </tbody>
</table>
<table class="totals">
    <tr class="big"><td>{{ __('pms.comm.total') }}</td><td class="r">{{ $m($rows->sum('commission_amount')) }}</td></tr>
    <tr><td class="muted">{{ __('pms.comm.statuses.paid') }}</td><td class="r muted">{{ $m($rows->where('status', 'paid')->sum('commission_amount')) }}</td></tr>
</table>
@endsection
