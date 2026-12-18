{{-- Ayarlar → Doluluğa göre fiyat (Suite8 occupancy based rates, parti 6) --}}
@extends('setup.catalog.layout', ['title' => __('pms.occrate.title'), 'subtitle' => __('pms.occrate.subtitle')])
@section('catalog')
@php
    $num = fn ($v) => $v === null ? '' : number_format((float) $v, 2, ',', '.');
    $sent = old('_row');
@endphp
@if ($mode === 'off')
    <div class="flash flash-error max-w-6xl" data-occupancy-off>{{ __('pms.occrate.mode_off') }}</div>
@endif
<table class="grid-table max-w-6xl" data-catalog="occupancy-rates">
    <thead><tr><th class="w-36">{{ __('pms.occrate.rate_code') }}</th><th class="w-36">{{ __('pms.occrate.room_type') }}</th><th class="w-32">{{ __('pms.occrate.basis') }}</th>
        <th class="w-24 text-right">{{ __('pms.occrate.threshold') }}</th><th class="w-40">{{ __('pms.occrate.action') }}</th><th class="w-28 text-right">{{ __('pms.occrate.value') }}</th>
        <th class="w-36">{{ __('pms.occrate.target') }}</th><th class="w-16">{{ __('pms.occrate.active') }}</th><th class="w-36"></th></tr></thead>
    <tbody>
    @foreach ($rows as $g)
        @php
            $f = $g ? 'o-'.$g->id : 'o-new';
            $old = fn ($field, $value) => $sent === $f ? old($field) : $value;
        @endphp
        <tr @class(['bg-brand-50/40' => ! $g, 'opacity-60' => $g && ! $g->is_active])>
            <td><input type="hidden" form="{{ $f }}" name="_row" value="{{ $f }}">
                <select form="{{ $f }}" name="rate_code_id" class="input" aria-label="{{ __('pms.occrate.rate_code') }}"><option value=""></option>
                @foreach ($rateCodes as $rc)<option value="{{ $rc->id }}" @selected((int) $old('rate_code_id', $g->rate_code_id ?? null) === (int) $rc->id)>{{ $rc->code }} ({{ $rc->currency_code }})</option>@endforeach</select></td>
            <td><select form="{{ $f }}" name="room_type_id" class="input" aria-label="{{ __('pms.occrate.room_type') }}"><option value="">{{ __('pms.occrate.all_types') }}</option>
                @foreach ($roomTypes as $t)<option value="{{ $t->id }}" @selected((int) $old('room_type_id', $g->room_type_id ?? null) === (int) $t->id)>{{ $t->code }}</option>@endforeach</select></td>
            <td><select form="{{ $f }}" name="basis" class="input" aria-label="{{ __('pms.occrate.basis') }}">
                @foreach (\App\Domain\Rates\Services\OccupancyRateService::BASES as $b)<option value="{{ $b }}" @selected($old('basis', $g->basis ?? 'house') === $b)>{{ __('pms.occrate.bases.'.$b) }}</option>@endforeach</select></td>
            <td><input form="{{ $f }}" name="occupancy_from_pct" value="{{ $old('occupancy_from_pct', $g ? $num($g->occupancy_from_pct) : '') }}" inputmode="decimal" class="input text-right" aria-label="{{ __('pms.occrate.threshold') }}"></td>
            <td><select form="{{ $f }}" name="action" class="input" aria-label="{{ __('pms.occrate.action') }}">
                @foreach (\App\Domain\Rates\Services\OccupancyRateService::ACTIONS as $a)<option value="{{ $a }}" @selected($old('action', $g->action ?? 'percent') === $a)>{{ __('pms.occrate.actions.'.$a) }}</option>@endforeach</select></td>
            <td><input form="{{ $f }}" name="value" value="{{ $old('value', $g ? $num($g->value) : '') }}" inputmode="decimal" class="input text-right" aria-label="{{ __('pms.occrate.value') }}"></td>
            <td><select form="{{ $f }}" name="target_rate_code_id" class="input" aria-label="{{ __('pms.occrate.target') }}"><option value=""></option>
                @foreach ($rateCodes as $rc)<option value="{{ $rc->id }}" @selected((int) $old('target_rate_code_id', $g->target_rate_code_id ?? null) === (int) $rc->id)>{{ $rc->code }} ({{ $rc->currency_code }})</option>@endforeach</select></td>
            <td class="text-center"><input type="checkbox" form="{{ $f }}" name="is_active" value="1" @checked(! $g || $g->is_active) aria-label="{{ __('pms.occrate.active') }}"></td>
            <td class="whitespace-nowrap">
                @if ($g)
                    <form method="POST" action="{{ route('setup.occupancy-rates.update', $g->id) }}" id="{{ $f }}" class="inline">@csrf @method('PUT')<button class="btn !h-7">{{ __('pms.common.ok') }}</button></form>
                    <form method="POST" action="{{ route('setup.occupancy-rates.destroy', $g->id) }}" class="inline" data-confirm="{{ __('pms.occrate.confirm_delete') }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form>
                @else
                    <form method="POST" action="{{ route('setup.occupancy-rates.store') }}" id="{{ $f }}">@csrf<button class="btn btn-primary !h-7">{{ __('pms.common.new') }}</button></form>
                @endif
            </td>
        </tr>
    @endforeach
    </tbody>
</table>
<p class="text-[12.5px] text-muted mt-2 max-w-5xl">{{ __('pms.occrate.hint') }}</p>
@can('permission', 'setup.options')
    <p class="text-[12.5px] mt-1"><a class="underline" href="{{ route('setup.global', ['tab' => 'rates']) }}">{{ __('pms.occrate.mode_link') }}</a></p>
@endcan
@endsection
