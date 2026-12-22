{{-- No-show penceresinin içeriği. Canlı tutar app.js'te (data-fee-*), sunucu yeniden hesaplar (ManualNoShow). --}}
@php
    $money = fn ($v) => number_format((float) $v, 2, ',', '.');
    $cents = fn ($v) => (int) round((float) $v * 100);
@endphp
<div class="flex flex-col gap-2">
    <dl class="grid grid-cols-[8rem_1fr] gap-x-2 gap-y-0.5 text-[13px]">
        <dt class="text-muted">{{ __('pms.res.cols.guest') }}</dt><dd class="font-semibold">{{ $r->profile?->display_name }} · {{ $r->confirmation_number }}</dd>
        <dt class="text-muted">{{ __('pms.res.cols.room') }}</dt><dd>{{ $r->room?->number ?? __('pms.res.not_assigned') }} · {{ $r->roomType?->code }}</dd>
        <dt class="text-muted">{{ __('pms.nsh.dates') }}</dt><dd>{{ $r->arrival_date->format('d.m.Y') }} – {{ $r->departure_date->format('d.m.Y') }}</dd>
        @if ($quote)<dt class="text-muted">{{ __('pms.card.guarantee') }}</dt><dd>{{ $quote['guaranteed'] ? __('pms.nsh.guaranteed') : __('pms.nsh.not_guaranteed_label') }} ({{ $r->reservationType?->name }})</dd>@endif
    </dl>
    @if ($blocker)
        <p class="flash flash-error" role="alert" data-blocks-submit>{{ $blocker }}</p>
    @else
        <fieldset class="border border-line rounded p-2 grid gap-1.5" data-fee-form data-currency="{{ $quote['currency'] }}">
            <legend class="px-1 font-semibold">{{ __('pms.nsh.fee') }}</legend>
            @if ($quote['existing'] !== null)
                <p class="text-[12.5px]">{{ __('pms.nsh.existing', ['amount' => $money($quote['existing']).' '.$quote['currency']]) }}</p>
            @else
                @if ($quote['policy'])
                    <p class="text-[12.5px]" data-suggested="{{ $cents($quote['policy']['amount']) }}">{{ __('pms.nsh.policy', ['policy' => $quote['policy']['policy'], 'rule' => $quote['policy']['rule']]) }} <b>{{ $money($quote['policy']['amount']) }} {{ $quote['currency'] }}</b></p>
                @else
                    <p class="text-[12.5px] text-muted">{{ __('pms.nsh.'.$quote['not_applied']) }}</p>
                @endif
                @if ($quote['policy'] && ! $canOverride)
                    <input type="hidden" name="fee_shown" value="{{ $cents($quote['policy']['amount']) }}">
                    <p class="text-[12px] text-muted">{{ __('pms.nsh.policy_only') }}</p>
                @else
                    @php $free = $quote['not_applied'] === 'not_guaranteed' || ($quote['policy'] && (float) $quote['policy']['amount'] <= 0); @endphp
                    <div class="flex flex-wrap gap-x-4 gap-y-1" role="radiogroup" aria-label="{{ __('pms.nsh.fields.method') }}">
                        <label class="flex items-center gap-1.5"><input type="radio" name="fee_method" value="percent" required data-autofocus> {{ __('pms.nsh.methods.percent') }}</label>
                        <label class="flex items-center gap-1.5"><input type="radio" name="fee_method" value="amount"@if ($quote['policy'] && ! $free) checked @endif required> {{ __('pms.nsh.methods.amount') }}</label>
                        <label class="flex items-center gap-1.5"><input type="radio" name="fee_method" value="free"@if ($free) checked @endif required> {{ __('pms.nsh.methods.free') }}</label>
                    </div>
                    <div class="grid gap-1" data-fee-part="percent">
                        <label class="flex items-center gap-2"><span class="w-32">{{ __('pms.nsh.fields.percent') }}</span><input name="fee_percent" inputmode="decimal" required class="input w-24 text-right"> %</label>
                        @foreach ($quote['bases'] as $basis => $b)
                            <label class="flex items-center gap-1.5"><input type="radio" name="fee_basis" value="{{ $basis }}" required @disabled($b['amount'] === null) @if ($b['amount'] !== null) data-{{ $basis }}="{{ $cents($b['amount']) }}" data-basis-cents="{{ $cents($b['amount']) }}" @endif>
                                {{ __('pms.nsh.bases.'.$basis) }}: @if ($b['amount'] !== null) {{ $money($b['amount']) }} {{ $quote['currency'] }} @else <span class="text-danger">{{ __('pms.nsh.err_no_rate', ['currency' => $b['currency']]) }}</span> @endif</label>
                        @endforeach
                    </div>
                    <label class="flex items-center gap-2" data-fee-part="amount"><span class="w-32">{{ __('pms.nsh.fields.amount') }}</span><input name="fee_amount" inputmode="decimal" required value="{{ $quote['policy'] && ! $free ? $money($quote['policy']['amount']) : '' }}" class="input w-32 text-right"> {{ $quote['currency'] }}</label>
                    <p>{{ __('pms.nsh.result') }} <b data-fee-result>—</b> <span class="text-[12px] text-muted">{{ __('pms.pol.tax_included') }}</span></p>
                    <input type="hidden" name="fee_shown" value="">
                    <label class="flex items-center gap-2"><span class="w-32">{{ __($quote['policy'] ? 'pms.nsh.reason' : 'pms.nsh.fields.reason') }}</span><input name="fee_reason" maxlength="200" class="input flex-1"></label>
                    @if ($quote['policy'])<p class="text-[12px] text-muted">{{ __('pms.nsh.reason_hint') }}</p>@endif
                @endif
            @endif
        </fieldset>
        <p class="text-[12px] text-muted">{{ __('pms.nsh.hint') }}</p>
        <p class="text-[12px] text-muted">{{ __('pms.nsh.reinstate_hint') }}</p>
    @endif
</div>
