@extends('setup.catalog.layout', ['title' => __('pms.rr.title'), 'subtitle' => __('pms.rr.subtitle')])
@section('catalog')
@php
    $short = function ($r) {
        if (! $r) { return ''; }
        $parts = [];
        if ($r->is_closed) { $parts[] = 'X'; }
        if ($r->closed_to_arrival) { $parts[] = 'CTA'; }
        if ($r->closed_to_departure) { $parts[] = 'CTD'; }
        if ($r->min_los || $r->max_los) { $parts[] = ($r->min_los ?: '').'-'.($r->max_los ?: ''); }
        if ($r->min_advance_days || $r->max_advance_days) { $parts[] = 'A'.($r->min_advance_days ?: '').'-'.($r->max_advance_days ?: ''); }
        return implode(' ', $parts);
    };
    $title = fn ($r) => $r ? collect([
        $r->is_closed ? __('pms.rr.is_closed') : null, $r->closed_to_arrival ? __('pms.rr.closed_to_arrival') : null, $r->closed_to_departure ? __('pms.rr.closed_to_departure') : null,
        $r->min_los ? __('pms.rr.min_los').': '.$r->min_los : null, $r->max_los ? __('pms.rr.max_los').': '.$r->max_los : null,
        $r->min_advance_days ? __('pms.rr.min_advance_days').': '.$r->min_advance_days : null, $r->max_advance_days ? __('pms.rr.max_advance_days').': '.$r->max_advance_days : null,
    ])->filter()->implode(' · ') : '';
    $weekdayNames = __('pms.rr.weekday_names');
@endphp
<div class="grid gap-3">
    <form method="GET" action="{{ route('setup.rate-restrictions.index') }}" class="win !min-h-fit p-2 flex flex-wrap items-end gap-2">
        <label class="flex flex-col"><span class="field-label">{{ __('pms.rr.start') }}</span><input name="date" value="{{ $start->format('d.m.Y') }}" class="input w-28" autocomplete="off"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.rr.days') }}</span>
            <select name="days" class="input w-20">@foreach (\App\Http\Controllers\Setup\RateRestrictionController::SPANS as $s)<option value="{{ $s }}" @selected($s === $span)>{{ $s }}</option>@endforeach</select></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.rr.rate_code') }}</span>
            <select name="rate_code" class="input w-56"><option value="">{{ __('pms.rr.all_rates') }}</option>@foreach ($rateCodes as $rc)<option value="{{ $rc->id }}" @selected($rc->id === $rateCodeId)>{{ $rc->code }} {{ $rc->name }}</option>@endforeach</select></label>
        <button class="btn">{{ __('pms.rr.show') }}</button>
    </form>

    <section class="win !min-h-fit overflow-auto">
        <table class="grid-table text-[12px]" data-rate-restrictions>
            <thead><tr><th class="sticky left-0 bg-surface">{{ __('pms.rr.room_type') }}</th>
                @foreach ($days as $d)<th @class(['text-center px-1', 'bg-brand-50' => $d->isWeekend()])>{{ $d->format('d.m') }}<div class="text-muted font-normal">{{ $weekdayNames[$d->isoWeekday() - 1] ?? '' }}</div></th>@endforeach</tr></thead>
            <tbody>
            @foreach (collect([(object) ['id' => 0, 'code' => __('pms.rr.all_types'), 'name' => '']])->concat($types) as $t)
                <tr><td class="sticky left-0 bg-surface whitespace-nowrap font-semibold">{{ $t->code }}</td>
                    @foreach ($days as $d)
                        @php $r = $rows[$t->id][$d->toDateString()] ?? null; @endphp
                        <td @class(['text-center px-1 whitespace-nowrap', 'bg-danger/10 text-danger font-semibold' => $r?->is_closed]) title="{{ $title($r) }}" @if ($r) data-restriction="{{ $t->id }}:{{ $d->toDateString() }}" @endif>{{ $short($r) }}</td>
                    @endforeach</tr>
            @endforeach
            </tbody>
        </table>
        <p class="p-2 text-[12px] text-muted">{{ __('pms.rr.legend') }}</p>
    </section>

    <form method="POST" action="{{ route('setup.rate-restrictions.apply') }}" class="win !min-h-fit p-3 grid grid-cols-[11rem_1fr] gap-x-2 gap-y-1.5 items-center max-w-4xl">
        @csrf
        <b class="col-span-2">{{ __('pms.rr.bulk') }}</b>
        <label for="rr-from">{{ __('pms.rr.from') }} – {{ __('pms.rr.to') }} *</label>
        <div class="flex gap-2"><input id="rr-from" name="from" value="{{ old('from', $start->format('d.m.Y')) }}" class="input w-28" required autocomplete="off">
            <input name="to" value="{{ old('to', $start->addDays(6)->format('d.m.Y')) }}" class="input w-28" required autocomplete="off" aria-label="{{ __('pms.rr.to') }}"></div>
        <span>{{ __('pms.rr.weekdays') }} *</span>
        <div class="flex flex-wrap gap-3">@foreach (range(1, 7) as $w)<label class="flex items-center gap-1"><input type="checkbox" name="weekdays[]" value="{{ $w }}" @checked(in_array($w, array_map('intval', old('weekdays', range(1, 7))), true))> {{ $weekdayNames[$w - 1] ?? $w }}</label>@endforeach</div>
        <label for="rr-rate">{{ __('pms.rr.rate_code') }}</label>
        <select id="rr-rate" name="rate_code_id" class="input w-64"><option value="">{{ __('pms.rr.all_rates') }}</option>@foreach ($rateCodes as $rc)<option value="{{ $rc->id }}" @selected((int) old('rate_code_id', $rateCodeId) === $rc->id)>{{ $rc->code }} {{ $rc->name }}</option>@endforeach</select>
        <label for="rr-type">{{ __('pms.rr.room_type') }}</label>
        <select id="rr-type" name="room_type_id" class="input w-64"><option value="">{{ __('pms.rr.all_types') }}</option>@foreach ($types as $t)<option value="{{ $t->id }}" @selected((int) old('room_type_id') === $t->id)>{{ $t->code }} {{ $t->name }}</option>@endforeach</select>
        <span>{{ __('pms.rr.flags') }}</span>
        <div class="flex flex-wrap gap-4">@foreach (\App\Domain\Rates\Services\RateRestrictionService::FLAGS as $f)<label class="flex items-center gap-1"><input type="checkbox" name="{{ $f }}" value="1" @checked(old($f))> {{ __('pms.rr.'.$f) }}</label>@endforeach</div>
        @foreach (\App\Domain\Rates\Services\RateRestrictionService::NUMBERS as $f)
            <label for="rr-{{ $f }}">{{ __('pms.rr.'.$f) }}</label><input id="rr-{{ $f }}" name="{{ $f }}" value="{{ old($f) }}" inputmode="numeric" class="input w-20 text-right">
        @endforeach
        <span></span>
        <div class="flex gap-2"><button name="action" value="apply" class="btn btn-primary" data-hotkey="f10">{{ __('pms.rr.apply') }} <span class="kbd">F10</span></button>
            <button name="action" value="clear" class="btn" data-confirm="{{ __('pms.rr.clear_confirm') }}">{{ __('pms.rr.clear') }}</button></div>
        <p class="col-span-2 text-[12.5px] text-muted">{{ __('pms.rr.hint') }}</p>
    </form>
</div>
@endsection
