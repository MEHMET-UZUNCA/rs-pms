@extends('layouts.app')
@section('title', __('pms.fidelio_sync.connection_title'))
@section('content')
{{-- Ayarlar → Fidelio aktarımı → Bağlantı: Oracle JDBC (varsayılan) ya da ODBC; bağlantı denemesi sıraya girer (docs/06-fidelio-gecis.md §6.6) --}}
@php
    $v = fn (string $f) => old($f, $settings[$f] ?? null);
    $driver = old('driver', $settings['driver'] ?? 'jdbc');
    $at = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->format('d.m.Y H:i') : '—';
    $r = $lastResult;
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.fidelio_sync.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.fidelio_sync.connection_subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-4">
            @include('setup._fidelio-tabs', ['active' => 'connection'])
            @if ($errors->any())<div class="flash flash-error max-w-6xl" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
            @unless ($heartbeat)<div class="flash flash-error max-w-6xl" data-no-heartbeat>{{ __('pms.fidelio_sync.no_heartbeat', ['minutes' => \App\Domain\Migration\Sync\FidelioSyncService::HEARTBEAT_MINUTES]) }}</div>@endunless

            <div class="grid gap-4 xl:grid-cols-2 max-w-6xl">
                <form method="POST" action="{{ route('setup.fidelio-sync.connection.save') }}" class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start" data-fidelio-connection>
                    @csrf
                    <div class="col-span-2 font-semibold text-[13px]">{{ __('pms.fidelio_sync.connection') }}</div>
                    <div class="col-span-2"><label class="field-label" for="driver">{{ __('pms.fidelio_sync.driver') }}</label>
                        <select id="driver" name="driver" class="input" data-driver-select>
                            @foreach (['jdbc', 'odbc'] as $d)<option value="{{ $d }}" @selected($driver === $d)>{{ __('pms.fidelio_sync.drivers.'.$d) }}</option>@endforeach
                        </select></div>

                    <div class="col-span-2 grid grid-cols-2 gap-x-3 gap-y-2" data-driver-fields="jdbc" @if ($driver !== 'jdbc') hidden @endif>
                        <div><label class="field-label" for="host">{{ __('pms.fidelio_sync.host') }}</label>
                            <input id="host" name="host" value="{{ $v('host') }}" maxlength="253" class="input font-mono" placeholder="192.168.200.5" autocomplete="off"
                                   pattern="[A-Za-z0-9]([A-Za-z0-9.\-]{0,251}[A-Za-z0-9])?"></div>
                        <div><label class="field-label" for="port">{{ __('pms.fidelio_sync.port') }}</label>
                            <input id="port" name="port" type="number" min="1" max="65535" value="{{ $v('port') ?: 1521 }}" class="input font-mono !w-28"></div>
                        <div><label class="field-label" for="service">{{ __('pms.fidelio_sync.service') }}</label>
                            <input id="service" name="service" value="{{ $v('service') }}" maxlength="128" class="input font-mono" autocomplete="off"
                                   pattern="[A-Za-z0-9][A-Za-z0-9._#$\-]{0,127}"></div>
                        <div><label class="field-label" for="service_form">{{ __('pms.fidelio_sync.service_form') }}</label>
                            <select id="service_form" name="service_form" class="input">
                                @foreach (\App\Domain\Migration\Sync\Connection\JdbcTransport::FORMS as $f)<option value="{{ $f }}" @selected(($v('service_form') ?: 'auto') === $f)>{{ __('pms.fidelio_sync.service_forms.'.$f) }}</option>@endforeach
                            </select></div>
                        <p class="col-span-2 text-[12px] text-muted">{{ __('pms.fidelio_sync.service_hint') }}</p>
                    </div>

                    <div class="col-span-2 grid grid-cols-2 gap-x-3 gap-y-2" data-driver-fields="odbc" @if ($driver !== 'odbc') hidden @endif>
                        <div class="col-span-2"><label class="field-label" for="dsn">{{ __('pms.fidelio_sync.dsn') }}</label>
                            <input id="dsn" name="dsn" value="{{ $v('dsn') }}" maxlength="500" class="input font-mono" placeholder="FIDELIO">
                            <p class="text-[12px] text-muted mt-1">{{ __('pms.fidelio_sync.dsn_hint') }}</p></div>
                        <div><label class="field-label" for="encoding">{{ __('pms.fidelio_sync.encoding') }}</label>
                            <select id="encoding" name="encoding" class="input">@foreach (['auto', 'UTF-8', 'Windows-1254'] as $e)<option value="{{ $e }}" @selected(($v('encoding') ?: 'auto') === $e)>{{ $e === 'auto' ? __('pms.fidelio_sync.encoding_auto') : $e }}</option>@endforeach</select></div>
                    </div>

                    <div><label class="field-label" for="username">{{ __('pms.fidelio_sync.username') }}</label>
                        <input id="username" name="username" value="{{ $v('username') }}" maxlength="128" class="input font-mono" autocomplete="off"></div>
                    <div><label class="field-label" for="password">{{ __('pms.fidelio_sync.password') }}</label>
                        <input id="password" name="password" type="password" maxlength="200" class="input" autocomplete="new-password" data-password-kept="{{ $settings['password'] ? 1 : 0 }}"
                               placeholder="{{ $settings['password'] ? __('pms.fidelio_sync.password_kept') : '' }}"></div>
                    <div><label class="field-label" for="schema">{{ __('pms.fidelio_sync.schema') }}</label>
                        <input id="schema" name="schema" value="{{ $v('schema') }}" maxlength="30" class="input font-mono" placeholder="PROISV"></div>

                    <div class="col-span-2 flex items-center gap-2"><button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }}</button>
                        <button class="btn" formaction="{{ route('setup.fidelio-sync.test') }}" formnovalidate data-connection-test>{{ __('pms.fidelio_sync.test') }}</button></div>
                    <p class="col-span-2 text-[12px] text-muted">{{ __('pms.fidelio_sync.connection_hint') }}</p>
                </form>

                <div class="win !min-h-fit p-3 text-[13px] flex flex-col gap-2" data-connection-result="{{ $pending ? 'pending' : ($last ? $last->status : 'none') }}">
                    <div class="font-semibold">{{ __('pms.fidelio_sync.last_test') }}</div>
                    @if ($pending)
                        <p class="text-brand-600">{{ __('pms.fidelio_sync.request_states.'.$pending->status) }} · {{ $at($pending->created_at) }}</p>
                    @endif
                    @if (! $last)
                        <p class="text-muted">{{ __('pms.fidelio_sync.never_tested') }}</p>
                    @else
                        <p class="text-muted">{{ $at($last->finished_at) }}</p>
                        @if ($last->status === 'done' || array_key_exists('tr_ok', $r))
                            <dl class="grid grid-cols-[auto,1fr] gap-x-3 gap-y-1">
                                <dt class="text-muted">{{ __('pms.fidelio_sync.result.connected') }}</dt><dd data-result="version">{{ $r['version'] ?? '—' }}@if (! empty($r['form'])) · {{ __('pms.fidelio_sync.forms.'.$r['form']) }}@endif</dd>
                                <dt class="text-muted">{{ __('pms.fidelio_sync.result.turkish') }}</dt>
                                <dd data-result="turkish" @class(['font-semibold', 'text-ok' => ! empty($r['tr_ok']), 'text-danger' => empty($r['tr_ok'])])>{{ ! empty($r['tr_ok']) ? __('pms.fidelio_sync.result.tr_ok') : __('pms.fidelio_sync.result.tr_bad') }} ({{ $r['cs'] ?? '?' }})</dd>
                                <dt class="text-muted">{{ __('pms.fidelio_sync.result.max_profile') }}</dt><dd data-result="max">{{ $r['max_profile'] ?? '—' }}</dd>
                                <dt class="text-muted">{{ __('pms.fidelio_sync.result.sample', ['count' => \App\Domain\Migration\Sync\Connection\ConnectionCheck::SAMPLE]) }}</dt>
                                <dd data-result="sample">{{ __('pms.fidelio_sync.result.sample_value', ['read' => $r['read'] ?? 0, 'ms' => number_format((int) ($r['ms'] ?? 0), 0, ',', '.')]) }}</dd>
                            </dl>
                        @endif
                        @if ($last->status !== 'done')<p class="text-danger" data-result="error">{{ \App\Domain\Migration\Center\MigrationNote::render($last->error) }}</p>@endif
                    @endif
                    <p class="text-[12px] text-muted">{{ __('pms.fidelio_sync.components_hint') }} <a href="{{ route('setup.migration') }}" class="text-brand-600 underline">{{ __('pms.migration.title') }}</a></p>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
