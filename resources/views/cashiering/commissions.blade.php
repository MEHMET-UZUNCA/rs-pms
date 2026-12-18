@extends('layouts.app')
@section('title', __('pms.comm.title'))
@section('content')
@php
    $m = fn ($x) => number_format((float) $x, 2, ',', '.');
    $d = fn ($v) => \Illuminate\Support\Carbon::parse($v)->format('d.m.Y');
    $q = array_filter(['from' => $d($from), 'to' => $d($to), 'agent' => $agent]);
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.comm.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.comm.subtitle') }}</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <div><label class="field-label" for="from">{{ __('pms.comm.departure_from') }}</label><input id="from" name="from" value="{{ $d($from) }}" class="input w-32" autocomplete="off" data-date></div>
        <div><label class="field-label" for="to">{{ __('pms.comm.departure_to') }}</label><input id="to" name="to" value="{{ $d($to) }}" class="input w-32" autocomplete="off" data-date></div>
        <div><label class="field-label" for="agent">{{ __('pms.comm.agent') }}</label>
            <select id="agent" name="agent" class="input w-64"><option value="">{{ __('pms.common.all') }}</option>@foreach ($agents as $a)<option value="{{ $a->id }}" @selected($agent === $a->id)>{{ $a->display_name }}</option>@endforeach</select></div>
        <div><label class="field-label" for="status">{{ __('pms.comm.status') }}</label>
            <select id="status" name="status" class="input w-40"><option value="">{{ __('pms.common.all') }}</option>@foreach (\App\Domain\Cashiering\Services\CommissionService::STATUSES as $s)<option value="{{ $s }}" @selected($status === $s)>{{ __('pms.comm.statuses.'.$s) }}</option>@endforeach</select></div>
        <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
        <button class="btn btn-primary" formmethod="POST" formaction="{{ route('commissions.calculate') }}" name="_token" value="{{ csrf_token() }}" data-commission-calculate>{{ __('pms.comm.calculate') }}</button>
        @if ($agent)<a class="btn" href="{{ route('commissions.statement', ['agent' => $agent] + $q) }}" data-hotkey="alt+p">{{ __('pms.comm.statement') }} <span class="kbd">Alt+P</span></a>@endif
    </form>
    <form method="POST" action="{{ route('commissions.action') }}" id="comm-action" class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-line text-[13px]">@csrf
        <span class="text-muted">{{ __('pms.comm.selected') }}:</span>
        <button class="btn !h-7" name="action" value="approve">{{ __('pms.comm.actions.approve') }}</button>
        <input name="reference" maxlength="60" class="input !h-7 w-40" placeholder="{{ __('pms.comm.reference') }}" aria-label="{{ __('pms.comm.reference') }}">
        <button class="btn !h-7" name="action" value="pay">{{ __('pms.comm.actions.pay') }}</button>
        <button class="btn !h-7" name="action" value="cancel">{{ __('pms.comm.actions.cancel') }}</button>
        <button class="btn !h-7" name="action" value="reopen">{{ __('pms.comm.actions.reopen') }}</button>
    </form>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table" data-commissions>
            <thead><tr><th class="w-8"></th><th>{{ __('pms.comm.agent') }}</th><th>{{ __('pms.res.conf_no') }}</th><th>{{ __('pms.comm.voucher') }}</th><th>{{ __('pms.invoice.guest') }}</th>
                <th>{{ __('pms.res.arrival') }}</th><th>{{ __('pms.res.departure') }}</th><th>{{ __('pms.common.code') }}</th><th class="text-right">{{ __('pms.comm.base') }}</th>
                <th class="text-right">%</th><th class="text-right">{{ __('pms.comm.per_night') }}</th><th class="text-right">{{ __('pms.comm.amount') }}</th><th>{{ __('pms.comm.status') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr data-commission="{{ $r->id }}" @class(['is-inactive' => $r->status === 'cancelled'])>
                    <td><input type="checkbox" form="comm-action" name="ids[]" value="{{ $r->id }}" aria-label="{{ $r->confirmation_number }}"></td>
                    <td>{{ $r->agent }}</td><td class="font-semibold"><x-route-link class="text-brand-600 hover:underline" :href="route('reservations.edit', $r->reservation_id)">{{ $r->confirmation_number }}</x-route-link></td>
                    <td>{{ $r->external_reference }}</td><td>{{ $r->guest }}</td><td>{{ $d($r->arrival_date) }}</td><td>{{ $d($r->departure_date) }}</td><td>{{ $r->code }}</td>
                    @if ($r->terms_missing){{-- koşul kalktı: eski esas / % / gecelik tutar yanıltmasın --}}
                        <td class="text-right text-muted" data-terms-missing-cols>–</td><td class="text-right text-muted">–</td><td class="text-right text-muted">–</td>
                    @else
                    <td class="text-right tabular-nums" title="{{ $r->basis ? __('pms.comm.bases.'.$r->basis) : '' }}">{{ $m($r->base_amount) }}</td>
                    <td class="text-right">{{ $r->percent !== null ? rtrim(rtrim(number_format((float) $r->percent, 2, ',', ''), '0'), ',') : '' }}</td>
                    <td class="text-right">{{ $r->amount_per_night !== null ? $m($r->amount_per_night).' × '.$r->nights : '' }}</td>
                    @endif
                    <td class="text-right tabular-nums font-semibold" @if ($r->is_manual) title="{{ __('pms.comm.manual', ['amount' => $m($r->calculated_amount)]) }}: {{ $r->note }}" @endif>{{ $m($r->commission_amount) }} {{ $r->currency_code }}@if ($r->is_manual) <span class="text-[11px] text-muted">({{ __('pms.comm.manual_short') }})</span>@endif @if ($r->terms_missing) <span class="text-[11px] text-danger" title="{{ __('pms.comm.terms_missing') }}" data-terms-missing>({{ __('pms.comm.terms_missing_short') }})</span>@endif</td>
                    <td>{{ __('pms.comm.statuses.'.$r->status) }}@if ($r->paid_reference) <span class="text-muted">({{ $r->paid_reference }})</span>@endif</td>
                    <td>@if ($r->status === 'calculated')
                            <form method="POST" action="{{ route('commissions.adjust', $r->id) }}" class="flex gap-1">@csrf
                                <input name="amount" value="{{ number_format((float) $r->commission_amount, 2, ',', '') }}" inputmode="decimal" class="input !h-7 w-24 text-right" aria-label="{{ __('pms.comm.amount') }}">
                                <input name="note" maxlength="500" class="input !h-7 w-40" placeholder="{{ __('pms.comm.note') }}" aria-label="{{ __('pms.comm.note') }}" required>
                                <button class="btn !h-7">{{ __('pms.common.ok') }}</button></form>
                        @endif</td>
                </tr>
            @empty
                <tr><td colspan="14" class="text-center text-muted py-6">{{ __('pms.comm.none') }}</td></tr>
            @endforelse
            </tbody>
            @if ($rows->isNotEmpty())
                <tfoot><tr class="font-semibold"><td colspan="11">{{ __('pms.comm.total') }}</td><td class="text-right tabular-nums">{{ $m($rows->where('status', '!=', 'cancelled')->sum('commission_amount')) }}</td><td colspan="2"></td></tr></tfoot>
            @endif
        </table>
    </div>
    <p class="px-3 py-2 text-[12.5px] text-muted border-t border-line">{{ __('pms.comm.hint') }}</p>
</div>
@endsection
