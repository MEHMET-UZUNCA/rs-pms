@extends('layouts.app')
@section('title', __('pms.migration.change_log'))
@section('content')
@php $m = __('pms.migration'); @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ $m['change_log'] }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ $m['last_day'] }}:
            @foreach (['applied', 'kept_manual', 'failed', 'waiting'] as $r){{ $m['results'][$r] }} {{ $counts[$r] ?? 0 }}@if (! $loop->last) · @endif @endforeach</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <label class="flex flex-col"><span class="field-label">{{ $m['result'] }}</span>
            <select name="result" class="input w-48"><option value="">{{ __('pms.common.all') }}</option>
                @foreach (['applied', 'kept_manual', 'failed', 'waiting'] as $r)<option value="{{ $r }}" @selected($result === $r)>{{ $m['results'][$r] }}</option>@endforeach</select></label>
        <label class="flex flex-col"><span class="field-label">{{ $m['search'] }}</span><input name="q" value="{{ $search }}" class="input w-56" autocomplete="off"></label>
        <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
    </form>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-[56rem]" data-migration-changes>
            <thead><tr><th>{{ $m['at'] }}</th><th>{{ $m['reservation'] }}</th><th>{{ $m['guest'] }}</th><th>{{ $m['field'] }}</th><th>{{ $m['old_value'] }}</th><th>{{ $m['new_value'] }}</th><th>{{ $m['result'] }}</th><th>{{ $m['source'] }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $c)
                <tr>
                    <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($c->created_at)->format('d.m.Y H:i:s') }}</td>
                    <td>@if ($c->reservation_id)<x-route-link :href="route('reservations.edit', $c->reservation_id)" class="text-brand-600 hover:underline">{{ $c->legacy_id }}</x-route-link>@else{{ $c->legacy_id }}@endif</td>
                    <td>{{ $c->display_name }}</td>
                    <td>{{ $m['fields'][$c->field] ?? $c->field }}</td><td>{{ $c->old_value }}</td><td>{{ $c->new_value }}</td>
                    <td @class(['text-danger' => $c->result === 'failed', 'text-amber-800' => $c->result === 'waiting', 'font-semibold' => $c->result === 'kept_manual'])>{{ $m['results'][$c->result] ?? $c->result }}@if ($c->note)<div class="text-[12px] text-muted">{{ \App\Domain\Migration\Center\MigrationNote::render($c->note) }}</div>@endif
                        @if (($c->repeat_count ?? 1) > 1)<div class="text-[12px] text-muted" data-repeat>{{ __('pms.migration.repeated', ['count' => $c->repeat_count, 'at' => \Illuminate\Support\Carbon::parse($c->last_seen_at)->format('d.m.Y H:i')]) }}</div>@endif</td>
                    <td class="text-[12px]">{{ $c->source }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-muted">{{ $m['no_changes'] }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
        {{ $rows->links() }}
        <a href="{{ route('setup.migration') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
