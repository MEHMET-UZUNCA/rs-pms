{{-- Ayarlar → Promosyonlar (Suite8 Promotions, SORU-19 / 3b) --}}
@extends('setup.catalog.layout', ['title' => __('pms.promo.title'), 'subtitle' => __('pms.promo.subtitle')])
@section('catalog')
@php
    $date = fn ($v) => $v ? substr((string) $v, 0, 10) : '';
    $num = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
@endphp
<table class="grid-table max-w-7xl" data-catalog="promotions">
    <thead><tr><th class="w-16">{{ __('pms.promo.code') }}</th><th>{{ __('pms.promo.name') }}</th><th class="w-28">{{ __('pms.promo.promo_code') }}</th>
        <th class="w-32">{{ __('pms.promo.type') }}</th><th class="w-20 text-right">{{ __('pms.promo.value') }}</th>
        <th class="w-36">{{ __('pms.promo.stay') }}</th><th class="w-36">{{ __('pms.promo.booking') }}</th>
        <th class="w-16">{{ __('pms.promo.min_nights') }}</th><th class="w-24">{{ __('pms.promo.uses') }}</th><th class="w-40">{{ __('pms.promo.rate_codes') }}</th>
        <th class="w-12">{{ __('pms.promo.active') }}</th><th class="w-32"></th></tr></thead>
    <tbody>
    @foreach ($rows as $g)
        @php($f = $g ? 'p-'.$g->id : 'p-new')
        <tr @class(['bg-brand-50/40' => ! $g, 'opacity-60' => $g && ! $g->is_active]) data-promotion="{{ $g->code ?? '' }}">
            <td><input form="{{ $f }}" name="code" value="{{ $g->code ?? old('code') }}" maxlength="20" class="input uppercase" required aria-label="{{ __('pms.promo.code') }}"></td>
            <td><input form="{{ $f }}" name="name" value="{{ $g->name ?? old('name') }}" maxlength="100" class="input" required aria-label="{{ __('pms.promo.name') }}"></td>
            <td><input form="{{ $f }}" name="promo_code" value="{{ $g->promo_code ?? old('promo_code') }}" maxlength="30" class="input" aria-label="{{ __('pms.promo.promo_code') }}"></td>
            <td><select form="{{ $f }}" name="rule_type" class="input" aria-label="{{ __('pms.promo.type') }}">
                @foreach ($types as $t)<option value="{{ $t }}" @selected(($g->rule_type ?? 'percent') === $t)>{{ __('pms.promo.types.'.$t) }}</option>@endforeach</select></td>
            <td><input form="{{ $f }}" name="value" value="{{ $g ? $num($g->value) : old('value') }}" inputmode="decimal" class="input text-right" required aria-label="{{ __('pms.promo.value') }}"></td>
            <td><input type="date" form="{{ $f }}" name="stay_from" value="{{ $date($g->stay_from ?? null) }}" class="input" aria-label="{{ __('pms.promo.stay') }}">
                <input type="date" form="{{ $f }}" name="stay_to" value="{{ $date($g->stay_to ?? null) }}" class="input mt-1" aria-label="{{ __('pms.promo.stay') }}"></td>
            <td><input type="date" form="{{ $f }}" name="booking_from" value="{{ $date($g->booking_from ?? null) }}" class="input" aria-label="{{ __('pms.promo.booking') }}">
                <input type="date" form="{{ $f }}" name="booking_to" value="{{ $date($g->booking_to ?? null) }}" class="input mt-1" aria-label="{{ __('pms.promo.booking') }}"></td>
            <td><input form="{{ $f }}" name="min_nights" value="{{ $g->min_nights ?? '' }}" inputmode="numeric" class="input text-right" aria-label="{{ __('pms.promo.min_nights') }}"></td>
            <td><input form="{{ $f }}" name="max_uses" value="{{ $g->max_uses ?? '' }}" inputmode="numeric" class="input text-right" aria-label="{{ __('pms.promo.max_uses') }}">
                @if ($g)<span class="text-[12px] text-muted">{{ __('pms.promo.used', ['n' => $g->times_used]) }}</span>@endif</td>
            <td><select form="{{ $f }}" name="rate_codes[]" multiple size="3" class="input !h-auto" aria-label="{{ __('pms.promo.rate_codes') }}" title="{{ __('pms.promo.rate_codes_hint') }}">
                @foreach ($rateCodes as $rc)<option value="{{ $rc->id }}" @selected($g && in_array((int) $rc->id, $links[$g->id] ?? [], true))>{{ $rc->code }}</option>@endforeach</select></td>
            <td class="text-center"><input type="checkbox" form="{{ $f }}" name="is_active" value="1" @checked(! $g || $g->is_active) aria-label="{{ __('pms.promo.active') }}"></td>
            <td class="whitespace-nowrap">
                @if ($g)
                    <form method="POST" action="{{ route('setup.promotions.update', $g->id) }}" id="{{ $f }}" class="inline">@csrf @method('PUT')<button class="btn !h-7">{{ __('pms.common.ok') }}</button></form>
                    <form method="POST" action="{{ route('setup.promotions.destroy', $g->id) }}" class="inline" data-confirm="{{ __('pms.promo.confirm_delete') }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form>
                @else
                    <form method="POST" action="{{ route('setup.promotions.store') }}" id="{{ $f }}">@csrf<button class="btn btn-primary !h-7">{{ __('pms.common.new') }}</button></form>
                @endif
            </td>
        </tr>
    @endforeach
    </tbody>
</table>
<p class="text-[12.5px] text-muted mt-2 max-w-5xl">{{ __('pms.promo.hint') }}</p>
@endsection
