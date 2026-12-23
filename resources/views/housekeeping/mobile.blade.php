{{-- Kat hizmetleri — telefon ekranı: büyük dokunma alanları, menü yok. Oda kartına dokununca durum düğmeleri ve arıza bildirimi açılır. --}}
@php
    $canStatus = Gate::allows('permission', 'housekeeping.status');
    $canReport = Gate::allows('permission', 'front_office.requests');
    $canInspect = $canStatus && Gate::allows('permission', 'housekeeping.inspect');   // Düşük s: Inspected ayrı amir yetkisi
    $tone = fn (string $hk) => match ($hk) {
        'dirty' => 'border-l-danger bg-danger/5', 'pickup' => 'border-l-amber-500 bg-amber-50',
        'inspected' => 'border-l-brand-600 bg-brand-50', default => 'border-l-ok bg-ok/5',
    };
    $tabs = ['requests' => __('pms.hkm.tabs.requests').' ('.$requests->flatten(1)->count().')', 'dirty' => __('pms.hkm.tabs.dirty'), 'q' => __('pms.hkscreen.queue').' ('.$counts['queued'].')', 'mur' => 'MUR ('.$counts['make_up_room'].')', 'dnd' => 'DND ('.$counts['do_not_disturb'].')', 'dep' => __('pms.hkm.tabs.dep'), 'arr' => __('pms.hkm.tabs.arr'), 'ins' => __('pms.hkm.tabs.ins'), 'all' => __('pms.hkm.tabs.all')];
    if ($turndownOn) {   // Turndown (housekeeping.turndown_enabled): akşam listesi, kalan / toplam
        $tabs = ['turndown' => __('pms.turndown.tab').' ('.$turndown->whereNull('status')->count().'/'.$turndown->count().')'] + $tabs;
    }
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#14284b">
    <title>{{ __('pms.hkm.title') }} — {{ $currentProperty->name }}</title>
    @include('partials.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full bg-surface text-[15px]">
<header class="sticky top-0 z-10 bg-brand-900 text-white">
    <div class="flex items-center gap-3 px-4 h-12">
        <b class="text-[16px]">{{ __('pms.hkm.title') }}</b>
        <span class="text-brand-100 text-[13px]">{{ $businessDate->format('d.m.Y') }}</span>
        {{-- Düşük p: kullanıcı menüsü (dil, masaüstü ekranı, şifre değiştir, çıkış) — tablet kullanıcısının ana ekranı burası --}}
        <details class="relative ml-auto" data-hkm-user-menu>
            <summary class="list-none cursor-pointer select-none rounded bg-brand-700 px-3 h-8 inline-flex items-center gap-2 text-[13px]" aria-label="{{ __('pms.hkm.menu') }}">
                <span>{{ auth()->user()->name }}</span><span aria-hidden="true">☰</span></summary>
            <div class="absolute right-0 mt-1 w-56 rounded border border-line bg-white text-ink shadow-lg py-1 text-[15px]">
                <form method="POST" class="flex items-center gap-1 px-3 py-2 border-b border-line" aria-label="{{ __('pms.language') }}">
                    @csrf
                    @foreach (config('app.locales') as $code => $label)
                        <button formaction="{{ route('locale', $code) }}" title="{{ $label }}" lang="{{ $code }}" data-hkm-locale="{{ $code }}"
                            @class(['px-3 h-9 rounded uppercase', 'bg-brand-600 text-white' => app()->getLocale() === $code, 'bg-surface' => app()->getLocale() !== $code])>{{ $code }}</button>
                    @endforeach
                </form>
                @if (\App\Support\RouteAccess::allows('housekeeping.index'))<a href="{{ route('housekeeping.index') }}" class="block px-3 py-2.5 hover:bg-brand-50" data-hkm-desktop>{{ __('pms.hkm.desktop') }}</a>@endif
                <a href="{{ route('password.edit') }}" class="block px-3 py-2.5 hover:bg-brand-50" data-hkm-password>{{ __('pms.password.menu') }}</a>
                <form method="POST" action="{{ route('logout') }}" class="border-t border-line">@csrf
                    <button class="w-full text-left px-3 py-2.5 hover:bg-brand-50" data-hkm-logout>{{ __('pms.hkm.logout') }}</button></form>
            </div>
        </details>
    </div>
    <nav class="flex gap-1 overflow-x-auto px-3 pb-2" aria-label="Filters">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('housekeeping.mobile', array_filter(['f' => $key, 'floor' => $floor ?: null])) }}"
               @class(['shrink-0 rounded-full px-3 h-8 inline-flex items-center text-[14px]', 'bg-white text-brand-900 font-semibold' => $tab === $key, 'bg-brand-700 text-white' => $tab !== $key])>{{ $label }}</a>
        @endforeach
    </nav>
</header>

