@extends('layouts.app')
@section('title', __('pms.wakeup.title'))
@section('content')
@php $canEdit = Gate::allows('permission', 'front_office.requests'); @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.wakeup.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ $pbx ? __('pms.wakeup.pbx_on') : __('pms.wakeup.pbx_off') }}</span></div>
    @if ($errors->any())<div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <div class="flex flex-wrap items-end gap-6 px-3 py-2 border-b border-line">
        <form method="GET" class="flex items-end gap-2">
            <label class="flex flex-col"><span class="field-label">{{ __('pms.wakeup.day') }}</span><input name="date" value="{{ $day->format('d.m.Y') }}" class="input w-28" autocomplete="off"></label>
            <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }}</button>
        </form>
        @if ($canEdit)
            <form method="POST" action="{{ route('wake-up.store') }}" class="flex items-end gap-2" data-wakeup-form>
                @csrf
                <label class="flex flex-col"><span class="field-label">{{ __('pms.wakeup.room') }}</span><input name="room" value="{{ old('room') }}" class="input w-20" required autofocus autocomplete="off"></label>
                <label class="flex flex-col"><span class="field-label">{{ __('pms.wakeup.date') }}</span><input name="date" value="{{ old('date', $day->format('d.m.Y')) }}" class="input w-28" required autocomplete="off"></label>
                <label class="flex flex-col"><span class="field-label">{{ __('pms.wakeup.time') }}</span><input name="time" type="time" value="{{ old('time', '07:00') }}" class="input w-28" required></label>
                <label class="flex flex-col"><span class="field-label">{{ __('pms.wakeup.note') }}</span><input name="note" value="{{ old('note') }}" maxlength="200" class="input w-64" placeholder="{{ __('pms.wakeup.note_hint') }}" autocomplete="off"></label>
                <button class="btn btn-primary">{{ __('pms.wakeup.add') }}</button>
            </form>
        @endif
    </div>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-[40rem]" data-wakeups>
            <thead><tr><th>{{ __('pms.wakeup.time') }}</th><th>{{ __('pms.wakeup.room') }}</th><th>{{ __('pms.prof.name') }}</th><th>{{ __('pms.wakeup.note') }}</th><th>{{ __('pms.wakeup.source') }}</th><th>{{ __('pms.wakeup.status') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $w)
                <tr>
                    <td class="font-semibold tabular-nums">{{ \Illuminate\Support\Carbon::parse($w->call_at)->format('H:i') }}</td>
                    <td>{{ $w->room }}</td>
                    <td><x-route-link class="text-brand-600 hover:underline" :href="route('reservations.edit', $w->reservation_id)">{{ $w->display_name }}</x-route-link></td>
                    <td class="max-w-0 w-1/3 truncate" title="{{ $w->note }}" data-wakeup-note>{{ $w->note }}</td>
                    <td>{{ __('pms.wakeup.sources.'.$w->source) }}@if ($w->username) <span class="text-muted text-[11px]">{{ $w->username }}</span>@endif</td>
                    <td @class(['text-ok' => $w->status === 'done', 'text-danger' => $w->status === 'failed', 'text-muted' => $w->status === 'cancelled'])>{{ __('pms.wakeup.statuses.'.$w->status) }}
                        @if ($w->done_at)<span class="text-[11px] text-muted">{{ \Illuminate\Support\Carbon::parse($w->done_at)->format('H:i') }}</span>@endif</td>
                    <td>@if ($canEdit && $w->status === 'pending')
                        <form method="POST" action="{{ route('wake-up.cancel', $w->id) }}">@csrf<button class="btn !h-7">{{ __('pms.wakeup.cancel') }}</button></form>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-muted">{{ __('pms.wakeup.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
