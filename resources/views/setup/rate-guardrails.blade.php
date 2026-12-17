{{-- Ayarlar → Fiyat sınırları (Kamra rate_guardrail, SORU-19/3d) --}}
@extends('setup.catalog.layout', ['title' => __('pms.guardrail.title'), 'subtitle' => __('pms.guardrail.subtitle')])
@section('catalog')
@php
    $wd = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    $money = fn ($v) => $v === null ? '' : number_format((float) $v, 2, ',', '.');
@endphp
<table class="grid-table max-w-6xl" data-catalog="rate-guardrails">
    <thead><tr><th class="w-44">{{ __('pms.guardrail.rate_code') }}</th><th class="w-44">{{ __('pms.guardrail.room_type') }}</th>
        <th class="w-28 text-right">{{ __('pms.guardrail.floor') }}</th><th class="w-28 text-right">{{ __('pms.guardrail.ceiling') }}</th>
        <th>{{ __('pms.rates.valid_days') }}</th><th class="w-16">{{ __('pms.guardrail.active') }}</th><th class="w-36"></th></tr></thead>
    <tbody>
    @foreach ($rows as $g)
        @php
            $f = $g ? 'g-'.$g->id : 'g-new';
            $mask = (int) ($g->weekdays ?? 127);
        @endphp
        <tr @class(['bg-brand-50/40' => ! $g, 'opacity-60' => $g && ! $g->is_active])>
            <td><select form="{{ $f }}" name="rate_code_id" class="input" aria-label="{{ __('pms.guardrail.rate_code') }}"><option value="">{{ __('pms.guardrail.all_rates', ['currency' => $base]) }}</option>
                @foreach ($rateCodes as $rc)<option value="{{ $rc->id }}" @selected($g && (int) $g->rate_code_id === (int) $rc->id)>{{ $rc->code }} ({{ $rc->currency_code }})</option>@endforeach</select></td>
            <td><select form="{{ $f }}" name="room_type_id" class="input" aria-label="{{ __('pms.guardrail.room_type') }}"><option value="">{{ __('pms.guardrail.all_types') }}</option>
                @foreach ($roomTypes as $t)<option value="{{ $t->id }}" @selected($g && (int) $g->room_type_id === (int) $t->id)>{{ $t->code }}</option>@endforeach</select></td>
            <td><input form="{{ $f }}" name="floor_price" value="{{ $g ? $money($g->floor_price) : old('floor_price') }}" inputmode="decimal" class="input text-right" aria-label="{{ __('pms.guardrail.floor') }}"></td>
            <td><input form="{{ $f }}" name="ceiling_price" value="{{ $g ? $money($g->ceiling_price) : old('ceiling_price') }}" inputmode="decimal" class="input text-right" aria-label="{{ __('pms.guardrail.ceiling') }}"></td>
            <td><div class="flex gap-2 h-8 items-center">@foreach ($wd as $i => $d)<label class="flex items-center gap-1"><input type="checkbox" form="{{ $f }}" name="days[]" value="{{ $i }}" @checked($mask & (1 << $i))> {{ __('pms.rates.days.'.$d) }}</label>@endforeach</div></td>
            <td class="text-center"><input type="checkbox" form="{{ $f }}" name="is_active" value="1" @checked(! $g || $g->is_active) aria-label="{{ __('pms.guardrail.active') }}"></td>
            <td class="whitespace-nowrap">
                @if ($g)
                    <form method="POST" action="{{ route('setup.rate-guardrails.update', $g->id) }}" id="{{ $f }}" class="inline">@csrf @method('PUT')<button class="btn !h-7">{{ __('pms.common.ok') }}</button></form>
                    <form method="POST" action="{{ route('setup.rate-guardrails.destroy', $g->id) }}" class="inline" data-confirm="{{ __('pms.guardrail.confirm_delete') }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form>
                @else
                    <form method="POST" action="{{ route('setup.rate-guardrails.store') }}" id="{{ $f }}">@csrf<button class="btn btn-primary !h-7">{{ __('pms.common.new') }}</button></form>
                @endif
            </td>
        </tr>
    @endforeach
    </tbody>
</table>
<p class="text-[12.5px] text-muted mt-2 max-w-5xl">{{ __('pms.guardrail.hint') }}</p>
@endsection
