@extends('layouts.app')
@section('title', __('pms.services.title'))
@section('content')
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.services.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.services.subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-4">
            @if ($queueMismatch)
                {{-- Kuyruk uyuşmazlığı: işçi başka bağlantıyı dinliyor, işler hiç alınmıyor (canlı: .env redis, crontab database) --}}
                <div class="flash flash-error" data-queue-mismatch>
                    <b>{{ __('pms.services.mismatch_title') }}</b>
                    {{ __('pms.services.mismatch', ['expected' => $queueMismatch['expected'], 'listening' => implode(', ', $queueMismatch['listening'])]) }}
                    <code class="font-mono text-[11px] break-all select-all">queue:work {{ $queueMismatch['expected'] }}</code>
                    {{ __('pms.services.mismatch_fix') }}
                </div>
            @endif
            <div class="overflow-x-auto"><table class="grid-table min-w-[56rem]" data-services>
                <thead><tr><th>{{ __('pms.services.service') }}</th><th>{{ __('pms.res.status') }}</th><th>{{ __('pms.services.last') }}</th><th class="w-1/2">Cron</th><th></th></tr></thead>
                <tbody>
                @foreach ($services as $s)
                    <tr data-service="{{ $s['key'] }}" data-state="{{ $s['state'] }}">
                        <td><b>{{ __('pms.services.names.'.$s['key']) }}</b>@if (! empty($s['name'])) <span class="text-muted text-[12px]">· {{ $s['name'] }}</span>@endif
                            <div class="text-[12px] text-muted">{{ __('pms.services.desc.'.$s['key']) }}@if ($s['link']) · <a class="text-brand-600 hover:underline" href="{{ $s['link'] }}">{{ __('pms.services.settings') }}</a>@endif</div></td>
                        <td class="whitespace-nowrap"><span @class(['inline-flex items-center gap-1.5 rounded px-2 py-0.5 font-semibold text-[12px]',
                            'bg-ok/15 text-ok' => $s['state'] === 'running', 'bg-danger/10 text-danger' => $s['state'] === 'stopped', 'bg-panel text-muted' => $s['state'] === 'not_needed'])>
                            <span @class(['w-2 h-2 rounded-full', 'bg-ok' => $s['state'] === 'running', 'bg-danger' => $s['state'] === 'stopped', 'bg-line' => $s['state'] === 'not_needed'])></span>
                            {{ __('pms.services.states.'.$s['state']) }}</span></td>
                        <td class="whitespace-nowrap text-[12px]">{{ $s['last'] ? $s['last']->setTimezone($currentProperty->timezone ?: config('app.timezone'))->format('d.m.Y H:i:s') : '—' }}</td>
                        <td>@if ($s['cron'])<code class="font-mono text-[11px] break-all select-all">{{ $s['cron'] }}</code>@else<span class="text-[12px] text-muted">{{ __('pms.services.via_scheduler') }}</span>@endif</td>
                        <td>@if ($s['cron'])<button type="button" class="btn !h-7" onclick="navigator.clipboard?.writeText(this.closest('tr').querySelector('code').textContent); this.textContent = @js(__('pms.pbx.copied'))">{{ __('pms.pbx.copy') }}</button>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>

            <section class="max-w-6xl">
                <div class="flex items-center gap-2 mb-1"><b class="text-[13px]">{{ __('pms.services.all') }}</b>
                    <button type="button" class="btn !h-7" onclick="navigator.clipboard?.writeText(document.querySelector('[data-crontab]').textContent); this.textContent = @js(__('pms.pbx.copied'))">{{ __('pms.services.copy_all') }}</button></div>
                <pre class="rounded border border-line bg-surface p-2 text-[11px] font-mono whitespace-pre-wrap break-all select-all" data-crontab>{{ $crontab }}</pre>
                <ol class="text-[12px] text-muted list-decimal ml-5 mt-2 flex flex-col gap-0.5">
                    @foreach (__('pms.services.steps') as $step)<li>{{ $step }}</li>@endforeach
                </ol>
            </section>
        </div>
    </div>
</div>
@endsection
