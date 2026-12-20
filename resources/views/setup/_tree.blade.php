{{-- Fidelio ayar ağacı (Setup → Configuration). H2-10: her ekran yalnız açılabiliyorsa listelenir (RouteAccess: rota izin tablosu, <x-route-link>
     ile aynı kural); fiyat kısıtları Fiyat yönetiminde; promosyon, politikalar, değişiklik kaydı, geçiş merkezi ve tarama klasörü ağaçta.
     Satır: [rota, etiket anahtarı, seçili sayılan rota deseni] --}}
@php
    $tree = [
        'pms.setup.cashiering' => [
            ['setup.outlets.index', 'pms.menu.outlets', 'setup.outlets.*'],
            ['setup.transaction-codes.index', 'pms.menu.department_codes', 'setup.transaction-codes.*'],
            ['setup.groups.index', 'pms.setup.department_code_groups', 'setup.groups.*'],
            ['setup.taxes.index', 'pms.menu.taxes', 'setup.taxes.*'],
            ['setup.tax-exemptions.index', 'pms.menu.tax_exemptions', 'setup.tax-exemptions.*'],
            ['setup.payment-types.index', 'pms.setup.payment_types', 'setup.payment-types.*'],
            ['setup.exchange.index', 'pms.exchange.title', 'setup.exchange.*'],
            ['setup.commission-codes.index', 'pms.menu.commission_codes', 'setup.commission-codes.*'],
            ['setup.voucher-types.index', 'pms.menu.voucher_types', 'setup.voucher-types.*'],
            ['setup.rebate-codes.index', 'pms.menu.rebate_codes', 'setup.rebate-codes.*'],
            ['setup.logo.index', 'pms.menu.logo_mappings', 'setup.logo.*'],
            ['setup.document-templates.index', 'pms.menu.document_templates', 'setup.document-templates.*'],
        ],
        'pms.setup.reservation' => [
            ['setup.options.reservation', 'pms.options.title', 'setup.options.*'],
            ['setup.policies.index', 'pms.menu.policies', 'setup.policies.*'],
            ['setup.items.index', 'pms.items.title', 'setup.items.*'],
            ['setup.room-types.index', 'pms.setup.room_types', 'setup.room-types.*'],
            ['setup.rooms.index', 'pms.rooms_setup.title', 'setup.rooms.*'],
            ['setup.inspection-checklists.index', 'pms.insp.setup_title', 'setup.inspection-checklists.*'],
            ['setup.codes', 'pms.codes.title', 'setup.codes*'],
        ],
        'pms.setup.rate_management' => [
            ['setup.rates.index', 'pms.rates.title', 'setup.rates.*'],
            ['setup.categories.index', 'pms.setup.rate_categories', 'setup.categories.*'],
            ['setup.seasons.index', 'pms.setup.seasons', 'setup.seasons.*'],
            ['setup.day-types.index', 'pms.daytype.title', 'setup.day-types.*'],
            ['setup.rate-restrictions.index', 'pms.menu.rate_restrictions', 'setup.rate-restrictions.*'],
            ['setup.rate-guardrails.index', 'pms.guardrail.title', 'setup.rate-guardrails.*'],
            ['setup.occupancy-rates.index', 'pms.occrate.title', 'setup.occupancy-rates.*'],
            ['setup.promotions.index', 'pms.menu.promotions', 'setup.promotions.*'],
            ['setup.packages.index', 'pms.setup.packages', 'setup.packages.*'],
        ],
        'pms.setup.system' => [
            ['setup.global', 'pms.global.title', 'setup.global*'],
            ['setup.services', 'pms.services.title', 'setup.services'],
            ['setup.tasks.index', 'pms.tasks.title', 'setup.tasks.*'],
            ['setup.migration', 'pms.menu.migration_center', 'setup.migration*'],
            ['setup.fidelio-sync', 'pms.fidelio_sync.title', 'setup.fidelio-sync*'],
            ['setup.pbx', 'pms.pbx.title', 'setup.pbx*'],
            ['setup.simphony', 'pms.simphony.title', 'setup.simphony*'],
            ['setup.scan-inbox', 'pms.menu.scan_folder', 'setup.scan-inbox*'],
            ['setup.login-screen', 'pms.loginscreen.title', 'setup.login-screen*'],
            ['setup.users.index', 'pms.users.title', 'setup.users.*'],
            ['setup.roles.index', 'pms.roles.title', 'setup.roles.*'],
            ['setup.audit', 'pms.menu.audit_log', 'setup.audit*'],
        ],
    ];
@endphp
<nav class="tree text-[13px]" aria-label="{{ __('pms.common.setup_title') }}" data-setup-tree>
    @foreach ($tree as $group => $items)
        @php $items = array_filter($items, fn ($i) => \App\Support\RouteAccess::allows($i[0])); @endphp
        @if ($items)
            <div @class(['px-2 pb-0.5 text-[11px] uppercase tracking-wide text-muted', 'pt-1' => $loop->first, 'pt-2' => ! $loop->first])>{{ __($group) }}</div>
            @foreach ($items as [$route, $label, $current])
                <x-route-link :href="route($route)" :class="request()->routeIs($current) ? 'is-current' : ''" data-tree-item="{{ $route }}">{{ __($label) }}</x-route-link>
            @endforeach
        @endif
    @endforeach
</nav>
