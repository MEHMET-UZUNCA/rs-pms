@extends('layouts.app')
@section('title', __('pms.simphony.title'))
@section('content')
{{-- Ayarlar → Simphony (POS): kaynak doğrudan / IFC8 log klasörü / aktarıcı (docs/04-simphony.md §4.7, §4.8) --}}
@php
    $v = fn (string $f, $d = null) => old($f, $i->{$f} ?? $d);
    $ips = implode(', ', json_decode((string) ($i->allowed_ips ?? ''), true) ?: []);
    $source = $v('source', 'direct');
    $log = $i->source === 'ifc8_log';
    $seen = $log ? $i->log_last_read_at : $i->last_heartbeat_at;   // son ileti / ping (doğrudan) ya da son okuma (log klasörü)
    // Düşük t: durum dinleyicinin / okuyucunun "çalışıyorum" kaydından (Heartbeat, Arka plan servisleri ekranıyla aynı sınır); çek gelmemesi durum değildir
    [$beat, $beatAt] = \App\Support\BackgroundServices::state(['key' => 'simphony', 'needed' => (bool) $i->is_active, 'limit' => 2]);
    $alive = $i->is_active && $beat === 'running' && ! (in_array($i->source, ['ifc8_log', 'relay'], true) && $i->log_error) && ($relayHealth[0] ?? 'ok') !== 'fail';
    $quiet = $alive && (! $seen || \Illuminate\Support\Carbon::parse($seen)->lt(now()->subMinutes(2))) ? ($seen ? (int) \Illuminate\Support\Carbon::parse($seen)->diffInMinutes(now()) : null) : false;
    $relay = $i->source === 'relay';
    $cron = $relay ? \App\Domain\Pos\Simphony\RelayStatus::cron() : ($log
        ? '* * * * * cd '.base_path().' && php artisan schedule:run >> /dev/null 2>&1'
        : '* * * * * cd '.base_path().' && flock -n '.dirname(base_path()).'/.simphony.lock php artisan pms:simphony-listen >> storage/logs/simphony.log 2>&1');
    $money = fn ($n) => number_format((float) $n, 2, ',', '.');
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.simphony.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.simphony.subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-4">
            @if ($errors->any())<div class="flash flash-error" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif

            <div class="flex flex-wrap items-center gap-3 text-[13px]" data-simphony-status>
                <span @class(['rounded px-2 py-0.5 font-semibold', 'bg-ok/15 text-ok' => $alive, 'bg-danger/10 text-danger' => $i->is_active && ! $alive, 'bg-panel text-muted' => ! $i->is_active])>
                    {{ ! $i->is_active ? __('pms.simphony.inactive') : ($alive ? __('pms.simphony.running') : __('pms.simphony.stopped')) }}</span>
                <span class="text-muted">{{ __('pms.simphony.source') }}: <b>{{ __('pms.simphony.sources.'.$i->source) }}</b></span>
                <span class="text-muted">{{ $log ? __('pms.simphony.last_read') : __('pms.simphony.last_seen') }}: {{ $seen ? \Illuminate\Support\Carbon::parse($seen)->format('d.m.Y H:i:s') : '—' }}</span>
                @if ($quiet !== false)<span class="text-muted" data-simphony-quiet>{{ $quiet === null ? __('pms.simphony.no_message_yet') : __('pms.simphony.no_message_for', ['minutes' => $quiet]) }}</span>@endif
                <span class="text-muted">{{ __('pms.simphony.listener_beat') }}: {{ $beatAt ? $beatAt->format('d.m.Y H:i:s') : '—' }}</span>
                @foreach (['accepted', 'rejected'] as $st)
                    <span class="text-muted">{{ __('pms.simphony.today_'.$st, ['count' => $totals[$st]->n ?? 0, 'total' => $money($totals[$st]->total ?? 0)]) }}</span>
                @endforeach
                @if ($log && $i->is_active)
                    <form method="POST" action="{{ route('setup.simphony.read') }}" class="ml-auto">@csrf<button class="btn">{{ __('pms.simphony.read_now') }}</button></form>
                @endif
            </div>
            @if ($relayHealth)<div @class(['max-w-6xl flash', 'flash-error' => $relayHealth[0] === 'fail', 'border border-line bg-surface' => $relayHealth[0] !== 'fail']) data-relay-health="{{ $relayHealth[0] }}">
                <b>{{ __('pms.simphony.relay_states.'.$relayHealth[0]) }}</b> · {{ $relayHealth[1] }}</div>@endif
            @if (($log || $relay) && $i->log_error)<div class="flash flash-error max-w-6xl" data-log-error>{{ $i->log_error }}</div>@endif

            <div class="max-w-6xl rounded border border-line bg-surface p-2 text-[12px]" data-cron-line>
                <div class="text-muted mb-1">{{ __('pms.simphony.cron_hint_'.($relay ? 'relay' : ($log ? 'log' : 'direct'))) }}</div>
                <div class="flex gap-2 items-center"><code class="flex-1 font-mono break-all select-all">{{ $cron }}</code>
                    <button type="button" class="btn !h-7" onclick="navigator.clipboard?.writeText(this.previousElementSibling.textContent); this.textContent = @js(__('pms.pbx.copied'))">{{ __('pms.pbx.copy') }}</button></div>
            </div>

            <form method="POST" action="{{ route('setup.simphony.update') }}" class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start max-w-4xl" data-simphony-form>
                @csrf
                <div class="col-span-2"><label class="field-label" for="name">{{ __('pms.simphony.name') }}</label>
                    <input id="name" name="name" value="{{ $v('name') }}" maxlength="100" class="input" required></div>

                <fieldset class="col-span-2 grid gap-2">
                    <legend class="field-label">{{ __('pms.simphony.source') }}</legend>
                    @foreach (\App\Http\Controllers\Setup\SimphonyController::SOURCES as $s)
                        <label class="flex items-start gap-2 rounded border border-line p-2 cursor-pointer has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50/40">
                            <input type="radio" name="source" value="{{ $s }}" @checked($source === $s) class="mt-1" onchange="document.querySelectorAll('[data-source-box]').forEach(b => b.hidden = ! b.dataset.sourceBox.split(' ').includes(this.value))">
                            <span><b>{{ __('pms.simphony.sources.'.$s) }}</b><br><span class="text-[12px] text-muted">{{ __('pms.simphony.source_hints.'.$s) }}</span></span></label>
                    @endforeach
                </fieldset>

                <div class="col-span-2 grid grid-cols-2 gap-x-3 gap-y-2" data-source-box="direct relay" @if ($source === 'ifc8_log') hidden @endif>
                    <div><label class="field-label" for="listen_host">{{ __('pms.simphony.listen_host') }}</label><input id="listen_host" name="listen_host" value="{{ $v('listen_host', '0.0.0.0') }}" maxlength="100" class="input" required></div>
                    <div><label class="field-label" for="listen_port">{{ __('pms.simphony.listen_port') }}</label><input id="listen_port" name="listen_port" value="{{ $v('listen_port', 5010) }}" inputmode="numeric" class="input" required></div>
                    <div class="col-span-2"><label class="field-label" for="allowed_ips">{{ __('pms.simphony.allowed_ips') }}</label>
                        <input id="allowed_ips" name="allowed_ips" value="{{ old('allowed_ips', $ips) }}" class="input"></div>
                </div>

                <div class="col-span-2 grid grid-cols-2 gap-x-3 gap-y-2" data-source-box="relay" @if ($source !== 'relay') hidden @endif>
                    <div><label class="field-label" for="relay_host">{{ __('pms.simphony.relay_host') }}</label><input id="relay_host" name="relay_host" value="{{ $v('relay_host') }}" maxlength="45" class="input"></div>
                    <div><label class="field-label" for="relay_port">{{ __('pms.simphony.relay_port') }}</label><input id="relay_port" name="relay_port" value="{{ $v('relay_port') }}" inputmode="numeric" class="input"></div>
                    <p class="col-span-2 text-[12px] text-amber-800">{{ __('pms.simphony.relay_hint') }}</p>
                </div>

                <div class="col-span-2 grid grid-cols-2 gap-x-3 gap-y-2" data-source-box="ifc8_log" @if ($source !== 'ifc8_log') hidden @endif>
                    <div class="col-span-2"><label class="field-label" for="log_path">{{ __('pms.simphony.log_path') }}</label>
                        <input id="log_path" name="log_path" value="{{ $v('log_path') }}" maxlength="500" class="input font-mono" placeholder="/mnt/ifc8/SPH">
                        <p class="text-[12px] text-muted mt-1">{{ __('pms.simphony.log_path_hint') }}</p></div>
                    <div><label class="field-label" for="log_pattern">{{ __('pms.simphony.log_pattern') }}</label>
                        <input id="log_pattern" name="log_pattern" value="{{ $v('log_pattern', 'M87POS_SPH_IFC*.RTF') }}" maxlength="100" class="input font-mono" required></div>
                    <div class="self-end text-[12px]" data-folder-check>
                        @if ($folder)
                            @if (! $folder['ok'])<span class="text-danger">{{ __('pms.simphony.folder_missing') }}</span>
                            @else<span class="text-ok">{{ __('pms.simphony.folder_ok', ['count' => $folder['count']]) }}</span>
                                @if ($folder['latest'])<br><span class="text-muted">{{ $folder['latest']['name'] }} · {{ number_format($folder['latest']['size'] / 1024, 0, ',', '.') }} KB · {{ date('d.m.Y H:i:s', $folder['latest']['time']) }}</span>@endif
                            @endif
                        @endif
                    </div>
                </div>

                <div class="col-span-2" data-source-box="ifc8_log relay" @if ($source === 'direct') hidden @endif>
                    <label class="flex items-start gap-2"><input type="checkbox" name="log_post_to_folio" value="1" class="mt-1" @checked($v('log_post_to_folio'))>
                        <span>{{ __('pms.simphony.post_to_folio') }}<br><span class="text-[12px] text-muted">{{ __('pms.simphony.post_to_folio_hint') }}</span>
                            @if (\App\Domain\Migration\Center\MigrationSettings::for(app(\App\Domain\Core\Models\Property::class)->id)->holdsInterfaceCharges())
                                <br><span class="text-[12px] text-amber-800" data-folio-held>{{ __('pms.simphony.post_to_folio_parallel') }}</span>
                            @endif</span></label>
                </div>

                @if ($relayLive)<label class="col-span-2 flex items-start gap-2 text-danger" data-relay-cut><input type="checkbox" name="relay_cut" value="1" class="mt-1"> {{ __('pms.simphony.relay_cut') }}</label>@endif
                <label class="flex items-center gap-2"><input type="checkbox" name="is_active" value="1" @checked($v('is_active'))> {{ __('pms.simphony.active') }}</label>
                <div class="col-span-2 flex items-center gap-3"><button class="btn btn-primary">{{ __('pms.common.save') }}</button>
                    <x-route-link :href="route('setup.outlets.index')" class="text-[13px] text-brand-600 underline">{{ __('pms.simphony.outlets_link') }}</x-route-link></div>
            </form>

            <section class="win !min-h-fit max-w-6xl">
                <div class="px-3 py-2 font-semibold text-[13px] border-b border-line">{{ __('pms.simphony.recent') }}</div>
                <div class="overflow-auto"><table class="grid-table text-[12px]" data-simphony-postings><thead><tr>
                    <th>{{ __('pms.simphony.time') }}</th><th>{{ __('pms.simphony.outlet') }}</th><th>{{ __('pms.simphony.check') }}</th><th>{{ __('pms.simphony.room') }}</th>
                    <th>{{ __('pms.simphony.tender') }}</th><th class="text-right">{{ __('pms.simphony.amount') }}</th><th>{{ __('pms.simphony.state') }}</th></tr></thead><tbody>
                    @forelse ($postings as $row)
                        @php $sub = json_decode((string) $row->subtotals, true) ?: []; @endphp
                        <tr><td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($row->created_at)->format('d.m H:i:s') }}</td>
                            <td>{{ $row->outlet_name ?? 'RVC '.$row->rvc_number }}</td><td>{{ $row->check_number }}</td>
                            <td>{{ $row->room_number }}@if (! empty($sub['guest_name'])) <span class="text-muted">{{ $sub['guest_name'] }}</span>@endif</td>
                            <td>{{ $sub['tender'] ?? '' }}</td><td class="text-right tabular-nums">{{ $money($row->total_amount) }}</td>
                            <td>{{ __('pms.simphony.states.'.$row->status) }}@if ($row->reject_reason) <span class="text-muted">({{ $row->reject_reason }})</span>@endif
                                @if ($row->folio_id) · {{ __('pms.simphony.on_folio') }}@endif</td></tr>
                    @empty<tr><td colspan="7" class="text-muted">{{ __('pms.pbx.none') }}</td></tr>@endforelse
                </tbody></table></div>
            </section>
        </div>
    </div>
</div>
@endsection
