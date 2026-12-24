@extends('layouts.app')
@php
    $money = fn ($v) => number_format((float) $v, 2, ',', '.');
    $title = $reservation ? __('pms.billing.title').' — '.$reservation->profile?->display_name : __('pms.billing.fa_title', ['name' => $folio?->folio_number.' '.$folio?->name]);
    $target = $reservation ? ['reservation_id' => $reservation->id, 'window' => $current] : ['folio_id' => $folio?->id];
    $closed = $folio && $folio->status === 'closed';
    $canPost = Gate::allows('permission', 'cashiering.post') && ! $closed && (! $reservation || in_array($reservation->status, ['in_house', 'confirmed', 'tentative'], true));
    $url = fn (int $n) => $reservation ? route('billing.reservation', [$reservation, 'window' => $n] + ($showReversed ? ['corrections' => 1] : [])) : '#';
@endphp
@section('title', $title)
@section('content')
<div class="win flex-1">
    <div class="win-title">
        <span>{{ $title }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.billing.total_balance') }}: {{ $money($windows->sum('balance')) }}</span>
    </div>

    @if ($reservation)
        <div class="flex flex-wrap gap-x-6 gap-y-1 px-3 py-2 border-b border-line text-[13px]">
            <span><span class="text-muted">{{ __('pms.billing.room') }}:</span> <b>{{ $reservation->room?->number ?? '—' }}</b> {{ $reservation->roomType?->code }}</span>
            <span><span class="text-muted">{{ __('pms.billing.stay') }}:</span> {{ $reservation->arrival_date->format('d.m.Y') }} – {{ $reservation->departure_date->format('d.m.Y') }}</span>
            <span><span class="text-muted">{{ __('pms.billing.rate') }}:</span> {{ $reservation->rateCode?->code }}</span>
            <span><span class="text-muted">{{ __('pms.res.status') }}:</span> {{ __('pms.res.statuses.'.$reservation->status) }}</span>
            <span><span class="text-muted">{{ __('pms.res.conf_no') }}:</span> {{ $reservation->confirmation_number }}</span>
        </div>
        <nav class="flex flex-wrap gap-0.5 px-2 pt-2 border-b border-line" aria-label="Windows">
            @foreach (range(1, 8) as $n)
                @php $w = $windows->get($n); @endphp
                <a href="{{ $url($n) }}" data-hotkey="alt+{{ $n }}" @class(['px-3 h-8 -mb-px inline-flex items-center gap-2 border rounded-t text-[13px] whitespace-nowrap',
                    'bg-panel border-line border-b-panel font-semibold' => $n === $current, 'border-transparent hover:bg-brand-50' => $n !== $current, 'text-muted' => ! $w])>
                    {{ __('pms.billing.window', ['n' => $n]) }}@if ($windowTypes[$n] ?? null)<span class="text-[12px] text-muted" data-window-type>{{ $windowTypes[$n] }}</span>@endif @if ($w)<span class="tabular-nums">{{ $money($w->balance) }}</span>@endif <span class="text-[11px] text-muted">Alt+{{ $n }}</span>
                </a>
            @endforeach
        </nav>
    @endif

    @if ($folio && ($exemption || $exemptions->isNotEmpty()))
        {{-- SORU-13: vergi muafiyeti (yalnız bundan sonraki kayıtlar) --}}
        <div class="flex flex-wrap items-center gap-2 px-3 py-1.5 border-b border-line text-[13px]" data-tax-exemption-bar>
            <span class="text-muted">{{ __('pms.tax_ex.field') }}:</span>
            <b data-tax-exemption-current>{{ $exemption ? $exemption->code.' '.$exemption->name : __('pms.common.none') }}</b>
            @if ($exemptions->isNotEmpty() && ! $closed)
                <form method="POST" action="{{ route('billing.tax-exemption', $folio->id) }}" class="flex items-center gap-2 ml-2">@csrf
                    <select name="tax_exemption_id" class="input !h-7 !w-56" aria-label="{{ __('pms.tax_ex.field') }}"><option value="">{{ __('pms.common.none') }}</option>
                        @foreach ($exemptions as $x)<option value="{{ $x->id }}" @selected($exemption && $exemption->id === $x->id)>{{ $x->code }} {{ $x->name }}</option>@endforeach</select>
                    <button class="btn !h-7">{{ __('pms.tax_ex.apply') }}</button>
                    <span class="text-[11.5px] text-muted">{{ __('pms.tax_ex.future_only') }}</span>
                </form>
            @endif
        </div>
    @endif

    <div class="flex flex-1 min-h-0">
        <section class="flex-1 min-w-0 flex flex-col">
            <div class="flex-1 min-h-0 overflow-auto">
                <table class="grid-table" id="post-grid" data-grid>
                    <thead><tr>
                        @if ($canPost)<th class="w-6" title="{{ __('pms.billing.transfer_pick') }}"></th>@endif
                        <th>{{ __('pms.billing.date') }}</th><th>{{ __('pms.billing.code') }}</th><th>{{ __('pms.billing.description') }}</th>
                        <th class="text-right">{{ __('pms.billing.qty') }}</th><th class="text-right">{{ __('pms.billing.amount') }}</th>
                        <th class="text-right">{{ __('pms.billing.tax') }}</th><th>{{ __('pms.billing.reference') }}</th><th>{{ __('pms.billing.user') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($postings as $p)
                        @php $active = ! $p->reversed_by_id && ! $p->reversal_of_id; @endphp
                        <tr data-id="{{ $p->id }}" @class(['is-inactive' => ! $active])
                            @if ($active && Gate::allows('permission', 'cashiering.reverse')) data-url-correct="{{ route('billing.correct', $p->id) }}" @endif
                            @if ($active && $canPost) data-url-transfer="{{ route('billing.transfer', $p->id) }}" @endif
                            @if ($active && $canPost && ! $p->invoice_id && in_array($p->kind, ['charge', 'paid_out'], true)) data-url-split="{{ route('billing.split', $p->id) }}" @endif
                            @if ($active && $canAdjust && $adjustReasons->isNotEmpty() && ! $p->invoice_id && in_array($p->kind, ['charge', 'paid_out'], true)) data-url-adjust="{{ route('billing.adjust', $p->id) }}" @endif>
                            @if ($canPost)<td>@if ($active)<input type="checkbox" name="posting_ids[]" value="{{ $p->id }}" form="transfer-form" aria-label="{{ __('pms.billing.transfer_pick') }}" data-transfer-pick>@endif</td>@endif
                            <td>{{ \Illuminate\Support\Carbon::parse($p->business_date)->format('d.m.Y') }}</td>
                            <td class="font-semibold">{{ $p->code }}</td>
                            <td>{{ $p->description }} @isset($sources[$p->id])<span class="text-muted" title="{{ __('pms.billing.source_room') }}" data-posting-source>{{ $sources[$p->id] }}</span>@endisset @if ($p->reversed_by_id)<span class="text-[11px]">({{ __('pms.billing.reversed') }})</span>@endif
                                @if ($p->type === 'paid_out' && ! $p->reversal_of_id)<a href="{{ route('billing.receipt', $p->id) }}" class="text-[11px] text-brand-600 hover:underline" data-paid-out-link>{{ __('pms.paid_out.receipt') }}</a>@endif
                                @if (isset($receiptIds[$p->id]) && ! $p->reversal_of_id)<a href="{{ route('billing.receipt', $p->id) }}" class="text-[11px] text-brand-600 hover:underline" data-payment-receipt-link>{{ __('pms.payment_receipt.title') }}</a>@endif</td>
                            <td class="text-right tabular-nums">{{ rtrim(rtrim(number_format((float) $p->quantity, 2, ',', ''), '0'), ',') }}</td>
                            <td class="text-right tabular-nums">{{ $money($p->amount) }}</td>
                            <td class="text-right tabular-nums text-muted">{{ (float) $p->tax_amount ? $money($p->tax_amount) : '' }}</td>
                            <td class="text-muted">{{ $p->reference }}</td>
                            <td class="text-muted">{{ $p->username ?? $p->source }}</td>
                        </tr>
                    @endforeach
                    <tr data-grid-empty @if ($postings->isNotEmpty()) hidden @endif><td colspan="{{ $canPost ? 9 : 8 }}" class="text-center text-muted py-6">{{ __('pms.billing.empty_window') }}</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="flex items-center gap-4 px-3 py-1.5 border-t border-line text-[13px]">
                <label class="flex items-center gap-1.5 text-[12px] text-muted"><input type="checkbox" @checked($showReversed)
                    onchange="location.href = '{{ $reservation ? route('billing.reservation', [$reservation, 'window' => $current]) : ($folio ? route('billing.account', $folio) : '#') }}' + (this.checked ? '{{ $reservation ? '&' : '?' }}corrections=1' : '')"> {{ __('pms.billing.show_reversed') }}</label>
                <span class="ml-auto">{{ __('pms.billing.balance') }}: <b class="tabular-nums">{{ $money($folio?->balance ?? 0) }}</b>@if ($closed) · {{ __('pms.billing.closed') }}@endif</span>
            </div>

            @if (session('paid_out_receipt'))
                <div class="px-3 py-2 border-t border-line"><a href="{{ route('billing.receipt', session('paid_out_receipt')) }}" class="btn" data-paid-out-receipt>{{ __('pms.paid_out.print') }}</a></div>
            @endif
            @if (session('payment_receipt'))
                <div class="px-3 py-2 border-t border-line"><a href="{{ route('billing.receipt', session('payment_receipt')) }}" class="btn" data-payment-receipt>{{ __('pms.payment_receipt.print') }}</a></div>
            @endif
            @if ($canPost)
                <div class="grid gap-2 px-3 py-2 border-t border-line bg-surface lg:grid-cols-2">
                    @php $postLimit = (float) \App\Support\GlobalSettings::value($currentProperty->id, 'billing', 'posting_warning_limit'); @endphp
                    @php
                        // HATA-135: iki form da "amount" / "currency_code" gönderir; eski girdi ve hata işareti yalnız gönderilen forma döner,
                        // Suite8 gibi imleç hatalı alanda kalır (ilk hatalı alana autofocus). İleti düzeni layouts/app hata kutusunda.
                        $sentForm = old('_form');
                        $bad = fn (string $form, string $field) => $sentForm === $form && $errors->has($field);
                        $focus = fn (string $form, array $fields) => $sentForm === $form ? collect($fields)->first(fn ($f) => $errors->has($f)) : null;
                        $postFocus = $focus('charge', ['code', 'amount', 'quantity', 'currency_code', 'description']);
                        $payFocus = $focus('payment', ['payment_code_id', 'amount', 'currency_code', 'ar_account_id', 'voucher_number']);
                        $payCode = $sentForm === 'payment' && old('payment_code_id') ? (int) old('payment_code_id') : (int) $paymentCodes->first()?->id;
                    @endphp
                    <form method="POST" action="{{ route('billing.post') }}" class="flex flex-wrap items-end gap-2" data-posting-limit="{{ $postLimit }}"
                          onsubmit="const n = s => parseFloat(String(s).replace(/\./g, '').replace(',', '.')) || 0, a = Math.abs(n(this.amount.value) * (n(this.quantity.value) || 1)), l = parseFloat(this.dataset.postingLimit) || 0; return ! l || a <= l || confirm(@js(__('pms.billing.limit_confirm', ['limit' => number_format($postLimit, 2, ',', '.')])));">
                        @csrf @foreach ($target as $k => $val)<input type="hidden" name="{{ $k }}" value="{{ $val }}">@endforeach<input type="hidden" name="_form" value="charge">
                        <b class="w-full text-[12px]">{{ __('pms.billing.post') }} <span class="kbd">Alt+P</span></b>
                        <label class="w-24"><span class="field-label">{{ __('pms.billing.department_code') }}</span>
                            <input name="code" list="manual-codes" value="{{ $sentForm === 'charge' ? old('code') : '' }}" @class(['input', 'input-error' => $bad('charge', 'code')]) data-hotkey="alt+p" autocomplete="off" required @if ($postFocus === 'code') autofocus @endif></label>
                        <datalist id="manual-codes">@foreach ($manualCodes as $c)<option value="{{ $c->code }}">{{ $c->name }}</option>@endforeach</datalist>
                        <label class="w-28"><span class="field-label">{{ __('pms.billing.unit_price') }}</span><input name="amount" value="{{ $sentForm === 'charge' ? old('amount') : '' }}" inputmode="decimal" @class(['input', 'input-error' => $bad('charge', 'amount')]) required @if ($postFocus === 'amount') autofocus @endif></label>
                        <label class="w-16"><span class="field-label">{{ __('pms.billing.qty') }}</span><input name="quantity" value="{{ $sentForm === 'charge' ? old('quantity', 1) : 1 }}" inputmode="decimal" @class(['input', 'input-error' => $bad('charge', 'quantity')]) @if ($postFocus === 'quantity') autofocus @endif></label>
                        @if ($currencies->contains(fn ($c) => $c !== $baseCurrency))
                            {{-- Suite8: paid-out dövizde verilebilir (günün nakit kuruyla); diğer kodlar yalnız otel para biriminde --}}
                            <label class="w-20"><span class="field-label">{{ __('pms.paid_out.currency') }}</span>
                                <select name="currency_code" @class(['input', 'input-error' => $bad('charge', 'currency_code')]) title="{{ __('pms.paid_out.currency_hint') }}" data-paid-out-currency @if ($postFocus === 'currency_code') autofocus @endif>
                                    <option value="">{{ $baseCurrency }}</option>@foreach ($currencies as $cur)@if ($cur !== $baseCurrency)<option value="{{ $cur }}" @selected($sentForm === 'charge' && old('currency_code') === $cur)>{{ $cur }}</option>@endif @endforeach
                                </select></label>
                        @endif
                        <label class="flex-1 min-w-32"><span class="field-label">{{ __('pms.billing.supplement') }}</span><input name="description" value="{{ $sentForm === 'charge' ? old('description') : '' }}" @class(['input', 'input-error' => $bad('charge', 'description')]) maxlength="100" @if ($postFocus === 'description') autofocus @endif></label>
                        <button class="btn btn-primary">{{ __('pms.billing.post_button') }}</button>
                        @include('cashiering._credit-override')
                    </form>
                    <form method="POST" action="{{ route('billing.payment') }}" class="flex flex-wrap items-end gap-2">
                        @csrf @foreach ($target as $k => $val)<input type="hidden" name="{{ $k }}" value="{{ $val }}">@endforeach<input type="hidden" name="_form" value="payment">
                        <b class="w-full text-[12px]">{{ __('pms.billing.payment') }} <span class="kbd">Alt+Y</span></b>
                        <label class="flex-1 min-w-40"><span class="field-label">{{ __('pms.billing.payment_code') }}</span>
                            <select name="payment_code_id" @class(['input', 'input-error' => $bad('payment', 'payment_code_id')]) data-hotkey="alt+y" required @if ($payFocus === 'payment_code_id') autofocus @endif
                                    onchange="this.form.querySelector('[data-ar-account]').hidden = ! @js($cityLedgerCodes->all()).includes(parseInt(this.value)); this.form.querySelector('[data-voucher-number]').hidden = ! @js($voucherCodes->all()).includes(parseInt(this.value))">
                                @foreach ($paymentCodes as $c)<option value="{{ $c->id }}" @selected((int) $c->id === $payCode)>{{ $c->code }} {{ $c->name }}</option>@endforeach
                            </select></label>
                        <label class="w-28"><span class="field-label">{{ __('pms.billing.amount') }}</span>
                            <input name="amount" value="{{ $sentForm === 'payment' ? old('amount') : number_format(max(0, (float) ($folio?->balance ?? 0)), 2, '.', '') }}" inputmode="decimal" @class(['input', 'input-error' => $bad('payment', 'amount')]) required @if ($payFocus === 'amount') autofocus @endif></label>
                        <label class="w-20"><span class="field-label">{{ __('pms.cashier.currency') }}</span>
                            <select name="currency_code" @class(['input', 'input-error' => $bad('payment', 'currency_code')]) title="{{ __('pms.billing.currency_hint') }}" @if ($payFocus === 'currency_code') autofocus @endif>
                                <option value="">{{ $baseCurrency }}</option>@foreach ($currencies as $cur)@if ($cur !== $baseCurrency)<option value="{{ $cur }}" @selected($sentForm === 'payment' && old('currency_code') === $cur)>{{ $cur }}</option>@endif @endforeach
                            </select></label>
                        <label class="w-56" data-ar-account @if (! in_array($payCode, $cityLedgerCodes->all(), true)) hidden @endif><span class="field-label">{{ __('pms.ar.account') }}</span>
                            <select name="ar_account_id" @class(['input', 'input-error' => $bad('payment', 'ar_account_id')]) @if ($payFocus === 'ar_account_id') autofocus @endif><option value="">{{ __('pms.ar.account_auto') }}</option>
                                @foreach ($arAccounts as $acc)<option value="{{ $acc->id }}" @selected($sentForm === 'payment' && (int) old('ar_account_id') === (int) $acc->id)>{{ $acc->account_number }} {{ $acc->name }}</option>@endforeach</select></label>
                        <label class="w-40" data-voucher-number @if (! in_array($payCode, $voucherCodes->all(), true)) hidden @endif><span class="field-label">{{ __('pms.vch.number') }}</span>
                            <input name="voucher_number" value="{{ $sentForm === 'payment' ? old('voucher_number') : '' }}" maxlength="40" @class(['input', 'input-error' => $bad('payment', 'voucher_number')]) autocomplete="off" @if ($payFocus === 'voucher_number') autofocus @endif></label>
                        <button class="btn btn-primary">{{ __('pms.billing.pay_button') }}</button>
                        @include('cashiering._refund-override')
                    </form>
                </div>
            @endif
        </section>

        <aside class="w-44 shrink-0 border-l border-line p-2 flex flex-col gap-1.5">
            @can('permission', 'cashiering.reverse')
                <form method="POST" data-confirm="{{ __('pms.billing.correction_confirm') }}">
                    @csrf
                    <button class="btn btn-side" data-needs-selection="post-grid" data-action="correct" data-hotkey="alt+r">{{ __('pms.billing.correction') }} <span class="kbd ml-auto">Alt+R</span></button>
                    @if ($adjustReasons->isNotEmpty())
                        <select name="reason_code_id" class="input mt-1" aria-label="{{ __('pms.adjust.reason') }}">
                            <option value="">{{ __('pms.adjust.reason') }}</option>
                            @foreach ($adjustReasons as $r)<option value="{{ $r->id }}">{{ $r->code }} · {{ $r->name }}</option>@endforeach
                        </select>
                    @endif
                </form>
            @endcan
            @if ($canAdjust && $adjustReasons->isNotEmpty())
                {{-- Suite8 Adjust: seçili kaydın bir kısmı neden koduyla düzeltilir --}}
                <form method="POST" class="flex flex-col gap-1 mb-2" data-adjust-form>
                    @csrf
                    <button class="btn btn-side" data-needs-selection="post-grid" data-action="adjust" data-hotkey="alt+j">{{ __('pms.adjust.button') }} <span class="kbd ml-auto">Alt+J</span></button>
                    <input name="adjust_amount" class="input" inputmode="decimal" maxlength="15" aria-label="{{ __('pms.adjust.amount') }}" placeholder="{{ __('pms.adjust.amount') }}">
                    <select name="reason_code_id" class="input" aria-label="{{ __('pms.adjust.reason') }}">
                        <option value="">{{ __('pms.adjust.reason') }}</option>
                        @foreach ($adjustReasons as $r)<option value="{{ $r->id }}">{{ $r->code }} · {{ $r->name }}</option>@endforeach
                    </select>
                    <input name="note" class="input" maxlength="200" aria-label="{{ __('pms.adjust.note') }}" placeholder="{{ __('pms.adjust.note') }}" autocomplete="off">
                </form>
            @endif
            @if ($canPost)
                {{-- Aktarım: seçili satır + işaretlenenler; hedef pencere ya da oda / onay / FA no (yazılırsa pencere yerine) --}}
                <form method="POST" class="flex flex-col gap-1" id="transfer-form" data-transfer-form>
                    @csrf
                    <button class="btn btn-side" data-needs-selection="post-grid" data-action="transfer" data-hotkey="alt+t">{{ __('pms.billing.transfer') }} <span class="kbd ml-auto">Alt+T</span></button>
                    @if ($reservation)
                        <select name="window" class="input" aria-label="{{ __('pms.billing.to_window') }}">
                            @foreach (range(1, 8) as $n)@if ($n !== $current)<option value="{{ $n }}">→ {{ __('pms.billing.window', ['n' => $n]) }}{{ ($windowTypes[$n] ?? null) ? ' · '.$windowTypes[$n] : '' }}</option>@endif @endforeach
                        </select>
                    @endif
                    <select name="target_type" class="input" aria-label="{{ __('pms.billing.target_type') }}">
                        @foreach (['room', 'confirmation', 'account'] as $t)<option value="{{ $t }}">{{ __('pms.billing.target_types.'.$t) }}</option>@endforeach
                    </select>
                    <input name="target" class="input" maxlength="30" placeholder="{{ __('pms.billing.target_hint') }}" aria-label="{{ __('pms.billing.target_hint') }}" autocomplete="off">
                </form>
                {{-- Suite8 Split: seçili kaydı tutar / yüzde / adetle ikiye böler --}}
                <form method="POST" class="flex flex-col gap-1 mt-2" data-split-form>
                    @csrf
                    <button class="btn btn-side" data-needs-selection="post-grid" data-action="split" data-hotkey="alt+b">{{ __('pms.split.button') }} <span class="kbd ml-auto">Alt+B</span></button>
                    <div class="flex gap-1">
                        <select name="split_mode" class="input !w-20" aria-label="{{ __('pms.split.mode') }}">
                            @foreach (['amount', 'percent', 'quantity'] as $m)<option value="{{ $m }}">{{ __('pms.split.modes.'.$m) }}</option>@endforeach
                        </select>
                        <input name="split_value" class="input" inputmode="decimal" maxlength="15" aria-label="{{ __('pms.split.value') }}" placeholder="{{ __('pms.split.value') }}">
                    </div>
                </form>
            @endif
            @if ($reservation && $reservation->status === 'in_house' && Gate::allows('permission', 'cashiering.post'))
                {{-- SORU-19 / 4 Advance Bill: kalan gecelerin oda + pansiyon ücreti şimdi yazılır --}}
                <form method="POST" action="{{ route('billing.advance-bill', $reservation) }}" data-confirm="{{ __('pms.adv.confirm') }}" class="mt-3" data-advance-bill>
                    {{-- düşük (c): uzun etiket kesilmez, satır kayar --}}
                    @csrf<button class="btn btn-side w-full !h-auto min-h-8 py-1 !whitespace-normal text-left leading-tight" data-advance-bill-button title="{{ __('pms.adv.hint') }}">{{ __('pms.adv.button') }}</button></form>
            @endif
            @if ($reservation && $reservation->status === 'in_house' && Gate::allows('permission', 'reservations.checkout'))
                @php
                    $openBalance = (float) $reservation->folios()->where('status', 'open')->sum('balance');
                    $billingOpt = \App\Support\GlobalSettings::get($currentProperty->id, 'billing');
                    $toAccount = abs($openBalance) >= 0.005 && $billingOpt['checkout_without_closing_folio'] && $billingOpt['auto_fa_on_checkout'];
                    $unread = $billingOpt['notify_messages_before_checkout'] ? \Illuminate\Support\Facades\DB::table('pms_guest_messages')->where('reservation_id', $reservation->id)->whereNull('delivered_at')->count() : 0;
                    $coConfirm = trim(($unread ? __('pms.billing.unread_messages', ['count' => $unread]).' ' : '').($toAccount ? __('pms.billing.check_out_to_account', ['amount' => number_format($openBalance, 2, ',', '.')]) : __('pms.billing.check_out_confirm')));
                @endphp
                <form method="POST" action="{{ route('billing.check-out', $reservation) }}" data-confirm="{{ $coConfirm }}" class="mt-3" data-checkout @if ($toAccount) data-to-account @endif>
                    @csrf @if ($toAccount)<input type="hidden" name="to_account" value="1">@endif
                    <button class="btn btn-side" data-hotkey="alt+o">{{ __('pms.billing.check_out') }} <span class="kbd ml-auto">Alt+O</span></button>
                </form>
            @endif
            @if ($reservation && in_array($reservation->status, ['in_house', 'checked_out'], true))
                {{-- Suite8 C/O Options → Early Arrival / Late Departure: elle kayıt ve ücret geçmişi --}}
                <div class="mt-3 grid gap-1.5" role="group" aria-label="{{ __('pms.elf.co_options') }}" data-co-options>
                    <span class="text-[12px] text-muted">{{ __('pms.elf.co_options') }}</span>
                    @foreach (\App\Domain\Reservations\Services\EarlyLateFeeService::TYPES as $feeType)<a href="{{ route('billing.reservation', [$reservation, 'fee' => $feeType]) }}" class="btn btn-side">{{ __('pms.elf.types.'.$feeType) }}</a>@endforeach
                </div>
            @endif
            @if (! $reservation && $folio && Gate::allows('permission', 'cashiering.accounts'))
                <a href="{{ route('accounts.edit', $folio) }}" class="btn btn-side mt-3" data-hotkey="alt+a">{{ __('pms.fa.edit') }} <span class="kbd ml-auto">Alt+A</span></a>
                @if ($folio->status === 'open')
                    <form method="POST" action="{{ route('billing.close-account', $folio) }}" data-confirm="{{ __('pms.passer.close_confirm', ['number' => $folio->folio_number]) }}">@csrf
                        <button class="btn btn-side w-full" data-hotkey="alt+o">{{ __('pms.passer.close') }} <span class="kbd ml-auto">Alt+O</span></button></form>
                @endif
            @endif
            @if ($folio)
                <a href="{{ route('billing.print', $folio) }}" class="btn btn-side mt-3" data-hotkey="alt+f">{{ __('pms.invoice.print_folio') }} <span class="kbd ml-auto">Alt+F</span></a>
                @if ($currencies->contains(fn ($c) => $c !== $baseCurrency))
                    {{-- Suite8 folio currency: folyo dövizde (günün kuruyla) basılabilir; varsayılan rezervasyonun dövizi --}}
                    <form method="GET" action="{{ route('billing.print', $folio) }}" class="flex gap-1" data-folio-currency>
                        <select name="currency" class="input flex-1" aria-label="{{ __('pms.invoice.print_currency') }}" title="{{ __('pms.invoice.print_currency') }}">
                            <option value="">{{ $baseCurrency }}</option>@foreach ($currencies as $cur)@if ($cur !== $baseCurrency)<option value="{{ $cur }}" @selected($reservation?->currency_code === $cur)>{{ $cur }}</option>@endif @endforeach
                        </select>
                        <button class="btn">{{ __('pms.invoice.print_in') }}</button>
                    </form>
                @endif
                @if ($canPost)
                    <button type="button" class="btn btn-side" data-modal-open="invoice-dialog" data-hotkey="alt+i">{{ __('pms.invoice.issue') }} <span class="kbd ml-auto">Alt+I</span></button>
                @endif
                @foreach ($invoices as $inv)
                    <a href="{{ route('invoices.show', $inv->id) }}" class="text-[12px] text-brand-600 hover:underline px-1">{{ $inv->type === 'credit_note' ? __('pms.invoice.credit_note') : __('pms.invoice.title') }} {{ $inv->invoice_number }} · {{ number_format((float) $inv->total_gross, 2, ',', '.') }}@if ($inv->status === 'cancelled') · {{ __('pms.invoice.cancelled') }}@endif</a>
                @endforeach
            @endif
            <a href="{{ route('reservations.navigator', $reservation ? ['selected' => $reservation->id] : ['f' => 'fa']) }}" class="btn btn-side mt-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd ml-auto">Esc</span></a>
        </aside>
    </div>
</div>
@if ($folio && $canPost)
{{-- Fatura kes: alıcı bilgileri profilden gelir, değiştirilebilir --}}
<div id="invoice-dialog" data-modal hidden class="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4">
    <form method="POST" action="{{ route('billing.invoice', $folio) }}" class="win w-[32rem] max-w-full" role="dialog" aria-modal="true" aria-labelledby="invoice-title">
        @csrf
        <div class="win-title"><span id="invoice-title">{{ __('pms.invoice.issue') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.invoice.pending', ['count' => $pendingCount, 'amount' => number_format($pendingAmount, 2, ',', '.')]) }}</span></div>
        <div class="p-3 grid grid-cols-2 gap-2">
            <label class="col-span-2"><span class="field-label">{{ __('pms.invoice.bill_to') }} *</span><input name="bill_to_name" value="{{ $billTo['name'] }}" maxlength="250" class="input" required data-autofocus></label>
            <label><span class="field-label">{{ __('pms.prof.tax_office') }}</span><input name="bill_to_tax_office" value="{{ $billTo['tax_office'] }}" maxlength="100" class="input"></label>
            <label><span class="field-label">{{ __('pms.prof.tax_number') }}</span><input name="bill_to_tax_number" value="{{ $billTo['tax_number'] }}" maxlength="30" class="input"></label>
            <label class="col-span-2"><span class="field-label">{{ __('pms.prof.address') }}</span><input name="bill_to_address" value="{{ $billTo['address'] }}" maxlength="500" class="input"></label>
            @if ($currencies->contains(fn ($c) => $c !== $baseCurrency))
                <label class="col-span-2"><span class="field-label">{{ __('pms.invoice.print_currency') }}</span>
                    <select name="print_currency" class="input" data-invoice-currency>
                        <option value="">{{ $baseCurrency }}</option>@foreach ($currencies as $cur)@if ($cur !== $baseCurrency)<option value="{{ $cur }}" @selected($reservation?->currency_code === $cur)>{{ $cur }}</option>@endif @endforeach
                    </select></label>
            @endif
            <p class="col-span-2 text-[12px] text-muted">{{ __('pms.invoice.hint') }}</p>
            @if ($accountReason)
                <div class="col-span-2 flash flash-error !m-0" role="alert">{{ __('pms.invoice.logo_only', ['reason' => $accountReason]) }}</div>
                <label class="col-span-2 flex items-center gap-2 text-[12px]"><input type="checkbox" name="force" value="1"> {{ __('pms.invoice.force') }}</label>
            @endif
        </div>
        <div class="flex gap-2 px-3 py-2 border-t border-line">
            <button class="btn btn-primary ml-auto" @disabled($pendingCount === 0)>{{ __('pms.invoice.issue') }}</button>
            <button type="button" class="btn" data-modal-close data-hotkey="escape">{{ __('pms.common.cancel') }}</button>
        </div>
    </form>
</div>
@endif
@endsection
