@extends('layouts.app')
@section('title', __('pms.menu.waitlist'))
@section('content')
@php $canEdit = Gate::allows('permission', 'reservations.edit'); @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.menu.waitlist') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.waitlist.subtitle') }}</span></div>
    @if ($errors->any())<div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <label class="flex flex-col"><span class="field-label">{{ __('pms.waitlist.from') }}</span><input name="from" value="{{ $from?->format('d.m.Y') }}" class="input w-28" autocomplete="off" autofocus></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.waitlist.to') }}</span><input name="to" value="{{ $to?->format('d.m.Y') }}" class="input w-28" autocomplete="off"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.res.room_type') }}</span>
            <select name="room_type" class="input w-28"><option value=""></option>@foreach ($roomTypes as $x)<option value="{{ $x->id }}" @selected((string) ($filters['room_type'] ?? '') === (string) $x->id)>{{ $x->code }}</option>@endforeach</select></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.waitlist.reason') }}</span>
            <select name="reason" class="input w-56"><option value=""></option>@foreach ($reasons as $x)<option value="{{ $x->id }}" @selected((string) ($filters['reason'] ?? '') === (string) $x->id)>{{ $x->code }} – {{ $x->name }}</option>@endforeach</select></label>
        <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
    </form>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-[64rem]" data-waitlist-table>
            <thead><tr><th>{{ __('pms.res.arrival') }}</th><th>{{ __('pms.res.departure') }}</th><th class="text-right">{{ __('pms.res.cols.nights') }}</th><th>{{ __('pms.res.cols.guest') }}</th>
                <th>{{ __('pms.res.cols.company') }}</th><th>{{ __('pms.res.room_type') }}</th><th>{{ __('pms.res.cols.pax') }}</th><th>{{ __('pms.res.rate_code') }}</th>
                <th class="text-right" title="{{ __('pms.waitlist.free_hint') }}">{{ __('pms.waitlist.free') }}</th><th>{{ __('pms.waitlist.priority') }} / {{ __('pms.waitlist.reason') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                @php $past = $r->arrival_date->lt($businessDate); $reason = $reasons->firstWhere('id', $r->waitlist_reason_code_id); @endphp
                <tr data-waitlist-row="{{ $r->id }}" @class(['is-inactive' => $past])>
                    <td class="whitespace-nowrap">{{ $r->arrival_date->format('d.m.Y') }}@if ($past)<div class="text-[11px] text-danger">{{ __('pms.waitlist.past') }}</div>@endif</td>
                    <td>{{ $r->departure_date->format('d.m.Y') }}</td><td class="text-right">{{ $r->nights }}</td>
                    <td>@if ($canEdit)<a class="text-brand-600 hover:underline font-semibold" href="{{ route('reservations.edit', $r) }}">{{ $r->profile?->display_name }}</a>@else{{ $r->profile?->display_name }}@endif
                        <div class="text-[11px] text-muted">{{ $r->confirmation_number }}</div></td>
                    <td>{{ $firms[$r->agent_profile_id] ?? $firms[$r->company_profile_id] ?? '' }}</td>
                    <td>{{ $r->roomType?->code }}</td><td>{{ $r->adults }}@if ($r->children)+{{ $r->children }}@endif</td><td>{{ $r->rateCode?->code }}</td>
                    <td @class(['text-right tabular-nums font-semibold', 'text-ok' => $r->free > 0, 'text-danger' => $r->free !== null && $r->free <= 0]) data-free>{{ $r->free ?? '—' }}</td>
                    <td>@if ($canEdit)
                        <form method="POST" action="{{ route('waitlist.update', $r) }}" class="flex gap-1">@csrf @method('PUT')
                            <select name="waitlist_priority" class="input !h-7 w-14" aria-label="{{ __('pms.waitlist.priority') }}"><option value=""></option>@foreach (range(1, \App\Http\Controllers\Reservations\WaitlistController::MAX_PRIORITY) as $n)<option @selected((int) $r->waitlist_priority === $n)>{{ $n }}</option>@endforeach</select>
                            <select name="waitlist_reason_code_id" class="input !h-7 w-44" aria-label="{{ __('pms.waitlist.reason') }}"><option value=""></option>@foreach ($reasons as $x)@if ($x->is_active || $x->id === $reason?->id)<option value="{{ $x->id }}" @selected($x->id === $reason?->id)>{{ $x->code }} – {{ $x->name }}</option>@endif @endforeach</select>
                            <button class="btn !h-7">{{ __('pms.common.save') }}</button></form>
                    @else{{ $r->waitlist_priority }} {{ $reason?->name }}@endif</td>
                    <td>@if ($canEdit && ! $past)<form method="POST" action="{{ route('reservations.confirm-waitlist', $r) }}" data-confirm="{{ __('pms.res.waitlist_confirm_q') }}">@csrf<button @class(['btn !h-7', 'btn-primary' => $r->free > 0]) title="{{ __('pms.res.waitlist_confirm') }}">{{ __('pms.waitlist.confirm') }}</button></form>@endif</td>
                </tr>
            @empty
                <tr><td colspan="11" class="text-muted">{{ __('pms.waitlist.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
        <span class="text-muted">{{ __('pms.common.records', ['count' => $rows->count()]) }} · {{ __('pms.waitlist.hint') }}</span>
        @if ($canEdit)<a href="{{ route('reservations.create', ['waitlist' => 1]) }}" class="btn ml-auto" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a>@endif
        <a href="{{ route('home') }}" @class(['btn', 'ml-auto' => ! $canEdit]) data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
