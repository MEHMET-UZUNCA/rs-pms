@extends('layouts.print')
@php $m = fn ($x) => number_format((float) $x, 2, ',', '.'); @endphp
@php
    $fx = $invoice->print_currency_code ? (float) $invoice->print_exchange_rate : null;
    // HATA-121 (folyo basımı gibi): kayıt basım dövizinde yazılmışsa kendi döviz tutarı (satır kaydın tamamı değilse oranıyla), değilse fatura günü kuru
    $fxLine = fn ($l) => $l->foreign_currency === $invoice->print_currency_code && $l->foreign_amount !== null && abs((float) $l->posting_amount) >= 0.005
        ? round((float) $l->foreign_amount * (float) $l->gross_amount / (float) $l->posting_amount, 2) : round((float) $l->gross_amount / $fx, 2);
@endphp
@php $docTitle = $invoice->type === 'credit_note' ? __('pms.invoice.credit_note') : __('pms.invoice.title'); @endphp
@section('title', $docTitle.' '.$invoice->invoice_number)
@section('back', $back)
@section('actions')
    @if ($phone !== null)<a href="{{ request()->fullUrlWithQuery(['phone' => $phone ? 0 : 1]) }}" data-phone-details>{{ __($phone ? 'pms.invoice.phone_hide' : 'pms.invoice.phone_show') }}</a>@endif
    @if ($invoice->type === 'invoice' && $invoice->status === 'issued' && Gate::allows('permission', 'cashiering.credit_bill'))
        <form method="POST" action="{{ route('invoices.credit', $invoice->id) }}" style="display:inline" data-credit-bill onsubmit="return confirm(@js(__('pms.invoice.credit_confirm')))">@csrf
            <select name="reason_code_id" required aria-label="{{ __('pms.invoice.credit_reason') }}" data-credit-reason>
                <option value="">{{ __('pms.invoice.credit_reason') }}…</option>
                @foreach ($creditReasons as $reason)<option value="{{ $reason->id }}">{{ $reason->code }} — {{ $reason->name }}</option>@endforeach
            </select>
            <button type="submit">{{ __('pms.invoice.credit') }}</button></form>
    @endif
    {{-- Yazdırma sayacı yalnız gerçek yazdırmada artar (HATA-34) --}}
    <script>
        window.addEventListener('afterprint', () => fetch(@js(route('invoices.printed', $invoice->id)), {method: 'POST', credentials: 'same-origin',
            headers: {'X-CSRF-TOKEN': @js(csrf_token()), 'Accept': 'application/json'}}));
    </script>
@endsection
@section('doc-title')<b>{{ \App\Support\Text::upper($docTitle) }}</b>{{ __('pms.invoice.no') }} {{ $invoice->invoice_number }}<br>{{ \Illuminate\Support\Carbon::parse($invoice->business_date)->format('d.m.Y') }}@if ($invoice->status === 'cancelled')<br><b style="color:#b91c1c">{{ __('pms.invoice.cancelled') }}</b>@endif @endsection
@section('content')
<dl class="meta">
    <div><dt>{{ __('pms.invoice.bill_to') }}</dt><dd>{{ $invoice->bill_to_name }}</dd></div>
    @if ($invoice->bill_to_tax_number)<div><dt>{{ __('pms.prof.tax_office') }} / {{ __('pms.prof.tax_number') }}</dt><dd>{{ $invoice->bill_to_tax_office }} {{ $invoice->bill_to_tax_number }}</dd></div>@endif
    @if ($invoice->bill_to_address)<div><dt>{{ __('pms.prof.address') }}</dt><dd>{{ $invoice->bill_to_address }}</dd></div>@endif
    @if ($reservation)
        <div><dt>{{ __('pms.invoice.guest') }}</dt><dd>{{ $reservation->profile?->display_name }}</dd></div>
        <div><dt>{{ __('pms.card.room') }}</dt><dd>{{ $reservation->room?->number }} · {{ $reservation->arrival_date->format('d.m.Y') }} – {{ $reservation->departure_date->format('d.m.Y') }}</dd></div>
        <div><dt>{{ __('pms.res.conf_no') }}</dt><dd>{{ $reservation->confirmation_number }}</dd></div>
    @endif
    <div><dt>{{ __('pms.invoice.folio') }}</dt><dd>{{ $folio->folio_number }}</dd></div>
    @if ($original)<div data-credit-for><dt>{{ __('pms.invoice.credit_for') }}</dt><dd>{{ $original->invoice_number }} · {{ \Illuminate\Support\Carbon::parse($original->business_date)->format('d.m.Y') }}</dd></div>@endif
    @if ($creditNote)<div data-credited-by><dt>{{ __('pms.invoice.credited_by') }}</dt><dd><a href="{{ route('invoices.show', $creditNote->id) }}">{{ $creditNote->invoice_number }}</a></dd></div>@endif
    @if (($creditNote || $original) && $cancelReason)<div data-credit-reason-shown><dt>{{ __('pms.invoice.credit_reason') }}</dt><dd>{{ $cancelReason }}</dd></div>@endif
