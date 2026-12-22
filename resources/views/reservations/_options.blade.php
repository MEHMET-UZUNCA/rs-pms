{{-- Rezervasyon kartı → Seçenekler (Alt+O; Suite8 Reservation Options). Kart formunun içinde: alanlar form="opt-…" ile dışarıdaki gizli formlara bağlı. --}}
@php
    $o = __('pms.opt');
    $bd = app(\App\Domain\Core\Models\Property::class)->current_business_date;
    $canAuth = Gate::allows('permission', 'reservations.authorization');
    $canDep = Gate::allows('permission', 'reservations.security_deposit');
    $row = fn (string $kind, int $id) => 'opt-'.$kind.'-'.$id;
@endphp
<section data-tab-panel="options" class="p-3 grid gap-3 xl:grid-cols-2" hidden data-res-options>
    @if ($new)
        <p class="text-muted">{{ __('pms.meal.save_first') }}</p>
    @else
    {{-- Uyarılar --}}
    <fieldset class="border border-line rounded px-3 pb-3" data-opt="alert" @disabled($locked)>
        <legend class="px-1 text-[12px] text-muted">{{ $o['alerts'] }}</legend>
        <table class="grid-table"><tbody>
            @forelse ($opt['alerts'] as $a)
                <tr><td class="w-28">{{ $o['areas'][$a->area] ?? $a->area }}</td><td>{{ $a->message }}</td>
                    <td class="w-8">@unless ($locked)<button form="{{ $row('alert', $a->id) }}" class="btn !h-6 !px-2" title="{{ $o['close'] }}">×</button>@endunless</td></tr>
            @empty<tr><td class="text-muted">{{ $o['none'] }}</td></tr>@endforelse
        </tbody></table>
        @unless ($locked)
            <div class="flex flex-wrap items-end gap-2 mt-2">
                <select name="area" form="opt-alert" class="input w-32" aria-label="{{ $o['area'] }}">@foreach (\App\Domain\Reservations\Services\ReservationOptionsService::ALERT_AREAS as $ar)<option value="{{ $ar }}">{{ $o['areas'][$ar] }}</option>@endforeach</select>
                <input name="message" form="opt-alert" maxlength="1000" class="input flex-1 min-w-48" placeholder="{{ $o['message'] }}" aria-label="{{ $o['message'] }}" required data-autofocus>
                <button form="opt-alert" class="btn">{{ __('pms.common.new') }}</button>
            </div>
        @endunless
    </fieldset>

    {{-- Notlar --}}
    <fieldset class="border border-line rounded px-3 pb-3" data-opt="note" @disabled($locked)>
        <legend class="px-1 text-[12px] text-muted">{{ $o['notes'] }}</legend>
        <table class="grid-table"><tbody>
            @forelse ($opt['notes'] as $n)
                <tr class="align-top"><td class="w-24">{{ $n->category ?? '—' }}</td>
                    <td class="whitespace-pre-line">{{ $n->note }}<div class="text-[11px] text-muted">{{ $n->is_internal ? $o['internal'] : $o['for_guest'] }}@if ($n->show_on_check_in) · {{ $o['show_on_check_in'] }}@endif · {{ $n->username }} {{ \Illuminate\Support\Carbon::parse($n->created_at)->format('d.m.Y H:i') }}</div></td>
                    <td class="w-8">@unless ($locked)<button form="{{ $row('note', $n->id) }}" class="btn !h-6 !px-2" title="{{ __('pms.common.delete') }}">×</button>@endunless</td></tr>
            @empty<tr><td class="text-muted">{{ $o['none'] }}</td></tr>@endforelse
        </tbody></table>
        @unless ($locked)
            <div class="flex flex-col gap-1.5 mt-2">
                <div class="flex flex-wrap gap-2 items-center">
                    <select name="note_category_id" form="opt-note" class="input w-40" aria-label="{{ $o['category'] }}"><option value="">{{ $o['category'] }}…</option>@foreach ($opt['noteCategories'] as $c)<option value="{{ $c->id }}">{{ $c->code }} — {{ $c->name }}</option>@endforeach</select>
                    <label class="flex items-center gap-1 text-[12.5px]"><input type="checkbox" name="for_guest" value="1" form="opt-note"> {{ $o['for_guest'] }}</label>
                    <label class="flex items-center gap-1 text-[12.5px]"><input type="checkbox" name="show_on_check_in" value="1" form="opt-note"> {{ $o['show_on_check_in'] }}</label>
                </div>
                <div class="flex gap-2"><textarea name="note" form="opt-note" rows="2" maxlength="4000" class="input !h-auto py-1 flex-1" aria-label="{{ $o['note'] }}" required></textarea>
                    <button form="opt-note" class="btn self-end">{{ __('pms.common.new') }}</button></div>
            </div>
        @endunless
    </fieldset>

    {{-- Özel istekler --}}
    <fieldset class="border border-line rounded px-3 pb-3" data-opt="special" @disabled($locked)>
        <legend class="px-1 text-[12px] text-muted">{{ $o['specials'] }}</legend>
        <div class="flex flex-wrap gap-1.5">
            @forelse ($opt['specials'] as $s)
                <span class="inline-flex items-center gap-1 border border-line rounded px-2 py-0.5" title="{{ $s->note }}"><b>{{ $s->code }}</b> {{ $s->name }}@if ($s->note) <span class="text-muted">({{ $s->note }})</span>@endif
                    @unless ($locked)<button form="{{ $row('special', $s->id) }}" class="text-danger" aria-label="{{ __('pms.common.delete') }} {{ $s->code }}">×</button>@endunless</span>
            @empty<span class="text-muted">{{ $o['none'] }}</span>@endforelse
        </div>
        @unless ($locked)
            <div class="flex flex-wrap items-end gap-2 mt-2">
                <select name="special_request_id" form="opt-special" class="input w-56" aria-label="{{ $o['specials'] }}"><option value=""></option>@foreach ($opt['specialCodes'] as $c)<option value="{{ $c->id }}">{{ $c->code }} — {{ $c->name }}</option>@endforeach</select>
                <input name="note" form="opt-special" maxlength="500" class="input flex-1 min-w-32" placeholder="{{ $o['note'] }}" aria-label="{{ $o['note'] }}">
                <button form="opt-special" class="btn">{{ __('pms.common.new') }}</button>
                <button form="opt-special-profile" class="btn" title="{{ $o['from_profile_hint'] }}">{{ $o['from_profile'] }}</button>
            </div>
        @endunless
    </fieldset>

    {{-- İkramlar --}}
    <fieldset class="border border-line rounded px-3 pb-3" data-opt="amenity" @disabled($locked)>
        <legend class="px-1 text-[12px] text-muted">{{ $o['amenities'] }}</legend>
        <table class="grid-table"><tbody>
            @forelse ($opt['amenities'] as $x)
                <tr><td class="w-24">{{ $date($x->deliver_date) }}</td><td><b>{{ $x->code }}</b> {{ $x->name }} × {{ $x->quantity }} · {{ $o['cycles'][$x->cycle] ?? $x->cycle }}@if ($x->note) <span class="text-muted">· {{ $x->note }}</span>@endif</td>
                    <td class="w-28" data-amenity-status>{{ $o['amenity_statuses'][$x->today ?? $x->status] ?? $x->status }}@if ($x->today) <span class="text-muted">({{ $o['today'] }})</span>@endif</td>
                    <td class="whitespace-nowrap">@if (! $locked && $x->status === 'pending')
                        @if ($x->cycle === 'daily' ? $x->today === 'pending' : true)<button form="{{ $row('amenity', $x->id) }}" name="status" value="delivered" class="btn !h-6">{{ $o['deliver'] }}</button>@endif
                        <button form="{{ $row('amenity', $x->id) }}" name="status" value="cancelled" class="btn !h-6">{{ $o['cancel'] }}</button>@endif</td></tr>
            @empty<tr><td class="text-muted">{{ $o['none'] }}</td></tr>@endforelse
        </tbody></table>
        @unless ($locked)
            <div class="flex flex-wrap items-end gap-2 mt-2">
                <select name="amenity_id" form="opt-amenity" class="input w-44" aria-label="{{ $o['amenities'] }}" required><option value=""></option>@foreach ($opt['amenityCodes'] as $c)<option value="{{ $c->id }}">{{ $c->code }} — {{ $c->name }}</option>@endforeach</select>
                <label class="flex flex-col"><span class="field-label">{{ $o['deliver_date'] }}</span><input name="deliver_date" form="opt-amenity" class="input w-28" value="{{ $r->arrival_date?->format('d.m.Y') }}" autocomplete="off" data-date-input></label>
                <select name="cycle" form="opt-amenity" class="input w-28" aria-label="{{ $o['cycle'] }}">@foreach (\App\Domain\Reservations\Services\ReservationOptionsService::AMENITY_CYCLES as $c)<option value="{{ $c }}">{{ $o['cycles'][$c] }}</option>@endforeach</select>
                <input name="quantity" form="opt-amenity" type="number" min="1" max="99" value="1" class="input w-16" aria-label="{{ $o['quantity'] }}">
                <input name="note" form="opt-amenity" maxlength="500" class="input flex-1 min-w-24" placeholder="{{ $o['note'] }}" aria-label="{{ $o['note'] }}">
                <button form="opt-amenity" class="btn">{{ __('pms.common.new') }}</button>
            </div>
        @endunless
    </fieldset>

    {{-- Transferler --}}
    <fieldset class="border border-line rounded px-3 pb-3" data-opt="transport" @disabled($locked)>
        <legend class="px-1 text-[12px] text-muted">{{ $o['transports'] }}</legend>
        <table class="grid-table"><tbody>
            @forelse ($opt['transports'] as $x)
                <tr><td class="w-20">{{ $o['directions'][$x->direction] }}</td><td>{{ $x->pickup_at ? \Illuminate\Support\Carbon::parse($x->pickup_at)->format('d.m.Y H:i') : '—' }}</td>
                    <td><b>{{ $x->code }}</b> {{ $x->location }} {{ $x->flight_no }} · {{ $x->persons }} {{ $o['persons'] }}@if ($x->note) <span class="text-muted">· {{ $x->note }}</span>@endif</td>
                    <td>{{ $o['transport_statuses'][$x->status] ?? $x->status }}</td>
                    <td class="whitespace-nowrap">@if (! $locked && in_array($x->status, ['requested', 'confirmed'], true))
                        @if ($x->status === 'requested')<button form="{{ $row('transport', $x->id) }}" name="status" value="confirmed" class="btn !h-6">{{ $o['confirm'] }}</button>@endif
                        <button form="{{ $row('transport', $x->id) }}" name="status" value="done" class="btn !h-6">{{ $o['done'] }}</button>
                        <button form="{{ $row('transport', $x->id) }}" name="status" value="cancelled" class="btn !h-6">{{ $o['cancel'] }}</button>@endif</td></tr>
            @empty<tr><td class="text-muted">{{ $o['none'] }}</td></tr>@endforelse
        </tbody></table>
        @unless ($locked)
            <div class="flex flex-wrap items-end gap-2 mt-2">
                <select name="direction" form="opt-transport" class="input w-24" aria-label="{{ $o['direction'] }}">@foreach (\App\Domain\Reservations\Services\ReservationOptionsService::TRANSPORT_DIRECTIONS as $d)<option value="{{ $d }}">{{ $o['directions'][$d] }}</option>@endforeach</select>
                <select name="transport_type_id" form="opt-transport" class="input w-36" aria-label="{{ $o['transport_type'] }}" required><option value=""></option>@foreach ($opt['transportTypes'] as $c)<option value="{{ $c->id }}">{{ $c->code }} — {{ $c->name }}</option>@endforeach</select>
                <label class="flex flex-col"><span class="field-label">{{ $o['pickup'] }}</span><input name="pickup_date" form="opt-transport" class="input w-28" value="{{ $r->arrival_date?->format('d.m.Y') }}" autocomplete="off" data-date-input></label>
                <input name="pickup_time" form="opt-transport" type="time" class="input w-24" aria-label="{{ $o['time'] }}">
                <input name="location" form="opt-transport" maxlength="100" class="input w-28" placeholder="{{ $o['location'] }}" aria-label="{{ $o['location'] }}">
                <input name="flight_no" form="opt-transport" maxlength="20" class="input w-24" placeholder="{{ $o['flight'] }}" aria-label="{{ $o['flight'] }}">
                <input name="persons" form="opt-transport" type="number" min="1" max="99" value="{{ max(1, (int) $r->adults + (int) $r->children) }}" class="input w-16" aria-label="{{ $o['persons'] }}">
                <button form="opt-transport" class="btn">{{ __('pms.common.new') }}</button>
            </div>
        @endunless
    </fieldset>

    {{-- Ödeme provizyonu (kart ön provizyonu) --}}
    <fieldset class="border border-line rounded px-3 pb-3" data-opt="authorization" @disabled($locked || ! $canAuth)>
        <legend class="px-1 text-[12px] text-muted">{{ $o['authorizations'] }}</legend>
        <table class="grid-table"><tbody>
            @forelse ($opt['authorizations'] as $x)
                <tr><td class="text-right w-28">{{ $money($x->amount) }} {{ $x->currency_code }}</td><td>{{ $o['auth_statuses'][$x->status] }}@if ($x->approval_code) · {{ $x->approval_code }}@endif
                    @if ($x->expires_at && $x->status === 'approved') <span class="text-muted">· {{ $o['expires'] }} {{ \Illuminate\Support\Carbon::parse($x->expires_at)->format('d.m.Y') }}</span>@endif</td>
                    <td class="whitespace-nowrap">@if (! $locked && $canAuth)
                        @if ($x->status === 'requested')
                            <input name="approval_code" form="{{ $row('authorization', $x->id) }}" maxlength="60" class="input w-28 !h-6" placeholder="{{ $o['approval_code'] }}" aria-label="{{ $o['approval_code'] }}">
                            <button form="{{ $row('authorization', $x->id) }}" name="status" value="approved" class="btn !h-6">{{ $o['approve'] }}</button>
                            <button form="{{ $row('authorization', $x->id) }}" name="status" value="declined" class="btn !h-6">{{ $o['decline'] }}</button>
                        @elseif ($x->status === 'approved')
                            <button form="{{ $row('authorization', $x->id) }}" name="status" value="released" class="btn !h-6">{{ $o['release'] }}</button>
                        @endif
                    @endif</td></tr>
            @empty<tr><td class="text-muted">{{ $o['none'] }}</td></tr>@endforelse
        </tbody></table>
        @if (! $locked && $canAuth)
            <div class="flex flex-wrap items-end gap-2 mt-2">
                <input name="amount" form="opt-authorization" inputmode="decimal" class="input w-28 text-right" value="{{ number_format($opt['suggestedAuth'], 2, ',', '') }}" aria-label="{{ __('pms.fixed.amount') }}">
                <select name="currency_code" form="opt-authorization" class="input w-24" aria-label="{{ __('pms.cashier.currency') }}">@foreach ($currencies as $c)<option value="{{ $c }}" @selected($c === $r->currency_code)>{{ $c }}</option>@endforeach</select>
                <button form="opt-authorization" class="btn">{{ $o['request_auth'] }}</button>
            </div>
            <p class="text-[12px] text-muted mt-1">{{ $card ? $o['auth_hint'] : $o['err_no_card'] }}</p>
        @endif
    </fieldset>

    {{-- Güvence depozitosu --}}
    <fieldset class="border border-line rounded px-3 pb-3 xl:col-span-2" data-opt="deposit" @disabled($locked && ! $canDep)>
        <legend class="px-1 text-[12px] text-muted">{{ $o['securities'] }}</legend>
        <table class="grid-table"><thead><tr><th>{{ $o['method'] }}</th><th class="text-right">{{ $o['required'] }}</th><th class="text-right">{{ $o['collected'] }}</th>
            <th class="text-right">{{ $o['refunded'] }}</th><th class="text-right">{{ $o['withheld'] }}</th><th>{{ __('pms.res.status') }}</th><th></th></tr></thead><tbody>
            @forelse ($opt['securities'] as $x)
                <tr><td>{{ $o['methods'][$x->method] }}</td><td class="text-right">{{ $money($x->required_amount) }} {{ $x->currency_code }}</td><td class="text-right">{{ $money($x->collected_amount) }}</td>
                    <td class="text-right">{{ $money($x->refunded_amount) }}</td><td class="text-right" title="{{ $x->reason }}">{{ $money($x->withheld_amount) }}</td><td>{{ $o['deposit_statuses'][$x->status] ?? $x->status }}</td>
                    <td class="whitespace-nowrap">@if ($canDep)
                        <input name="amount" form="{{ $row('deposit', $x->id) }}" inputmode="decimal" class="input w-24 !h-6 text-right" aria-label="{{ __('pms.fixed.amount') }}">
                        <input name="text" form="{{ $row('deposit', $x->id) }}" maxlength="500" class="input w-32 !h-6" placeholder="{{ $o['reference'] }}" aria-label="{{ $o['reference'] }}">
                        <select name="transaction_code_id" form="{{ $row('deposit', $x->id) }}" class="input w-36 !h-6" aria-label="{{ $o['withhold_code'] }}" title="{{ $o['withhold_code'] }}"><option value="">{{ $o['withhold_code'] }}</option>@foreach ($opt['withholdCodes'] as $c)<option value="{{ $c->id }}">{{ $c->code }} {{ $c->name }}</option>@endforeach</select>
                        <button form="{{ $row('deposit', $x->id) }}" name="action" value="collect" class="btn !h-6">{{ $o['collect'] }}</button>
                        <button form="{{ $row('deposit', $x->id) }}" name="action" value="refund" class="btn !h-6">{{ $o['refund'] }}</button>
                        <button form="{{ $row('deposit', $x->id) }}" name="action" value="withhold" class="btn !h-6">{{ $o['withhold'] }}</button>@endif</td></tr>
                @foreach ($opt['depositMoves'][$x->id] ?? [] as $mv)
                    <tr class="text-[12px] text-muted" data-deposit-move><td colspan="2">{{ $mv->document_no }} · {{ \Illuminate\Support\Carbon::parse($mv->business_date)->format('d.m.Y') }}</td>
                        <td colspan="3">{{ $mv->kind === 'security_deposit_in' ? $o['deposit_in'] : ($mv->kind === 'security_deposit_out' ? $o['deposit_out'] : $o['withhold']) }} {{ $money($mv->amount) }} {{ $mv->currency_code }}@if ($mv->reference) · {{ $mv->reference }}@endif</td>
                        <td colspan="2">@if ($mv->kind !== 'withhold')<a class="text-brand-600 hover:underline" href="{{ route('cashier.deposit.receipt', $mv->id) }}">{{ $o['print_receipt'] }}</a>@endif</td></tr>
                @endforeach
            @empty<tr><td colspan="7" class="text-muted">{{ $o['none'] }}</td></tr>@endforelse
        </tbody></table>
        @if (! $locked && $canDep)
            <div class="flex flex-wrap items-end gap-2 mt-2">
                <select name="method" form="opt-deposit" class="input w-36" aria-label="{{ $o['method'] }}">@foreach (\App\Domain\Reservations\Services\ReservationOptionsService::DEPOSIT_METHODS as $m)<option value="{{ $m }}">{{ $o['methods'][$m] }}</option>@endforeach</select>
                <input name="amount" form="opt-deposit" inputmode="decimal" class="input w-28 text-right" aria-label="{{ __('pms.fixed.amount') }}" required>
                <select name="currency_code" form="opt-deposit" class="input w-24" aria-label="{{ __('pms.cashier.currency') }}">@foreach ($currencies as $c)<option value="{{ $c }}" @selected($c === $r->currency_code)>{{ $c }}</option>@endforeach</select>
                <button form="opt-deposit" class="btn">{{ $o['require_deposit'] }}</button>
            </div>
        @endif
        @if (session('deposit_receipt'))<p class="mt-1"><a class="btn" href="{{ route('cashier.deposit.receipt', session('deposit_receipt')) }}" data-deposit-receipt-link>{{ $o['print_receipt'] }}</a></p>@endif
        <p class="text-[12px] text-muted mt-1">{{ $o['deposit_hint'] }}</p>
    </fieldset>
    @endif
</section>
