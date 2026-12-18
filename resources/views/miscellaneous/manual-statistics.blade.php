@extends('layouts.app')
@section('title', __('pms.mstat.title'))
@section('content')
@php
    $num = fn ($v) => $v === null ? '' : (floor((float) $v) == (float) $v ? number_format((float) $v, 0, ',', '.') : number_format((float) $v, 2, ',', '.'));
    $in = fn ($v) => $v === null ? '' : (floor((float) $v) == (float) $v ? (string) (int) $v : number_format((float) $v, 2, ',', ''));
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.mstat.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.mstat.subtitle') }}</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line" data-mstat-filter>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.mstat.date') }}</span><input name="date" value="{{ $date->format('d.m.Y') }}" class="input w-28" autocomplete="off"></label>
        <button class="btn" data-hotkey="f3">{{ __('pms.mstat.show') }} <span class="kbd">F3</span></button>
        <a class="btn" href="{{ route('statistics.manual', ['date' => $date->subDay()->format('d.m.Y')]) }}">‹ {{ $date->subDay()->format('d.m.Y') }}</a>
        @if ($date->lt($bd))<a class="btn" href="{{ route('statistics.manual', ['date' => $date->addDay()->format('d.m.Y')]) }}">{{ $date->addDay()->format('d.m.Y') }} ›</a>@endif
    </form>
    @if ($closed)
        <div @class(['px-3 py-2 border-b border-line text-[13px]', 'bg-amber-50' => $canEdit, 'bg-danger/5 text-danger' => ! $canEdit]) data-mstat-closed>
            {{ __('pms.mstat.closed') }} {{ $canEdit ? __('pms.mstat.closed_edit') : __('pms.mstat.closed_locked') }}</div>
    @endif
    <form method="POST" action="{{ route('statistics.manual.store') }}" class="flex-1 min-h-0 flex flex-col" data-mstat-form>
        @csrf
        <input type="hidden" name="date" value="{{ $date->format('d.m.Y') }}">
        <div class="flex-1 min-h-0 overflow-auto">
            <table class="grid-table min-w-[40rem]" data-mstat-table>
                <thead><tr><th>{{ __('pms.mstat.code') }}</th><th>{{ __('pms.mstat.name') }}</th><th class="r text-right">{{ __('pms.mstat.value') }}</th>
                    <th class="r text-right">{{ __('pms.mstat.ly') }}</th><th class="r text-right">{{ __('pms.mstat.mtd') }}</th></tr></thead>
                <tbody>
                @forelse ($codes as $code => $c)
                    <tr data-code="{{ $code }}">
                        <td class="font-mono">{{ $code }}</td><td>{{ $c->name }}</td>
                        <td class="!p-0.5 text-right"><input name="v[{{ $code }}]" value="{{ old('v.'.$code, $in(isset($values[$code]) ? $values[$code]->value : null)) }}" class="input !h-7 w-28 text-right" inputmode="decimal" autocomplete="off"
                            aria-label="{{ $c->name }}" @disabled(! $canEdit) @if ($loop->first) data-autofocus @endif></td>
                        <td class="r text-right tabular-nums text-muted">{{ $num($sums[$code]['sums']['ly'] ?? null) }}</td>
                        <td class="r text-right tabular-nums">{{ $num($sums[$code]['sums']['mtd'] ?? null) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-muted">{{ __('pms.mstat.no_codes') }}
                        @can('permission', 'setup.options') <a class="text-brand-600 hover:underline" href="{{ route('setup.codes', 'manual_statistic_codes') }}">{{ __('pms.codes.tables.manual_statistic_codes') }}</a>@endcan</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
            @if ($canEdit && $codes->isNotEmpty())<button class="btn btn-primary" data-hotkey="f10">{{ __('pms.mstat.save') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>@endif
            <span class="text-muted">{{ __('pms.mstat.empty_hint') }}</span>
            <a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
        </div>
    </form>
</div>
@endsection
