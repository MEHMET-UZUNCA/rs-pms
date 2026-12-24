@extends('layouts.app')
@section('title', __('pms.migration.title'))
@section('content')
@php
    $m = __('pms.migration');
    $stateClass = fn (string $s) => ['running' => 'bg-ok text-white', 'stopped' => 'bg-brand-100 text-danger', 'error' => 'bg-danger text-white', 'off' => 'bg-line text-muted'][$s] ?? 'bg-line';
    $dt = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d.m.Y H:i') : '—';
    $ifc8 = $pos && ($pos->source ?? null) === 'ifc8_log';
@endphp
<div class="win flex-1 overflow-auto" data-migration-center>
    <div class="win-title"><span>{{ $m['title'] }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ $m['modes'][$settings->mode()] }}</span></div>

    {{-- a) kip ve kaynaklar --}}
    <form method="POST" action="{{ route('setup.migration.mode') }}" class="px-3 py-2 border-b border-line" data-migration-mode>
        @csrf
        <h2 class="font-semibold mb-1">{{ $m['mode'] }}</h2>
        <div class="grid md:grid-cols-4 gap-2">
            @foreach (\App\Domain\Migration\Center\MigrationSettings::MODES as $mode)
                <label @class(['border rounded p-2 flex gap-2 cursor-pointer', 'border-brand-600 bg-brand-50' => $settings->mode() === $mode, 'border-line' => $settings->mode() !== $mode])>
                    <input type="radio" name="mode" value="{{ $mode }}" @checked($settings->mode() === $mode)>
                    <span><b>{{ $m['modes'][$mode] }}</b><span class="block text-[12px] text-muted">{{ $m['mode_help'][$mode] }}</span></span>
                </label>
            @endforeach
        </div>
        <div class="flex flex-wrap items-end gap-2 mt-2">
            <label class="flex flex-col"><span class="field-label">{{ $m['pms_source'] }}</span>
                <select name="pms_source" class="input w-56">@foreach (array_keys(\App\Domain\Migration\Center\SourceRegistry::PMS) as $k)<option value="{{ $k }}" @selected($settings->pmsSource() === $k)>{{ $m['sources'][$k] }}</option>@endforeach</select></label>
            <label class="flex flex-col"><span class="field-label">{{ $m['pos_source'] }}</span>
                <select name="pos_source" class="input w-56" @disabled(! $pos)>
                    @if (! $pos)<option value="">{{ $m['no_pos'] }}</option>@endif
                    @foreach (array_keys(\App\Domain\Migration\Center\SourceRegistry::POS) as $k)<option value="{{ $k }}" @selected(\App\Domain\Migration\Center\SourceRegistry::posKey($pos) === $k)>{{ $m['sources'][$k] }}</option>@endforeach
                </select></label>
            <button class="btn btn-primary" data-confirm="{{ $m['mode_confirm'] }}">{{ __('pms.common.save') }}</button>
        </div>
    </form>

    {{-- b + c) modüller ve durumları --}}
    <form method="POST" action="{{ route('setup.migration.modules') }}" class="px-3 py-2 border-b border-line" data-migration-modules>
        @csrf
        <h2 class="font-semibold mb-1">{{ $m['modules_title'] }}</h2>
        <table class="grid-table min-w-[60rem]">
            <thead><tr><th>{{ $m['module'] }}</th><th>{{ $m['on'] }}</th><th>{{ $m['module_settings'] }}</th><th>{{ $m['state'] }}</th><th>{{ $m['last_run'] }}</th><th>{{ $m['counter'] }}</th></tr></thead>
            <tbody>
            @php
                $row = function (string $key) use ($statuses, $stateClass, $dt, $m) {
                    $s = $statuses[$key] ?? ['state' => 'off', 'last' => null, 'error' => null, 'counter' => null];
                    return '<td><span class="px-1.5 rounded text-[12px] '.$stateClass($s['state']).'" data-module-state="'.$key.'">'.e($m['states'][$s['state']]).'</span>'
                        .($s['error'] ? '<div class="text-danger text-[12px] max-w-xs truncate" title="'.e(\App\Domain\Migration\Center\MigrationNote::render($s['error'])).'">'.e(\App\Domain\Migration\Center\MigrationNote::render($s['error'])).'</div>' : '').'</td>'
                        .'<td class="whitespace-nowrap">'.e($dt($s['last'])).'</td><td class="text-[12px]">'.e($s['counter'] ?? '').'</td>';
                };
            @endphp
            <tr data-module="transfer"><td>{{ $m['mod']['transfer'] }}</td>
                <td><input type="hidden" name="transfer_enabled" value="0"><input type="checkbox" name="transfer_enabled" value="1" @checked($transfer['enabled'])></td>
                <td><label class="text-[12px]">{{ $m['every'] }} <input name="transfer_every" type="number" min="1" max="1440" value="{{ $transfer['every_minutes'] }}" class="input !h-7 w-16"> {{ $m['minutes'] }}</label>
                    @if ($adapter->setupRoute()) · <a href="{{ $adapter->setupRoute() }}" class="text-brand-600 hover:underline text-[12px]">{{ $m['slices'] }}</a>@endif</td>
                {!! $row('transfer') !!}</tr>
            <tr data-module="live_sync"><td>{{ $m['mod']['live_sync'] }}</td>
                <td><input type="hidden" name="live_enabled" value="0"><input type="checkbox" name="live_enabled" value="1" @checked($settings->enabled('live_sync'))></td>
                <td class="text-[12px]"><label>{{ $m['every'] }} <input name="live_every" type="number" min="1" max="1440" value="{{ $settings->get('live_sync', 'every_minutes') }}" class="input !h-7 w-16"> {{ $m['minutes'] }}</label>
                    · <label>{{ $m['days_ahead'] }} <input name="live_days" type="number" min="0" max="30" value="{{ $settings->get('live_sync', 'days_ahead') }}" class="input !h-7 w-14"></label></td>
                {!! $row('live_sync') !!}</tr>
            <tr data-module="ifc8"><td>{{ $m['mod']['ifc8'] }}</td>
                <td><input type="hidden" name="ifc8_enabled" value="0"><input type="checkbox" name="ifc8_enabled" value="1" @checked($ifc8 && $pos->is_active) @disabled(! $ifc8)></td>
                <td class="text-[12px]">@if ($ifc8){{ $pos->log_path }}@else{{ $m['not_ifc8'] }}@endif · <a href="{{ route('setup.simphony') }}" class="text-brand-600 hover:underline">{{ $m['simphony_setup'] }}</a></td>
                {!! $row('ifc8') !!}</tr>
            <tr data-module="post_to_folio"><td>{{ $m['mod']['post_to_folio'] }}</td>
                <td><input type="hidden" name="folio_enabled" value="0"><input type="checkbox" name="folio_enabled" value="1" @checked($ifc8 && $pos->log_post_to_folio) @disabled(! $ifc8)></td>
                <td class="text-[12px]">@if ($settings->holdsInterfaceCharges())<span class="text-amber-800" data-folio-held>{{ __('pms.simphony.post_to_folio_parallel') }}</span>@else{{ $m['folio_help'] }}@endif</td>
                {!! $row('post_to_folio') !!}</tr>
            @foreach (\App\Domain\Migration\Center\MigrationSettings::CHANNELS as $ch)
                <tr data-module="silence_{{ $ch }}"><td>{{ $m['mod']['silence_'.$ch] }}</td>
                    @if (in_array($ch, \App\Domain\Migration\Center\MigrationSettings::NO_INTERFACE, true))
                        {{-- RS PMS'te bu kanalın arayüzü yok: gönderilecek bir şey olmadığından anahtar yok --}}
                        <td><input type="hidden" name="silence[{{ $ch }}]" value="0"><input type="checkbox" disabled aria-label="{{ $m['no_interface'] }}"></td>
                        <td class="text-[12px] text-muted">{{ $m['no_interface'] }}</td>
                    @else
                    <td><input type="hidden" name="silence[{{ $ch }}]" value="0"><input type="checkbox" name="silence[{{ $ch }}]" value="1" @checked($settings->enabled('silence_'.$ch))></td>
                    <td class="text-[12px]">{{ $m['silence_help'][$ch] }}</td>
                    @endif
                    {!! $row('silence_'.$ch) !!}</tr>
            @endforeach
            <tr data-module="fidelio_daily"><td>{{ $m['mod']['fidelio_daily'] }}</td>
                <td><input type="hidden" name="daily_enabled" value="0"><input type="checkbox" name="daily_enabled" value="1" @checked($settings->enabled('fidelio_daily'))></td>
                <td class="text-[12px]">{{ $m['daily_help'] }}</td>
                {!! $row('fidelio_daily') !!}</tr>
            <tr data-module="night_audit"><td>{{ $m['mod']['night_audit'] }}</td>
                <td><input type="hidden" name="audit_enabled" value="0"><input type="checkbox" name="audit_enabled" value="1" @checked($settings->enabled('night_audit'))></td>
                <td class="text-[12px]">{{ $m['audit_help'] }}</td>
                {!! $row('night_audit') !!}</tr>
            <tr data-module="recon_email"><td>{{ $m['mod']['recon_email'] }}</td>
                <td><input type="hidden" name="recon_enabled" value="0"><input type="checkbox" name="recon_enabled" value="1" @checked($settings->enabled('recon_email'))></td>
                <td class="text-[12px]"><input name="recon_recipients" value="{{ old('recon_recipients', $settings->get('recon_email', 'recipients')) }}" class="input !h-7 w-56" placeholder="{{ $m['recipients'] }}" aria-label="{{ $m['recipients'] }}">
                    <input name="recon_time" type="time" value="{{ $settings->get('recon_email', 'run_time') }}" class="input !h-7 w-24" aria-label="{{ $m['run_time'] }}"></td>
                {!! $row('recon_email') !!}</tr>
            </tbody>
        </table>
        <div class="flex gap-2 mt-2">
            <button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
        </div>
    </form>
    <form method="POST" action="{{ route('setup.migration.live') }}" class="px-3 pb-2 border-b border-line flex items-center gap-2">@csrf
        <button class="btn" @disabled(! $settings->shadow())>{{ $m['run_live'] }}</button>
        <span class="text-[12px] text-muted">{{ $m['run_live_help'] }}</span>
    </form>

    <div class="grid lg:grid-cols-2 gap-0">
        {{-- d) ön koşullar --}}
        <div class="px-3 py-2 border-b border-line lg:border-r min-w-0" data-migration-checks>
            <div class="flex items-center gap-2 mb-1"><h2 class="font-semibold">{{ $m['prerequisites'] }}</h2>
                <form method="POST" action="{{ route('setup.migration.check') }}" class="ml-auto">@csrf<button class="btn !h-7">{{ $m['check'] }}</button></form></div>
            <ul class="space-y-1">
                @foreach ($checks as $c)
                    <li class="flex gap-2" data-check="{{ $c['key'] }}">
                        <span @class(['font-bold w-4', 'text-ok' => $c['ok'] === true, 'text-danger' => $c['ok'] === false, 'text-muted' => $c['ok'] === null])>{{ $c['ok'] === true ? '✓' : ($c['ok'] === false ? '✗' : '–') }}</span>
                        <span><b>{{ $m['checks'][$c['key']] ?? $c['key'] }}</b> <span class="text-[12px] text-muted">{{ \App\Domain\Migration\Center\MigrationNote::render($c['detail']) }}</span></span>
                    </li>
                @endforeach
            </ul>
            @if ($components)
                {{-- Kurulacak bileşenler: durum CLI'nin son denetiminden (Şimdi denetle → zamanlayıcı); panel bir şey kurmaz, komutu yazar --}}
                <div class="mt-3" data-components data-components-pending="{{ $components['pending'] ? 1 : 0 }}">
                    <h3 class="font-semibold text-[13px]">{{ $m['comp']['title'] }}
                        <span class="font-normal text-[12px] text-muted">{{ $components['checked_at'] ? __('pms.migration.comp.checked_at', ['at' => $dt($components['checked_at'])]) : $m['comp']['not_checked'] }}@if ($components['pending']) · {{ $m['comp']['pending'] }}@endif</span></h3>
                    @unless ($components['scheduler_ok'])
                        <div class="flash flash-error my-1" data-components-scheduler-down>{{ $m['comp']['scheduler_down'] }}</div>
                    @endunless
                    <table class="grid-table text-[12px] w-full">
                        <tbody>
                        @foreach ($components['rows'] as $row)
                            <tr data-component="{{ $row['key'] }}" data-state="{{ $row['state'] }}">
                                <td class="font-semibold whitespace-nowrap align-top">{{ $m['comp']['rows'][$row['key']] }}</td>
                                <td class="align-top"><span @class(['rounded px-1.5 py-0.5 font-semibold whitespace-nowrap', 'bg-ok/15 text-ok' => $row['state'] === 'ok',
                                    'bg-danger/10 text-danger' => in_array($row['state'], ['missing', 'failed'], true), 'bg-brand-50 text-brand-600' => $row['state'] === 'stale',
                                    'bg-panel text-muted' => $row['state'] === 'unknown'])>{{ $m['comp']['states'][$row['state']] }}</span></td>
                                {{-- Uzun ayrıntı (bağlantı hatası, yol, komut) kendi sütununda kırılır, sağdaki kontrol listesinin üstüne taşmaz --}}
                                <td class="align-top w-full !whitespace-normal [overflow-wrap:anywhere]" data-component-detail>
                                    @if ($row['version'])<span class="font-mono">{{ $row['version'] }}</span>@endif
                                    @if ($row['detail'])<div class="text-muted">{{ $row['detail'] }}</div>@endif
                                    @if ($row['command'])
                                        <div class="flex flex-wrap items-center gap-2 mt-1" data-command>
                                            <span class="text-muted whitespace-nowrap">{{ __('pms.migration.comp.run_as', ['user' => $row['as']]) }}</span>
                                            <code class="font-mono text-[11px] bg-surface border border-line rounded px-1 select-all min-w-0 [overflow-wrap:anywhere]">{{ $row['command'] }}</code>
                                            <button type="button" class="btn !h-6 !px-2" data-copy-command data-copied="{{ __('pms.pbx.copied') }}">{{ __('pms.pbx.copy') }}</button>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                    <p class="text-[12px] text-muted mt-1">{{ $m['comp']['hint'] }}</p>
                </div>
            @endif
            @if ($missingCodes !== null)
                {{-- Eksik kodlar: Fidelio'dan gelen ama RS PMS'te olmayan; fiyat / kaynak / pazar / VIP buradan açılır, gerisi elle --}}
                <div class="mt-3" id="missing-codes" data-missing-codes data-missing-count="{{ $missingCodes->count() }}">
                    <div class="flex items-center gap-2">
                        <h3 class="font-semibold text-[13px]">{{ $m['missing']['title'] }}</h3>
                        @if ($missingCodes->where('openable', true)->isNotEmpty())
                            <form method="POST" action="{{ route('setup.migration.missing.open-all') }}" class="ml-auto" data-confirm="{{ $m['missing']['open_all_confirm'] }}">@csrf
                                <button class="btn !h-7" data-missing-open-all>{{ $m['missing']['open_all'] }}</button></form>
                        @endif
                    </div>
                    <p class="text-[12px] text-muted">{{ $m['missing']['help'] }}</p>
                    @if ($backfill)
                        {{-- Önceden aktarılmış kayıtlar: açılan / tanımlanan kodla boş VIP / kanal alanı ham kayıttan (zamanlayıcı, parti parti) --}}
                        <div class="flex items-start gap-2 text-[12px] mt-1" data-missing-backfill data-state="{{ $backfill['status'] }}">
                            <span class="min-w-0 break-words">
                                @if ($backfill['status'] === 'running' && $backfill['waiting_since'])
                                    {{-- Hata değil: aktarım partileri kilidi tutuyor; boşlukta (en geç aktarım bitince) sürer --}}
                                    <span data-missing-backfill-waiting>{{ __('pms.migration.missing.backfill.waiting', ['since' => $dt($backfill['waiting_since']), 'phase' => $m['missing']['backfill']['phases'][$backfill['phase']],
                                        'profiles' => $backfill['filled']['profiles'], 'reservations' => $backfill['filled']['reservations']]) }}</span>
                                @elseif ($backfill['status'] === 'running')
                                    {{ __('pms.migration.missing.backfill.running', ['phase' => $m['missing']['backfill']['phases'][$backfill['phase']], 'profiles' => $backfill['filled']['profiles'],
                                        'reservations' => $backfill['filled']['reservations'], 'kept' => $backfill['kept']['profiles'] + $backfill['kept']['reservations']]) }}
                                @elseif ($backfill['status'] === 'done')
                                    {{ __('pms.migration.missing.backfill.done', ['at' => $dt($backfill['finished_at']), 'profiles' => $backfill['filled']['profiles'],
                                        'reservations' => $backfill['filled']['reservations'], 'kept' => $backfill['kept']['profiles'] + $backfill['kept']['reservations']]) }}
                                @else
                                    <span class="text-muted">{{ $m['missing']['backfill']['idle'] }}</span>
                                @endif
                                @if ($backfill['last_error'])<span class="text-danger"> — {{ $backfill['last_error'] }}</span>@endif
                            </span>
                            <form method="POST" action="{{ route('setup.migration.missing.backfill') }}" class="ml-auto shrink-0">@csrf
                                <button class="btn !h-6 !px-2" data-missing-backfill-run @disabled($backfill['status'] === 'running')>{{ $m['missing']['backfill']['rescan'] }}</button></form>
                        </div>
                    @endif
                    @if ($missingCodes->isEmpty())
                        <p class="text-[12px] text-ok" data-missing-none>{{ $m['missing']['none'] }}</p>
                    @else
                        <table class="grid-table text-[12px] w-full">
                            <thead><tr><th>{{ $m['missing']['kind'] }}</th><th>{{ $m['missing']['code'] }}</th><th>{{ $m['missing']['description'] }}</th>
                                <th class="text-right">{{ $m['missing']['seen'] }}</th><th></th></tr></thead>
                            <tbody>
                            @foreach ($missingCodes as $mc)
                                <tr data-missing-code="{{ $mc->kind }}:{{ $mc->code }}">
                                    <td class="whitespace-nowrap">{{ $m['missing']['kinds'][$mc->kind] ?? $mc->kind }}</td>
                                    <td class="font-mono whitespace-pre" @if ($mc->source_code) data-missing-source="{{ $mc->source_code }}" @endif>{{ $mc->label }}</td>
                                    <td>{{ $mc->description }}</td>
                                    <td class="text-right" title="{{ $m['missing']['last_seen'] }}: {{ $dt($mc->last_seen_at) }}">{{ $mc->occurrences }}</td>
                                    <td class="text-right whitespace-nowrap">
                                        @if ($mc->too_long)
                                            <div class="text-left whitespace-normal text-warning" data-missing-too-long="{{ $mc->max_length }}">{{ __('pms.migration.missing.too_long', ['code' => $mc->code, 'max' => $mc->max_length]) }}
                                                <code class="block font-mono text-[11px]">"{{ $mc->kind }}": { "{{ $mc->source_code ?: $mc->code }}": "{{ __('pms.migration.missing.short_code') }}" }</code></div>
                                        @elseif ($mc->openable)
                                            <form method="POST" action="{{ route('setup.migration.missing.open', $mc->id) }}">@csrf
                                                <button class="btn !h-6 !px-2" data-missing-open>{{ $m['missing']['open'] }}</button></form>
                                        @else
                                            <span class="text-muted">{{ $m['missing']['manual'] }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            @endif
        </div>

        {{-- e) geçiş gecesi kontrol listesi --}}
        <div class="px-3 py-2 border-b border-line" data-migration-checklist>
            <h2 class="font-semibold mb-1">{{ $m['checklist'] }}</h2>
            <table class="grid-table">
                <tbody>
                @foreach ($checklist as $step)
                    <tr @class(['is-inactive' => $step->done_at]) data-step="{{ $step->step_key ?? $step->id }}">
                        <td class="w-8"><form method="POST" action="{{ route('setup.migration.toggle', $step->id) }}">@csrf
                            <button class="btn !h-7 !px-2" title="{{ $step->done_at ? $m['undo'] : $m['mark_done'] }}">{{ $step->done_at ? '✓' : '○' }}</button></form></td>
                        <td>{{ $step->title ?: ($m['steps'][$step->step_key] ?? $step->step_key) }}
                            @if ($step->step_key === 'business_date')
                                @php
                                    $legacyDay = \App\Domain\Migration\Center\MigrationCenter::legacyOpenDay(app(\App\Domain\Core\Models\Property::class)->id);
                                    $rsDay = app(\App\Domain\Core\Models\Property::class)->current_business_date;
                                @endphp
                                <div @class(['text-[12px] mt-1', 'text-ok' => $legacyDay === $rsDay->toDateString(), 'text-muted' => $legacyDay !== $rsDay->toDateString()]) data-business-date-step>{{ __('pms.migration.business_date_now', ['rs' => $rsDay->format('d.m.Y'),
                                    'legacy' => $legacyDay ? \Illuminate\Support\Carbon::parse($legacyDay)->format('d.m.Y') : $m['legacy_unknown']]) }}</div>
                            @endif
                            @if ($step->step_key === 'interfaces_live' && $step->done_at && $interfaces->isNotEmpty() && Gate::allows('permission', 'setup.interfaces'))
                                <div class="flex flex-wrap items-center gap-2 mt-1 text-[12px]" data-interfaces-resync><span class="text-muted">{{ $m['resync_help'] }}</span>
                                    @foreach ($interfaces as $if)
                                        <form method="POST" action="{{ route('setup.pbx.resync', $if->id) }}">@csrf<button class="btn !h-7">{{ $m['resync'] }}: {{ $if->name ?: strtoupper($if->kind) }}</button></form>
                                    @endforeach
                                </div>
                            @endif</td>
                        <td class="text-[12px] text-muted whitespace-nowrap">@if ($step->done_at){{ $dt($step->done_at) }} · {{ $step->username }}@endif</td>
                        <td class="w-8">@if (! $step->step_key)<form method="POST" action="{{ route('setup.migration.step.delete', $step->id) }}" data-confirm="{{ __('pms.common.delete') }}?">@csrf @method('DELETE')<button class="btn !h-7 !px-2" title="{{ __('pms.common.delete') }}">×</button></form>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <form method="POST" action="{{ route('setup.migration.step') }}" class="flex gap-2 mt-2">@csrf
                <input name="title" maxlength="200" class="input flex-1" placeholder="{{ $m['new_step'] }}" aria-label="{{ $m['new_step'] }}" required>
                <button class="btn">{{ __('pms.common.new') }}</button></form>
        </div>
    </div>

    {{-- SORU-12: anlaşmalı fiyatlar CSV'den --}}
    <form method="POST" action="{{ route('setup.migration.negotiated') }}" enctype="multipart/form-data" class="px-3 py-2 border-b border-line" data-migration-negotiated>@csrf
        <h2 class="font-semibold mb-1">{{ $m['neg_title'] }}</h2>
        <p class="text-[12px] text-muted mb-1">{{ $m['neg_help'] }}</p>
        <div class="flex items-center gap-2"><input type="file" name="file" accept=".csv,text/csv,text/plain" class="input" aria-label="{{ $m['neg_file'] }}" required>
            <button class="btn">{{ $m['neg_import'] }}</button></div>
    </form>

    {{-- f) bağlantılar ve son değişiklikler --}}
    <div class="px-3 py-2" data-migration-links>
        <h2 class="font-semibold mb-1">{{ $m['links'] }}</h2>
        <div class="flex flex-wrap gap-2 mb-2">
            @if (Gate::allows('permission', 'migration.reconcile'))<a href="{{ route('migration.reconciliation') }}" class="btn">{{ __('pms.menu.reconciliation') }}</a>@endif
            <a href="{{ route('setup.migration.changes') }}" class="btn">{{ $m['change_log'] }}</a>
            @if ($adapter->setupRoute())<a href="{{ $adapter->setupRoute() }}" class="btn">{{ $m['slices'] }}</a>@endif
            <a href="{{ route('setup.services') }}" class="btn">{{ __('pms.menu.services') }}</a>
        </div>
        @if ($changes->isNotEmpty())
            <table class="grid-table mt-2">
                <thead><tr><th>{{ $m['at'] }}</th><th>{{ $m['reservation'] }}</th><th>{{ $m['field'] }}</th><th>{{ $m['old_new'] }}</th><th>{{ $m['result'] }}</th></tr></thead>
                <tbody>@foreach ($changes as $c)
                    <tr><td class="whitespace-nowrap">{{ $dt($c->created_at) }}</td><td>{{ $c->legacy_id }}</td><td>{{ $m['fields'][$c->field] ?? $c->field }}</td>
                        <td>{{ $c->old_value ?? '—' }} → {{ $c->new_value ?? '—' }}</td><td>{{ $m['results'][$c->result] ?? $c->result }}@if ($c->note) <span class="text-[12px] text-muted">{{ \App\Domain\Migration\Center\MigrationNote::render($c->note) }}</span>@endif @if (($c->repeat_count ?? 1) > 1) <span class="text-[12px] text-muted">×{{ $c->repeat_count }}</span>@endif</td></tr>
                @endforeach</tbody>
            </table>
        @endif
    </div>
</div>
@endsection
