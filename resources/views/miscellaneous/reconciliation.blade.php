@extends('layouts.app')
@section('title', __('pms.recon.title'))
@section('content')
@php $t = __('pms.recon'); $sections = \App\Domain\Migration\Center\ReconciliationService::SECTIONS; @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ $t['title'] }} — {{ $date->format('d.m.Y') }}</span>
        <a href="{{ route('migration.daily') }}" class="font-normal text-[12px] text-brand-600 hover:underline">{{ __('pms.recon_daily.title') }}</a>
        @if (Gate::allows('permission', 'setup.migration'))<a href="{{ route('setup.migration') }}" class="font-normal text-[12px] text-brand-600 hover:underline">{{ __('pms.menu.migration_center') }}</a>@endif</div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <label class="flex flex-col"><span class="field-label">{{ __('pms.common.date') }}</span><input name="date" value="{{ $date->format('d.m.Y') }}" class="input w-32" autocomplete="off" data-date-input></label>
        <label class="flex flex-col"><span class="field-label">{{ $t['section'] }}</span>
            <select name="section" class="input w-56"><option value="">{{ __('pms.common.all') }}</option>
                @foreach ($sections as $s)<option value="{{ $s }}" @selected($section === $s)>{{ $t['sections'][$s] }}</option>@endforeach</select></label>
        <label class="flex items-center gap-1 h-8 text-[12px]"><input type="checkbox" name="diff" value="1" @checked($onlyDiff)> {{ $t['only_diff'] }}</label>
        <button class="btn" data-hotkey="f3">{{ $t['run'] }} <span class="kbd">F3</span></button>
    </form>
    @if ($result['error'])<div class="flash flash-error m-3 mb-0" role="alert">{{ $t['source_error'] }}: {{ $result['error'] }}</div>@endif
    @if ($result['notice'] ?? null)<div class="flash border-line text-muted m-3 mb-0" role="status" data-recon-notice>{{ $result['notice'] }}</div>@endif
    <div class="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-8 gap-2 px-3 py-2 border-b border-line" data-recon-summary>
        @foreach ($sections as $s)
            @php $sum = $result['summary'][$s]; @endphp
            <a href="{{ request()->fullUrlWithQuery(['section' => $s]) }}" @class(['border rounded p-2 hover:bg-brand-50', 'border-danger' => $sum['diff'] > 0, 'border-line' => ! $sum['diff']]) data-recon-section="{{ $s }}">
                <div class="text-[12px] text-muted">{{ $t['sections'][$s] }}</div>
                <div><b @class(['text-danger' => $sum['diff'] > 0])>{{ $sum['diff'] }}</b> {{ $t['differences'] }} · <span class="text-ok">{{ $sum['ok'] }}</span> {{ $t['matching'] }}</div>
            </a>
        @endforeach
    </div>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-[48rem]" data-recon-lines>
            <thead><tr><th>{{ $t['section'] }}</th><th></th><th>{{ $t['ref'] }}</th><th>{{ $t['detail'] }}</th></tr></thead>
            <tbody>
            @forelse ($lines as $l)
                <tr data-kind="{{ $l['kind'] }}">
                    <td class="whitespace-nowrap">{{ $t['sections'][$l['section']] }}</td>
                    <td @class(['font-bold', 'text-danger' => $l['kind'] === 'diff', 'text-ok' => $l['kind'] === 'ok', 'text-muted' => $l['kind'] === 'info'])>{{ ['diff' => '✗', 'ok' => '✓', 'info' => 'i'][$l['kind']] }}</td>
                    <td class="whitespace-nowrap">{{ $l['ref'] }}</td><td>{{ $l['detail'] }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-muted">{{ $t['clean'] }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="flex items-center gap-3 px-3 py-1.5 border-t border-line text-[12px]">
        <span class="text-muted">{{ $t['help'] }}</span>
        <a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</div>
@endsection
