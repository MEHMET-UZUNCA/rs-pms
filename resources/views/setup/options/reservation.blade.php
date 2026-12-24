@extends('layouts.app')
@section('title', __('pms.options.title'))
@section('content')
{{-- Fidelio Global Settings → Reservation 1–4, Rates, Policies: sekmeli; her sekme ayrı kaydedilir (öteki sekmelerin değeri değişmez) --}}
@use('App\Domain\Reservations\Support\ReservationOptions')
@php
    $v = fn (string $key) => old($key, $options[$key] ?? null);
    $hint = fn (string $key) => \Illuminate\Support\Facades\Lang::has('pms.options.d.'.$key) ? __('pms.options.d.'.$key) : null;
@endphp
<form method="POST" action="{{ route('setup.options.reservation.update') }}" class="win flex-1" data-reservation-options="{{ $tab }}">
    @csrf @method('PUT')
    <input type="hidden" name="tab" value="{{ $tab }}">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.options.title') }}</span><span class="font-normal text-brand-100 text-[12px] max-sm:hidden">{{ __('pms.options.subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-3 sm:p-4 flex flex-col gap-3">
            @if ($errors->any())<div class="flash flash-error" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
            <nav class="flex items-end gap-0.5 border-b border-line overflow-x-auto whitespace-nowrap" role="tablist" aria-label="{{ __('pms.options.title') }}">
                @foreach (array_keys(ReservationOptions::TABS) as $t)
                    <a href="{{ route('setup.options.reservation', ['tab' => $t]) }}" role="tab" aria-selected="{{ $tab === $t ? 'true' : 'false' }}" data-options-tab="{{ $t }}"
                       data-search="{{ $tabFields[$t] }}"
                       @class(['px-3 h-9 -mb-px inline-flex items-center border rounded-t text-[13px] shrink-0', 'bg-surface border-line border-b-surface font-semibold' => $tab === $t, 'border-transparent text-muted hover:text-ink' => $tab !== $t])>{{ __('pms.options.tabs.'.$t) }}</a>
                @endforeach
            </nav>
            <p class="text-[12.5px] text-muted max-w-4xl">{{ __('pms.options.tab_hints.'.$tab) }}</p>

            <div class="flex flex-col gap-1 max-w-4xl" data-options-fields>
                @foreach (ReservationOptions::TABS[$tab] as $f)
                    @if (str_starts_with($f, 'global:'))
                        @continue
                    @endif
                    @php $type = ReservationOptions::type($f); [$kind, $arg] = array_pad(explode(':', $type, 2), 2, null); @endphp
                    <div class="grid gap-x-4 gap-y-0.5 py-2 border-b border-line/60 sm:grid-cols-[minmax(0,1fr)_16rem] items-start" id="{{ $f }}" data-option="{{ $f }}">
                        @if ($kind === 'bool')
                            <label class="flex items-start gap-2 sm:col-span-2 text-[13.5px]"><input type="hidden" name="{{ $f }}" value="0"><input type="checkbox" name="{{ $f }}" value="1" class="mt-0.5" @checked($v($f))>
                                <span><span class="font-medium">{{ __('pms.options.'.$f) }}</span>@if ($h = $hint($f))<span class="block text-[12px] text-muted">{{ $h }}</span>@endif</span></label>
                        @elseif ($kind === 'meals')
                            <div class="sm:col-span-2"><div class="font-medium text-[13.5px]">{{ __('pms.options.meal_defaults') }}</div>
                                <table class="grid-table mt-1 max-w-lg">
                                    <thead><tr><th></th>@foreach (['breakfast', 'lunch', 'dinner'] as $meal)<th class="text-center">{{ __('pms.options.meals.'.$meal) }}</th>@endforeach</tr></thead>
                                    <tbody>
                                    @foreach (['meals_first_day', 'meals_departure_day', 'meals_day_use'] as $group)
                                        <tr><td>{{ __('pms.options.'.$group) }}</td>
                                            @foreach (['breakfast', 'lunch', 'dinner'] as $meal)
                                                <td class="text-center"><input type="checkbox" name="{{ $group }}[{{ $meal }}]" value="1" @checked(old("{$group}.{$meal}", $options[$group][$meal] ?? false)) aria-label="{{ __('pms.options.'.$group) }} {{ __('pms.options.meals.'.$meal) }}"></td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                                <p class="text-[12px] text-muted mt-1">{{ __('pms.options.meal_hint') }}</p></div>
                        @else
                            <label class="text-[13.5px] font-medium sm:pt-1.5" for="f-{{ $f }}">{{ __('pms.options.'.$f) }}@if ($h = $hint($f))<span class="block text-[12px] font-normal text-muted">{{ $h }}</span>@endif</label>
                            @switch($kind)
                                @case('time')
                                    <input id="f-{{ $f }}" name="{{ $f }}" type="time" value="{{ $v($f) }}" class="input w-32" required>
                                    @break
                                @case('status')
                                    <select id="f-{{ $f }}" name="{{ $f }}" class="input">@foreach (ReservationOptions::ROOM_STATUSES as $o)<option value="{{ $o }}" @selected($v($f) === $o)>{{ __('pms.options.status.'.$o) }}</option>@endforeach</select>
                                    @break
                                @case('select')
                                    <select id="f-{{ $f }}" name="{{ $f }}" class="input">@foreach (explode('|', $arg) as $o)<option value="{{ $o }}" @selected($v($f) === $o)>{{ $f === 'web_status' ? __('pms.res.statuses.'.$o) : __('pms.options.o.'.$f.'.'.$o) }}</option>@endforeach</select>
                                    @break
                                @case('code')
                                    <select id="f-{{ $f }}" name="{{ $f }}" class="input"><option value="">—</option>@foreach ($codes[$arg] ?? [] as $c)<option value="{{ $c->code }}" @selected($v($f) === $c->code)>{{ $c->code }} {{ $c->name }}</option>@endforeach</select>
                                    @break
                                @case('payment_code')
                                    <select id="f-{{ $f }}" name="{{ $f }}" class="input">@foreach ($paymentCodes as $c)<option value="{{ $c->code }}" @selected($v($f) === $c->code)>{{ $c->code }} {{ $c->name }}</option>@endforeach</select>
                                    @break
                                @case('block_format')
                                    <div><input id="f-{{ $f }}" name="{{ $f }}" value="{{ $v($f) }}" maxlength="20" class="input w-40 uppercase font-mono" required>
                                        <span class="block text-[12px] text-muted">{{ __('pms.options.block_code_example', ['code' => ReservationOptions::blockCode((string) $v($f), 'BBC', __('pms.common.name'), null, \Carbon\CarbonImmutable::parse('2027-07-17'))]) }}</span></div>
                                    @break
                                @default
                                    <input id="f-{{ $f }}" name="{{ $f }}" value="{{ $v($f) }}" class="input">
                            @endswitch
                        @endif
                    </div>
                @endforeach

                {{-- Genel ayarlar grupları (kur, politikalar): aynı değer Ayarlar → Genel ayarlar'da da görünür --}}
                @foreach ($globals as $group => $list)
                    @foreach ($list as $f)
                        @php [$type] = \App\Support\GlobalSettings::GROUPS[$group][$f]; [$kind, $arg] = array_pad(explode(':', $type, 2), 2, null); $val = old($f, $globalValues[$group][$f] ?? null); @endphp
                        <div class="grid gap-x-4 gap-y-0.5 py-2 border-b border-line/60 sm:grid-cols-[minmax(0,1fr)_16rem] items-start" id="{{ $f }}" data-global-option="{{ $group }}.{{ $f }}"
                            @if ($when = ReservationOptions::SHOW_WHEN[$f] ?? null) data-show-when="{{ $when[0] }}" data-show-values="{{ implode(' ', $when[1]) }}" @endif>
                            @if ($kind === 'bool')
                                <label class="flex items-start gap-2 sm:col-span-2 text-[13.5px]"><input type="hidden" name="{{ $f }}" value="0"><input type="checkbox" name="{{ $f }}" value="1" class="mt-0.5" @checked($val)>
                                    <span class="font-medium">{{ __('pms.global.f.'.$f) }}</span></label>
                            @else
                                <label class="text-[13.5px] font-medium sm:pt-1.5" for="f-{{ $f }}">{{ __('pms.global.f.'.$f) }}</label>
                                @switch($kind)
                                    @case('select')
                                        <select id="f-{{ $f }}" name="{{ $f }}" class="input">@foreach (explode('|', $arg) as $o)<option value="{{ $o }}" @selected((string) $val === $o)>{{ __('pms.global.o.'.$f.'.'.$o) }}</option>@endforeach</select>
                                        @break
                                    @case('code')
                                        <select id="f-{{ $f }}" name="{{ $f }}" class="input"><option value="">{{ __('pms.common.none') }}</option>@foreach ($codes[$arg] ?? [] as $c)<option value="{{ $c->code }}" @selected((string) $val === (string) $c->code)>{{ $c->code }} {{ $c->name }}</option>@endforeach</select>
                                        @break
                                    @case('money')
                                        <input id="f-{{ $f }}" name="{{ $f }}" value="{{ number_format((float) $val, 2, ',', '') }}" inputmode="decimal" class="input w-40 text-right">
                                        @break
                                    @case('int')
                                        <input id="f-{{ $f }}" name="{{ $f }}" value="{{ $val }}" inputmode="numeric" class="input w-28 text-right">
                                        @break
                                    @default
                                        <input id="f-{{ $f }}" name="{{ $f }}" value="{{ $val }}" maxlength="{{ $arg }}" class="input">
                                @endswitch
                            @endif
                        </div>
                    @endforeach
                @endforeach
                @if (ReservationOptions::TABS[$tab] === array_filter(ReservationOptions::TABS[$tab], fn ($f) => str_starts_with($f, 'global:')) && ! $globals)
                    <p class="text-[13px] text-muted py-2" data-options-pending>{{ __('pms.options.pending') }}</p>
                @endif
            </div>
        </div>
    </div>
    <div class="flex items-center gap-2 px-3 py-2 border-t border-line">
        <span class="text-[12px] text-muted max-sm:hidden">{{ __('pms.options.save_hint') }}</span>
        <button class="btn btn-primary ml-auto" data-hotkey="f10 ctrl+enter">{{ __('pms.common.ok') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
        <a href="{{ route('home') }}" class="btn" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</form>
@endsection
