@extends('layouts.app')
@section('title', __('pms.ar.title'))
@section('content')
@php $v = fn (string $f) => old($f, $a->{$f} ?? null); @endphp
<form method="POST" action="{{ $a->id ? route('ar.update', $a->id) : route('ar.store') }}" class="win flex-1" data-ar-form>
    @csrf @if ($a->id) @method('PUT') @endif
    <div class="win-title"><span>{{ __('pms.ar.title') }} — {{ $a->id ? $a->account_number.' '.$a->name : __('pms.ar.new') }}</span></div>
    @if ($errors->any())<div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <div class="flex-1 min-h-0 overflow-auto p-3">
        <section class="win !min-h-fit p-3 grid grid-cols-2 md:grid-cols-4 gap-x-3 gap-y-2 max-w-5xl">
            <div><label class="field-label" for="account_number">{{ __('pms.ar.number') }}</label>
                <input id="account_number" name="account_number" value="{{ $v('account_number') }}" maxlength="30" class="input" placeholder="{{ $a->id ? '' : __('pms.ar.number_auto') }}"></div>
            <div><label class="field-label" for="ar_account_type_id">{{ __('pms.ar.type') }}</label>
                <select id="ar_account_type_id" name="ar_account_type_id" class="input"><option value=""></option>@foreach ($types as $t)<option value="{{ $t->id }}" @selected((int) $v('ar_account_type_id') === (int) $t->id)>{{ $t->code }} {{ $t->name }}</option>@endforeach</select></div>
            <div class="col-span-2"><label class="field-label" for="profile_id">{{ __('pms.ar.profile') }} *</label>
                <select id="profile_id" name="profile_id" class="input" required onchange="const n = document.getElementById('name'); if (! n.value) n.value = this.selectedOptions[0].dataset.name || ''">
                    <option value=""></option>@foreach ($profiles as $pr)<option value="{{ $pr->id }}" data-name="{{ $pr->display_name }}" @selected((int) $v('profile_id') === (int) $pr->id)>{{ $pr->display_name }} · {{ \App\Domain\Profiles\Services\ProfileService::typeName($pr->type) }}</option>@endforeach</select></div>
            <div class="col-span-2 md:col-span-4"><label class="field-label" for="name">{{ __('pms.common.name') }} *</label><input id="name" name="name" value="{{ $v('name') }}" maxlength="200" class="input" required></div>
            <div><label class="field-label" for="status">{{ __('pms.res.status') }}</label>
                <select id="status" name="status" class="input">@foreach (['active', 'on_hold', 'closed'] as $s)<option value="{{ $s }}" @selected($v('status') === $s)>{{ __('pms.ar.statuses.'.$s) }}</option>@endforeach</select></div>
            <div><label class="field-label" for="credit_limit">{{ __('pms.ar.credit_limit') }}</label><input id="credit_limit" name="credit_limit" value="{{ $v('credit_limit') !== null && $v('credit_limit') !== '' ? number_format((float) $v('credit_limit'), 2, ',', '.') : '' }}" inputmode="decimal" class="input text-right"></div>
            <div><label class="field-label" for="payment_terms_days">{{ __('pms.ar.terms') }}</label><input id="payment_terms_days" name="payment_terms_days" value="{{ $v('payment_terms_days') }}" inputmode="numeric" class="input text-right" required></div>
            <div><label class="field-label" for="currency_code">{{ __('pms.fa.currency') }}</label>
                <select id="currency_code" name="currency_code" class="input">@foreach ($currencies as $c)<option value="{{ $c }}" @selected($v('currency_code') === $c)>{{ $c }}</option>@endforeach</select></div>
            <div class="col-span-2"><label class="field-label" for="restricted_reason">{{ __('pms.ar.restricted_reason') }}</label><input id="restricted_reason" name="restricted_reason" value="{{ $v('restricted_reason') }}" maxlength="500" class="input"></div>
            <div class="col-span-2"><label class="field-label" for="statement_email">{{ __('pms.ar.statement_email') }}</label><input id="statement_email" name="statement_email" value="{{ $v('statement_email') }}" maxlength="190" class="input"></div>
            <div><label class="field-label" for="withholding_rate">{{ __('pms.arwh.rate') }}</label><input id="withholding_rate" name="withholding_rate" value="{{ $v('withholding_rate') !== null && $v('withholding_rate') !== '' ? number_format((float) $v('withholding_rate'), 2, ',', '.') : '' }}" inputmode="decimal" class="input text-right" data-withholding-rate></div>
            <div><label class="field-label" for="withholding_basis">{{ __('pms.arwh.basis') }}</label>
                <select id="withholding_basis" name="withholding_basis" class="input">@foreach (\App\Domain\Receivables\ArService::WITHHOLDING_BASES as $b)<option value="{{ $b }}" @selected(($v('withholding_basis') ?: 'net') === $b)>{{ __('pms.arwh.bases.'.$b) }}</option>@endforeach</select></div>
            <div><label class="field-label" for="contact_name">{{ __('pms.ar.contact') }}</label><input id="contact_name" name="contact_name" value="{{ $v('contact_name') }}" maxlength="150" class="input"></div>
            <div><label class="field-label" for="contact_phone">{{ __('pms.ar.phone') }}</label><input id="contact_phone" name="contact_phone" value="{{ $v('contact_phone') }}" maxlength="40" class="input"></div>
            <div><label class="field-label" for="logo_cari_code">{{ __('pms.ar.logo_code') }}</label><input id="logo_cari_code" name="logo_cari_code" value="{{ $v('logo_cari_code') }}" maxlength="30" class="input"></div>
            <div class="col-span-2 md:col-span-4"><label class="field-label" for="notes">{{ __('pms.ar.notes') }}</label><textarea id="notes" name="notes" rows="2" class="input !h-auto py-1" maxlength="2000">{{ $v('notes') }}</textarea></div>
        </section>
    </div>
    <div class="flex gap-2 px-3 py-2 border-t border-line">
        <button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
        <a href="{{ $a->id ? route('ar.show', $a->id) : route('ar.index') }}" class="btn" data-hotkey="escape">{{ __('pms.common.cancel') }}</a>
    </div>
</form>
@endsection
