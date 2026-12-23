@extends('setup.catalog.layout', ['title' => __('pms.api_clients.title'), 'subtitle' => __('pms.api_clients.subtitle')])
@section('catalog')
@php
    use App\Domain\Core\Services\ApiClientService as Api;
    $at = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d.m.Y H:i') : null;
@endphp
@if ($token)
    <div class="flash flash-ok mb-3" role="status" data-api-token>
        <label for="api_token" class="font-semibold">{{ __('pms.api_clients.token_once') }}</label>
        <input id="api_token" value="{{ $token }}" readonly autocomplete="off" class="input font-mono w-full max-w-xl mt-1" autofocus>
    </div>
@endif
<section class="win !min-h-fit overflow-x-auto">
    <table class="grid-table min-w-[56rem]" data-api-clients>
        <thead><tr><th>{{ __('pms.common.name') }}</th><th>{{ __('pms.api_clients.scope') }}</th><th>{{ __('pms.api_clients.key') }}</th><th>{{ __('pms.api_clients.state') }}</th>
            <th>{{ __('pms.api_clients.expires') }}</th><th>{{ __('pms.api_clients.last_used') }}</th><th class="text-right">{{ __('pms.api_clients.read') }}</th><th class="text-right">{{ __('pms.api_clients.write') }}</th><th></th></tr></thead>
        <tbody>
        @forelse ($rows as $r)
            <tr @class(['is-inactive' => $r->state !== 'active', 'bg-brand-50' => $current?->id === $r->id]) data-api-client="{{ $r->id }}" data-state="{{ $r->state }}">
                <td>@if ($r->state !== 'revoked')<a class="text-brand-600 hover:underline font-semibold" href="{{ route('setup.api-clients.index', ['id' => $r->id]) }}">{{ $r->name }}</a>@else{{ $r->name }}@endif</td>
                <td>{{ implode(', ', array_map(fn ($s) => __('pms.api_clients.scopes.'.$s), $r->scope_list)) }}</td>
                <td class="font-mono">{{ $r->token_prefix }}…</td>
                <td @class(['text-danger' => $r->state === 'expired'])>{{ __('pms.api_clients.states.'.$r->state) }}</td>
                <td class="whitespace-nowrap">{{ $at($r->expires_at) ?? __('pms.api_clients.no_expiry') }}</td>
                <td class="whitespace-nowrap">{{ $at($r->last_used_at) ?? __('pms.api_clients.never') }}</td>
                <td class="text-right tabular-nums">{{ $r->read_per_minute ?: Api::READ_PER_MINUTE }}</td><td class="text-right tabular-nums">{{ $r->write_per_minute ?: Api::WRITE_PER_MINUTE }}</td>
                <td>@if ($r->state !== 'revoked')<form method="POST" action="{{ route('setup.api-clients.revoke', $r->id) }}" data-confirm="{{ __('pms.api_clients.revoke_confirm', ['name' => $r->name]) }}">@csrf<button class="btn !h-7">{{ __('pms.api_clients.revoke') }}</button></form>@endif</td>
            </tr>
        @empty
            <tr><td colspan="9" class="text-muted">{{ __('pms.api_clients.none') }}</td></tr>
        @endforelse
        </tbody>
    </table>
</section>
<section class="win !min-h-fit p-3 mt-3">
    <b class="block mb-2">{{ $current ? __('pms.api_clients.edit', ['name' => $current->name]) : __('pms.api_clients.new') }}</b>
    <form method="POST" action="{{ $current ? route('setup.api-clients.update', $current->id) : route('setup.api-clients.store') }}" class="grid grid-cols-[12rem_1fr] gap-x-2 gap-y-1.5 items-center max-w-2xl" data-api-client-form>
        @csrf @if ($current) @method('PUT') @endif
        <label for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ old('name', $current?->name) }}" maxlength="100" class="input" required autocomplete="off">
        @unless ($current)
            <span>{{ __('pms.api_clients.scope') }} *</span>
            <span class="flex flex-wrap gap-4">@foreach (Api::SCOPES as $s)<label class="flex items-center gap-2"><input type="checkbox" name="scopes[]" value="{{ $s }}" @checked(in_array($s, (array) old('scopes', ['web']), true))> {{ __('pms.api_clients.scopes.'.$s) }}</label>@endforeach</span>
            <label for="days">{{ __('pms.api_clients.days') }} *</label>
            <span class="flex items-center gap-2"><input id="days" name="days" type="number" min="0" max="{{ Api::MAX_DAYS }}" value="{{ old('days', Api::DEFAULT_DAYS) }}" class="input text-right w-28" required><span class="text-[12px] text-muted">{{ __('pms.api_clients.days_hint') }}</span></span>
        @endunless
        <label for="read_per_minute">{{ __('pms.api_clients.read') }}</label><input id="read_per_minute" name="read_per_minute" type="number" min="1" max="{{ Api::MAX_PER_MINUTE }}" value="{{ old('read_per_minute', $current?->read_per_minute) }}" placeholder="{{ Api::READ_PER_MINUTE }}" class="input text-right w-28">
        <label for="write_per_minute">{{ __('pms.api_clients.write') }}</label><input id="write_per_minute" name="write_per_minute" type="number" min="1" max="{{ Api::MAX_PER_MINUTE }}" value="{{ old('write_per_minute', $current?->write_per_minute) }}" placeholder="{{ Api::WRITE_PER_MINUTE }}" class="input text-right w-28">
        <div></div><div class="flex gap-2"><button class="btn btn-primary" data-hotkey="f10">{{ $current ? __('pms.common.save') : __('pms.api_clients.create') }} <span class="kbd">F10</span></button>
            @if ($current)<a class="btn" href="{{ route('setup.api-clients.index') }}" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a>@endif</div>
    </form>
</section>
<p class="text-[12.5px] text-muted mt-2 max-w-5xl">{{ __('pms.api_clients.hint') }}</p>
@endsection
