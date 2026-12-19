@extends('layouts.app')
@section('title', __('pms.luggage.title'))
@section('content')
@php $f = fn (string $k) => $filters[$k] ?? ''; @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.luggage.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.luggage.open_count', ['n' => $open->n, 'pieces' => $open->pieces]) }}</span></div>
    @if ($errors->any())<div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <form method="POST" action="{{ route('luggage.store') }}" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line bg-panel" data-luggage-form>
        @csrf
        <label class="flex flex-col"><span class="field-label">{{ __('pms.luggage.tag') }} *</span><input name="tag_number" value="{{ old('tag_number', $nextTag) }}" maxlength="20" class="input w-24" required autocomplete="off"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.luggage.pieces') }} *</span><input name="pieces" type="number" min="1" max="99" value="{{ old('pieces', 1) }}" class="input w-20" required></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.luggage.room') }}</span><input name="room" value="{{ old('room') }}" maxlength="10" class="input w-20" autocomplete="off" autofocus></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.luggage.guest') }}</span><input name="guest_name" value="{{ old('guest_name') }}" maxlength="150" class="input w-44" autocomplete="off"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.luggage.location') }}</span><input name="location" value="{{ old('location') }}" maxlength="100" class="input w-36" autocomplete="off"></label>
        <label class="flex flex-col flex-1 min-w-40"><span class="field-label">{{ __('pms.luggage.note') }}</span><input name="note" value="{{ old('note') }}" maxlength="500" class="input" autocomplete="off"></label>
        <button class="btn btn-primary" data-hotkey="f10 ctrl+enter">{{ __('pms.luggage.store') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
    </form>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <label class="flex flex-col"><span class="field-label">{{ __('pms.luggage.search') }}</span><input name="q" value="{{ $f('q') }}" class="input w-56" autocomplete="off"></label>
        <label class="flex items-center gap-1 h-8 text-[12px]"><input type="checkbox" name="all" value="1" @checked($f('all'))> {{ __('pms.luggage.include_released') }}</label>
        <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
    </form>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-[52rem]" data-luggage>
            <thead><tr><th>{{ __('pms.luggage.tag') }}</th><th class="text-right">{{ __('pms.luggage.pieces') }}</th><th>{{ __('pms.luggage.guest') }}</th><th>{{ __('pms.luggage.room') }}</th><th>{{ __('pms.luggage.location') }}</th><th>{{ __('pms.luggage.stored') }}</th><th>{{ __('pms.luggage.note') }}</th><th>{{ __('pms.luggage.released_col') }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['is-inactive' => $r->released_at])>
                    <td class="font-semibold">{{ $r->tag_number }}</td><td class="text-right">{{ $r->pieces }}</td>
                    <td>@if ($r->reservation_id)<x-route-link class="text-brand-600 hover:underline" :href="route('reservations.edit', $r->reservation_id)">{{ $r->display_name }}</x-route-link>@else{{ $r->guest_name }}@endif</td>
                    <td>{{ $r->room }}@if ($r->reservation_status === 'checked_out') <span class="text-muted text-[11px]">{{ __('pms.luggage.checked_out') }}</span>@endif</td>
                    <td>{{ $r->location }}</td>
                    <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($r->stored_at)->format('d.m.Y H:i') }} <span class="text-muted text-[11px]">{{ $r->stored_user }}</span></td>
                    <td class="max-w-0 w-1/5 truncate" title="{{ $r->note }}">{{ $r->note }}</td>
                    <td class="whitespace-nowrap">
                        @if ($r->released_at)
                            {{ \Illuminate\Support\Carbon::parse($r->released_at)->format('d.m.Y H:i') }} <span class="text-muted text-[11px]">{{ $r->released_user }}@if ($r->release_note) · {{ $r->release_note }}@endif</span>
                        @else
                            <form method="POST" action="{{ route('luggage.release', $r->id) }}" class="flex gap-1" data-confirm="{{ __('pms.luggage.release_confirm', ['tag' => $r->tag_number]) }}">@csrf
                                <input name="release_note" maxlength="200" class="input !h-7 w-32" placeholder="{{ __('pms.luggage.released_to') }}" aria-label="{{ __('pms.luggage.released_to') }}">
                                <button class="btn !h-7">{{ __('pms.luggage.release') }}</button></form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-muted">{{ __('pms.luggage.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
        <span class="text-muted">{{ __('pms.common.records', ['count' => $rows->count()]) }}</span>
        <a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
