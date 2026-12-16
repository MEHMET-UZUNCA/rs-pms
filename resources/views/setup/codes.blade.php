@extends('setup.catalog.layout', ['title' => __('pms.codes.title').' — '.__('pms.codes.tables.'.$key), 'subtitle' => __('pms.codes.subtitle')])
@section('catalog')
@php
    $fields = $def['fields'];
    $canDelete = $def['delete'] ?? true;
    $label = fn ($f) => __('pms.codes.fields.'.$f);
@endphp
<div class="grid gap-4 lg:grid-cols-[14rem_1fr]">
    <nav class="flex flex-col text-[13px]" aria-label="{{ __('pms.codes.title') }}" data-code-tables>
        @foreach (\App\Http\Controllers\Setup\CodeTableController::TABLES as $k => $d)
            <a href="{{ route('setup.codes', $k) }}" @class(['flex justify-between px-2 py-1 rounded hover:bg-brand-50', 'bg-brand-100 font-semibold' => $k === $key])>
                <span>{{ __('pms.codes.tables.'.$k) }}</span><span class="text-muted">{{ $counts[$k] }}</span></a>
        @endforeach
    </nav>
    <div class="min-w-0 overflow-x-auto">
        <table class="grid-table" data-code-table="{{ $key }}">
            <thead><tr>
                @foreach ($fields as $f => $type)<th @class(['text-center w-16' => $type === 'bool', 'w-20 text-right' => $type === 'int' || $type === 'money', 'w-20' => $type === 'color', 'w-28' => $f === 'code'])>{{ $label($f) }}</th>@endforeach
                <th class="w-36"></th>
            </tr></thead>
            <tbody>
            @foreach ($rows->push(null) as $r)
                @php $form = $r ? 'code-'.$r->id : 'code-new'; @endphp
                <tr @class(['bg-brand-50/40' => ! $r, 'is-inactive' => $r && array_key_exists('is_active', $fields) && ! $r->is_active])>
                    @foreach ($fields as $f => $type)
                        @php [$kind, $arg] = array_pad(explode(':', $type, 2), 2, null); $val = $r?->{$f}; @endphp
                        <td @class(['text-center' => $kind === 'bool'])>
                            @switch($kind)
                                @case('bool')<input type="checkbox" form="{{ $form }}" name="{{ $f }}" value="1" @checked($r ? $val : in_array($f, ['is_active', 'deducts_inventory'], true)) aria-label="{{ $label($f) }}">@break
                                @case('int')<input form="{{ $form }}" name="{{ $f }}" value="{{ $val ?? ($f === 'sort' ? 0 : '') }}" inputmode="numeric" class="input text-right" aria-label="{{ $label($f) }}">@break
                                @case('money')<input form="{{ $form }}" name="{{ $f }}" value="{{ $val !== null ? number_format((float) $val, 2, ',', '') : '' }}" inputmode="decimal" class="input w-24 text-right" aria-label="{{ $label($f) }}">@break
                                @case('time')<input form="{{ $form }}" name="{{ $f }}" value="{{ $val ? substr((string) $val, 0, 5) : '' }}" placeholder="18:00" class="input w-20 text-center" aria-label="{{ $label($f) }}">@break
                                @case('color')<input form="{{ $form }}" name="{{ $f }}" type="color" value="{{ $val ?: '#2563eb' }}" class="h-8 w-12 rounded border border-line" aria-label="{{ $label($f) }}">@break
                                @case('select')<select form="{{ $form }}" name="{{ $f }}" class="input min-w-36" aria-label="{{ $label($f) }}"><option value="">—</option>@foreach ($options[$f] as $o)<option value="{{ $o->id }}" @selected((int) $val === (int) $o->id)>{{ $o->code }} {{ $o->name }}</option>@endforeach</select>@break
                                @case('enum')<select form="{{ $form }}" name="{{ $f }}" class="input min-w-32" aria-label="{{ $label($f) }}">@foreach (explode('|', $arg) as $o)<option value="{{ $o }}" @selected((string) $val === $o)>{{ $o === '' ? '—' : __('pms.codes.values.'.$o) }}</option>@endforeach</select>@break
                                @case('long')<input form="{{ $form }}" name="{{ $f }}" value="{{ $val }}" maxlength="{{ $arg }}" class="input min-w-64" aria-label="{{ $label($f) }}">@break
                                @default<input form="{{ $form }}" name="{{ $f }}" value="{{ $val ?? ($f === 'code' || $f === 'name' ? old($f) : '') }}" maxlength="{{ $arg }}" @class(['input', 'uppercase' => $f === 'code', 'min-w-48' => $f === 'name']) aria-label="{{ $label($f) }}">
                            @endswitch
                        </td>
                    @endforeach
                    <td class="whitespace-nowrap">
                        @if ($r)
                            <form method="POST" action="{{ route('setup.codes.update', [$key, $r->id]) }}" id="{{ $form }}" class="inline">@csrf @method('PUT')<button class="btn !h-7">{{ __('pms.common.ok') }}</button></form>
                            @if ($canDelete)<form method="POST" action="{{ route('setup.codes.destroy', [$key, $r->id]) }}" class="inline" data-confirm="{{ __('pms.catalog.confirm_delete', ['code' => $r->code]) }}">@csrf @method('DELETE')<button class="btn !h-7">{{ __('pms.common.delete') }}</button></form>@endif
                        @else
                            <form method="POST" action="{{ route('setup.codes.store', $key) }}" id="code-new">@csrf<button class="btn btn-primary !h-7">{{ __('pms.common.new') }}</button></form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <p class="text-[12.5px] text-muted mt-2 max-w-4xl">{{ __('pms.codes.hints.'.$key) }}</p>
    </div>
</div>
@endsection
