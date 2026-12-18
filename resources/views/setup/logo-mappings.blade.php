@extends('setup.catalog.layout', ['title' => __('pms.logo.mappings_title'), 'subtitle' => __('pms.logo.subtitle')])
@section('catalog')
<p class="text-[12.5px] text-muted mb-2">{{ __('pms.logo.mappings_hint') }}</p>
<section class="win !min-h-fit mb-3" data-logo-missing>
    <div class="px-3 py-1.5 border-b border-line font-semibold">{{ __('pms.logo.missing_title') }} ({{ $missing->count() }})</div>
    @if ($missing->isEmpty())
        <p class="px-3 py-2 text-[13px] text-muted">{{ __('pms.logo.missing_none') }}</p>
    @else
        <ul class="px-3 py-2 text-[13px] grid sm:grid-cols-2 lg:grid-cols-3 gap-x-4">
            @foreach ($missing as $m)
                <li data-missing="{{ $m->type }}:{{ $m->key }}" @class(['font-semibold text-danger' => $m->used])>{{ __('pms.logo.types.'.$m->type) }} {{ $m->code }} {{ $m->name }}@if ($m->used) <span class="text-[11px]" title="{{ __('pms.logo.used') }}">●</span>@endif</li>
            @endforeach
        </ul>
    @endif
</section>
<form method="POST" action="{{ route('setup.logo.save') }}">@csrf
    @foreach ($groups as $type => $rows)
        <section class="win !min-h-fit mb-3">
            <div class="px-3 py-1.5 border-b border-line font-semibold">{{ __('pms.logo.types.'.$type) }}</div>
            <table class="grid-table" data-logo-mappings="{{ $type }}">
                <thead><tr><th class="w-28">{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th><th class="w-48">{{ __('pms.logo.account') }}</th><th class="w-40">{{ __('pms.logo.cost_center') }}</th></tr></thead>
                <tbody>
                @foreach ($rows as $r)
                    @php $field = 'map['.$type.']['.$r->key.']'; @endphp
                    <tr @class(['is-inactive' => ! $r->used])>
                        <td class="font-semibold">{{ $r->code }}</td>
                        <td>{{ $r->name }}@if ($r->fallback && ! $r->account) <span class="text-[11px] text-muted">({{ __('pms.logo.fallback', ['code' => $r->fallback]) }})</span>@endif</td>
                        <td><input name="{{ $field }}[account]" value="{{ old('map.'.$type.'.'.$r->key.'.account', $r->account) }}" maxlength="30" class="input !h-7 w-full" aria-label="{{ __('pms.logo.account') }} {{ $r->code }}"></td>
                        <td><input name="{{ $field }}[cost_center]" value="{{ old('map.'.$type.'.'.$r->key.'.cost_center', $r->cost_center) }}" maxlength="30" class="input !h-7 w-full" aria-label="{{ __('pms.logo.cost_center') }} {{ $r->code }}"></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </section>
    @endforeach
    <button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd">F10</span></button>
</form>
@endsection
