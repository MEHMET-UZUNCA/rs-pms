{{-- EKSIK-68: kayıt kartı (Suite8 Registration Card) — her rezervasyon ayrı A4 sayfa; üst kısım sabit, alt metin şablondan. --}}
@extends('layouts.print')
@php $d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d.m.Y') : ''; @endphp
@section('title', __('pms.regc.title'))
@section('back', $back)
@section('actions')
    @if ($date)
        <form method="GET" action="{{ route('registration-cards.batch') }}" style="display:flex;gap:6px">
            <input name="date" value="{{ $date->format('d.m.Y') }}" aria-label="{{ __('pms.regc.date') }}" style="width:7em">
            <button>{{ __('pms.regc.show') }}</button>
        </form>
    @endif
@endsection
@php $docLang = $lang ?? (collect($cards)->pluck('lang')->unique()->count() === 1 ? $cards[0]['lang'] : null); @endphp
@section('doc-title')<b>{{ \App\Support\Text::upper(__('pms.regc.title', [], $docLang), $docLang) }}</b>@if ($date){{ $date->format('d.m.Y') }} · {{ trans_choice('pms.regc.count', count($cards), ['count' => count($cards)]) }}@endif @endsection
@section('content')
<style>
    .regc + .regc { break-before: page; page-break-before: always; margin-top: 18mm; }
    .regc h2 { margin: 0 0 6px; font-size: 13pt; } .regc .body { margin-top: 10px; font-size: 9pt; text-align: justify; }
    .regc table.grid td { border: 1px solid #bbb; padding: 4px 6px; } .regc table.grid td.l { width: 30mm; color: #555; font-size: 8.5pt; }
    .regc .cardhead { display: flex; align-items: center; gap: 4mm; margin-bottom: 8px; padding-bottom: 6px; border-bottom: 2px solid #111; font-size: 13pt; }
    .regc .cardhead img { height: 14mm; width: auto; max-width: 40mm; object-fit: contain; }
</style>
@forelse ($cards as $c)
    @php $t = fn (string $k) => __('pms.regc.'.$k, [], $c['lang']); $r = $c['r']; $p = $c['p']; $a = $c['address']; $doc = $c['document']; @endphp
    <section class="regc" data-registration-card="{{ $r->id }}">
        {{-- Toplu basımda sayfa başlığı yalnız ilk kartta: sonraki her kart ayrı misafire verilir, logo ve otel adı onda da olmalı --}}
        @unless ($loop->first)<div class="cardhead"><img src="{{ \App\Support\Branding::logo() }}" alt="" data-doc-logo><b>{{ $currentProperty->legal_name ?: $currentProperty->name }}</b></div>@endunless
        @if (count($cards) > 1 && ! $docLang)<div class="muted small" data-registration-title>{{ \App\Support\Text::upper($t('title'), $c['lang']) }}</div>@endif
        <h2>{{ $p?->display_name }} <span class="muted small">· {{ $t('confirmation') }} {{ $r->confirmation_number }}</span></h2>
        <table class="grid">
            <tbody>
            <tr><td class="l">{{ $t('arrival') }}</td><td>{{ $d($r->arrival_date) }}</td><td class="l">{{ $t('departure') }}</td><td>{{ $d($r->departure_date) }} ({{ $c['vars']['nights'] }} {{ $t('nights') }})</td></tr>
            <tr><td class="l">{{ $t('room') }}</td><td><b>{{ $r->room?->number }}</b> {{ $r->roomType?->code }}</td><td class="l">{{ $t('persons') }}</td><td>{{ $r->adults }} / {{ (int) $r->children + (int) $r->infants }}</td></tr>
            <tr><td class="l">{{ $t('rate_code') }}</td><td>{{ $r->rateCode?->code }}</td><td class="l">{{ $t('company_agent') }}</td><td>{{ trim($c['vars']['company'].' '.$c['vars']['agent']) }}</td></tr>
            <tr><td class="l">{{ $t('last_name') }}</td><td>{{ $p?->last_name }}</td><td class="l">{{ $t('first_name') }}</td><td>{{ $p?->first_name }}</td></tr>
            <tr><td class="l">{{ $t('birth') }}</td><td>{{ $d($p?->birth_date) }} {{ $p?->birth_place }}</td><td class="l">{{ $t('nationality') }}</td><td>{{ $c['nationality'] }}</td></tr>
            <tr><td class="l">{{ $t('document') }}</td><td>@if ($doc){{ __('pms.prof.doc_types.'.$doc->document_type, [], $c['lang']) }} @if ($doc->unreadable ?? false)<span data-doc-unreadable>{{ __('pms.prof.doc_unreadable', [], $c['lang']) }}</span>@else{{ $doc->number }}@endif @endif</td>
                <td class="l">{{ $t('valid_until') }}</td><td>{{ $doc ? $d($doc->expiry_date) : '' }}</td></tr>
            <tr><td class="l">{{ $t('address') }}</td><td colspan="3">@if ($a){{ collect([$a->line1, $a->line2, $a->postal_code.' '.$a->city, $a->country_code])->map(fn ($x) => trim((string) $x))->filter()->implode(', ') }}@endif</td></tr>
            <tr><td class="l">{{ $t('phone') }}</td><td>{{ $c['phone'] }}</td><td class="l">{{ $t('email') }}</td><td>{{ $c['email'] }}</td></tr>
            @foreach ($c['companions'] as $g)
                <tr><td class="l">{{ $t('companion') }}</td><td colspan="3">{{ $g->display_name }} @if ($g->birth_date)· {{ $d($g->birth_date) }}@endif @if ($g->nationality_code)· {{ $g->nationality_code }}@endif @if ($g->document)· {{ __('pms.prof.doc_types.'.$g->document->document_type, [], $c['lang']) }} @if ($g->document->unreadable ?? false){{ __('pms.prof.doc_unreadable', [], $c['lang']) }}@else{{ $g->document->number }}@endif @endif</td></tr>
            @endforeach
            </tbody>
        </table>
        <div class="body" data-registration-body>{{ $c['body'] }}</div>
        <div class="sign"><span>{{ $t('guest_sig') }}</span><span>{{ $t('reception_sig') }}</span></div>
    </section>
@empty
    <p class="muted">{{ __('pms.regc.none') }}</p>
@endforelse
@endsection
