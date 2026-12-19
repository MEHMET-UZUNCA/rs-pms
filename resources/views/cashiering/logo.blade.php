@extends('layouts.app')
@section('title', __('pms.logo.title'))
@section('content')
@php
    $m = fn ($x) => $x === null ? '–' : number_format((float) $x, 2, ',', '.');
    $day = \Illuminate\Support\Carbon::parse($date)->format('d.m.Y');
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.logo.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.logo.subtitle') }}</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line">
        <div><label class="field-label" for="date">{{ __('pms.logo.business_date') }}</label><input id="date" name="date" value="{{ $day }}" class="input w-32" autocomplete="off" data-date></div>
        <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
        @if ($closed)
            <button class="btn btn-primary" formmethod="POST" formaction="{{ route('logo.generate') }}" name="_token" value="{{ csrf_token() }}" data-logo-generate>{{ __('pms.logo.generate') }}</button>
        @endif
        <span class="text-[12.5px] text-muted ml-auto">{{ __('pms.logo.transport_now', ['transport' => __('pms.global.o.transport.'.$transport)]) }}</span>
    </form>
    @if ($missing)
        <div class="flash flash-error mx-3 mt-2" role="alert" data-logo-missing-count>{{ __('pms.logo.missing_count', ['count' => $missing]) }}
            @can('permission', 'setup.logo')<a class="underline" href="{{ route('setup.logo.index') }}">{{ __('pms.menu.logo_mappings') }}</a>@endcan</div>
    @endif
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table" data-logo-batches>
            <thead><tr><th>{{ __('pms.logo.batch') }}</th><th>{{ __('pms.logo.type') }}</th><th>{{ __('pms.logo.status') }}</th><th class="text-right">{{ __('pms.logo.lines') }}</th>
                <th class="text-right">{{ __('pms.logo.debit') }}</th><th class="text-right">{{ __('pms.logo.credit') }}</th><th>{{ __('pms.logo.created') }}</th><th>{{ __('pms.logo.exported_at') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($batches as $b)
                <tr data-logo-batch="{{ $b->id }}" data-status="{{ $b->status }}" @class(['is-inactive' => $b->status === 'cancelled', 'bg-brand-50' => $selected === (int) $b->id])>
                    <td class="font-semibold">#{{ $b->id }}@if ($b->replaces_batch_id) <span class="text-[11px] text-muted">({{ __('pms.logo.replaces', ['id' => $b->replaces_batch_id]) }})</span>@endif</td>
                    <td>{{ __('pms.logo.batch_types.'.$b->type) }}</td>
                    <td @class(['text-danger font-semibold' => $b->status === 'failed'])>{{ __('pms.logo.statuses.'.$b->status) }}@if ($b->error)<div class="text-[12px] font-normal" data-logo-error>{{ $b->error }}</div>@endif</td>
                    <td class="text-right">{{ $b->line_count }}</td>
                    <td class="text-right tabular-nums">{{ $m($b->total_debit) }}</td><td class="text-right tabular-nums">{{ $m($b->total_credit) }}</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($b->created_at)->format('d.m.Y H:i') }}</td>
                    <td>@if ($b->exported_at){{ \Illuminate\Support\Carbon::parse($b->exported_at)->format('d.m.Y H:i') }} {{ $b->exported_by_name }} @if ($b->transport)<span class="text-muted">({{ strtoupper($b->transport) }})</span>@endif @endif</td>
                    <td class="whitespace-nowrap">
                        @if ($b->status !== 'cancelled')
                            <div class="flex gap-1">
                                @if ($b->line_count)<a class="btn !h-7" href="{{ route('logo.index', ['date' => $day, 'batch' => $b->id]) }}">{{ __('pms.logo.show_lines') }}</a>@endif
                                @if (in_array($b->status, ['draft', 'exported'], true) && $b->line_count)
                                    <a class="btn !h-7" href="{{ route('logo.download', $b->id) }}" data-logo-download>{{ __('pms.logo.download') }}</a>
                                    @if ($transport !== 'xml')<form method="POST" action="{{ route('logo.send', $b->id) }}">@csrf<button class="btn !h-7">{{ __('pms.logo.send') }}</button></form>
                                    @elseif ($b->status === 'draft')<form method="POST" action="{{ route('logo.send', $b->id) }}" data-logo-mark>@csrf<button class="btn !h-7" title="{{ __('pms.logo.mark_exported_hint') }}">{{ __('pms.logo.mark_exported') }}</button></form>@endif
                                @endif
                                @if ($b->status === 'failed' || $canRegenerate)
                                    <form method="POST" action="{{ route('logo.regenerate', $b->id) }}" @if ($b->status !== 'failed') onsubmit="return confirm(@js(__($b->status === 'exported' ? 'pms.logo.regenerate_exported_notice' : 'pms.logo.regenerate_confirm')))" @endif class="flex gap-1 items-center">@csrf
                                        @if ($b->status === 'exported')<input name="reason" class="input !h-7 w-44" required minlength="3" maxlength="500" placeholder="{{ __('pms.logo.regenerate_reason') }}" title="{{ __('pms.logo.regenerate_exported_notice') }}" data-logo-regenerate-reason>@endif
                                        <button class="btn !h-7" data-logo-regenerate>{{ __('pms.logo.regenerate') }}</button></form>
                                @endif
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="text-center text-muted py-6">{{ __('pms.logo.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        @if ($lines->isNotEmpty())
            <table class="grid-table mt-3" data-logo-lines>
                <thead><tr><th class="w-12">#</th><th>{{ __('pms.logo.account') }}</th><th>{{ __('pms.logo.cost_center') }}</th><th>{{ __('pms.logo.description') }}</th>
                    <th class="text-right">{{ __('pms.logo.debit') }}</th><th class="text-right">{{ __('pms.logo.credit') }}</th><th>{{ __('pms.logo.currency') }}</th></tr></thead>
                <tbody>
                @foreach ($lines as $l)
                    <tr><td>{{ $l->line_no }}</td><td class="font-semibold">{{ $l->account_code }}</td><td>{{ $l->cost_center }}</td><td>{{ $l->description }}</td>
                        <td class="text-right tabular-nums">{{ (float) $l->debit ? $m($l->debit) : '' }}</td><td class="text-right tabular-nums">{{ (float) $l->credit ? $m($l->credit) : '' }}</td>
                        <td>{{ $l->currency_code }}@if ($l->foreign_amount !== null) {{ $m($l->foreign_amount) }} @ {{ rtrim(rtrim(number_format((float) $l->exchange_rate, 6, ',', ''), '0'), ',') }}@endif</td></tr>
                @endforeach
                </tbody>
                <tfoot><tr class="font-semibold"><td colspan="4"></td><td class="text-right tabular-nums">{{ $m($lines->sum('debit')) }}</td><td class="text-right tabular-nums">{{ $m($lines->sum('credit')) }}</td><td></td></tr></tfoot>
            </table>
        @endif
        <table class="grid-table mt-3" data-logo-reconciliation>
            <thead><tr><th>{{ __('pms.logo.reconciliation') }}</th><th class="text-right">{{ __('pms.logo.expected') }}</th><th class="text-right">{{ __('pms.logo.actual') }}</th><th></th></tr></thead>
            <tbody>
            @foreach ($reconciliation as $r)
                <tr data-recon="{{ $r['key'] }}" data-ok="{{ $r['ok'] === null ? 'na' : ($r['ok'] ? '1' : '0') }}">
                    <td>{{ __('pms.logo.recon.'.$r['key']) }}</td><td class="text-right tabular-nums">{{ $m($r['expected']) }}</td><td class="text-right tabular-nums">{{ $m($r['actual']) }}</td>
                    <td>@if ($r['ok'] === null)<span class="text-muted">{{ __('pms.logo.recon_na') }}</span>@elseif ($r['ok']){{ __('pms.logo.recon_ok') }}@else<span class="text-danger font-semibold">{{ __('pms.logo.recon_diff') }}: {{ $m($r['actual'] - $r['expected']) }}</span>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <p class="px-3 py-2 text-[12.5px] text-muted border-t border-line">{{ __('pms.logo.hint') }}</p>
</div>
@endsection
