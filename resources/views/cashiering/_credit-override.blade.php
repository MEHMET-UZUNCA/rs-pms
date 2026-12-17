{{-- Kredi limiti aşıldı (SORU-19 / 2): cashiering.credit_override yetkisi olan amir nedenle onaylayıp aynı kaydı yeniden gönderir. --}}
@if (session('credit_limit') || $errors->has('credit_reason'))
    @can('permission', 'cashiering.credit_override')
        <div class="w-full flex flex-wrap items-end gap-2 rounded border border-danger/40 bg-danger/5 p-2" data-credit-override>
            <label class="flex items-center gap-2"><input type="checkbox" name="credit_override" value="1" @checked(old('credit_override'))> {{ __('pms.credit.override') }}</label>
            <label class="flex-1 min-w-48"><span class="field-label">{{ __('pms.credit.reason') }}</span>
                <input name="credit_reason" value="{{ old('credit_reason') }}" maxlength="200" class="input @error('credit_reason') input-error @enderror"></label>
        </div>
    @else
        <p class="w-full text-[12.5px] text-danger" data-credit-blocked>{{ __('pms.credit.need_supervisor') }}</p>
    @endcan
@endif
