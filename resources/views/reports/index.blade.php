@extends('layouts.app')
@section('title', $report ? \App\Domain\Reports\ReportCatalog::label($key) : __('pms.reports.title'))
@section('content')
<div class="flex flex-1 min-h-0 gap-2">
    <aside class="win w-64 shrink-0">
        <div class="win-title"><span>{{ __('pms.reports.title') }}</span></div>
        <div class="p-2 border-b border-line"><input type="search" class="input w-full" placeholder="{{ __('pms.reports.search') }}" data-report-search @if (! $report) data-autofocus @endif></div>
        <form method="GET" class="px-2 pb-2 border-b border-line flex items-end gap-1" data-archive-form>
            @if ($key)<input type="hidden" name="r" value="{{ $key }}">@endif
            <label class="flex flex-col flex-1"><span class="field-label">{{ __('pms.reports.archive') }}</span>
                <input name="archive" value="{{ $archive ? $archive['date']?->format('d.m.Y') : '' }}" list="archive-dates" class="input" placeholder="{{ __('pms.reports.archive_hint') }}" autocomplete="off"></label>
            <datalist id="archive-dates">@foreach ($archiveDates as $d)<option value="{{ \Illuminate\Support\Carbon::parse($d)->format('d.m.Y') }}"></option>@endforeach</datalist>
            <button class="btn">{{ __('pms.reports.open') }}</button>
            @if ($archive)<a href="{{ route('reports.index', array_filter(['r' => $key])) }}" class="btn" title="{{ __('pms.reports.live') }}">×</a>@endif
        </form>
        <nav class="flex-1 min-h-0 overflow-auto py-1" data-report-tree>
            @if (! $archive && $saved->isNotEmpty())
                <div class="px-3 pt-2 pb-1 text-[11px] uppercase tracking-wide text-muted" data-report-group>{{ __('pms.saved.group') }}</div>
                @foreach ($saved as $s)
                    <a href="{{ route('reports.saved.run', $s->id) }}" data-report-item data-saved-report="{{ $s->id }}" title="{{ __('pms.reports.r.'.$s->dataset) }}" @class(['block px-4 py-1 text-[13px] hover:bg-brand-50', 'bg-brand-100 font-semibold' => $savedCurrent?->id === $s->id])>★ {{ $s->title }}@if ($s->is_shared) <span class="text-muted text-[11px]">· {{ __('pms.saved.shared') }}</span>@endif</a>
                @endforeach
            @endif
            @foreach ($tree as $group => $items)
                @php $items = $archive ? collect($items)->only($archive['keys']) : $items; @endphp
                @if (collect($items)->isEmpty()) @continue @endif
                <div class="px-3 pt-2 pb-1 text-[11px] uppercase tracking-wide text-muted" data-report-group>{{ __('pms.reports.groups.'.$group) }}</div>
                @foreach ($items as $k => $r)
                    <a href="{{ route('reports.index', array_filter(['r' => $k, 'archive' => $archive ? $archive['date']?->format('d.m.Y') : null, 'show' => $archive ? 1 : null])) }}" data-report-item data-search="{{ \App\Domain\Reports\ReportCatalog::searchText($k) }}" @class(['block px-4 py-1 text-[13px] hover:bg-brand-50', 'bg-brand-100 font-semibold' => $k === $key])>@if ($no = \App\Domain\Reports\ReportCatalog::number($k))<span class="font-mono text-[12px] text-muted" data-report-number>{{ $no }}</span> @endif{{ __('pms.reports.r.'.$k) }}</a>
                @endforeach
                {{-- Ekrandan yazdırılan numaralı raporlar (ör. 4415 Kat Hizmetleri ekranı): ağaçta satırı ekrana götürür --}}
                @unless ($archive)
                    @foreach (\App\Domain\Reports\ReportCatalog::SCREEN_PRINTS as $k => [$print, $screen, $in])
                        @if ($in === $group && \App\Support\RouteAccess::allows($print))
                            <a href="{{ route($screen) }}" data-report-item data-screen-print="{{ $k }}" data-search="{{ \App\Domain\Reports\ReportCatalog::searchText($k) }}" class="block px-4 py-1 text-[13px] hover:bg-brand-50"><span class="font-mono text-[12px] text-muted" data-report-number>{{ \App\Domain\Reports\ReportCatalog::number($k) }}</span> {{ __('pms.reports.r.'.$k) }} <span class="text-muted text-[11px]">→ {{ __('pms.reports.screen_print') }}</span></a>
                        @endif
                    @endforeach
                @endunless
            @endforeach
        </nav>
    </aside>

    <div class="win flex-1 min-w-0">
        <div class="win-title"><span>{{ $report ? \App\Domain\Reports\ReportCatalog::label($key) : __('pms.reports.title') }}</span>
            @if ($result)<span class="font-normal text-brand-100 text-[12px]">@if (! empty($result['subtitle']))<b data-report-subtitle>{{ $result['subtitle'] }}</b> · @endif{{ __('pms.common.records', ['count' => count($result['rows'])]) }}</span>@endif</div>
        @if ($archive)
            <div class="px-3 py-2 border-b border-line bg-amber-50 text-[13px]" data-archive-banner>
                @if ($archive['found']){{ __('pms.reports.archive_banner', ['date' => $archive['date']->format('d.m.Y'), 'time' => \Illuminate\Support\Carbon::parse($archive['saved_at'])->format('d.m.Y H:i')]) }}
                    @if (isset($result['report_date']))<span class="font-semibold" data-report-date>{{ __('pms.reports.archive_report_date', ['date' => \Illuminate\Support\Carbon::parse($result['report_date'])->format('d.m.Y')]) }}</span>@endif
                @else<span class="text-danger">{{ __('pms.reports.archive_missing', ['date' => $archive['date']?->format('d.m.Y') ?? request('archive')]) }}</span>@endif
            </div>
        @endif
        @if (! $report)
            <p class="p-4 text-muted">{{ __('pms.reports.pick') }}</p>
        @elseif ($archive)
            <div class="flex gap-2 px-3 py-2 border-b border-line">
                <a class="btn" target="_blank" href="{{ route('reports.index', ['r' => $key, 'archive' => $archive['date']?->format('d.m.Y'), 'format' => 'print']) }}" data-hotkey="alt+p">{{ __('pms.res.print') }} <span class="kbd">Alt+P</span></a>
                <a class="btn" href="{{ route('reports.index', ['r' => $key, 'archive' => $archive['date']?->format('d.m.Y'), 'format' => 'csv']) }}" data-hotkey="alt+x">Excel (CSV) <span class="kbd">Alt+X</span></a>
            </div>
            <div class="flex-1 min-h-0 overflow-auto">
                @if ($result)@include('reports._table', ['class' => 'grid-table min-w-full'])@else<p class="p-4 text-muted">{{ __('pms.reports.archive_no_report') }}</p>@endif
            </div>
        @else
            <form method="GET" class="flex flex-wrap items-end gap-2 px-3 py-2 border-b border-line" data-report-form>
                <input type="hidden" name="r" value="{{ $key }}">
                @if (in_array('date', $report['filters'], true))
                    <label class="flex flex-col"><span class="field-label">{{ __('pms.common.date') }}</span><input name="from" value="{{ $filters['from']->format('d.m.Y') }}" class="input w-28" autocomplete="off" data-autofocus></label>
                @endif
                @if (in_array('range', $report['filters'], true))
                    <label class="flex flex-col"><span class="field-label">{{ __('pms.ooo.from') }}</span><input name="from" value="{{ $filters['from']->format('d.m.Y') }}" class="input w-28" autocomplete="off" data-autofocus></label>
                    <label class="flex flex-col"><span class="field-label">{{ __('pms.ooo.to') }}</span><input name="to" value="{{ $filters['to']->format('d.m.Y') }}" class="input w-28" autocomplete="off"></label>
                @endif
                @if (in_array('room_type', $report['filters'], true))
                    <label class="flex flex-col"><span class="field-label">{{ __('pms.reports.col.room_type') }}</span>
                        <select name="room_type" class="input w-40"><option value="">{{ __('pms.audit_log.all') }}</option>@foreach ($roomTypes as $t)<option value="{{ $t->id }}" @selected($filters['room_type'] === (int) $t->id)>{{ $t->code }} — {{ $t->name }}</option>@endforeach</select></label>
                @endif
                @if (in_array('user', $report['filters'], true))
                    <label class="flex flex-col"><span class="field-label">{{ __('pms.moves.user') }}</span>
                        <select name="user" class="input w-36"><option value="">{{ __('pms.audit_log.all') }}</option>@foreach ($users as $u)<option value="{{ $u->id }}" @selected($filters['user'] === (int) $u->id)>{{ $u->username }}</option>@endforeach</select></label>
                @endif
                @if (! empty($report['modes']))
                    <label class="flex flex-col"><span class="field-label">{{ __('pms.reports.mode') }}</span>
                        <select name="mode" class="input w-48" data-report-mode>@foreach ($report['modes'] as $m)<option value="{{ $m }}" @selected($filters['mode'] === $m)>{{ __('pms.reports.modes.'.$m) }}</option>@endforeach</select></label>
                @endif
                @if (in_array('unassigned', $report['filters'], true))
                    <label class="flex items-center gap-1 h-8"><input type="checkbox" name="unassigned" value="1" @checked($filters['unassigned'])> {{ __('pms.reports.unassigned') }}</label>
                @endif
                @if (in_array('clean', $report['filters'], true))
                    <label class="flex items-center gap-1 h-8"><input type="checkbox" name="clean" value="1" @checked($filters['clean'])> {{ __('pms.reports.clean_only') }}</label>
                @endif
                <button class="btn btn-primary" name="show" value="1" data-hotkey="f10">{{ __('pms.reports.show') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
                <button class="btn" name="format" value="print" formtarget="_blank" data-hotkey="alt+p">{{ __('pms.res.print') }} <span class="kbd">Alt+P</span></button>
                <button class="btn" name="format" value="csv" data-hotkey="alt+x">Excel (CSV) <span class="kbd">Alt+X</span></button>
            </form>
            @if ($savedCurrent)
                <div class="flex items-center gap-2 px-3 py-1.5 border-b border-line bg-brand-50 text-[13px]" data-saved-banner>
                    <span>★ {{ __('pms.saved.banner', ['title' => $savedCurrent->title]) }}@if ($savedCurrent->is_shared) <span class="text-muted">· {{ __('pms.saved.shared') }}</span>@endif</span>
                    @if ((int) $savedCurrent->user_id === (int) auth()->id() || ($savedCurrent->is_shared && auth()->user()->can('permission', 'reports.saved_share')))
                        <form method="POST" action="{{ route('reports.saved.destroy', $savedCurrent->id) }}" class="ml-auto" data-confirm="{{ __('pms.saved.delete_confirm', ['title' => $savedCurrent->title]) }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.saved.delete') }}</button></form>
                    @endif
                </div>
            @else
                <details class="px-3 py-1.5 border-b border-line text-[13px]" data-saved-details>
                    <summary class="cursor-pointer text-brand-600">☆ {{ __('pms.saved.save_as') }}</summary>
                    <form method="POST" action="{{ route('reports.saved.store') }}" class="flex flex-wrap items-end gap-2 pt-2" data-saved-form>
                        @csrf
                        <input type="hidden" name="r" value="{{ $key }}">
                        <input type="hidden" name="from" value="{{ $filters['from']->format('d.m.Y') }}"><input type="hidden" name="to" value="{{ $filters['to']->format('d.m.Y') }}">
                        @if ($filters['room_type'])<input type="hidden" name="room_type" value="{{ $filters['room_type'] }}">@endif
                        @if ($filters['user'])<input type="hidden" name="user" value="{{ $filters['user'] }}">@endif
                        @if ($filters['unassigned'])<input type="hidden" name="unassigned" value="1">@endif
                        @if ($filters['clean'])<input type="hidden" name="clean" value="1">@endif
                        @if (! empty($filters['mode']))<input type="hidden" name="mode" value="{{ $filters['mode'] }}">@endif
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.saved.title_field') }}</span><input name="title" value="{{ __('pms.reports.r.'.$key) }}" maxlength="150" class="input w-64" required></label>
                        @if (array_intersect(['date', 'range'], $report['filters']))
                            <label class="flex items-center gap-1 h-8" title="{{ __('pms.saved.fixed_hint') }}"><input type="checkbox" name="fixed_dates" value="1"> {{ __('pms.saved.fixed_dates') }}</label>
                        @endif
                        @can('permission', 'reports.saved_share')<label class="flex items-center gap-1 h-8"><input type="checkbox" name="is_shared" value="1"> {{ __('pms.saved.share') }}</label>@endcan
                        <button class="btn">{{ __('pms.saved.save') }}</button>
                        <span class="text-[12px] text-muted">{{ __('pms.saved.hint') }}</span>
                    </form>
                </details>
            @endif
            <div class="flex-1 min-h-0 overflow-auto">
                @if ($result)
                    @include('reports._table', ['class' => 'grid-table min-w-full'])
                @else
                    <p class="p-4 text-muted">{{ __('pms.reports.hint') }}</p>
                @endif
            </div>
        @endif
        <div class="flex px-3 py-2 border-t border-line"><span class="text-[12px] text-muted">{{ __('pms.reports.footer', ['currency' => $base]) }}</span><a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a></div>
    </div>
</div>
<script>
    // Rapor ağacında arama: ada göre süzer, boş kalan grubun başlığını gizler; Enter ilk raporu açar
    (() => {
        const input = document.querySelector('[data-report-search]');
        input?.addEventListener('input', () => {
            const q = input.value.toLocaleLowerCase();
            // İki dilde ad ve numara (data-search), Türkçe ek farkı toleranslı (app.js pmsSearchMatch)
            const match = window.pmsSearchMatch ?? ((t, w) => t.toLocaleLowerCase().includes(w.toLocaleLowerCase()));
            document.querySelectorAll('[data-report-item]').forEach((a) => { a.hidden = q !== '' && ! match((a.dataset.search ?? '') + ' ' + a.textContent, input.value); });
            document.querySelectorAll('[data-report-group]').forEach((g) => {
                let n = g.nextElementSibling, any = false;
                while (n && n.matches('[data-report-item]')) { any ||= ! n.hidden; n = n.nextElementSibling; }
                g.hidden = ! any;
            });
        });
        input?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); document.querySelector('[data-report-item]:not([hidden])')?.click(); } });
    })();
</script>
@endsection
