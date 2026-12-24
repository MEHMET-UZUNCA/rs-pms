@extends('layouts.app')
@php
    $new = ! $r->exists;
    $title = $new ? __('pms.card.new_title') : __('pms.card.edit_title', ['no' => $r->confirmation_number, 'name' => $r->profile?->display_name]);
    $v = fn (string $f, $default = null) => old($f, $r->{$f} ?? $default);
    $date = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d.m.Y') : '';
    $money = fn ($x) => number_format((float) $x, 2, ',', '.');
    $tabs = ['reservation' => '1', 'inventory' => '2', 'profiles' => '3', 'packages' => '4', 'rates' => '5', 'features' => '6',
        'credit_card' => '7', 'fixed_charges' => '8', 'notes' => '9', 'meal_plan' => '0', 'options' => 'alt+o'];
    $locked = in_array($r->status, ['cancelled', 'no_show', 'checked_out'], true);
    $canNoShow = ! $new && in_array($r->status, ['confirmed', 'tentative'], true) && \Illuminate\Support\Facades\Gate::allows('permission', 'reservations.edit');
@endphp
@section('title', $title)
@section('content')
<form method="POST" action="{{ $new ? route('reservations.store') : route('reservations.update', $r) }}" class="win flex-1" data-tabs>
    @csrf
    @if ($new && ($copyFrom = (int) old('copy_from', request()->query('copy'))))<input type="hidden" name="copy_from" value="{{ $copyFrom }}" data-copy-from>@endif
    @unless ($new) @method('PUT')<input type="hidden" name="_lock" value="{{ \App\Support\RecordLock::token($r) }}"> @endunless
    <div class="win-title">
        <span>{{ $title }}</span>
        @unless ($new)<span class="font-normal text-brand-100 text-[12px]">{{ __('pms.res.statuses.'.$r->status) }} · {{ $r->room?->number ?? __('pms.res.not_assigned') }}</span>@endunless
    </div>

    {{-- HATA-122: yeni misafir için kopya profil adayları --}}
    @if ($new && ($dups = session('duplicates')))
        @include('reservations._profile-duplicates')
    @endif
    <nav class="flex flex-wrap gap-0.5 px-2 pt-2 border-b border-line" role="tablist">
        @foreach ($tabs as $tab => $key)
            <button type="button" role="tab" data-tab-button="{{ $tab }}" data-hotkey="{{ str_contains($key, '+') ? $key : 'alt+'.$key }}"
                class="px-3 h-8 -mb-px border border-transparent rounded-t text-[13px] whitespace-nowrap aria-selected:bg-panel aria-selected:border-line aria-selected:border-b-panel aria-selected:font-semibold hover:bg-brand-50">
                {{ __('pms.card.tabs.'.$tab) }} <span class="text-[11px] text-muted">{{ str_contains($key, '+') ? ucwords($key, '+') : 'Alt+'.$key }}</span>
            </button>
        @endforeach
    </nav>

    @if ($errors->any())
        <div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
            @if (session('overbooking') && Gate::allows('permission', 'reservations.overbooking'))<label class="flex items-center gap-2 mt-1 font-semibold"><input type="checkbox" name="overbook" value="1"> {{ __('pms.card.overbook_anyway') }}</label>@endif
            @if (session('rate_rule') && Gate::allows('permission', 'reservations.rate_override'))<label class="flex items-center gap-2 mt-1 font-semibold" data-rate-override><input type="checkbox" name="rate_override" value="1"> {{ __('pms.rules.override') }}</label>@endif</div>
    @endif

    @if (session('currency_question'))
        {{-- Suite8 "Ask if new rate code has different currency": cevap seçilip kart yeniden kaydedilir --}}
        <div class="flash flash-warn m-3 mb-0" role="alert" data-currency-question><b>{{ session('currency_question') }}</b>
            <label class="flex items-center gap-2 mt-1"><input type="radio" name="currency_change" value="1" required @checked(old('currency_change') === '1')> {{ __('pms.card.currency_yes') }}</label>
            <label class="flex items-center gap-2"><input type="radio" name="currency_change" value="0"> {{ __('pms.card.currency_no') }}</label></div>
    @endif

    @if (! $new && ($opt['cardAlerts'] ?? []))
        <div class="flash flash-error m-3 mb-0" role="alert" data-card-alerts><b>{{ __('pms.opt.alerts') }}:</b> {{ implode(' · ', $opt['cardAlerts']) }}</div>
    @endif
    @if ($packageWarnings && ! array_intersect($packageWarnings, (array) session('warning')))
        <div class="flash flash-warn m-3 mb-0" role="alert" data-package-warning>@foreach ($packageWarnings as $w)<div>{{ $w }}</div>@endforeach</div>
    @endif
    <div class="flex-1 min-h-0 overflow-auto">
        {{-- Alt+1 Rezervasyon --}}
        <section data-tab-panel="reservation" class="grid gap-x-6 gap-y-3 p-3 lg:grid-cols-2">
            <fieldset class="border border-line rounded px-3 pb-3 flex flex-col gap-2">
                <legend class="px-1 text-[12px] text-muted">{{ __('pms.card.guest') }}</legend>
                @if ($new)
                    @include('reservations._guest-picker', ['profileId' => $r->profile_id])
                @else
                    <div class="text-[15px] font-semibold">{{ $r->profile?->display_name }} <span class="text-muted font-normal">{{ $r->profile?->nationality_code }}</span></div>
                    @if ($r->block_id && ($blk = \App\Domain\Reservations\Models\Block::find($r->block_id)))
                        <div class="text-[12px]">{{ __('pms.block.types.'.$blk->type) }}: <a class="text-brand-600 hover:underline font-semibold" href="{{ route('blocks.show', $blk) }}">{{ $blk->code }} · {{ $blk->name }}</a></div>
                    @endif
                    @if ($r->profile?->status === 'blacklisted')
                        <div class="flash flash-error !py-1" role="alert"><b>{{ __('pms.prof.statuses.blacklisted') }}:</b> {{ $r->profile->blacklist_reason }}</div>
                    @endif
                    <div class="text-[12px] text-muted">{{ $r->profile?->communications->pluck('value')->implode(' · ') }}</div>
                @endif
            </fieldset>

            <fieldset class="border border-line rounded px-3 pb-3 grid grid-cols-2 md:grid-cols-4 gap-2 content-start" @disabled($locked)>
                <legend class="px-1 text-[12px] text-muted">{{ __('pms.card.stay') }}</legend>
                <div><label class="field-label" for="arrival_date">{{ __('pms.res.arrival') }} *</label>
                    <input id="arrival_date" name="arrival_date" value="{{ old('arrival_date', $date($r->arrival_date)) }}" class="input @error('arrival_date') input-error @enderror" required data-date></div>
                <div><label class="field-label" for="departure_date">{{ __('pms.res.departure') }} *</label>
                    <input id="departure_date" name="departure_date" value="{{ old('departure_date', $date($r->departure_date)) }}" class="input @error('departure_date') input-error @enderror" required data-date></div>
                <div><label class="field-label" for="adults">{{ __('pms.card.adults') }} *</label>
                    <input id="adults" name="adults" type="number" min="{{ $r->share_group_id ? 0 : 1 }}" max="20" value="{{ $v('adults', 2) }}" class="input" required></div>
                <div class="flex flex-col"><span class="field-label">{{ __('pms.card.children') }}</span>
                    <output class="input !flex items-center bg-surface text-muted" data-child-total>{{ collect($childInputs)->sum(fn ($c) => (int) old($c->field, $c->count)) }}</output></div>
                {{-- Çocuk yaş kategorileri (Fidelio CA1 / CA2 / CA3 / Other CA); toplam çocuk bunların toplamıdır --}}
                <div class="col-span-2 md:col-span-4 grid grid-cols-2 md:grid-cols-4 gap-2" data-child-bands>
                    @foreach ($childInputs as $c)
                        <div><label class="field-label" for="{{ $c->field }}">{{ $c->label }} <span class="text-muted font-normal">{{ $c->band === \App\Domain\Reservations\Support\ChildCategories::OTHER ? __('pms.child.other_free') : $c->hint }}</span></label>
                            <input id="{{ $c->field }}" name="{{ $c->field }}" type="number" min="0" max="20" value="{{ old($c->field, $c->count) }}" class="input @error('children') input-error @enderror" title="{{ $c->hint }}" data-child-band></div>
                    @endforeach
                    <p class="col-span-full text-[12px] text-muted" data-child-other-note @if (! collect($childInputs)->firstWhere('field', 'child_other')->count) hidden @endif>{{ __('pms.child.note') }}</p>
                    @if ($childSuggest)
                        <div class="col-span-full flex flex-wrap items-center gap-2 text-[12px] text-brand-700" data-child-suggest="{{ json_encode($childSuggest) }}">
                            <span>{{ __('pms.child.suggest', ['list' => \App\Domain\Reservations\Support\ChildCategories::label((int) $r->property_id, array_combine([1, 2, 3, 4], array_values($childSuggest)))]) }}</span>
                            <button type="button" class="btn !h-6 !px-2" data-child-apply>{{ __('pms.child.apply') }}</button></div>
                    @endif
                </div>
                @php $lateCo = $v('etd') && substr((string) $v('etd'), 0, 5) > $checkOutTime; @endphp
                <div><label class="field-label" for="eta">{{ __('pms.card.eta') }}</label>
                    <input id="eta" name="eta" type="time" value="{{ substr((string) $v('eta'), 0, 5) }}" class="input @error('eta') input-error @enderror"></div>
                <div><label class="field-label" for="etd">{{ __('pms.card.etd') }} @if ($lateCo)<span class="text-danger font-semibold">· {{ __('pms.card.late_co') }}</span>@endif</label>
                    <input id="etd" name="etd" type="time" value="{{ substr((string) $v('etd'), 0, 5) }}" class="input @error('etd') input-error @enderror" title="{{ __('pms.card.etd_hint', ['time' => $checkOutTime]) }}"></div>
                <div class="col-span-2"><label class="field-label" for="room_type_id">{{ __('pms.res.room_type') }} *</label>
                    <select id="room_type_id" name="room_type_id" class="input" required data-room-type>
                        @foreach ($roomTypes as $t)<option value="{{ $t->id }}" @selected((int) $v('room_type_id') === (int) $t->id)>{{ $t->code }} — {{ $t->name }}</option>@endforeach
                    </select></div>
                <div class="col-span-2"><label class="field-label" for="room_id">{{ __('pms.card.room') }}</label>
                    <select id="room_id" name="room_id" class="input" data-room-select data-assigned-text="{{ __('pms.card.room_assigned', ['no' => '#']) }}">
                        <option value="">{{ __('pms.card.no_room') }}</option>
                        @php
                            // Seçilen tarihlerde başka rezervasyona atanmış oda: "atanmış" yazar, seçilemez (tarih değişince ekranda yenilenir)
                            $from = old('arrival_date') ? \App\Support\BusinessDateInput::parse((string) old('arrival_date'), app(\App\Domain\Core\Models\Property::class)->current_business_date->toImmutable())?->toDateString() : $r->arrival_date?->toDateString();
                            $to = old('departure_date') ? \App\Support\BusinessDateInput::parse((string) old('departure_date'), app(\App\Domain\Core\Models\Property::class)->current_business_date->toImmutable())?->toDateString() : $r->departure_date?->toDateString();
                            $lastNight = $from && $to ? max($from, \Carbon\CarbonImmutable::parse($to)->subDay()->toDateString()) : null;
                            $takenBy = fn ($id) => $from ? collect($booked[$id] ?? [])->first(fn ($b) => $b[0] <= $lastNight && $b[1] >= $from)[2] ?? null : null;
                        @endphp
                        @foreach ($rooms as $room)
                            @php
                                $taken = (int) $v('room_id') === (int) $room->id ? null : $takenBy($room->id);
                                $link = isset($connections[$room->id]) ? ' · ⇄'.$connections[$room->id]->pluck('number')->implode(',') : '';
                                $label = $room->number.' · '.__('pms.hk.fo_status.'.$room->fo_status).' / '.__('pms.hk.hk_status.'.$room->hk_status).$link;
                            @endphp
                            <option value="{{ $room->id }}" data-type="{{ $room->room_type_id }}" data-label="{{ $label }}" @isset($booked[$room->id]) data-booked="{{ json_encode($booked[$room->id]) }}" @endisset
                                    @selected((int) $v('room_id') === (int) $room->id) @disabled($taken !== null)>{{ $taken !== null ? $room->number.' · '.__('pms.card.room_assigned', ['no' => $taken]).$link : $label }}</option>
                        @endforeach
                    </select>
                    @if ($connectedStays)
                        {{-- B6: bağlantılı odalar ve konaklama tarihlerinde içlerindeki rezervasyonlar --}}
                        <div class="text-[12px] mt-0.5" data-connected-stays>{{ __('pms.rooms_setup.connected') }}:
                            @foreach ($connectedStays as $c)
                                <span class="ml-1" data-connected-room="{{ $c['number'] }}"><b>{{ $c['number'] }}</b>
                                    @forelse ($c['stays'] as $st)<a class="text-brand-600 hover:underline" href="{{ route('reservations.edit', $st->id) }}">{{ $st->display_name }} ({{ \Illuminate\Support\Carbon::parse($st->arrival_date)->format('d.m') }}–{{ \Illuminate\Support\Carbon::parse($st->departure_date)->format('d.m') }})</a>@if (! $loop->last), @endif
                                    @empty<span class="text-ok">{{ __('pms.rooms_setup.connected_free') }}</span>@endforelse</span>@if (! $loop->last) ·@endif
                            @endforeach
                        </div>
                    @endif
                </div>
                @if ($r->status === 'in_house')
                    <div class="col-span-2"><label class="field-label" for="room_move_reason_id">{{ __('pms.moves.reason') }} @if ($moveReasonMandatory)<span class="text-muted font-normal" data-move-reason-mandatory>{{ __('pms.moves.reason_mandatory') }}</span>@endif</label>
                        <select id="room_move_reason_id" name="room_move_reason_id" class="input" title="{{ __('pms.moves.reason_hint') }}"><option value=""></option>
                            @foreach ($moveReasons as $mr)<option value="{{ $mr->id }}" @selected((int) old('room_move_reason_id') === (int) $mr->id)>{{ $mr->code }} {{ $mr->name }}</option>@endforeach</select></div>
                @endif
                <div class="col-span-2"><label class="field-label" for="rate_code_id">{{ __('pms.res.rate_code') }} *</label>
                    <select id="rate_code_id" name="rate_code_id" class="input" required data-negotiated='@json((object) $negotiated)' data-guest-id="{{ $r->profile_id }}"
                        data-negotiated-group="{{ __('pms.pext.card_group') }}" data-negotiated-offer="{{ __('pms.pext.card_offer') }}" data-negotiated-url="{{ route('reservations.negotiated') }}">
                        @foreach ($rateCodes as $rc)<option value="{{ $rc->id }}" data-code="{{ $rc->code }}" @selected((int) $v('rate_code_id') === (int) $rc->id)>{{ $rc->code }} — {{ $rc->name }}</option>@endforeach
                    </select>
                    <p class="text-[12px] text-brand-700 font-semibold hidden" data-negotiated-hint aria-live="polite"></p></div>
                @if (($promotions->isNotEmpty() || $r->promotion_id) && \App\Domain\Reservations\Support\ReservationOptions::get((int) app(\App\Domain\Core\Models\Property::class)->id)['calculate_rate_promotions'])
                {{-- SORU-19 / 3b: promosyon (fiyat kodundan gelen gecelere indirim) --}}
                <div class="col-span-2"><label class="field-label" for="promotion_id">{{ __('pms.promo.field') }}</label>
                    <select id="promotion_id" name="promotion_id" class="input" title="{{ __('pms.promo.field_hint') }}"><option value=""></option>
                        @foreach ($promotions as $pr)<option value="{{ $pr->id }}" @selected((int) $v('promotion_id') === (int) $pr->id)>{{ $pr->code }} — {{ $pr->name }}</option>@endforeach</select></div>
                @endif
                @if ($earlyLatePolicies->isNotEmpty())
                {{-- Suite8: Early Arrival / Late Departure politikası doğrudan rezervasyona da bağlanır; boş = fiyat kodununki, yoksa varsayılan --}}
                <div class="col-span-2"><label class="field-label" for="early_late_policy_id">{{ __('pms.elf.policy') }}</label>
                    <select id="early_late_policy_id" name="early_late_policy_id" class="input"><option value="">{{ __('pms.elf.policy_inherit') }}</option>
                        @foreach ($earlyLatePolicies as $ep)<option value="{{ $ep->id }}" @selected((int) $v('early_late_policy_id') === (int) $ep->id)>{{ $ep->code }} — {{ $ep->name }}</option>@endforeach</select></div>
                @endif
                @if (Gate::allows('permission', 'reservations.rate_override'))
                {{-- HATA-95: elle fiyat yalnız fiyat değiştirme yetkisiyle ve zorunlu nedenle; her geceye bu neden yazılır --}}
                <div class="col-span-2 grid grid-cols-2 gap-2" data-manual-amount>
                    <div><label class="field-label" for="manual_amount">{{ __('pms.card.manual_amount') }}</label>
                        <input id="manual_amount" name="manual_amount" value="{{ old('manual_amount') }}" inputmode="decimal" class="input" placeholder="{{ __('pms.card.manual_hint') }}"></div>
                    <div><label class="field-label" for="manual_reason_code_id">{{ __('pms.card.manual_reason') }}</label>
                        <select id="manual_reason_code_id" name="manual_reason_code_id" class="input"><option value=""></option>
                            @foreach ($rateReasons as $rr)<option value="{{ $rr->id }}" @selected((string) old('manual_reason_code_id') === (string) $rr->id)>{{ $rr->code }} {{ $rr->name }}</option>@endforeach</select></div>
                </div>
                @endif
                @include('reservations._guardrail-override', ['where' => 'card'])
            </fieldset>

            <fieldset class="border border-line rounded px-3 pb-3 grid grid-cols-2 gap-2 lg:col-span-2" @disabled($locked)>
                <legend class="px-1 text-[12px] text-muted">{{ __('pms.res.status') }}</legend>
                @foreach ([['reservation_type_id', 'reservation_type', $types], ['market_segment_id', 'market', $segments], ['source_code_id', 'source', $sources]] as [$field, $label, $options])
                    <div><label class="field-label" for="{{ $field }}">{{ __('pms.card.'.$label) }} *</label>
                        <select id="{{ $field }}" name="{{ $field }}" class="input" required>
                            @foreach ($options as $o)<option value="{{ $o->id }}" @selected((int) $v($field) === (int) $o->id)>{{ $o->code }} — {{ $o->name }}</option>@endforeach
                        </select></div>
                @endforeach
                @foreach ([['company_profile_id', 'company'], ['agent_profile_id', 'agent']] as [$field, $label])
                    <div><label class="field-label" for="{{ $field }}">{{ __('pms.card.'.$label) }}</label>
                        <select id="{{ $field }}" name="{{ $field }}" class="input"><option value="">{{ __('pms.common.none') }}</option>
                            @foreach ($firms as $f)<option value="{{ $f->id }}" @selected((int) $v($field) === (int) $f->id)>{{ $f->display_name }}</option>@endforeach
                        </select></div>
                @endforeach
                <div><label class="field-label" for="guarantee_type">{{ __('pms.card.guarantee') }}</label>
                    <select id="guarantee_type" name="guarantee_type" class="input">
                        @foreach (\App\Http\Controllers\Reservations\ReservationCardController::GUARANTEES as $g)<option value="{{ $g }}" @selected($v('guarantee_type', 'none') === $g)>{{ __('pms.card.guarantees.'.$g) }}</option>@endforeach
                    </select></div>
                <div><label class="field-label" for="credit_limit">{{ __('pms.card.credit_limit') }}</label>
                    <input id="credit_limit" name="credit_limit" value="{{ $v('credit_limit') }}" inputmode="decimal" class="input" @disabled(! Gate::allows('permission', 'cashiering.credit_limit_edit')) data-credit-limit placeholder="{{ __('pms.credit.empty_default') }}">
                    {{-- SORU-21: varsayılan limitten muaf (VIP); 0 girmek de aynı --}}
                    <input type="hidden" name="credit_limit_unlimited" value="0" @disabled(! Gate::allows('permission', 'cashiering.credit_limit_edit'))>
                    <label class="text-[12px] flex items-center gap-1 mt-1"><input type="checkbox" name="credit_limit_unlimited" value="1" @checked(old('credit_limit_unlimited', $r->credit_limit_unlimited)) @disabled(! Gate::allows('permission', 'cashiering.credit_limit_edit')) data-credit-unlimited> {{ __('pms.credit.unlimited') }}</label></div>
                <div><label class="field-label" for="pos_discount_code">{{ __('pms.card.pos_discount') }}</label>
                    <select id="pos_discount_code" name="pos_discount_code" class="input"><option value="">{{ __('pms.common.none') }}</option>
                        @foreach ($discounts as $d)<option value="{{ $d->code }}" @selected($v('pos_discount_code') === $d->code)>{{ $d->code }} {{ $d->name }}</option>@endforeach
                    </select></div>
                @if ($pbxDefault !== null)
                    <div><label class="field-label" for="pbx_cos">{{ __('pms.pbx.reservation_right') }}</label>
                        <select id="pbx_cos" name="pbx_cos" class="input"><option value="">{{ __('pms.pbx.default_right', ['code' => $pbxDefault]) }}</option>
                            @foreach ($pbxRights as $pr)<option value="{{ $pr->code }}" @selected($v('pbx_cos') === $pr->code)>{{ $pr->code }} {{ $pr->name }}</option>@endforeach
                        </select></div>
                @endif
                @if ($exemptions->isNotEmpty() || $r->tax_exemption_id)
                    {{-- SORU-13: vergi muafiyeti (profilden gelir; yetkiyle değişir) --}}
                    @php $exEditable = \App\Http\Controllers\Reservations\ReservationCardController::exemptionEditable(); @endphp
                    <div><label class="field-label" for="tax_exemption_id">{{ __('pms.tax_ex.field') }}</label>
                        <select id="tax_exemption_id" @if ($exEditable) name="tax_exemption_id" @else disabled @endif class="input" data-tax-exemption>
                            <option value="">{{ $new ? __('pms.tax_ex.from_profile') : __('pms.common.none') }}</option>
                            @foreach ($exemptions as $x)<option value="{{ $x->id }}" @selected((int) $v('tax_exemption_id') === (int) $x->id)>{{ $x->code }} {{ $x->name }}</option>@endforeach
                        </select></div>
                @endif
                <label class="flex items-center gap-2"><input type="hidden" name="room_charges_allowed" value="0"><input type="checkbox" name="room_charges_allowed" value="1" @checked($v('room_charges_allowed', true))> {{ __('pms.card.room_charges') }}</label>
                @unless ($new)<label class="flex items-center gap-2" title="{{ __('pms.card.room_locked_hint') }}"><input type="hidden" name="is_room_locked" value="0"><input type="checkbox" name="is_room_locked" value="1" data-room-locked @checked($v('is_room_locked', false))> {{ __('pms.card.room_locked') }}</label>@endunless
                <label class="flex items-center gap-2" title="{{ __('pms.card.walk_in_hint') }}"><input type="hidden" name="is_walk_in" value="0"><input type="checkbox" name="is_walk_in" value="1" @checked($v('is_walk_in', false))> {{ __('pms.card.walk_in') }}</label>
                @if (\App\Domain\Housekeeping\Services\TurndownService::enabled($currentProperty->id))
                    {{-- Turndown: yeni rezervasyonda boş = misafir profilinden (Suite8) --}}
                    <div><label class="field-label" for="wants_turndown">{{ __('pms.turndown.wants') }}</label>
                        <select id="wants_turndown" name="wants_turndown" class="input" data-wants-turndown>
                            @if ($new)<option value="" @selected(old('wants_turndown') === null || old('wants_turndown') === '')>{{ __('pms.turndown.from_profile') }}</option>@endif
                            <option value="1" @selected($new ? old('wants_turndown') === '1' : (bool) $v('wants_turndown', false))>{{ __('pms.common.yes') }}</option>
                            <option value="0" @selected($new ? old('wants_turndown') === '0' : ! $v('wants_turndown', false))>{{ __('pms.common.no') }}</option>
                        </select></div>
                @endif
                {{-- EKSIK-105: günübirlik (Suite8 day use): çıkış = giriş, tek "gece" fiyatı (fiyat kodundan ya da elle fiyat) --}}
                @if ($new)<label class="flex items-center gap-2" title="{{ __('pms.card.waitlist_hint') }}"><input type="checkbox" name="waitlist" value="1" @checked(old('waitlist', request()->boolean('waitlist'))) data-waitlist> {{ __('pms.card.waitlist') }}</label>@endif
                @if ($new || $r->status === 'waitlist')
                    {{-- Suite8 Waitlist: öncelik (1 en önce) ve neden; yeni rezervasyonda yalnız "Bekleme listesi" işaretliyse kaydedilir --}}
                    <div class="col-span-2 flex flex-wrap items-end gap-2" data-waitlist-fields>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.waitlist.priority') }}</span>
                            <select name="waitlist_priority" class="input w-20"><option value=""></option>@foreach (range(1, \App\Http\Controllers\Reservations\WaitlistController::MAX_PRIORITY) as $n)<option @selected((int) $v('waitlist_priority') === $n)>{{ $n }}</option>@endforeach</select></label>
                        <label class="flex flex-col flex-1"><span class="field-label">{{ __('pms.waitlist.reason') }}</span>
                            <select name="waitlist_reason_code_id" class="input"><option value=""></option>@foreach ($waitReasons as $x)<option value="{{ $x->id }}" @selected((int) $v('waitlist_reason_code_id') === (int) $x->id)>{{ $x->code }} – {{ $x->name }}</option>@endforeach</select></label>
                    </div>
                @endif
                <label class="flex items-center gap-2" title="{{ __('pms.card.day_use_hint') }}"><input type="hidden" name="is_day_use" value="0"><input type="checkbox" name="is_day_use" value="1" data-day-use
                    @checked($v('is_day_use', false)) data-official-times="{{ json_encode($officialTimes) }}" onchange="if (this.checked) { this.form.departure_date.value = this.form.arrival_date.value; }"> {{ __('pms.card.day_use') }}</label>
                @unless ($new)
                    <div class="col-span-2 text-[13px]"><span class="text-muted">{{ __('pms.card.nights_total') }}:</span> <b>{{ $money($r->total_room_amount) }} {{ $r->currency_code }}</b>
                        · <span class="text-muted">{{ __('pms.common.balance') }}:</span> <b>{{ $money($r->folios->sum('balance')) }}</b>
                        @if ($amounts['original'])<br><span class="text-muted" title="{{ __('pms.card.original_rate_hint') }}">{{ __('pms.card.original_rate') }}:</span> <b data-original-rate>{{ $amounts['original_total'] === null ? '—' : $money($amounts['original_total']).' '.$r->currency_code }}</b>@endif
                        @if ($amounts['extras'] !== null)<br><span class="text-muted" title="{{ __('pms.card.extra_charges_hint') }}">{{ __('pms.card.extra_charges') }}:</span> <b data-extra-charges>{{ $amounts['extras_total'] === null ? '—' : $money($amounts['extras_total']).' '.$baseCurrency }}</b>@endif</div>
                    <div class="col-span-2 flex flex-wrap items-center gap-2 text-[13px]" data-share>
                        <span class="text-muted">{{ __('pms.share.title') }}:</span>
                        @forelse ($sharePartners as $sp)
                            <a class="text-brand-600 hover:underline" href="{{ route('reservations.edit', $sp->id) }}">{{ $sp->confirmation_number }} {{ $sp->display_name }}@if ($sp->share_role) ({{ __('pms.share.roles.'.$sp->share_role) }})@endif</a>
                        @empty<span class="text-muted">—</span>@endforelse
                        @if ($r->share_group_id)<b class="font-semibold" title="{{ __('pms.share.role_hint') }}" data-share-role="{{ $r->share_role ?? 'independent' }}">{{ __('pms.share.roles.'.($r->share_role ?? 'independent')) }}</b>@endif
                        @can('permission', 'reservations.edit')
                            @if (! in_array($r->status, ['cancelled', 'no_show', 'checked_out'], true))
                                <input name="partner" form="share-form" class="input w-28 !h-7" placeholder="{{ __('pms.res.conf_no') }}" aria-label="{{ __('pms.share.partner') }}">
                                {{-- SORU-49 (Suite8 Shares: Spread Price / Full Price); varsayılan her kaydın kendi fiyatı --}}
                                @if (! $shareImported && Gate::allows('permission', 'reservations.rate_override'))
                                    <select name="share_price" form="share-form" class="input !h-7 !w-auto max-w-full" aria-label="{{ __('pms.share.price') }}" title="{{ __('pms.share.price_hint') }} {{ __('pms.share.full_hint') }}" data-share-price>
                                        @if ($r->share_rate_mode === 'zero')<option value="keep" selected>{{ __('pms.share.prices.zero') }}</option>@endif
                                        @foreach (\App\Domain\Reservations\Support\ShareRate::CHOICES as $choice)<option value="{{ $choice }}" @selected(($r->share_rate_mode ?? 'own') === $choice)>{{ __('pms.share.prices.'.$choice) }}</option>@endforeach</select>
                                @endif
                                <label class="flex items-center gap-1" title="{{ __('pms.share.role_hint') }}"><input type="checkbox" name="share_master" value="1" form="share-form" data-share-master> {{ __('pms.share.as_master') }}</label>
                                <button form="share-form" class="btn !h-7">{{ __('pms.share.add') }}</button>
                                @unless ($r->is_day_use)<a href="{{ route('reservations.share-new', $r) }}" class="btn !h-7" title="{{ __('pms.share.new_hint') }}" data-share-new>{{ __('pms.share.new') }}</a>@endunless
                                @if ($sharePartners->isNotEmpty())
                                    @if (! $shareImported && Gate::allows('permission', 'reservations.rate_override'))<button form="share-form" formaction="{{ route('reservations.share-price', $r) }}" class="btn !h-7" data-share-price-apply>{{ __('pms.share.price_apply') }}</button>@endif
                                    @if ($r->share_role !== 'master')<button form="share-role-form" name="share_role" value="master" class="btn !h-7">{{ __('pms.share.make_master') }}</button>@endif
                                    @if ($r->share_role)<button form="share-role-form" name="share_role" value="independent" class="btn !h-7">{{ __('pms.share.make_independent') }}</button>@endif
                                    <button form="unshare-form" class="btn !h-7">{{ __('pms.share.remove') }}</button>
                                @endif
                            @endif
                        @endcan
                        @if ($r->share_rate_mode && ! Gate::allows('permission', 'reservations.rate_override'))<span class="text-muted">{{ __('pms.share.prices.'.$r->share_rate_mode) }}</span>@endif
                        @if ($sharePartners->isNotEmpty() && ! $shareImported)<div class="w-full text-[12px] text-muted" data-share-zero-hint>{{ __('pms.share.zero_adults_hint') }}</div>@endif
                        @if (in_array($r->share_rate_mode, ['full', 'zero'], true))<div class="w-full text-[12px] text-muted" data-share-full-hint>{{ __('pms.share.full_hint') }}</div>@endif
                        @if ($r->share_rate_together)<div class="w-full text-[12px] text-muted" data-share-together>{{ __('pms.share.together_hint') }}</div>@endif
                        @if ($shareImported)<div class="w-full text-[12px] text-muted" data-share-imported>{{ __('pms.share.imported_hint') }}</div>
                        @elseif ($shareDoubled['nights'])<div class="w-full text-[12px] text-amber-700" data-share-doubled>{{ __('pms.share.doubled', ['n' => $shareDoubled['nights'], 'total' => $money($shareDoubled['total']).' '.$baseCurrency]) }}</div>@endif
                    </div>
                    {{-- Bloğa bağla / bloktan çıkar: tarihi ve oda tipi uyan bloklar (docs/03 blok kuralları) --}}
                    <div class="col-span-2 flex flex-wrap items-center gap-2 text-[13px]" data-block>
                        <span class="text-muted">{{ __('pms.block.attach_title') }}:</span>
                        @php
                            $fidelioGroup = $new ? null : \App\Domain\Migration\LegacyRawRecords::groupName((int) $r->property_id, $r->legacy_system, $r->legacy_id);
                        @endphp
                        @if ($fidelioGroup !== null)
                            {{-- Fidelio grubu: aktarım bloğa bağlamaz (docs/28 §28.2 4b); blok kartında "Fidelio grubundan bağla" ile toplu bağlanır --}}
                            <span class="rounded px-1.5 py-0.5 text-[11.5px] bg-brand-50 text-brand-700" data-legacy-group="{{ $fidelioGroup }}"
                                title="{{ __('pms.block.fidelio_group.card_hint') }}">{{ __('pms.block.fidelio_group.card', ['group' => $fidelioGroup]) }}</span>
                        @endif
                        @if ($r->block_id)
                            <b>{{ \App\Domain\Reservations\Models\Block::withTrashed()->whereKey($r->block_id)->value('code') }}</b>
                            @unless ($locked)<button form="block-detach-form" class="btn !h-7" data-block-detach>{{ __('pms.block.detach') }}</button>@endunless
                        @elseif ($blockChoices->isEmpty())
                            <span class="text-muted">{{ $locked ? '—' : __('pms.block.no_choices') }}</span>
                        @else
                            <select name="block_id" form="block-attach-form" class="input !h-7 !w-auto max-w-full" required aria-label="{{ __('pms.block.attach_to') }}">
                                <option value="">—</option>
                                @foreach ($blockChoices as $b)<option value="{{ $b->id }}">{{ $b->code }} · {{ $b->name }} · {{ $date($b->start_date) }}–{{ $date($b->end_date) }} · {{ __('pms.block.choice_left', ['n' => $b->remaining]) }}@if ($b->rate_code) · {{ $b->rate_code }}@endif</option>@endforeach
                            </select>
                            <label class="flex items-center gap-1" title="{{ __('pms.block.use_rate_hint') }}"><input type="checkbox" name="use_block_rate" value="1" form="block-attach-form"> {{ __('pms.block.use_rate') }}</label>
                            <button form="block-attach-form" class="btn !h-7" data-block-attach>{{ __('pms.block.attach') }}</button>
                        @endif
                    </div>
                    <div class="col-span-2 flex flex-col gap-1 text-[13px]" data-routing>
                        <span class="text-muted">{{ __('pms.routing.title') }}:</span>
                        @forelse ($routings as $rt)
                            <div class="flex items-center gap-2">
                                <span>{{ $rt->is_share ? __('pms.share.routing_all') : ($rt->instruction ? $rt->instruction.' '.$rt->instruction_name.' ('.$rt->department_codes.')' : __('pms.billing.department_code').' '.$rt->dept_code) }}</span>
                                <span class="text-muted">→</span>
                                <b>{{ match ($rt->target_type) { 'window' => __('pms.routing.window_n', ['n' => $rt->target_window]).(($windowTypes[$rt->target_window] ?? null) ? ' · '.$windowTypes[$rt->target_window] : ''), 'reservation' => $rt->target_reservation, default => $rt->target_folio.' '.$rt->target_folio_name } }}</b>
                                @if ($rt->date_from || $rt->date_to)<span class="text-muted text-[12px]">{{ $rt->date_from ? \Illuminate\Support\Carbon::parse($rt->date_from)->format('d.m') : '' }}–{{ $rt->date_to ? \Illuminate\Support\Carbon::parse($rt->date_to)->format('d.m') : '' }}</span>@endif
                                @can('permission', 'reservations.edit')<button form="routing-del-{{ $rt->id }}" class="btn !h-6 !px-2 text-[12px]">{{ __('pms.common.delete') }}</button>@endcan
                            </div>
                        @empty<span class="text-muted">—</span>@endforelse
                        @can('permission', 'reservations.edit')
                            @if (! in_array($r->status, ['cancelled', 'no_show', 'checked_out'], true))
                                <div class="flex flex-wrap items-center gap-1">
                                    <select name="billing_instruction_code_id" form="routing-form" class="input !h-7 w-40" aria-label="{{ __('pms.routing.instruction') }}"><option value="">{{ __('pms.routing.instruction') }}</option>
                                        @foreach ($instructions as $bi)<option value="{{ $bi->id }}">{{ $bi->code }} {{ $bi->name }}</option>@endforeach</select>
                                    <input name="code" form="routing-form" class="input !h-7 w-20" placeholder="{{ __('pms.routing.or_code') }}" aria-label="{{ __('pms.billing.department_code') }}">
                                    <select name="target_type" form="routing-form" class="input !h-7 w-32" aria-label="{{ __('pms.routing.target') }}">
                                        @foreach (['window', 'reservation', 'folio'] as $tt)<option value="{{ $tt }}">{{ __('pms.routing.types.'.$tt) }}</option>@endforeach</select>
                                    <select name="target_window" form="routing-form" class="input !h-7 w-36" aria-label="{{ __('pms.routing.window') }}">
                                        @foreach (range(2, 8) as $wn)<option value="{{ $wn }}">{{ __('pms.routing.window_n', ['n' => $wn]) }}{{ ($windowTypes[$wn] ?? null) ? ' · '.$windowTypes[$wn] : '' }}</option>@endforeach</select>
                                    <input name="target" form="routing-form" class="input !h-7 w-28" placeholder="{{ __('pms.routing.target_hint') }}" aria-label="{{ __('pms.routing.target') }}">
                                    <button form="routing-form" class="btn !h-7">{{ __('pms.routing.add') }}</button>
                                </div>
                            @endif
                        @endcan
                    </div>
                @endunless
            </fieldset>
        </section>

        {{-- Alt+3 Profiller --}}
        <section data-tab-panel="profiles" class="p-3 flex flex-col gap-2" hidden>
            @if ($r->profile)<div class="win p-3"><b>{{ __('pms.card.guest') }}:</b> {{ $r->profile->display_name }} · {{ $r->profile->nationality_code }} · {{ $r->profile->communications?->pluck('value')->implode(' · ') }}</div>@endif
            @forelse ($linked as $p)
                <div class="win p-3"><b>{{ $p->id === $r->company_profile_id ? __('pms.card.company') : __('pms.card.agent') }}:</b> {{ $p->display_name }}</div>
            @empty
                <p class="text-muted">{{ __('pms.card.no_profiles') }}</p>
            @endforelse
            {{-- Beraberindeki misafirler (Suite8 Accompanying Guests) --}}
            @unless ($new)
            @php $guestOptions = \App\Domain\Reservations\Support\ReservationOptions::get((int) $r->property_id); @endphp
            <div class="win p-3 flex flex-col gap-2 max-w-5xl" data-companions>
                <b>{{ __('pms.companion.title') }}</b>
                <table class="grid-table">
                    <thead><tr><th>{{ __('pms.companion.name') }}</th><th>{{ __('pms.card.nationality') }}</th><th>{{ __('pms.prof.birth_date') }}</th><th>{{ __('pms.companion.document') }}</th>
                        <th>{{ __('pms.companion.role') }}</th><th>{{ __('pms.companion.stay') }}</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($companions as $g)
                        <tr data-companion="{{ $g->profile_id }}">
                            <td class="font-semibold">@can('permission', 'profiles.edit')<a class="hover:underline" href="{{ route('profiles.edit', $g->profile_id) }}">{{ $g->display_name }}</a>@else{{ $g->display_name }}@endcan</td>
                            <td>{{ $g->nationality_code }}</td><td>{{ $g->birth_date ? $date($g->birth_date) : '' }}</td>
                            <td>{{ $g->document_type ? __('pms.prof.doc_types.'.$g->document_type) : '' }} {{ $g->document }}</td>
                            <td>{{ __('pms.companion.roles.'.(in_array($g->role, ['accompanying', 'child'], true) ? $g->role : 'accompanying')) }}{{ $guestOptions['show_guest_age'] && $g->age !== null ? ' ('.$g->age.')' : '' }}</td>
                            <td class="text-[12px] text-muted">{{ $g->checked_out_at ? __('pms.companion.out') : ($g->checked_in_at ? __('pms.companion.in') : '') }}</td>
                            <td>@unless ($locked)<button form="cg-del-{{ $g->id }}" class="btn !h-6 !px-2" title="{{ __('pms.common.delete') }}">✕</button>@endunless</td></tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-2">{{ __('pms.companion.none') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
                @if (! $locked && ! $guestOptions['multiple_guest_profile'])
                    <p class="text-[12px] text-muted" data-companions-off>{{ __('pms.companion.disabled') }}</p>
                @endif
                @if (! $locked && $guestOptions['multiple_guest_profile'])
                    {{-- SORU-30: adla yeni refakatçi için kopya profil adayları (HATA-122 / SORU-29 araması) --}}
                    @php $cdups = session('companion_duplicates'); $cold = fn (string $k) => $cdups ? old($k) : null; @endphp
                    @if ($cdups)
                        <div class="flash flash-error flex flex-col gap-1" role="alert" data-companion-duplicates>
                            <b>{{ __('pms.prof.dup_title') }}</b>
                            <table class="grid-table bg-panel">
                                <tbody>@foreach ($cdups as $dup)<tr><td class="font-semibold">{{ $dup['display_name'] }}</td><td>{{ $dup['birth_date'] ? \Carbon\Carbon::parse($dup['birth_date'])->format('d.m.Y') : '' }}</td>
                                    <td>{{ $dup['nationality_code'] }}</td><td>{{ collect($dup['reasons'])->map(fn ($x) => __('pms.merge.reasons.'.$x))->implode(', ') }}</td>
                                    <td><button form="guest-form" name="use_profile_id" value="{{ $dup['id'] }}" class="btn !h-6" data-companion-use="{{ $dup['id'] }}">{{ __('pms.prof.dup_use') }}</button></td></tr>@endforeach</tbody>
                            </table>
                            <div><button form="guest-form" name="duplicates_confirmed" value="1" class="btn" data-companion-save-anyway>{{ __('pms.prof.dup_save_anyway') }}</button></div>
                        </div>
                    @endif
                    <div class="flex flex-wrap items-end gap-2 rounded border border-line p-2" data-companion-add>
                        <div class="relative min-w-56" data-profile-pick-box>
                            <label class="field-label">{{ __('pms.companion.existing') }}</label>
                            <input class="input w-56" autocomplete="off" data-profile-pick="{{ route('reservations.profiles') }}">
                            <input type="hidden" name="profile_id" form="guest-form" data-profile-pick-id>
                            <div class="absolute z-20 left-0 right-0 bg-panel border border-line rounded shadow-lg hidden max-h-60 overflow-auto" data-profile-pick-results></div>
                        </div>
                        <span class="text-muted text-[12px] pb-2">{{ __('pms.companion.or_new') }}</span>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.card.last_name') }}</span><input name="last_name" form="guest-form" class="input w-36" value="{{ $cold('last_name') }}"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.card.first_name') }}</span><input name="first_name" form="guest-form" class="input w-32" value="{{ $cold('first_name') }}"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.card.nationality') }}</span>
                            <select name="nationality_code" form="guest-form" class="input w-28"><option value="">—</option>@foreach ($countries as $c)<option value="{{ $c->code }}" @selected($cold('nationality_code') === $c->code)>{{ $c->code }} {{ app()->getLocale() === 'tr' ? $c->name_tr : $c->name_en }}</option>@endforeach</select></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.prof.birth_date') }}</span><input name="birth_date" form="guest-form" class="input w-28" placeholder="{{ __('pms.common.date_placeholder') }}" value="{{ $cold('birth_date') ? \Carbon\Carbon::parse($cold('birth_date'))->format('d.m.Y') : '' }}"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.prof.doc_type') }}</span>
                            <select name="document_type" form="guest-form" class="input w-32">@foreach (\App\Domain\Profiles\Services\ProfileService::DOCUMENT_TYPES as $t)<option value="{{ $t }}" @selected($cold('document_type') === $t)>{{ __('pms.prof.doc_types.'.$t) }}</option>@endforeach</select></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.prof.doc_number') }}</span><input name="document_number" form="guest-form" class="input w-36" autocomplete="off" value="{{ $cold('document_number') }}"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.companion.role') }}</span>
                            <select name="role" form="guest-form" class="input w-32">@foreach (['accompanying', 'child'] as $role)<option value="{{ $role }}" @selected($cold('role') === $role)>{{ __('pms.companion.roles.'.$role) }}</option>@endforeach</select></label>
                        @if ($guestOptions['show_guest_age'])<label class="flex flex-col" data-companion-age><span class="field-label">{{ __('pms.companion.age') }}</span><input name="age" form="guest-form" type="number" min="0" max="17" class="input w-16" value="{{ $cold('age') }}"></label>@endif
                        <button form="guest-form" class="btn btn-primary" data-companion-submit>{{ __('pms.companion.add') }}</button>
                        <p class="w-full text-[12px] text-muted">{{ __('pms.companion.hint') }}</p>
                    </div>
                @endif
            </div>
            @endunless
        </section>

        {{-- Alt+5 Gece fiyatları --}}
        <section data-tab-panel="rates" class="p-3" hidden>
            @if ($new)
                <p class="text-muted">{{ __('pms.card.prices_after_save') }}</p>
            @else
                <table class="grid-table">
                    <thead><tr><th>{{ __('pms.card.stay_date') }}</th><th>{{ __('pms.res.room_type') }}</th><th>{{ __('pms.res.rate_code') }}</th><th>{{ __('pms.card.currency') }}</th><th class="text-right">{{ __('pms.card.amount') }}</th><th class="text-right" title="{{ __('pms.card.net_hint') }}">{{ __('pms.card.net') }}</th><th class="text-right" title="{{ __('pms.card.package_hint') }}">{{ __('pms.card.package') }}</th>@if ($amounts['original'])<th class="text-right" title="{{ __('pms.card.original_rate_hint') }}">{{ __('pms.card.original_rate') }}</th>@endif @if ($amounts['extras'])<th class="text-right" title="{{ __('pms.card.extra_charges_hint') }}">{{ __('pms.card.extra_charges') }} ({{ $baseCurrency }})</th>@endif<th>{{ __('pms.card.overridden') }}</th></tr></thead>
                    <tbody>
                    @php $canNightPrice = Gate::allows('permission', 'reservations.rate_override'); @endphp
                    {{-- HATA-102: kısaltmada kalan ön faturalı (iptal) geceler etkin rezervasyonda gösterilmez --}}
                    @foreach ($r->nightRows->sortBy('stay_date')->filter(fn ($n) => $n->status !== 'cancelled' || in_array($r->status, ['cancelled', 'no_show'], true)) as $n)
                        <tr><td>{{ $n->stay_date->format('d.m.Y') }}</td><td>{{ $roomTypes->firstWhere('id', $n->charge_room_type_id)?->code }}</td><td>{{ $n->rateCode?->code }}</td><td>{{ $n->currency_code }}</td>
                            <td class="text-right tabular-nums">@if ($canNightPrice && $n->status === 'expected')<input form="night-price-form" name="prices[{{ $n->stay_date->toDateString() }}]" value="{{ old('prices.'.$n->stay_date->toDateString(), number_format((float) $n->amount, 2, ',', '.')) }}" inputmode="decimal" class="input !h-7 w-28 text-right" aria-label="{{ __('pms.card.amount') }} {{ $n->stay_date->format('d.m.Y') }}" data-night-price>@else{{ $money($n->amount) }}@endif</td>
                            <td class="text-right tabular-nums">{{ $money($n->net_amount) }}</td>
                            @php $boardAmount = \App\Domain\Rates\Services\PackagePosting::shownBoardAmount($n, $r); @endphp
                            <td class="text-right tabular-nums" data-night-package>{{ $boardAmount === null ? '—' : $money($boardAmount) }}</td>
                            @php $nd = $n->stay_date->toDateString(); $cell = fn (array $rows) => array_key_exists($nd, $rows) ? ($rows[$nd] === null ? '—' : $money($rows[$nd])) : ''; @endphp
                            @if ($amounts['original'])<td class="text-right tabular-nums" data-night-original="{{ $nd }}">{{ $cell($amounts['original']) }}</td>@endif
                            @if ($amounts['extras'])<td class="text-right tabular-nums" data-night-extras="{{ $nd }}">{{ $cell($amounts['extras']) }}</td>@endif
                            <td title="{{ $n->override_reason_code_id ? $rateReasons->firstWhere('id', $n->override_reason_code_id)?->name : '' }}">{{ $n->is_overridden ? '✓' : '' }} {{ $n->override_reason_code_id ? $rateReasons->firstWhere('id', $n->override_reason_code_id)?->code : '' }}</td></tr>
                    @endforeach
                    <tr class="font-semibold"><td colspan="4">{{ __('pms.card.total') }}</td><td class="text-right tabular-nums">{{ $money($r->nightRows->sum('amount')) }}</td><td colspan="2"></td>
                        @if ($amounts['original'])<td class="text-right tabular-nums">{{ $amounts['original_total'] === null ? '—' : $money($amounts['original_total']) }}</td>@endif
                        @if ($amounts['extras'])<td class="text-right tabular-nums">{{ $amounts['extras_total'] === null ? '—' : $money($amounts['extras_total']) }}</td>@endif<td></td></tr>
                    </tbody>
                </table>
                @if ($canNightPrice && $r->nightRows->contains('status', 'expected'))
                    <div class="flex flex-wrap items-end gap-2 mt-2" data-night-price-bar>
                        <label><span class="field-label">{{ __('pms.nprice.reason') }} *</span>
                            <select form="night-price-form" name="reason_code_id" class="input" required><option value=""></option>
                                @foreach ($rateReasons as $rr)<option value="{{ $rr->id }}" @selected((string) old('reason_code_id') === (string) $rr->id)>{{ $rr->code }} {{ $rr->name }}</option>@endforeach</select></label>
                        <button form="night-price-form" class="btn btn-primary">{{ __('pms.nprice.save') }}</button>
                        <span class="text-[12px] text-muted">{{ __('pms.nprice.hint') }}</span>
                    </div>
                    @include('reservations._guardrail-override', ['where' => 'nights', 'form' => 'night-price-form'])
                @endif
                @include('reservations._fx-refresh')
            @endif
        </section>

        {{-- Alt+9 Notlar --}}
        <section data-tab-panel="notes" class="p-3 grid gap-3 lg:grid-cols-2" hidden>
            <div><label class="field-label" for="guest_comments">{{ __('pms.card.guest_comments') }}</label>
                <textarea id="guest_comments" name="guest_comments" rows="6" class="input !h-auto py-1">{{ $v('guest_comments') }}</textarea></div>
            <div><label class="field-label" for="internal_notes">{{ __('pms.card.internal_notes') }}</label>
                <textarea id="internal_notes" name="internal_notes" rows="6" class="input !h-auto py-1">{{ $v('internal_notes') }}</textarea></div>
            @if ($changes->isNotEmpty())
                <div class="lg:col-span-2"><div class="field-label">{{ __('pms.audit_log.card_title') }}</div>
                    <table class="grid-table" data-card-changes><tbody>
                        @foreach ($changes as $log)<tr class="align-top"><td class="tabular-nums w-32">{{ \Illuminate\Support\Carbon::parse($log->created_at)->format('d.m.Y H:i') }}</td><td class="w-24">{{ \App\Support\Audit\AuditText::who($log) }}</td>
                            <td class="text-[12.5px]">@include('partials.audit-changes', ['log' => $log])</td></tr>@endforeach
                    </tbody></table></div>
            @endif
            @if ($history->isNotEmpty())
                <div class="lg:col-span-2"><div class="field-label">{{ __('pms.card.status_history') }}</div>
                    <table class="grid-table"><tbody>
                        @foreach ($history as $h)<tr><td>{{ \Illuminate\Support\Carbon::parse($h->created_at)->format('d.m.Y H:i') }}</td><td>{{ $h->from_status ? __('pms.res.statuses.'.$h->from_status) : '—' }} → {{ __('pms.res.statuses.'.$h->to_status) }}@if ($h->note && in_array($h->from_status, ['cancelled', 'no_show'], true)) <span class="text-muted" data-history-cancellation-no>({{ __('pms.card.cancellation_no_was', ['no' => $h->note]) }})</span>@endif</td></tr>@endforeach
                    </tbody></table></div>
            @endif
        </section>

        <section data-tab-panel="meal_plan" class="p-3 flex flex-col gap-3" hidden>
            @if ($new)
                <p class="text-muted">{{ __('pms.meal.save_first') }}</p>
            @else
                @php $nights = $r->nightRows->where('status', '!=', 'cancelled')->sortBy('stay_date'); @endphp
                <table class="grid-table max-w-2xl" data-meal-plan>
                    <thead><tr><th>{{ __('pms.common.date') }}</th><th>{{ __('pms.res.rate_code') }}</th><th>{{ __('pms.rates.board') }}</th><th>{{ __('pms.meal.meals') }}</th></tr></thead>
                    <tbody>
                    @foreach ($nights as $n)
                        @php $b = $boards->firstWhere('id', $n->package_id); @endphp
                        <tr><td>{{ $n->stay_date->translatedFormat('d.m.Y D') }}</td><td>{{ $n->rateCode?->code }}</td>
                            <td class="font-semibold">{{ $b ? $b->code.' - '.$b->name : __('pms.rates.no_board') }}</td>
                            <td class="text-[12px]">{{ $b ? collect(['breakfast', 'lunch', 'dinner'])->filter(fn ($m) => $b->{'includes_'.$m})->map(fn ($m) => __('pms.options.meals.'.$m))->implode(', ') : '—' }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
                @unless ($locked)
                    <div class="flex flex-wrap items-end gap-2 rounded border border-line p-2 max-w-2xl">
                        <b class="w-full">{{ __('pms.meal.change') }}</b>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.ooo.from') }}</span>
                            <select name="from" form="board-form" class="input">@foreach ($nights as $n)<option value="{{ $n->stay_date->toDateString() }}">{{ $n->stay_date->format('d.m.Y') }}</option>@endforeach</select></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.ooo.to') }}</span>
                            <select name="to" form="board-form" class="input">@foreach ($nights as $n)<option value="{{ $n->stay_date->toDateString() }}" @selected($loop->last)>{{ $n->stay_date->format('d.m.Y') }}</option>@endforeach</select></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.rates.board') }}</span>
                            <select name="package_id" form="board-form" class="input"><option value="">{{ __('pms.rates.no_board') }}</option>@foreach ($boards as $b)<option value="{{ $b->id }}">{{ $b->code }} - {{ $b->name }}</option>@endforeach</select></label>
                        <label class="flex items-center gap-1 h-8"><input type="checkbox" name="adjust_rate" value="1" form="board-form" checked> {{ __('pms.meal.adjust_rate') }}</label>
                        <button form="board-form" class="btn btn-primary">{{ __('pms.meal.apply') }}</button>
                        <p class="w-full text-[12px] text-muted">{{ __('pms.meal.price_hint') }}</p>
                    </div>
                @endunless
            @endif
        </section>

        {{-- Alt+8 Fixed Charges: gece kapanışında kendiliğinden yazılan sabit ücretler --}}
        <section data-tab-panel="fixed_charges" class="p-3 flex flex-col gap-3" hidden>
            @if ($new)
                <p class="text-muted">{{ __('pms.meal.save_first') }}</p>
            @else
                <table class="grid-table max-w-5xl">
                    <thead><tr><th>{{ __('pms.fixed.code') }}</th><th>{{ __('pms.fixed.description') }}</th><th class="text-right">{{ __('pms.fixed.quantity') }}</th>
                        <th class="text-right">{{ __('pms.fixed.amount') }}</th><th class="text-right">{{ __('pms.fixed.total') }}</th><th>{{ __('pms.fixed.currency') }}</th><th>{{ __('pms.fixed.frequency') }}</th>
                        <th>{{ __('pms.fixed.from') }}</th><th>{{ __('pms.fixed.to') }}</th><th>{{ __('pms.fixed.window') }}</th><th>{{ __('pms.fixed.last_posted') }}</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($fixedCharges as $fc)
                        <tr><td class="font-semibold">{{ $fc->code }} {{ $fc->code_name }}</td><td>{{ $fc->description }}</td>
                            <td class="text-right">{{ rtrim(rtrim(number_format((float) $fc->quantity, 2, ',', '.'), '0'), ',') }}</td><td class="text-right">{{ $money($fc->amount) }}</td>
                            <td class="text-right font-semibold">{{ $money($fc->amount * $fc->quantity) }}</td><td>{{ $fc->currency_code ?? $baseCurrency }}</td><td>{{ __('pms.fixed.frequencies.'.$fc->frequency) }}</td>
                            <td>{{ $date($fc->date_from) }}</td><td>{{ $date($fc->date_to) }}</td><td>{{ $fc->folio_window }}</td><td>{{ $date($fc->last_posted_date) }}</td>
                            <td>@unless ($locked)<button form="fc-del-{{ $fc->id }}" class="btn !h-6 !px-2" title="{{ __('pms.common.delete') }}">✕</button>@endunless</td></tr>
                    @empty
                        <tr><td colspan="12" class="text-center text-muted py-4">{{ __('pms.fixed.none') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
                @unless ($locked)
                    @php $lastNight = $r->departure_date->copy()->subDay(); $firstNight = $r->arrival_date->max(app(\App\Domain\Core\Models\Property::class)->current_business_date); @endphp
                    <div class="flex flex-wrap items-end gap-2 rounded border border-line p-2 max-w-5xl">
                        <b class="w-full">{{ __('pms.fixed.new') }}</b>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.code') }} *</span>
                            <select name="transaction_code_id" form="fixed-charge-form" class="input w-64" required data-fixed-code><option value=""></option>
                                @foreach ($chargeCodes as $c)<option value="{{ $c->id }}" data-price="{{ $c->default_price }}">{{ $c->code }} {{ $c->name }}</option>@endforeach</select></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.description') }}</span><input name="description" form="fixed-charge-form" maxlength="255" class="input w-48"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.quantity') }}</span><input name="quantity" form="fixed-charge-form" value="1" inputmode="decimal" class="input w-16 text-right"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.amount') }} *</span><input name="amount" form="fixed-charge-form" inputmode="decimal" class="input w-28 text-right" required data-fixed-amount></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.currency') }}</span>
                            <select name="currency_code" form="fixed-charge-form" class="input w-20"><option value="">{{ $baseCurrency }}</option>
                                @foreach ($currencies->reject(fn ($c) => $c === $baseCurrency) as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach</select></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.frequency') }}</span>
                            <select name="frequency" form="fixed-charge-form" class="input">@foreach (\App\Domain\Reservations\Services\FixedChargeService::FREQUENCIES as $f)<option value="{{ $f }}" @selected($f === 'daily')>{{ __('pms.fixed.frequencies.'.$f) }}</option>@endforeach</select></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.from') }}</span><input name="date_from" form="fixed-charge-form" value="{{ $firstNight->format('d.m.Y') }}" class="input w-28"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.to') }}</span><input name="date_to" form="fixed-charge-form" value="{{ $lastNight->format('d.m.Y') }}" class="input w-28"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.window') }}</span>
                            <select name="folio_window" form="fixed-charge-form" class="input w-16">@for ($w = 1; $w <= 8; $w++)<option value="{{ $w }}">{{ $w }}</option>@endfor</select></label>
                        <button form="fixed-charge-form" class="btn btn-primary">{{ __('pms.common.new') }}</button>
                        <p class="w-full text-[12px] text-muted">{{ __('pms.fixed.hint') }}</p>
                    </div>
                @endunless
                {{-- Suite8 Rebate: bağlı indirim kodları, harcama atılırken indirim kaydını kendisi yazar --}}
                <fieldset class="border border-line rounded p-2 max-w-5xl" data-rebates>
                    <legend class="px-1 font-semibold">{{ __('pms.rbt.card_title') }}</legend>
                    <table class="grid-table">
                        <thead><tr><th>{{ __('pms.rbt.code') }}</th><th>{{ __('pms.rbt.apply_from') }}</th><th class="text-right">{{ __('pms.rbt.used') }}</th><th></th></tr></thead>
                        <tbody>
                        @forelse ($rebates as $rb)
                            <tr @class(['is-inactive' => ! $rb->is_active])><td class="font-semibold">{{ $rb->code }} {{ $rb->name }}</td><td>{{ __('pms.rbt.from.'.$rb->apply_from) }}</td>
                                <td class="text-right">{{ $rb->used_count }}</td>
                                <td>@unless ($locked)<button form="rb-del-{{ $rb->id }}" class="btn !h-6 !px-2" title="{{ __('pms.common.delete') }}">✕</button>@endunless</td></tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-muted py-2">{{ __('pms.rbt.none') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                    @if (! $locked && $rebateCodes->isNotEmpty())
                        <div class="flex flex-wrap items-end gap-2 mt-2">
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.rbt.code') }} *</span>
                                <select name="rebate_code_id" form="rebate-form" class="input w-64" required><option value=""></option>
                                    @foreach ($rebateCodes as $c)<option value="{{ $c->id }}">{{ $c->code }} {{ $c->name }}</option>@endforeach</select></label>
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.rbt.apply_from') }}</span>
                                <select name="apply_from" form="rebate-form" class="input">@foreach (\App\Domain\Cashiering\Services\RebateService::APPLY_FROM as $f)<option value="{{ $f }}">{{ __('pms.rbt.from.'.$f) }}</option>@endforeach</select></label>
                            <button form="rebate-form" class="btn btn-primary">{{ __('pms.rbt.attach') }}</button>
                        </div>
                    @endif
                    <p class="text-[12px] text-muted mt-1">{{ __('pms.rbt.card_hint') }}</p>
                </fieldset>
            @endif
        </section>

        {{-- Alt+6 Features: oda tercihleri ve uyan boş odalar --}}
        <section data-tab-panel="features" class="p-3 grid gap-3 lg:grid-cols-[2fr_3fr]" hidden>
            <fieldset class="border border-line rounded px-3 pb-3 flex flex-col gap-1.5" @disabled($locked)>
                <legend class="px-1 text-[12px] text-muted">{{ __('pms.card.features_title') }}</legend>
                <input type="hidden" name="features_sent" value="1">
                @forelse ($roomFeatures as $f)
                    <label class="flex items-center gap-2"><input type="checkbox" name="features[]" value="{{ $f->id }}" @checked(in_array($f->id, old('features', $selectedFeatures))) @if ($loop->first) data-autofocus @endif>
                        <b class="w-12">{{ $f->code }}</b> {{ $f->name }}</label>
                @empty
                    <p class="text-muted">{{ __('pms.card.no_features') }}</p>
                @endforelse
                <p class="text-[12px] text-muted mt-1">{{ __('pms.card.features_hint') }}</p>
            </fieldset>
            <div class="min-w-0">
                <b>{{ __('pms.card.matching_rooms') }}</b>
                @if ($new)
                    <p class="text-muted mt-1">{{ __('pms.meal.save_first') }}</p>
                @else
                    <div class="flex flex-wrap gap-1.5 mt-1" data-matching-rooms>
                        @forelse ($matchingRooms as $m)
                            <button type="button" class="btn !h-auto py-1 flex-col !items-start" data-pick-room="{{ $m->id }}" title="{{ $m->features }}" @disabled($locked)>
                                <span class="font-semibold">{{ $m->number }} @if ((int) $r->room_id === $m->id)<span class="text-ok text-[11px]">✓</span>@endif</span>
                                <span class="text-[11px] text-muted">{{ __('pms.hk.hk_status.'.$m->hk_status) }} · {{ $m->features ?: '—' }}</span></button>
                        @empty
                            <p class="text-muted">{{ __('pms.card.no_matching') }}</p>
                        @endforelse
                    </div>
                    <p class="text-[12px] text-muted mt-1">{{ __('pms.card.pick_room_hint') }}</p>
                @endif
            </div>
        </section>

        {{-- Alt+7 Credit Card: garanti kartı (yalnız son 4 hane) --}}
        <section data-tab-panel="credit_card" class="p-3" hidden>
            <fieldset class="border border-line rounded px-3 pb-3 grid grid-cols-2 md:grid-cols-4 gap-2 max-w-3xl" @disabled($locked)>
                <legend class="px-1 text-[12px] text-muted">{{ __('pms.card.cc_title') }}</legend>
                @if ($card)
                    <div class="col-span-full text-[13.5px]"><b>{{ strtoupper((string) $card->brand) }} •••• {{ $card->last4 }}</b>
                        @if ($card->expiry_month) · {{ sprintf('%02d/%02d', $card->expiry_month, $card->expiry_year % 100) }}@endif @if ($card->holder_name) · {{ $card->holder_name }}@endif
                        <label class="inline-flex items-center gap-1.5 ml-3 text-[12.5px]"><input type="checkbox" name="card_remove" value="1"> {{ __('pms.card.cc_remove') }}</label></div>
                @endif
                <div class="col-span-2"><label class="field-label" for="card_holder">{{ __('pms.card.cc_holder') }}</label><input id="card_holder" name="card_holder" value="{{ old('card_holder', $card?->holder_name) }}" maxlength="150" class="input" autocomplete="off"></div>
                <div><label class="field-label" for="card_brand">{{ __('pms.card.cc_brand') }}</label>
                    <select id="card_brand" name="card_brand" class="input"><option value=""></option>@foreach (\App\Domain\Reservations\Services\ReservationExtrasService::CARD_BRANDS as $b)<option value="{{ $b }}" @selected(old('card_brand', $card?->brand) === $b)>{{ __('pms.card.cc_brands.'.$b) }}</option>@endforeach</select></div>
                <div class="grid grid-cols-2 gap-2">
                    <div><label class="field-label" for="card_last4">{{ __('pms.card.cc_last4') }}</label><input id="card_last4" name="card_last4" value="{{ old('card_last4') }}" maxlength="4" inputmode="numeric" pattern="\d{4}" class="input @error('card_last4') input-error @enderror" autocomplete="off" placeholder="{{ $card?->last4 }}"></div>
                    <div><label class="field-label" for="card_expiry">{{ __('pms.card.cc_expiry') }}</label><input id="card_expiry" name="card_expiry" value="{{ old('card_expiry', $card?->expiry_month ? sprintf('%02d/%02d', $card->expiry_month, $card->expiry_year % 100) : '') }}" maxlength="5" placeholder="MM/YY" class="input @error('card_expiry') input-error @enderror" autocomplete="off"></div>
                </div>
                <p class="col-span-full text-[12px] text-muted">{{ __('pms.card.cc_hint') }}</p>
            </fieldset>
            <fieldset class="border border-line rounded px-3 pb-3 mt-3 max-w-3xl">
                <legend class="px-1 text-[12px] text-muted">{{ __('pms.deposit.title') }}</legend>
                @if ($new)
                    <p class="text-muted">{{ __('pms.meal.save_first') }}</p>
                @else
                    <table class="grid-table">
                        <thead><tr><th>{{ __('pms.deposit.due') }}</th><th class="text-right">{{ __('pms.fixed.amount') }}</th><th class="text-right">{{ __('pms.deposit.paid_amount') }}</th><th>{{ __('pms.cashier.currency') }}</th><th>{{ __('pms.res.status') }}</th><th></th></tr></thead>
                        <tbody>
                        @forelse ($deposits as $d)
                            @php $late = $d->status === 'pending' && $d->due_date < app(\App\Domain\Core\Models\Property::class)->current_business_date->toDateString(); @endphp
                            <tr><td @class(['text-danger font-semibold' => $late])>{{ $date($d->due_date) }}</td><td class="text-right">{{ $money($d->amount) }}</td><td class="text-right" data-deposit-paid>{{ (float) $d->paid_amount > 0 ? $money($d->paid_amount) : '' }}</td><td>{{ $d->currency_code }}</td>
                                <td>{{ $d->status === 'pending' && (float) $d->paid_amount > 0 ? __('pms.deposit.partly_paid').' · '.__('pms.deposit.open_amount').' '.$money((float) $d->amount - (float) $d->paid_amount) : __('pms.deposit.statuses.'.$d->status) }}@if ($late) · {{ __('pms.deposit.overdue') }}@endif</td>
                                <td class="whitespace-nowrap">@unless ($locked)
                                    @if ($d->status === 'pending')
                                        <button form="dep-{{ $d->id }}" name="status" value="paid" class="btn !h-6">{{ __('pms.deposit.mark_paid') }}</button>
                                        <button form="dep-{{ $d->id }}" name="status" value="cancelled" class="btn !h-6">{{ __('pms.common.delete') }}</button>
                                    @endif
                                @endunless</td></tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-3">{{ __('pms.deposit.none') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                    @unless ($locked)
                        <div class="flex flex-wrap items-end gap-2 mt-2">
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.deposit.due') }}</span><input name="due_date" form="deposit-form" class="input w-28" value="{{ app(\App\Domain\Core\Models\Property::class)->current_business_date->copy()->addDays(7)->format('d.m.Y') }}" autocomplete="off"></label>
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.amount') }}</span><input name="amount" form="deposit-form" inputmode="decimal" class="input w-28 text-right" required></label>
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.cashier.currency') }}</span><select name="currency_code" form="deposit-form" class="input w-24">@foreach ($currencies as $c)<option value="{{ $c }}" @selected($c === $r->currency_code)>{{ $c }}</option>@endforeach</select></label>
                            <button form="deposit-form" class="btn btn-primary">{{ __('pms.common.new') }}</button>
                        </div>
                        <p class="text-[12px] text-muted mt-1">{{ __('pms.deposit.hint') }}</p>
                    @endunless
                @endif
            </fieldset>
        </section>

        {{-- Alt+2 Inventory: sayılı kalemler (bebek yatağı, ek yatak …) --}}
        <section data-tab-panel="inventory" class="p-3 flex flex-col gap-3" hidden>
            @if ($new)
                <p class="text-muted">{{ __('pms.meal.save_first') }}</p>
            @elseif ($items->isEmpty())
                <p class="text-muted">{{ __('pms.card.no_items') }} @can('permission', 'setup.options')<a class="text-brand-600 hover:underline" href="{{ route('setup.items.index') }}">{{ __('pms.items.title') }}</a>@endcan</p>
            @else
                <table class="grid-table max-w-3xl">
                    <thead><tr><th>{{ __('pms.items.item') }}</th><th class="text-right">{{ __('pms.fixed.quantity') }}</th><th>{{ __('pms.fixed.from') }}</th><th>{{ __('pms.fixed.to') }}</th><th></th></tr></thead>
                    <tbody>
                    @forelse ($reservationItems as $ri)
                        <tr><td class="font-semibold">{{ $ri->code }} {{ $ri->name }}</td><td class="text-right">{{ $ri->quantity }}</td><td>{{ $date($ri->date_from) }}</td><td>{{ $date($ri->date_to) }}</td>
                            <td>@unless ($locked)<button form="ri-del-{{ $ri->id }}" class="btn !h-6 !px-2" title="{{ __('pms.common.delete') }}">✕</button>@endunless</td></tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">{{ __('pms.card.no_reservation_items') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
                @unless ($locked)
                    <div class="flex flex-wrap items-end gap-2 rounded border border-line p-2 max-w-3xl">
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.items.item') }}</span>
                            <select name="item_id" form="item-form" class="input w-64" required>@foreach ($items as $i)<option value="{{ $i->id }}">{{ $i->code }} {{ $i->name }} ({{ $i->quantity_total }})</option>@endforeach</select></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.quantity') }}</span><input name="quantity" form="item-form" value="1" type="number" min="1" max="20" class="input w-20"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.from') }}</span><input name="date_from" form="item-form" value="{{ $date($r->arrival_date) }}" class="input w-28"></label>
                        <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.to') }}</span><input name="date_to" form="item-form" value="{{ $date($r->departure_date) }}" class="input w-28"></label>
                        <button form="item-form" class="btn btn-primary">{{ __('pms.common.new') }}</button>
                        <p class="w-full text-[12px] text-muted">{{ __('pms.card.items_hint') }}</p>
                    </div>
                @endunless
            @endif
        </section>

        {{-- Alt+4 Packages: fiyat kodunun pansiyon paketi ve içeriği --}}
        <section data-tab-panel="packages" class="p-3 flex flex-col gap-2" hidden>
            @php $pkg = $r->rateCode?->package; @endphp
            @if ($pkg)
                <div><b>{{ $pkg->code }}</b> {{ $pkg->name }} <span class="text-muted text-[12.5px]">· {{ __('pms.res.rate_code') }} {{ $r->rateCode->code }} · {{ $pkg->is_included_in_rate ? __('pms.card.pkg_included') : __('pms.card.pkg_extra') }} · {{ __('pms.catalog.rhythms.'.($pkg->posting_rhythm ?: 'every_night')) }}</span></div>
                <table class="grid-table max-w-2xl">
                    <thead><tr><th>{{ __('pms.billing.department_code') }}</th><th>{{ __('pms.card.pkg_calc') }}</th><th class="text-right">{{ __('pms.card.pkg_adult') }}</th><th class="text-right">{{ __('pms.card.pkg_child') }}</th><th>{{ __('pms.catalog.currency') }}</th></tr></thead>
                    <tbody>@foreach ($boardElements as $e)<tr><td>{{ $e->code }} {{ $e->name }}</td><td>{{ __('pms.card.pkg_calcs.'.$e->calc) }}</td><td class="text-right">{{ $money($e->amount_adult) }}</td><td class="text-right">{{ $money($e->amount_child) }}</td><td>{{ $e->currency_code ?? $r->rateCode->currency_code }}</td></tr>@endforeach</tbody>
                </table>
            @else
                <p class="text-muted">{{ __('pms.card.no_package') }}</p>
            @endif
            <p class="text-[12px] text-muted">{{ __('pms.card.pkg_hint') }}</p>
            {{-- HATA-115: ek paketler (Suite8 reservation packages) — ritmine göre gece kapanışında yazılır --}}
            @unless ($new)
                <fieldset class="border border-line rounded p-2 max-w-5xl" data-addon-packages>
                    <legend class="px-1 font-semibold">{{ __('pms.card.addons_title') }}</legend>
                    <table class="grid-table">
                        <thead><tr><th>{{ __('pms.card.addon_package') }}</th><th>{{ __('pms.catalog.rhythm') }}</th><th class="text-right">{{ __('pms.fixed.quantity') }}</th>
                            <th>{{ __('pms.fixed.from') }}</th><th>{{ __('pms.fixed.to') }}</th><th class="text-right">{{ __('pms.card.addon_amount') }}</th><th></th></tr></thead>
                        <tbody>
                        @forelse ($addonPackages as $ap)
                            <tr data-addon-row="{{ $ap->id }}"><td class="font-semibold">{{ $ap->code }} {{ $ap->name }} <span class="text-muted text-[12px]">{{ $ap->is_included_in_rate ? __('pms.card.pkg_included') : __('pms.card.pkg_extra') }}</span></td>
                                <td>{{ __('pms.catalog.rhythms.'.($ap->posting_rhythm ?: 'every_night')) }}</td><td class="text-right">{{ $ap->quantity }}</td>
                                <td>{{ $date($ap->date_from) }}</td><td>{{ $date($ap->date_to) }}</td><td class="text-right">{{ $ap->amount_override !== null ? $money($ap->amount_override).' '.($ap->currency_code ?? $r->currency_code) : '' }}</td>
                                <td>@unless ($locked)<button form="ap-del-{{ $ap->id }}" class="btn !h-6 !px-2" title="{{ __('pms.common.delete') }}">✕</button>@endunless</td></tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-3">{{ __('pms.card.addon_none') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                    @unless ($locked)
                        @php $apLast = $r->is_day_use ? $r->arrival_date : $r->departure_date->copy()->subDay(); @endphp
                        <div class="flex flex-wrap items-end gap-2 mt-2">
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.card.addon_package') }} *</span>
                                <select name="package_id" form="addon-package-form" class="input w-64" required><option value=""></option>
                                    @foreach ($packageChoices as $pc)<option value="{{ $pc->id }}">{{ $pc->code }} {{ $pc->name }}</option>@endforeach</select></label>
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.quantity') }}</span><input name="quantity" form="addon-package-form" value="1" inputmode="numeric" class="input w-16 text-right"></label>
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.from') }}</span><input name="date_from" form="addon-package-form" value="{{ $r->arrival_date->format('d.m.Y') }}" class="input w-28"></label>
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.fixed.to') }}</span><input name="date_to" form="addon-package-form" value="{{ $apLast->format('d.m.Y') }}" class="input w-28"></label>
                            <label class="flex flex-col"><span class="field-label">{{ __('pms.card.addon_amount') }}</span><input name="amount_override" form="addon-package-form" inputmode="decimal" class="input w-28 text-right"></label>
                            <button form="addon-package-form" class="btn btn-primary">{{ __('pms.common.new') }}</button>
                        </div>
                    @endunless
                    <p class="text-[12px] text-muted mt-1">{{ __('pms.card.addon_hint') }}</p>
                </fieldset>
            @endunless
        </section>

        @include('reservations._options')
    </div>

    <div class="flex items-center gap-2 px-3 py-2 border-t border-line">
        <span class="text-[12px] text-muted">{{ $r->confirmation_number }}</span>
        @unless ($new)<a href="{{ route('reservations.create', ['copy' => $r->id]) }}" class="btn" data-copy-reservation title="{{ __('pms.card.copy_hint') }}">{{ __('pms.card.copy') }}</a>@endunless
        @unless ($new)<a href="{{ route('reservations.letter', $r) }}" class="btn" data-hotkey="alt+l">{{ __('pms.res.letter') }} <span class="kbd">Alt+L</span></a>@endunless
        @unless ($new)<a href="{{ route('reservations.registration-card', $r) }}" class="btn" data-registration-card-link>{{ __('pms.regc.button') }}</a>@endunless
        @if (! $new && ! in_array($r->status, ['cancelled', 'no_show', 'checked_out'], true) && Gate::allows('permission', 'front_office.requests'))
            <a href="{{ route('requests.index', ['reservation_no' => $r->confirmation_number]) }}" class="btn" data-trace-link>{{ __('pms.req.button') }}@if ($openTraces) ({{ $openTraces }})@endif</a>
        @endif
        @if (! $new && \Illuminate\Support\Facades\Gate::allows('permission', 'cashiering.billing') && \App\Support\GlobalSettings::value((int) $r->property_id, 'billing', 'proforma_invoice'))<a href="{{ route('reservations.proforma', $r) }}" class="btn" data-proforma-link>{{ __('pms.proforma.button') }}</a>@endif
        @if (! $new && \App\Domain\Migration\LegacyRawRecordView::forReservation($r) !== null)<a href="{{ route('reservations.fidelio', $r) }}" class="btn" data-legacy-record-link>{{ __('pms.legacy_record.button') }}</a>@endif
        @if (! $new && \Illuminate\Support\Facades\Gate::allows('permission', 'attachments.view'))<a href="{{ route('attachments.index', ['reservations', $r->id]) }}" class="btn" data-attachments-link>{{ __('pms.attach.button', ['count' => \App\Domain\Core\Services\AttachmentService::countFor((int) $r->property_id, 'reservation', (int) $r->id)]) }}</a>@endif
        @if ($canNoShow)<button type="button" class="btn" data-modal-open="no-show-dialog" data-hotkey="alt+h">{{ __('pms.nsh.button') }} <span class="kbd">Alt+H</span></button>@endif
        @unless ($locked)<button class="btn btn-primary ml-auto" data-hotkey="f10 ctrl+enter">{{ __('pms.card.save') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>@endunless
        <a href="{{ route('reservations.navigator', $new ? [] : ['selected' => $r->id, 'no' => $r->confirmation_number]) }}" @class(['btn', 'ml-auto' => $locked]) data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</form>
@if ($canNoShow) @include('reservations._no-show-dialog', ['reservation' => $r]) @endif
@unless ($new)
    <form method="POST" action="{{ route('reservations.board', $r) }}" id="board-form" hidden>@csrf</form>
    <form method="POST" action="{{ route('reservations.fixed-charges.store', $r) }}" id="fixed-charge-form" hidden>@csrf</form>
    <form method="POST" action="{{ route('reservations.packages.store', $r) }}" id="addon-package-form" hidden>@csrf</form>
    @foreach ($addonPackages as $ap)
        <form method="POST" action="{{ route('reservations.packages.destroy', [$r, $ap->id]) }}" id="ap-del-{{ $ap->id }}" hidden data-confirm="{{ __('pms.card.addon_confirm_delete') }}">@csrf @method('DELETE')</form>
    @endforeach
    <form method="POST" action="{{ route('reservations.items.store', $r) }}" id="item-form" hidden>@csrf</form>
    <form method="POST" action="{{ route('reservations.guests.store', $r) }}" id="guest-form" hidden>@csrf</form>
    @foreach ($companions as $g)
        <form method="POST" action="{{ route('reservations.guests.destroy', [$r, $g->id]) }}" id="cg-del-{{ $g->id }}" hidden data-confirm="{{ __('pms.companion.remove_confirm') }}">@csrf @method('DELETE')</form>
    @endforeach
    <form method="POST" action="{{ route('reservations.deposits.store', $r) }}" id="deposit-form" hidden>@csrf</form>
    <form method="POST" action="{{ route('reservations.night-prices', $r) }}" id="night-price-form" hidden>@csrf</form>
    @if (! $new)<form method="POST" action="{{ route('reservations.fx-refresh', $r) }}" id="fx-refresh-form" hidden>@csrf</form>@endif
    @foreach ($deposits as $d)
        <form method="POST" action="{{ route('reservations.deposits.status', [$r, $d->id]) }}" id="dep-{{ $d->id }}" hidden>@csrf</form>
    @endforeach
    @foreach (['alert', 'note', 'special', 'amenity', 'transport', 'authorization', 'deposit'] as $kind)
        <form method="POST" action="{{ route('reservations.options.store', [$r, $kind]) }}" id="opt-{{ $kind }}" hidden>@csrf</form>
    @endforeach
    <form method="POST" action="{{ route('reservations.options.store', [$r, 'special']) }}" id="opt-special-profile" hidden>@csrf<input type="hidden" name="from_profile" value="1"></form>
    @foreach (['alert' => 'alerts', 'note' => 'notes', 'special' => 'specials', 'amenity' => 'amenities', 'transport' => 'transports', 'authorization' => 'authorizations', 'deposit' => 'securities'] as $kind => $list)
        @foreach ($opt[$list] as $x)<form method="POST" action="{{ route('reservations.options.update', [$r, $kind, $x->id]) }}" id="opt-{{ $kind }}-{{ $x->id }}" hidden>@csrf</form>@endforeach
    @endforeach
    @foreach ($reservationItems as $ri)
        <form method="POST" action="{{ route('reservations.items.destroy', [$r, $ri->id]) }}" id="ri-del-{{ $ri->id }}" hidden>@csrf @method('DELETE')</form>
    @endforeach
    @foreach ($fixedCharges as $fc)
        <form method="POST" action="{{ route('reservations.fixed-charges.destroy', [$r, $fc->id]) }}" id="fc-del-{{ $fc->id }}" hidden data-confirm="{{ __('pms.fixed.confirm_delete') }}">@csrf @method('DELETE')</form>
    @endforeach
    <form method="POST" action="{{ route('reservations.rebates.store', $r) }}" id="rebate-form" hidden>@csrf</form>
    @foreach ($rebates as $rb)
        <form method="POST" action="{{ route('reservations.rebates.destroy', [$r, $rb->id]) }}" id="rb-del-{{ $rb->id }}" hidden data-confirm="{{ __('pms.rbt.confirm_detach') }}">@csrf @method('DELETE')</form>
    @endforeach
@endunless
@if ($r->exists)
    <form method="POST" action="{{ route('reservations.share', $r) }}" id="share-form" hidden>@csrf</form>
    <form method="POST" action="{{ route('reservations.share-role', $r) }}" id="share-role-form" hidden>@csrf</form>
    <form method="POST" action="{{ route('reservations.block.attach', $r) }}" id="block-attach-form" hidden>@csrf</form>
    <form method="POST" action="{{ route('reservations.block.detach', $r) }}" id="block-detach-form" hidden data-confirm="{{ __('pms.block.detach_confirm') }}">@csrf @method('DELETE')</form>
    <form method="POST" action="{{ route('reservations.routing.store', $r) }}" id="routing-form" hidden>@csrf</form>
    @foreach ($routings as $rt)<form method="POST" action="{{ route('reservations.routing.destroy', [$r, $rt->id]) }}" id="routing-del-{{ $rt->id }}" hidden>@csrf @method('DELETE')</form>@endforeach
    <form method="POST" action="{{ route('reservations.unshare', $r) }}" id="unshare-form" hidden data-confirm="{{ __('pms.share.remove_confirm') }}">@csrf @method('DELETE')</form>
@endif
@endsection