<main class="p-3 flex flex-col gap-2 max-w-xl md:max-w-none mx-auto">
    @if (session('status'))<p class="rounded bg-ok/10 text-ok px-3 py-2" role="status">{{ session('status') }}</p>@endif
    @if (session('error'))<p class="rounded bg-danger/10 text-danger px-3 py-2" role="alert">{{ session('error') }}</p>@endif

    <form method="GET" class="flex gap-2 items-center max-w-xl">
        <input type="hidden" name="f" value="{{ $tab }}">
        <label for="m-floor" class="text-muted text-[13px]">{{ __('pms.hkscreen.floor') }}</label>
        <select id="m-floor" name="floor" class="input h-10 flex-1" onchange="this.form.submit()">
            <option value="">{{ __('pms.hkm.all_floors') }}</option>
            @foreach ($floors as $f)<option value="{{ $f->id }}" @selected($floor === (int) $f->id)>{{ $f->name }}</option>@endforeach
        </select>
        <span class="text-muted text-[13px] whitespace-nowrap">{{ __('pms.hkm.rooms', ['count' => $tab === 'turndown' ? $turndown->count() : $rooms->count()]) }}</span>
    </form>

    @if ($tab === 'turndown')
    <div class="grid gap-2 md:grid-cols-2 xl:grid-cols-3 items-start" data-turndown-cards>
    @forelse ($turndown as $t)
        <div @class(['rounded-lg border border-line border-l-[6px] bg-white px-3 py-3 flex flex-col gap-2', 'border-l-ok' => $t->status === 'done', 'border-l-amber-500' => $t->status === 'refused', 'border-l-brand-600' => ! $t->status]) data-turndown-room="{{ $t->number }}" data-turndown-status="{{ $t->status ?? 'open' }}">
            <div class="flex items-center gap-3">
                <b class="text-[22px] tabular-nums w-16">{{ $t->number }}</b>
                <span class="flex flex-col leading-tight">
                    <span class="font-semibold">{{ $t->status ? __('pms.turndown.statuses.'.$t->status) : __('pms.turndown.statuses.open') }}</span>
                    <span class="text-[13px] text-muted">{{ $t->type }} · {{ $t->adults }}@if ($t->children)+{{ $t->children }}@endif {{ __('pms.hkm.pax') }}@if ($t->reservation_status !== 'in_house') · {{ __('pms.hkm.arrival') }}@endif
                        @if ($t->status) · {{ $t->marked_by }} {{ \Illuminate\Support\Carbon::parse($t->marked_at)->format('H:i') }}@endif</span>
                </span>
                @if ($t->service_flag)<span class="ml-auto sf sf-{{ $t->service_flag }} !text-[12px] !px-2">{{ strtoupper($t->service_flag) }}</span>@endif
            </div>
            @if ($canStatus)
                <form method="POST" action="{{ route('housekeeping.turndown.mark', $t->reservation_id) }}" class="grid grid-cols-2 gap-2">@csrf
                    @if ($t->status)
                        <button name="status" value="clear" class="btn h-11 justify-center col-span-2">{{ __('pms.turndown.undo') }}</button>
                    @else
                        <button name="status" value="done" class="btn btn-primary h-11 justify-center text-[15px]">{{ __('pms.turndown.mark_done') }}</button>
                        <button name="status" value="refused" class="btn h-11 justify-center text-[15px]">{{ __('pms.turndown.mark_refused') }}</button>
                    @endif
                </form>
            @endif
        </div>
    @empty
        <p class="text-center text-muted py-10 md:col-span-2 xl:col-span-3">{{ __('pms.turndown.empty') }}</p>
    @endforelse
    </div>
    @else
    <div class="grid gap-2 md:grid-cols-2 xl:grid-cols-3 items-start" data-room-cards>
    @forelse ($rooms as $r)
        <details class="rounded-lg border border-line border-l-[6px] {{ $tone($r->hk_status) }} bg-white" data-mobile-room="{{ $r->number }}">
            <summary class="flex items-center gap-3 px-3 py-3 cursor-pointer list-none">
                <b class="text-[22px] tabular-nums w-16">{{ $r->number }}</b>
                <span class="flex flex-col leading-tight">
                    <span class="font-semibold">{{ __('pms.hk.hk_status.'.$r->hk_status) }}@if ($r->hk_flag) · <span class="text-amber-700">{{ $r->hk_flag }}</span>@endif</span>
                    <span class="text-[13px] text-muted">{{ $r->type }} · {{ __('pms.history.fo.'.$r->fo_status) }}@if ($r->adults) · {{ $r->adults }}@if ($r->children)+{{ $r->children }}@endif {{ __('pms.hkm.pax') }}@endif</span>
                </span>
                <span class="ml-auto flex flex-col items-end gap-1 text-[12px]">
                    @if ($r->queued)<span class="rounded bg-danger text-white px-2 font-semibold" data-queued title="{{ __('pms.hkscreen.queue_hint') }}">{{ __('pms.hkscreen.queue') }} {{ \Illuminate\Support\Carbon::parse($r->queued->queued_at)->format('H:i') }}</span>@endif
                    @if ($r->departing)<span class="rounded bg-danger text-white px-2">{{ __('pms.hkm.due_out') }}</span>@endif
                    @if ($r->arrival)<span class="rounded bg-brand-600 text-white px-2">{{ __('pms.hkm.arrival') }}</span>@endif
                    @if ($r->outage)<span class="rounded bg-ink text-white px-2">{{ strtoupper($r->outage->type) }}</span>@endif
                    @if ($r->service_flag)<span class="sf sf-{{ $r->service_flag }} !text-[12px] !px-2" data-service-flag="{{ $r->service_flag }}">{{ strtoupper($r->service_flag) }}</span>@endif
                    @if (isset($requests[$r->id]))<span class="rounded bg-amber-500 text-white px-2" data-room-request>{{ __('pms.hkm.request_badge', ['count' => $requests[$r->id]->count()]) }}</span>@endif
                </span>
            </summary>
            <div class="px-3 pb-3 flex flex-col gap-2 border-t border-line pt-2">
                @foreach ($requests[$r->id] ?? [] as $q)
                    <div class="rounded-lg bg-amber-50 border border-amber-200 p-2 flex items-center gap-2" data-request-item>
                        <span class="flex-1 text-[14px]">@if ($q->priority === 'high')<b class="text-danger">!</b> @endif{{ $q->message }} <span class="text-[12px] text-muted">{{ substr((string) $q->trace_time, 0, 5) }}</span></span>
                        @can('permission', 'front_office.requests')
                            <form method="POST" action="{{ route('requests.status', $q->id) }}">@csrf<input type="hidden" name="status" value="done">
                                <button class="btn btn-primary h-10 px-4">{{ __('pms.hkm.request_done') }}</button></form>
                        @endcan
                    </div>
                @endforeach
                @if ($canStatus)
                    <form method="POST" action="{{ route('housekeeping.status') }}" class="grid grid-cols-2 gap-2">
                        @csrf <input type="hidden" name="rooms[]" value="{{ $r->id }}">
                        @foreach ($codes->reject(fn ($c) => $c->kind === 'status' && $c->maps_to === 'inspected' && ! $canInspect) as $c)
                            <button name="code" value="{{ $c->code }}" @class(['btn h-11 justify-center text-[15px]', 'btn-primary' => in_array($c->code, ['CL', 'INS'], true)])>{{ \App\Domain\Housekeeping\Support\HkCodeName::label($c) }}</button>
                        @endforeach
                        @if ($r->hk_flag || $r->service_flag)<button name="code" value="CLEAR" class="btn h-11 justify-center">{{ __('pms.hkscreen.clear_flag') }}</button>@endif
                    </form>
                    @if ($canInspect && in_array($r->hk_status, ['clean', 'inspected'], true))<a href="{{ route('housekeeping.inspect', ['room' => $r->number, 'back' => 'mobile']) }}" class="btn h-11 justify-center" data-inspect-link>{{ __('pms.insp.link') }}</a>@endif
                @endif
                @if (\App\Support\RouteAccess::allows('housekeeping.minibar'))
                    <a href="{{ route('housekeeping.minibar', ['room' => $r->number, 'from' => 'mobile']) }}" class="btn h-11 justify-center" data-minibar-link>{{ __('pms.minibar.title') }}</a>
                @endif
                @if ($canReport)
                    <form method="POST" action="{{ route('requests.store') }}" class="flex flex-col gap-2">
                        @csrf
                        <input type="hidden" name="room" value="{{ $r->number }}"><input type="hidden" name="kind" value="request"><input type="hidden" name="department" value="technical">
                        <input type="hidden" name="priority" value="normal"><input type="hidden" name="due_time" value="{{ now()->addHours(2)->format('H:i') }}">
                        <input type="hidden" name="return" value="mobile"><input type="hidden" name="floor" value="{{ $floor ?: '' }}">
                        <label class="text-[13px] text-muted" for="issue-{{ $r->id }}">{{ __('pms.hkm.report') }}</label>
                        <textarea id="issue-{{ $r->id }}" name="message" rows="2" class="input !h-auto py-2" placeholder="{{ __('pms.hkm.report_hint') }}" required maxlength="1000"></textarea>
                        <button class="btn h-11 justify-center">{{ __('pms.hkm.send') }}</button>
                    </form>
                @endif
            </div>
        </details>
    @empty
        <p class="text-center text-muted py-10 md:col-span-2 xl:col-span-3">{{ __('pms.hkm.empty') }}</p>
    @endforelse
    </div>
    @endif
</main>
</body>
</html>
