@extends('layouts.app')
@section('title', __('pms.credit.title'))
@section('content')
@php $m = fn ($x) => number_format((float) $x, 2, ',', '.'); @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.credit.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.credit.subtitle') }}</span></div>
    <p class="px-3 py-2 text-[12.5px] text-muted border-b border-line">{{ $default > 0 ? __('pms.credit.default_is', ['amount' => $m($default), 'currency' => $currency]) : __('pms.credit.default_none') }}</p>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table" data-credit-limits>
            <thead><tr><th>{{ __('pms.res.room') }}</th><th>{{ __('pms.invoice.guest') }}</th><th>{{ __('pms.res.conf_no') }}</th><th>{{ __('pms.credit.folio') }}</th>
                <th>{{ __('pms.credit.source') }}</th><th class="text-right">{{ __('pms.credit.limit') }}</th><th class="text-right">{{ __('pms.billing.balance') }}</th>
                <th class="text-right">{{ __('pms.credit.over') }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                @php $url = $r->reservation_id ? route('billing.reservation', $r->reservation_id) : route('billing.account', $r->folio_id); @endphp
                <tr data-credit-row="{{ $r->folio_id }}">
                    <td>{{ $r->room }}</td>
                    <td><x-route-link class="text-brand-600 hover:underline font-semibold" :href="$url">{{ $r->guest ?? $r->folio_number }}</x-route-link></td>
                    <td>{{ $r->confirmation_number }}</td><td>{{ $r->folio_number }}</td><td>{{ __('pms.credit.sources.'.$r->source) }}</td>
                    <td class="text-right tabular-nums">{{ $m($r->limit) }}</td><td class="text-right tabular-nums">{{ $m($r->balance) }}</td>
                    <td class="text-right tabular-nums font-semibold text-danger">{{ $m($r->over) }} {{ $currency }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-center text-muted py-6">{{ __('pms.credit.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
