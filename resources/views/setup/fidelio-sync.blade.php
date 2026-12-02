@extends('layouts.app')
@section('title', __('pms.fidelio_sync.title'))
@section('content')
{{-- Ayarlar → Fidelio aktarımı: ODBC bağlantısı, yarım aylık dilimlerle profil ve rezervasyon aktarımı, geçiş gecesi bakiyeler (docs/06-fidelio-gecis.md §6.6) --}}
@php
    $v = fn (string $f) => old($f, $settings[$f] ?? null);
    $fmt = fn ($n) => number_format((int) $n, 0, ',', '.');
    $money = fn ($n) => number_format((float) $n, 2, ',', '.');
    $period = fn ($c) => $c->period_from
        ? \Illuminate\Support\Carbon::parse($c->period_from)->format('d.m.Y').' – '.\Illuminate\Support\Carbon::parse($c->period_to)->subDay()->format('d.m.Y')
        : __('pms.fidelio_sync.undated_'.$c->entity);
    $bd = \Illuminate\Support\Carbon::parse($businessDate);
    $planDefaults = [
        'profiles' => [($chunks['profiles'] ?? collect())->whereNotNull('period_from')->first()?->period_from ?? '2010-01-01', $bd->toDateString()],
        'reservations' => [$bd->toDateString(), $bd->copy()->addMonths(24)->toDateString()],
    ];
    $entity = old('entity', ($chunks['profiles'] ?? collect())->isNotEmpty() ? 'reservations' : 'profiles');
    $balances = $settings['balances_result'];
    $planJs = array_map(fn ($d) => [substr($d[0], 0, 7), substr($d[1], 0, 7)], $planDefaults);
    $undatedJs = ['profiles' => __('pms.fidelio_sync.include_undated_profiles'), 'reservations' => __('pms.fidelio_sync.include_undated_reservations')];
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.fidelio_sync.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.fidelio_sync.subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-4">
            @if ($errors->any())<div class="flash flash-error max-w-6xl" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
            @unless ($odbc)<div class="flash flash-error max-w-6xl" data-no-odbc>{{ __('pms.fidelio_sync.no_odbc') }}</div>@endunless

            <div class="flex flex-wrap items-center gap-3 text-[13px]" data-sync-status>
                <span @class(['rounded px-2 py-0.5 font-semibold', 'bg-ok/15 text-ok' => $settings['auto'], 'bg-panel text-muted' => ! $settings['auto']])>
                    {{ $settings['auto'] ? __('pms.fidelio_sync.auto_on', ['minutes' => $settings['every_minutes']]) : __('pms.fidelio_sync.auto_off') }}</span>
                <span class="text-muted">{{ __('pms.fidelio_sync.last_run') }}: {{ $settings['last_run_at'] ? \Illuminate\Support\Carbon::parse($settings['last_run_at'])->format('d.m.Y H:i') : '—' }}</span>
                @if ($settings['fidelio_closed_date'])
                    <span class="text-muted">· {{ __('pms.fidelio_sync.closed_date') }}: {{ \Illuminate\Support\Carbon::parse($settings['fidelio_closed_date'])->format('d.m.Y') }}</span>
                @endif
                @if ($next)
                    <form method="POST" action="{{ route('setup.fidelio-sync.run') }}" class="ml-auto">@csrf
                        <button class="btn btn-primary">{{ __('pms.fidelio_sync.run_next', ['entity' => __('pms.fidelio_sync.entities.'.$next->entity), 'period' => $period($next)]) }}</button></form>
                @endif
            </div>
            <div class="grid gap-2 sm:grid-cols-2 max-w-6xl text-[12px]" data-sync-totals>
                @foreach ($totals as $e => $t)
                    <div class="rounded border border-line bg-surface p-2" data-entity="{{ $e }}"><b class="text-[13px]">{{ __('pms.fidelio_sync.entities.'.$e) }}</b>
                        · {{ __('pms.fidelio_sync.progress', ['done' => $t['done'], 'all' => $t['all']]) }}
                        <div class="text-muted">{{ __('pms.fidelio_sync.counts', ['read' => $fmt($t['read']), 'created' => $fmt($t['created']), 'updated' => $fmt($t['updated']), 'failed' => $fmt($t['failed'])]) }}
                            · {{ __('pms.fidelio_sync.imported_'.$e, ['count' => $fmt($imported[$e])]) }}</div></div>
                @endforeach
            </div>

            <div class="grid gap-4 xl:grid-cols-2 max-w-6xl">
                <form method="POST" action="{{ route('setup.fidelio-sync.save') }}" class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start" data-sync-connection>
                    @csrf
                    <div class="col-span-2 font-semibold text-[13px]">{{ __('pms.fidelio_sync.connection') }}</div>
                    <div class="col-span-2"><label class="field-label" for="dsn">{{ __('pms.fidelio_sync.dsn') }}</label>
                        <input id="dsn" name="dsn" value="{{ $v('dsn') }}" maxlength="500" class="input font-mono" placeholder="FIDELIO">
                        <p class="text-[12px] text-muted mt-1">{{ __('pms.fidelio_sync.dsn_hint') }}</p></div>
                    <div><label class="field-label" for="username">{{ __('pms.fidelio_sync.username') }}</label>
                        <input id="username" name="username" value="{{ $v('username') }}" maxlength="100" class="input" autocomplete="off"></div>
                    <div><label class="field-label" for="password">{{ __('pms.fidelio_sync.password') }}</label>
                        <input id="password" name="password" type="password" maxlength="200" class="input" autocomplete="new-password"
                               placeholder="{{ $settings['password'] ? __('pms.fidelio_sync.password_kept') : '' }}"></div>
                    <div><label class="field-label" for="schema">{{ __('pms.fidelio_sync.schema') }}</label>
                        <input id="schema" name="schema" value="{{ $v('schema') }}" maxlength="30" class="input font-mono"></div>
                    <div><label class="field-label" for="encoding">{{ __('pms.fidelio_sync.encoding') }}</label>
                        <select id="encoding" name="encoding" class="input">@foreach (['auto', 'UTF-8', 'Windows-1254'] as $e)<option value="{{ $e }}" @selected($v('encoding') === $e)>{{ $e === 'auto' ? __('pms.fidelio_sync.encoding_auto') : $e }}</option>@endforeach</select></div>
                    <label class="flex items-center gap-2"><input type="checkbox" name="auto" value="1" @checked($v('auto'))> {{ __('pms.fidelio_sync.auto') }}</label>
                    <div class="flex items-center gap-2"><label class="field-label !mb-0" for="every_minutes">{{ __('pms.fidelio_sync.every') }}</label>
                        <input id="every_minutes" name="every_minutes" value="{{ $v('every_minutes') }}" inputmode="numeric" class="input !w-20"> {{ __('pms.fidelio_sync.minutes') }}</div>
                    <label class="flex items-center gap-2"><input type="checkbox" name="with_cancelled" value="1" @checked($v('with_cancelled'))> {{ __('pms.fidelio_sync.with_cancelled') }}</label>
                    <div class="flex items-center gap-2"><label class="field-label !mb-0" for="balance_code">{{ __('pms.fidelio_sync.balance_code') }}</label>
                        <input id="balance_code" name="balance_code" value="{{ $v('balance_code') }}" maxlength="10" class="input !w-20"></div>
                    <div class="col-span-2 flex items-center gap-2"><button class="btn btn-primary">{{ __('pms.common.save') }}</button>
                        <button class="btn" formaction="{{ route('setup.fidelio-sync.test') }}" formnovalidate>{{ __('pms.fidelio_sync.test') }}</button></div>
                    <p class="col-span-2 text-[12px] text-muted">{{ __('pms.fidelio_sync.test_hint') }}</p>
                </form>

                <div class="flex flex-col gap-4">
                    <form method="POST" action="{{ route('setup.fidelio-sync.plan') }}" class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start" data-sync-plan>
                        @csrf
                        <div class="col-span-2 font-semibold text-[13px]">{{ __('pms.fidelio_sync.plan') }}</div>
                        <p class="col-span-2 text-[12px] text-muted">{{ __('pms.fidelio_sync.plan_hint') }}</p>
                        <div class="col-span-2"><label class="field-label" for="entity">{{ __('pms.fidelio_sync.entity') }}</label>
                            <select id="entity" name="entity" class="input" onchange="const d = JSON.parse(this.dataset.defaults)[this.value]; this.form.from.value = d[0]; this.form.to.value = d[1]; document.getElementById('undated-label').textContent = JSON.parse(this.dataset.undated)[this.value]"
                                    data-defaults="{{ json_encode($planJs) }}" data-undated="{{ json_encode($undatedJs) }}">
                                @foreach (\App\Domain\Migration\Sync\FidelioSyncService::ENTITIES as $e)<option value="{{ $e }}" @selected($entity === $e)>{{ __('pms.fidelio_sync.entities.'.$e) }} — {{ __('pms.fidelio_sync.by.'.$e) }}</option>@endforeach
                            </select></div>
                        <div><label class="field-label" for="from">{{ __('pms.fidelio_sync.from') }}</label>
                            <input id="from" name="from" type="month" value="{{ old('from', substr($planDefaults[$entity][0], 0, 7)) }}" class="input" required></div>
                        <div><label class="field-label" for="to">{{ __('pms.fidelio_sync.to') }}</label>
                            <input id="to" name="to" type="month" value="{{ old('to', substr($planDefaults[$entity][1], 0, 7)) }}" class="input" required></div>
                        <label class="col-span-2 flex items-center gap-2"><input type="checkbox" name="undated" value="1" checked> <span id="undated-label">{{ __('pms.fidelio_sync.include_undated_'.$entity) }}</span></label>
                        <div class="col-span-2"><button class="btn">{{ __('pms.fidelio_sync.make_plan') }}</button></div>
                    </form>

                    <form method="POST" action="{{ route('setup.fidelio-sync.balances') }}" class="win !min-h-fit p-3 flex flex-col gap-2" data-sync-balances
                          onsubmit="return confirm(@js(__('pms.fidelio_sync.balances_confirm')))">
                        @csrf
                        <div class="font-semibold text-[13px]">{{ __('pms.fidelio_sync.balances') }}</div>
                        <p class="text-[12px] text-muted">{{ __('pms.fidelio_sync.balances_hint', ['code' => $settings['balance_code']]) }}</p>
                        @if ($balances)
                            <p class="text-[12px]">{{ __('pms.fidelio_sync.balances_last', ['at' => \Illuminate\Support\Carbon::parse($balances['at'])->format('d.m.Y H:i'), 'windows' => $balances['windows'] ?? 0,
                                'posted' => $balances['posted'] ?? 0, 'fidelio' => $money($balances['fidelio_balance'] ?? 0), 'imported' => $money($balances['imported_balance'] ?? 0), 'failed' => $balances['failed'] ?? 0]) }}</p>
                        @endif
                        <div><button class="btn">{{ __('pms.fidelio_sync.balances_run') }}</button></div>
                    </form>
                </div>
            </div>

            @foreach (\App\Domain\Migration\Sync\FidelioSyncService::ENTITIES as $e)
                @php $list = $chunks[$e] ?? collect(); @endphp
                <section class="win !min-h-fit max-w-6xl" data-sync-section="{{ $e }}">
                    <div class="px-3 py-2 font-semibold text-[13px] border-b border-line flex items-center gap-2">{{ __('pms.fidelio_sync.chunks_of', ['entity' => __('pms.fidelio_sync.entities.'.$e)]) }}
                        @if ($list->whereIn('status', ['done', 'failed'])->isNotEmpty())
                            <form method="POST" action="{{ route('setup.fidelio-sync.reset') }}" class="ml-auto font-normal" onsubmit="return confirm(@js(__('pms.fidelio_sync.reset_confirm')))">@csrf
                                <input type="hidden" name="entity" value="{{ $e }}"><button class="btn !h-7">{{ __('pms.fidelio_sync.reset') }}</button></form>
                        @endif</div>
                    <div class="overflow-auto max-h-[28rem]"><table class="grid-table text-[12px]" data-sync-chunks="{{ $e }}"><thead><tr>
                        <th>#</th><th>{{ __('pms.fidelio_sync.period') }}</th><th>{{ __('pms.fidelio_sync.state') }}</th><th class="text-right">{{ __('pms.fidelio_sync.read') }}</th>
                        <th class="text-right">{{ __('pms.fidelio_sync.created') }}</th><th class="text-right">{{ __('pms.fidelio_sync.updated') }}</th><th class="text-right">{{ __('pms.fidelio_sync.failed') }}</th>
                        <th>{{ __('pms.fidelio_sync.details') }}</th><th>{{ __('pms.fidelio_sync.finished') }}</th><th></th></tr></thead><tbody>
                        @forelse ($list as $c)
                            @php $d = json_decode((string) $c->details, true) ?: []; @endphp
                            <tr data-chunk="{{ $c->id }}" data-state="{{ $c->status }}" @class(['bg-brand-50/40' => $next && $next->id === $c->id])>
                                <td class="tabular-nums">{{ $c->sort }}</td><td class="whitespace-nowrap">{{ $period($c) }}</td>
                                <td><span @class(['font-semibold', 'text-ok' => $c->status === 'done', 'text-danger' => $c->status === 'failed', 'text-brand-600' => $c->status === 'running', 'text-muted' => $c->status === 'pending'])>{{ __('pms.fidelio_sync.states.'.$c->status) }}</span>
                                    @if ($c->error)<div class="text-danger text-[11px] break-all">{{ $c->error }}</div>@endif</td>
                                <td class="text-right tabular-nums">{{ $fmt($c->read) }}</td><td class="text-right tabular-nums">{{ $fmt($c->created) }}</td>
                                <td class="text-right tabular-nums">{{ $fmt($c->updated) }}</td><td @class(['text-right tabular-nums', 'text-danger font-semibold' => $c->failed > 0])>{{ $fmt($c->failed) }}</td>
                                <td class="text-[11px] text-muted">
                                    @foreach (['guests', 'profiles_fetched', 'nights'] as $k)@if (! empty($d[$k]))<span class="whitespace-nowrap">{{ __('pms.fidelio_sync.detail.'.$k, ['count' => $fmt($d[$k])]) }}</span> @endif @endforeach
                                    @foreach ($d['skipped'] ?? [] as $why => $n)<span class="whitespace-nowrap">{{ __('pms.fidelio_sync.skipped', ['reason' => $why, 'count' => $n]) }}</span> @endforeach
                                    @foreach ($d['missing_codes'] ?? [] as $kind => $codes)<span class="whitespace-nowrap text-danger">{{ __('pms.fidelio_sync.missing', ['kind' => $kind, 'codes' => implode(', ', array_keys($codes))]) }}</span> @endforeach
                                </td>
                                <td class="whitespace-nowrap">{{ $c->finished_at ? \Illuminate\Support\Carbon::parse($c->finished_at)->format('d.m H:i') : '' }}</td>
                                <td>@if (in_array($c->status, ['failed', 'done'], true))
                                    <form method="POST" action="{{ route('setup.fidelio-sync.run') }}">@csrf<input type="hidden" name="chunk" value="{{ $c->id }}">
                                        <button class="btn !h-7">{{ $c->status === 'failed' ? __('pms.fidelio_sync.retry') : __('pms.fidelio_sync.again') }}</button></form>
                                @endif</td></tr>
                        @empty<tr><td colspan="10" class="text-muted">{{ __('pms.fidelio_sync.no_plan') }}</td></tr>@endforelse
                    </tbody></table></div>
                </section>
            @endforeach
        </div>
    </div>
</div>
@endsection
