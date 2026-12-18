@extends('layouts.app')
@section('title', __('pms.cashier.title'))
@section('content')
@php $m = fn ($x) => number_format((float) $x, 2, ',', '.'); $d = fn ($x) => $x ? \Illuminate\Support\Carbon::parse($x)->format('d.m.Y H:i') : ''; @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.cashier.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">@if ($cashier){{ __('pms.cashier.cashier') }} #{{ $cashier->number }} {{ $cashier->name }}@endif</span></div>
    <div class="flex-1 min-h-0 overflow-auto p-3 grid auto-rows-max gap-3 content-start xl:grid-cols-[3fr_2fr]">
        <section class="win !min-h-fit p-3 min-w-0">
            @if ($shift)
                <form method="POST" action="{{ route('cashier.close') }}" data-confirm="{{ __('pms.cashier.close_confirm') }}">
                    @csrf
                    {{-- Kör sayım reddi (boş nakit satırı) ve diğer doğrulama iletileri — önce yalnız alan kırmızı oluyordu --}}
                    @if ($errors->any())<div class="flash flash-error mb-2" role="alert" data-close-errors>@foreach ($errors->all() as $msg)<div>{{ $msg }}</div>@endforeach</div>@endif
                    <div class="flex flex-wrap items-center gap-2 mb-2"><b>{{ __('pms.cashier.open_shift') }}</b>
                        <span class="text-muted text-[12px]">{{ __('pms.cashier.opened') }} {{ $d($shift->opened_at) }} · {{ __('pms.common.business_date') }} {{ \Illuminate\Support\Carbon::parse($shift->business_date)->format('d.m.Y') }}</span>
                        @if ($blind)<span class="ml-auto text-[12px] font-semibold" data-blind-count>{{ __('pms.cashier.blind_on') }}</span>
                        @else<a href="{{ route('cashier.report', $shift->id) }}" class="btn ml-auto" data-hotkey="alt+r">{{ __('pms.cashier.preview') }} <span class="kbd">Alt+R</span></a>@endif</div>
                    <div class="overflow-x-auto"><table class="grid-table min-w-[36rem]" data-shift-totals>
                        <thead><tr><th>{{ __('pms.billing.payment_code') }}</th><th>{{ __('pms.cashier.currency') }}</th><th class="text-right">{{ __('pms.cashier.count') }}</th>
                            @unless ($blind)<th class="text-right">{{ __('pms.cashier.system') }}</th>@endunless<th class="text-right w-36">{{ __('pms.cashier.counted') }}</th>@unless ($blind)<th class="text-right">{{ __('pms.cashier.base_amount') }}</th>@endunless</tr></thead>
                        <tbody>
                        @forelse ($totals as $t)
                            @php $key = $t->transaction_code_id.'|'.$t->currency_code; @endphp
                            <tr><td class="font-semibold">{{ $t->code }} {{ $t->name }}</td><td>{{ $t->currency_code }}</td><td class="text-right">{{ $t->count }}</td>
                                @unless ($blind)<td class="text-right tabular-nums" data-system="{{ $t->code }}-{{ $t->currency_code }}">{{ $m($t->system_amount) }}</td>@endunless
                                <td><input name="counted[{{ $key }}]" value="{{ old('counted.'.$key) }}" inputmode="decimal" class="input text-right @error('counted.'.$key) input-error @enderror"
                                    placeholder="{{ $blind ? '' : number_format($t->system_amount, 2, ',', '') }}" aria-label="{{ __('pms.cashier.counted') }} {{ $t->code }} {{ $t->currency_code }}" @if ($t->payment_kind !== 'cash' && $t->payment_kind !== 'foreign_cash') tabindex="-1" @endif></td>
                                @unless ($blind)<td class="text-right tabular-nums text-muted">{{ $m($t->base_amount) }}</td>@endunless</tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">{{ __('pms.cashier.no_payments') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table></div>
                    <p class="text-[12px] text-muted mt-1">{{ $blind ? __('pms.cashier.blind_hint') : __('pms.cashier.count_hint') }}</p>
                    @if ($charges->isNotEmpty() && ! $blind)
                        <b class="block mt-3">{{ __('pms.cashier.charges') }}</b>
                        <table class="grid-table mt-1"><tbody>@foreach ($charges as $c)<tr><td>{{ $c->code }} {{ $c->name }}</td><td class="text-right">{{ $c->cnt }}</td><td class="text-right tabular-nums">{{ $m($c->amount) }}</td></tr>@endforeach</tbody></table>
                    @endif
                    <label class="block mt-3"><span class="field-label">{{ __('pms.cashier.notes') }}</span><input name="notes" value="{{ old('notes') }}" maxlength="500" class="input"></label>
                    <div class="flex mt-3"><button class="btn btn-primary ml-auto" data-hotkey="f10">{{ __('pms.cashier.close') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button></div>
                </form>
            @else
                <p class="text-muted">{{ __('pms.cashier.no_open') }}</p>
            @endif
        </section>

        <section class="win !min-h-fit p-3 min-w-0">
            <b>{{ $all ? __('pms.cashier.recent_all') : __('pms.cashier.recent') }}</b>
            <div class="overflow-x-auto"><table class="grid-table mt-1 min-w-[26rem]">
                <thead><tr><th>{{ __('pms.cashier.cashier') }}</th><th>{{ __('pms.common.date') }}</th><th>{{ __('pms.res.status') }}</th><th>{{ __('pms.cashier.closed') }}</th><th class="text-right">{{ __('pms.cashier.difference') }}</th></tr></thead>
                <tbody>
                @forelse ($recent as $s)
                    <tr><td><a class="text-brand-600 hover:underline" href="{{ route('cashier.report', $s->id) }}">#{{ $s->number }} {{ $s->name }}</a></td><td>{{ \Illuminate\Support\Carbon::parse($s->business_date)->format('d.m.Y') }}</td>
                        <td>{{ __('pms.cashier.statuses.'.$s->status) }}</td><td>{{ $d($s->closed_at) }}</td>
                        @php $diff = $differences[$s->id] ?? []; @endphp
                        <td @class(['text-right tabular-nums', 'text-danger font-semibold' => $diff !== []]) data-shift-difference="{{ $s->id }}">@if ($s->status === 'closed'){{ $diff === [] ? $m(0) : collect($diff)->map(fn ($v, $c) => $m($v).' '.$c)->implode(' · ') }}@endif</td></tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted py-3">{{ __('pms.common.no_records') }}</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>

        @if (Gate::allows('permission', 'cashiering.exchange') || Gate::allows('permission', 'cashiering.cash_transfer'))
        <section class="win !min-h-fit p-3 min-w-0 xl:col-span-2 grid gap-4 lg:grid-cols-2" data-cash-movements>
            @can('permission', 'cashiering.exchange')
            <form method="POST" action="{{ route('cashier.exchange') }}" class="grid gap-2 content-start" data-exchange-form>
                @csrf
                <b>{{ __('pms.cash.exchange') }}</b>
                <div class="grid grid-cols-2 gap-2">
                    <label><span class="field-label">{{ __('pms.cashier.currency') }}</span>
                        <select name="currency" class="input" required>@foreach ($currencies as $c)@if ($c !== $base)<option value="{{ $c }}" @selected(old('currency') === $c)>{{ $c }}</option>@endif @endforeach</select></label>
                    <label><span class="field-label">{{ __('pms.cash.foreign_amount') }}</span>
                        <input name="foreign_amount" value="{{ old('foreign_amount') }}" inputmode="decimal" required class="input text-right @error('foreign_amount') input-error @enderror"></label>
                </div>
                <p class="text-[12px] text-muted" data-exchange-rates>@forelse ($cashRates as $c => $r){{ $c }} {{ number_format($r['rate'], 4, ',', '.') }}@if ($r['fee_pct'] > 0) ({{ __('pms.cash.fee') }} %{{ number_format($r['fee_pct'], 2, ',', '.') }})@endif @if (! $loop->last) · @endif @empty {{ __('pms.cash.no_rates') }} @endforelse</p>
                <div class="flex gap-2">
                    @if (session('receipt'))<a href="{{ route('cashier.exchange.receipt', session('receipt')) }}" class="btn" data-hotkey="alt+p">{{ __('pms.cash.print') }} <span class="kbd">Alt+P</span></a>@endif
                    <button class="btn btn-primary ml-auto">{{ __('pms.cash.do_exchange') }}</button></div>
            </form>
            @endcan
            @can('permission', 'cashiering.cash_transfer')
            <form method="POST" action="{{ route('cashier.transfer') }}" class="grid gap-2 content-start" data-transfer-form>
                @csrf
                <b>{{ __('pms.cash.transfers') }}</b>
                <div class="grid grid-cols-2 gap-2">
                    <label class="col-span-2"><span class="field-label">{{ __('pms.cash.kind') }}</span>
                        <select name="kind" class="input">@foreach (\App\Domain\Cashiering\Services\CashMovementService::KINDS as $k)<option value="{{ $k }}" @selected(old('kind') === $k)>{{ __('pms.cash.kinds.'.$k) }}</option>@endforeach</select></label>
                    <label><span class="field-label">{{ __('pms.cashier.currency') }}</span>
                        <select name="currency" class="input">@foreach ($currencies as $c)<option value="{{ $c }}" @selected(old('currency', $base) === $c)>{{ $c }}</option>@endforeach</select></label>
                    <label><span class="field-label">{{ __('pms.cash.amount') }}</span>
                        <input name="amount" value="{{ old('amount') }}" inputmode="decimal" required class="input text-right @error('amount') input-error @enderror"></label>
                    <label class="col-span-2"><span class="field-label">{{ __('pms.cash.to_cashier') }}</span>
                        <select name="to_shift_id" class="input"><option value=""></option>@foreach ($openShifts as $o)<option value="{{ $o->id }}" @selected((string) old('to_shift_id') === (string) $o->id)>#{{ $o->number }} {{ $o->name }}</option>@endforeach</select></label>
                    <label class="col-span-2"><span class="field-label">{{ __('pms.cash.note') }}</span><input name="note" value="{{ old('note') }}" maxlength="500" class="input"></label>
                </div>
                <div class="flex"><button class="btn btn-primary ml-auto">{{ __('pms.cash.do_transfer') }}</button></div>
            </form>
            @endcan
            @if ($incoming->isNotEmpty())
            <div class="lg:col-span-2" data-incoming-transfers><b>{{ __('pms.cash.incoming') }}</b>
                <table class="grid-table mt-1"><tbody>@foreach ($incoming as $t)
                    <tr><td>#{{ $t->number }} {{ $t->name }}@if ($t->status === 'returned') · {{ __('pms.cash.status.returned') }}@endif</td><td class="text-right tabular-nums">{{ $m($t->amount) }} {{ $t->currency_code }}</td><td>{{ $t->note }}</td>
                        <td class="text-right"><form method="POST" action="{{ route('cashier.transfer.receive', $t->id) }}">@csrf<button class="btn btn-primary">{{ __('pms.cash.receive') }}</button></form></td></tr>
                @endforeach</tbody></table></div>
            @endif
            @if ($outstanding->isNotEmpty())
            <div class="lg:col-span-2" data-outstanding-transfers><b>{{ __('pms.cash.outstanding') }}</b>
                <table class="grid-table mt-1"><tbody>@foreach ($outstanding as $t)
                    <tr><td>#{{ $t->from_number }} {{ $t->from_name }} → #{{ $t->to_number }} {{ $t->to_name }}</td><td class="text-right tabular-nums">{{ $m($t->amount) }} {{ $t->currency_code }}</td><td>{{ $t->note }}</td>
                        <td class="text-right"><form method="POST" action="{{ route('cashier.transfer.cancel', $t->id) }}">@csrf<button class="btn">{{ __('pms.cash.take_back') }}</button></form></td></tr>
                @endforeach</tbody></table></div>
            @endif
            <div class="lg:col-span-2"><b>{{ __('pms.cash.movements') }}</b>
                @if ($movements['exchanges']->isEmpty() && $movements['transfers']->isEmpty() && $movements['deposits']['rows']->isEmpty())<p class="text-muted text-[12px]">{{ __('pms.cash.none') }}</p>@else
                <div class="overflow-x-auto"><table class="grid-table mt-1 min-w-[30rem]"><tbody>
                    @foreach ($movements['exchanges'] as $x)
                        <tr><td><a class="text-brand-600 hover:underline" href="{{ route('cashier.exchange.receipt', $x->id) }}">{{ $x->document_no }}</a> {{ __('pms.cash.exchange') }} {{ $x->display_name }}</td>
                            <td class="text-right tabular-nums">+{{ $m($x->foreign_amount) }} {{ $x->currency_code }}</td><td class="text-right tabular-nums">−{{ $m($x->local_amount) }} {{ $base }}</td><td></td></tr>
                    @endforeach
                    @foreach ($movements['deposits']['rows'] as $dm)
                        <tr data-deposit-move @if ($dm->kind === 'withhold' && $dm->reversed_at) style="opacity:.6" @endif><td>@if ($dm->kind !== 'withhold')<a class="text-brand-600 hover:underline" href="{{ route('cashier.deposit.receipt', $dm->id) }}">{{ $dm->document_no }}</a>@else{{ $dm->document_no }}@endif
                            {{ $dm->kind === 'withhold' ? __('pms.opt.deposit_applied_row') : ($dm->kind === 'security_deposit_in' ? __('pms.opt.deposit_in') : __('pms.opt.deposit_out')) }} {{ $dm->display_name }} ({{ $dm->confirmation_number }})@if ($dm->kind === 'withhold' && $dm->reversed_at) <span data-deposit-reversed>({{ __('pms.billing.reversed') }})</span>@endif</td>
                            <td class="text-right tabular-nums">{{ $dm->kind === 'withhold' ? '·' : ($dm->kind === 'security_deposit_in' ? '+' : '−') }}{{ $m($dm->amount) }} {{ $dm->currency_code }}</td><td>{{ $dm->code }} {{ $dm->code_name }}</td><td></td></tr>
                    @endforeach
                    @foreach ($movements['deposits']['totals'] as $cur => $tot)
                        <tr class="font-semibold" data-deposit-total><td>{{ __('pms.opt.deposits_cash') }} {{ $cur }}</td><td class="text-right tabular-nums">{{ $m($tot['in'] - $tot['out']) }} {{ $cur }}</td>
                            <td colspan="2">{{ __('pms.opt.deposit_net_applied', ['in' => $m($tot['in']), 'out' => $m($tot['out']), 'applied' => $m($tot['applied'] ?? 0), 'held' => $m($tot['in'] - $tot['out'] - ($tot['applied'] ?? 0))]) }}</td></tr>
                    @endforeach
                    @foreach ($movements['transfers'] as $t)
                        @php $out = $shift && (int) $t->from_shift_id === (int) $shift->id && (int) $t->return_shift_id !== (int) $shift->id; @endphp
                        <tr><td>{{ __('pms.cash.kinds.'.$t->kind) }} @if ($t->kind === 'transfer'){{ $out ? '→ #'.$t->to_number.' '.$t->to_name : '← #'.$t->from_number.' '.$t->from_name }}@endif · {{ __('pms.cash.status.'.$t->status) }}</td>
                            <td class="text-right tabular-nums">{{ $out ? '−' : '+' }}{{ $m($t->amount) }} {{ $t->currency_code }}</td><td>{{ $t->note }}</td>
                            <td class="text-right">@if ($out && $t->status === 'requested')<form method="POST" action="{{ route('cashier.transfer.cancel', $t->id) }}">@csrf<button class="btn">{{ __('pms.cash.cancel') }}</button></form>@endif</td></tr>
                    @endforeach
                </tbody></table></div>@endif
            </div>
        </section>
        @endif
    </div>
    <div class="flex px-3 py-2 border-t border-line"><a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a></div>
</div>
@endsection
