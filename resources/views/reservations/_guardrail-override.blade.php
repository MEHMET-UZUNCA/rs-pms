{{-- Fiyat sınırı aşıldı (SORU-19 / 3d): reservations.guardrail_override yetkisi olan amir nedenle onaylayıp aynı kaydı yeniden gönderir.
     $where: 'card' (elle fiyat) ya da 'nights' (gece fiyatları); $form: alanların bağlanacağı form kimliği (boşsa içinde bulunduğu form). --}}
@if (session('guardrail') === $where || ($errors->has('guardrail_reason') && old('guardrail_where') === $where))
    @can('permission', 'reservations.guardrail_override')
        <div class="w-full flex flex-wrap items-end gap-2 rounded border border-danger/40 bg-danger/5 p-2 col-span-2" data-guardrail-override="{{ $where }}">
            <input type="hidden" name="guardrail_where" value="{{ $where }}" @if ($form ?? null) form="{{ $form }}" @endif>
            <label class="flex items-center gap-2"><input type="checkbox" name="guardrail_override" value="1" @checked(old('guardrail_override')) @if ($form ?? null) form="{{ $form }}" @endif> {{ __('pms.guardrail.override') }}</label>
            <label class="flex-1 min-w-48"><span class="field-label">{{ __('pms.guardrail.reason') }}</span>
                <input name="guardrail_reason" value="{{ old('guardrail_reason') }}" maxlength="200" class="input @error('guardrail_reason') input-error @enderror" @if ($form ?? null) form="{{ $form }}" @endif></label>
        </div>
    @else
        <p class="w-full text-[12.5px] text-danger col-span-2" data-guardrail-blocked>{{ __('pms.guardrail.need_supervisor') }}</p>
    @endcan
@endif
