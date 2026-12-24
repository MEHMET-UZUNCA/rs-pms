{{-- Suite8 Exchange rates (rezervasyon düzeyi): sözleşme kuru ve yenileme ayarı. ContractExchangeRate; değiştirmek reservations.rate_override. --}}
@php
    $fxBase = \App\Domain\Core\Models\Property::query()->whereKey($r->property_id)->value('base_currency');
    $fxSettings = \App\Domain\Reservations\Services\ContractExchangeRate::settings($r);
    $fxDate = \App\Domain\Reservations\Services\ContractExchangeRate::date($r, null);
    $fxRate = $r->currency_code && $r->currency_code !== $fxBase ? \App\Domain\Reservations\Services\ContractExchangeRate::rate($r, $r->currency_code, null) : null;
    $fxOld = fn (string $f) => (string) old($f, $r->{$f} === null ? '' : (is_bool($r->{$f}) ? (int) $r->{$f} : $r->{$f}));
@endphp
<fieldset class="mt-3 rounded border border-line p-2 grid gap-1.5" data-fx-contract>
    <legend class="px-1 font-semibold">{{ __('pms.fxr.title') }}</legend>
    <p class="text-[12.5px]">
        {{ __('pms.fxr.contract') }}: <b data-fx-contract-date>{{ $fxDate ? \Carbon\Carbon::parse($fxDate)->format('d.m.Y') : __('pms.fxr.none') }}</b>
        @if ($fxRate) · {{ $r->currency_code }} = <b data-fx-contract-rate>{{ number_format($fxRate, 4, ',', '.') }}</b> {{ $fxBase }} @endif
        · {{ __('pms.global.o.refresh_method.'.$fxSettings['refresh_method']) }} · {{ __('pms.fxr.at_check_in') }}: {{ $fxSettings['refresh_at_check_in'] ? __('pms.common.yes') : __('pms.common.no') }}
    </p>
    @can('permission', 'reservations.rate_override')
        <div class="flex flex-wrap items-end gap-2" data-fx-refresh>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.fxr.at_check_in') }}</span>
                <select form="fx-refresh-form" name="fx_refresh_at_check_in" class="input"><option value="">{{ __('pms.fxr.inherit') }}</option>
                    <option value="1" @selected($fxOld('fx_refresh_at_check_in') === '1')>{{ __('pms.common.yes') }}</option><option value="0" @selected($fxOld('fx_refresh_at_check_in') === '0')>{{ __('pms.common.no') }}</option></select></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.rates.fx_refresh_method') }}</span>
                <select form="fx-refresh-form" name="fx_refresh_method" class="input"><option value="">{{ __('pms.fxr.inherit') }}</option>
                    @foreach (\App\Domain\Reservations\Services\ContractExchangeRate::METHODS as $m)<option value="{{ $m }}" @selected($fxOld('fx_refresh_method') === $m)>{{ __('pms.global.o.refresh_method.'.$m) }}</option>@endforeach</select></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.rates.fx_refresh_value') }}</span>
                <input form="fx-refresh-form" name="fx_refresh_value" type="number" min="1" max="365" class="input w-20" value="{{ $fxOld('fx_refresh_value') }}"></label>
            <label class="flex flex-col"><span class="field-label">{{ __('pms.rates.fx_refresh_day') }}</span>
                <select form="fx-refresh-form" name="fx_refresh_day" class="input"><option value=""></option>
                    @foreach (range(1, 7) as $d)<option value="{{ $d }}" @selected($fxOld('fx_refresh_day') === (string) $d)>{{ __('pms.global.o.refresh_day.'.$d) }}</option>@endforeach</select></label>
            <button form="fx-refresh-form" class="btn">{{ __('pms.common.save') }}</button>
        </div>
        <p class="text-[12px] text-muted">{{ __('pms.fxr.hint') }}</p>
    @endcan
</fieldset>
