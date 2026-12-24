{{-- İptal penceresi: politikadan hesaplanan ceza (SORU-19/1). NavigatorController::penalty, pencere açılınca yüklenir. --}}
@php $money = fn ($v) => number_format((float) $v, 2, ',', '.'); @endphp
<fieldset class="border border-line rounded p-2 grid gap-1.5" data-cancel-penalty>
    <legend class="px-1 font-semibold">{{ __('pms.pol.penalty') }}</legend>
    <input type="hidden" name="penalty_shown" value="1">
    @if ($action === 'none')
        <p class="text-[12.5px] text-muted" data-policy-inactive>{{ __('pms.pol.inactive') }}</p>
    @elseif ($penalty)
        <p class="text-[12.5px]">{{ $penalty['policy'] }} · {{ $penalty['rule'] }}</p>
        <p><b data-penalty-amount>{{ $money($penalty['amount']) }} {{ $penalty['currency'] }}</b>@if ($penalty['amount'] > 0) @if ($taxIncluded)<span class="text-[12px] text-muted">{{ __('pms.pol.tax_included') }}</span>@endif @endif</p>
    @else
        <p class="text-[12.5px] text-muted">{{ __('pms.pol.no_penalty') }}</p>
    @endif
    @if (($penalty['amount'] ?? 0) > 0)
        {{-- Policies 6: Ask = iptal eden kişiye sorulur (kutu herkese açık, kaldırmak neden istemez); Automatic = kutuyu kaldırmak cezayı
             sıfırlamaktır: yalnız reservations.cancel_penalty yetkisiyle (neden zorunlu); yetkisizde kilitli --}}
        @if ($action === 'ask')
            <label class="flex items-center gap-2"><input type="checkbox" name="post_penalty" value="1" checked data-post-penalty data-ask> {{ __('pms.pol.ask_post', ['text' => $askText]) }}</label>
        @else
            <label class="flex items-center gap-2"><input type="checkbox" name="post_penalty" value="1" checked @disabled(! $canOverride) data-post-penalty> {{ __('pms.pol.post_to_folio') }}</label>
        @endif
    @endif
    @if ($canOverride)
        <div class="grid grid-cols-[9rem_1fr] gap-x-2 gap-y-1.5 items-center">
            <label for="penalty_amount">{{ __('pms.pol.penalty_amount') }} ({{ $currency }}) @if ($taxIncluded)<span class="text-[12px] text-muted">{{ __('pms.pol.tax_included') }}</span>@endif</label>
            <input id="penalty_amount" name="penalty_amount" value="{{ $penalty ? $money($penalty['amount']) : '' }}" inputmode="decimal" class="input text-right w-32">
            <label for="penalty_reason">{{ __('pms.pol.penalty_reason') }}</label>
            <input id="penalty_reason" name="penalty_reason" maxlength="200" class="input">
        </div>
        <p class="text-[12px] text-muted">{{ __('pms.pol.override_hint') }}</p>
    @endif
</fieldset>
