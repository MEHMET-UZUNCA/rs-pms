@extends('layouts.app')
@section('title', __('pms.hk2.disc_title'))
@php
    $typeClass = ['skip' => 'bg-danger/10 text-danger', 'sleep' => 'bg-amber-100 text-amber-800', 'person' => 'bg-brand-100 text-brand-700'];
    $tabUrl = fn (string $t, array $over = []) => route('rooms.discrepancies', array_filter(array_merge(['tab' => $t === 'list' ? null : $t], $over)));
    $reportUrl = fn (string $format) => route('reports.index', ['r' => 'discrepant_rooms', 'show' => 1, 'format' => $format]);
@endphp
@section('content')
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.hk2.disc_title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.common.business_date') }} {{ $businessDate->format('d.m.Y') }} · {{ __('pms.hk2.reported_count', ['n' => $reported, 'total' => $total]) }}</span></div>
    <div class="flex items-end gap-0.5 px-3 pt-2 border-b border-line" role="tablist">
        <a href="{{ $tabUrl('list') }}" role="tab" aria-selected="{{ $tab === 'list' ? 'true' : 'false' }}" data-hotkey="alt+1"
           @class(['px-3 h-8 -mb-px inline-flex items-center gap-2 border rounded-t text-[13px]', 'bg-surface border-line border-b-surface font-semibold' => $tab === 'list', 'border-transparent text-muted' => $tab !== 'list'])>
            {{ __('pms.hk2.tab_list') }} <span class="text-[11px] px-1.5 rounded bg-panel">{{ $counts->sum() }}</span> <span class="kbd">Alt+1</span></a>
        @if ($canReport)
            <a href="{{ $tabUrl('entry') }}" role="tab" aria-selected="{{ $tab === 'entry' ? 'true' : 'false' }}" data-hotkey="alt+2"
               @class(['px-3 h-8 -mb-px inline-flex items-center gap-2 border rounded-t text-[13px]', 'bg-surface border-line border-b-surface font-semibold' => $tab === 'entry', 'border-transparent text-muted' => $tab !== 'entry'])>
                {{ __('pms.hk2.tab_entry') }} <span class="kbd">Alt+2</span></a>
        @endif
        <div class="ml-auto flex items-center gap-1.5 pb-1.5">
            @if ($tab === 'list')
                <a href="{{ $tabUrl('list') }}" @class(['btn', 'btn-primary' => ! $type])>{{ __('pms.common.all') }}</a>
                @foreach ($counts as $t => $n)
                    <a href="{{ $tabUrl('list', ['type' => $t]) }}" @class(['btn', 'btn-primary' => $type === $t]) data-type-filter="{{ $t }}" title="{{ __('pms.hk2.disc_def.'.$t) }}">{{ __('pms.hk.discrepancy.'.$t) }} <b>{{ $n }}</b></a>
                @endforeach
            @else
                <form method="GET" class="flex gap-2"><input type="hidden" name="tab" value="entry">
                    <select name="floor" class="input w-36" onchange="this.form.submit()" aria-label="{{ __('pms.hkscreen.floor') }}"><option value="">{{ __('pms.rack.all_floors') }}</option>
                        @foreach ($floors as $f)<option value="{{ $f->id }}" @selected($floor === (int) $f->id)>{{ $f->name }}</option>@endforeach</select>
                </form>
            @endif
            @if ($canPrint)
                <a href="{{ $reportUrl('print') }}" target="_blank" class="btn" data-hotkey="alt+p">{{ __('pms.res.print') }} <span class="kbd">Alt+P</span></a>
                <a href="{{ $reportUrl('csv') }}" class="btn" data-hotkey="alt+x">Excel (CSV) <span class="kbd">Alt+X</span></a>
            @endif
        </div>
    </div>

    @if ($tab === 'list')
        <div class="flex-1 min-h-0 overflow-auto">
            <table class="grid-table">
                <thead><tr>
                    <th class="w-16">{{ __('pms.res.room') }}</th><th class="w-16">{{ __('pms.res.room_type') }}</th><th class="w-20">{{ __('pms.hkscreen.floor') }}</th>
                    <th class="w-24">{{ __('pms.hk2.discrepancy') }}</th><th class="w-24">{{ __('pms.hkscreen.fo') }}</th><th class="w-24">{{ __('pms.hk2.hk_reported') }}</th>
                    <th class="w-16 text-right">{{ __('pms.hk2.fo_persons') }}</th><th class="w-16 text-right">{{ __('pms.hk2.hk_persons') }}</th>
                    <th>{{ __('pms.res.guest') }}</th><th class="w-28">{{ __('pms.hk2.reported_by') }}</th><th class="min-w-72">{{ __('pms.hk2.check_note') }}</th>
                </tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    <tr data-room="{{ $r->number }}" data-discrepancy="{{ $r->type }}">
                        <td class="font-semibold">{{ $r->number }}</td><td>{{ $r->room_type }}</td><td>{{ $r->floor }}</td>
                        <td><span class="px-1.5 rounded text-[12px] font-semibold {{ $typeClass[$r->type] }}" title="{{ __('pms.hk2.disc_def.'.$r->type) }}">{{ __('pms.hk.discrepancy.'.$r->type) }}</span></td>
                        <td>{{ __('pms.hk.fo_status.'.($r->fo_occupied ? 'occupied' : 'vacant')) }}</td>
                        <td>{{ __('pms.hk.fo_status.'.$r->hk_reported) }}</td>
                        <td class="text-right tabular-nums">{{ $r->fo_persons }}</td><td class="text-right tabular-nums">{{ $r->hk_persons }}</td>
                        <td>{{ $r->guest }}</td>
                        <td class="text-[12px] text-muted">{{ $r->reported_by }} {{ $r->hk_reported_at ? \Illuminate\Support\Carbon::parse($r->hk_reported_at)->format('H:i') : '' }}</td>
                        <td>
                            @if ($canNote)
                                <form method="POST" action="{{ route('rooms.discrepancies.note') }}" class="flex gap-1">@csrf
                                    <input type="hidden" name="room_id" value="{{ $r->id }}">
                                    <input name="note" value="{{ $r->note }}" maxlength="500" class="input h-7" aria-label="{{ __('pms.hk2.check_note') }} {{ $r->number }}" required>
                                    <button class="btn h-7">{{ __('pms.common.save') }}</button>
                                </form>
                            @else
                                {{ $r->note }}
                            @endif
                            @if ($r->checked_by)<span class="text-[11px] text-muted">{{ $r->checked_by }} {{ \Illuminate\Support\Carbon::parse($r->checked_at)->format('d.m H:i') }}</span>@endif
                            @if ($r->note_history->count() > 1)
                                <details class="text-[12px]" data-note-history="{{ $r->number }}"><summary class="cursor-pointer text-muted">{{ __('pms.hk2.note_history', ['n' => $r->note_history->count()]) }}</summary>
                                    <ul class="mt-1">@foreach ($r->note_history as $h)<li><span class="text-muted">{{ \Illuminate\Support\Carbon::parse($h->created_at)->format('H:i') }} {{ $h->username }}</span> {{ $h->note }}</li>@endforeach</ul>
                                </details>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="text-center text-muted py-6">{{ __('pms.hk2.no_discrepancies') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <p class="px-3 py-1.5 border-t border-line text-[12px] text-muted">{{ __('pms.hk2.disc_hint') }}</p>
    @else
        <form method="POST" action="{{ route('rooms.discrepancies.report') }}" class="flex flex-col flex-1 min-h-0" id="hk-report-form">
            @csrf
            <div class="flex-1 min-h-0 overflow-auto">
                <table class="grid-table">
                    <thead><tr>
                        <th class="w-16">{{ __('pms.res.room') }}</th><th class="w-16">{{ __('pms.res.room_type') }}</th><th class="w-20">{{ __('pms.hkscreen.floor') }}</th>
                        <th class="w-24">{{ __('pms.hkscreen.hk') }}</th><th class="w-40">{{ __('pms.hk2.hk_reported') }}</th><th class="w-24">{{ __('pms.hk2.hk_persons') }}</th>
                        <th class="w-28">{{ __('pms.hk2.discrepancy') }}</th><th class="text-[12px]">{{ __('pms.hk2.reported_by') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($rows as $r)
                        <tr data-room="{{ $r->number }}">
                            <td class="font-semibold">{{ $r->number }}</td><td>{{ $r->room_type }}</td><td>{{ $r->floor }}</td>
                            <td class="text-[12px]">{{ __('pms.hk.hk_status.'.$r->hk_status) }}</td>
                            <td><select name="hk[{{ $r->id }}][status]" class="input h-7" aria-label="{{ __('pms.hk2.hk_reported') }} {{ $r->number }}">
                                <option value="">—</option>
                                @foreach (\App\Domain\Housekeeping\Services\RoomDiscrepancyService::REPORTED as $s)<option value="{{ $s }}" @selected(old('hk.'.$r->id.'.status', $r->hk_reported) === $s)>{{ __('pms.hk.fo_status.'.$s) }}</option>@endforeach
                            </select></td>
                            <td><input name="hk[{{ $r->id }}][persons]" value="{{ old('hk.'.$r->id.'.persons', $r->hk_persons) }}" inputmode="numeric" class="input h-7 w-16" aria-label="{{ __('pms.hk2.hk_persons') }} {{ $r->number }}"></td>
                            <td>@if ($r->type)<span class="px-1.5 rounded text-[12px] font-semibold {{ $typeClass[$r->type] }}" title="{{ __('pms.hk2.disc_def.'.$r->type) }}">{{ __('pms.hk.discrepancy.'.$r->type) }}</span>@endif</td>
                            <td class="text-[12px] text-muted">{{ $r->reported_by }} {{ $r->hk_reported_at && $r->hk_reported ? \Illuminate\Support\Carbon::parse($r->hk_reported_at)->format('H:i') : '' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="flex items-center gap-2 px-3 py-2 border-t border-line">
                <span class="text-[12px] text-muted">{{ __('pms.hk2.entry_hint') }}</span>
                <button class="btn btn-primary ml-auto" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
            </div>
        </form>
    @endif
    <div class="flex items-center gap-2 px-3 py-2 border-t border-line">
        @if (\App\Support\RouteAccess::allows('housekeeping.index'))<a href="{{ route('housekeeping.index') }}" class="btn" data-disc-hk-link>{{ __('pms.menu.room_status') }}</a>@endif
        <a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
