@extends('layouts.app')
@section('title', __('pms.recon_daily.title'))
@section('content')
@php
    $t = __('pms.recon_daily');
    $metrics = \App\Domain\Migration\Daily\DailyOccupancyService::METRICS;
    $query = ['from' => $from->format('d.m.Y'), 'to' => $to->format('d.m.Y')];
    $n = fn ($v, $m) => $v === null ? '—' : number_format((float) $v, $m === 'revenue' ? 2 : 0, ',', '.');
    $day = fn ($d) => \Carbon\CarbonImmutable::parse($d)->format('d.m.Y');
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ $t['title'] }} — {{ $query['from'] }} – {{ $query['to'] }}</span>
        <a href="{{ route('migration.reconciliation') }}" class="font-normal text-[12px] text-brand-600 hover:underline">{{ __('pms.recon.title') }}</a></div>
    <div class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <form method="GET" class="flex flex-wrap items-end gap-2">
            <label class="flex flex-col"><span class="field-label">{{ $t['from'] }}</span><input name="from" value="{{ $query['from'] }}" class="input w-32" autocomplete="off" data-date-input></label>
            <label class="flex flex-col"><span class="field-label">{{ $t['to'] }}</span><input name="to" value="{{ $query['to'] }}" class="input w-32" autocomplete="off" data-date-input></label>
            <label class="flex items-center gap-1 h-8 text-[12px]"><input type="checkbox" name="diff" value="1" @checked($onlyDiff)> {{ __('pms.recon.only_diff') }}</label>
            <button class="btn" data-hotkey="f3">{{ __('pms.recon.run') }} <span class="kbd">F3</span></button>
        </form>
        <a href="{{ route('migration.daily.export', $query + ($onlyDiff ? ['diff' => 1] : [])) }}" class="btn">{{ $t['export'] }}</a>
        @if (Gate::allows('permission', 'setup.migration'))
            <form method="POST" action="{{ route('migration.daily.read') }}" class="flex gap-2 ml-auto">@csrf
                <input type="hidden" name="from" value="{{ $query['from'] }}"><input type="hidden" name="to" value="{{ $query['to'] }}">
                <button class="btn">{{ $t['read_range'] }}</button>
                <button class="btn" name="all" value="1">{{ $t['read_all'] }}</button>
            </form>
        @endif
    </div>
    @if ($last?->status === 'failed')<div class="flash flash-error m-3 mb-0" role="alert">{{ $t['last_failed'] }}: {{ $last->error }}</div>@endif
    @if ($state['definition_errors'])<div class="flash flash-error m-3 mb-0" role="alert" data-definition-errors>{{ $t['definition_errors'] }} @foreach ($state['definition_errors'] as $e)<div>{{ $e }}</div>@endforeach</div>@endif
    @if ($result['missing'])<div class="flash border-line text-muted m-3 mb-0" role="status">{{ __('pms.recon_daily.missing', ['count' => $result['missing']]) }}</div>@endif
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-[72rem]" data-daily-table>
            <thead><tr><th>{{ __('pms.common.date') }}</th>
                @foreach ($metrics as $m => [, $column, $doubt])<th class="text-right" title="{{ $column }}">{{ $t['metrics'][$m] }}@if ($doubt === true)<span class="text-muted">*</span>@endif</th>@endforeach</tr></thead>
            <tbody>
            @forelse ($days as $d => $row)
                <tr data-day="{{ $d }}" data-diffs="{{ $row['diffs'] }}">
                    <td class="whitespace-nowrap"><a href="{{ route('reservations.navigator', ['stay' => $day($d)]) }}" class="text-brand-600 hover:underline">{{ $day($d) }}</a></td>
                    @foreach ($row['cells'] as $m => $c)
                        @php $link = ['arrivals' => 'arrival', 'departures' => 'departure'][$m] ?? null; @endphp
                        <td class="text-right tabular-nums whitespace-nowrap" data-metric="{{ $m }}" data-state="{{ $c['state'] }}" title="{{ $t['states'][$c['state']] }}">
                            <span @class(['text-danger font-bold' => $c['state'] === 'diff', 'text-muted' => in_array($c['state'], ['unverified', 'none'], true)])>{{ ['ok' => '', 'diff' => '✗ ', 'unverified' => '? ', 'none' => ''][$c['state']] }}{{ $n($c['fidelio'], $m) }} /
                                @if ($link)<a href="{{ route('reservations.navigator', [$link => $day($d)]) }}" class="hover:underline">{{ $n($c['rs'], $m) }}</a>@else{{ $n($c['rs'], $m) }}@endif</span>
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($metrics) + 1 }}" class="text-muted">{{ __('pms.recon.clean') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        @if ($state['rates'])
            <h2 class="px-3 pt-4 pb-1 font-semibold">{{ $t['rates_title'] }}</h2>
            <table class="grid-table max-w-4xl" data-daily-rates>
                <thead><tr><th>{{ __('pms.common.code') }}</th><th>{{ $t['rs_currency'] }}</th><th class="text-right">{{ $t['rate'] }}</th><th>{{ __('pms.common.date') }}</th><th class="text-right">{{ $t['own_rate'] }}</th><th>{{ $t['state'] }}</th></tr></thead>
                <tbody>@foreach ($state['rates'] as $r)
                    <tr><td>{{ $r['short'] }}</td><td>{{ $r['iso'] ?? '—' }}</td><td class="text-right tabular-nums">{{ $r['rate'] === null ? '—' : rtrim(rtrim(number_format($r['rate'], 6, ',', '.'), '0'), ',') }}</td>
                        <td>{{ $r['date'] ? $day($r['date']) : '—' }}</td><td class="text-right tabular-nums">{{ $r['own'] === null ? '—' : rtrim(rtrim(number_format($r['own'], 6, ',', '.'), '0'), ',') }}</td>
                        <td @class(['text-danger' => in_array($r['status'], ['inverted', 'inconsistent'], true)])>{{ $t['rate_states'][$r['status']] }}</td></tr>
                @endforeach</tbody>
            </table>
        @endif
        @php $types = array_filter($state['room_types'], fn ($x) => ! $x['matched'] || $x['differences']); @endphp
        @if ($types)
            <h2 class="px-3 pt-4 pb-1 font-semibold">{{ $t['types_title'] }}</h2>
            <table class="grid-table max-w-4xl" data-daily-types>
                <thead><tr><th>{{ __('pms.common.code') }}</th><th>Fidelio</th><th>RS PMS</th></tr></thead>
                <tbody>@foreach ($types as $x)
                    @forelse ($x['differences'] as $f)<tr><td>{{ $x['code'] }}</td><td>{{ $f['column'] }} = {{ $f['fidelio'] }}</td><td>{{ $f['rs'] }}</td></tr>
                    @empty<tr><td>{{ $x['code'] }}</td><td>{{ $x['name'] }}</td><td class="text-danger">{{ $t['type_missing'] }}</td></tr>@endforelse
                @endforeach</tbody>
            </table>
        @endif
    </div>
    <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
        <span class="text-muted">{{ $t['help'] }} @if ($state['read_at']){{ __('pms.recon_daily.read_at', ['at' => \Carbon\Carbon::parse($state['read_at'])->timezone(app(\App\Domain\Core\Models\Property::class)->timezone ?: config('app.timezone'))->format('d.m.Y H:i')]) }}@endif</span>
        <a href="{{ route('migration.reconciliation') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
