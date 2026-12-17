@extends('setup.catalog.layout', ['title' => __('pms.tax_ex.title'), 'subtitle' => __('pms.tax_ex.subtitle')])
@section('catalog')
@unless ($enabled)
    <div class="flash flash-error mb-2" role="status" data-tax-ex-off>{{ __('pms.tax_ex.disabled_hint') }}</div>
@endunless
<div class="grid lg:grid-cols-[22rem_1fr] gap-3 items-start">
    <section class="win !min-h-fit">
        <table class="grid-table" data-tax-exemptions>
            <thead><tr><th class="w-20">{{ __('pms.common.code') }}</th><th>{{ __('pms.common.name') }}</th><th class="w-14 text-right">{{ __('pms.tax_ex.codes') }}</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr @class(['is-inactive' => ! $r->is_active, 'bg-brand-50' => $current && $current->id === $r->id && ! $new])>
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('setup.tax-exemptions.index', ['id' => $r->id]) }}">{{ $r->code }}</a></td>
                    <td>{{ $r->name }}</td><td class="text-right tabular-nums">{{ $counts[$r->id] ?? 0 }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="text-muted">{{ __('pms.tax_ex.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="p-2"><a class="btn" href="{{ route('setup.tax-exemptions.index', ['id' => 'new']) }}" data-hotkey="alt+n">{{ __('pms.common.new') }} <span class="kbd">Alt+N</span></a></div>
    </section>

    @php $row = $new ? null : $current; @endphp
    <section class="win !min-h-fit p-3">
        <form method="POST" action="{{ $row ? route('setup.tax-exemptions.update', $row->id) : route('setup.tax-exemptions.store') }}" id="tax-ex-form" class="grid gap-2">
            @csrf @if ($row) @method('PUT') @endif
            <div class="grid grid-cols-[9rem_1fr] gap-x-2 gap-y-1.5 items-center max-w-2xl">
                <label for="code">{{ __('pms.common.code') }} *</label><input id="code" name="code" value="{{ old('code', $row?->code) }}" maxlength="10" class="input uppercase w-32" required>
                <label for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ old('name', $row?->name) }}" maxlength="100" class="input" required>
                <label for="invoice_note">{{ __('pms.tax_ex.invoice_note') }}</label><input id="invoice_note" name="invoice_note" value="{{ old('invoice_note', $row?->invoice_note) }}" maxlength="200" class="input" placeholder="{{ __('pms.tax_ex.invoice_note_hint') }}">
                <label for="is_active">{{ __('pms.common.active') }}</label><label class="flex items-center gap-2"><input type="checkbox" id="is_active" name="is_active" value="1" @checked(old('is_active', $row?->is_active ?? true))></label>
            </div>
            <fieldset class="border border-line rounded p-2">
                <legend class="px-1 font-semibold">{{ __('pms.tax_ex.codes_title') }}</legend>
                <p class="text-[12.5px] text-muted mb-1">{{ __('pms.tax_ex.codes_hint') }}</p>
                <div class="grid sm:grid-cols-2 xl:grid-cols-3 gap-x-4 gap-y-0.5 max-h-[50vh] overflow-auto" data-tax-ex-codes>
                    @php $checked = old('codes') !== null ? array_map('intval', (array) old('codes')) : $selected; @endphp
                    @foreach ($codes as $c)
                        <label class="flex items-center gap-2 text-[13px]"><input type="checkbox" name="codes[]" value="{{ $c->id }}" @checked(in_array((int) $c->id, $checked, true))>
                            <span class="font-semibold w-12">{{ $c->code }}</span> {{ $c->name }} @unless ($c->is_tax_inclusive)<span class="text-[11px] text-muted">({{ __('pms.tax_ex.exclusive') }})</span>@endunless</label>
                    @endforeach
                </div>
            </fieldset>
            @if ($row && $usage)
                <p class="text-[12.5px] text-muted">{{ __('pms.tax_ex.usage', $usage) }}</p>
            @endif
            <div class="flex gap-2">
                <button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd">F10</span></button>
            </div>
        </form>
        @if ($row)
            <form method="POST" action="{{ route('setup.tax-exemptions.destroy', $row->id) }}" class="mt-2" data-confirm="{{ __('pms.catalog.confirm_delete', ['code' => $row->code]) }}">@csrf @method('DELETE')<button class="btn">{{ __('pms.common.delete') }}</button></form>
        @endif
    </section>
</div>
<p class="text-[12.5px] text-muted mt-2 max-w-5xl">{{ __('pms.tax_ex.hint') }}</p>
@endsection
