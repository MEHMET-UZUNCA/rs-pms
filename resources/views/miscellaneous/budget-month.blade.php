@extends('layouts.app')
@section('title', __('pms.budget.title').' '.$month->format('m.Y'))
@section('content')
@php
    $money = fn ($v) => $v === null ? '' : number_format((float) $v, 2, ',', '.');
    $int = fn ($v) => $v === null ? '' : number_format((float) $v, 0, ',', '.');
    $pct = fn ($v) => $v === null ? '' : number_format((float) $v, 1, ',', '.').' %';
    $in = fn ($v, $m) => $v === null ? '' : ($m === 'rooms_sold' ? (string) (int) $v : number_format((float) $v, 2, ',', ''));
    $ym = $month->format('Y-m');
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.budget.title') }} — {{ $month->locale(app()->getLocale())->translatedFormat('F Y') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.budget.rooms_hint', ['rooms' => $rooms]) }} · {{ __('pms.budget.currency', ['currency' => $base]) }}</span></div>
    <div class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-line">
        <a class="btn" href="{{ route('statistics.budget', ['year' => $month->year]) }}">‹ {{ __('pms.budget.back_year') }}</a>
        <a class="btn" href="{{ route('statistics.budget', ['month' => $month->subMonth()->format('Y-m')]) }}">‹ {{ $month->subMonth()->format('m.Y') }}</a>
        <a class="btn" href="{{ route('statistics.budget', ['month' => $month->addMonth()->format('Y-m')]) }}">{{ $month->addMonth()->format('m.Y') }} ›</a>
    </div>
    <form method="POST" action="{{ route('statistics.budget.month') }}" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line bg-panel" data-budget-month-form>
        @csrf
        <input type="hidden" name="month" value="{{ $ym }}">
        <span class="font-semibold text-[13px] self-center">{{ __('pms.budget.month_total') }}</span>
        @foreach (\App\Domain\Reports\Budget::METRICS as $m)
            <label class="flex flex-col"><span class="field-label">{{ __('pms.budget.metrics.'.$m) }}</span>
                <input name="total[{{ $m }}]" value="{{ old('total.'.$m, $in($total[$m] ?? null, $m)) }}" class="input w-32 text-right" inputmode="decimal" autocomplete="off"></label>
        @endforeach
        <button class="btn">{{ __('pms.budget.distribute') }}</button>
        <span class="text-[12px] text-muted basis-full">{{ __('pms.budget.month_total_hint') }}</span>
    </form>
    <form method="POST" action="{{ route('statistics.budget.days') }}" class="flex-1 min-h-0 flex flex-col" data-budget-days-form>
        @csrf
        <input type="hidden" name="month" value="{{ $ym }}">
        <div class="flex-1 min-h-0 overflow-auto">
            <table class="grid-table min-w-full" data-budget-days>
                <thead>
                    <tr><th rowspan="2">{{ __('pms.budget.date') }}</th>
                        @foreach (\App\Domain\Reports\Budget::METRICS as $m)<th colspan="2" class="text-center">{{ __('pms.budget.metrics.'.$m) }}</th>@endforeach
                        <th colspan="2" class="text-center">{{ __('pms.budget.metrics.occupancy') }}</th><th colspan="2" class="text-center">{{ __('pms.budget.metrics.total_revenue') }}</th></tr>
                    <tr>@for ($i = 0; $i < 6; $i++)<th class="r text-right">{{ __('pms.budget.budget') }}</th><th class="r text-right">{{ __('pms.budget.actual') }}</th>@endfor</tr>
                </thead>
                <tbody>
                @foreach ($rows as $date => $r)
                    <tr data-day="{{ $date }}" @class(['text-muted' => $r['closed']])>
                        <td class="whitespace-nowrap tabular-nums">{{ $r['date']->format('d.m.Y') }} <span class="text-[11px] text-muted">{{ $r['date']->locale(app()->getLocale())->translatedFormat('D') }}</span></td>
                        @foreach (\App\Domain\Reports\Budget::METRICS as $m)
                            <td class="!p-0.5"><input name="d[{{ $date }}][{{ $m }}]" value="{{ old('d.'.$date.'.'.$m, $in($r['budget'][$m] ?? null, $m)) }}" class="input !h-7 w-24 text-right" inputmode="decimal" autocomplete="off" aria-label="{{ $r['date']->format('d.m.Y') }} {{ __('pms.budget.metrics.'.$m) }}"></td>
                            <td class="r text-right tabular-nums">{{ $m === 'rooms_sold' ? $int($r['actual'][$m]) : $money($r['actual'][$m]) }}</td>
                        @endforeach
                        <td class="r text-right tabular-nums">{{ $r['budget'] ? $pct($r['derived']['occupancy']) : '' }}</td><td class="r text-right tabular-nums">{{ $pct($r['actual']['occupancy']) }}</td>
                        <td class="r text-right tabular-nums">{{ $r['budget'] ? $money($r['derived']['total_revenue']) : '' }}</td><td class="r text-right tabular-nums">{{ $money($r['actual']['total_revenue']) }}</td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot>
                    <tr class="font-semibold"><td>{{ __('pms.budget.month_total') }}</td>
                        @foreach (\App\Domain\Reports\Budget::METRICS as $m)
                            <td class="r text-right tabular-nums">{{ $m === 'rooms_sold' ? $int($total[$m] ?? null) : $money($total[$m] ?? null) }}</td>
                            <td class="r text-right tabular-nums">{{ $m === 'rooms_sold' ? $int($actualTotal[$m]) : $money($actualTotal[$m]) }}</td>
                        @endforeach
                        <td class="r text-right tabular-nums">{{ $pct($total['occupancy'] ?? null) }}</td><td class="r text-right tabular-nums">{{ $pct($actualTotal['occupancy']) }}</td>
                        <td class="r text-right tabular-nums">{{ $money($total['total_revenue'] ?? null) }}</td><td class="r text-right tabular-nums">{{ $money($actualTotal['total_revenue']) }}</td></tr>
                </tfoot>
            </table>
        </div>
        <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
            <button class="btn btn-primary" data-hotkey="f10">{{ __('pms.budget.save_days') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
            <a href="{{ route('statistics.budget', ['year' => $month->year]) }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
        </div>
    </form>
</div>
@endsection
