@extends('layouts.app')
@section('title', __('pms.res.navigator'))
@section('content')
@php
    $canCancel = Gate::allows('permission', 'reservations.edit');
    $canQueue = Gate::allows('permission', 'reservations.checkin');   // kuyruğa alma girişe hazırlık
    $badge = fn (string $s) => match ($s) {
        'in_house' => 'bg-ok/15 text-ok', 'confirmed' => 'bg-brand-100 text-brand-700', 'tentative', 'waitlist' => 'bg-amber-100 text-amber-800',
        'cancelled', 'no_show' => 'bg-danger/10 text-danger', default => 'bg-surface text-muted',
    };
    $money = fn ($v) => number_format((float) $v, 2, ',', '.');
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.res.navigator') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.res.business_date_title', ['date' => $businessDate->format('d.m.Y')]) }}</span></div>

    {{-- HATA-118: geri alınan rezervasyonda folyodaki ceza sorulur (varsayılan: geri al, neden zorunlu) --}}
    @if ($rp = session('reinstate_penalty'))
        <form method="POST" action="{{ $rp['url'] }}" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line bg-amber-50" data-reinstate-penalty>@csrf
            <input type="hidden" name="penalty_decision" value="1">
            <p class="w-full font-semibold">{{ __('pms.res.reinstate_penalty_title', ['no' => $rp['no'], 'amount' => $rp['amount']]) }}</p>
            @if ($rp['can_reverse'])
                <label class="flex items-center gap-1"><input type="checkbox" name="reverse_penalty" value="1" checked> {{ __('pms.res.reinstate_reverse_penalty') }}</label>
                <label class="flex flex-col"><span class="field-label">{{ __('pms.billing.reason') }}</span>
                    <select name="reason_code_id" class="input w-56"><option value=""></option>
                        @foreach (DB::table('pms_reason_codes')->where('property_id', app(\App\Domain\Core\Models\Property::class)->id)->where('category', 'correction')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']) as $rc)
                            <option value="{{ $rc->id }}">{{ $rc->code }} {{ $rc->name }}</option>@endforeach</select></label>
                <label class="flex flex-col"><span class="field-label">{{ __('pms.res.reinstate_penalty_note') }}</span><input name="penalty_note" maxlength="200" class="input w-64"></label>
            @else
                <p class="w-full text-[12.5px]">{{ __('pms.res.reinstate_penalty_no_perm') }}</p>
            @endif
            <button class="btn btn-primary">{{ __('pms.res.reinstate') }}</button>
        </form>
    @endif
    <form method="GET" action="{{ route('reservations.navigator') }}" class="grid gap-2 px-3 py-2 border-b border-line grid-cols-2 md:grid-cols-4 xl:grid-cols-8 items-end" data-navigator-query>
        <label><span class="field-label">{{ __('pms.res.name') }} <span class="kbd">Alt+A</span></span>
            <input name="name" value="{{ $query['name'] }}" class="input" autocomplete="off" data-hotkey="alt+a" @if (! $filter) autofocus @endif></label>
        <label><span class="field-label">{{ __('pms.res.room') }}</span><input name="room" value="{{ $query['room'] }}" class="input" autocomplete="off"></label>
        <label><span class="field-label">{{ __('pms.res.conf_no') }}</span><input name="no" value="{{ $query['no'] }}" class="input" autocomplete="off"></label>
        <label><span class="field-label">{{ __('pms.res.company_agent') }}</span><input name="company" value="{{ $query['company'] }}" class="input" autocomplete="off"></label>
        <label><span class="field-label">{{ __('pms.res.arrival') }} <span class="text-muted">{{ __('pms.res.date_hint') }}</span></span><input name="arrival" value="{{ $query['arrival'] }}" class="input" autocomplete="off"></label>
        <label><span class="field-label">{{ __('pms.res.departure') }}</span><input name="departure" value="{{ $query['departure'] }}" class="input" autocomplete="off"></label>
        @if ($query['stay'])<label><span class="field-label">{{ __('pms.res.stay_night') }}</span><input name="stay" value="{{ $query['stay'] }}" class="input" autocomplete="off"></label>@endif
        <div class="flex gap-2 md:col-span-2 xl:col-span-2">
            <select name="status" class="input min-w-36" aria-label="{{ __('pms.res.status') }}">
                <option value="">{{ __('pms.res.all_statuses') }}</option>
                @foreach (array_keys(\App\Http\Controllers\Reservations\NavigatorController::STATUSES) as $value)
                    <option value="{{ $value }}" @selected($query['status'] === $value)>{{ __('pms.res.statuses.'.$value) }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" data-hotkey="f3" data-search-button>{{ __('pms.common.search') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F3</span></button>
        </div>
    </form>

    <nav class="flex flex-wrap gap-1.5 px-3 py-2 border-b border-line" aria-label="Filters">
        @foreach (\App\Http\Controllers\Reservations\NavigatorController::FILTERS as $key => [, $hotkey])
            <a href="{{ route('reservations.navigator', ['f' => $key]) }}" @if ($hotkey) data-hotkey="{{ $hotkey }}" @endif
               @class(['inline-flex items-center gap-1.5 h-7 px-3 rounded-full border text-[13px] whitespace-nowrap',
                   'bg-brand-600 border-brand-600 text-white' => $filter === $key, 'bg-white border-line hover:bg-brand-50' => $filter !== $key])>
                {{ __('pms.res.filters.'.$key) }} <span class="text-[11px] opacity-70">{{ str_replace(['alt+', 'shift+'], ['Alt+', 'Shift+'], $hotkey) }}</span>
            </a>
        @endforeach
        @unless ($isFa)
            <form method="GET" action="{{ route('reservations.navigator') }}" class="ml-auto flex items-center gap-1.5 text-[13px]" data-navigator-group>
                @if ($filter)<input type="hidden" name="f" value="{{ $filter }}">@endif
                @foreach ($query as $k => $v)@if ($v !== '')<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif @endforeach
                <label for="nav-group" class="text-muted">{{ __('pms.res.group_by') }}</label>
                <select id="nav-group" name="group" class="input h-7 py-0 w-40" onchange="this.form.submit()">
                    @foreach (\App\Http\Controllers\Reservations\NavigatorController::GROUPS as $g)<option value="{{ $g }}" @selected($group === $g)>{{ __('pms.res.groups.'.$g) }}</option>@endforeach
                </select>
            </form>
        @endunless
    </nav>

    <div class="flex flex-1 min-h-0">
        <section class="flex-1 min-w-0 flex flex-col">
            <div class="flex-1 min-h-0 overflow-auto">
                @if ($isFa)
                    <table class="grid-table" id="res-grid" data-grid data-selected="{{ $selected }}" data-detail-target="#res-detail">
                        <thead><tr><th>{{ __('pms.res.fa_number') }}</th><th>{{ __('pms.common.name') }}</th><th>{{ __('pms.common.type') }}</th><th>{{ __('pms.res.validity') }}</th><th>{{ __('pms.res.status') }}</th><th class="text-right">{{ __('pms.common.balance') }}</th></tr></thead>
                        <tbody>
                        @foreach ($rows as $folio)
                            <tr data-id="{{ $folio->id }}" data-url-detail="{{ route('reservations.folio-summary', $folio) }}"
                                @can('permission', 'cashiering.billing') data-url-billing="{{ route('billing.account', $folio) }}" data-url-edit="{{ route('billing.account', $folio) }}" @endcan>
                                <td class="font-semibold">{{ $folio->folio_number }}</td><td>{{ $folio->name }}</td><td>{{ $folio->type }}</td>
                                <td>{{ $folio->valid_from?->format('d.m.Y') }} – {{ $folio->valid_until?->format('d.m.Y') }}</td>
                                <td>{{ $folio->status === 'open' ? __('pms.res.open') : __('pms.res.closed') }}</td>
                                <td class="text-right tabular-nums">{{ $money($folio->balance) }}</td>
                            </tr>
                        @endforeach
                        <tr data-grid-empty @if ($rows->isNotEmpty()) hidden @endif><td colspan="6" class="text-center text-muted py-6">{{ __('pms.common.no_records') }}</td></tr>
                        </tbody>
                    </table>
                @else
                    <table class="grid-table" id="res-grid" data-grid data-selected="{{ $selected }}" data-detail-target="#res-detail">
                        <thead><tr>
                            @foreach ($columns as $col)<th @class(['text-right' => in_array($col, ['nights', 'balance'], true)])>{{ __('pms.res.cols.'.$col) }}</th>@endforeach
                        </tr></thead>
                        <tbody>
                        @foreach ($rows as $r)
                            @if ($group !== 'none' && ($loop->first || $rows[$loop->index - 1]->group_label !== $r->group_label))
                                @php $g = $groups[$r->group_label]; @endphp
                                <tr class="bg-brand-50 text-[12.5px]" data-group-row><td colspan="{{ count($columns) }}" class="!py-1"><b>{{ $r->group_label }}</b>
                                    <span class="text-muted ml-2">{{ __('pms.res.group_summary', ['count' => $g['count'], 'pax' => $g['pax']]) }}@if (in_array('balance', $columns, true)) · {{ __('pms.res.cols.balance') }} {{ $money($g['balance']) }}@endif</span></td></tr>
                            @endif
                            <tr data-id="{{ $r->id }}" data-url-detail="{{ route('reservations.summary', $r) }}" @can('permission', 'reservations.edit') data-url-edit="{{ route('reservations.edit', $r) }}" @endcan data-url-letter="{{ route('reservations.letter', $r) }}"
                                @can('permission', 'cashiering.billing') data-url-billing="{{ route('billing.reservation', $r) }}" @endcan
                                @if ($r->status !== 'in_house' && $r->arrival_date?->isSameDay($businessDate) && $r->room_id) data-url-checkin="{{ route('reservations.check-in', $r) }}" @endif
                                {{-- Suite8: odasız gelişte Giriş oda seçtirir (pencere), nedeni düğmenin altında --}}
                                @if (in_array($r->status, ['confirmed', 'tentative'], true) && $r->arrival_date?->isSameDay($businessDate) && ! $r->room_id) data-url-check-in-room="{{ route('reservations.check-in', $r) }}" data-url-check-in-rooms="{{ route('reservations.check-in-rooms', $r) }}" data-reason-checkin="{{ __('pms.res.check_in_reason_no_room') }}"
                                @elseif (in_array($r->status, ['confirmed', 'tentative'], true) && ! $r->arrival_date?->isSameDay($businessDate)) data-reason-checkin="{{ __('pms.res.check_in_reason_not_today', ['date' => $r->arrival_date?->format('d.m.Y')]) }}" @endif
                                @if ($r->status === 'in_house' && $r->departure_date?->lte($businessDate) && Gate::allows('permission', 'cashiering.billing')) data-url-checkout="{{ route('billing.reservation', $r) }}" @endif
                                @if ($canCancel && in_array($r->status, ['cancelled', 'no_show'], true)) data-url-reinstate="{{ route('reservations.reinstate', $r) }}" @endif
                                @if ($canCancel && $r->status === 'waitlist' && ! $r->arrival_date?->lt($businessDate)) data-url-confirm-waitlist="{{ route('reservations.confirm-waitlist', $r) }}" @endif
                                @if ($r->status === 'in_house' && $r->check_in_business_date?->isSameDay($businessDate) && Gate::allows('permission', 'reservations.checkin')) data-url-undo="{{ route('reservations.undo-check-in', $r) }}" data-url-undo-form="{{ route('reservations.undo-check-in-form', $r) }}" @endif
                                @if ($r->status === 'checked_out' && $r->check_out_business_date?->isSameDay($businessDate) && Gate::allows('permission', 'front_office.undo_checkout')) data-url-undo-checkout="{{ route('reservations.undo-check-out', $r) }}" @endif
                                @if ($canCancel && in_array($r->status, ['inquiry', 'tentative', 'confirmed', 'waitlist'], true)) data-url-cancel="{{ route('reservations.cancel', $r) }}" data-url-penalty="{{ route('reservations.cancel-penalty', $r) }}" @endif
                                @if ($canCancel && in_array($r->status, ['tentative', 'confirmed'], true)) data-url-no-show="{{ route('reservations.no-show', $r) }}" data-url-no-show-form="{{ route('reservations.no-show-form', $r) }}" @endif
                                @if ($canCancel && ! $r->is_day_use && in_array($r->status, ['tentative', 'confirmed', 'waitlist', 'in_house'], true)) data-url-share-new="{{ route('reservations.share-new', $r) }}" @endif
                                @if ($canQueue && in_array($r->status, ['confirmed', 'tentative'], true) && $r->arrival_date?->isSameDay($businessDate) && ! $r->queued_at) data-url-queue="{{ route('queue.add', $r) }}" @endif
                                @class(['is-inactive' => in_array($r->status, ['cancelled', 'no_show'], true)])>
                                @foreach ($columns as $col)
                                    @switch($col)
                                        @case('room')<td class="font-semibold">{{ $r->room?->number }}</td>@break
                                        @case('guest')<td>{{ $r->profile?->display_name }}</td>@break
                                        @case('arrival')<td>{{ $r->arrival_date?->format('d.m.Y') }}</td>@break
                                        @case('departure')<td>{{ $r->departure_date?->format('d.m.Y') }}@if ($r->etd && substr((string) $r->etd, 0, 5) > ($coTime[(int) $r->is_day_use] ??= \App\Domain\Reservations\Support\ReservationOptions::officialTimes((int) $r->property_id, (bool) $r->is_day_use)[1])) <span class="text-danger font-semibold text-[11px]" title="ETD {{ substr((string) $r->etd, 0, 5) }}">{{ __('pms.card.late_co') }} {{ substr((string) $r->etd, 0, 5) }}</span>@endif</td>@break
                                        @case('nights')<td class="text-right">{{ $r->nights }}</td>@break
                                        @case('room_type')<td>{{ $r->roomType?->code }}</td>@break
                                        @case('rate_code')<td>{{ $r->rateCode?->code }}</td>@break
                                        @case('pax')<td>{{ $r->adults }}@if ($r->children)+{{ $r->children }}@endif</td>@break
                                        @case('company')<td>{{ $r->agent_name ?? $r->company_name }}</td>@break
                                        @case('status')<td><span class="px-2 py-0.5 rounded-full text-[12px] {{ $badge($r->status) }}">{{ __('pms.res.statuses.'.$r->status) }}</span></td>@break
                                        @case('balance')<td class="text-right tabular-nums">{{ $money($r->balance) }}</td>@break
                                        @case('conf_no')<td class="text-muted">{{ $r->confirmation_number }}</td>@break
                                    @endswitch
                                @endforeach
                            </tr>
                        @endforeach
                        <tr data-grid-empty @if ($rows->isNotEmpty()) hidden @endif><td colspan="{{ count($columns) }}" class="text-center text-muted py-6">{{ __('pms.common.no_records') }}</td></tr>
                        </tbody>
                    </table>
                @endif
            </div>
            <div class="px-3 py-1 border-t border-line text-[12px] text-muted flex gap-4">
                <span>{{ __('pms.common.records', ['count' => $rows->count()]) }} @if ($rows->count() >= $limit){{ __('pms.res.limit_hint', ['limit' => $limit]) }}@endif</span>
                <span class="ml-auto">{{ __('pms.res.keys_hint') }}</span>
            </div>
            <div id="res-detail" @class(['border-t border-line overflow-auto bg-surface shrink-0', \App\Http\Controllers\Reservations\NavigatorController::PANELS[$panel] ?? 'h-48']) @if ($panel === 'none') hidden @endif data-empty='<p class="p-3 text-muted">{{ __('pms.common.select_row') }}</p>'>
                <p class="p-3 text-muted">{{ __('pms.common.select_row') }}</p>
            </div>
        </section>

        <aside class="w-40 shrink-0 border-l border-line p-2 flex flex-col gap-1.5">
            @can('permission', 'reservations.edit')
                @if ($isFa && Gate::allows('permission', 'cashiering.accounts'))
                    <a href="{{ route('accounts.create') }}" class="btn btn-side" data-hotkey="ctrl+n alt+n">{{ __('pms.fa.new') }} <span class="kbd ml-auto">Alt+N</span></a>
                @else
    <a href="{{ route('reservations.create') }}" class="btn btn-side" data-hotkey="ctrl+n alt+n">{{ __('pms.common.new') }} <span class="kbd ml-auto">Alt+N</span></a>
                @endif
            @endcan
            @can('permission', 'reservations.edit')
                <a class="btn btn-side" data-needs-selection="res-grid" data-action="edit" data-hotkey="alt+e">{{ __('pms.common.edit') }} <span class="kbd ml-auto">Enter</span></a>
            @endcan
            @can('permission', 'reservations.checkin')
                <form method="POST" data-confirm="{{ __('pms.res.check_in_confirm') }}">
                    @csrf
                    <button class="btn btn-side" data-needs-selection="res-grid" data-action="checkin" data-hide-when="urlCheckInRoom" data-hotkey="alt+g">{{ __('pms.res.check_in') }} <span class="kbd ml-auto">Alt+G</span></button>
                </form>
                <button type="button" form="check-in-room-form" class="btn btn-side" data-needs-selection="res-grid" data-action="checkInRoom" data-hide-without-url data-modal-open="check-in-room-dialog" data-hotkey="alt+g" hidden>{{ __('pms.res.check_in') }} <span class="kbd ml-auto">Alt+G</span></button>
                <p class="text-[11px] text-muted leading-tight px-1" data-reason-for="checkin" aria-live="polite" hidden></p>
            @endcan
            @if ($canQueue)
            <form method="POST">
                @csrf
                <button class="btn btn-side w-full" data-needs-selection="res-grid" data-action="queue" data-hotkey="alt+q">{{ __('pms.queue.add') }} <span class="kbd ml-auto">Alt+Q</span></button>
            </form>
            @endif
            @can('permission', 'cashiering.billing')
                <a class="btn btn-side" data-needs-selection="res-grid" data-action="billing" data-hotkey="alt+b">{{ __('pms.res.folio') }} <span class="kbd ml-auto">Alt+B</span></a>
            @endcan
            @can('permission', 'reservations.checkout')
                <a class="btn btn-side" data-needs-selection="res-grid" data-action="checkout" data-hotkey="alt+o">{{ __('pms.billing.check_out') }} <span class="kbd ml-auto">Alt+O</span></a>
            @endcan
            <a class="btn btn-side" data-needs-selection="res-grid" data-action="letter" data-hotkey="alt+l"><span class="truncate" title="{{ __('pms.res.letter') }}">{{ __('pms.res.letter_short') }}</span> <span class="kbd ml-auto">Alt+L</span></a>
            @if ($canCancel)
                {{-- Suite8 Options → Share with new reservation --}}
                <a class="btn btn-side" data-needs-selection="res-grid" data-action="shareNew" data-hotkey="alt+s"><span class="truncate" title="{{ __('pms.share.new') }}">{{ __('pms.share.new_short') }}</span> <span class="kbd ml-auto">Alt+S</span></a>
                {{-- HATA-123: bekleme listesinden kesinleştir (müsaitlik denetimi) --}}
                <form method="POST" data-confirm="{{ __('pms.res.waitlist_confirm_q') }}">@csrf
                    <button class="btn btn-side w-full" data-needs-selection="res-grid" data-action="confirmWaitlist" data-hotkey="alt+w"><span class="truncate" title="{{ __('pms.res.waitlist_confirm') }}">{{ __('pms.res.waitlist_confirm') }}</span> <span class="kbd ml-auto">Alt+W</span></button></form>
            @endif
            @if ($canCancel)
                <form method="POST" data-confirm="{{ __('pms.res.reinstate_confirm') }}">@csrf
                    <button class="btn btn-side w-full" data-needs-selection="res-grid" data-action="reinstate" data-hotkey="alt+i"><span class="truncate" title="{{ __('pms.res.reinstate') }}">{{ __('pms.res.reinstate_short') }}</span> <span class="kbd ml-auto">Alt+I</span></button></form>
            @endif
            @can('permission', 'reservations.checkin')
                <button type="button" form="undo-check-in-form" class="btn btn-side" data-needs-selection="res-grid" data-action="undo" data-modal-open="undo-check-in-dialog" data-hotkey="alt+u"><span class="truncate" title="{{ __('pms.res.undo_check_in') }}">{{ __('pms.res.undo_check_in_short') }}</span> <span class="kbd ml-auto">Alt+U</span></button>
            @endcan
            @can('permission', 'front_office.undo_checkout')
                <form method="POST" data-confirm="{{ __('pms.res.undo_checkout_confirm') }}">@csrf
                    <button class="btn btn-side w-full" data-needs-selection="res-grid" data-action="undoCheckout" data-hotkey="alt+y"><span class="truncate" title="{{ __('pms.res.undo_check_out') }}">{{ __('pms.res.undo_check_out_short') }}</span> <span class="kbd ml-auto">Alt+Y</span></button></form>
            @endcan
            @if ($canCancel)
                <button type="button" form="no-show-form" class="btn btn-side" data-needs-selection="res-grid" data-action="noShow" data-modal-open="no-show-dialog" data-hotkey="alt+h">{{ __('pms.nsh.button') }} <span class="kbd ml-auto">Alt+H</span></button>
                <button type="button" form="cancel-form" class="btn btn-side" data-needs-selection="res-grid" data-action="cancel" data-modal-open="cancel-dialog" data-hotkey="alt+x">{{ __('pms.res.cancel') }} <span class="kbd ml-auto">Alt+X</span></button>
            @endif
            <button type="button" class="btn btn-side mt-auto" data-modal-open="columns-dialog" data-hotkey="alt+k">{{ __('pms.res.columns') }} <span class="kbd ml-auto">Alt+K</span></button>
            <a href="{{ route('home') }}" class="btn btn-side" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd ml-auto">Esc</span></a>
        </aside>
    </div>
</div>
{{-- Kolon ve alt panel tercihleri (kullanıcıya özel) --}}
<div id="columns-dialog" data-modal hidden class="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4">
    <form method="POST" action="{{ route('reservations.preferences') }}" class="win w-[26rem] max-w-full" role="dialog" aria-modal="true" aria-labelledby="columns-title">
        @csrf
        <div class="win-title"><span id="columns-title">{{ __('pms.res.columns') }}</span></div>
        <div class="p-3 flex flex-col gap-2">
            <p class="text-[12.5px] text-muted">{{ __('pms.res.columns_hint') }}</p>
            <ul class="border border-line rounded divide-y divide-line/60" data-sortable>
                @foreach (array_merge($columns, array_values(array_diff(\App\Http\Controllers\Reservations\NavigatorController::COLUMNS, $columns))) as $col)
                    <li class="flex items-center gap-2 px-2 py-1">
                        <label class="flex items-center gap-2 flex-1"><input type="checkbox" name="cols[]" value="{{ $col }}" @checked(in_array($col, $columns, true)) @if ($loop->first) data-autofocus @endif> {{ __('pms.res.cols.'.$col) }}</label>
                        <button type="button" class="btn !h-6 !px-2" data-move="up" aria-label="{{ __('pms.res.move_up') }}">↑</button>
                        <button type="button" class="btn !h-6 !px-2" data-move="down" aria-label="{{ __('pms.res.move_down') }}">↓</button>
                    </li>
                @endforeach
            </ul>
            <label><span class="field-label">{{ __('pms.res.panel') }}</span>
                <select name="panel" class="input">@foreach (array_keys(\App\Http\Controllers\Reservations\NavigatorController::PANELS) as $p)<option value="{{ $p }}" @selected($panel === $p)>{{ __('pms.res.panels.'.$p) }}</option>@endforeach</select></label>
        </div>
        <div class="flex gap-2 px-3 py-2 border-t border-line">
            <button name="reset" value="1" class="btn">{{ __('pms.res.columns_reset') }}</button>
            <button class="btn btn-primary ml-auto">{{ __('pms.common.ok') }}</button>
            <button type="button" class="btn" data-modal-close data-hotkey="escape">{{ __('pms.common.cancel') }}</button>
        </div>
    </form>
</div>
@can('permission', 'reservations.checkin')
{{-- Odasız geliş: Giriş'te oda seçilir; mevcut atama ve giriş denetimleri (NavigatorController::checkIn) --}}
<div id="check-in-room-dialog" data-modal hidden class="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4">
    <form method="POST" id="check-in-room-form" class="win w-[36rem] max-w-full" role="dialog" aria-modal="true" aria-labelledby="check-in-room-title">
        @csrf
        <div class="win-title"><span id="check-in-room-title">{{ __('pms.res.check_in_room_title') }}</span></div>
        <div class="p-3" data-remote="checkInRooms" data-remote-grid="res-grid" aria-live="polite"></div>
        <div class="flex gap-2 px-3 py-2 border-t border-line">
            <button class="btn btn-primary ml-auto" data-modal-submit>{{ __('pms.res.check_in_room_confirm') }}</button>
            <button type="button" class="btn" data-modal-close data-hotkey="escape">{{ __('pms.common.close') }}</button>
        </div>
    </form>
</div>
@endcan
@if ($canCancel)
@include('reservations._no-show-dialog')
{{-- Suite8 Undo Check In: "Select room status" penceresi --}}
<div id="undo-check-in-dialog" data-modal hidden class="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4">
    <form method="POST" id="undo-check-in-form" class="win w-[28rem] max-w-full" role="dialog" aria-modal="true" aria-labelledby="undo-check-in-title">
        @csrf
        <div class="win-title"><span id="undo-check-in-title">{{ __('pms.res.undo_check_in') }}</span></div>
        <div class="p-3" data-remote="undoForm" data-remote-grid="res-grid" aria-live="polite"></div>
        <div class="flex gap-2 px-3 py-2 border-t border-line">
            <button class="btn btn-primary ml-auto" data-modal-submit>{{ __('pms.common.ok') }}</button>
            <button type="button" class="btn" data-modal-close data-hotkey="escape">{{ __('pms.common.close') }}</button>
        </div>
    </form>
</div>
{{-- Rezervasyon iptali: neden zorunlu --}}
<div id="cancel-dialog" data-modal hidden class="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4">
    <form method="POST" id="cancel-form" class="win w-[32rem] max-w-full" role="dialog" aria-modal="true" aria-labelledby="cancel-title">
        @csrf
        <div class="win-title"><span id="cancel-title">{{ __('pms.res.cancel_title') }}</span></div>
        <div class="p-3 flex flex-col gap-2">
            <label><span class="field-label">{{ __('pms.res.cancel_reason') }} *</span>
                <select name="reason_code_id" class="input" required data-autofocus><option value=""></option>
                    @foreach ($cancelReasons as $cr)<option value="{{ $cr->id }}">{{ $cr->code }} {{ $cr->name }}</option>@endforeach</select></label>
            <p class="text-[12px] text-muted">{{ __('pms.res.cancel_hint') }}</p>
            <div data-remote="penalty" data-remote-grid="res-grid" aria-live="polite"></div>
        </div>
        <div class="flex gap-2 px-3 py-2 border-t border-line">
            <button class="btn btn-primary ml-auto">{{ __('pms.res.cancel') }}</button>
            <button type="button" class="btn" data-modal-close data-hotkey="escape">{{ __('pms.common.close') }}</button>
        </div>
    </form>
</div>
@endif
@endsection
