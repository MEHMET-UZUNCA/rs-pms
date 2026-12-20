{{-- Fidelio ayar ağacı (Setup → Configuration). Hazır olan ekranlar bağlantıdır. --}}
<nav class="tree text-[13px]" aria-label="{{ __('pms.common.setup_title') }}">
    <div class="px-2 pt-1 pb-0.5 text-[11px] uppercase tracking-wide text-muted">{{ __('pms.setup.cashiering') }}</div>
    @can('permission', 'setup.outlets')<a href="{{ route('setup.outlets.index') }}" @class(['is-current' => request()->routeIs('setup.outlets.*')])>{{ __('pms.menu.outlets') }}</a>@endcan
    <a href="{{ route('setup.transaction-codes.index') }}" @class(['is-current' => request()->routeIs('setup.transaction-codes.*')])>{{ __('pms.menu.department_codes') }}</a>
    @can('permission', 'setup.transaction_codes')
        <a href="{{ route('setup.groups.index') }}" @class(['is-current' => request()->routeIs('setup.groups.*')])>{{ __('pms.setup.department_code_groups') }}</a>
        <a href="{{ route('setup.taxes.index') }}" @class(['is-current' => request()->routeIs('setup.taxes.*')])>{{ __('pms.menu.taxes') }}</a>
    @else<span class="is-soon">{{ __('pms.setup.department_code_groups') }}</span><span class="is-soon">{{ __('pms.menu.taxes') }}</span>@endcan
    @can('permission', 'setup.commission')<a href="{{ route('setup.commission-codes.index') }}" @class(['is-current' => request()->routeIs('setup.commission-codes.*')])>{{ __('pms.menu.commission_codes') }}</a>@endcan
    @can('permission', 'setup.logo')<a href="{{ route('setup.logo.index') }}" @class(['is-current' => request()->routeIs('setup.logo.*')])>{{ __('pms.menu.logo_mappings') }}</a>@endcan
    @can('permission', 'setup.voucher')<a href="{{ route('setup.voucher-types.index') }}" @class(['is-current' => request()->routeIs('setup.voucher-types.*')])>{{ __('pms.menu.voucher_types') }}</a>@endcan
    @can('permission', 'setup.rebate')<a href="{{ route('setup.rebate-codes.index') }}" @class(['is-current' => request()->routeIs('setup.rebate-codes.*')])>{{ __('pms.menu.rebate_codes') }}</a>@endcan
    @can('permission', 'setup.document_templates')<a href="{{ route('setup.document-templates.index') }}" @class(['is-current' => request()->routeIs('setup.document-templates.*')])>{{ __('pms.menu.document_templates') }}</a>@endcan
    @can('permission', 'setup.rate_restrictions')<a href="{{ route('setup.rate-restrictions.index') }}" @class(['is-current' => request()->routeIs('setup.rate-restrictions.*')])>{{ __('pms.menu.rate_restrictions') }}</a>@endcan
    @can('permission', 'setup.tax_exemption')<a href="{{ route('setup.tax-exemptions.index') }}" @class(['is-current' => request()->routeIs('setup.tax-exemptions.*')])>{{ __('pms.menu.tax_exemptions') }}</a>@endcan
    @can('permission', 'setup.exchange_rates')<a href="{{ route('setup.exchange.index') }}" @class(['is-current' => request()->routeIs('setup.exchange.*')])>{{ __('pms.exchange.title') }}</a>@endcan
    @can('permission', 'setup.transaction_codes')<a href="{{ route('setup.payment-types.index') }}" @class(['is-current' => request()->routeIs('setup.payment-types.*')])>{{ __('pms.setup.payment_types') }}</a>@else<span class="is-soon">{{ __('pms.setup.payment_types') }}</span>@endcan
    <div class="px-2 pt-2 pb-0.5 text-[11px] uppercase tracking-wide text-muted">{{ __('pms.setup.reservation') }}</div>
    @can('permission', 'setup.options')<a href="{{ route('setup.options.reservation') }}" @class(['is-current' => request()->routeIs('setup.options.*')])>{{ __('pms.options.title') }}</a>@endcan
    @can('permission', 'setup.options')<a href="{{ route('setup.items.index') }}" @class(['is-current' => request()->routeIs('setup.items.*')])>{{ __('pms.items.title') }}</a>@endcan
    @can('permission', 'setup.rooms')
        <a href="{{ route('setup.room-types.index') }}" @class(['is-current' => request()->routeIs('setup.room-types.*')])>{{ __('pms.setup.room_types') }}</a>
        <a href="{{ route('setup.rooms.index') }}" @class(['is-current' => request()->routeIs('setup.rooms.*')])>{{ __('pms.rooms_setup.title') }}</a>
        <a href="{{ route('setup.inspection-checklists.index') }}" @class(['is-current' => request()->routeIs('setup.inspection-checklists.*')])>{{ __('pms.insp.setup_title') }}</a>
    @else<span class="is-soon">{{ __('pms.setup.room_types') }}</span>@endcan
    @can('permission', 'setup.options')<a href="{{ route('setup.codes') }}" @class(['is-current' => request()->routeIs('setup.codes*')])>{{ __('pms.codes.title') }}</a>@endcan
    <div class="px-2 pt-2 pb-0.5 text-[11px] uppercase tracking-wide text-muted">{{ __('pms.setup.rate_management') }}</div>
    @can('permission', 'setup.rates')<a href="{{ route('setup.rates.index') }}" @class(['is-current' => request()->routeIs('setup.rates.*')])>{{ __('pms.rates.title') }}</a>@else<span class="is-soon">{{ __('pms.rates.title') }}</span>@endcan
    @can('permission', 'setup.rates')
        <a href="{{ route('setup.categories.index') }}" @class(['is-current' => request()->routeIs('setup.categories.*')])>{{ __('pms.setup.rate_categories') }}</a>
        <a href="{{ route('setup.seasons.index') }}" @class(['is-current' => request()->routeIs('setup.seasons.*')])>{{ __('pms.setup.seasons') }}</a>
        <a href="{{ route('setup.day-types.index') }}" @class(['is-current' => request()->routeIs('setup.day-types.*')])>{{ __('pms.daytype.title') }}</a>
    @endcan
    @can('permission', 'setup.rate_guardrails')
        <a href="{{ route('setup.rate-guardrails.index') }}" @class(['is-current' => request()->routeIs('setup.rate-guardrails.*')])>{{ __('pms.guardrail.title') }}</a>
    @endcan
    @can('permission', 'setup.occupancy_rates')
        <a href="{{ route('setup.occupancy-rates.index') }}" @class(['is-current' => request()->routeIs('setup.occupancy-rates.*')])>{{ __('pms.occrate.title') }}</a>
    @endcan
    @can('permission', 'setup.rates')
        <a href="{{ route('setup.packages.index') }}" @class(['is-current' => request()->routeIs('setup.packages.*')])>{{ __('pms.setup.packages') }}</a>
    @else<span class="is-soon">{{ __('pms.setup.rate_categories') }}</span><span class="is-soon">{{ __('pms.setup.seasons') }}</span><span class="is-soon">{{ __('pms.setup.packages') }}</span>@endcan
    <div class="px-2 pt-2 pb-0.5 text-[11px] uppercase tracking-wide text-muted">{{ __('pms.setup.system') }}</div>
    @can('permission', 'setup.options')<a href="{{ route('setup.global') }}" @class(['is-current' => request()->routeIs('setup.global*')])>{{ __('pms.global.title') }}</a>@endcan
    @can('permission', 'setup.options')<a href="{{ route('setup.services') }}" @class(['is-current' => request()->routeIs('setup.services')])>{{ __('pms.services.title') }}</a>@endcan
    @can('permission', 'setup.options')<a href="{{ route('setup.tasks.index') }}" @class(['is-current' => request()->routeIs('setup.tasks.*')])>{{ __('pms.tasks.title') }}</a>@endcan
    @can('permission', 'setup.migration')<a href="{{ route('setup.fidelio-sync') }}" @class(['is-current' => request()->routeIs('setup.fidelio-sync*')])>{{ __('pms.fidelio_sync.title') }}</a>@endcan
    @can('permission', 'setup.interfaces')<a href="{{ route('setup.pbx') }}" @class(['is-current' => request()->routeIs('setup.pbx*')])>{{ __('pms.pbx.title') }}</a>@endcan
    @can('permission', 'setup.interfaces')<a href="{{ route('setup.simphony') }}" @class(['is-current' => request()->routeIs('setup.simphony*')])>{{ __('pms.simphony.title') }}</a>@endcan
    @can('permission', 'setup.options')<a href="{{ route('setup.login-screen') }}" @class(['is-current' => request()->routeIs('setup.login-screen*')])>{{ __('pms.loginscreen.title') }}</a>@endcan
    @can('permission', 'setup.users')
        <a href="{{ route('setup.users.index') }}" @class(['is-current' => request()->routeIs('setup.users.*')])>{{ __('pms.users.title') }}</a>
        <a href="{{ route('setup.roles.index') }}" @class(['is-current' => request()->routeIs('setup.roles.*')])>{{ __('pms.roles.title') }}</a>
    @else
        <span class="is-soon">{{ __('pms.setup.users_roles') }}</span>
    @endcan
</nav>
