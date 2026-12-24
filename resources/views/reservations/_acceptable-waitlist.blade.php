{{-- Suite8 "Display acceptable reservations automatically": iptalden sonra kabul edilebilen bekleme listesi kayıtları (AcceptableWaitlist) --}}
@php $canEdit = Gate::allows('permission', 'reservations.edit'); @endphp
<div class="flash flash-warn" role="status" data-acceptable-waitlist>
    @if ($wait['exact'])
        <b>{{ __('pms.waitlist.acceptable_title') }}</b>
        <table class="grid-table mt-1 max-w-4xl"><thead><tr><th>{{ __('pms.waitlist.priority') }}</th><th>{{ __('pms.res.guest') }}</th><th>{{ __('pms.res.room_type') }}</th>
            <th>{{ __('pms.res.arrival') }}</th><th>{{ __('pms.res.departure') }}</th><th class="text-right" title="{{ __('pms.waitlist.free_hint') }}">{{ __('pms.waitlist.free') }}</th><th></th></tr></thead><tbody>
            @foreach ($wait['exact'] as $w)
                <tr data-acceptable="{{ $w['id'] }}"><td>{{ $w['priority'] ?? '—' }}</td>
                    <td>@if ($canEdit)<a class="text-brand-600 hover:underline font-semibold" href="{{ route('reservations.edit', $w['id']) }}">{{ $w['name'] }}</a>@else{{ $w['name'] }}@endif <span class="text-muted text-[11px]">{{ $w['no'] }}</span></td>
                    <td>{{ $w['room_type'] }}</td><td>{{ $w['arrival'] }}</td><td>{{ $w['departure'] }}</td><td class="text-right tabular-nums">{{ $w['free'] }}</td>
                    <td>@if ($canEdit)<form method="POST" action="{{ route('reservations.confirm-waitlist', $w['id']) }}" data-confirm="{{ __('pms.res.waitlist_confirm_q') }}">@csrf<button class="btn !h-7">{{ __('pms.waitlist.confirm') }}</button></form>@endif</td></tr>
            @endforeach
        </tbody></table>
    @endif
    @if ($wait['others'] > 0)
        <div>{{ __($wait['exact'] ? 'pms.waitlist.acceptable_more' : 'pms.waitlist.acceptable_msg', ['count' => $wait['others']]) }}
            <a class="underline font-semibold" href="{{ route('waitlist.index', ['from' => $wait['from'], 'to' => $wait['to']]) }}">{{ __('pms.waitlist.acceptable_open') }}</a></div>
    @endif
</div>
