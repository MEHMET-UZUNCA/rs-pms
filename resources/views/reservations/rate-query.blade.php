@extends('layouts.app')
@section('title', __('pms.menu.rate_query'))
@section('content')
@php
    $money = fn ($v) => number_format((float) $v, 2, ',', '.');
    $canEdit = Gate::allows('permission', 'reservations.edit');
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.menu.rate_query') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ $arrival->format('d.m.Y') }} – {{ $departure->format('d.m.Y') }}</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line" data-rate-query>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.res.arrival') }}</span><input name="arrival" value="{{ $arrival->format('d.m.Y') }}" class="input w-28" autocomplete="off" autofocus></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.res.cols.nights') }}</span><input name="nights" value="{{ $nights }}" inputmode="numeric" class="input w-16 text-right"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.card.adults') }}</span><input name="adults" value="{{ $adults }}" inputmode="numeric" class="input w-16 text-right"></label>
        @foreach ($childInputs as $c)<label class="flex flex-col" title="{{ $c->hint }}"><span class="field-label">{{ $c->label }}</span><input name="{{ $c->field }}" value="{{ $c->count }}" inputmode="numeric" class="input w-14 text-right"></label>@endforeach
        <label class="flex flex-col"><span class="field-label">{{ __('pms.ratequery.category') }}</span>
            <select name="category" class="input w-48"><option value="">{{ __('pms.ratequery.all_categories') }}</option>
                @foreach ($categories as $c)<option value="{{ $c->id }}" @selected($category === $c->id)>{{ $c->code }} — {{ $c->name }}</option>@endforeach</select></label>
        <button class="btn btn-primary" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F3</span></button>
    </form>
    <div class="flex-1 min-h-0 overflow-auto">
        @if ($rates->isEmpty())
            <p class="p-3 text-muted" data-rate-query-empty>{{ __('pms.ratequery.none') }}</p>
        @else
        <table class="grid-table text-[12px] min-w-max" data-rate-query-table>
            <thead class="sticky top-0 z-10 bg-surface">
                <tr><th class="sticky left-0 bg-surface z-10">{{ __('pms.res.rate_code') }}</th>
                    @foreach ($types as $t)<th class="text-center whitespace-nowrap" title="{{ $t->name }}">{{ $t->code }}</th>@endforeach</tr>
                <tr><th class="sticky left-0 bg-surface z-10 font-normal text-muted">{{ __('pms.quickres.available') }}</th>
                    @foreach ($types as $t)@php $a = $available[$t->id]; @endphp
                        <th @class(['text-center tabular-nums', 'text-danger' => ($a ?? 0) <= 0]) data-available="{{ $t->code }}">{{ $a ?? '—' }}</th>@endforeach</tr>
            </thead>
            <tbody>
            @foreach ($rates as $r)
                <tr><td class="sticky left-0 bg-panel whitespace-nowrap"><b>{{ $r->code }}</b> <span class="text-muted">{{ $r->name }}</span> <span class="text-[11px] text-muted">{{ $r->currency }}</span></td>
                    @foreach ($types as $t)
                        @php $c = $r->cells[$t->id] ?? null; @endphp
                        @if (! $c)
                            <td class="text-center text-muted">—</td>
                        @else
                            @php
                                $title = implode("\n", array_filter([__('pms.quickres.average').': '.$money($c->average).' '.$r->currency, $c->occupancy ? __('pms.occrate.applied') : null, $c->fits ? null : __('pms.quickres.too_many'), ...$c->issues]));
                            @endphp
                            <td @class(['text-right tabular-nums p-0', 'bg-red-50 text-danger' => $c->issues !== [], 'text-muted' => $c->issues === [] && ! $c->ok]) title="{{ $title }}"
                                data-cell="{{ $r->code }}/{{ $t->code }}" data-ok="{{ $c->ok ? 1 : 0 }}"@if ($c->occupancy) data-occupancy-rate @endif>
                                @if ($canEdit)
                                    <a class="block px-2 py-1 hover:bg-brand-100" href="{{ route('reservations.create', ['arrival' => $arrival->format('d.m.Y'), 'departure' => $departure->format('d.m.Y'), 'room_type' => $t->id, 'rate' => $r->id, 'adults' => $adults, ...$childQuery]) }}">{{ $money($c->total) }}@if ($c->occupancy)<span class="text-[11px]" aria-hidden="true"> *</span>@endif</a>
                                @else
                                    <span class="block px-2 py-1">{{ $money($c->total) }}@if ($c->occupancy)<span class="text-[11px]" aria-hidden="true"> *</span>@endif</span>
                                @endif
                            </td>
                        @endif
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>
        @endif
    </div>
    <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
        <span class="text-muted">{{ __('pms.ratequery.hint') }}</span>
        <a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
