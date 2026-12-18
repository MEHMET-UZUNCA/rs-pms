@extends('layouts.app')
@section('title', __('pms.budget.title'))
@section('content')
@php
    $money = fn ($v) => $v === null ? '' : number_format((float) $v, 2, ',', '.');
    $int = fn ($v) => $v === null ? '' : number_format((float) $v, 0, ',', '.');
    $pct = fn ($v) => $v === null ? '' : number_format((float) $v, 1, ',', '.').' %';
    $var = fn ($a, $b) => $b === null || (float) $b == 0.0 ? null : round(($a - $b) * 100 / $b, 1);
    $groups = [['rooms_sold', $int, true], ['occupancy', $pct, false], ['adr', $money, false], ['room_revenue', $money, false], ['fnb_revenue', $money, false], ['other_revenue', $money, false], ['total_revenue', $money, true]];
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.budget.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.budget.subtitle') }}</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line" data-budget-year>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.budget.year') }}</span><input name="year" value="{{ $year }}" class="input w-20" inputmode="numeric" autocomplete="off" data-autofocus></label>
        <button class="btn" data-hotkey="f10">{{ __('pms.budget.show') }} <span class="kbd">F10</span></button>
        <a class="btn" href="{{ route('statistics.budget', ['year' => $year - 1]) }}">‹ {{ $year - 1 }}</a>
        <a class="btn" href="{{ route('statistics.budget', ['year' => $year + 1]) }}">{{ $year + 1 }} ›</a>
        <span class="text-[12px] text-muted ml-auto">{{ __('pms.budget.rooms_hint', ['rooms' => $rooms]) }} · {{ __('pms.budget.currency', ['currency' => $base]) }}</span>
    </form>
    @unless ($yearBudget)<p class="px-3 py-2 text-muted text-[13px]" data-budget-empty>{{ __('pms.budget.none') }}</p>@endunless
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-full" data-budget-table>
            <thead>
                <tr><th rowspan="2">{{ __('pms.budget.month') }}</th>
                    @foreach ($groups as [$m, $f, $ly])<th colspan="{{ $ly ? 3 : 2 }}" class="text-center">{{ __('pms.budget.metrics.'.$m) }}</th>@endforeach
                    <th rowspan="2" class="r text-right">{{ __('pms.budget.var_pct') }}</th><th rowspan="2"></th></tr>
                <tr>@foreach ($groups as [$m, $f, $ly])<th class="r text-right">{{ __('pms.budget.budget') }}</th><th class="r text-right">{{ __('pms.budget.actual') }}</th>@if ($ly)<th class="r text-right">{{ __('pms.budget.ly') }}</th>@endif @endforeach</tr>
            </thead>
            <tbody>
            @for ($i = 1; $i <= 12; $i++)
                @php $b = $figures[$i]; $a = $actual[$i]; $l = $actual[$i.'_ly']; $ym = sprintf('%04d-%02d', $year, $i); @endphp
                <tr data-month="{{ $ym }}">
                    <td class="whitespace-nowrap"><a class="text-brand-600 hover:underline" href="{{ route('statistics.budget', ['month' => $ym]) }}">{{ \Illuminate\Support\Carbon::create($year, $i, 1)->locale(app()->getLocale())->translatedFormat('F') }}</a></td>
                    @foreach ($groups as [$m, $f, $ly])
                        <td class="r text-right tabular-nums">{{ $f($b[$m] ?? null) }}</td><td class="r text-right tabular-nums">{{ $f($a[$m]) }}</td>@if ($ly)<td class="r text-right tabular-nums text-muted">{{ $f($l[$m]) }}</td>@endif
                    @endforeach
                    <td class="r text-right tabular-nums">{{ $pct($var($a['total_revenue'], $b['total_revenue'] ?? null)) }}</td>
                    <td><a class="btn !h-7" href="{{ route('statistics.budget', ['month' => $ym]) }}">{{ __('pms.budget.open_month') }}</a></td>
                </tr>
            @endfor
            </tbody>
            <tfoot>
                @php $b = $yearBudget; $a = $actual['year']; $l = $actual['year_ly']; @endphp
                <tr class="font-semibold"><td>{{ __('pms.budget.total') }}</td>
                    @foreach ($groups as [$m, $f, $ly])
                        <td class="r text-right tabular-nums">{{ $f($b[$m] ?? null) }}</td><td class="r text-right tabular-nums">{{ $f($a[$m]) }}</td>@if ($ly)<td class="r text-right tabular-nums text-muted">{{ $f($l[$m]) }}</td>@endif
                    @endforeach
                    <td class="r text-right tabular-nums">{{ $pct($var($a['total_revenue'], $b['total_revenue'] ?? null)) }}</td><td></td></tr>
            </tfoot>
        </table>
    </div>
    <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
        @can('permission', 'reports.occupancy')<a class="text-brand-600 hover:underline" href="{{ route('reports.index', ['r' => 'budget_actual']) }}">{{ __('pms.reports.r.budget_actual') }}</a>@endcan
        <a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
