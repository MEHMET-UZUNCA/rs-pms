@extends('layouts.app')
@section('title', __('pms.fidelio_sync.title'))
@section('content')
{{-- Ayarlar → Fidelio aktarımı: ODBC bağlantısı, yarım aylık dilimlerle profil aktarımı (docs/06-fidelio-gecis.md §6.6) --}}
@php
    $v = fn (string $f) => old($f, $settings[$f] ?? null);
    $fmt = fn ($n) => number_format((int) $n, 0, ',', '.');
    $period = fn ($c) => $c->period_from
        ? \Illuminate\Support\Carbon::parse($c->period_from)->format('d.m.Y').' – '.\Illuminate\Support\Carbon::parse($c->period_to)->subDay()->format('d.m.Y')
        : __('pms.fidelio_sync.undated');
    $first = $chunks->firstWhere('period_from', '!=', null);
    $last = $chunks->where('period_from', '!=', null)->last();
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
                <span class="text-muted">{{ __('pms.fidelio_sync.progress', ['done' => $totals['done'], 'all' => $totals['all']]) }}</span>
                <span class="text-muted">{{ __('pms.fidelio_sync.counts', ['read' => $fmt($totals['read']), 'created' => $fmt($totals['created']), 'updated' => $fmt($totals['updated']), 'failed' => $fmt($totals['failed'])]) }}</span>
                <span class="text-muted">{{ __('pms.fidelio_sync.imported', ['count' => $fmt($imported)]) }}</span>
                <span class="text-muted">{{ __('pms.fidelio_sync.last_run') }}: {{ $settings['last_run_at'] ? \Illuminate\Support\Carbon::parse($settings['last_run_at'])->format('d.m.Y H:i') : '—' }}</span>
                @if ($next)
                    <form method="POST" action="{{ route('setup.fidelio-sync.run') }}" class="ml-auto">@csrf
                        <button class="btn btn-primary">{{ __('pms.fidelio_sync.run_next', ['period' => $period($next)]) }}</button></form>
                @endif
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
                    <div class="col-span-2 flex items-center gap-2"><button class="btn btn-primary">{{ __('pms.common.save') }}</button>
                        <button class="btn" formaction="{{ route('setup.fidelio-sync.test') }}" formnovalidate>{{ __('pms.fidelio_sync.test') }}</button></div>
                    <p class="col-span-2 text-[12px] text-muted">{{ __('pms.fidelio_sync.test_hint') }}</p>
                </form>

                <form method="POST" action="{{ route('setup.fidelio-sync.plan') }}" class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start" data-sync-plan>
                    @csrf
                    <div class="col-span-2 font-semibold text-[13px]">{{ __('pms.fidelio_sync.plan') }}</div>
                    <p class="col-span-2 text-[12px] text-muted">{{ __('pms.fidelio_sync.plan_hint') }}</p>
                    <div><label class="field-label" for="from">{{ __('pms.fidelio_sync.from') }}</label>
                        <input id="from" name="from" type="month" value="{{ old('from', $first ? substr($first->period_from, 0, 7) : '2010-01') }}" class="input" required></div>
                    <div><label class="field-label" for="to">{{ __('pms.fidelio_sync.to') }}</label>
                        <input id="to" name="to" type="month" value="{{ old('to', $last ? substr($last->period_from, 0, 7) : now()->format('Y-m')) }}" class="input" required></div>
                    <label class="col-span-2 flex items-center gap-2"><input type="checkbox" name="undated" value="1" checked> {{ __('pms.fidelio_sync.include_undated') }}</label>
                    <div class="col-span-2"><button class="btn">{{ __('pms.fidelio_sync.make_plan') }}</button></div>
                </form>
            </div>

            <section class="win !min-h-fit max-w-6xl">
                <div class="px-3 py-2 font-semibold text-[13px] border-b border-line">{{ __('pms.fidelio_sync.chunks') }}</div>
                <div class="overflow-auto max-h-[32rem]"><table class="grid-table text-[12px]" data-sync-chunks><thead><tr>
                    <th>#</th><th>{{ __('pms.fidelio_sync.period') }}</th><th>{{ __('pms.fidelio_sync.state') }}</th><th class="text-right">{{ __('pms.fidelio_sync.read') }}</th>
                    <th class="text-right">{{ __('pms.fidelio_sync.created') }}</th><th class="text-right">{{ __('pms.fidelio_sync.updated') }}</th><th class="text-right">{{ __('pms.fidelio_sync.failed') }}</th>
                    <th>{{ __('pms.fidelio_sync.finished') }}</th><th></th></tr></thead><tbody>
                    @forelse ($chunks as $c)
                        <tr data-chunk="{{ $c->id }}" data-state="{{ $c->status }}" @class(['bg-brand-50/40' => $next && $next->id === $c->id])>
                            <td class="tabular-nums">{{ $c->sort }}</td><td class="whitespace-nowrap">{{ $period($c) }}</td>
                            <td><span @class(['font-semibold', 'text-ok' => $c->status === 'done', 'text-danger' => $c->status === 'failed', 'text-brand-600' => $c->status === 'running', 'text-muted' => $c->status === 'pending'])>{{ __('pms.fidelio_sync.states.'.$c->status) }}</span>
                                @if ($c->error)<div class="text-danger text-[11px] break-all">{{ $c->error }}</div>@endif</td>
                            <td class="text-right tabular-nums">{{ $fmt($c->read) }}</td><td class="text-right tabular-nums">{{ $fmt($c->created) }}</td>
                            <td class="text-right tabular-nums">{{ $fmt($c->updated) }}</td><td @class(['text-right tabular-nums', 'text-danger font-semibold' => $c->failed > 0])>{{ $fmt($c->failed) }}</td>
                            <td class="whitespace-nowrap">{{ $c->finished_at ? \Illuminate\Support\Carbon::parse($c->finished_at)->format('d.m H:i') : '' }}</td>
                            <td>@if (in_array($c->status, ['failed', 'done'], true))
                                <form method="POST" action="{{ route('setup.fidelio-sync.run') }}">@csrf<input type="hidden" name="chunk" value="{{ $c->id }}">
                                    <button class="btn !h-7">{{ $c->status === 'failed' ? __('pms.fidelio_sync.retry') : __('pms.fidelio_sync.again') }}</button></form>
                            @endif</td></tr>
                    @empty<tr><td colspan="9" class="text-muted">{{ __('pms.fidelio_sync.no_plan') }}</td></tr>@endforelse
                </tbody></table></div>
            </section>
        </div>
    </div>
</div>
@endsection
