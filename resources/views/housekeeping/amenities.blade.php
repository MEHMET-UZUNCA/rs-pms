@extends('layouts.app')
@section('title', __('pms.amenity_list.title'))
@section('content')
@php $t = __('pms.amenity_list'); @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ $t['title'] }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.common.business_date') }} {{ $businessDate->format('d.m.Y') }}</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <div><label class="field-label" for="tarih">{{ __('pms.common.date') }}</label><input id="tarih" name="date" value="{{ $date->format('d.m.Y') }}" class="input w-32" autocomplete="off" data-date></div>
        <div><label class="field-label" for="bolum">{{ $t['department'] }}</label>
            <select id="bolum" name="department" class="input w-48"><option value="">{{ $t['all'] }}</option>
                @foreach (\App\Http\Controllers\Housekeeping\AmenityDeliveryController::DEPARTMENTS as $d)<option value="{{ $d }}" @selected($department === $d)>{{ __('pms.codes.values.'.$d) }}</option>@endforeach
            </select></div>
        <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
    </form>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table" data-amenity-list>
            <thead><tr><th>{{ __('pms.lf.room') }}</th><th>{{ $t['guest'] }}</th><th>{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th><th class="text-right">{{ $t['quantity'] }}</th>
                <th>{{ $t['cycle'] }}</th><th>{{ $t['department'] }}</th><th>{{ $t['status'] }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr data-amenity="{{ $r->id }}">
                    <td class="font-semibold">{{ $r->room ?? '—' }}</td><td>{{ $guests[$r->reservation_id] ?? '' }}</td><td>{{ $r->code }}</td><td>{{ $r->name }}</td>
                    <td class="text-right">{{ $r->quantity }}</td><td>{{ $t['cycles'][$r->cycle] ?? $r->cycle }}</td><td>{{ $r->department ? __('pms.codes.values.'.$r->department) : '' }}</td>
                    <td @class(['font-semibold', 'text-ok' => $r->status === 'delivered'])>{{ $t['statuses'][$r->status] ?? $r->status }}</td>
                    <td>@if ($r->cycle === 'daily' && $date->gt($businessDate)) {{-- ileri gün: teslim o gün işaretlenir --}}
                        @elseif ($r->status === 'pending')
                            <form method="POST" action="{{ route('amenities.update', $r->id) }}">@csrf<input type="hidden" name="date" value="{{ $date->toDateString() }}"><input type="hidden" name="status" value="delivered"><button class="btn !h-7">{{ $t['deliver'] }}</button></form>
                        @elseif ($r->status === 'delivered')
                            <form method="POST" action="{{ route('amenities.update', $r->id) }}">@csrf<input type="hidden" name="date" value="{{ $date->toDateString() }}"><input type="hidden" name="status" value="pending"><button class="btn !h-7">{{ $t['undo'] }}</button></form>
                        @endif</td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-center text-muted py-6">{{ __('pms.common.no_records') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
