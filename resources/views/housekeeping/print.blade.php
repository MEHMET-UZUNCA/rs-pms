{{-- Suite8 4415 HSK Rooms per Search: kat hizmetleri ekranındaki aramanın sonucu (süzgeç, blok, kat), rapor düzeniyle. --}}
@extends('layouts.print')
@section('title', \App\Domain\Reports\ReportCatalog::label('housekeeping_search'))
@section('back', route('housekeeping.index', request()->query()))
@section('doc-title')<b><span data-report-number>{{ \App\Domain\Reports\ReportCatalog::number('housekeeping_search') }}</span> · {{ __('pms.reports.r.housekeeping_search') }}</b>
    <span class="small muted">{{ $businessDate->format('d.m.Y') }}</span>@endsection
@section('content')
    <style>@page { size: A4 landscape; @bottom-right { content: "{{ __('pms.reports.page') }} " counter(page) " / " counter(pages); font-size: 8pt; color: #555; } }
        .page { width: 297mm; } table { font-size: 8.5pt; } tr { break-inside: avoid; } tbody tr:nth-child(even) td { background: #f6f6f6; } tfoot td { border-top: 2px solid #111; font-weight: 700; }</style>
    <p class="small" style="margin:0 0 6px" data-report-params><span class="muted">{{ __('pms.reports.params') }}:</span> {{ implode(' · ', $params) }}</p>
    @include('reports._table', ['class' => ''])
@endsection
