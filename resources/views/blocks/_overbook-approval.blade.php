{{-- Kesin blok kapasiteyi aşıyor: reservations.overbooking yetkisi olan gerekçe yazıp aynı kaydı yeniden gönderir. $where: 'form' ya da 'grid' --}}
@if (session('block_overbook') === $where && Gate::allows('permission', 'reservations.overbooking'))
    <label class="flex-1 min-w-64 rounded border border-danger/40 bg-danger/5 p-2" data-block-overbook="{{ $where }}"><span class="field-label">{{ __('pms.block.over_reason') }}</span>
        <input name="overbook_reason" value="{{ old('overbook_reason') }}" maxlength="200" class="input" autofocus></label>
@endif
