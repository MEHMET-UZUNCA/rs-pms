@extends('layouts.print')
@section('title', \App\Domain\Reports\ReportCatalog::label($key))
@section('back', route('reports.index', request()->except('format')))
@section('doc-title')<b>@if ($no = \App\Domain\Reports\ReportCatalog::number($key))<span data-report-number>{{ $no }}</span> · @endif{{ __('pms.reports.r.'.$key) }}</b>
    @if (! empty($archive))<span class="small">{{ __('pms.reports.archive_short') }}</span><br>@endif
    @if (! empty($result['subtitle']))<span class="small" data-report-subtitle>{{ $result['subtitle'] }}</span><br>@endif
    <span class="small muted">@if (in_array('range', $report['filters'], true)){{ $filters['from']->format('d.m.Y') }} – {{ $filters['to']->format('d.m.Y') }}@else{{ $filters['from']->format('d.m.Y') }}@endif</span>@endsection
@section('content')
    {{-- Suite8 gibi: raporun parametreleri basılır (SP_* ve rapor parametreleri), sayfa alt köşesinde sayfa n / m --}}
    @php
        $params = array_filter([
            in_array('range', $report['filters'], true) ? __('pms.ooo.from').' '.$filters['from']->format('d.m.Y').' – '.__('pms.ooo.to').' '.$filters['to']->format('d.m.Y')
                : (in_array('date', $report['filters'], true) || ! empty($archive) ? __('pms.common.date').' '.$filters['from']->format('d.m.Y') : null),
            $result['subtitle'] ?? null,   // HATA-157: gelecek tarihte "beklenen"
            in_array('room_type', $report['filters'], true) ? __('pms.reports.col.room_type').' '.($filters['room_type'] ? $roomTypes->firstWhere('id', $filters['room_type'])?->code : __('pms.audit_log.all')) : null,
            in_array('user', $report['filters'], true) ? __('pms.moves.user').' '.($filters['user'] ? $users->firstWhere('id', $filters['user'])?->username : __('pms.audit_log.all')) : null,
            ! empty($report['modes']) && ! empty($filters['mode']) ? __('pms.reports.mode').' '.__('pms.reports.modes.'.$filters['mode']) : null,
            in_array('unassigned', $report['filters'], true) && $filters['unassigned'] ? __('pms.reports.unassigned') : null,
            in_array('clean', $report['filters'], true) && $filters['clean'] ? __('pms.reports.clean_only') : null,
        ]);
    @endphp
    <style>@page { @bottom-right { content: "{{ __('pms.reports.page') }} " counter(page) " / " counter(pages); font-size: 8pt; color: #555; } }
        tr { break-inside: avoid; } tbody tr:nth-child(even) td { background: #f6f6f6; }   /* Suite8: zebra satırlar */
        tr.report-group td { padding-top: 7px; border-bottom: 1px solid #111; font-weight: 700; background: #fff !important; break-after: avoid; }
        tr.report-subtotal td { border-top: 1px solid #888; border-bottom: 0; font-weight: 600; background: #fff !important; }
        tfoot td { border-top: 2px solid #111; font-weight: 700; }</style>
    @if ($params)<p class="small" style="margin:0 0 6px" data-report-params><span class="muted">{{ __('pms.reports.params') }}:</span> {{ implode(' · ', $params) }}</p>@endif
    @if (! empty($report['landscape']))<style>@page { size: A4 landscape; } .page { width: 297mm; } table { font-size: 8.5pt; }</style>@endif
    @include('reports._table', ['class' => ''])
    <p class="small muted" style="margin-top:8px">{{ __('pms.reports.footer', ['currency' => $base]) }}</p>
@endsection
