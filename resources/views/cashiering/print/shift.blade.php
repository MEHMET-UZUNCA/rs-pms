@extends('layouts.print')
@php $m = fn ($x) => number_format((float) $x, 2, ',', '.'); @endphp
@section('title', __('pms.cashier.report'))
@section('back', route('cashier.index'))
@section('actions')@if (session('status'))<span role="status" data-flash-status style="color:#15803d;font-weight:600">{{ session('status') }}</span>@endif @endsection
@section('doc-title')<b>{{ \App\Support\Text::upper(__('pms.cashier.report')) }}</b>#{{ $cashier->number }} {{ $cashier->name }}<br>{{ \Illuminate\Support\Carbon::parse($shift->business_date)->format('d.m.Y') }} · {{ __('pms.cashier.statuses.'.$shift->status) }}@endsection
@section('content')
<dl class="meta">
    <div><dt>{{ __('pms.cashier.opened') }}</dt><dd>{{ \Illuminate\Support\Carbon::parse($shift->opened_at)->format('d.m.Y H:i') }}</dd></div>
    <div><dt>{{ __('pms.cashier.closed') }}</dt><dd>{{ $shift->closed_at ? \Illuminate\Support\Carbon::parse($shift->closed_at)->format('d.m.Y H:i') : '—' }}</dd></div>
</dl>
<h3>{{ __('pms.cashier.payments') }}</h3>
<table>
    <thead><tr><th>{{ __('pms.billing.payment_code') }}</th><th>{{ __('pms.cashier.currency') }}</th><th class="r">{{ __('pms.cashier.count') }}</th><th class="r">{{ __('pms.cashier.system') }}</th><th class="r">{{ __('pms.cashier.counted') }}</th><th class="r">{{ __('pms.cashier.difference') }}</th><th class="r">{{ __('pms.cashier.base_amount') }}</th></tr></thead>
    <tbody>
    @forelse ($totals as $t)
        @php $saved = $closedTotals[$t->transaction_code_id.'|'.$t->currency_code] ?? null; @endphp
        <tr><td>{{ $t->code }} {{ $t->name }}</td><td>{{ $t->currency_code }}</td><td class="r">{{ $t->count }}</td><td class="r">{{ $m($t->system_amount) }}</td>
            <td class="r">{{ $saved ? $m($saved->counted_amount) : '' }}</td><td class="r">{{ $saved ? $m($saved->difference) : '' }}</td><td class="r">{{ $m($t->base_amount) }}</td></tr>
    @empty
        <tr><td colspan="7" class="muted">{{ __('pms.cashier.no_payments') }}</td></tr>
    @endforelse
    </tbody>
</table>
<h3>{{ __('pms.cashier.charges') }}</h3>
<table>
    <thead><tr><th>{{ __('pms.billing.department_code') }}</th><th class="r">{{ __('pms.cashier.count') }}</th><th class="r">{{ __('pms.fixed.amount') }}</th></tr></thead>
    <tbody>
    @forelse ($charges as $c)<tr><td>{{ $c->code }} {{ $c->name }}</td><td class="r">{{ $c->cnt }}</td><td class="r">{{ $m($c->amount) }}</td></tr>
    @empty<tr><td colspan="3" class="muted">—</td></tr>@endforelse
    </tbody>
</table>
@if ($shift->notes)<p><b>{{ __('pms.cashier.notes') }}:</b> {{ $shift->notes }}</p>@endif
@if ($movements['exchanges']->isNotEmpty() || $movements['transfers']->isNotEmpty() || $movements['deposits']['rows']->isNotEmpty())
<h3>{{ __('pms.cash.movements') }}</h3>
<table data-shift-movements>
    <tbody>
    @foreach ($movements['exchanges'] as $x)
        <tr><td>{{ $x->document_no }} {{ __('pms.cash.exchange') }} {{ $x->display_name }}</td><td class="r">+{{ $m($x->foreign_amount) }} {{ $x->currency_code }}</td><td class="r">−{{ $m($x->local_amount) }}</td></tr>
    @endforeach
    @foreach ($movements['deposits']['rows'] as $dm)
        <tr data-deposit-move @if ($dm->kind === 'withhold' && $dm->reversed_at) style="opacity:.6" @endif><td>{{ $dm->document_no }} {{ $dm->kind === 'withhold' ? __('pms.opt.deposit_applied_row') : ($dm->kind === 'security_deposit_in' ? __('pms.opt.deposit_in') : __('pms.opt.deposit_out')) }} {{ $dm->display_name }} ({{ $dm->confirmation_number }})@if ($dm->kind === 'withhold' && $dm->reversed_at) <span data-deposit-reversed>({{ __('pms.billing.reversed') }})</span>@endif</td>
            <td class="r">{{ $dm->kind === 'withhold' ? '·' : ($dm->kind === 'security_deposit_in' ? '+' : '−') }}{{ $m($dm->amount) }} {{ $dm->currency_code }}</td><td>{{ $dm->code }} {{ $dm->code_name }}</td></tr>
    @endforeach
    @foreach ($movements['deposits']['totals'] as $cur => $tot)
        <tr data-deposit-total><td><b>{{ __('pms.opt.deposits_cash') }} {{ $cur }}</b></td><td class="r"><b>{{ $m($tot['in'] - $tot['out']) }} {{ $cur }}</b></td>
            <td>{{ __('pms.opt.deposit_net_applied', ['in' => $m($tot['in']), 'out' => $m($tot['out']), 'applied' => $m($tot['applied'] ?? 0), 'held' => $m($tot['in'] - $tot['out'] - ($tot['applied'] ?? 0))]) }}</td></tr>
    @endforeach
    @foreach ($movements['transfers'] as $t)
        @php $out = (int) $t->from_shift_id === (int) $shift->id; @endphp
        <tr><td>{{ __('pms.cash.kinds.'.$t->kind) }} @if ($t->kind === 'transfer'){{ $out ? '→ #'.$t->to_number.' '.$t->to_name : '← #'.$t->from_number.' '.$t->from_name }}@endif · {{ __('pms.cash.status.'.$t->status) }}</td>
            <td class="r">{{ $out ? '−' : '+' }}{{ $m($t->amount) }} {{ $t->currency_code }}</td><td>{{ $t->note }}</td></tr>
    @endforeach
    </tbody>
</table>
@endif
<div class="sign"><span>{{ __('pms.invoice.cashier') }}</span><span>{{ __('pms.cashier.supervisor') }}</span></div>
@endsection
