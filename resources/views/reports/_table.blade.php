{{-- Rapor tablosu (ekran ve yazdırma ortak). $result: columns [[kolon, tür]], rows, totals; isteğe bağlı group: ['by' => kolon, 'sum' => [kolonlar]].
     Gruplu raporda (Suite8 Crystal düzeni: grup başlığı, ayrıntı satırları, grup toplamı) grup kolonu ayrıntıdan çıkar, başlık satırına
     yazılır; her grubun altında "Ara toplam" (sum kolonları), en altta genel toplam (totals). Satırlar grup sırasıyla gelir (ReportBuilder).
     HATA-156: gruplama satırın gizli anahtarıyla (_group: kaydın kimliği), adla değil; aynı adlı iki grubun başlığına _group_hint eklenir
     (ör. profil no). Anahtarı olmayan eski arşiv paketleri görünen değere göre gruplanır. Gizli anahtarlar kolon olmadığı için CSV'ye girmez. --}}
@php
    $num = fn ($c) => in_array($c[1], ['money', 'int', 'pct', 'row'], true);
    $group = $result['group'] ?? null;
    $cols = $group ? array_values(array_filter($result['columns'], fn ($c) => $c[0] !== $group['by'])) : $result['columns'];
    $byLabel = $group ? __('pms.reports.col.'.$group['by']) : null;
    $sections = $group ? collect($result['rows'])->groupBy(fn ($r) => (string) ($r['_group'] ?? $r[$group['by']] ?? ''))->all() : ['' => $result['rows']];
    $labels = [];
    if ($group) {
        foreach ($sections as $key => $rows) {
            $labels[$key] = (string) (collect($rows)->first()[$group['by']] ?? '');
        }
        $seen = array_count_values($labels);
        foreach ($sections as $key => $rows) {
            if ($seen[$labels[$key]] > 1) {   // aynı adlı ayrı kayıtlar: ayırt edici ek
                $labels[$key] .= ' · '.(collect($rows)->first()['_group_hint'] ?? $key);
            }
        }
    }
    $subtotal = function ($rows) use ($group, $cols) {
        $row = [];
        if (isset($group['only'])) {   // ara toplam yalnız bu kolonu dolu satırlardan (P4329: kod fiyatı olan geceler)
            $rows = collect($rows)->filter(fn ($r) => ($r[$group['only']] ?? null) !== null)->all();
        }
        foreach ($group['sum'] as $k) {
            $type = collect($cols)->firstWhere(0, $k)[1] ?? 'money';
            $mixed = isset($group['currency']) && collect($rows)->pluck($group['currency'])->filter()->unique()->count() > 1;
            if (collect($rows)->every(fn ($r) => ($r[$k] ?? null) === null) || ($mixed && $type === 'money')) {   // farklı para birimleri toplanmaz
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
    @forelse ($sections as $key => $rows)
        @php $name = $labels[$key] ?? ''; @endphp
        <tbody>
        @if ($group)
            <tr class="report-group" data-report-group="{{ $name }}" data-report-group-key="{{ $key }}"><td colspan="{{ count($cols) }}"><span class="report-group-label">{{ $byLabel }}:</span> {{ $name !== '' ? $name : '—' }}</td></tr>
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
