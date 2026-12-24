{{-- Ayar ekranlarında kod seçimi. $list: alanın seçilebilir kodları (GlobalSettings::codeQuery, doğrulamayla aynı kural). Kayıtlı değer
     listede yoksa (uygun olmayan / etkin olmayan kod) sessizce kaybolmaz: seçili gösterilir ve uyarılır; kaydedilirse doğrulama reddeder. --}}
@php
    $val = (string) ($val ?? '');
    $unsuitable = $val !== '' && ! collect($list)->contains(fn ($c) => (string) $c->code === $val);
@endphp
<div class="flex flex-col">
    <select @isset($id) id="{{ $id }}" @endisset name="{{ $name }}" class="input" @if ($unsuitable) aria-invalid="true" @endif>
        @if (isset($none))<option value="">{{ $none }}</option>@endif
        @if ($unsuitable)<option value="{{ $val }}" selected>{{ $val }} — {{ __('pms.common.code_unsuitable') }}</option>@endif
        @foreach ($list as $c)<option value="{{ $c->code }}" @selected($val === (string) $c->code)>{{ $c->code }} {{ $c->name }}</option>@endforeach
    </select>
    @if ($unsuitable)<span class="text-[12px] text-danger" data-code-unsuitable="{{ $name }}">{{ __('pms.common.code_unsuitable_hint', ['code' => $val]) }}</span>@endif
</div>
