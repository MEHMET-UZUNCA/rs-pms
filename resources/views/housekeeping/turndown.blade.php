@extends('layouts.app')
@section('title', __('pms.turndown.title'))
@php
    $canStatus = Gate::allows('permission', 'housekeeping.status');
    $statusClass = ['done' => 'bg-ok/15 text-ok', 'refused' => 'bg-amber-100 text-amber-800'];
@endphp
@section('content')
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.turndown.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.res.business_date_title', ['date' => $businessDate->format('d.m.Y')]) }}
        · {{ __('pms.turndown.progress', ['done' => $rows->whereNotNull('status')->count(), 'total' => $rows->count()]) }}</span></div>
    <nav class="flex flex-wrap items-center gap-2 px-3 py-2 border-b border-line">
        <a href="{{ route('housekeeping.index') }}" class="btn">{{ __('pms.hkscreen.title') }}</a>
        <form method="GET" class="ml-auto">
            <select name="floor" class="input w-36" onchange="this.form.submit()" aria-label="{{ __('pms.hkscreen.floor') }}"><option value="">{{ __('pms.rack.all_floors') }}</option>
                @foreach ($floors as $f)<option value="{{ $f->id }}" @selected($floor === (int) $f->id)>{{ $f->name }}</option>@endforeach</select>
        </form>
    </nav>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table">
            <thead><tr>
                <th class="w-16">{{ __('pms.res.room') }}</th><th class="w-16">{{ __('pms.res.room_type') }}</th><th class="w-20">{{ __('pms.hkscreen.floor') }}</th>
                <th>{{ __('pms.res.guest') }}</th><th class="w-16">{{ __('pms.hkm.pax') }}</th><th class="w-28">{{ __('pms.hkscreen.hk') }}</th><th class="w-20">{{ __('pms.hkscreen.flag') }}</th>
                <th class="w-36">{{ __('pms.turndown.status') }}</th><th class="w-64"></th>
            </tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr data-turndown-room="{{ $r->number }}" data-turndown-status="{{ $r->status ?? 'open' }}">
                    <td class="font-semibold">{{ $r->number }}</td><td>{{ $r->type }}</td><td>{{ $r->floor }}</td>
                    <td>{{ $r->guest }}@if ($r->reservation_status !== 'in_house') <span class="text-[12px] text-muted">({{ __('pms.hkm.arrival') }})</span>@endif</td>
                    <td class="tabular-nums">{{ $r->adults }}@if ($r->children)+{{ $r->children }}@endif</td>
                    <td>{{ __('pms.hk.hk_status.'.$r->hk_status) }}</td>
                    <td>@if ($r->service_flag)<span class="sf sf-{{ $r->service_flag }}">{{ strtoupper($r->service_flag) }}</span>@endif</td>
                    <td>@if ($r->status)<span class="px-1.5 rounded text-[12px] font-semibold {{ $statusClass[$r->status] }}">{{ __('pms.turndown.statuses.'.$r->status) }}</span>
                        <span class="text-[12px] text-muted">{{ $r->marked_by }} {{ \Illuminate\Support\Carbon::parse($r->marked_at)->format('H:i') }}</span>@else<span class="text-muted">{{ __('pms.turndown.statuses.open') }}</span>@endif</td>
                    <td>
                        @if ($canStatus)
                            <form method="POST" action="{{ route('housekeeping.turndown.mark', $r->reservation_id) }}" class="flex gap-1">@csrf
                                @if ($r->status)
                                    <button name="status" value="clear" class="btn">{{ __('pms.turndown.undo') }}</button>
                                @else
                                    <button name="status" value="done" class="btn btn-primary">{{ __('pms.turndown.mark_done') }}</button>
                                    <button name="status" value="refused" class="btn">{{ __('pms.turndown.mark_refused') }}</button>
                                @endif
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-center text-muted py-6">{{ __('pms.turndown.empty') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
