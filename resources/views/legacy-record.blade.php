{{-- Profil / rezervasyon kartı → Fidelio kaydı (salt okunur, LegacyRawRecordView): kolon, değer, RS PMS karşılığı, "kullanılmıyor" --}}
@extends('layouts.app')
@section('title', __('pms.legacy_record.title'))
@section('content')
@php
    $unusedTag = fn () => '<span class="rounded px-1.5 py-0.5 text-[11px] font-semibold whitespace-nowrap bg-danger/10 text-danger" data-legacy-unused>'.e(__('pms.legacy_record.unused')).'</span>';
    $target = fn (?string $t) => $t === null ? '<span class="text-muted italic">'.e(__('pms.legacy_record.unknown_target')).'</span>' : '<span class="font-mono text-[11.5px]">'.e($t).'</span>';
@endphp
<div class="win flex-1" data-legacy-records>
    <div class="win-title"><span>{{ __('pms.legacy_record.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ $label }}</span>
        @if ($folio ?? null)<a class="ml-auto text-brand-100 hover:underline font-normal text-[12px]" href="{{ $folio }}" data-legacy-folio-link>{{ __('pms.prof.legacy_folio_open') }}</a>@endif
        <a @class(['text-brand-100 hover:underline font-normal text-[12px]', 'ml-auto' => ! ($folio ?? null)]) href="{{ $back }}">{{ __('pms.legacy_record.back') }}</a></div>
    <p class="px-3 py-1.5 text-[12.5px] text-muted border-b border-line">{{ __('pms.legacy_record.hint') }}</p>
    <div class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-6">
        @foreach ($records as $record)
            <div class="flex flex-col gap-3" data-legacy-record="{{ $record['view'] }}">
                <div class="flex flex-wrap gap-x-4 gap-y-1 items-baseline text-[12px] border-b border-line pb-1">
                    <h2 class="font-semibold text-[14px]">{{ __('pms.legacy_record.entities.'.$record['entity']) }}</h2>
                    <span>{{ __('pms.legacy_record.view', ['view' => $record['view']]) }}</span>
                    <span>{{ __('pms.legacy_record.read_at', ['at' => \Illuminate\Support\Carbon::parse($record['read_at'])->format('d.m.Y H:i')]) }}</span>
                    @if ($record['unused'])<span class="text-danger" data-legacy-unused-count="{{ $record['unused'] }}">{{ __('pms.legacy_record.unused_count', ['count' => $record['unused']]) }}</span>@endif
                </div>
                @if ($record['common'])
                <section>
                    <h3 class="font-semibold text-[13px] mb-1">{{ __('pms.legacy_record.common') }}</h3>
                    <table class="grid-table w-full text-[12px]" data-legacy-common>
                        <thead><tr><th>{{ __('pms.legacy_record.column') }}</th><th>{{ __('pms.legacy_record.value') }}</th><th>{{ __('pms.legacy_record.target') }}</th><th></th></tr></thead>
                        <tbody>
                        @foreach ($record['common'] as $c)
                            <tr data-legacy-column="{{ $c['column'] }}">
                                <td class="font-mono whitespace-nowrap">{{ $c['column'] }}</td>
                                <td class="max-w-[28rem] break-words whitespace-pre-wrap">{{ $c['value'] }}</td>
                                <td>{!! $target($c['target']) !!}</td>
                                <td>@if ($c['unused']){!! $unusedTag() !!}@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </section>
                @endif
                @if ($record['rows'])
                    <section>
                        <h3 class="font-semibold text-[13px] mb-1">{{ __('pms.legacy_record.'.($record['entity'] === 'reservations' ? 'varying' : ($record['entity'] === 'promotions' ? 'promotion_rows' : 'varying_rows')), ['count' => count($record['rows'])]) }}</h3>
                        @if ($record['states'] ?? null)<p class="text-[12px] text-muted mb-1">{{ __('pms.legacy_record.state_hint') }}</p>@endif
                        <div class="overflow-x-auto">
                            <table class="grid-table text-[12px]" data-legacy-rows>
                                <thead>
                                    <tr><th>{{ __('pms.legacy_record.'.($record['entity'] === 'reservations' ? 'night' : 'row')) }}</th>
                                        @foreach ($record['varying'] as $v)<th class="font-mono" data-legacy-column="{{ $v['column'] }}">{{ $v['column'] }}</th>@endforeach
                                        @if ($record['states'] ?? null)<th>{{ __('pms.legacy_record.state') }}</th>@endif</tr>
                                    <tr class="text-muted"><th class="font-normal">{{ __('pms.legacy_record.target') }}</th>
                                        @foreach ($record['varying'] as $v)<th class="font-normal align-top">{!! $target($v['target']) !!}@if ($v['unused'])<div class="mt-0.5">{!! $unusedTag() !!}</div>@endif</th>@endforeach
                                        @if ($record['states'] ?? null)<th></th>@endif</tr>
                                </thead>
                                <tbody>
                                @foreach ($record['rows'] as $i => $row)
                                    <tr data-legacy-night="{{ $i + 1 }}"><td class="text-muted">{{ $i + 1 }}</td>
                                        @foreach ($record['varying'] as $v)<td class="whitespace-nowrap">{{ $row[$v['column']] ?? '' }}</td>@endforeach
                                        @if ($record['states'] ?? null)<td class="whitespace-nowrap" data-legacy-state="{{ $record['states'][$i] ?? '' }}">@if ($record['states'][$i] ?? null)<span @class(['rounded px-1.5 py-0.5 text-[11px] font-semibold',
                                            'bg-ok/15 text-ok' => $record['states'][$i] === 'counted', 'bg-surface text-muted' => $record['states'][$i] === 'info', 'bg-danger/10 text-danger' => $record['states'][$i] === 'removed'])>{{ __('pms.legacy_record.states.'.$record['states'][$i]) }}</span>@endif</td>@endif</tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </section>
                @endif
            </div>
        @endforeach
    </div>
</div>
@endsection
