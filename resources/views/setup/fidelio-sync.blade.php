@extends('layouts.app')
@section('title', __('pms.fidelio_sync.title'))
@section('content')
{{-- Ayarlar → Fidelio aktarımı: bağlantı özeti (Bağlantı sekmesi), varlık başına yeniden eskiye parti aktarımı, geçiş gecesi bakiyeler (docs/06-fidelio-gecis.md §6.6) --}}
@php
    $v = fn (string $f) => old($f, $settings[$f] ?? null);
    $fmt = fn ($n) => number_format((int) $n, 0, ',', '.');
    $money = fn ($n) => number_format((float) $n, 2, ',', '.');
    // Yerel birimi tutmayan rezervasyonların atlanan devri: para birimine göre (Fidelio = aktarılan eşitliği bunu içermez)
    $skippedText = fn (array $r) => __('pms.fidelio_sync.balances_skipped', ['n' => $r['skipped_reservations'] ?? 0, 'base' => $r['base'] ?? 'TRY',
        'amounts' => \App\Domain\Migration\Center\ReconciliationService::amounts((array) ($r['fidelio_balance_skipped'] ?? []))])
        .(($r['skipped_posted_before'] ?? 0) > 0 ? ' '.__('pms.fidelio_sync.balances_skipped_posted', ['n' => $r['skipped_posted_before']]) : '');
    $at = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->format('d.m.Y H:i') : '—';
    $balances = $settings['balances_result'];
    $max = \App\Domain\Migration\Sync\FidelioSyncService::MAX_FAILURES;
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.fidelio_sync.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.fidelio_sync.subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-4">
            @include('setup._fidelio-tabs', ['active' => 'sync'])
            @if ($errors->any())<div class="flash flash-error max-w-6xl" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
            @unless ($odbc)<div class="flash flash-error max-w-6xl" data-no-odbc>{{ __('pms.fidelio_sync.no_odbc') }}</div>@endunless
            @if ($duplicates)
                <div class="flash flash-error max-w-6xl" data-legacy-duplicates>{{ __('pms.fidelio_sync.duplicates', ['count' => count($duplicates), 'list' => collect($duplicates)->take(20)->map(fn ($d) => $d['legacy_id'].' (#'.$d['kept'].' ← #'.implode(', #', $d['detached']).')')->implode('; ')]) }}</div>
            @endif
            @if ($settings['missing_views'])
                <div class="flash flash-error max-w-6xl" data-missing-views>{{ __('pms.fidelio_sync.missing_views', ['views' => implode(', ', array_map(fn ($v) => __('pms.fidelio_sync.parts.'.$v), array_keys($settings['missing_views'])))]) }}</div>
            @endif

            @unless ($heartbeat)<div class="flash flash-error max-w-6xl" data-no-heartbeat>{{ __('pms.fidelio_sync.no_heartbeat', ['minutes' => \App\Domain\Migration\Sync\FidelioSyncService::HEARTBEAT_MINUTES]) }}</div>@endunless
            @if ($requests->isNotEmpty())
                <div class="win !min-h-fit max-w-6xl text-[13px]" data-sync-requests>
                    <div class="px-3 py-2 border-b border-line font-semibold">{{ __('pms.fidelio_sync.requests_title') }}
                        <span class="font-normal text-muted text-[12px]">{{ __('pms.fidelio_sync.requests_hint', ['seconds' => \App\Domain\Migration\Sync\FidelioSyncService::HARD_SECONDS]) }}</span></div>
                    <table class="w-full">
                        <tbody>
                        @foreach ($requests as $r)
                            @php $res = (array) json_decode((string) $r->result, true); @endphp
                            <tr class="border-b border-line last:border-0" data-request="{{ $r->kind }}" data-request-state="{{ $r->status }}">
                                <td class="px-3 py-1">{{ __('pms.fidelio_sync.request_kinds.'.$r->kind) }}@if ($r->entity) · {{ $r->kind === 'daily' ? ($r->entity === 'nightly' ? __('pms.recon_daily.nightly') : $r->entity) : __('pms.fidelio_sync.entities.'.$r->entity) }}@endif</td>
                                <td class="px-3 py-1"><span @class(['rounded px-2 py-0.5 text-[12px] font-semibold', 'bg-ok/15 text-ok' => $r->status === 'done',
                                    'bg-brand-50 text-brand-600' => in_array($r->status, ['queued', 'running'], true), 'bg-danger/10 text-danger' => $r->status === 'failed', 'bg-panel text-muted' => $r->status === 'expired'])>{{ __('pms.fidelio_sync.request_states.'.$r->status) }}</span></td>
                                <td class="px-3 py-1 text-muted whitespace-nowrap">{{ $at($r->created_at) }}@if ($r->finished_at) → {{ $at($r->finished_at) }}@endif</td>
                                <td class="px-3 py-1 w-full">
                                    @if ($r->status === 'failed')<span class="text-danger">{{ \App\Domain\Migration\Center\MigrationNote::render($r->error) }}</span>
                                    @elseif ($r->status === 'expired')<span class="text-muted">{{ \App\Domain\Migration\Center\MigrationNote::render($r->error) }}</span>
                                    @elseif ($r->status === 'done')
                                        @switch($r->kind)
                                            @case('test'){{ \App\Domain\Migration\Center\MigrationNote::render($res['message'] ?? '') }}@break
                                            @case('components'){{ __('pms.migration.comp.checked') }}@break
                                            @case('estimate'){{ __('pms.fidelio_sync.estimated', ['entity' => __('pms.fidelio_sync.entities.'.$r->entity), 'count' => $fmt($res['count'] ?? 0)]) }}@break
                                            @case('batch'){{ __('pms.fidelio_sync.batch_done', ['entity' => __('pms.fidelio_sync.entities.'.$r->entity), 'rows' => $res['rows'] ?? 0, 'created' => $res['created'] ?? 0, 'updated' => $res['updated'] ?? 0, 'seconds' => $res['seconds'] ?? 0]) }}@break
                                            @case('balances'){{ __('pms.fidelio_sync.balances_done', ['windows' => $res['windows'] ?? 0, 'posted' => $res['posted'] ?? 0, 'fidelio' => $money($res['fidelio_balance'] ?? 0), 'imported' => $money($res['imported_balance'] ?? 0), 'failed' => $res['failed'] ?? 0]) }}@if (($res['skipped_reservations'] ?? 0) > 0) <span class="text-danger" data-balances-skipped="{{ $res['skipped_reservations'] }}">{{ $skippedText($res) }}</span>@endif @break
                                            @case('live'){{ __('pms.migration.live_done', $res + ['read' => 0, 'applied' => 0, 'applied_after_manual' => 0, 'kept_manual' => 0, 'flagged' => 0, 'imported' => 0, 'failed' => 0]) }}@if (($res['waiting'] ?? 0) > 0) <span class="text-amber-800" data-live-waiting="{{ $res['waiting'] }}">{{ __('pms.migration.live_waiting', ['count' => $res['waiting']]) }}</span>@endif @break
                                            @case('daily'){{ __('pms.recon_daily.'.(($res['remaining'] ?? false) ? 'done_more' : 'done'), ['slices' => $fmt($res['slices'] ?? 0), 'rows' => $fmt($res['rows'] ?? 0), 'rates' => $fmt($res['rates'] ?? 0)]) }}@isset($res['from']) {{ __('pms.recon_daily.rest_from', ['date' => \Carbon\Carbon::parse($res['from'])->format('d.m.Y')]) }}@endisset @if (! empty($res['definition_errors']))<div class="text-warning">{{ __('pms.recon_daily.definition_errors') }} {{ implode(' · ', $res['definition_errors']) }}</div>@endif @break
                                            @case('folio')
                                            @case('complete'){{ __('pms.fidelio_sync.trial_read') }}: {{ $fmt($res['rows'] ?? 0) }}@if (! empty($res['phase']) && ($res['status'] ?? '') !== 'done') · {{ __('pms.'.($r->kind === 'folio' ? 'fidelio_folio' : 'fidelio_completion').'.phases.'.$res['phase']) }}@endif @if (! empty($res['yielded']))<span class="text-muted" data-request-yielded>— {{ __('pms.fidelio_folio.yielded') }}</span>@endif @break
                                            @default{{ __('pms.fidelio_sync.trial_read') }}: {{ $fmt($res['read'] ?? 0) }}
                                        @endswitch
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($trial)
                <div class="win !min-h-fit p-3 max-w-6xl text-[13px]" data-trial-result>
                    <div class="font-semibold">{{ __('pms.fidelio_sync.trial_title', ['at' => $at($trial['at'] ?? null), 'seconds' => number_format(($trial['ms'] ?? 0) / 1000, 1, ',', '.')]) }}</div>
                    <div class="flex flex-wrap gap-4 mt-1">
                        @foreach (['read', 'created', 'updated', 'protected', 'truncated', 'failed'] as $k)
                            <span data-trial="{{ $k }}">{{ __('pms.fidelio_sync.trial_'.$k) }}: <b>{{ $fmt($trial[$k] ?? 0) }}</b></span>
                        @endforeach
                    </div>
                    @foreach ($trial['errors'] ?? [] as $e)<div class="text-danger text-[12px]">{{ $e }}</div>@endforeach
                    <p class="text-[12px] text-muted mt-1">{{ __('pms.fidelio_sync.trial_hint') }}</p>
                </div>
            @endif

            <div class="flex flex-wrap items-center gap-3 text-[13px] max-w-6xl" data-sync-status>
                <span @class(['rounded px-2 py-0.5 font-semibold', 'bg-ok/15 text-ok' => $settings['auto'], 'bg-panel text-muted' => ! $settings['auto']])>
                    {{ $settings['auto'] ? __('pms.fidelio_sync.auto_on') : __('pms.fidelio_sync.auto_off') }}</span>
                <form method="POST" action="{{ route('setup.fidelio-sync.master', $settings['auto'] ? 'auto_off' : 'auto_on') }}" data-sync-master="auto">@csrf
                    <button @class(['btn !h-7', 'btn-primary' => ! $settings['auto']])>{{ $settings['auto'] ? __('pms.fidelio_sync.auto_off_button') : __('pms.fidelio_sync.auto_on_button') }}</button></form>
                <form method="POST" action="{{ route('setup.fidelio-sync.master', 'pause_all') }}" data-sync-master="pause_all">@csrf
                    <button class="btn !h-7">{{ __('pms.fidelio_sync.pause_all') }}</button></form>
                <span class="text-muted">{{ __('pms.fidelio_sync.last_run') }}: {{ $at($settings['last_run_at']) }}</span>
                @if ($settings['fidelio_closed_date'])
                    <span class="text-muted">· {{ __('pms.fidelio_sync.closed_date') }}: {{ \Illuminate\Support\Carbon::parse($settings['fidelio_closed_date'])->format('d.m.Y') }}</span>
                @endif
            </div>
            @if ($settings['auto'] && ! $shadow)
                <div class="flash flash-error max-w-6xl" data-sync-not-shadow>{{ __('pms.fidelio_sync.not_shadow') }}
                    @can('permission', 'setup.migration')<a class="underline" href="{{ route('setup.migration') }}">{{ __('pms.menu.migration_center') }}</a>@endcan</div>
            @endif

            @foreach ($cursors as $entity => $row)
                @php
                    $c = $row->c;
                    $p = $row->progress;
                    $d = $row->details;
                    $name = __('pms.fidelio_sync.entities.'.$entity);
                    $act = fn (string $a) => route('setup.fidelio-sync.control', ['entity' => $entity, 'action' => $a]);
                    $blocked = $row->blocked;   // önceki varlık bitmedi
                @endphp
                <section class="win !min-h-fit max-w-6xl" data-sync-cursor="{{ $entity }}" data-state="{{ $c->status }}" data-phase="{{ $c->phase }}">
                    <div class="px-3 py-2 border-b border-line flex flex-wrap items-center gap-2 text-[13px]">
                        <b>{{ $name }}</b>
                        <span @class(['rounded px-2 py-0.5 text-[12px] font-semibold', 'bg-ok/15 text-ok' => in_array($c->status, ['active', 'done'], true),
                            'bg-brand-50 text-brand-600' => $c->status === 'running', 'bg-danger/10 text-danger' => $c->status === 'paused', 'bg-panel text-muted' => $c->status === 'stopped'])
                              data-sync-state>{{ __('pms.fidelio_sync.states.'.$c->status) }}</span>
                        <span class="text-muted text-[12px]">{{ __('pms.fidelio_sync.by.'.$entity) }}</span>
                        @if ($blocked)
                            <span class="rounded px-2 py-0.5 text-[12px] font-semibold bg-amber-100 text-amber-800" data-sync-blocked="{{ $entity }}">{{ __('pms.fidelio_sync.order_'.$entity) }}</span>
                        @endif
                        <div class="ml-auto flex flex-wrap gap-1">
                            @if ($blocked && in_array($c->status, ['stopped', 'paused'], true))
                            @elseif ($c->status === 'stopped')
                                {{-- Elle duraklatılmış (daha önce çalışmış) varlık "Sürdür"; hiç çalışmamış "Başlat". Hatayla duran (paused) "Tekrar dene" --}}
                                <form method="POST" action="{{ $act('start') }}">@csrf<button class="btn btn-primary !h-7" data-sync-start>{{ __($c->last_run_at ? 'pms.fidelio_sync.continue' : 'pms.fidelio_sync.start') }}</button></form>
                            @elseif (in_array($c->status, ['active', 'running'], true))
                                <form method="POST" action="{{ $act('pause') }}">@csrf<button class="btn !h-7">{{ __('pms.fidelio_sync.pause') }}</button></form>
                            @elseif ($c->status === 'paused')
                                <form method="POST" action="{{ $act('resume') }}">@csrf<button class="btn btn-primary !h-7" data-sync-resume>{{ __('pms.fidelio_sync.resume') }}</button></form>
                            @endif
                            @if ($c->phase === 'in_house')
                                <form method="POST" action="{{ $act('skip_in_house') }}" onsubmit="return confirm(@js(__('pms.fidelio_sync.skip_in_house_confirm')))">@csrf
                                    <button class="btn !h-7" data-sync-skip-in-house>{{ __('pms.fidelio_sync.skip_in_house') }}</button></form>
                            @endif
                            @if ($c->status === 'done' && ! $blocked && $c->strategy === 'id' && $c->start_id !== null)
                                <form method="POST" action="{{ $act('catchup') }}">@csrf<button class="btn btn-primary !h-7" data-sync-catchup>{{ __('pms.fidelio_sync.catchup') }}</button></form>
                            @endif
                            @if ($c->status !== 'done' && ! $blocked)
                                <form method="POST" action="{{ $act('run') }}">@csrf<button class="btn !h-7" data-sync-run>{{ __('pms.fidelio_sync.run') }}</button></form>
                            @endif
                            <form method="POST" action="{{ $act('estimate') }}" onsubmit="return confirm(@js(__('pms.fidelio_sync.estimate_confirm')))">@csrf<button class="btn !h-7">{{ __('pms.fidelio_sync.estimate') }}</button></form>
                            <form method="POST" action="{{ $act('restart') }}" onsubmit="return confirm(@js(__('pms.fidelio_sync.restart_confirm')))">@csrf
                                <button class="btn !h-7">{{ __('pms.fidelio_sync.restart') }}</button></form>
                        </div>
                    </div>
                    @if ($entity === 'reservations' && $missingCodes->isNotEmpty())
                        {{-- Eksik kod varken rezervasyon aktarımı başlamadan açık uyarı. Durduran türler (oda tipi, fiyat, pazar, kaynak, para birimi):
                             bu kodlu rezervasyonlar aktarılmaz. VIP / kanal / rezervasyon tipi durdurmaz: ayrı, hata olmayan satır --}}
                        @php
                            [$optionalCodes, $blockingCodes] = $missingCodes->partition(fn ($m) => in_array($m->kind, \App\Domain\Migration\LegacyMissingCodes::OPTIONAL, true));
                            $codeList = fn ($codes) => $codes->take(10)->map(fn ($m) => __('pms.migration.missing.kinds.'.$m->kind).' '.$m->label)->implode(', ').($codes->count() > 10 ? ' …' : '');
                        @endphp
                        @if ($blockingCodes->isNotEmpty())
                            <div class="flash flash-error mx-3 mt-2" data-sync-missing-codes="{{ $blockingCodes->count() }}">
                                {{ __('pms.migration.missing.warning', ['count' => $blockingCodes->count(), 'codes' => $codeList($blockingCodes)]) }}
                                <a class="underline" href="{{ route('setup.migration') }}#missing-codes">{{ __('pms.migration.missing.title') }}</a>
                            </div>
                        @endif
                        @if ($optionalCodes->isNotEmpty())
                            <div class="mx-3 mt-2 rounded border border-line bg-panel px-3 py-1.5 text-[12px]" data-sync-missing-optional="{{ $optionalCodes->count() }}">
                                {{ __('pms.migration.missing.warning_optional', ['count' => $optionalCodes->count(), 'codes' => $codeList($optionalCodes)]) }}
                                <a class="underline" href="{{ route('setup.migration') }}#missing-codes">{{ __('pms.migration.missing.title') }}</a>
                            </div>
                        @endif
                    @endif
                    <div class="grid gap-4 p-3 lg:grid-cols-2 text-[12px]">
                        <div class="flex flex-col gap-1" data-sync-progress>
                            <div class="text-[13px]">
                                @if ($c->estimated_total !== null)
                                    {{ __('pms.fidelio_sync.total', ['done' => $fmt($c->processed), 'total' => $fmt($c->estimated_total)]) }}
                                    <span class="text-muted">({{ $at($c->estimated_at) }})</span>
                                @else
                                    {{ $fmt($c->processed) }} · <span class="text-muted">{{ __('pms.fidelio_sync.total_unknown') }}</span>
                                @endif
                            </div>
                            @if ($p['percent'] !== null)
                                <div class="flex items-center gap-2" data-sync-percent="{{ $p['percent'] }}">
                                    <div class="h-2 flex-1 rounded bg-panel overflow-hidden" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $p['percent'] }}">
                                        <div class="h-full bg-brand-600" style="width: {{ min(100, $p['percent']) }}%"></div></div>
                                    <b>@if ($p['upper_bound'])≥ @endif{{ number_format($p['percent'], 1, ',', '.') }} %</b></div>
                            @endif
                            <div data-sync-remaining @if ($p['upper_bound']) data-sync-remaining-upper @endif>{{ __('pms.fidelio_sync.done_remaining', ['done' => $fmt($c->processed),
                                'remaining' => $p['remaining'] === null ? '—' : ($p['upper_bound'] ? __('pms.fidelio_sync.remaining_upper', ['count' => $fmt($p['remaining'])]) : $fmt($p['remaining']))]) }}
                                · {{ __('pms.fidelio_sync.current_size', ['count' => $fmt($c->batch_size)]) }}</div>
                            @if ($p['next_at'] && ! $blocked)
                                <div data-sync-next>{{ __('pms.fidelio_sync.next_batch', ['at' => $p['next_at']->format('H:i')]) }}</div>
                            @endif
                            @if ($settings['lock_busy_entity'] === $entity && $settings['lock_busy_since'] && $c->status === 'active'
                                && \Illuminate\Support\Carbon::parse($settings['lock_busy_since'])->lte(now()->subMinutes(\App\Domain\Migration\Sync\FidelioSyncService::LOCK_BUSY_NOTICE_MINUTES)))
                                {{-- Sırası gelmiş parti kilidi dolu buluyor: hata değil, neden ve en geç ne zaman (ölen sürecin kilidi kendiliğinden düşer) --}}
                                <div class="text-amber-800" data-sync-lock-busy="{{ $entity }}">{{ __('pms.fidelio_sync.lock_busy', ['since' => \Illuminate\Support\Carbon::parse($settings['lock_busy_since'])->format('H:i'),
                                    'minutes' => intdiv(\App\Domain\Migration\Sync\FidelioSyncService::LOCK_SECONDS, 60)]) }}</div>
                            @endif
                            <div class="text-muted">{{ __('pms.fidelio_sync.counts', ['processed' => $fmt($c->processed), 'created' => $fmt($c->created), 'updated' => $fmt($c->updated),
                                'skipped' => $fmt($c->skipped), 'failed' => $fmt($c->failed)]) }} · {{ __('pms.fidelio_sync.batches', ['count' => $fmt($c->batches)]) }}</div>
                            <div class="text-muted">{{ __('pms.fidelio_sync.imported_'.$entity, ['count' => $fmt($imported[$entity])]) }}</div>
                            @if ($entity === 'profiles')
                                <div class="text-muted" data-sync-details>{{ __('pms.fidelio_sync.detail_counts', ['links' => $fmt($detailCounts['links']), 'cards' => $fmt($detailCounts['cards']),
                                    'documents' => $fmt($detailCounts['documents']), 'stats' => $fmt($detailCounts['stats'])]) }}</div>
                            @endif
                            <div>{{ __('pms.fidelio_sync.phase') }}: {{ __('pms.fidelio_sync.phases.'.$c->phase) }}
                                · {{ __('pms.fidelio_sync.oldest') }}: <b data-sync-oldest>{{ $p['oldest'] ? \Illuminate\Support\Carbon::parse($p['oldest'])->format('d.m.Y') : '—' }}</b></div>
                            <div data-sync-window="{{ $c->strategy }}">{{ __('pms.fidelio_sync.strategies.'.$c->strategy) }}:
                                @if ($c->phase === 'in_house')
                                    {{ __('pms.fidelio_sync.window_in_house', ['days' => $c->in_house_days, 'count' => $c->in_house_ids !== null ? count((array) json_decode($c->in_house_ids, true)) : '—']) }}
                                @elseif ($c->phase === 'dated')
                                    {{ __('pms.fidelio_sync.window_date', ['to' => $c->window_to ? \Illuminate\Support\Carbon::parse($c->window_to)->format('d.m.Y') : '—', 'days' => $c->window_days]) }}
                                @elseif ($c->phase !== 'in_house')
                                    {{ __('pms.fidelio_sync.window_id', ['start' => $c->start_id ?? '—', 'upper' => $c->last_id ?? '—', 'span' => $fmt($c->span)]) }}@if ($c->floor_id) · {{ __('pms.fidelio_sync.floor', ['id' => $c->floor_id]) }}@endif
                                @endif
                                @if ($c->last_window_ms !== null)
                                    · <span data-sync-window-ms>{{ __('pms.fidelio_sync.window_ms', ['ms' => $fmt($c->last_window_ms), 'avg' => $fmt($p['window_ms_avg'])]) }}</span>
                                @endif
                            </div>
                            <div data-sync-size>{{ __('pms.fidelio_sync.current_size', ['count' => $fmt($c->batch_size)]) }}
                                <span @class(['font-semibold', 'text-ok' => $c->trend === 'up', 'text-danger' => $c->trend === 'down', 'text-muted' => $c->trend !== 'up' && $c->trend !== 'down'])
                                      data-sync-trend="{{ $c->trend ?? 'same' }}" title="{{ __('pms.fidelio_sync.trend.'.($c->trend ?? 'same')) }}">{{ ['up' => '↑', 'down' => '↓'][$c->trend] ?? '=' }}</span>
                                · {{ $c->adaptive ? __('pms.fidelio_sync.adaptive_on', ['min' => $c->min_batch, 'max' => $c->max_batch]) : __('pms.fidelio_sync.adaptive_off') }}
                                · {{ __('pms.fidelio_sync.every_n', ['minutes' => $c->every_minutes]) }}</div>
                            <div>{{ __('pms.fidelio_sync.per_hour', ['count' => $fmt($p['per_hour'])]) }}
                                @if ($p['measured_per_hour']) · <span class="text-muted">{{ __('pms.fidelio_sync.measured', ['count' => $fmt($p['measured_per_hour'])]) }}</span>@endif</div>
                            @if ($p['eta_hours'] !== null)
                                @php
                                    $u = $p['upper_bound'] ? '_upper' : '';
                                @endphp
                                <div data-sync-eta>{{ $p['eta_hours'] > 48 ? __('pms.fidelio_sync.eta_days'.$u, ['days' => number_format($p['eta_hours'] / 24, 1, ',', '.')])
                                    : __('pms.fidelio_sync.eta'.$u, ['hours' => number_format($p['eta_hours'], 1, ',', '.')]) }}
                                    @if ($p['from_ids'])<span class="text-muted">({{ __($p['upper_bound'] ? 'pms.fidelio_sync.eta_from_ids_upper' : 'pms.fidelio_sync.eta_from_ids', ['count' => $fmt($p['remaining'])]) }})</span>@endif</div>
                            @endif
                            @if ($c->last_run_at)
                                {{-- af: son parti hata verdiyse / yarıda kaldıysa sonucu ve gerçekten yazılan kayıt sayısı --}}
                                @php $lastResult = in_array($row->batches->first()?->result, ['failed', 'aborted'], true) ? $row->batches->first()->result : null; @endphp
                                <div @class(['text-danger' => $lastResult]) data-sync-last-batch="{{ $lastResult ?? 'ok' }}">{{ $lastResult
                                    ? __('pms.fidelio_sync.last_batch_bad', ['at' => $at($c->last_run_at), 'result' => __('pms.fidelio_sync.batch_results.'.$lastResult), 'rows' => $fmt($c->last_rows), 'seconds' => number_format(((int) $c->last_duration_ms) / 1000, 1, ',', '.')])
                                    : __('pms.fidelio_sync.last_batch', ['at' => $at($c->last_run_at), 'rows' => $fmt($c->last_rows), 'seconds' => number_format(((int) $c->last_duration_ms) / 1000, 1, ',', '.')]) }}</div>
                            @endif
                            @if ($c->last_note)<div class="text-amber-800" data-sync-note>{{ \App\Domain\Migration\Center\MigrationNote::render($c->last_note) }}</div>@endif
                            @if ($c->last_error)
                                <div class="text-danger break-all" data-sync-error>{{ __('pms.fidelio_sync.last_error', ['count' => $c->failures_in_row, 'max' => $max]) }}: {{ \App\Domain\Migration\Center\MigrationNote::render($c->last_error) }}</div>
                            @endif
                            @if ($c->status === 'paused')<div class="text-danger">{{ __('pms.fidelio_sync.paused_hint', ['max' => $max]) }}</div>@endif
                            @if ($d)
                                <div class="text-muted">{{ __('pms.fidelio_sync.details') }}:
                                    @foreach (['guests', 'profiles_fetched', 'nights', 'tc_added', 'nationality_set', 'links_added', 'link_profiles_fetched', 'cards_added', 'cards_taken', 'cards_truncated', 'stats_profiles'] as $k)@if (! empty($d[$k]))<span class="whitespace-nowrap">{{ __('pms.fidelio_sync.detail.'.$k, ['count' => $fmt($d[$k])]) }}</span> @endif @endforeach
                                    @foreach (['identities_error', 'links_error', 'cards_error', 'stats_error'] as $k)@if (! empty($d[$k]))<span class="text-danger">{{ __('pms.fidelio_sync.detail.'.$k, ['count' => $d[$k]]) }}</span> @endif @endforeach
                                    {{-- Atlama nedeni ekranın dilinde: Fidelio çıkmış durumları (5, 6, 9) "çıkmış", bilinmeyen durum kodu numarasıyla --}}
                                    @foreach ($d['skipped'] ?? [] as $why => $n)<span class="whitespace-nowrap">{{ __('pms.fidelio_sync.skipped', ['count' => $n,
                                        'reason' => in_array($why, ['status_5', 'status_6', 'status_9'], true) ? __('pms.fidelio_sync.skip_reasons.checked_out')
                                            : (str_starts_with((string) $why, 'status_') ? __('pms.fidelio_sync.skip_reasons.status', ['code' => substr((string) $why, 7)])
                                            : (\Illuminate\Support\Facades\Lang::has('pms.fidelio_sync.skip_reasons.'.$why) ? __('pms.fidelio_sync.skip_reasons.'.$why) : $why))]) }}</span> @endforeach
                                    @if (! empty($d['double_booked']))<span class="whitespace-nowrap text-amber-800" data-sync-double="{{ $d['double_booked'] }}">{{ __('pms.fidelio_sync.detail.double_booked', ['count' => $d['double_booked']]) }}</span> @endif
                                    @foreach ($d['missing_codes'] ?? [] as $kind => $codes)<span class="whitespace-nowrap text-danger">{{ __('pms.fidelio_sync.missing', ['kind' => \Illuminate\Support\Facades\Lang::has('pms.migration.missing.kinds.'.$kind) ? __('pms.migration.missing.kinds.'.$kind) : $kind,
                                        'codes' => implode(', ', array_keys((array) $codes))]) }}</span> @endforeach
                                </div>
                            @endif
                        </div>
                        <form method="POST" action="{{ route('setup.fidelio-sync.entity', $entity) }}" class="grid grid-cols-2 gap-x-3 gap-y-2 content-start" data-sync-settings="{{ $entity }}">
                            @csrf
                            <div class="col-span-2 font-semibold">{{ __('pms.fidelio_sync.settings') }}</div>
                            <label class="col-span-2 flex items-center gap-2"><input type="checkbox" name="adaptive" value="1" @checked($c->adaptive)> {{ __('pms.fidelio_sync.adaptive') }}</label>
                            <div><label class="field-label" for="{{ $entity }}-start_batch">{{ __('pms.fidelio_sync.start_batch') }}</label>
                                <input id="{{ $entity }}-start_batch" name="start_batch" value="{{ old('start_batch', $c->start_batch) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-step">{{ __('pms.fidelio_sync.step') }}</label>
                                <input id="{{ $entity }}-step" name="step" value="{{ old('step', $c->step) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-min_batch">{{ __('pms.fidelio_sync.min_batch') }}</label>
                                <input id="{{ $entity }}-min_batch" name="min_batch" value="{{ old('min_batch', $c->min_batch) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-max_batch">{{ __('pms.fidelio_sync.max_batch') }}</label>
                                <input id="{{ $entity }}-max_batch" name="max_batch" value="{{ old('max_batch', $c->max_batch) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-target_seconds">{{ __('pms.fidelio_sync.target_seconds') }}</label>
                                <input id="{{ $entity }}-target_seconds" name="target_seconds" value="{{ old('target_seconds', $c->target_seconds) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-slow_seconds">{{ __('pms.fidelio_sync.slow_seconds') }}</label>
                                <input id="{{ $entity }}-slow_seconds" name="slow_seconds" value="{{ old('slow_seconds', $c->slow_seconds) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-every_minutes">{{ __('pms.fidelio_sync.every_minutes') }}</label>
                                <input id="{{ $entity }}-every_minutes" name="every_minutes" value="{{ old('every_minutes', $c->every_minutes) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-min_every_minutes">{{ __('pms.fidelio_sync.min_every_minutes') }}</label>
                                <input id="{{ $entity }}-min_every_minutes" name="min_every_minutes" value="{{ old('min_every_minutes', $c->min_every_minutes) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-strategy">{{ __('pms.fidelio_sync.strategy') }}</label>
                                <select id="{{ $entity }}-strategy" name="strategy" class="input">@foreach (\App\Domain\Migration\Sync\FidelioSyncService::STRATEGIES as $st)
                                    <option value="{{ $st }}" @selected(old('strategy', $c->strategy) === $st)>{{ __('pms.fidelio_sync.strategies.'.$st) }}</option>@endforeach</select></div>
                            <div><label class="field-label" for="{{ $entity }}-start_id">{{ __('pms.fidelio_sync.start_id') }}</label>
                                <input id="{{ $entity }}-start_id" name="start_id" value="{{ old('start_id', $c->start_id) }}" inputmode="numeric" class="input" placeholder="MAX"></div>
                            <div><label class="field-label" for="{{ $entity }}-span">{{ __('pms.fidelio_sync.span') }}</label>
                                <input id="{{ $entity }}-span" name="span" value="{{ old('span', $c->span) }}" inputmode="numeric" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-start_date">{{ __('pms.fidelio_sync.start_date') }}</label>
                                <input id="{{ $entity }}-start_date" name="start_date" type="date" value="{{ old('start_date', $c->start_date ? substr((string) $c->start_date, 0, 10) : '') }}" class="input"></div>
                            <div><label class="field-label" for="{{ $entity }}-window_days">{{ __('pms.fidelio_sync.window_days') }}</label>
                                <input id="{{ $entity }}-window_days" name="window_days" value="{{ old('window_days', $c->window_days) }}" inputmode="numeric" class="input"></div>
                            @if ($entity === 'reservations')
                                <div><label class="field-label" for="{{ $entity }}-in_house_days">{{ __('pms.fidelio_sync.in_house_days') }}</label>
                                    <input id="{{ $entity }}-in_house_days" name="in_house_days" value="{{ old('in_house_days', $c->in_house_days) }}" inputmode="numeric" class="input"></div>
                            @endif
                            <div class="col-span-2"><label class="field-label" for="{{ $entity }}-stop">{{ __('pms.fidelio_sync.stop_at') }}</label>
                                <input id="{{ $entity }}-stop" name="stop_at" type="date" value="{{ $c->stop_at ? substr((string) $c->stop_at, 0, 10) : '' }}" class="input"></div>
                            <div class="col-span-2 flex items-end gap-2">
                                <div><label class="field-label" for="{{ $entity }}-qf">{{ __('pms.fidelio_sync.quiet_from') }}</label>
                                    <input id="{{ $entity }}-qf" name="quiet_from" type="time" value="{{ $c->quiet_from }}" class="input"></div>
                                <span class="pb-2">{{ __('pms.fidelio_sync.quiet_to') }}</span>
                                <div><label class="field-label sr-only" for="{{ $entity }}-qt">{{ __('pms.fidelio_sync.quiet_to') }}</label>
                                    <input id="{{ $entity }}-qt" name="quiet_to" type="time" value="{{ $c->quiet_to }}" class="input"></div>
                            </div>
                            <p class="col-span-2 text-muted">{{ __('pms.fidelio_sync.adaptive_hint') }} {{ __('pms.fidelio_sync.window_hint') }} {{ __('pms.fidelio_sync.stop_at_hint') }} {{ __('pms.fidelio_sync.quiet_hint') }}</p>
                            <div class="col-span-2"><button class="btn">{{ __('pms.fidelio_sync.save_entity') }}</button></div>
                        </form>
                    </div>
                                    @if ($row->batches->isNotEmpty())
                        <div class="px-3 pb-3 overflow-x-auto" data-sync-batches="{{ $entity }}">
                            <div class="font-semibold text-[12px] mb-1">{{ __('pms.fidelio_sync.batches_title', ['count' => $row->batches->count()]) }}</div>
                            <table class="w-full text-[12px] tabular-nums">
                                <thead class="text-muted"><tr>
                                    @foreach (['at', 'range', 'read', 'created', 'updated', 'failed', 'read_ms', 'total_ms', 'result'] as $col)
                                        <th class="text-left font-normal pr-3 whitespace-nowrap">{{ __('pms.fidelio_sync.batch_cols.'.$col) }}</th>
                                    @endforeach
                                </tr></thead>
                                <tbody>
                                    @foreach ($row->batches as $b)
                                        <tr class="border-t border-line" data-sync-batch-row="{{ $b->result }}">
                                            <td class="pr-3 whitespace-nowrap">{{ $at($b->finished_at) }}</td>
                                            <td class="pr-3 whitespace-nowrap">{{ $b->id_from !== null ? $b->id_from.' – '.$b->id_to : '—' }}</td>
                                            <td class="pr-3">{{ $fmt($b->rows_read) }}</td>
                                            <td class="pr-3">{{ $fmt($b->created) }}</td>
                                            <td class="pr-3">{{ $fmt($b->updated) }}</td>
                                            <td @class(['pr-3', 'text-danger' => $b->failed > 0])>{{ $fmt($b->failed) }}</td>
                                            <td class="pr-3">{{ number_format($b->read_ms / 1000, 1, ',', '.') }}</td>
                                            <td class="pr-3">{{ number_format($b->total_ms / 1000, 1, ',', '.') }}</td>
                                            <td @class(['text-danger' => in_array($b->result, ['failed', 'aborted'], true)]) title="{{ \App\Domain\Migration\Center\MigrationNote::render($b->note) }}">{{ __('pms.fidelio_sync.batch_results.'.$b->result) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>
            @endforeach

            <div class="grid gap-4 xl:grid-cols-2 max-w-6xl">
                <form method="POST" action="{{ route('setup.fidelio-sync.save') }}" class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start" data-sync-connection>
                    @csrf
                    <div class="col-span-2 font-semibold text-[13px]">{{ __('pms.fidelio_sync.connection') }}</div>
                    {{-- Bağlantı bilgileri Bağlantı sekmesinde (sunucu, servis adı, kullanıcı, şifre; ODBC seçeneği) --}}
                    <p class="col-span-2 text-[12px]" data-sync-connection-summary>{{ ($settings['driver'] ?? 'jdbc') === 'odbc' ? 'ODBC · '.($settings['dsn'] ?: '—')
                        : 'Oracle JDBC · '.($settings['host'] ? $settings['host'].':'.$settings['port'].' / '.$settings['service'] : '—') }}
                        · <a href="{{ route('setup.fidelio-sync.connection') }}" class="text-brand-600 underline">{{ __('pms.fidelio_sync.edit_connection') }}</a></p>
                    <label class="col-span-2 flex items-center gap-2"><input type="checkbox" name="auto" value="1" @checked($v('auto'))> {{ __('pms.fidelio_sync.auto') }}</label>
                    <label class="flex items-center gap-2"><input type="checkbox" name="with_cancelled" value="1" @checked($v('with_cancelled'))> {{ __('pms.fidelio_sync.with_cancelled') }}</label>
                    <div class="flex items-center gap-2"><label class="field-label !mb-0" for="balance_code">{{ __('pms.fidelio_sync.balance_code') }}</label>
                        <input id="balance_code" name="balance_code" value="{{ $v('balance_code') }}" maxlength="10" class="input !w-20"></div>
                    <div class="col-span-2 flex items-center gap-2"><button class="btn btn-primary">{{ __('pms.common.save') }}</button>
                        <button class="btn" formaction="{{ route('setup.fidelio-sync.trial') }}" formnovalidate data-sync-trial>{{ __('pms.fidelio_sync.trial') }}</button></div>
                    <p class="col-span-2 text-[12px] text-muted">{{ __('pms.fidelio_sync.test_hint') }}</p>
                </form>

                {{-- Tamamlama imleci: aktarılmış profillere kimlik bildirimi, bağ, kart (profiller yeniden okunmaz; docs/06 §6.10) --}}
                <div class="win !min-h-fit p-3 flex flex-col gap-2" data-completion="{{ $completion['status'] }}">
                    <div class="font-semibold text-[13px]">{{ __('pms.fidelio_completion.title') }}
                        <span class="{{ $completion['status'] === 'paused' ? 'text-danger' : 'text-muted' }}">— {{ __('pms.fidelio_completion.states.'.$completion['status']) }}</span></div>
                    <p class="text-[12px] text-muted">{{ __('pms.fidelio_completion.hint') }}</p>
                    <p class="text-[12px]" data-completion-progress>{{ __('pms.fidelio_completion.progress', ['done' => $fmt($completionProgress['total'] - $completionProgress['left']),
                        'total' => $fmt($completionProgress['total']), 'filled' => $fmt($completion['filled']), 'tc' => $fmt($completion['tc_added']), 'links' => $fmt($completion['links_added']),
                        'cards' => $fmt($completion['cards_added'])]) }}@if ($completion['last_run_at']) · {{ $at($completion['last_run_at']) }}@endif</p>
                    <p class="text-[12px]" data-completion-reservations>{{ __('pms.fidelio_completion.progress_reservations', ['done' => $fmt($completionProgress['reservations'] - $completionProgress['reservations_left']),
                        'total' => $fmt($completionProgress['reservations']), 'promotions' => $fmt($completion['promotions_added']), 'virtual' => $fmt($completion['virtual_added']),
                        'inventory' => $fmt($completion['inventory_written']), 'days' => $fmt($completion['days_read'])]) }}</p>
                    @php
                        // Geçiş provası: tamamlama bir aşamayı geçtikten / bittikten sonra gelen kayıtlar (Yenileri al, Yeniden başlat, canlı eşitleme)
                        // bu turda işlenmez; kart "Bitti" derken kaç kaydın beklediği ve ne zaman işleneceği yazar
                        $behindProfiles = ($completion['status'] === 'done' || $completion['phase'] !== 'profiles') ? (int) $completionProgress['left'] : 0;
                        $behindReservations = ($completion['status'] === 'done' || in_array($completion['phase'], ['history', 'inventory'], true)) ? (int) $completionProgress['reservations_left'] : 0;
                    @endphp
                    @if ($completion['status'] !== 'idle' && ($behindProfiles > 0 || $behindReservations > 0))
                        <p class="text-[12px] text-amber-800" data-completion-behind="{{ $behindProfiles }}/{{ $behindReservations }}">{{ __('pms.fidelio_completion.behind',
                            ['profiles' => $fmt($behindProfiles), 'reservations' => $fmt($behindReservations)]) }}</p>
                    @endif
                    <p class="text-[12px]" data-completion-history>{{ __('pms.fidelio_completion.progress_history', ['count' => $completion['history_processed']]) }}</p>
                    @if ($completion['status'] === 'running' || $completion['status'] === 'paused')
                        <p class="text-[12px] text-muted" data-completion-phase="{{ $completion['phase'] }}">{{ __('pms.fidelio_completion.phase', ['phase' => __('pms.fidelio_completion.phases.'.$completion['phase'])]) }}</p>
                        @if ($completion['phase'] === 'reservations' && $completion['waiting'])
                            <p class="text-[12px] text-amber-800" data-completion-waiting>{{ __('pms.fidelio_completion.waiting_reservations') }}</p>
                        @endif
                    @endif
                    @if ($completion['last_error'])
                        <p class="text-danger text-[12px]" data-completion-error>{{ \App\Domain\Migration\Center\MigrationNote::render((string) $completion['last_error']) }}</p>
                    @endif
                    @foreach ((array) $completion['notes'] as $note)
                        <p class="text-[12px] text-muted">{{ \App\Domain\Migration\Center\MigrationNote::render((string) $note) }}</p>
                    @endforeach
                    <div class="flex items-center gap-2">
                        @if (in_array($completion['status'], ['idle', 'done'], true))
                            <form method="POST" action="{{ route('setup.fidelio-sync.completion', 'start') }}">@csrf<button class="btn btn-primary !h-7">{{ __('pms.fidelio_completion.start') }}</button></form>
                        @elseif ($completion['status'] === 'running')
                            <form method="POST" action="{{ route('setup.fidelio-sync.completion', 'pause') }}">@csrf<button class="btn !h-7">{{ __('pms.fidelio_sync.pause') }}</button></form>
                        @else
                            {{-- Hatayla duran (üst üste MAX_FAILURES hata) "Tekrar dene", elle duraklatılan "Sürdür" --}}
                            <form method="POST" action="{{ route('setup.fidelio-sync.completion', 'resume') }}">@csrf<button class="btn btn-primary !h-7" data-completion-resume>{{ __((int) $completion['failures'] >= \App\Domain\Migration\Sync\FidelioCompletion::MAX_FAILURES ? 'pms.fidelio_sync.resume' : 'pms.fidelio_sync.continue') }}</button></form>
                        @endif
                        @if ($completion['status'] !== 'idle')
                            <form method="POST" action="{{ route('setup.fidelio-sync.completion', 'restart') }}" onsubmit="return confirm(@js(__('pms.fidelio_completion.restart_confirm')))">@csrf
                                <button class="btn !h-7">{{ __('pms.fidelio_completion.restart') }}</button></form>
                        @endif
                    </div>
                </div>

                {{-- Folyo arşivi imleci: bütün folyo hareketleri ve gece geliri salt okunur arşive (RS PMS folyosuna karışmaz; docs/06 §6.11) --}}
                @php $pct = fn ($v) => \App\Domain\Migration\Sync\FidelioFolioArchive::percent((float) $v); @endphp
                <div class="win !min-h-fit p-3 flex flex-col gap-2" data-folio="{{ $folio['status'] }}">
                    <div class="font-semibold text-[13px]">{{ __('pms.fidelio_folio.title') }}
                        <span class="{{ $folio['status'] === 'paused' ? 'text-danger' : 'text-muted' }}">— {{ __('pms.fidelio_folio.states.'.$folio['status']) }}</span></div>
                    <p class="text-[12px] text-muted">{{ __('pms.fidelio_folio.hint') }}</p>
                    <p class="text-[12px]" data-folio-progress>{{ __('pms.fidelio_folio.progress', ['postings' => number_format($folioProgress['postings'], 0, ',', '.'),
                        'revenue' => number_format($folioProgress['revenue'], 0, ',', '.'), 'p1' => $pct($folioProgress['percent']['postings']), 'p2' => $pct($folioProgress['percent']['revenue']),
                        'p3' => $pct($folioProgress['percent']['revenue_fa']), 'p4' => $pct($folioProgress['percent']['revenue_none']), 'removed' => number_format($folioProgress['removed'], 0, ',', '.')]) }}@if ($folio['status'] === 'running') · {{ __('pms.fidelio_folio.phases.'.$folio['phase']) }}@endif
                        @if ($folio['last_run_at']) · {{ $at($folio['last_run_at']) }}@endif</p>
                    @if ((float) ($folio['run_seconds'] ?? 0) > 0)
                        <p class="text-[12px] text-muted" data-folio-rate>{{ __('pms.fidelio_folio.rate', ['rows' => number_format((int) $folio['run_rows'], 0, ',', '.'),
                            'seconds' => round((float) $folio['run_seconds']), 'per_minute' => number_format((int) round((int) $folio['run_rows'] * 60 / max(1, (float) $folio['run_seconds'])), 0, ',', '.')]) }}</p>
                    @endif
                    @if ($folioBlocker && $folio['status'] !== 'running')
                        <p class="text-[12px] text-muted" data-folio-blocker>{{ __($folioBlocker) }}</p>
                    @endif
                    @if ($folio['last_error'])
                        <p class="text-danger text-[12px]" data-folio-error>{{ \App\Domain\Migration\Center\MigrationNote::render((string) $folio['last_error']) }}</p>
                    @endif
                    @foreach ((array) $folio['notes'] as $note)
                        <p class="text-[12px] text-muted">{{ \App\Domain\Migration\Center\MigrationNote::render((string) $note) }}</p>
                    @endforeach
                    <div class="flex items-center gap-2">
                        @if (in_array($folio['status'], ['idle', 'done'], true))
                            <form method="POST" action="{{ route('setup.fidelio-sync.folio', 'start') }}">@csrf<button class="btn btn-primary !h-7" @disabled($folioBlocker)>{{ __('pms.fidelio_folio.start') }}</button></form>
                        @elseif ($folio['status'] === 'running')
                            <form method="POST" action="{{ route('setup.fidelio-sync.folio', 'pause') }}">@csrf<button class="btn !h-7">{{ __('pms.fidelio_sync.pause') }}</button></form>
                        @else
                            <form method="POST" action="{{ route('setup.fidelio-sync.folio', 'resume') }}">@csrf<button class="btn btn-primary !h-7" @disabled($folioBlocker) data-folio-resume>{{ __((int) $folio['failures'] >= \App\Domain\Migration\Sync\FidelioFolioArchive::MAX_FAILURES ? 'pms.fidelio_sync.resume' : 'pms.fidelio_sync.continue') }}</button></form>
                        @endif
                        @if ($folio['status'] !== 'idle')
                            <form method="POST" action="{{ route('setup.fidelio-sync.folio', 'restart') }}" onsubmit="return confirm(@js(__('pms.fidelio_folio.restart_confirm')))">@csrf
                                <button class="btn !h-7" @disabled($folioBlocker)>{{ __('pms.fidelio_folio.restart') }}</button></form>
                        @endif
                    </div>
                </div>

                {{-- Geçiş gecesi açık bakiyeleri: en altta, yalnız geçiş gecesi koşullarında açık (FidelioBalancesGate; docs/28 §28.8) --}}
                <form method="POST" action="{{ route('setup.fidelio-sync.balances') }}" class="win !min-h-fit p-3 flex flex-col gap-2" data-sync-balances
                      onsubmit="return confirm(@js(__('pms.fidelio_sync.balances_confirm')))">
                    @csrf
                    <div class="font-semibold text-[13px]">{{ __('pms.fidelio_sync.balances') }}</div>
                    <p class="text-[12px] text-muted">{{ __('pms.fidelio_sync.balances_hint', ['code' => $settings['balance_code']]) }}</p>
                    @if ($balances)
                        <p class="text-[12px]">{{ __('pms.fidelio_sync.balances_last', ['at' => $at($balances['at']), 'windows' => $balances['windows'] ?? 0,
                            'posted' => $balances['posted'] ?? 0, 'fidelio' => $money($balances['fidelio_balance'] ?? 0), 'imported' => $money($balances['imported_balance'] ?? 0), 'failed' => $balances['failed'] ?? 0]) }}</p>
                        @if (($balances['skipped_reservations'] ?? 0) > 0)
                            <p class="text-danger text-[12px]" data-balances-skipped="{{ $balances['skipped_reservations'] }}">{{ $skippedText($balances) }}</p>
                        @endif
                    @endif
                    @if ($balancesBlocker)
                        <p class="text-amber-800 text-[12px]" data-balances-blocker>{{ $balancesBlocker }}</p>
                    @endif
                    <div><button class="btn" @disabled($balancesBlocker)>{{ __('pms.fidelio_sync.balances_run') }}</button></div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
