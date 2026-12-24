@extends('layouts.app')
@section('title', __('pms.global.title'))
@section('content')
{{-- Fidelio Global Settings: Generic, Billing, Accounts Receivable, Night Audit, Profile --}}
@php
    $countryName = app()->getLocale() === 'tr' ? 'name_tr' : 'name_en';
    $fields = \App\Support\GlobalSettings::GROUPS[$tab];
@endphp
<form method="POST" action="{{ route('setup.global.update', $tab) }}" class="win flex-1" data-global-settings="{{ $tab }}">
    @csrf
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.global.title') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-3">
            @if ($errors->any())<div class="flash flash-error" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
            <div class="flex items-end gap-0.5 border-b border-line" role="tablist">
                @foreach (\App\Http\Controllers\Setup\GlobalSettingsController::TABS as $t)
                    <a href="{{ route('setup.global', ['tab' => $t]) }}" role="tab" aria-selected="{{ $tab === $t ? 'true' : 'false' }}"
                       @class(['px-3 h-8 -mb-px inline-flex items-center border rounded-t text-[13px]', 'bg-surface border-line border-b-surface font-semibold' => $tab === $t, 'border-transparent text-muted' => $tab !== $t])>{{ __('pms.global.tabs.'.$t) }}</a>
                @endforeach
            </div>
            <p class="text-[12px] text-muted max-w-4xl">{{ __('pms.global.hints.'.$tab) }}</p>

            <div class="grid gap-x-6 gap-y-2 md:grid-cols-2 max-w-5xl items-center">
                @if ($tab === 'generic')
                    @foreach (\App\Support\GlobalSettings::PROPERTY_FIELDS as $f => $type)
                        <label class="contents"><span class="text-[13px]">{{ __('pms.global.f.'.$f) }}</span>
                            @if ($type === 'country')
                                <select name="{{ $f }}" class="input">@foreach ($countries as $c)<option value="{{ $c->code }}" @selected(old($f, $property->{$f}) === $c->code)>{{ $c->{$countryName} }}</option>@endforeach</select>
                            @else
                                <input name="{{ $f }}" value="{{ old($f, $property->{$f}) }}" maxlength="{{ explode(':', $type)[1] }}" class="input">
                            @endif
                        </label>
                    @endforeach
                @endif
                @foreach ($fields as $f => [$type])
                    @php [$kind, $arg] = array_pad(explode(':', $type, 2), 2, null); $val = old($f, $values[$f]); @endphp
                    @if ($kind === 'bool')
                        <label class="flex items-center gap-2 md:col-span-2 text-[13px]"><input type="checkbox" name="{{ $f }}" value="1" @checked($val)> {{ __('pms.global.f.'.$f) }}</label>
                    @else
                        <label class="contents"><span class="text-[13px]">{{ __('pms.global.f.'.$f) }}</span>
                            @switch($kind)
                                @case('select')
                                    <select name="{{ $f }}" class="input">@foreach (explode('|', $arg) as $o)<option value="{{ $o }}" @selected((string) $val === $o)>{{ __('pms.global.o.'.$f.'.'.$o) }}</option>@endforeach</select>
                                    @break
                                @case('code')
                                    @include('setup._code-select', ['name' => $f, 'list' => $codes[$f] ?? [], 'val' => $val, 'none' => __('pms.common.none')])
                                    @break
                                @case('country')
                                    <select name="{{ $f }}" class="input"><option value=""></option>@foreach ($countries as $c)<option value="{{ $c->code }}" @selected($val === $c->code)>{{ $c->{$countryName} }}</option>@endforeach</select>
                                    @break
                                @case('lang')
                                    <select name="{{ $f }}" class="input">@foreach (\App\Support\GlobalSettings::LANGUAGES as $code => $label)<option value="{{ $code }}" @selected($val === $code)>{{ $label }}</option>@endforeach</select>
                                    @break
                                @case('locale')
                                    <select name="{{ $f }}" class="input">@foreach (config('app.locales') as $code => $label)<option value="{{ $code }}" @selected(($val ?? config('app.locale')) === $code)>{{ $label }}</option>@endforeach</select>
                                    @break
                                @case('money')
                                    <input name="{{ $f }}" value="{{ number_format((float) $val, 2, ',', '') }}" inputmode="decimal" class="input w-40 text-right">
                                    @break
                                @case('int')
                                    <input name="{{ $f }}" value="{{ $val }}" inputmode="numeric" class="input w-28 text-right">
                                    @break
                                @default
                                    <input name="{{ $f }}" value="{{ $val }}" maxlength="{{ $arg }}" class="input">
                            @endswitch
                        </label>
                    @endif
                @endforeach
            </div>
        </div>
    </div>
    <div class="flex gap-2 px-3 py-2 border-t border-line">
        <button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
    </div>
</form>
@endsection
