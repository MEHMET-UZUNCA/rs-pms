@extends('layouts.app')
@section('title', __('pms.turnaway.title'))
@section('content')
@php $f = fn (string $k) => $filters[$k] ?? ''; $canEdit = Gate::allows('permission', 'reservations.edit'); @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.turnaway.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.turnaway.subtitle') }}</span></div>
    @if ($errors->any())<div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    @if ($canEdit)
        <form method="POST" action="{{ route('turnaways.store') }}" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line bg-panel" data-turnaway-form>
            @csrf
            <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.arrival') }} *</span><input name="arrival" value="{{ old('arrival', $prefill['arrival'] ?? 't') }}" class="input w-28" required autocomplete="off" autofocus></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.nights') }} *</span><input name="nights" type="number" min="1" max="365" value="{{ old('nights', 1) }}" class="input w-20" required></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.persons') }} *</span><input name="persons" type="number" min="1" max="99" value="{{ old('persons', 2) }}" class="input w-20" required></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.room_type') }}</span>
                <select name="room_type_id" class="input w-28"><option value=""></option>@foreach ($roomTypes as $x)<option value="{{ $x->id }}" @selected((string) old('room_type_id', $prefill['room_type_id']) === (string) $x->id)>{{ $x->code }}</option>@endforeach</select></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.rate_code') }}</span>
                <select name="rate_code_id" class="input w-32"><option value=""></option>@foreach ($rateCodes as $x)<option value="{{ $x->id }}" @selected((string) old('rate_code_id') === (string) $x->id)>{{ $x->code }}</option>@endforeach</select></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.reason') }} *</span>
                <select name="reason_code_id" class="input w-48" required><option value=""></option>@foreach ($reasons as $x)<option value="{{ $x->id }}" @selected((string) old('reason_code_id') === (string) $x->id)>{{ $x->code }} – {{ $x->name }}</option>@endforeach</select></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.source') }}</span>
                <select name="source_code_id" class="input w-24"><option value=""></option>@foreach ($sources as $x)<option value="{{ $x->id }}" @selected((string) old('source_code_id') === (string) $x->id)>{{ $x->code }}</option>@endforeach</select></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.guest') }}</span><input name="guest_name" value="{{ old('guest_name') }}" maxlength="150" class="input w-44" autocomplete="off"></label>
            <label class="flex flex-col flex-1 min-w-40"><span class="field-label">{{ __('pms.turnaway.note') }}</span><input name="note" value="{{ old('note') }}" maxlength="500" class="input" autocomplete="off"></label>
            <button class="btn btn-primary" data-hotkey="f10 ctrl+enter">{{ __('pms.turnaway.add') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
        </form>
    @endif
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.from') }}</span><input name="from" value="{{ $from->format('d.m.Y') }}" class="input w-28" autocomplete="off"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.to') }}</span><input name="to" value="{{ $to->format('d.m.Y') }}" class="input w-28" autocomplete="off"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.date_by') }}</span>
            <select name="date" class="input w-40"><option value="">{{ __('pms.turnaway.by_entered') }}</option><option value="arrival" @selected($f('date') === 'arrival')>{{ __('pms.turnaway.by_arrival') }}</option></select></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.turnaway.reason') }}</span>
            <select name="reason" class="input w-48"><option value=""></option>@foreach ($reasons as $x)<option value="{{ $x->id }}" @selected((string) $f('reason') === (string) $x->id)>{{ $x->code }} – {{ $x->name }}</option>@endforeach</select></label>
        <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
    </form>
    <div class="flex flex-1 min-h-0 max-lg:flex-col">
        <div class="flex-1 min-w-0 overflow-auto">
            <table class="grid-table min-w-[52rem]" data-turnaways>
                <thead><tr><th>{{ __('pms.turnaway.entered') }}</th><th>{{ __('pms.turnaway.arrival') }}</th><th class="text-right">{{ __('pms.turnaway.nights') }}</th><th class="text-right">{{ __('pms.turnaway.persons') }}</th><th>{{ __('pms.turnaway.room_type') }}</th><th>{{ __('pms.turnaway.rate_code') }}</th><th>{{ __('pms.turnaway.reason') }}</th><th>{{ __('pms.turnaway.source') }}</th><th>{{ __('pms.turnaway.guest') }}</th><th>{{ __('pms.turnaway.note') }}</th><th></th></tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    <tr>
                        <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($r->business_date)->format('d.m.Y') }} <span class="text-muted text-[11px]">{{ $r->username }}</span></td>
                        <td>{{ \Illuminate\Support\Carbon::parse($r->arrival_date)->format('d.m.Y') }}</td><td class="text-right">{{ $r->nights }}</td><td class="text-right">{{ $r->persons }}</td>
                        <td>{{ $r->room_type }}</td><td>{{ $r->rate_code }}</td><td>{{ $r->reason_code }} <span class="text-muted">{{ $r->reason_name }}</span></td><td>{{ $r->source }}</td>
                        <td>{{ $r->guest_name }}</td><td class="max-w-0 w-1/5 truncate" title="{{ $r->note }}">{{ $r->note }}</td>
                        <td>@if ($canEdit)<form method="POST" action="{{ route('turnaways.destroy', $r->id) }}" data-confirm="{{ __('pms.turnaway.delete_confirm') }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="text-muted">{{ __('pms.turnaway.none') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <aside class="w-72 shrink-0 border-l border-line overflow-auto p-2 text-[13px]" data-turnaway-summary>
            @foreach (['by_reason' => $byReason, 'by_type' => $byType] as $title => $groups)
                <b class="block mb-1">{{ __('pms.turnaway.'.$title) }}</b>
                <table class="grid-table mb-3"><thead><tr><th></th><th class="text-right">{{ __('pms.turnaway.count') }}</th><th class="text-right">{{ __('pms.turnaway.room_nights') }}</th></tr></thead>
                    <tbody>@forelse ($groups as $name => $g)<tr><td>{{ $name ?: '—' }}</td><td class="text-right">{{ $g['count'] }}</td><td class="text-right">{{ $g['nights'] }}</td></tr>@empty<tr><td colspan="3" class="text-muted">—</td></tr>@endforelse</tbody></table>
            @endforeach
        </aside>
    </div>
    <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
        <span class="text-muted">{{ __('pms.common.records', ['count' => $rows->count()]) }}</span>
        <a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
