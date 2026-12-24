<?php

namespace App\Support;

use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Setup\ReservationOptionsController;
use Illuminate\Support\Facades\Lang;

/**
 * Fidelio ayar ağacı (Setup → Configuration), tek kaynak: ayar ekranlarının sol ağacı, üst menüdeki gruplu Ayarlar menüsü ve ana ekranın
 * ekran listesi bunu okur. Ekran yalnız açılabiliyorsa listelenir (RouteAccess: rota izin tablosu), boş grup gösterilmez.
 */
class SetupMenu
{
    /** Grup => satırlar: [rota, etiket anahtarı, seçili sayılan rota deseni] */
    private const TREE = [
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
        'pms.setup.interfaces' => [
            ['setup.migration', 'pms.menu.migration_center', 'setup.migration*'],
            ['setup.fidelio-sync', 'pms.fidelio_sync.title', 'setup.fidelio-sync*'],
            ['setup.pbx', 'pms.pbx.title', 'setup.pbx*'],
            ['setup.simphony', 'pms.simphony.title', 'setup.simphony*'],
            ['setup.scan-inbox', 'pms.menu.scan_folder', 'setup.scan-inbox*'],
            ['setup.api-clients.index', 'pms.menu.api_clients', 'setup.api-clients.*'],
        ],
        'pms.setup.system' => [
            ['setup.global', 'pms.global.title', 'setup.global*'],
            ['setup.services', 'pms.services.title', 'setup.services'],
            ['setup.tasks.index', 'pms.tasks.title', 'setup.tasks.*'],
            ['setup.login-screen', 'pms.loginscreen.title', 'setup.login-screen*'],
            ['setup.users.index', 'pms.users.title', 'setup.users.*'],
            ['setup.roles.index', 'pms.roles.title', 'setup.roles.*'],
            ['setup.audit', 'pms.menu.audit_log', 'setup.audit*'],
        ],
    ];

    /** @return array<string, list<array{0: string, 1: string, 2: string}>> oturumdaki kullanıcının açabildiği ekranlar */
    public static function groups(): array
    {
        return array_filter(array_map(fn (array $items) => array_values(array_filter($items, fn (array $i) => RouteAccess::allows($i[0]))), self::TREE));
    }

    /** @return list<array{0: string, 1: string}> üst menü biçiminde düz liste: [etiketin tam dil anahtarı, adres] */
    public static function items(): array
    {
        return array_map(fn (array $i) => [$i[1], route($i[0])], array_merge(...array_values(self::groups())));
    }

    /**
     * Yalnız aramada görünen alt satırlar: sekmeli ayar ekranının sekmeleri, alan adları ve açıklamalarıyla ("blok kodu" yazınca
     * Rezervasyon seçenekleri › Blok açılır). Arama boşken gizlidir (data-search-only).
     *
     * @return list<array{0: string, 1: string, 2: string}> [etiket, adres, arama metni]
     */
    public static function subItems(string $route): array
    {
        if ($route !== 'setup.options.reservation') {
            return [];
        }

        return array_map(fn (string $tab) => [__('pms.options.title').' › '.__('pms.options.tabs.'.$tab), route($route, ['tab' => $tab]),
            ReservationOptionsController::searchLabels($tab)], array_keys(ReservationOptions::TABS));
    }

    /**
     * Menü aramasının baktığı metin: ekran ve grup adı ve ekranın eş sözcükleri (pms.setup_kw) bütün dillerde — İngilizce ekranda "kur"
     * Exchange Rates'i, Türkçe ekranda "rate code" Fiyat kodlarını bulur. Ek farkı (kodu / kodları) aramada tolere edilir (app.js).
     */
    public static function searchText(string $group, string $label): string
    {
        $out = [];
        $kw = 'pms.setup_kw.'.str_replace('.', '_', substr($label, 4));
        foreach (array_keys(config('app.locales')) as $locale) {
            array_push($out, __($label, [], $locale), __($group, [], $locale));
            if (Lang::has($kw, $locale)) {
                $out[] = __($kw, [], $locale);
            }
        }

        return implode(' ', array_unique($out));
    }
}
