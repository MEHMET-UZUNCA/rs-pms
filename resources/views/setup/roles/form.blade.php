@extends('layouts.app')
@section('title', $role->id ? __('pms.roles.edit_title', ['name' => $role->code]) : __('pms.roles.new_title'))
@section('content')
@php $checked = array_map('intval', old('permissions', $assigned)); $system = $role->id && \App\Domain\Users\Services\UserAdminService::isSystemRole($role->code); @endphp
<form method="POST" action="{{ $role->id ? route('setup.roles.update', $role->id) : route('setup.roles.store') }}" class="win flex-1">
    @csrf
    @if ($role->id && ! $readOnly) @method('PUT') @endif
    <div class="win-title"><span>{{ $role->id ? __('pms.roles.edit_title', ['name' => $role->code]) : __('pms.roles.new_title') }}</span></div>

    @if ($errors->any())
        <div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
    @endif

    @if ($readOnly)<p class="flash border-line m-3 mb-0" role="note" data-read-only>{{ __('pms.roles.read_only', ['code' => $role->code]) }}</p>@endif

    <div class="flex flex-1 min-h-0 max-lg:flex-col">
        <section class="w-80 shrink-0 p-3 flex flex-col gap-2.5 border-r border-line max-lg:w-full max-lg:border-r-0 max-lg:border-b">
            <div>
                <label class="field-label" for="code">{{ __('pms.common.code') }} *</label>
                <input id="code" name="code" value="{{ $system ? $role->code : old('code', $role->code) }}" maxlength="40" class="input {{ $system ? 'bg-panel text-muted' : 'uppercase' }} @error('code') input-error @enderror" required @if ($system) readonly @else autofocus @endif>
                @if ($system)<p class="text-[12px] text-muted" data-system-role>{{ __('pms.roles.system_code_hint') }}</p>@endif
            </div>
            <div>
                <label class="field-label" for="name">{{ __('pms.common.name') }} *</label>
                <input id="name" name="name" value="{{ old('name', $role->name) }}" maxlength="100" class="input @error('name') input-error @enderror" required @readonly($readOnly)>
            </div>
            <p class="text-[12px] text-muted">{{ __('pms.roles.hint') }}</p>
            <p class="flash border-line text-muted text-[12px]" data-roles-global>{{ __('pms.roles.global_notice') }}</p>
        </section>

        <section class="flex-1 min-w-0 min-h-0 overflow-auto p-3 grid gap-3 content-start md:grid-cols-2">
            @foreach ($permissions as $group => $items)
                <table class="grid-table border border-line rounded" data-permission-group="{{ $group }}">
                    <thead><tr><th class="w-8"><input type="checkbox" @disabled($readOnly) data-check-all aria-label="{{ __('pms.roles.select_all') }}"></th><th>{{ __('pms.roles.groups.'.$group) }}</th></tr></thead>
                    <tbody>
                    @foreach ($items as $p)
                        <tr><td><input type="checkbox" id="perm-{{ $p->id }}" name="permissions[]" value="{{ $p->id }}" @disabled($readOnly) @checked(in_array((int) $p->id, $checked, true))></td>
                            <td><label for="perm-{{ $p->id }}">{{ __('pms.roles.perm.'.str_replace('.', '_', $p->code)) }} <span class="text-muted text-[11px]">{{ $p->code }}</span></label></td></tr>
                    @endforeach
                    </tbody>
                </table>
            @endforeach
        </section>
    </div>

    <div class="flex items-center gap-2 px-3 py-2 border-t border-line">
        @unless ($readOnly)<button class="btn btn-primary ml-auto" data-hotkey="f10 ctrl+enter">{{ __('pms.common.ok') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>@endunless
        <a href="{{ route('setup.roles.index', ['selected' => $role->id]) }}" class="btn {{ $readOnly ? 'ml-auto' : '' }}" data-hotkey="escape">{{ __($readOnly ? 'pms.common.close' : 'pms.common.cancel') }} <span class="kbd">Esc</span></a>
    </div>
</form>
@endsection
