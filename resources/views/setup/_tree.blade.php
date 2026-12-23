{{-- Fidelio ayar ağacı (Setup → Configuration). Gruplar ve ekranlar App\Support\SetupMenu'da; üst menüdeki Ayarlar aynı listeyi kullanır. --}}
<nav class="tree text-[13px]" aria-label="{{ __('pms.common.setup_title') }}" data-setup-tree>
    @foreach (\App\Support\SetupMenu::groups() as $group => $items)
        <div @class(['px-2 pb-0.5 text-[11px] uppercase tracking-wide text-muted', 'pt-1' => $loop->first, 'pt-2' => ! $loop->first])>{{ __($group) }}</div>
        @foreach ($items as [$route, $label, $current])
            <x-route-link :href="route($route)" :class="request()->routeIs($current) ? 'is-current' : ''" data-tree-item="{{ $route }}">{{ __($label) }}</x-route-link>
        @endforeach
    @endforeach
</nav>