</dl>
@if (session('status'))<p role="status">{{ session('status') }}</p>@endif
@if (session('error'))<p role="alert" style="color:#b91c1c">{{ session('error') }}</p>@endif
<table>
    <thead><tr><th>{{ __('pms.common.date') }}</th><th>{{ __('pms.fixed.description') }}</th><th class="r">{{ __('pms.billing.qty') }}</th><th class="r">{{ __('pms.invoice.net') }}</th><th class="r">{{ __('pms.invoice.vat') }}</th><th class="r">{{ __('pms.invoice.gross') }}</th>@if ($fx)<th class="r">{{ $invoice->print_currency_code }}</th>@endif</tr></thead>
    <tbody>
    @foreach ($lines as $l)
        <tr><td>{{ $l->stay_date ? \Illuminate\Support\Carbon::parse($l->stay_date)->format('d.m.Y') : '' }}</td><td>{{ $l->description }}@isset($sources[$l->posting_id]) <span class="small" data-posting-source>{{ $sources[$l->posting_id] }}</span>@endisset</td>
            <td class="r">{{ rtrim(rtrim(number_format((float) $l->quantity, 2, ',', ''), '0'), ',') }}</td><td class="r">{{ $m($l->net_amount) }}</td><td class="r">{{ $m($l->tax_amount) }}</td><td class="r">{{ $m($l->gross_amount) }}</td>@if ($fx)<td class="r">{{ $m($fxLine($l)) }}</td>@endif</tr>
    @endforeach
    </tbody>
</table>
<table class="totals">
    @foreach ($taxes as $t)<tr><td>{{ __('pms.invoice.vat') }} %{{ rtrim(rtrim(number_format($t['rate'], 2, ',', ''), '0'), ',') }} ({{ __('pms.invoice.base') }} {{ $m($t['base']) }})</td><td class="r">{{ $m($t['tax']) }}</td></tr>@endforeach
    <tr><td>{{ __('pms.invoice.total_net') }}</td><td class="r">{{ $m($invoice->total_net) }}</td></tr>
    <tr><td>{{ __('pms.invoice.total_vat') }}</td><td class="r">{{ $m($invoice->total_tax) }}</td></tr>
    <tr class="big"><td>{{ __('pms.invoice.total') }} ({{ $invoice->currency_code }})</td><td class="r">{{ $m($invoice->total_gross) }}</td></tr>
    @if ($fx)
        {{-- Suite8 folio currency: döviz toplamı satırların toplamı (dövizde yazılan kayıt kendi tutarıyla, diğerleri fatura günü kuruyla) --}}
        <tr class="big" data-print-currency><td>{{ __('pms.invoice.total') }} ({{ $invoice->print_currency_code }})</td><td class="r">{{ $m($lines->sum(fn ($l) => $fxLine($l))) }}</td></tr>
        <tr data-print-rate><td class="muted">{{ __('pms.invoice.rate_line', ['currency' => $invoice->print_currency_code, 'rate' => number_format($fx, 4, ',', '.'), 'base' => $invoice->currency_code, 'date' => \Illuminate\Support\Carbon::parse($invoice->business_date)->format('d.m.Y')]) }}</td><td></td></tr>
    @endif
    <tr><td class="muted">{{ __('pms.invoice.paid') }}</td><td class="r muted">{{ $m($invoice->total_paid) }}</td></tr>
    {{-- EKSIK-72: açık bakiyeyle kesilen faturada ödenecek tutar --}}
    @php $due = round((float) $invoice->total_gross - (float) $invoice->total_paid, 2); @endphp
    @if ($invoice->type === 'invoice' && $due >= 0.01)<tr class="big" data-balance-due><td>{{ __('pms.invoice.balance_due') }} ({{ $invoice->currency_code }})</td><td class="r">{{ $m($due) }}</td></tr>@endif
</table>
@foreach ($exemptions ?? [] as $ex)
    <p data-tax-exemption-note><b>{{ __('pms.tax_ex.invoice_label') }}:</b> {{ $ex->code }} {{ $ex->name }}@if ($ex->invoice_note) — {{ $ex->invoice_note }}@endif @if ($exemptionNumber) ({{ __('pms.tax_ex.number') }}: {{ $exemptionNumber }})@endif</p>
@endforeach
<div class="sign"><span>{{ __('pms.invoice.received_by') }}</span><span>{{ __('pms.invoice.issued_by') }}: {{ $issuer }}</span></div>
@endsection
