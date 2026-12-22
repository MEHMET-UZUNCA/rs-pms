<?php

namespace App\Support;

use App\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Gate;

/**
 * Fidelio Suite8 ana menüleri (docs/07-arayuz.md §7.1). Yetkisi olan ekranlar bağlantı; adresi null olan madde menüde gösterilmez (Düşük x).
 * Her madde: [dil anahtarı (pms.menu.*), adres ya da null, (isteğe bağlı) kısayol].
 */
class Menu
{
    /** @return array<string, list<array{0: string, 1: ?string, 2?: string}>> */
    public static function items(): array
    {
        $can = fn (string $permission) => Gate::allows('permission', $permission);

        return [
            'reservation' => [
                ['new_reservation', $can('reservations.edit') ? route('reservations.create') : null],
                ['update_reservation', $can('reservations.view') ? route('reservations.navigator') : null],
                ['block_reservation', $can('reservations.view') ? route('blocks.index') : null],
                ['group_reservation', $can('reservations.edit') ? route('blocks.create', ['type' => 'group']) : null],
                ['financial_accounts', $can('reservations.view') ? route('reservations.navigator', ['f' => 'fa']) : null],
                ['availability', $can('reservations.view') ? route('availability.index') : null],
                ['overbooking', $can('reservations.view') ? route('overbooking.index') : null],
                ['quick_reservation', $can('reservations.view') ? route('reservations.quick') : null],
                ['rate_query', $can('reservations.view') ? route('reservations.rate-query') : null],
                ['meal_plan', $can('reservations.view') ? route('meal-plan.forecast') : null],
                ['turnaways', $can('reservations.view') ? route('turnaways.index') : null],
            ],
            'front_office' => [
                ['arrivals', $can('reservations.view') ? route('reservations.navigator', ['f' => 'upcoming']) : null],
                ['in_house', $can('reservations.view') ? route('reservations.navigator', ['f' => 'in-house']) : null],
                ['new_financial_account', $can('cashiering.accounts') ? route('accounts.create') : null],
                ['queue_rooms', $can('reservations.view') ? route('queue.index') : null],
                ['lost_found', $can('front_office.lost_found') ? route('lost-found.index') : null],
                ['room_rack', $can('reservations.view') ? route('front-office.room-rack') : null],
                ['room_moves', $can('reservations.view') ? route('room-moves.index') : null],
                ['guest_requests', $can('front_office.requests') ? route('requests.index') : null],
                ['wake_up', $can('reservations.view') ? route('wake-up.index') : null],
                ['logbook', $can('front_office.logbook') ? route('logbook.index') : null],
                ['luggage', $can('front_office.luggage') ? route('luggage.index') : null],
                ['registration_cards', $can('reservations.view') ? route('registration-cards.batch') : null],
                ['scan_inbox', $can('attachments.manage') && $can('attachments.sensitive') ? route('scan-inbox.index') : null],
            ],
            'cashiering' => [['billing', $can('cashiering.billing') ? route('reservations.navigator', ['f' => 'in-house']) : null], ['posting', $can('cashiering.post') ? route('cashiering.posting') : null], ['passer_by', $can('cashiering.post') ? route('cashiering.passer-by') : null], ['close_cashier', $can('cashiering.post') ? route('cashier.index') : null], ['accounts_receivable', $can('cashiering.ar') ? route('ar.index') : null], ['commissions', $can('cashiering.commission') ? route('commissions.index') : null], ['vouchers', $can('cashiering.voucher') ? route('vouchers.index') : null], ['credit_limits', $can('cashiering.billing') ? route('cashiering.credit-limits') : null], ['logo_export', $can('cashiering.logo') ? route('logo.index') : null]],
            'housekeeping' => [
                ['room_status', $can('housekeeping.view') ? route('housekeeping.index') : null],
                ['out_of_order', $can('housekeeping.view') ? route('rooms.out-of-order') : null],
                ['room_history', $can('housekeeping.view') || $can('reservations.view') ? route('rooms.history') : null],
                ['hk_mobile', $can('housekeeping.view') ? route('housekeeping.mobile') : null],
                ['discrepant_rooms', $can('housekeeping.view') || $can('reservations.view') ? route('rooms.discrepancies') : null],
                ['amenity_list', $can('reservations.amenity_deliver') ? route('amenities.index') : null],
                ['house_status', $can('reservations.view') || $can('housekeeping.view') ? route('front-office.house-status') : null],
            ],
            'profiles' => [['profile_navigator', $can('profiles.view') ? route('profiles.index') : null]],
            'quick_keys' => array_merge(array_map(fn ($k) => [$k['label'], $k['url'], $k['display']], QuickKeys::global()), [['all_shortcuts', route('shortcuts'), 'F1']]),
            'miscellaneous' => [['night_audit', $can('night_audit.view') ? route('night-audit.index') : null], ['reconciliation', $can('migration.reconcile') ? route('migration.reconciliation') : null], ['reports', ReportController::canSee() ? route('reports.index') : null, 'Ctrl+Shift+R'],
                ['budget', $can('statistics.budget') ? route('statistics.budget') : null], ['manual_statistics', $can('statistics.manual') ? route('statistics.manual') : null]],
            'setup' => [
                ['outlets', $can('setup.outlets') ? route('setup.outlets.index') : null],
                ['department_codes', $can('setup.transaction_codes') ? route('setup.transaction-codes.index') : null],
                ['taxes', $can('setup.transaction_codes') ? route('setup.taxes.index') : null],
                ['tax_exemptions', $can('setup.tax_exemption') ? route('setup.tax-exemptions.index') : null],
                ['commission_codes', $can('setup.commission') ? route('setup.commission-codes.index') : null],
                ['logo_mappings', $can('setup.logo') ? route('setup.logo.index') : null],
                ['voucher_types', $can('setup.voucher') ? route('setup.voucher-types.index') : null],
                ['rebate_codes', $can('setup.rebate') ? route('setup.rebate-codes.index') : null],
                ['document_templates', $can('setup.document_templates') ? route('setup.document-templates.index') : null],
                ['exchange_rates', $can('setup.exchange_rates') ? route('setup.exchange.index') : null],
                ['rate_codes', $can('setup.rates') ? route('setup.rates.index') : null],
                ['rate_restrictions', $can('setup.rate_restrictions') ? route('setup.rate-restrictions.index') : null],
                ['day_types', $can('setup.rates') ? route('setup.day-types.index') : null],
                ['promotions', $can('setup.rates') ? route('setup.promotions.index') : null],
                ['rate_guardrails', $can('setup.rate_guardrails') ? route('setup.rate-guardrails.index') : null],
                ['occupancy_rates', $can('setup.occupancy_rates') ? route('setup.occupancy-rates.index') : null],
                ['policies', $can('setup.policies') ? route('setup.policies.index') : null],
                ['reservation_options', $can('setup.options') ? route('setup.options.reservation') : null],
                ['items', $can('setup.options') ? route('setup.items.index') : null],
                ['code_tables', $can('setup.options') ? route('setup.codes') : null],
                ['room_types', $can('setup.rooms') ? route('setup.room-types.index') : null],
                ['rooms_setup', $can('setup.rooms') ? route('setup.rooms.index') : null],
                ['users', $can('setup.users') ? route('setup.users.index') : null],
                ['roles', $can('setup.users') ? route('setup.roles.index') : null],
                ['audit_log', $can('setup.audit') ? route('setup.audit') : null],
                ['login_screen', $can('setup.options') ? route('setup.login-screen') : null],
                ['pbx', $can('setup.interfaces') ? route('setup.pbx') : null],
                ['scan_folder', $can('setup.options') ? route('setup.scan-inbox') : null],
                ['scheduled_tasks', $can('setup.options') ? route('setup.tasks.index') : null],
                ['global_settings', $can('setup.options') ? route('setup.global') : null],
                ['services', $can('setup.options') ? route('setup.services') : null],
                ['migration_center', $can('setup.migration') ? route('setup.migration') : null],
                ['fidelio_import', $can('setup.migration') ? route('setup.fidelio-sync') : null],
            ],
        ];
    }
}
