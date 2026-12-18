{{-- SORU-35: iade alacak bakiyesini aştı — cashiering.refund_override hakkı olan amir nedenle onaylayıp aynı iadeyi yeniden gönderir. --}}
@if (session('refund_cap') || $errors->has('refund_reason'))
    @can('permission', 'cashiering.refund_override')
        <div class="w-full flex flex-wrap items-end gap-2 rounded border border-danger/40 bg-danger/5 p-2" data-refund-override>
            <label class="flex items-center gap-2"><input type="checkbox" name="refund_override" value="1" @checked(old('refund_override'))> {{ __('pms.refund_cap.override') }}</label>
            <label class="flex-1 min-w-48"><span class="field-label">{{ __('pms.refund_cap.reason') }}</span>
                <input name="refund_reason" value="{{ old('refund_reason') }}" maxlength="200" class="input @error('refund_reason') input-error @enderror"></label>
        </div>
    @else
        <p class="w-full text-[12.5px] text-danger" data-refund-blocked>{{ __('pms.refund_cap.need_supervisor') }}</p>
    @endcan
@endif
