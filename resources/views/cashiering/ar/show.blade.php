@extends('layouts.app')
@section('title', $a->account_number.' '.$a->name)
@section('content')
@php $m = fn ($v) => number_format((float) $v, 2, ',', '.'); $bal = $aging['total']; @endphp
<div class="win flex-1" data-ar-account="{{ $a->account_number }}">
    <div class="win-title"><span>{{ __('pms.ar.title') }} — {{ $a->account_number }} {{ $a->name }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ $type?->code }} · {{ __('pms.ar.statuses.'.$a->status) }} · {{ __('pms.ar.terms') }}: {{ $a->payment_terms_days }}</span></div>
    <div class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-3">
        @if ($errors->any())<div class="flash flash-error" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
        @if (session('ar_payment_receipt'))
            <div class="flash flex items-center gap-3" data-ar-receipt>{{ __('pms.payment_receipt.ask') }} <a href="{{ route('ar.payment.receipt', [$a->id, session('ar_payment_receipt')]) }}" class="btn btn-primary !h-7">{{ __('pms.payment_receipt.print') }}</a></div>
        @endif
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('ar.edit', $a->id) }}" class="btn">{{ __('pms.common.edit') }}</a>
            <form method="GET" action="{{ route('ar.statement', $a->id) }}" target="_blank" class="flex gap-1 items-center" data-statement-form>
                <input name="from" value="{{ $bd->startOfMonth()->format('d.m.Y') }}" class="input w-24 !h-8" aria-label="{{ __('pms.ooo.from') }}">
                <input name="to" value="{{ $bd->format('d.m.Y') }}" class="input w-24 !h-8" aria-label="{{ __('pms.ooo.to') }}">
                <button class="btn">{{ __('pms.ar.statement') }}</button>
                {{-- Düşük (a): tarih alanlarını e-posta formuna resources/js/app.js kopyalar (data-copy-fields; satır içi onclick yok) --}}
                @if ($a->statement_email)<button type="submit" form="mail-statement" class="btn" title="{{ $a->statement_email }}" data-copy-fields="from,to">{{ __('pms.ar.statement_send') }}</button>@endif
            </form>
            <form method="POST" action="{{ route('ar.statement.mail', $a->id) }}" id="mail-statement" hidden>@csrf<input type="hidden" name="from"><input type="hidden" name="to"></form>
            <a href="{{ route('ar.reminder', $a->id) }}" class="btn" target="_blank" data-confirm="{{ __('pms.ar.reminder_confirm') }}">{{ __('pms.ar.reminder') }}</a>
            <a href="{{ route('ar.show', [$a->id, 'all' => $all ? null : 1]) }}" class="btn">{{ $all ? __('pms.ar.only_open') : __('pms.ar.show_all') }}</a>
            <a href="{{ route('ar.index') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }}</a>
        </div>

        <section class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-2" data-ar-aging>
            @foreach (['total', 'current', 'd30', 'd60', 'd90', 'over90', 'unallocated'] as $k)
                <div class="win !min-h-fit p-2"><div class="text-[11px] text-muted">{{ __('pms.ar.aging.'.$k) }}</div>
                    <div @class(['tabular-nums font-semibold', 'text-danger' => in_array($k, ['d30', 'd60', 'd90', 'over90'], true) && $aging[$k] > 0])>{{ $m($aging[$k]) }}</div></div>
            @endforeach
            <div class="win !min-h-fit p-2"><div class="text-[11px] text-muted">{{ __('pms.ar.credit_limit') }}</div>
                <div @class(['tabular-nums font-semibold', 'text-danger' => $a->credit_limit !== null && $bal > (float) $a->credit_limit])>{{ $a->credit_limit !== null ? $m($a->credit_limit) : '—' }}</div></div>
        </section>
        @if ($a->restricted_reason)<p class="text-[13px] text-danger">{{ $a->restricted_reason }}</p>@endif

        <div class="grid gap-3 xl:grid-cols-[3fr_2fr]">
            <section class="win !min-h-fit min-w-0">
                <div class="px-3 py-2 font-semibold text-[13px] border-b border-line">{{ __('pms.ar.invoices') }}@unless ($all) <span class="font-normal text-muted">({{ __('pms.ar.recent_hint', ['days' => $days]) }})</span>@endunless</div>
                <form method="POST" action="{{ route('ar.payment', $a->id) }}" id="pay-form">@csrf</form>
                <div class="overflow-x-auto"><table class="grid-table text-[13px] min-w-[40rem]" data-ar-invoices>
                    <thead><tr><th></th><th>{{ __('pms.ar.document') }}</th><th>{{ __('pms.common.date') }}</th><th>{{ __('pms.ar.due') }}</th><th>{{ __('pms.ar.reference') }}</th>
                        <th class="text-right">{{ __('pms.billing.amount') }}</th><th class="text-right">{{ __('pms.ar.open') }}</th><th>{{ __('pms.res.status') }}</th></tr></thead>
                    <tbody>
                    @forelse ($invoices as $i)
                        @php $late = \Carbon\CarbonImmutable::parse($i->due_date)->lt($bd) && (float) $i->open_amount > 0; @endphp
                        <tr>
                            <td>@if ((float) $i->open_amount > 0)<input type="checkbox" name="invoices[]" value="{{ $i->id }}" form="pay-form" aria-label="{{ __('pms.ar.select') }}">@endif</td>
                            <td>@if (in_array($i->kind, \App\Domain\Receivables\ArService::ADJUSTING, true)){{ __('pms.ar.kinds.'.$i->kind) }}@else{{ $i->invoice_number ?: ($i->folio_number ? __('pms.ar.folio_short').' '.$i->folio_number : __('pms.ar.manual')) }}@endif</td>
                            <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($i->document_date)->format('d.m.Y') }}</td>
                            <td @class(['whitespace-nowrap', 'text-danger font-semibold' => $late])>{{ \Illuminate\Support\Carbon::parse($i->due_date)->format('d.m.Y') }}</td>
                            <td class="max-w-0 w-1/3 truncate" title="{{ $i->reference }}">{{ $i->reference }}</td>
                            <td class="text-right tabular-nums">{{ $m($i->amount) }}</td><td class="text-right tabular-nums font-semibold">{{ $m($i->open_amount) }}</td>
                            <td>{{ __('pms.ar.inv_statuses.'.$i->status) }}
                                @if ((float) $i->open_amount <= -0.005 && in_array($i->kind, ['invoice', 'transfer_in'], true) && $i->status !== 'disputed')
                                    {{-- EKSIK-111: açık alacak işaretli (yoksa en eski) faturaya uygulanır --}}
                                    <button form="pay-form" formaction="{{ route('ar.credit.apply', [$a->id, $i->id]) }}" formnovalidate class="btn !h-7 ml-1" data-ar-apply-credit
                                        title="{{ __('pms.ar.apply_credit_hint') }}">{{ __('pms.ar.apply_credit') }}</button>
                                @endif</td>
                        </tr>
                    @empty<tr><td colspan="8" class="text-muted">{{ __('pms.common.no_records') }}</td></tr>@endforelse
                    </tbody>
                </table></div>
                {{-- Suite8 A/R: işaretli faturalar başka hesaba aktarılır ya da (yetkiyle) neden koduyla silinir --}}
                <div class="flex flex-wrap gap-2 items-end p-2 border-t border-line text-[13px]" data-ar-invoice-actions>
                    <label><span class="field-label">{{ __('pms.ar.transfer_target') }}</span>
                        <input name="target_account" form="pay-form" maxlength="30" class="input !h-8 w-28" autocomplete="off"></label>
                    <button form="pay-form" formaction="{{ route('ar.invoices.transfer', $a->id) }}" formnovalidate class="btn !h-8"
                        data-confirm="{{ __('pms.ar.transfer_confirm') }}">{{ __('pms.ar.transfer') }}</button>
                    @if ($writeOffReasons->isNotEmpty())
                        <span class="w-px self-stretch bg-line mx-1"></span>
                        <label><span class="field-label">{{ __('pms.ar.write_off_amount') }}</span>
                            <input name="write_off_amount" form="pay-form" inputmode="decimal" class="input !h-8 w-24 text-right" placeholder="{{ __('pms.ar.open') }}"></label>
                        <label><span class="field-label">{{ __('pms.ar.write_off_reason') }}</span>
                            <select name="reason_code_id" form="pay-form" class="input !h-8">@foreach ($writeOffReasons as $r)<option value="{{ $r->id }}">{{ $r->code }} · {{ $r->name }}</option>@endforeach</select></label>
                        <label><span class="field-label">{{ __('pms.adjust.note') }}</span><input name="note" form="pay-form" maxlength="200" class="input !h-8 w-40"></label>
                        <button form="pay-form" formaction="{{ route('ar.invoices.write_off', $a->id) }}" formnovalidate class="btn !h-8"
                            data-confirm="{{ __('pms.ar.write_off_confirm') }}" data-ar-write-off>{{ __('pms.ar.write_off') }}</button>
                    @endif
                </div>
            </section>

            <div class="flex flex-col gap-3 min-w-0">
                <section class="win !min-h-fit p-3 grid grid-cols-2 gap-2 content-start">
                    <b class="col-span-2 text-[13px]">{{ __('pms.ar.new_payment') }}</b>
                    <label class="col-span-2"><span class="field-label">{{ __('pms.billing.payment_code') }}</span>
                        <select name="transaction_code_id" form="pay-form" class="input" required>@foreach ($paymentCodes as $c)<option value="{{ $c->id }}">{{ $c->code }} {{ $c->name }}</option>@endforeach</select></label>
                    <label><span class="field-label">{{ __('pms.billing.amount') }}</span><input name="amount" form="pay-form" value="{{ $bal > 0 ? number_format($bal, 2, ',', '.') : '' }}" inputmode="decimal" class="input text-right" required></label>
                    <label><span class="field-label">{{ __('pms.common.date') }}</span><input name="payment_date" form="pay-form" value="{{ $bd->format('d.m.Y') }}" class="input" autocomplete="off"></label>
                    <label class="col-span-2"><span class="field-label">{{ __('pms.ar.reference') }}</span><input name="reference" form="pay-form" maxlength="100" class="input" placeholder="{{ __('pms.ar.reference_hint') }}"></label>
                    <label><span class="field-label">{{ __('pms.arwh.amount') }}</span><input name="withholding_amount" form="pay-form" value="{{ old('withholding_amount', $suggestedWithholding ? number_format($suggestedWithholding, 2, ',', '.') : '') }}" inputmode="decimal" class="input text-right" data-withholding-amount
                        @if ($a->withholding_rate !== null) title="{{ __('pms.arwh.suggest_hint', ['rate' => number_format((float) $a->withholding_rate, 2, ',', '.'), 'basis' => __('pms.arwh.bases.'.$a->withholding_basis)]) }}" @endif></label>
                    <label><span class="field-label">{{ __('pms.arwh.certificate') }}</span><input name="certificate_number" form="pay-form" maxlength="60" class="input" value="{{ old('certificate_number') }}"></label>
                    <p class="col-span-2 text-[12px] text-muted">{{ __('pms.ar.allocation_hint') }} {{ __('pms.arwh.payment_hint') }}</p>
                    <button form="pay-form" class="btn btn-primary col-span-2 justify-center">{{ __('pms.ar.post_payment') }}</button>
                </section>
                @if ($manualCharge)
                <form method="POST" action="{{ route('ar.charge', $a->id) }}" class="win !min-h-fit p-3 grid grid-cols-2 gap-2 content-start">
                    @csrf
                    <b class="col-span-2 text-[13px]">{{ __('pms.ar.manual_charge') }}</b>
                    <label><span class="field-label">{{ __('pms.billing.amount') }}</span><input name="amount" inputmode="decimal" class="input text-right" required></label>
                    <label><span class="field-label">{{ __('pms.common.date') }}</span><input name="document_date" value="{{ $bd->format('d.m.Y') }}" class="input" autocomplete="off"></label>
                    <label class="col-span-2"><span class="field-label">{{ __('pms.ar.reference') }} *</span><input name="reference" maxlength="100" class="input" required placeholder="{{ __('pms.ar.charge_hint') }}"></label>
                    <button class="btn col-span-2 justify-center">{{ __('pms.ar.post_charge') }}</button>
                </form>
                @endif
            </div>
        </div>

        @if ($withholdings->isNotEmpty())
        <section class="win !min-h-fit min-w-0">
            <div class="px-3 py-2 font-semibold text-[13px] border-b border-line">{{ __('pms.arwh.title') }}</div>
            <div class="overflow-x-auto"><table class="grid-table text-[13px] min-w-[40rem]" data-ar-withholdings>
                <thead><tr><th>{{ __('pms.common.date') }}</th><th class="text-right">{{ __('pms.arwh.base') }}</th><th class="text-right">%</th><th class="text-right">{{ __('pms.billing.amount') }}</th>
                    <th>{{ __('pms.res.status') }}</th><th>{{ __('pms.arwh.certificate') }}</th><th></th></tr></thead>
                <tbody>
                @foreach ($withholdings as $w)
                    <tr @class(['text-muted' => $w->status === 'cancelled']) data-withholding="{{ $w->status }}">
                        <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($w->withheld_on)->format('d.m.Y') }}</td>
                        <td class="text-right tabular-nums">{{ $w->base_amount !== null ? $m($w->base_amount) : '' }} @if ($w->basis)<span class="text-muted">{{ __('pms.arwh.bases.'.$w->basis) }}</span>@endif</td>
                        <td class="text-right tabular-nums">{{ rtrim(rtrim(number_format((float) $w->rate, 2, ',', '.'), '0'), ',') }}</td><td class="text-right tabular-nums">{{ $m($w->amount) }}</td>
                        <td @class(['text-danger' => $w->status === 'pending'])>{{ __('pms.arwh.statuses.'.$w->status) }}</td>
                        <td>{{ $w->certificate_number }}@if ($w->certificate_date) · {{ \Illuminate\Support\Carbon::parse($w->certificate_date)->format('d.m.Y') }}@endif @if ($w->received_username)<span class="text-muted">({{ $w->received_username }})</span>@endif</td>
                        <td>@if ($w->status === 'pending')
                            <form method="POST" action="{{ route('ar.withholding.certificate', [$a->id, $w->id]) }}" class="flex gap-1">@csrf
                                <input name="certificate_number" maxlength="60" class="input !h-7 w-28" required placeholder="{{ __('pms.arwh.certificate') }}" aria-label="{{ __('pms.arwh.certificate') }}">
                                <input name="certificate_date" value="{{ $bd->format('d.m.Y') }}" class="input !h-7 w-24" aria-label="{{ __('pms.arwh.certificate_date') }}">
                                <button class="btn !h-7">{{ __('pms.arwh.receive') }}</button></form>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        @endif

        <section class="win !min-h-fit min-w-0">
            <div class="px-3 py-2 font-semibold text-[13px] border-b border-line">{{ __('pms.ar.payments') }}</div>
            <div class="overflow-x-auto"><table class="grid-table text-[13px] min-w-[40rem]" data-ar-payments>
                <thead><tr><th>{{ __('pms.common.date') }}</th><th>{{ __('pms.billing.payment_code') }}</th><th>{{ __('pms.ar.reference') }}</th><th class="text-right">{{ __('pms.billing.amount') }}</th>
                    <th class="text-right">{{ __('pms.ar.unallocated') }}</th><th>{{ __('pms.common.user') }}</th><th></th></tr></thead>
                <tbody>
                @forelse ($payments as $p)
                    <tr @class(['text-muted' => $p->reversal_of_id || isset($reversed[$p->id])])>
                        <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($p->payment_date)->format('d.m.Y') }}</td><td>{{ $p->code }} {{ $p->code_name }}</td>
                        <td>{{ $p->reference }}</td><td class="text-right tabular-nums">{{ $m($p->amount) }}</td><td class="text-right tabular-nums">{{ (float) $p->unallocated_amount ? $m($p->unallocated_amount) : '' }}</td>
                        <td>{{ $p->username }}</td>
                        <td class="whitespace-nowrap">@if ($receipts && ! $p->reversal_of_id)<a href="{{ route('ar.payment.receipt', [$a->id, $p->id]) }}" class="btn !h-7" data-ar-receipt-link>{{ __('pms.payment_receipt.short') }}</a>@endif @if (! $p->reversal_of_id && ! isset($reversed[$p->id]))
                            @if ((float) $p->unallocated_amount >= 0.005)<button form="pay-form" formaction="{{ route('ar.payment.allocate', [$a->id, $p->id]) }}" formnovalidate class="btn !h-7"
                                title="{{ __('pms.ar.allocate_hint') }}">{{ __('pms.ar.allocate') }}</button>@endif
                            <form method="POST" action="{{ route('ar.payment.reverse', [$a->id, $p->id]) }}" data-confirm="{{ __('pms.ar.reverse_confirm') }}" class="inline">@csrf<button class="btn !h-7">{{ __('pms.ar.reverse') }}</button></form>@endif</td>
                    </tr>
                @empty<tr><td colspan="7" class="text-muted">{{ __('pms.common.no_records') }}</td></tr>@endforelse
                </tbody>
            </table></div>
        </section>

        @if ($allocations->isNotEmpty())
        <section class="win !min-h-fit min-w-0">
            <div class="px-3 py-2 font-semibold text-[13px] border-b border-line">{{ __('pms.ar.allocations') }}</div>
            <div class="overflow-x-auto"><table class="grid-table text-[13px] min-w-[40rem]" data-ar-allocations>
                <thead><tr><th>{{ __('pms.common.date') }}</th><th>{{ __('pms.ar.payments') }}</th><th>{{ __('pms.ar.document') }}</th><th class="text-right">{{ __('pms.billing.amount') }}</th><th></th></tr></thead>
                <tbody>
                @foreach ($allocations as $x)
                    <tr><td class="whitespace-nowrap">{{ $x->allocated_on ? \Illuminate\Support\Carbon::parse($x->allocated_on)->format('d.m.Y') : '' }}</td>
                        <td>@if ($x->credit_ar_invoice_id){{ __('pms.ar.credit_doc') }} {{ \Illuminate\Support\Carbon::parse($x->credit_date)->format('d.m.Y') }} {{ $x->credit_reference }}@else{{ \Illuminate\Support\Carbon::parse($x->payment_date)->format('d.m.Y') }} {{ $x->payment_reference }}@endif</td>
                        <td>{{ $x->invoice_number ?: $x->invoice_reference }}</td><td class="text-right tabular-nums">{{ $m($x->amount) }}</td>
                        <td><form method="POST" action="{{ route('ar.allocation.cancel', [$a->id, $x->id]) }}" data-confirm="{{ __('pms.ar.unallocate_confirm') }}">@csrf
                            <button class="btn !h-7">{{ __('pms.ar.unallocate') }}</button></form></td></tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        @endif
    </div>
</div>
@endsection
