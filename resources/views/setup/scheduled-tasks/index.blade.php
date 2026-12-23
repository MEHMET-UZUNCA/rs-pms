@extends('layouts.app')
@section('title', __('pms.tasks.title'))
@section('content')
@php
    $local = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->setTimezone($tz)->format('d.m.Y H:i') : '';
    $when = function ($t) {
        $days = json_decode((string) $t->weekdays, true) ?: [];
        return match ($t->rhythm) {
            'after_audit' => __('pms.tasks.rhythms.after_audit'),
            'weekly' => __('pms.tasks.rhythms.weekly').' '.collect($days)->map(fn ($d) => __('pms.tasks.days.'.$d))->implode(', ').' '.$t->run_time,
            'monthly' => __('pms.tasks.rhythms.monthly').' '.$t->month_day.'. '.$t->run_time,
            default => __('pms.tasks.rhythms.daily').' '.$t->run_time,
        };
    };
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.tasks.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.tasks.subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 flex flex-col">
            <div class="flex flex-wrap gap-2 px-3 py-2 border-b border-line">
                <a href="{{ route('setup.tasks.create') }}" class="btn btn-primary" data-hotkey="f2">{{ __('pms.common.new') }}</a>
                @if ($selected)
                    <a href="{{ route('setup.tasks.edit', $selected->id) }}" class="btn">{{ __('pms.common.edit') }}</a>
                    <a href="{{ route('setup.tasks.create', ['copy' => $selected->id]) }}" class="btn">{{ __('pms.tasks.copy') }}</a>
                    <form method="POST" action="{{ route('setup.tasks.execute', $selected->id) }}">@csrf<button class="btn">{{ __('pms.tasks.execute') }}</button></form>
                    <form method="POST" action="{{ route('setup.tasks.destroy', $selected->id) }}" data-confirm="{{ __('pms.common.delete_confirm') }}">@csrf @method('DELETE')<button class="btn">{{ __('pms.common.delete') }}</button></form>
                @endif
                <span class="ml-auto text-[12px] text-muted self-center">{{ __('pms.tasks.mail_hint') }}</span>
                <div class="w-full text-[12px] flex gap-2 items-center" data-cron-line><span class="text-muted">{{ __('pms.tasks.cron_hint') }}</span>
                    <code class="font-mono select-all break-all">* * * * * cd {{ base_path() }} && php artisan schedule:run >> /dev/null 2>&1</code></div>
            </div>
            <div class="flex-1 min-h-0 overflow-auto">
                <table class="grid-table min-w-[56rem]" data-scheduled-tasks>
                    <thead><tr><th>{{ __('pms.tasks.name') }}</th><th>{{ __('pms.tasks.report') }}</th><th>{{ __('pms.tasks.destination') }}</th><th>{{ __('pms.tasks.when') }}</th>
                        <th>{{ __('pms.tasks.last_run') }}</th><th>{{ __('pms.tasks.next_run') }}</th><th>{{ __('pms.common.active') }}</th></tr></thead>
                    <tbody>
                    @forelse ($rows as $t)
                        <tr @class(['bg-row-selected' => $selected && $selected->id === $t->id, 'text-muted' => ! $t->is_active]) onclick="location.href='{{ route('setup.tasks.index', ['selected' => $t->id]) }}'" class="cursor-pointer">
                            <td class="font-semibold">{{ $t->name }}</td>
                            <td>{{ \App\Domain\Reports\ReportCatalog::label($t->report) }}</td>
                            <td>{{ __('pms.tasks.destinations.'.$t->destination) }} · {{ __('pms.tasks.formats.'.$t->format) }}</td>
                            <td>{{ $when($t) }}</td>
                            <td class="whitespace-nowrap">{{ $local($t->last_run_at) }} @if ($t->last_status === 'error')<span class="text-danger">✕</span>@elseif ($t->last_status === 'ok')<span class="text-ok">✓</span>@endif</td>
                            <td class="whitespace-nowrap">{{ $local($t->next_run_at) }}</td>
                            <td>{{ $t->is_active ? '✓' : '' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-muted">{{ __('pms.common.no_records') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
                @if ($selected)
                    <section class="p-3">
                        <b class="text-[13px]">{{ __('pms.tasks.runs', ['name' => $selected->name]) }}</b>
                        <table class="grid-table mt-1 text-[12px]" data-task-runs>
                            <thead><tr><th>{{ __('pms.tasks.started') }}</th><th>{{ __('pms.res.status') }}</th><th class="text-right">{{ __('pms.tasks.rows_short') }}</th><th>{{ __('pms.tasks.message') }}</th><th>{{ __('pms.tasks.files') }}</th><th>{{ __('pms.common.user') }}</th></tr></thead>
                            <tbody>
                            @forelse ($runs as $r)
                                <tr><td class="whitespace-nowrap">{{ $local($r->started_at) }}</td><td @class(['text-ok' => $r->status === 'ok', 'text-danger' => $r->status === 'error'])>{{ __('pms.tasks.statuses.'.$r->status) }}</td>
                                    <td class="text-right">{{ $r->rows }}</td><td class="break-all">{{ $r->message }}</td>
                                    <td>@foreach (json_decode((string) $r->files, true) ?: [] as $i => $f)<a class="text-brand-600 hover:underline mr-2" href="{{ route('setup.tasks.download', [$selected->id, $r->id, $i]) }}">{{ basename($f) }}</a>@endforeach</td>
                                    <td>{{ $r->username ?? __('pms.tasks.scheduler') }}</td></tr>
                            @empty<tr><td colspan="6" class="text-muted">{{ __('pms.tasks.never') }}</td></tr>@endforelse
                            </tbody>
                        </table>
                    </section>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
