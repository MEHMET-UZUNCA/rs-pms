@php
    $addr = $profile->addresses->firstWhere('is_primary', true) ?? $profile->addresses->first();
    $c = fn ($t) => $profile->communications->where('type', $t)->sortByDesc('is_primary')->first()?->value;
    $money = fn ($v) => number_format((float) $v, 2, ',', '.');
@endphp
<div class="p-3 text-[13px] grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]" data-profile="{{ $profile->id }}">
    <div class="grid grid-cols-[8rem_1fr] gap-x-2 gap-y-0.5 content-start">
        <span class="text-muted">{{ __('pms.prof.name') }}</span><b>{{ $profile->display_name }} {{ $profile->title }}</b>
        @if ($profile->blacklist_reason)<span class="text-danger">{{ __('pms.prof.statuses.blacklisted') }}</span><span class="text-danger">{{ $profile->blacklist_reason }}</span>@endif
        @if ($addr)<span class="text-muted">{{ __('pms.prof.address') }}</span><span>{{ collect([$addr->line1, $addr->line2, trim($addr->postal_code.' '.$addr->city), $addr->state, $country($addr->country_code)])->filter()->implode(', ') }}</span>@endif
        @foreach (['phone', 'mobile', 'email'] as $t)@if ($c($t))<span class="text-muted">{{ __('pms.prof.'.$t) }}</span><span>{{ $c($t) }}</span>@endif @endforeach
        @if ($profile->nationality_code)<span class="text-muted">{{ __('pms.prof.nationality') }}</span><span>{{ $country($profile->nationality_code) }}</span>@endif
        @if ($profile->birth_date)<span class="text-muted">{{ __('pms.prof.birth_date') }}</span><span>{{ $profile->birth_date->format('d.m.Y') }}</span>@endif
        @if ($profile->tax_number)<span class="text-muted">{{ __('pms.prof.tax_number') }}</span><span>{{ $profile->tax_office }} {{ $profile->tax_number }}</span>@endif
        @if ($profile->commission_pct !== null)<span class="text-muted">{{ __('pms.prof.commission') }}</span><span>%{{ (float) $profile->commission_pct }}</span>@endif
        @if ($extras['preferences']->isNotEmpty())<span class="text-muted">{{ __('pms.pext.tabs.preference') }}</span><span data-summary-preferences>{{ $extras['preferences']->map(fn ($x) => $x->code.($x->note ? ' ('.$x->note.')' : ''))->implode(', ') }}</span>@endif
        @if ($extras['memberships']->isNotEmpty())<span class="text-muted">{{ __('pms.pext.tabs.membership') }}</span><span>{{ $extras['memberships']->map(fn ($x) => $x->code.' '.$x->number)->implode(', ') }}</span>@endif
        @if ($extras['negotiated']->where('current', true)->isNotEmpty())<span class="text-muted">{{ __('pms.pext.tabs.negotiated') }}</span><span data-summary-negotiated>{{ $extras['negotiated']->where('current', true)->pluck('code')->unique()->implode(', ') }}</span>@endif
        @if ($extras['relations']->isNotEmpty())<span class="text-muted">{{ __('pms.pext.tabs.relation') }}</span><span>{{ $extras['relations']->map(fn ($x) => __('pms.pext.'.($x->incoming ? 'relations_in' : 'relations').'.'.$x->relation).': '.$x->display_name)->implode(' · ') }}</span>@endif
    </div>
    <div>
        @php $sm = fn ($v) => number_format((float) $v, 2, ',', '.'); $sd = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d.m.Y') : '—'; @endphp
        <div class="flex flex-wrap gap-x-4 gap-y-1 text-[12px] mb-2" data-profile-stats>
            <span><span class="text-muted">{{ __('pms.prof.stats.stays') }}</span> <b>{{ $stats['stays'] }}</b></span>
            <span><span class="text-muted">{{ __('pms.prof.stats.nights') }}</span> <b>{{ $stats['nights'] }}</b></span>
            <span><span class="text-muted">{{ __('pms.prof.stats.room_revenue') }}</span> <b>{{ $sm($stats['room_revenue']) }}</b></span>
            <span><span class="text-muted">{{ __('pms.prof.stats.total_revenue') }}</span> <b>{{ $sm($stats['total_revenue']) }}</b></span>
            <span><span class="text-muted">{{ __('pms.prof.stats.cancellations') }}</span> <b>{{ $stats['cancellations'] }}</b></span>
            <span><span class="text-muted">{{ __('pms.prof.stats.no_shows') }}</span> <b>{{ $stats['no_shows'] }}</b></span>
            <span><span class="text-muted">{{ __('pms.prof.stats.first_last') }}</span> <b>{{ $sd($stats['first_stay']) }} – {{ $sd($stats['last_stay']) }}</b></span>
        </div>
        @php $editRes = auth()->user()?->can('permission', 'reservations.edit'); $editProfile = auth()->user()?->can('permission', 'profiles.edit');
            $viewFolio = $editProfile && auth()->user()?->can('permission', 'cashiering.billing'); @endphp
        <b>{{ __('pms.prof.history') }}</b> <span class="text-muted text-[12px]" data-history-total>{{ $history->total() }}</span>
        <table class="grid-table mt-1" data-profile-history><thead><tr><th>{{ __('pms.res.conf_no') }}</th>@if ($profile->type !== 'individual')<th>{{ __('pms.res.guest') }}</th>@endif<th>{{ __('pms.res.arrival') }}</th><th>{{ __('pms.res.departure') }}</th>
            <th class="text-right">{{ __('pms.res.nights') }}</th><th>{{ __('pms.res.room') }}</th><th>{{ __('pms.res.rate_code') }}</th><th class="text-right">{{ __('pms.history.revenue') }}</th><th>{{ __('pms.res.status') }}</th></tr></thead>
            <tbody>
            @forelse ($history as $h)
                @php $fid = $h->source === 'fidelio'; $counted = ! in_array($h->status, ['cancelled', 'no_show'], true); @endphp
                <tr data-history-source="{{ $h->source }}" @if ($fid) data-history-legacy="{{ $h->legacy_id }}" @endif @class(['text-muted' => ! $counted])>
                    <td>@if ($fid)@if ($editProfile && $h->has_raw)<a class="text-brand-600 hover:underline" href="{{ route('profiles.fidelio-stay', [$profile, $h->legacy_id]) }}" title="{{ __('pms.prof.legacy_stay_open') }}">{{ $h->confirmation_number }}</a>@else{{ $h->confirmation_number }}@endif
                        <span class="ml-1 rounded border border-line px-1 text-[10px] uppercase text-muted" title="{{ __('pms.prof.legacy_stay_hint') }}">{{ __('pms.prof.legacy_stay_source') }}</span>
                        @if ($viewFolio && $h->has_folio)<a class="ml-1 text-[11px] text-brand-600 hover:underline" href="{{ route('profiles.fidelio-stay-folio', [$profile, $h->legacy_id]) }}" data-history-folio="{{ $h->legacy_id }}">{{ __('pms.prof.legacy_folio_open') }}</a>@endif
                        @elseif ($editRes)<a class="text-brand-600 hover:underline" href="{{ route('reservations.edit', $h->id) }}">{{ $h->confirmation_number }}</a>@else{{ $h->confirmation_number }}@endif</td>
                    @if ($profile->type !== 'individual')<td>{{ $h->display_name }}</td>@endif
                    <td>{{ \Illuminate\Support\Carbon::parse($h->arrival_date)->format('d.m.Y') }}</td><td>{{ \Illuminate\Support\Carbon::parse($h->departure_date)->format('d.m.Y') }}</td>
                    <td class="text-right">{{ $counted ? $h->nights : '—' }}</td><td>{{ $h->room }}@if ((int) $h->rooms > 1) <span class="text-muted text-[11px]" data-history-rooms>{{ __('pms.prof.legacy_stay_rooms', ['n' => $h->rooms]) }}</span>@endif</td><td>{{ $h->rate_code }}</td>
                    @if ($fid)
                        <td class="text-right tabular-nums" data-room-revenue="legacy" title="{{ __('pms.prof.legacy_stay_amount') }}">@if ($counted){{ $money($h->room_revenue) }} {{ $h->currency_code }}@else—@endif</td>
                    @else
                        <td @class(['text-right tabular-nums', 'text-muted italic' => ! $h->revenue_posted]) data-room-revenue="{{ $h->revenue_posted ? 'posted' : 'planned' }}" title="{{ __($h->revenue_posted ? 'pms.prof.revenue_posted' : 'pms.prof.revenue_planned') }}">{{ $money($h->room_revenue) }}</td>
                    @endif
                    <td>{{ __('pms.res.statuses.'.$h->status) }}</td></tr>
                @if (! $fid && $h->extras)
                    {{-- Konaklamanın trace / istekleri, özel istekleri, notları (misafir yeniden geldiğinde görülsün) --}}
                    <tr data-history-extras="{{ $h->id }}"><td colspan="9" class="text-[12px] whitespace-normal">
                        @foreach (['traces', 'requests', 'notes'] as $kind)@if ($h->extras[$kind])<div><span class="text-muted">{{ __('pms.prof.history_'.$kind) }}:</span> {{ implode(' · ', $h->extras[$kind]) }}</div>@endif @endforeach
                    </td></tr>
                @endif
            @empty
                <tr><td colspan="9" class="text-muted">{{ __('pms.prof.no_history') }}</td></tr>
            @endforelse
            </tbody></table>
        @if ($history->hasPages())
            <div class="mt-1 flex items-center gap-3 text-[12px]" data-history-pager>
                @if ($history->previousPageUrl())<a class="text-brand-600 hover:underline" href="{{ $history->previousPageUrl() }}" data-detail-link>‹ {{ __('pms.prof.history_prev') }}</a>@endif
                <span class="text-muted">{{ __('pms.prof.history_page', ['page' => $history->currentPage(), 'pages' => $history->lastPage()]) }}</span>
                @if ($history->nextPageUrl())<a class="text-brand-600 hover:underline" href="{{ $history->nextPageUrl() }}" data-detail-link>{{ __('pms.prof.history_next') }} ›</a>@endif
            </div>
        @endif
    </div>
</div>
