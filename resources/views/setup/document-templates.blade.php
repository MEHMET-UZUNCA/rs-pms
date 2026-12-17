@extends('setup.catalog.layout', ['title' => __('pms.regc.templates_title'), 'subtitle' => __('pms.regc.templates_subtitle')])
@section('catalog')
<div class="grid lg:grid-cols-[22rem_1fr] gap-3 items-start">
    <section class="win !min-h-fit">
        <table class="grid-table" data-document-templates>
            <thead><tr><th>{{ __('pms.common.name') }}</th><th class="w-14">{{ __('pms.regc.language') }}</th><th class="w-16"></th></tr></thead>
            <tbody>
            @forelse ($rows as $t)
                <tr @class(['bg-brand-50' => $current && $current->id === $t->id && ! $new])>
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('setup.document-templates.index', ['id' => $t->id]) }}">{{ $t->name }}</a>
                        <div class="text-[11.5px] text-muted">{{ __('pms.regc.types.'.$t->type) }}</div></td>
                    <td>{{ strtoupper($t->language_code) }}</td><td>@if ($t->is_default)<span class="text-[11.5px]">{{ __('pms.regc.default') }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="3" class="text-muted">{{ __('pms.regc.no_templates') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="p-2"><a class="btn" href="{{ route('setup.document-templates.index', ['id' => 'new']) }}" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a></div>
    </section>

    @php $row = $new ? null : $current; @endphp
    <section class="win !min-h-fit p-3 grid gap-3">
        <form method="POST" action="{{ $row ? route('setup.document-templates.update', $row->id) : route('setup.document-templates.store') }}" class="grid grid-cols-[9rem_1fr] gap-x-2 gap-y-1.5 items-start max-w-3xl">
            @csrf @if ($row) @method('PUT') @endif
            <label for="type">{{ __('pms.regc.type') }}</label>
            <select id="type" name="type" class="input w-56">@foreach (\App\Http\Controllers\Setup\DocumentTemplateController::TYPES as $type)<option value="{{ $type }}" @selected(old('type', $row?->type) === $type)>{{ __('pms.regc.types.'.$type) }}</option>@endforeach</select>
            <label for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ old('name', $row?->name) }}" maxlength="100" class="input" required>
            <label for="language_code">{{ __('pms.regc.language') }}</label>
            <select id="language_code" name="language_code" class="input w-24">@foreach ($languages as $l)<option value="{{ $l }}" @selected(old('language_code', $row?->language_code ?? 'tr') === $l)>{{ strtoupper($l) }}</option>@endforeach</select>
            <label for="is_default">{{ __('pms.regc.default') }}</label><label class="flex items-center gap-2"><input type="checkbox" id="is_default" name="is_default" value="1" @checked(old('is_default', $row?->is_default ?? true))></label>
            <label for="body">{{ __('pms.regc.body') }} *</label>
            <textarea id="body" name="body" rows="14" maxlength="20000" class="input font-mono text-[12.5px]" required>{{ old('body', $row?->body ?? __('pms.regc.default_body')) }}</textarea>
            <span></span><p class="text-[12.5px] text-muted">{{ __('pms.regc.fields_hint') }} <code data-template-fields>{{ collect($fields)->map(fn ($f) => '{'.$f.'}')->implode(' ') }}</code></p>
            <span></span><div class="flex gap-2"><button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd">F10</span></button></div>
        </form>
        @if ($row)
            <form method="POST" action="{{ route('setup.document-templates.destroy', $row->id) }}" data-confirm="{{ __('pms.catalog.confirm_delete', ['code' => $row->name]) }}">@csrf @method('DELETE')<button class="btn">{{ __('pms.common.delete') }}</button></form>
        @endif
    </section>
</div>
@endsection
