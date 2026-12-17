@extends('layouts.app')
@section('title', __('pms.logbook.title'))
@section('content')
@php $f = fn (string $k) => $filters[$k] ?? ''; @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.logbook.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.logbook.subtitle') }}</span></div>
    @if ($errors->any())<div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <div class="flex flex-wrap items-end gap-6 px-3 py-2 border-b border-line">
        <form method="GET" class="flex flex-wrap items-end gap-2" data-logbook-filter>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.logbook.day') }}</span><input name="date" value="{{ $day->format('d.m.Y') }}" class="input w-28" autocomplete="off"></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.logbook.span') }}</span>
                <select name="days" class="input w-24">@foreach ([1, 3, 7, 31] as $n)<option value="{{ $n }}" @selected($days === $n)>{{ __('pms.logbook.days', ['n' => $n]) }}</option>@endforeach</select></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.logbook.department') }}</span>
                <select name="department" class="input w-40"><option value="">{{ __('pms.logbook.all') }}</option>@foreach ($departments as $d)<option value="{{ $d }}" @selected($f('department') === $d)>{{ __('pms.logbook.departments.'.$d) }}</option>@endforeach</select></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.logbook.search') }}</span><input name="q" value="{{ $f('q') }}" class="input w-40" autocomplete="off"></label>
            <label class="flex items-center gap-1 h-8 text-[12px]"><input type="checkbox" name="important" value="1" @checked($f('important'))> {{ __('pms.logbook.only_important') }}</label>
            <label class="flex items-center gap-1 h-8 text-[12px]"><input type="checkbox" name="unread" value="1" @checked($f('unread'))> {{ __('pms.logbook.only_unread') }}</label>
            <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
        </form>
        <form method="POST" action="{{ route('logbook.read-all') }}" class="ml-auto">@csrf<button class="btn" data-hotkey="alt+r">{{ __('pms.logbook.read_all') }} <span class="kbd">Alt+R</span></button></form>
    </div>
    <form method="POST" action="{{ route('logbook.store') }}" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line bg-panel" data-logbook-form>
        @csrf
        <label class="flex flex-col"><span class="field-label">{{ __('pms.logbook.department') }} *</span>
            <select name="department" class="input w-40" required>@foreach ($departments as $d)<option value="{{ $d }}" @selected(old('department', $f('department') ?: 'front_office') === $d)>{{ __('pms.logbook.departments.'.$d) }}</option>@endforeach</select></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.logbook.category') }}</span><input name="category" value="{{ old('category') }}" maxlength="30" class="input w-32" autocomplete="off"></label>
        <label class="flex flex-col flex-1 min-w-64"><span class="field-label">{{ __('pms.logbook.entry') }} *</span>
            <textarea name="entry" rows="2" maxlength="4000" class="input !h-auto py-1" required>{{ old('entry') }}</textarea></label>
        <label class="flex items-center gap-1 h-8 text-[12px]"><input type="checkbox" name="is_important" value="1" @checked(old('is_important'))> {{ __('pms.logbook.important') }}</label>
        <button class="btn btn-primary" data-hotkey="ctrl+enter">{{ __('pms.logbook.add') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">Ctrl+Enter</span></button>
    </form>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-[48rem]" data-logbook>
            <thead><tr><th>{{ __('pms.logbook.when') }}</th><th>{{ __('pms.logbook.department') }}</th><th>{{ __('pms.logbook.entry') }}</th><th>{{ __('pms.logbook.by') }}</th><th>{{ __('pms.logbook.read_by') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['font-semibold' => ! $r->is_read]) data-entry="{{ $r->id }}">
                    <td class="whitespace-nowrap tabular-nums">{{ \Illuminate\Support\Carbon::parse($r->business_date)->format('d.m.Y') }}
                        <span class="text-muted text-[11px]">{{ \Illuminate\Support\Carbon::parse($r->created_at)->format('H:i') }}</span></td>
                    <td class="whitespace-nowrap">{{ __('pms.logbook.departments.'.$r->department) }}@if ($r->category) <span class="text-muted text-[11px]">· {{ $r->category }}</span>@endif</td>
                    <td class="!whitespace-pre-line w-1/2">@if ($r->is_important)<span class="text-danger" title="{{ __('pms.logbook.important') }}">!</span> @endif{{ $r->entry }}</td>
                    <td>{{ $r->username }}</td>
                    <td class="text-[12px] text-muted">{{ collect($r->readers)->map(fn ($id) => $readers[$id] ?? '')->filter()->implode(', ') }}</td>
                    <td class="whitespace-nowrap">
                        @unless ($r->is_read)<form method="POST" action="{{ route('logbook.read', $r->id) }}" class="inline">@csrf<button class="btn !h-7">{{ __('pms.logbook.mark_read') }}</button></form>@endunless
                        @if ((int) $r->created_by === (int) auth()->id())<form method="POST" action="{{ route('logbook.destroy', $r->id) }}" class="inline" data-confirm="{{ __('pms.logbook.delete_confirm') }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-muted">{{ __('pms.logbook.none') }}</td></tr>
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
