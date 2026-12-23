@extends('layouts.app')
@section('title', __('pms.menu.quick_reservation'))
@section('content')
@php $money = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', '.'); @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.menu.quick_reservation') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ $arrival->format('d.m.Y') }} – {{ $departure->format('d.m.Y') }}</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line" data-quick-res>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.res.arrival') }}</span><input name="arrival" value="{{ $arrival->format('d.m.Y') }}" class="input w-28" autocomplete="off" autofocus></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.res.cols.nights') }}</span><input name="nights" value="{{ $nights }}" inputmode="numeric" class="input w-16 text-right"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.card.adults') }}</span><input name="adults" value="{{ $adults }}" inputmode="numeric" class="input w-16 text-right"></label>
        @foreach ($childInputs as $c)<label class="flex flex-col" title="{{ $c->hint }}"><span class="field-label">{{ $c->label }}</span><input name="{{ $c->field }}" value="{{ $c->count }}" inputmode="numeric" class="input w-14 text-right"></label>@endforeach
        <label class="flex flex-col"><span class="field-label">{{ __('pms.res.rate_code') }}</span>
            <select name="rate" class="input w-56">@foreach ($rateCodes as $rc)<option value="{{ $rc->id }}" @selected($rateCode?->id === $rc->id)>{{ $rc->code }} — {{ $rc->name }} ({{ $rc->currency_code }})</option>@endforeach</select></label>
        <button class="btn btn-primary" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F3</span></button>
    </form>
    <div class="flex-1 min-h-0 overflow-auto p-3">
        <table class="grid-table max-w-4xl" data-quick-table>
            <thead><tr><th>{{ __('pms.res.room_type') }}</th><th class="text-right">{{ __('pms.quickres.available') }}</th>
                <th class="text-right">{{ __('pms.quickres.average') }}</th><th class="text-right">{{ __('pms.quickres.total') }}</th><th class="w-56"></th></tr></thead>
            <tbody>
            @foreach ($rows as $r)
                @php $priced = $r->total !== null; $ok = $priced && $r->fits && ($r->available ?? 0) > 0 && $r->restricted === ''; @endphp
                <tr @class(['is-inactive' => ! $ok])>
                    <td><b>{{ $r->code }}</b> {{ $r->name }}@unless ($r->fits) <span class="text-[11px] text-danger">{{ __('pms.quickres.too_many') }}</span>@endunless
                        @if ($r->restricted !== '')<div class="text-[11px] text-danger" data-quick-restricted>{{ $r->restricted }}</div>@endif</td>
                    <td @class(['text-right tabular-nums font-semibold', 'text-danger' => ($r->available ?? 0) <= 0])>{{ $r->available ?? '—' }}</td>
                    <td class="text-right tabular-nums">{{ $money($r->average) }}</td>
                    <td class="text-right tabular-nums font-semibold">{{ $money($r->total) }} @if ($r->total !== null)<span class="text-muted font-normal text-[12px]">{{ $rateCode?->currency_code }}</span>@endif
                        @if ($r->occupancy)<div class="text-[11px] font-normal text-muted" data-quick-occupancy="{{ $r->code }}">{{ __('pms.occrate.applied') }}</div>@endif</td>
                    {{-- Suite8: tarih için fiyatı olmayan fiyat kodu satırı "müsait değil", rezervasyon düğmesi yok (kart zaten reddeder) --}}
                    <td>@if (! $priced)<span class="text-[12px] text-danger" data-quick-unpriced="{{ $r->code }}">{{ __('pms.quickres.no_price') }}</span>@else @can('permission', 'reservations.edit')
                        <a href="{{ route('reservations.create', ['arrival' => $arrival->format('d.m.Y'), 'departure' => $departure->format('d.m.Y'), 'room_type' => $r->id, 'rate' => $rateCode?->id, 'adults' => $adults, ...$childQuery]) }}"
                           @class(['btn !h-7', 'btn-primary' => $ok]) data-quick-book="{{ $r->code }}">{{ __('pms.quickres.book') }}</a>
                        @if ($r->fits && $r->available !== null && $r->available <= 0)<a href="{{ route('reservations.create', ['waitlist' => 1, 'arrival' => $arrival->format('d.m.Y'), 'departure' => $departure->format('d.m.Y'), 'room_type' => $r->id, 'rate' => $rateCode?->id, 'adults' => $adults, ...$childQuery]) }}"
                           class="btn !h-7" data-quick-waitlist="{{ $r->code }}">{{ __('pms.menu.waitlist') }}</a>@endif @endcan @endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="text-[12.5px] text-muted mt-2 max-w-4xl">{{ __('pms.quickres.hint') }}</p>
    </div>
    <div class="flex px-3 py-2 border-t border-line"><a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a></div>
</div>
@endsection
