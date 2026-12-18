{{-- Ön büro → Eşleşmeyen taramalar (docs/23). Kimlik belgesi: yalnız attachments.manage + attachments.sensitive. --}}
@extends('layouts.app')
@section('title', __('pms.scan.title'))
@section('content')
@php
    $kb = fn ($b) => number_format(max(1, (int) round($b / 1024)), 0, ',', '.').' KB';
    $date = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d.m.Y') : '—';
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.scan.title') }}</span>
        @can('permission', 'setup.options')<a class="ml-auto text-brand-100 hover:underline font-normal text-[12px]" href="{{ route('setup.scan-inbox') }}">{{ __('pms.scan.settings_title') }}</a>@endcan</div>
    @if ($pathError)
        <div class="flash flash-error m-3 mb-0 font-semibold" role="alert" data-scan-path-error="{{ $pathError }}">{{ __('pms.scan.path_error') }} — {{ __('pms.scan.errors.'.$pathError) }}</div>
    @elseif (! $settings['enabled'])
        <p class="px-3 pt-2 text-[12.5px] text-muted" data-scan-disabled>{{ __('pms.scan.disabled') }}</p>
    @endif
    <div class="flex items-end gap-0.5 border-b border-line px-3 mt-2" role="tablist">
        @foreach (\App\Http\Controllers\FrontOffice\ScanInboxController::STATUSES as $s)
            <a href="{{ route('scan-inbox.index', ['status' => $s]) }}" role="tab" aria-selected="{{ $status === $s ? 'true' : 'false' }}"
               @class(['px-3 h-8 -mb-px inline-flex items-center border rounded-t text-[13px]', 'bg-surface border-line border-b-surface font-semibold' => $status === $s, 'border-transparent text-muted' => $status !== $s])>
                {{ __('pms.scan.statuses.'.$s) }} ({{ $counts[$s] ?? 0 }})</a>
        @endforeach
    </div>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table" data-scan-rows>
            <thead><tr><th>{{ __('pms.scan.received') }}</th><th>{{ __('pms.scan.file') }}</th><th>{{ __('pms.scan.ocr') }}</th><th>{{ __('pms.scan.mrz') }}</th>
                <th>{{ $status === 'pending' ? __('pms.scan.suggestions') : __('pms.scan.linked_to') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                @php $mrz = \App\Domain\Core\Services\Scan\ScanInboxService::mrzOf($row); $sugg = (array) json_decode((string) $row->suggestions, true); @endphp
                <tr data-scan="{{ $row->id }}" class="align-top">
                    <td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($row->received_at)->format('d.m.Y H:i') }}</td>
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('scan-inbox.preview', $row->id) }}" target="_blank" rel="noopener noreferrer">{{ $row->original_name }}</a>
                        <div class="text-[11px] text-muted">{{ $kb($row->size) }}</div></td>
                    <td data-ocr-status="{{ $row->ocr_status }}" @class(['text-danger font-semibold' => in_array($row->ocr_status, ['failed', 'unavailable', 'no_mrz', 'invalid'], true)])>
                        {{ __('pms.scan.ocr_statuses.'.$row->ocr_status) }}
                        @if ($row->ocr_excerpt)
                            {{-- tanı: ham OCR'ın ilk satırları (rakam dizileri maskeli); sayfa kimlik belgesi yetkisi ister --}}
                            <pre class="text-[11px] text-muted font-normal whitespace-pre-wrap mt-1 max-w-56" data-ocr-excerpt title="{{ __('pms.scan.ocr_excerpt') }}">{{ $row->ocr_excerpt }}</pre>
                        @elseif ($row->ocr_error)
                            <div class="text-[11px] text-muted font-normal mt-1" data-ocr-error>{{ $row->ocr_error }}</div>
                        @endif</td>
                    <td class="text-[12px]">
                        @if ($mrz)
                            <div><b>{{ $mrz['last_name'] }}</b>, {{ $mrz['first_name'] }}</div>
                            <div>{{ __('pms.prof.doc_types.'.($mrz['document_type'] ?? 'passport')) }} {{ $mrz['document_number'] }} · {{ $mrz['nationality'] }}</div>
                            <div>{{ __('pms.scan.birth') }} {{ $date($mrz['birth_date'] ?? null) }} · {{ __('pms.scan.expiry') }} {{ $date($mrz['expiry_date'] ?? null) }}</div>
                        @else — @endif
                    </td>
                    <td class="text-[12px]">
                        @if ($status === 'pending')
                            @forelse ($sugg as $c)
                                <div data-suggestion="{{ $c['profile_id'] }}"><span class="font-semibold tabular-nums">{{ $c['score'] }}</span> {{ $c['name'] }}
                                    @if ($c['reservation_id']) · {{ $confirmations[$c['reservation_id']] ?? '' }}@endif
                                    @if ($c['unverified'] ?? false)<div class="text-danger font-semibold" data-suggestion-unverified>{{ __('pms.scan.unverified') }}</div>@endif</div>
                            @empty <span class="text-muted">{{ __('pms.scan.no_suggestion') }}</span>
                            @endforelse
                        @else
                            {{ $row->profile_name }} @if ($row->confirmation_number) · {{ $row->confirmation_number }}@endif
                            <div class="text-muted">{{ $row->linked_at ? \Illuminate\Support\Carbon::parse($row->linked_at)->format('d.m.Y H:i') : '' }} {{ $row->auto_linked ? __('pms.scan.auto') : $row->username }}</div>
                        @endif
                    </td>
                    <td class="whitespace-nowrap">
                        @if ($status === 'pending')
                            <form method="POST" action="{{ route('scan-inbox.link', $row->id) }}" class="flex flex-col gap-1" data-scan-link>@csrf
                                <select name="target" class="input !h-7" aria-label="{{ __('pms.scan.target') }}" data-scan-target>
                                    @foreach ($sugg as $c)
                                        <option value="{{ $c['reservation_id'] ? 'r:'.$c['reservation_id'] : 'p:'.$c['profile_id'] }}">{{ $c['score'] }} — {{ $c['name'] }}{{ $c['reservation_id'] ? ' · '.($confirmations[$c['reservation_id']] ?? '') : '' }}</option>
                                    @endforeach
                                    <option value="">{{ __('pms.scan.manual_target') }}</option>
                                </select>
                                <input name="target" class="input !h-7" placeholder="{{ __('pms.scan.target_hint') }}" maxlength="30" @if ($sugg) disabled @endif data-scan-target-text>
                                @if ($mrz['valid'] ?? false)
                                    <label class="text-[12px] flex items-center gap-1"><input type="checkbox" name="fill_identity" value="1"> {{ __('pms.scan.fill_identity') }}</label>
                                @elseif ($mrz)
                                    <div class="text-[12px] text-muted" data-no-fill-identity>{{ __('pms.scan.fill_identity_invalid') }}</div>
                                @endif
                                <div class="flex gap-1"><button class="btn btn-primary !h-7">{{ __('pms.scan.link') }}</button></div>
                            </form>
                            <div class="flex gap-1 mt-1">
                                <form method="POST" action="{{ route('scan-inbox.retry', $row->id) }}">@csrf<button class="btn !h-7">{{ __('pms.scan.retry') }}</button></form>
                                <form method="POST" action="{{ route('scan-inbox.ignore', $row->id) }}" data-confirm="{{ __('pms.scan.ignore_confirm') }}">@csrf<button class="btn !h-7">{{ __('pms.scan.ignore') }}</button></form>
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-muted">{{ __('pms.scan.empty') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<script>
    // Öneri seçili değilse ("Elle…") metin kutusu açılır; aynı adlı iki alandan yalnız etkin olan gönderilir
    document.querySelectorAll('[data-scan-link]').forEach((f) => {
        const sel = f.querySelector('[data-scan-target]'), txt = f.querySelector('[data-scan-target-text]');
        const sync = () => { const manual = sel.value === ''; txt.disabled = ! manual; sel.name = manual ? '' : 'target'; };
        sel.addEventListener('change', sync); sync();
    });
</script>
@endsection
