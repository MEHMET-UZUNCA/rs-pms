@extends('setup.catalog.layout', ['title' => __('pms.insp.setup_title'), 'subtitle' => __('pms.insp.setup_subtitle')])
@section('catalog')
<div class="grid lg:grid-cols-[22rem_1fr] gap-3 items-start">
    <section class="win !min-h-fit">
        <table class="grid-table" data-checklist-templates>
            <thead><tr><th class="w-20">{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th><th>{{ __('pms.insp.room_type') }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['is-inactive' => ! $r->is_active, 'bg-brand-50' => $current && $current->id === $r->id && ! $new])>
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('setup.inspection-checklists.index', ['id' => $r->id]) }}">{{ $r->code }}</a></td>
                    <td>{{ $r->name }}</td><td>{{ $r->room_type ?? __('pms.insp.all_types') }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="text-muted">{{ __('pms.insp.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="p-2"><a class="btn" href="{{ route('setup.inspection-checklists.index', ['id' => 'new']) }}" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a></div>
    </section>

    @php $row = $new ? null : $current; @endphp
    <section class="win !min-h-fit p-3 grid gap-3">
        <form method="POST" action="{{ $row ? route('setup.inspection-checklists.update', $row->id) : route('setup.inspection-checklists.store') }}" class="grid grid-cols-[9rem_1fr] gap-x-2 gap-y-1.5 items-center max-w-2xl" data-checklist-form>
            @csrf @if ($row) @method('PUT') @endif
            <label for="code">{{ __('pms.common.code') }} *</label><input id="code" name="code" value="{{ old('code', $row?->code) }}" maxlength="10" class="input uppercase w-32" required>
            <label for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ old('name', $row?->name) }}" maxlength="100" class="input" required>
            <label for="room_type_id">{{ __('pms.insp.room_type') }}</label>
            <select id="room_type_id" name="room_type_id" class="input"><option value="">{{ __('pms.insp.all_types') }}</option>
                @foreach ($roomTypes as $t)<option value="{{ $t->id }}" @selected((string) old('room_type_id', $row?->room_type_id) === (string) $t->id)>{{ $t->code }} {{ $t->name }}</option>@endforeach</select>
            <label for="sort">{{ __('pms.insp.sort') }}</label><input id="sort" name="sort" value="{{ old('sort', $row?->sort ?? 0) }}" inputmode="numeric" class="input w-20">
            <label for="is_active">{{ __('pms.common.active') }}</label><label class="flex items-center gap-2"><input type="checkbox" id="is_active" name="is_active" value="1" @checked(old('is_active', $row?->is_active ?? true))></label>
            <label for="steps" class="self-start pt-1">{{ __('pms.insp.steps') }} *</label>
            <div><textarea id="steps" name="steps" rows="12" class="input font-mono text-[13px]" required>{{ old('steps', $steps->map(fn ($s) => ($s->is_blocking ? '*' : '').$s->title)->implode("\n")) }}</textarea>
                <p class="text-[12px] text-muted mt-1">{{ __('pms.insp.steps_hint') }}</p></div>
            <span></span><div class="flex gap-2"><button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd">F10</span></button></div>
        </form>
        @if ($row)
            <form method="POST" action="{{ route('setup.inspection-checklists.destroy', $row->id) }}" data-confirm="{{ __('pms.catalog.confirm_delete', ['code' => $row->code]) }}">@csrf @method('DELETE')<button class="btn">{{ __('pms.common.delete') }}</button></form>
            <p class="text-[12.5px] text-muted">{{ __('pms.insp.used', ['count' => $inspections]) }}</p>
        @endif
        <p class="text-[12.5px] text-muted">{{ __('pms.insp.setup_hint') }}</p>
    </section>
</div>
@endsection
