@extends('layouts.print')
@section('title', __('pms.ar.statement').' '.$a->account_number)
@section('back', route('ar.show', $a->id))
@section('doc-title')<b>{{ __('pms.ar.statement') }}</b><br><span class="small muted">{{ $from->format('d.m.Y') }} – {{ $to->format('d.m.Y') }}</span>@endsection
@section('content')
@php $m = fn ($v) => number_format((float) $v, 2, ',', '.'); @endphp
<p><b>{{ $a->name }}</b> · {{ __('pms.ar.number') }} {{ $a->account_number }}@if ($a->contact_name)<br>{{ $a->contact_name }}@endif</p>
<table data-statement>
    <thead><tr><th>{{ __('pms.common.date') }}</th><th>{{ __('pms.ar.document') }}</th><th>{{ __('pms.ar.reference') }}</th><th>{{ __('pms.ar.due') }}</th>
        <th class="r">{{ __('pms.ar.debit') }}</th><th class="r">{{ __('pms.ar.credit') }}</th><th class="r">{{ __('pms.ar.balance') }}</th></tr></thead>
    <tbody>
        <tr><td colspan="6"><b>{{ __('pms.ar.opening') }}</b></td><td class="r"><b>{{ $m($st['opening']) }}</b></td></tr>
        @foreach ($st['lines'] as $l)
            <tr><td>{{ \Illuminate\Support\Carbon::parse($l->date)->format('d.m.Y') }}</td><td>{{ $l->kind === 'invoice' ? ($l->document ?: __('pms.ar.manual')) : $l->document }}</td><td>{{ $l->reference }}</td>
                <td>{{ $l->due_date ? \Illuminate\Support\Carbon::parse($l->due_date)->format('d.m.Y') : '' }}</td>
                <td class="r">{{ $l->debit ? $m($l->debit) : '' }}</td><td class="r">{{ $l->credit ? $m($l->credit) : '' }}</td><td class="r">{{ $m($l->balance) }}</td></tr>
        @endforeach
        <tr><td colspan="6"><b>{{ __('pms.ar.closing') }}</b></td><td class="r"><b>{{ $m($st['closing']) }} {{ $a->currency_code }}</b></td></tr>
    </tbody>
</table>
<p class="small muted" style="margin-top:8px">{{ __('pms.ar.aging.current') }} {{ $m($aging['current']) }} · 1–30 {{ $m($aging['d30']) }} · 31–60 {{ $m($aging['d60']) }} · 61–90 {{ $m($aging['d90']) }} · 90+ {{ $m($aging['over90']) }}@if (abs($aging['unallocated']) >= 0.005) · {{ __('pms.ar.aging.unallocated') }} {{ $m($aging['unallocated']) }}@endif · <b data-aging-total>{{ __('pms.ar.aging.total') }} {{ $m($aging['total']) }}</b></p>
@endsection
