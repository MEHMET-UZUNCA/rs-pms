{{-- Rapor tablosu (ekran ve yazdırma ortak). $result: columns [[kolon, tür]], rows, totals; isteğe bağlı group: ['by' => kolon, 'sum' => [kolonlar]].
     Gruplu raporda (Suite8 Crystal düzeni: grup başlığı, ayrıntı satırları, grup toplamı) grup kolonu ayrıntıdan çıkar, başlık satırına
     yazılır; her grubun altında "Ara toplam" (sum kolonları), en altta genel toplam (totals). Satırlar grup sırasıyla gelir (ReportBuilder). --}}
@php
    $num = fn ($c) => in_array($c[1], ['money', 'int', 'pct', 'row'], true);
    $group = $result['group'] ?? null;
    $cols = $group ? array_values(array_filter($result['columns'], fn ($c) => $c[0] !== $group['by'])) : $result['columns'];
    $byLabel = $group ? __('pms.reports.col.'.$group['by']) : null;
    $sections = $group ? collect($result['rows'])->groupBy(fn ($r) => (string) ($r[$group['by']] ?? ''))->all() : ['' => $result['rows']];
    $subtotal = function ($rows) use ($group, $cols) {
        $row = [];
        foreach ($group['sum'] as $k) {
            $type = collect($cols)->firstWhere(0, $k)[1] ?? 'money';
            if (collect($rows)->every(fn ($r) => ($r[$k] ?? null) === null)) {
                continue;   // değeri olmayan kolonun ara toplamı boş kalır (0 yazılmaz)
            }
            $s = collect($rows)->sum(fn ($r) => (float) ($r[$k] ?? 0));
            $row[$k] = $type === 'int' ? (int) round($s) : round($s, 2);
        }
        $first = $cols[0][0];

        return (isset($row[$first]) ? [] : [$first => __('pms.reports.subtotal')]) + $row;
    };
    $totals = $result['totals'];
    if ($group && $totals && isset($totals[$group['by']]) && ! isset($totals[$cols[0][0]])) {
        $totals[$cols[0][0]] = $totals[$group['by']];   // "Toplam" yazısı grup kolonundaysa ilk kolona
    }
    $td = fn ($c) => ['r text-right tabular-nums whitespace-nowrap' => $num($c), 'whitespace-nowrap tabular-nums' => $c[1] === 'date'];
@endphp
<table class="{{ $class ?? '' }}" data-report-table @if ($group) data-report-grouped="{{ $group['by'] }}" @endif>
    <thead><tr>@foreach ($cols as $c)<th @class(['r text-right' => $num($c)])>{{ __('pms.reports.col.'.$c[0]) }}</th>@endforeach</tr></thead>
    @forelse ($sections as $name => $rows)
        <tbody>
        @if ($group)
            <tr class="report-group" data-report-group="{{ $name }}"><td colspan="{{ count($cols) }}"><span class="report-group-label">{{ $byLabel }}:</span> {{ $name !== '' ? $name : '—' }}</td></tr>
        @endif
        @forelse ($rows as $row)
            <tr>@foreach ($cols as $c)<td @class($td($c))>@include('reports._cell', ['col' => $c, 'row' => $row])</td>@endforeach</tr>
        @empty
            <tr><td colspan="{{ count($cols) }}" class="text-center text-muted py-6">{{ __('pms.common.no_records') }}</td></tr>
        @endforelse
        @if ($group && $group['sum'])
            @php $sub = $subtotal($rows); @endphp
            <tr class="report-subtotal" data-report-subtotal="{{ $name }}">@foreach ($cols as $c)<td @class($td($c))>@include('reports._cell', ['col' => $c, 'row' => $sub])</td>@endforeach</tr>
        @endif
        </tbody>
    @empty
        <tbody><tr><td colspan="{{ count($cols) }}" class="text-center text-muted py-6">{{ __('pms.common.no_records') }}</td></tr></tbody>
    @endforelse
    @if ($totals && $result['rows'])
        <tfoot><tr class="font-semibold report-total">@foreach ($cols as $c)<td @class(['r text-right tabular-nums whitespace-nowrap' => $num($c)])>@include('reports._cell', ['col' => $c, 'row' => $totals])</td>@endforeach</tr></tfoot>
    @endif
</table>
@if (! empty($result['note']))<p class="px-3 py-2 text-[13px] font-semibold" data-report-note>{{ $result['note'] }}</p>@endif
