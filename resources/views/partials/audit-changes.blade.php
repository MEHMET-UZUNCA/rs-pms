{{-- Değişiklik kaydı satırının alanları: alan: eski → yeni. Uzun değer ve silinen satırlar tıklanınca tam açılır; adlar ekran dilinde. --}}
@php
    $old = json_decode((string) $log->old_values, true) ?: [];
    $new = json_decode((string) $log->new_values, true) ?: [];
    $text = \App\Support\Audit\AuditText::class;
@endphp
@foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $field)
    <div class="whitespace-normal break-words" data-audit-field="{{ $field }}"><span class="text-muted">{{ $text::label((string) $field) }}:</span>
        @if (array_key_exists($field, $old))
            @if ($text::isRows($old[$field]))
                <details class="inline-block align-top max-w-full" data-audit-rows="{{ count($old[$field]) }}">
                    <summary class="cursor-pointer"><span class="text-muted">({{ count($old[$field]) }})</span> <span class="line-through decoration-danger/50">{{ \Illuminate\Support\Str::limit($text::summary($old[$field]), 60) }}</span></summary>
                    @foreach ($old[$field] as $row)
                        <dl class="grid grid-cols-[max-content_minmax(0,1fr)] gap-x-3 border border-line rounded px-2 py-1 my-1">
                            @foreach ($text::row($row) as $label => $value)<dt class="text-muted">{{ $label }}</dt><dd class="whitespace-pre-wrap break-words">{{ $value }}</dd>@endforeach
                        </dl>
                    @endforeach
                </details>
            @else
                @include('partials.audit-value', ['full' => $text::value($old[$field], (string) $field), 'limit' => 60, 'class' => 'line-through decoration-danger/50'])
            @endif
        @endif
        @if (array_key_exists($field, $new)){{ array_key_exists($field, $old) ? '→' : '' }} @include('partials.audit-value', ['full' => $text::value($new[$field], (string) $field), 'limit' => 80, 'class' => 'font-medium'])@endif</div>
@endforeach
@if ($log->note)<div class="text-muted whitespace-normal break-words">{{ $log->note }}</div>@endif
