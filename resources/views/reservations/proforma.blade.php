{{-- SORU-19/9: bilgi faturası / proforma (Suite8 Information Invoice) — konaklamanın tahmini dökümü, mali belge değil. --}}
@extends('layouts.print')
@php
    $m = fn ($x) => number_format((float) $x, 2, ',', '.');
    $t = fn (string $k, array $a = []) => __('pms.proforma.'.$k, $a, $lang);
    $q = fn ($x) => rtrim(rtrim(number_format((float) $x, 2, ',', ''), '0'), ',');
@endphp
@section('title', $t('title').' '.$r->confirmation_number)
@section('back', $back)
@section('actions')
    <form method="GET" action="{{ route('reservations.proforma', $r) }}" style="display:flex;gap:6px">
        <select name="lang" aria-label="{{ __('pms.language') }}" onchange="this.form.submit()">@foreach (config('app.locales') as $code => $label)<option value="{{ $code }}" @selected($code === $lang)>{{ $label }}</option>@endforeach</select>
    </form>
@endsection
@section('doc-title')<b>{{ \App\Support\Text::upper($t('title'), $lang) }}</b>{{ $t('not_fiscal') }}<br>{{ $t('conf_no') }} {{ $r->confirmation_number }} · {{ now()->format('d.m.Y') }}@endsection
@section('content')
<dl class="meta" data-proforma="{{ $r->id }}">
    <div><dt>{{ $t('guest') }}</dt><dd>{{ $billTo['name'] }}</dd></div>
    <div><dt>{{ $t('room') }}</dt><dd>{{ $r->room?->number }} {{ $r->roomType?->code }}</dd></div>
    <div><dt>{{ $t('stay') }}</dt><dd>{{ $r->arrival_date->format('d.m.Y') }} – {{ $r->departure_date->format('d.m.Y') }}</dd></div>
    <div><dt>{{ $t('rate_code') }}</dt><dd>{{ $r->rateCode?->code }}</dd></div>
    @if ($billTo['address'] ?? null)<div><dt>{{ $t('address') }}</dt><dd>{{ $billTo['address'] }}</dd></div>@endif
</dl>
<table>
    <thead><tr><th>{{ $t('date') }}</th><th>{{ $t('code') }}</th><th>{{ $t('description') }}</th><th class="r">{{ $t('qty') }}</th><th class="r">{{ $t('charges') }}</th><th class="r">{{ $t('payments') }}</th></tr></thead>
    <tbody>
    @foreach ($posted as $p)
        <tr><td>{{ \Illuminate\Support\Carbon::parse($p->business_date)->format('d.m.Y') }}</td><td>{{ $p->code }}</td>
            <td>{{ $p->description }}@if ($p->foreign_currency) <span class="muted small">({{ $p->foreign_currency }} {{ $m(abs($p->foreign_amount)) }})</span>@endif</td>
            <td class="r">{{ $p->amount > 0 ? $q($p->quantity) : '' }}</td><td class="r">{{ $p->amount > 0 ? $m($p->amount) : '' }}</td><td class="r">{{ $p->amount < 0 ? $m(-$p->amount) : '' }}</td></tr>
    @endforeach
    @if ($deposit != 0)
        <tr data-proforma-deposit><td></td><td></td><td>{{ $t('deposit') }}</td><td></td><td></td><td class="r">{{ $m($deposit) }}</td></tr>
    @endif
    @if ($expected)
        <tr><td colspan="6"><b>{{ $t('expected') }}</b></td></tr>
        @foreach ($expected as $e)
            <tr data-proforma-expected><td>{{ \Illuminate\Support\Carbon::parse($e['date'])->format('d.m.Y') }}</td><td>{{ $e['code'] }}</td><td>{{ $e['description'] }}@if ($e['foreign'] ?? null) <span class="muted small">({{ $e['foreign']['currency'] }} {{ $m($e['foreign']['amount']) }})</span>@endif</td>
                <td class="r">{{ $q($e['quantity']) }}</td><td class="r">{{ $e['amount'] === null ? '—' : $m($e['amount']) }}</td><td></td></tr>
        @endforeach
    @endif
    </tbody>
</table>
<table class="totals">
    <tr><td>{{ $t('posted_charges') }}</td><td class="r">{{ $m($charges) }}</td></tr>
    <tr><td>{{ $t('expected_charges') }}</td><td class="r">{{ $m($expected_total) }}</td></tr>
    <tr><td>{{ $t('total_payments') }}</td><td class="r">{{ $m($payments) }}</td></tr>
    <tr class="big"><td>{{ $t('balance') }} ({{ $currency }})</td><td class="r" data-proforma-balance>{{ $m($balance) }}</td></tr>
</table>
@if ($no_rate)<p class="small" data-proforma-no-rate><b>{{ $t('no_rate', ['currency' => implode(', ', $no_rate)]) }}</b></p>@endif
<div class="small" data-proforma-body>{{ $body }}</div>
<p class="small muted">{{ $t('note') }}</p>
@endsection
