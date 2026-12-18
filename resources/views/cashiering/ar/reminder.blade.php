@extends('layouts.print')
@section('title', __('pms.ar.reminder').' '.$a->account_number)
@section('back', route('ar.show', $a->id))
@section('doc-title')<b>{{ __('pms.ar.reminder_title', ['level' => $level]) }}</b><br><span class="small muted">{{ $bd->format('d.m.Y') }}</span>@endsection
@section('content')
@php $m = fn ($v) => number_format((float) $v, 2, ',', '.'); @endphp
<p><b>{{ $a->name }}</b>@if ($a->contact_name)<br>{{ $a->contact_name }}@endif</p>
<p>{{ __('pms.ar.reminder_text.'.$level) }}</p>
<table data-reminder>
    <thead><tr><th>{{ __('pms.ar.document') }}</th><th>{{ __('pms.common.date') }}</th><th>{{ __('pms.ar.due') }}</th><th class="r">{{ __('pms.ar.open') }}</th></tr></thead>
    <tbody>
    @foreach ($overdue as $i)
        <tr><td>{{ $i->invoice_number ?: $i->folio_number ?: __('pms.ar.manual') }}</td><td>{{ \Illuminate\Support\Carbon::parse($i->document_date)->format('d.m.Y') }}</td>
            <td>{{ \Illuminate\Support\Carbon::parse($i->due_date)->format('d.m.Y') }}</td><td class="r">{{ $m($i->open_amount) }}</td></tr>
    @endforeach
    <tr><td colspan="3"><b>{{ __('pms.ar.total_overdue') }}</b></td><td class="r"><b>{{ $m($overdue->sum('open_amount')) }} {{ $a->currency_code }}</b></td></tr>
    </tbody>
</table>
@if ($credits->isNotEmpty())
{{-- EKSIK-111: açık alacaklar ve dağıtılmamış tahsilatlar --}}
<table data-reminder-credits style="margin-top:10px">
    <thead><tr><th>{{ __('pms.ar.credits') }}</th><th>{{ __('pms.common.date') }}</th><th class="r">{{ __('pms.billing.amount') }}</th></tr></thead>
    <tbody>
    @foreach ($credits as $c)
        <tr><td>{{ $c->invoice_number ?: $c->reference }}</td><td>{{ \Illuminate\Support\Carbon::parse($c->date)->format('d.m.Y') }}</td><td class="r">{{ $m($c->amount) }}</td></tr>
    @endforeach
    <tr><td colspan="2"><b>{{ __('pms.ar.net_due') }}</b></td><td class="r"><b>{{ $m($overdue->sum('open_amount') + $credits->sum('amount')) }} {{ $a->currency_code }}</b></td></tr>
    </tbody>
</table>
@endif
<p style="margin-top:12px">{{ __('pms.ar.reminder_close') }}<br><br>{{ $currentProperty->name }}</p>
@endsection
