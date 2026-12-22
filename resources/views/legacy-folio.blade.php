{{-- Profil kartı → geçmiş konaklama → Fidelio folyo hareketleri (folyo arşivi, salt okunur; docs/06 §6.11). RS PMS folyosu değildir. --}}
@extends('layouts.app')
@section('title', __('pms.legacy_folio.title'))
@section('content')
@php
    $n = fn ($v, int $d = 2) => $v === null ? '' : number_format((float) $v, $d, ',', '.');
    $q = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 3, ',', '.'), '0'), ',');   // miktar: ondalığı varsa görünür
    $d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d.m.Y') : '';
    $dt = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d.m.Y H:i') : '';
@endphp
<div class="win flex-1" data-legacy-folio>
    <div class="win-title"><span>{{ __('pms.legacy_folio.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ $label }}</span>
        <a class="ml-auto text-brand-100 hover:underline font-normal text-[12px]" href="{{ $back }}">{{ __('pms.legacy_record.back') }}</a></div>
    <p class="px-3 py-1.5 text-[12.5px] text-muted border-b border-line">{{ __('pms.legacy_folio.hint') }}</p>
    <div class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-4">
        <section>
            <h2 class="font-semibold text-[13px] mb-1">{{ __('pms.legacy_folio.postings', ['count' => $postings->count()]) }}</h2>
            @if ($postings->isEmpty())
                <p class="text-muted text-[12px]">{{ __('pms.legacy_folio.no_postings') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="grid-table text-[12px]" data-legacy-postings>
                        <thead><tr><th>{{ __('pms.legacy_folio.window') }}</th><th>{{ __('pms.legacy_folio.date') }}</th><th>{{ __('pms.legacy_folio.entered') }}</th>
                            <th>{{ __('pms.legacy_folio.code') }}</th><th>{{ __('pms.legacy_folio.description') }}</th><th class="text-right">{{ __('pms.legacy_folio.quantity') }}</th>
                            <th class="text-right">{{ __('pms.legacy_folio.amount') }}</th><th class="text-right">{{ __('pms.legacy_folio.foreign') }}</th><th>{{ __('pms.legacy_folio.room') }}</th>
                            <th>{{ __('pms.legacy_folio.cashier') }}</th><th>{{ __('pms.legacy_folio.comment') }}</th></tr></thead>
                        <tbody>
                        @foreach ($postings as $p)
                            <tr data-legacy-posting="{{ $p->posting_id }}" @class(['text-muted' => (int) $p->cdt === 5])>
                                <td class="text-muted">{{ $p->posting_window_id }}</td>
                                <td class="whitespace-nowrap">{{ $d($p->posting_date) }}</td>
                                <td class="whitespace-nowrap text-muted">{{ $dt($p->posting_pcdate) }}</td>
                                <td class="font-mono">{{ $p->posting_dc_number }}</td>
                                <td>{{ $p->posting_dc_description }}@if ((int) $p->cdt === 5) <span class="text-[11px]">({{ __('pms.legacy_folio.payment') }})</span>@endif</td>
                                <td class="text-right tabular-nums">{{ $q($p->posting_quantity) }}</td>
                                <td class="text-right tabular-nums whitespace-nowrap">{{ $n($p->posting_sumupamount) }} {{ $p->basecurrency }}</td>
                                <td class="text-right tabular-nums whitespace-nowrap">@if ($p->posting_foreignsumupamount !== null && $p->posting_currency && $p->posting_currency !== $p->basecurrency){{ $n($p->posting_foreignsumupamount) }} {{ $p->posting_currency }}@endif</td>
                                <td>{{ $p->roomnumber }}</td>
                                <td>{{ $p->cashier_initials ?: $p->cashier_number }}</td>
                                <td class="max-w-[20rem] break-words whitespace-normal">{{ $p->posting_comment }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot><tr class="font-semibold"><td colspan="6">{{ __('pms.legacy_folio.total') }}</td>
                            <td class="text-right tabular-nums whitespace-nowrap" data-legacy-postings-total>{{ $n($postings->sum(fn ($p) => (float) $p->posting_sumupamount)) }} {{ $postings->first()->basecurrency }}</td><td colspan="4"></td></tr></tfoot>
                    </table>
                </div>
            @endif
        </section>
        @if ($revenue->isNotEmpty())
            <section>
                <h2 class="font-semibold text-[13px] mb-1">{{ __('pms.legacy_folio.revenue', ['count' => $revenue->count()]) }}</h2>
                <div class="overflow-x-auto">
                    <table class="grid-table text-[12px]" data-legacy-revenue>
                        <thead><tr><th>{{ __('pms.legacy_folio.night') }}</th><th>{{ __('pms.legacy_folio.room') }}</th><th>{{ __('pms.res.rate_code') }}</th><th>{{ __('pms.legacy_folio.board') }}</th>
                            <th class="text-right">{{ __('pms.legacy_folio.rate_amount') }}</th><th class="text-right">{{ __('pms.legacy_folio.gross_room') }}</th><th class="text-right">{{ __('pms.legacy_folio.net_room') }}</th>
                            <th class="text-right">{{ __('pms.legacy_folio.gross_fb') }}</th><th class="text-right">{{ __('pms.legacy_folio.gross_other') }}</th><th>{{ __('pms.legacy_folio.currency') }}</th></tr></thead>
                        <tbody>
                        @foreach ($revenue as $r)
                            <tr data-legacy-revenue-night="{{ $r->row_key }}">
                                <td class="whitespace-nowrap">{{ $d($r->ddate) }}</td><td>{{ $r->roomnumber }}</td><td>{{ $r->ratecode }}</td><td>{{ $r->boardtype }}</td>
                                <td class="text-right tabular-nums">{{ $n($r->ratecodeamount) }}</td>
                                <td class="text-right tabular-nums">{{ $n($r->grossroom) }}</td><td class="text-right tabular-nums">{{ $n($r->netroom) }}</td>
                                <td class="text-right tabular-nums">{{ $n($r->grossfb) }}</td>
                                <td class="text-right tabular-nums">{{ $n((float) $r->grossminibar + (float) $r->grosstelephone + (float) $r->grossmisc) }}</td>
                                <td>{{ $r->currency }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
        @if ($removedPostings->isNotEmpty() || $removedRevenue->isNotEmpty())
            <section data-legacy-removed>
                <h2 class="font-semibold text-[13px] mb-1">{{ __('pms.legacy_folio.removed', ['count' => $removedPostings->count() + $removedRevenue->count()]) }}</h2>
                <p class="text-muted text-[12px] mb-1">{{ __('pms.legacy_folio.removed_hint') }}</p>
                <div class="overflow-x-auto">
                    <table class="grid-table text-[12px] text-muted">
                        <thead><tr><th>{{ __('pms.legacy_folio.date') }}</th><th>{{ __('pms.legacy_folio.description') }}</th><th class="text-right">{{ __('pms.legacy_folio.amount') }}</th>
                            <th>{{ __('pms.legacy_folio.removed_at') }}</th></tr></thead>
                        <tbody>
                        @foreach ($removedPostings as $p)
                            <tr data-legacy-removed-posting="{{ $p->posting_id }}"><td class="whitespace-nowrap">{{ $d($p->posting_date) }}</td>
                                <td>{{ $p->posting_dc_number }} {{ $p->posting_dc_description }}</td>
                                <td class="text-right tabular-nums whitespace-nowrap">{{ $n($p->posting_sumupamount) }} {{ $p->basecurrency }}</td><td class="whitespace-nowrap">{{ $dt($p->removed_at) }}</td></tr>
                        @endforeach
                        @foreach ($removedRevenue as $r)
                            <tr data-legacy-removed-revenue="{{ $r->row_key }}"><td class="whitespace-nowrap">{{ $d($r->ddate) }}</td>
                                <td>{{ __('pms.legacy_folio.night') }} · {{ $r->ratecode }}</td>
                                <td class="text-right tabular-nums whitespace-nowrap">{{ $n($r->grossroom) }} {{ $r->currency }}</td><td class="whitespace-nowrap">{{ $dt($r->removed_at) }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
</div>
@endsection
