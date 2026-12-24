{{-- Ayarlar → Gün tipleri ve takvimi (Suite8 Day Types / Day Types Calendar, SORU-19/3a) --}}
@extends('setup.catalog.layout', ['title' => __('pms.daytype.title'), 'subtitle' => __('pms.daytype.subtitle')])
@section('catalog')
@php
    $wd = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    $checked = array_map('intval', old('days', range(0, 6)));
@endphp
@unless (\App\Domain\Reservations\Support\ReservationOptions::get(app(\App\Domain\Core\Models\Property::class)->id)['day_type_rates'])
    {{-- Suite8 Rates → Calculate day type rates kapalı: takvim düzenlenir ama fiyata uygulanmaz --}}
    <div class="flash flash-warn max-w-4xl mb-2" role="status" data-day-types-off>{{ __('pms.daytype.not_applied') }}
        @if (\App\Support\RouteAccess::allows('setup.options.reservation'))<a class="underline" href="{{ route('setup.options.reservation', ['tab' => 'rates']) }}#day_type_rates">{{ __('pms.daytype.not_applied_link') }}</a>@endif</div>
@endunless
<table class="grid-table max-w-4xl" data-catalog="day-types">
    <thead><tr><th class="w-28">{{ __('pms.common.code') }}</th><th class="w-64">{{ __('pms.common.name') }}</th><th class="w-20">{{ __('pms.catalog.color') }}</th>
        <th class="w-24 text-right">{{ __('pms.daytype.calendar_days') }}</th><th class="w-24 text-right">{{ __('pms.catalog.rate_rows') }}</th><th class="w-36"></th></tr></thead>
    <tbody>
    @foreach ($types as $t)
        @php $f = $t ? 'dt-'.$t->id : 'dt-new'; @endphp
        <tr @class(['bg-brand-50/40' => ! $t])>
            <td><input form="{{ $f }}" name="code" value="{{ $t?->code ?? old('code') }}" maxlength="10" class="input uppercase" aria-label="{{ __('pms.common.code') }}"></td>
            <td><input form="{{ $f }}" name="name" value="{{ $t?->name ?? old('name') }}" maxlength="100" class="input" aria-label="{{ __('pms.common.name') }}"></td>
            <td><input form="{{ $f }}" name="color" type="color" value="{{ $t?->color ?: '#f59e0b' }}" class="h-8 w-12 rounded border border-line" aria-label="{{ __('pms.catalog.color') }}"></td>
            <td class="text-right">{{ $t ? ($days[$t->id] ?? 0) : '' }}</td>
            <td class="text-right">{{ $t ? ($rates[$t->id] ?? 0) : '' }}</td>
            <td class="whitespace-nowrap">@include('setup.catalog._row-actions', ['row' => $t, 'form' => $f, 'save' => $t ? route('setup.day-types.update', $t->id) : route('setup.day-types.store'), 'delete' => $t ? route('setup.day-types.destroy', $t->id) : null])</td>
        </tr>
    @endforeach
    </tbody>
</table>
<p class="text-[12.5px] text-muted mt-2 max-w-4xl">{{ __('pms.daytype.hint') }}</p>

<form method="POST" action="{{ route('setup.day-types.calendar') }}" class="flex flex-wrap items-end gap-3 mt-4 p-2 border border-line rounded max-w-5xl" data-day-calendar-form>@csrf
    <b class="w-full">{{ __('pms.daytype.assign') }}</b>
    <div><label class="field-label" for="dt-from">{{ __('pms.ooo.from') }}</label><input id="dt-from" name="date_from" value="{{ old('date_from') }}" class="input w-28" autocomplete="off" data-day-from></div>
    <div><label class="field-label" for="dt-to">{{ __('pms.ooo.to') }}</label><input id="dt-to" name="date_to" value="{{ old('date_to') }}" class="input w-28" autocomplete="off" data-day-to></div>
    <div><span class="field-label">{{ __('pms.rates.valid_days') }}</span>
        <div class="flex gap-2 h-8 items-center">@foreach ($wd as $i => $d)<label class="flex items-center gap-1"><input type="checkbox" name="days[]" value="{{ $i }}" @checked(in_array($i, $checked, true))> {{ __('pms.rates.days.'.$d) }}</label>@endforeach</div></div>
    <div><label class="field-label" for="dt-type">{{ __('pms.daytype.type') }}</label>
        <select id="dt-type" name="day_type_id" class="input w-56"><option value="">{{ __('pms.daytype.clear') }}</option>
            @foreach ($byId as $t)<option value="{{ $t->id }}" @selected((string) old('day_type_id') === (string) $t->id)>{{ $t->code }} {{ $t->name }}</option>@endforeach</select></div>
    <button class="btn btn-primary">{{ __('pms.daytype.apply') }}</button>
    <span class="text-[12px] text-muted w-full">{{ __('pms.daytype.pick_hint') }}</span>
</form>

<div class="flex items-center gap-2 mt-4">
    <a href="{{ route('setup.day-types.index', ['year' => $year - 1]) }}" class="btn !h-7" aria-label="{{ __('pms.daytype.prev_year') }}">‹</a>
    <b class="text-[15px]">{{ $year }}</b>
    <a href="{{ route('setup.day-types.index', ['year' => $year + 1]) }}" class="btn !h-7" aria-label="{{ __('pms.daytype.next_year') }}">›</a>
    <span class="flex flex-wrap gap-2 ml-3 text-[12px]">@foreach ($byId as $t)<span class="inline-flex items-center gap-1"><i class="inline-block w-3 h-3 rounded-sm" style="background: {{ $t->color ?: '#f59e0b' }}"></i>{{ $t->code }}</span>@endforeach</span>
</div>
<div class="grid gap-3 mt-2 grid-cols-[repeat(auto-fill,minmax(14rem,1fr))] max-w-6xl" data-day-calendar>
    @php $start = (int) \App\Support\GlobalSettings::value($currentProperty->id, 'generic', 'first_day_of_week') === 7 ? 6 : 0; $cols = array_merge(array_slice($wd, $start), array_slice($wd, 0, $start)); @endphp   {{-- Suite8 First day of week --}}
    @foreach (range(1, 12) as $m)
        @php $first = \Carbon\CarbonImmutable::create($year, $m, 1); @endphp
        <table class="text-[12px] w-full border border-line">
            <caption class="text-left font-semibold py-0.5">{{ $first->locale(app()->getLocale())->translatedFormat('F') }}</caption>
            <thead><tr>@foreach ($cols as $d)<th class="font-normal text-muted">{{ __('pms.rates.days.'.$d) }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach (array_chunk(array_merge(array_fill(0, ($first->dayOfWeekIso - 1 - $start + 7) % 7, null), range(1, $first->daysInMonth)), 7) as $week)
                <tr>@foreach (array_pad($week, 7, null) as $day)
                    @if ($day)
                        @php $date = $first->setDay($day); $type = $byId[$calendar[$date->toDateString()] ?? 0] ?? null; @endphp
                        <td class="text-center cursor-pointer h-6 border border-line/40" data-date="{{ $date->format('d.m.Y') }}" data-day-type="{{ $type?->code }}"
                            @if ($type) style="background: {{ $type->color ?: '#f59e0b' }}; color: #fff" @endif
                            title="{{ $date->format('d.m.Y') }}{{ $type ? ' — '.$type->code.' '.$type->name : '' }}">{{ $day }}</td>
                    @else<td></td>@endif
                @endforeach</tr>
            @endforeach
            </tbody>
        </table>
    @endforeach
</div>
@endsection
