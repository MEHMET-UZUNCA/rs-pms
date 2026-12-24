@extends('layouts.app')
@section('title', __('pms.audit.title'))
@php
    $money = fn ($v) => number_format((float) $v, 2, ',', '.');
    $blocking = collect($checks)->filter(fn ($c) => $c['severity'] === 'block' && $c['items']->isNotEmpty());
    $canOverride = Gate::allows('permission', 'night_audit.override');
    $stepIcon = ['done' => '✓', 'running' => '…', 'failed' => '✕', 'pending' => '○'];
@endphp
@section('content')
<form method="POST" action="{{ route('night-audit.run') }}" class="win flex-1" data-confirm="{{ __('pms.audit.run_confirm', ['date' => $businessDate->format('d.m.Y')]) }}">
    @csrf
    <input type="hidden" name="business_date" value="{{ $auditDate->toDateString() }}">
    <div class="win-title"><span>{{ __('pms.audit.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ __('pms.audit.closing', ['date' => $businessDate->format('d.m.Y')]) }}</span></div>

    <div class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-3">
      <div class="grid gap-3 xl:grid-cols-[2fr_1fr] items-start shrink-0">
        <section class="win !min-h-fit p-3 flex flex-col gap-3">
            <b>{{ __('pms.audit.checks') }}</b>
            @foreach ($checks as $code => $check)
                @php $count = $check['items']->count(); $block = $check['severity'] === 'block' && $count > 0; @endphp
                <div @class(['rounded border p-2.5', 'border-danger/40 bg-danger/5' => $block, 'border-amber-300 bg-amber-50' => ! $block && $count, 'border-line' => ! $count]) data-check="{{ $code }}">
                    <div class="flex items-center gap-2">
                        <span @class(['text-[11px] px-1.5 rounded', 'bg-danger text-white' => $check['severity'] === 'block', 'bg-amber-500 text-white' => $check['severity'] === 'warn'])>{{ __('pms.audit.severity.'.$check['severity']) }}</span>
                        <b>{{ __('pms.audit.check.'.$code) }}</b>
                        <span class="ml-auto text-muted">{{ $count ? __('pms.audit.items', ['count' => $count]) : __('pms.audit.none') }}</span>
                    </div>
                    @if (($check['skipped'] ?? 0) > 0)<p class="mt-1 text-[12px] text-muted" data-unposted-skipped="{{ $check['skipped'] }}">{{ __('pms.audit.unposted_skipped', ['count' => $check['skipped']]) }}</p>@endif
                    @if ($count && in_array($code, ['due_out_accounts', 'expected_accounts'], true))
                        <table class="grid-table mt-2"><tbody>
                            @foreach ($check['items'] as $fa)
                                <tr><td class="w-24 font-semibold">{{ $fa->folio_number }}</td><td>{{ $fa->name }}</td>
                                    <td class="text-muted">{{ $fa->valid_from?->format('d.m') }}–{{ $fa->valid_until?->format('d.m') }}</td>
                                    <td class="text-right"><x-route-link class="text-brand-600 hover:underline" :href="route('billing.account', $fa)" data-audit-folio-link>{{ __('pms.res.folio') }}</x-route-link></td></tr>
                            @endforeach
                        </tbody></table>
                    @elseif ($count && $code === 'imbalance_accounts')
                        <table class="grid-table mt-2"><tbody>
                            @foreach ($check['items'] as $f)
                                <tr><td class="w-24 font-semibold">{{ $f->folio_number }}</td><td>{{ $f->reservation?->profile?->display_name ?? $f->name }}</td><td class="text-muted">{{ $f->reservation?->confirmation_number }}</td>
                                    <td class="text-right tabular-nums">{{ number_format((float) $f->balance, 2, ',', '.') }}</td>
                                    <td class="text-right"><x-route-link class="text-brand-600 hover:underline" :href="$f->reservation_id ? route('billing.reservation', [$f->reservation_id, 'window' => $f->window]) : route('billing.account', $f)" data-audit-folio-link>{{ __('pms.res.folio') }}</x-route-link></td></tr>
                            @endforeach
                        </tbody></table>
                    @elseif ($count && $code !== 'open_cashier_shifts')
                        <table class="grid-table mt-2"><tbody>
                            @foreach ($check['items'] as $r)
                                <tr><td class="w-14 font-semibold">{{ $r->room?->number }}</td><td>{{ $r->profile?->display_name }}</td>
                                    @php $past = in_array($code, ['arrivals_pending', 'no_show_balance'], true) && $r->arrival_date->lt($auditDate); @endphp
                                    <td class="text-muted" @if ($past) data-past-arrival @endif>{{ $r->arrival_date->format($past ? 'd.m.Y' : 'd.m') }}–{{ $r->departure_date->format($past ? 'd.m.Y' : 'd.m') }}@if ($past) <span class="px-1.5 rounded bg-danger text-white text-[11px]">{{ __('pms.audit.past_arrival') }}</span>@endif</td>
                                    @if ($code === 'unposted_nights')<td class="font-semibold" data-unposted>{{ implode('; ', \App\Domain\NightAudit\Services\NightAuditService::unpostedText($r, app(\App\Domain\Core\Models\Property::class)->base_currency)) }}</td>@endif
                                    <td class="text-muted">{{ $r->confirmation_number }}</td>
                                    <td class="text-right"><x-route-link class="text-brand-600 hover:underline" :href="route('billing.reservation', $r)" data-audit-folio-link>{{ __('pms.res.folio') }}</x-route-link></td></tr>
                            @endforeach
                        </tbody></table>
                    @endif
                    @if ($block && $canOverride)
                        <label class="block mt-2"><span class="field-label">{{ __('pms.audit.override') }}</span>
                            <input name="override[{{ $code }}]" class="input" maxlength="200" placeholder="{{ __($code === 'departures_pending' ? 'pms.audit.override_hint_departures' : 'pms.audit.override_hint') }}"></label>
                    @endif
                </div>
            @endforeach
        </section>

        <section class="win !min-h-fit p-3 flex flex-col gap-2">
            <b>{{ __('pms.audit.steps') }}</b>
            <ol class="flex flex-col gap-1.5">
                @foreach (\App\Domain\NightAudit\Services\NightAuditService::STEPS as $i => $step)
                    @php $s = $steps->get($step); $status = $s->status ?? 'pending'; @endphp
                    <li class="flex items-center gap-2" data-step="{{ $step }}" data-status="{{ $status }}">
                        <span @class(['w-6 h-6 rounded-full grid place-items-center text-[12px] font-semibold', 'bg-ok text-white' => $status === 'done',
                            'bg-danger text-white' => $status === 'failed', 'bg-brand-500 text-white' => $status === 'running', 'bg-surface border border-line text-muted' => $status === 'pending'])>{{ $status === 'pending' ? $i + 1 : $stepIcon[$status] }}</span>
                        <span>{{ __('pms.audit.step.'.$step) }}</span>
                        <span class="ml-auto text-[12px] text-muted">{{ __('pms.audit.step_status.'.$status) }}</span>
                    </li>
                    @if ($s?->error && $s->status !== 'done')<li class="text-[12px] text-danger ml-8">{{ $step === 'checks' ? collect(explode(', ', $s->error))->map(fn ($c) => \Illuminate\Support\Facades\Lang::has('pms.audit.check.'.$c) ? __('pms.audit.check.'.$c) : $c)->implode(', ') : $s->error }}</li>@endif
                    @php $skipped = $s?->result ? (json_decode($s->result, true)['services_skipped'] ?? []) : []; @endphp
                    @php $waitlist = $s?->result ? (json_decode($s->result, true)['waitlist_cancelled'] ?? []) : []; @endphp
                    @php $dueOuts = $s?->result ? (json_decode($s->result, true)['due_outs_extended'] ?? []) : []; @endphp
                    @if ($dueOuts)<li class="text-[12px] text-muted ml-8" data-due-outs-extended>{{ __('pms.audit.due_outs_extended', ['list' => implode(', ', $dueOuts)]) }}</li>@endif
                    @if ($waitlist)<li class="text-[12px] text-muted ml-8" data-waitlist-cancelled>{{ __('pms.audit.waitlist_cancelled', ['count' => count($waitlist), 'list' => implode(', ', $waitlist)]) }}</li>@endif
                    @if ($skipped)<li class="text-[12px] text-warning ml-8" data-skipped>{{ __('pms.audit.services_skipped', ['count' => count($skipped)]) }}<ul class="list-disc ml-4">@foreach ($skipped as $line)<li>{{ $line }}</li>@endforeach</ul></li>@endif
                @endforeach
            </ol>
            @if ($interrupted)
                {{-- HATA-128: iş günü ilerledikten sonra kesilen kapanış; çalıştır / devral o günün kalan adımlarını sürdürür, yeni günü kapatmaz --}}
                <p class="rounded border border-danger/40 bg-danger/5 text-[13px] px-3 py-2 mt-2" role="alert" data-audit-interrupted="{{ \Illuminate\Support\Carbon::parse($interrupted->business_date)->toDateString() }}">{{ __('pms.audit.interrupted', ['date' => \Illuminate\Support\Carbon::parse($interrupted->business_date)->format('d.m.Y'), 'next' => $businessDate->format('d.m.Y'), 'step' => __('pms.audit.step.'.($interrupted->current_step ?: 'advance_date'))]) }}</p>
            @endif
            @if ($blocked)
                <p class="rounded bg-amber-50 text-amber-800 text-[13px] px-3 py-2 mt-2" role="status" data-audit-blocked>{{ $blocked }}</p>
            @endif
            @unless ($canClose)
                <p class="rounded bg-amber-50 text-amber-800 text-[13px] px-3 py-2 mt-2" role="status" data-audit-future>{{ __('pms.err.audit_future', ['date' => $businessDate->format('d.m.Y'), 'today' => \Illuminate\Support\Carbon::parse($today)->format('d.m.Y')]) }}</p>
            @endunless
            @can('permission', 'night_audit.run')
                <button class="btn btn-primary justify-center mt-2" data-hotkey="f10" @disabled($blocked || ! $canClose || ($blocking->isNotEmpty() && ! $canOverride))>
                    {{ $current && in_array($current->status, ['held', 'failed'], true) ? __('pms.audit.continue') : __('pms.audit.run') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span>
                </button>
                @if ($stale)
                    <div class="rounded border border-danger/40 bg-danger/5 text-[13px] px-3 py-2 mt-2 flex flex-col gap-1.5" data-audit-stale="{{ $stale }}">
                        <span>{{ __($interrupted || \App\Support\GlobalSettings::value(app(\App\Domain\Core\Models\Property::class)->id, 'night_audit', 'stale_allows_postings') ? 'pms.audit.stale' : 'pms.audit.stale_locked', ['why' => __('pms.err.audit_stale_why.'.$stale, ['min' => \App\Support\GlobalSettings::value(app(\App\Domain\Core\Models\Property::class)->id, 'night_audit', 'stale_minutes')])]) }}</span>
                        @if ($canOverride)
                            <input name="takeover" class="input" maxlength="200" placeholder="{{ __('pms.audit.takeover_reason') }}" aria-label="{{ __('pms.audit.takeover_reason') }}">
                            <button class="btn justify-center" name="do_takeover" value="1" data-takeover>{{ __('pms.audit.takeover') }}</button>
                        @else
                            <span class="text-muted">{{ __('pms.audit.takeover_needs_override') }}</span>
                        @endif
                    </div>
                @endif
            @endcan

            <div class="border-t border-line mt-2 pt-2 flex flex-col gap-1.5" data-answers>
                <b>{{ __('pms.audit.answers') }}</b>
                @foreach ($answers as $code => $answer)
                    <label class="flex items-center gap-2 text-[12px]">
                        <span class="flex-1">{{ __('pms.audit.check.'.$code) }}</span>
                        @if (in_array($code, \App\Domain\NightAudit\Support\NightAuditAnswers::FIXED, true) || ! $canOverride)
                            <span class="shrink-0 text-right font-semibold" style="width: 9rem" title="{{ $code === 'unposted_nights' ? __('pms.audit.answer_report') : ($code === 'departures_pending' ? __('pms.audit.answer_due_outs') : (in_array($code, \App\Domain\NightAudit\Support\NightAuditAnswers::FIXED, true) ? __('pms.audit.answer_fixed') : '')) }}">{{ __('pms.audit.answer.'.$answer) }}</span>
                        @else
                            <select name="answer[{{ $code }}]" form="na-answers" class="input shrink-0" style="width: 9rem">
                                @foreach (\App\Domain\NightAudit\Support\NightAuditAnswers::ANSWERS as $option)
                                    <option value="{{ $option }}" @selected($option === $answer)>{{ __('pms.audit.answer.'.$option) }}</option>
                                @endforeach
                            </select>
                        @endif
                    </label>
                @endforeach
                @if ($canOverride)
                    <button class="btn justify-center" form="na-answers">{{ __('pms.audit.save_answers') }}</button>
                @endif
            </div>
        </section>
      </div>

        @php $flashSkipped = (array) session('audit_skipped', []); $lastSkipped = \App\Http\Controllers\Miscellaneous\NightAuditController::skipped($lastSteps); @endphp
        @if ($flashSkipped)
            {{-- HATA-79: kapanış bitti ama bazı hizmet ücretleri yazılamadı --}}
            <section class="win !min-h-fit p-3 shrink-0 border-amber-300 bg-amber-50" role="alert" data-audit-skipped>
                <b class="text-amber-800">{{ __('pms.audit.services_skipped', ['count' => count($flashSkipped)]) }}</b>
                <ul class="list-disc ml-5 text-[13px] mt-1">@foreach ($flashSkipped as $line)<li>{{ $line }}</li>@endforeach</ul>
            </section>
        @endif
        @if ($picked === false)
            <p class="rounded bg-amber-50 text-amber-800 text-[13px] px-3 py-2 shrink-0" role="status" data-pick-missing>{{ __('pms.audit.pick_missing', ['date' => $pickedInput]) }}</p>
        @endif
        @if ($last && ($picked || ! ($current && $current->id === $last->id)) && ($lastSteps->isNotEmpty() || $picked))
            {{-- HATA-79: son tamamlanan kapanışın adımları ve uyarıları (iş günü ilerledikten sonra da); A6: tarih seçilince o kapanışınki --}}
            <section class="win !min-h-fit p-3 shrink-0" data-last-run="{{ $last->id }}" @if ($picked) data-picked-run="{{ \Illuminate\Support\Carbon::parse($last->business_date)->toDateString() }}" @endif>
                <b>{{ __($picked ? 'pms.audit.run_steps' : 'pms.audit.last_run_steps', ['date' => \Illuminate\Support\Carbon::parse($last->business_date)->format('d.m.Y')]) }}</b>
                @if ($picked)<span class="ml-2 text-[12px] text-muted">{{ __('pms.audit.run_status.'.$last->status) }} · {{ $last->username }}</span>@endif
                <ol class="flex flex-wrap gap-x-4 gap-y-1 mt-1 text-[13px]">
                    @foreach ($lastSteps as $s)
                        <li data-last-step="{{ $s->code }}" data-status="{{ $s->status }}">{{ $stepIcon[$s->status] ?? '○' }} {{ \Illuminate\Support\Facades\Lang::has('pms.audit.step.'.$s->code) ? __('pms.audit.step.'.$s->code) : $s->code }}</li>
                    @endforeach
                </ol>
                @php $lastDueOuts = (array) (json_decode((string) $lastSteps->firstWhere('code', 'checks')?->result, true)['due_outs_extended'] ?? []); @endphp
                @if ($lastDueOuts)
                    {{-- SORU-31: amir onayıyla / ayarla bir gece uzatılanlar --}}
                    <div class="text-[12px] mt-2" data-last-due-outs-extended>{{ __('pms.audit.due_outs_extended', ['list' => implode(', ', $lastDueOuts)]) }}</div>
                @endif
                @if ($lastSkipped)
                    <div class="text-[12px] text-amber-800 mt-2" data-last-skipped>{{ __('pms.audit.services_skipped', ['count' => count($lastSkipped)]) }}
                        <ul class="list-disc ml-5">@foreach ($lastSkipped as $line)<li>{{ $line }}</li>@endforeach</ul></div>
                @endif
                {{-- tamamlanan adımda önceki (durdurulmuş) denemenin hatası gösterilmez --}}
                @php $lastErrors = $lastSteps->filter(fn ($s) => $s->error && $s->status !== 'done'); @endphp
                @if ($lastErrors->isNotEmpty())
                    <ul class="text-[12px] text-danger mt-2" data-last-errors>@foreach ($lastErrors as $s)<li>{{ \Illuminate\Support\Facades\Lang::has('pms.audit.step.'.$s->code) ? __('pms.audit.step.'.$s->code) : $s->code }}: {{ $s->code === 'checks' ? collect(explode(', ', $s->error))->map(fn ($c) => \Illuminate\Support\Facades\Lang::has('pms.audit.check.'.$c) ? __('pms.audit.check.'.$c) : $c)->implode(', ') : $s->error }}</li>@endforeach</ul>
                @endif
                @if ($lastChecks->isNotEmpty())
                    {{-- A6: o kapanıştaki kontrol uyarıları ve amir onayıyla geçilenler --}}
                    <div class="mt-2 text-[12px] text-muted">{{ __('pms.audit.warnings') }}</div>
                    <table class="grid-table mt-1 text-[12px]" data-last-checks><tbody>
                        @foreach ($lastChecks as $c)
                            @php $items = (array) json_decode((string) $c->items, true); @endphp
                            <tr data-last-check="{{ $c->code }}"><td class="w-16">{{ __('pms.audit.severity.'.$c->severity) }}</td>
                                <td>{{ \Illuminate\Support\Facades\Lang::has('pms.audit.check.'.$c->code) ? __('pms.audit.check.'.$c->code) : $c->code }}</td>
                                <td class="text-right">{{ __('pms.audit.items', ['count' => $c->items_count]) }}</td>
                                <td class="text-muted">{{ implode(', ', array_slice($items, 0, 20)) }}{{ count($items) > 20 ? ' …' : '' }}</td>
                                <td>@if ($c->acknowledged_reason){{ __('pms.audit.acknowledged') }}: {{ $c->acknowledged_reason }}@endif</td></tr>
                        @endforeach
                    </tbody></table>
                @endif
            </section>
        @endif
        @if ($last && $stats)
            <section class="win !min-h-fit p-3 shrink-0">
                <b>{{ __($picked ? 'pms.audit.closed_day' : 'pms.audit.last', ['date' => \Illuminate\Support\Carbon::parse($last->business_date)->format('d.m.Y')]) }}</b>
                <div class="grid grid-cols-2 md:grid-cols-4 xl:grid-cols-8 gap-3 mt-2">
                    @foreach ([['occupancy', number_format((float) $stats->occupancy_pct, 1, ',', '.').' %'], ['rooms_sold', $stats->rooms_sold.' / '.$stats->rooms_available],
                        ['adr', $money($stats->adr)], ['revpar', $money($stats->revpar)], ['room_revenue', $money($stats->room_revenue)], ['total_revenue', $money($stats->total_revenue)],
                        ['arrivals', $stats->arrivals.' / '.$stats->departures], ['no_shows', $stats->no_shows]] as [$label, $value])
                        <div class="rounded border border-line p-2"><div class="text-[12px] text-muted">{{ __('pms.audit.'.$label) }}@if ($label === 'arrivals') / {{ __('pms.audit.departures') }}@endif</div><div class="text-[16px] font-semibold tabular-nums" data-stat="{{ $label }}">{{ $value }}</div></div>
                    @endforeach
                </div>
                @if ($revenue->isNotEmpty())
                    <div class="mt-3 text-[12px] text-muted">{{ __('pms.audit.revenue_by_code') }}</div>
                    <table class="grid-table mt-1">
                        <thead><tr><th>{{ __('pms.common.code') }}</th><th>{{ __('pms.common.description') }}</th><th class="text-right">{{ __('pms.audit.postings') }}</th><th class="text-right">{{ __('pms.audit.net') }}</th><th class="text-right">{{ __('pms.audit.tax') }}</th><th class="text-right">{{ __('pms.audit.gross') }}</th></tr></thead>
                        <tbody>
                        @foreach ($revenue as $row)
                            <tr><td class="font-semibold">{{ $row->code }}</td><td>{{ $row->name }}</td><td class="text-right">{{ $row->postings }}</td>
                                <td class="text-right tabular-nums">{{ $money($row->net) }}</td><td class="text-right tabular-nums">{{ $money($row->tax) }}</td><td class="text-right tabular-nums">{{ $money($row->gross) }}</td></tr>
                        @endforeach
                        <tr class="font-semibold"><td colspan="3"></td><td class="text-right tabular-nums">{{ $money($revenue->sum('net')) }}</td><td class="text-right tabular-nums">{{ $money($revenue->sum('tax')) }}</td><td class="text-right tabular-nums">{{ $money($revenue->sum('gross')) }}</td></tr>
                        </tbody>
                    </table>
                @endif
            </section>
        @endif

        <section class="win !min-h-fit p-3 shrink-0">
            <div class="flex items-end gap-2 flex-wrap">
                <b class="mr-auto">{{ __('pms.audit.history') }}</b>
                {{-- A6: önceki kapanışı tarihle aç --}}
                <label class="flex flex-col"><span class="field-label">{{ __('pms.audit.pick_date') }}</span>
                    <input name="date" form="na-pick" value="{{ $pickedInput }}" list="na-run-dates" class="input w-32" placeholder="{{ __('pms.reports.archive_hint') }}" autocomplete="off" data-pick-date></label>
                <datalist id="na-run-dates">@foreach ($runDates as $d)<option value="{{ \Illuminate\Support\Carbon::parse($d)->format('d.m.Y') }}"></option>@endforeach</datalist>
                <button class="btn" form="na-pick">{{ __('pms.audit.pick_show') }}</button>
                @if ($picked !== null)<a class="btn" href="{{ route('night-audit.index') }}">{{ __('pms.audit.back_to_last') }}</a>@endif
            </div>
            <table class="grid-table mt-1">
                <thead><tr><th>{{ __('pms.audit.date') }}</th><th>{{ __('pms.audit.status') }}</th><th>{{ __('pms.audit.started') }}</th><th>{{ __('pms.audit.finished') }}</th><th>{{ __('pms.audit.user') }}</th></tr></thead>
                <tbody>
                @forelse ($runs as $run)
                    <tr @class(['bg-brand-100' => $picked && $picked->id === $run->id])><td class="font-semibold"><a class="text-brand-600 hover:underline" href="{{ route('night-audit.index', ['date' => \Illuminate\Support\Carbon::parse($run->business_date)->format('d.m.Y')]) }}" data-run-link>{{ \Illuminate\Support\Carbon::parse($run->business_date)->format('d.m.Y') }}</a></td><td>{{ __('pms.audit.run_status.'.$run->status) }}</td>
                        <td>{{ $run->started_at ? \Illuminate\Support\Carbon::parse($run->started_at)->format('d.m H:i') : '' }}</td>
                        <td>{{ $run->finished_at ? \Illuminate\Support\Carbon::parse($run->finished_at)->format('d.m H:i') : '' }}</td><td>{{ $run->username }}</td></tr>
                @empty
                    <tr><td colspan="5" class="text-muted">{{ __('pms.common.no_records') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </div>

    <div class="flex items-center gap-2 px-3 py-2 border-t border-line">
        <a href="{{ route('home') }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</form>
<form id="na-pick" method="GET" action="{{ route('night-audit.index') }}" hidden></form>
@if ($canOverride)
    <form id="na-answers" method="POST" action="{{ route('night-audit.answers') }}" hidden>@csrf @method('PUT')</form>
@endif
@endsection
