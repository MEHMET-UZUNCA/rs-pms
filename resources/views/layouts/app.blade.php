@php
    $user = auth()->user();
    $businessDate = $currentProperty->current_business_date;
    $can = fn (string $permission) => Gate::allows('permission', $permission);
    $menus = \App\Support\Menu::items();
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', __('pms.app')) — {{ $currentProperty->name }}</title>
    @include('partials.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="flex flex-col h-full">
    <header class="flex items-center gap-4 px-3 h-9 bg-brand-900 text-white shrink-0">
        <a href="{{ route('home') }}" class="flex items-center gap-2 font-semibold tracking-wide">@include('partials.brand-mark', ['class' => 'h-6']) {{ __('pms.app') }}</a>
        <span class="text-brand-200">{{ $currentProperty->name }}</span>
        @if ($can('reservations.view') && (\App\Domain\Reservations\Support\ReservationOptions::get($currentProperty->id)['queue_rooms'] ?? false))
            @php $queue = app(\App\Domain\Reservations\Services\QueueService::class)->counts($currentProperty->id); @endphp
            @if ($queue['total'] > 0)
                <a href="{{ route('queue.index') }}" data-queue-badge @class(['px-2 rounded text-[12px]', 'bg-ok text-white animate-pulse' => $queue['ready'] > 0, 'bg-brand-700 text-brand-100' => ! $queue['ready']])>
                    {{ __('pms.queue.badge', ['total' => $queue['total'], 'ready' => $queue['ready']]) }}</a>
            @endif
        @endif
        @if ($can('front_office.requests') && ($lateRequests = app(\App\Domain\FrontOffice\Services\GuestRequestService::class)->overdueCount($currentProperty->id)) > 0)
            <a href="{{ route('requests.index', ['tab' => 'overdue']) }}" data-requests-badge class="px-2 rounded text-[12px] bg-danger text-white">{{ __('pms.req.badge', ['count' => $lateRequests]) }}</a>
        @endif
        @php $migrationMode = \App\Domain\Migration\Center\MigrationSettings::for($currentProperty->id)->mode(); @endphp
        @if (in_array($migrationMode, \App\Domain\Migration\Center\MigrationSettings::SHADOW_MODES, true))
            <a href="{{ $can('setup.migration') ? route('setup.migration') : '#' }}" data-migration-badge title="{{ __('pms.migration.badge_title') }}"
                class="px-2 rounded text-[12px] bg-white text-brand-900 font-semibold">{{ __('pms.migration.badge.'.$migrationMode) }}</a>
        @endif
        <div class="ml-auto flex items-center gap-3 text-brand-100">
            <form method="POST" class="flex items-center gap-1" aria-label="{{ __('pms.language') }}">
                @csrf
                @foreach (config('app.locales') as $code => $label)
                    <button formaction="{{ route('locale', $code) }}" title="{{ $label }}" lang="{{ $code }}"
                        @class(['px-1.5 rounded text-[12px] uppercase', 'bg-brand-600 text-white' => app()->getLocale() === $code, 'hover:text-white' => app()->getLocale() !== $code])>{{ $code }}</button>
                @endforeach
            </form>
            <a href="{{ route('password.edit') }}" class="hover:text-white" title="{{ __('pms.password.menu') }}">{{ $user->name }}</a>
            <form method="POST" action="{{ route('logout') }}">@csrf<button class="hover:text-white underline-offset-2 hover:underline">{{ __('pms.common.logout') }}</button></form>
        </div>
    </header>

    <nav class="relative z-40 flex flex-wrap items-center gap-0.5 px-2 min-h-8 bg-panel border-b border-line shrink-0" aria-label="Menu">
        {{-- Düşük x (Varsayılan (Suite8)): yetkisi olmayan madde gösterilmez; maddesi kalmayan menü de gizlenir --}}
        @foreach ($menus as $menu => $items)
            @php $items = array_values(array_filter($items, fn ($i) => $i[1])); @endphp
            @continue($items === [])
            <div class="menu-root relative">
                <div class="menu-item whitespace-nowrap" role="button" tabindex="0">{{ __('pms.menu.'.$menu) }}</div>
                @if ($menu === 'setup')
                    {{-- Ayarlar: ayar ağacının gruplarıyla sütun sütun (tek uzun liste küçük ekranda taşıyordu) --}}
                    <div class="menu-drop menu-drop-wide" data-setup-menu>
                        <div class="menu-search"><input type="search" class="input w-full" autocomplete="off" placeholder="{{ __('pms.setup.menu_search') }}" aria-label="{{ __('pms.setup.menu_search') }}" data-menu-search></div>
                        <div class="menu-groups">
                        @foreach (\App\Support\SetupMenu::groups() as $group => $screens)
                            <div class="menu-group" role="group" aria-label="{{ __($group) }}">
                                <div class="menu-group-title">{{ __($group) }}</div>
                                @foreach ($screens as [$route, $label, $current])
                                    <a href="{{ route($route) }}" data-search="{{ \App\Support\SetupMenu::searchText($group, $label) }}" @if (request()->routeIs($current)) aria-current="page" @endif>{{ __($label) }}</a>
                                    @foreach (\App\Support\SetupMenu::subItems($route) as [$subLabel, $subUrl, $subSearch])
                                        <a href="{{ $subUrl }}" data-search="{{ $subSearch }}" data-search-only hidden class="pl-4 text-[12.5px]">{{ $subLabel }}</a>
                                    @endforeach
                                @endforeach
                            </div>
                        @endforeach
                        </div>
                        <p class="menu-empty" role="status" hidden data-menu-empty>{{ __('pms.setup.menu_none') }}</p>
                    </div>
                @else
                <div class="menu-drop">
                    @foreach ($items as $item)
                        @php [$label, $url] = $item; $keys = $item[2] ?? null; @endphp
                        <a href="{{ $url }}" class="flex gap-6">{{ \App\Support\Menu::label($label) }}@if ($keys)<span class="ml-auto text-muted text-[12px]">{{ $keys }}</span>@endif</a>
                    @endforeach
                </div>
                @endif
            </div>
        @endforeach
    </nav>

    {{-- Fidelio genel kısayolları: her ekrandan çalışır --}}
    @foreach (\App\Support\QuickKeys::global() as $quick)
        @if ($quick['url'])<a href="{{ $quick['url'] }}" data-hotkey="{{ $quick['hotkey'] }}" data-hotkey-global hidden aria-hidden="true" tabindex="-1"></a>@endif
    @endforeach
    <a href="{{ route('shortcuts') }}" data-hotkey="f1" data-hotkey-global hidden aria-hidden="true" tabindex="-1"></a>

    <main class="flex-1 min-h-0 p-3 flex flex-col gap-2">
        @if (session('status'))<div class="flash flash-ok" role="status">{{ session('status') }}</div>@endif
        {{-- Kaydı durdurmayan uyarılar (kişi kapasitesi SORU-36, blok kotası, günübirlik oda): ayrı sarı kutu --}}
        @if (session('warning'))<div class="flash flash-warn" role="alert" data-flash-warning>@foreach ((array) session('warning') as $message)<div>{{ $message }}</div>@endforeach</div>@endif
        @includeWhen(session('acceptable_waitlist'), 'reservations._acceptable-waitlist', ['wait' => session('acceptable_waitlist')])
        @if (session('error'))<div class="flash flash-error" role="alert">{{ session('error') }}</div>@endif
        {{-- HATA-135: doğrulama hataları her ekranda görünür (Suite8 ileti kutusu); ekran iletiyi kendi kutusunda zaten gösteriyorsa yinelenmez --}}
        @if ($errors->any() && ! str_contains($__env->yieldContent('content'), e($errors->first())))
            <div class="flash flash-error" role="alert" data-validation-errors>@foreach ($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>
        @endif
        {{-- Suite8 Master / Slave paylaşım: girişte paylaşanların girişi sorulur (her biri ayrı giriş) --}}
        @if (session('share_check_in'))
            <div class="flash flash-warn flex flex-wrap items-center gap-2" role="alert" data-share-check-in>{{ __('pms.share.check_in_ask') }}
                @foreach (session('share_check_in') as $sharer)<form method="POST" action="{{ $sharer['url'] }}">@csrf<button class="btn btn-sm">{{ __('pms.share.check_in_one', ['name' => $sharer['label']]) }}</button></form>@endforeach
            </div>
        @endif
        @if (session('overbook_retry'))<form method="POST" action="{{ session('overbook_retry') }}" class="flash flash-error">@csrf @if (session('overbook_method')) @method(session('overbook_method')) @endif<input type="hidden" name="overbook" value="1"><button type="submit" class="btn btn-sm">{{ __('pms.card.overbook_anyway') }}</button></form>@endif
        @if (session('currency_retry'))<form method="POST" action="{{ session('currency_retry') }}" class="flash flash-warn">@csrf<button type="submit" class="btn btn-sm">{{ __('pms.card.currency_yes') }}</button></form>@endif
        @if (session('alerts'))
            {{-- Rezervasyon uyarıları (Suite8 Alerts): girişte / çıkışta; çıkışta "yine de çıkış" ile onaylanır --}}
            <div class="flash flash-error" role="alertdialog" aria-label="{{ __('pms.opt.alerts') }}" data-res-alerts>
                <b>{{ __('pms.opt.alerts') }}</b>
                <ul class="list-disc pl-5">@foreach (session('alerts') as $msg)<li>{{ $msg }}</li>@endforeach</ul>
                @if (session('alerts_confirm'))
                    <form method="POST" action="{{ session('alerts_confirm') }}" class="mt-1">@csrf<input type="hidden" name="alerts_seen" value="1">
                        @foreach ((array) session('alerts_fields', []) as $field => $value)
                            @foreach (is_array($value) ? $value : [$value] as $v)<input type="hidden" name="{{ is_array($value) ? $field.'[]' : $field }}" value="{{ $v }}">@endforeach
                        @endforeach
                        @if (session('alerts_fee'))
                            {{-- Toplu giriş / çıkışta Early Arrival / Late Departure (Ask): yazmamak ayrı yetki ister --}}
                            <label class="flex items-center gap-2 mb-1"><input type="checkbox" name="fee_post" value="1" checked @disabled(! session('alerts_fee')['can_cancel']) data-bulk-fee> {{ __('pms.elf.bulk_post_'.session('alerts_fee')['type']) }}</label>
                        @endif
                        <button class="btn" data-autofocus>{{ session('alerts_button', __('pms.opt.check_out_anyway')) }}</button></form>
                @endif
            </div>
        @endif
        @yield('content')
        @includeWhen(session('early_late_fee') ?? $earlyLateFee ?? null, 'reservations._early-late-fee', ['fee' => session('early_late_fee') ?? $earlyLateFee ?? null])
    </main>

    <footer class="flex items-center gap-4 px-3 h-7 bg-panel border-t border-line text-[12px] text-muted shrink-0">
        <span>{{ __('pms.common.property') }}: <b class="text-ink font-semibold">{{ $currentProperty->code }}</b></span>
        <span>{{ __('pms.common.user') }}: <b class="text-ink font-semibold">{{ $user->username ?? $user->email }}</b></span>
        <span class="ml-auto">{{ __('pms.common.business_date') }}</span>
        <span class="px-2 py-0.5 rounded bg-brand-700 text-white font-semibold" data-business-date>{{ $businessDate?->format('d.m.Y') ?? '—' }}</span>
        <span data-clock data-locale="{{ app()->getLocale() }}"></span>
    </footer>
    @include('partials.session-guard')
</body>
</html>
