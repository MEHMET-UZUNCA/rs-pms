@extends('layouts.app')
@section('title', __('pms.pbx.title'))
@section('content')
{{-- Ayarlar → Arayüzler: santral (LG-Ericsson iPECS eMG800) ve Playroom IPTV — FIAS, her biri ayrı servis (docs/16-arayuzler.md) --}}
@php
    $v = fn (string $f, $d = null) => old($f, $i->{$f} ?? $d);
    $ips = implode(', ', json_decode((string) ($i->allowed_ips ?? ''), true) ?: []);
    $kind = $i->kind ?? 'pbx';
    $own = $rights[\App\Http\Controllers\Setup\PbxController::RIGHT_KIND[$kind] ?? 'cos'] ?? collect();
    $roomKinds = \App\Http\Controllers\Setup\PbxController::ROOM_KINDS[$kind] ?? [];
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.pbx.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.pbx.subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-4">
            @if ($errors->any())<div class="flash flash-error" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif

            <div class="flex items-end gap-0.5 border-b border-line" role="tablist">
                @foreach ($all as $x)
                    <a href="{{ route('setup.pbx', ['i' => $x->id]) }}" role="tab" aria-selected="{{ $i && $i->id === $x->id ? 'true' : 'false' }}" data-interface-tab="{{ $x->kind }}"
                       @class(['px-3 h-8 -mb-px inline-flex items-center gap-2 border rounded-t text-[13px]', 'bg-surface border-line border-b-surface font-semibold' => $i && $i->id === $x->id, 'border-transparent text-muted' => ! $i || $i->id !== $x->id])>
                        {{ $x->name }} <span @class(['inline-block w-2 h-2 rounded-full', 'bg-ok' => $x->is_active && $x->link_status === 'up', 'bg-danger' => $x->is_active && $x->link_status !== 'up', 'bg-line' => ! $x->is_active])></span></a>
                @endforeach
            </div>

            @if (! $i)
                <p class="text-muted">{{ __('pms.pbx.not_set') }}</p>
            @else
            <div class="flex flex-wrap items-center gap-3 text-[13px]" data-pbx-status>
                <span @class(['rounded px-2 py-0.5 font-semibold', 'bg-ok/15 text-ok' => $i->is_active && $i->link_status === 'up', 'bg-danger/10 text-danger' => $i->is_active && $i->link_status !== 'up', 'bg-panel text-muted' => ! $i->is_active])>
                    {{ ! $i->is_active ? __('pms.pbx.inactive') : ($i->link_status === 'up' ? __('pms.pbx.link_up') : __('pms.pbx.link_down')) }}</span>
                <span class="text-muted">{{ __('pms.pbx.last_seen') }}: {{ $i->last_seen_at ? \Illuminate\Support\Carbon::parse($i->last_seen_at)->format('d.m.Y H:i:s') : '—' }}</span>
                <span class="text-muted">{{ __('pms.pbx.pending', ['count' => $pending]) }}</span>
                @if ($i->is_active)
                    <form method="POST" action="{{ route('setup.pbx.resync', $i->id) }}" class="ml-auto">@csrf<button class="btn">{{ __('pms.pbx.resync') }}</button></form>
                @endif
            </div>

            @php $cron = '* * * * * cd '.base_path().' && flock -n '.dirname(base_path()).'/.'.$kind.'.lock php artisan pms:interface-listen --kind='.$kind.' >> storage/logs/'.$kind.'.log 2>&1'; @endphp
            <div class="max-w-6xl rounded border border-line bg-surface p-2 text-[12px]" data-cron-line>
                <div class="text-muted mb-1">{{ __('pms.pbx.cron_hint') }}</div>
                <div class="flex gap-2 items-center"><code class="flex-1 font-mono break-all select-all">{{ $cron }}</code>
                    <button type="button" class="btn !h-7" onclick="navigator.clipboard?.writeText(this.previousElementSibling.textContent); this.textContent = @js(__('pms.pbx.copied'))">{{ __('pms.pbx.copy') }}</button></div>
            </div>

            <div class="grid gap-4 xl:grid-cols-2 max-w-6xl">
                <form method="POST" action="{{ route('setup.pbx.update', $i->id) }}" class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start">
                    @csrf
                    <div class="col-span-2"><label class="field-label" for="name">{{ __('pms.pbx.name') }}</label>
                        <input id="name" name="name" value="{{ $v('name') }}" maxlength="100" class="input" required></div>
                    <div><label class="field-label" for="mode">{{ __('pms.pbx.mode') }}</label>
                        <select id="mode" name="mode" class="input">@foreach (\App\Http\Controllers\Setup\PbxController::MODES as $m)<option value="{{ $m }}" @selected($v('mode') === $m)>{{ __('pms.pbx.modes.'.$m) }}</option>@endforeach</select></div>
                    <div class="grid grid-cols-[1fr_6rem] gap-2">
                        <div><label class="field-label" for="host">{{ __('pms.pbx.host') }}</label><input id="host" name="host" value="{{ $v('host') }}" maxlength="100" class="input" required></div>
                        <div><label class="field-label" for="port">{{ __('pms.pbx.port') }}</label><input id="port" name="port" value="{{ $v('port') }}" inputmode="numeric" class="input" required></div>
                    </div>
                    <p class="col-span-2 text-[12px] text-muted -mt-1">{{ __('pms.pbx.mode_hint') }}</p>
                    <div class="col-span-2"><label class="field-label" for="allowed_ips">{{ __('pms.pbx.allowed_ips') }}</label>
                        <input id="allowed_ips" name="allowed_ips" value="{{ old('allowed_ips', $ips) }}" class="input"></div>
                    @foreach (['transaction_code_id' => $kind === 'tv' ? 'tv_code' : 'call_code', 'minibar_transaction_code_id' => 'minibar_code'] as $f => $label)
                        @continue($kind === 'tv' && $f === 'minibar_transaction_code_id')
                        <div><label class="field-label" for="{{ $f }}">{{ __('pms.pbx.'.$label) }}</label>
                            <select id="{{ $f }}" name="{{ $f }}" class="input"><option value="">{{ __('pms.common.none') }}</option>
                                @foreach ($codes as $c)<option value="{{ $c->id }}" @selected((int) $v($f) === (int) $c->id)>{{ $c->code }} {{ $c->name }}</option>@endforeach</select></div>
                    @endforeach
                    @foreach (['checkin_right', 'checkout_right'] as $f)
                        <div><label class="field-label" for="{{ $f }}">{{ __('pms.pbx.'.$f) }}</label>
                            <select id="{{ $f }}" name="{{ $f }}" class="input"><option value="">{{ __('pms.common.none') }}</option>
                                @foreach ($own as $r)<option value="{{ $r->code }}" @selected($v($f) === $r->code)>{{ $r->code }} {{ $r->name }}</option>@endforeach</select></div>
                    @endforeach
                    <label class="flex items-center gap-2"><input type="checkbox" name="send_names" value="1" @checked($v('send_names'))> {{ __('pms.pbx.send_names') }}</label>
                    @if ($kind === 'pbx')
                        <label class="flex items-center gap-2"><input type="checkbox" name="room_status_from_phone" value="1" @checked($v('room_status_from_phone'))> {{ __('pms.pbx.room_status_from_phone') }}</label>
                    @endif
                    <label class="flex items-center gap-2"><input type="checkbox" name="is_active" value="1" @checked($v('is_active'))> {{ __('pms.pbx.active') }}</label>
                    <div class="col-span-2 flex items-center gap-3"><button class="btn btn-primary">{{ __('pms.common.save') }}</button>
                        <a href="{{ route('setup.codes', 'pbx_rights') }}" class="text-[13px] text-brand-600 underline">{{ __('pms.pbx.rights_link') }}</a></div>
                </form>

                @if ($i->is_active)
                    <form method="POST" action="{{ route('setup.pbx.room', $i->id) }}" class="win !min-h-fit p-3 grid grid-cols-[6rem_1fr_1fr_auto] gap-2 items-end content-start" data-pbx-room>
                        @csrf
                        <div class="col-span-4 font-semibold text-[13px]">{{ __('pms.pbx.room_title') }}</div>
                        <div><label class="field-label" for="pbx-room">{{ __('pms.pbx.room') }}</label><input id="pbx-room" name="room" class="input" required></div>
                        <div><label class="field-label" for="pbx-kind">{{ __('pms.pbx.kind') }}</label>
                            <select id="pbx-kind" name="kind" class="input">@foreach ($roomKinds as $k)<option value="{{ $k }}">{{ __('pms.codes.values.'.$k) }}</option>@endforeach</select></div>
                        <div><label class="field-label" for="pbx-code">{{ __('pms.pbx.right') }}</label>
                            <select id="pbx-code" name="code" class="input">
                                @foreach ($roomKinds as $k)<optgroup label="{{ __('pms.codes.values.'.$k) }}">@foreach ($rights[$k] ?? [] as $r)<option value="{{ $r->code }}">{{ $r->code }} {{ $r->name }}</option>@endforeach</optgroup>@endforeach
                            </select></div>
                        <button class="btn">{{ __('pms.pbx.send') }}</button>
                    </form>
                @endif
            </div>

            <div class="grid gap-4 xl:grid-cols-2 max-w-6xl">
                <section class="win !min-h-fit">
                    <div class="px-3 py-2 font-semibold text-[13px] border-b border-line">{{ __('pms.pbx.messages') }}</div>
                    <table class="grid-table text-[12px]"><thead><tr><th>{{ __('pms.pbx.time') }}</th><th></th><th>{{ __('pms.pbx.record') }}</th><th>{{ __('pms.pbx.state') }}</th></tr></thead><tbody>
                        @forelse ($messages as $m)
                            <tr><td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($m->created_at)->format('d.m H:i:s') }}</td><td>{{ $m->direction === 'in' ? '←' : '→' }}</td>
                                <td class="font-mono break-all">{{ $m->payload }}</td><td>{{ __('pms.pbx.states.'.$m->status) }}</td></tr>
                        @empty<tr><td colspan="4" class="text-muted">{{ __('pms.pbx.none') }}</td></tr>@endforelse
                    </tbody></table>
                </section>
                <section class="win !min-h-fit">
                    <div class="px-3 py-2 font-semibold text-[13px] border-b border-line">{{ __('pms.pbx.calls') }}</div>
                    <table class="grid-table text-[12px]"><thead><tr><th>{{ __('pms.pbx.time') }}</th><th>{{ __('pms.pbx.room') }}</th><th>{{ __('pms.pbx.dialed') }}</th><th class="text-right">{{ __('pms.pbx.amount') }}</th><th>{{ __('pms.pbx.state') }}</th></tr></thead><tbody>
                        @forelse ($calls as $c)
                            <tr><td class="whitespace-nowrap">{{ $c->call_at ? \Illuminate\Support\Carbon::parse($c->call_at)->format('d.m H:i') : '' }}</td><td>{{ $c->room_number }}</td><td>{{ $c->dialed }}</td>
                                <td class="text-right tabular-nums">{{ number_format((float) $c->amount, 2, ',', '.') }}</td>
                                <td>{{ $c->status === 'posted' ? __('pms.pbx.posted') : __('pms.pbx.rejected').' ('.$c->reject_reason.')' }}</td></tr>
                        @empty<tr><td colspan="5" class="text-muted">{{ __('pms.pbx.none') }}</td></tr>@endforelse
                    </tbody></table>
                </section>
            </div>
            @endif
        </div>
    </div>
</div>
@endsection
