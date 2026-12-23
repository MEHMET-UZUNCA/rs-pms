<?php

namespace App\Domain\Reports;

/**
 * Rapor ekranının başlangıç seti (docs/10-raporlar.md §10.2). Her rapor: grup (ağaç ve yetki: reports.{grup}), süzgeçler,
 * ReportBuilder'daki yöntem. Başlık ve kolon adları dil dosyasında (pms.reports.r.{anahtar}, pms.reports.col.{kolon}).
 *
 * Süzgeçler: date (tek tarih), range (başlangıç–bitiş), room_type, user, unassigned (odası atanmamış), clean (yalnız temiz).
 */
class ReportCatalog
{
    public const GROUPS = ['front_office', 'housekeeping', 'occupancy', 'finance', 'rates'];

    /**
     * modes: raporun seçim kipleri (ilki varsayılan; gece kapanışı paketi ve zamanlanmış görev varsayılanla çalışır, pms.reports.modes.<kip>).
     * default_days: tarih aralığının varsayılan uzunluğu (bitiş = başlangıç + gün; yoksa 13, finans grubunda ay başından iş gününe).
     *
     * @var array<string, array{group: string, filters: list<string>, method: string, landscape?: bool, modes?: list<string>, default_days?: int}>
     */
    public const REPORTS = [
        'arrivals' => ['group' => 'front_office', 'filters' => ['date', 'room_type', 'unassigned'], 'method' => 'arrivals', 'landscape' => true],
        'departures' => ['group' => 'front_office', 'filters' => ['date'], 'method' => 'departures'],
        'in_house' => ['group' => 'front_office', 'filters' => ['date', 'room_type'], 'method' => 'inHouse', 'landscape' => true],
        'cancellations' => ['group' => 'front_office', 'filters' => ['range'], 'method' => 'cancellations'],
        'room_rate_check' => ['group' => 'front_office', 'filters' => ['date', 'room_type'], 'method' => 'roomRateCheck', 'landscape' => true],   // A3
        'reservations_created' => ['group' => 'front_office', 'filters' => ['range'], 'default_days' => 0, 'method' => 'reservationsCreated', 'landscape' => true],   // günün aldığı rezervasyonlar
        'waitlist' => ['group' => 'front_office', 'filters' => ['range', 'room_type'], 'method' => 'waitlist', 'landscape' => true],   // Reservation → Waitlist ekranının raporu
        'pending_movements' => ['group' => 'front_office', 'filters' => ['date'], 'method' => 'pendingMovements', 'landscape' => true],   // A2
        'no_shows' => ['group' => 'front_office', 'filters' => ['date'], 'method' => 'noShows', 'landscape' => true],   // A1: Suite8 No Show Report
        'nationality' => ['group' => 'front_office', 'filters' => [], 'method' => 'nationality'],
        'free_rooms' => ['group' => 'housekeeping', 'filters' => ['range', 'room_type', 'clean'], 'method' => 'freeRooms'],
        'room_status' => ['group' => 'housekeeping', 'filters' => ['room_type'], 'method' => 'roomStatus'],
        'out_of_order' => ['group' => 'housekeeping', 'filters' => ['date'], 'method' => 'outOfOrder'],
        'discrepant_rooms' => ['group' => 'housekeeping', 'filters' => [], 'method' => 'discrepantRooms', 'landscape' => true],   // EKSIK-20
        'forecast' => ['group' => 'occupancy', 'filters' => ['range'], 'method' => 'forecast', 'landscape' => true],
        'manager' => ['group' => 'occupancy', 'filters' => ['date'], 'method' => 'manager'],
        'budget_actual' => ['group' => 'occupancy', 'filters' => ['range'], 'method' => 'budgetActual'],   // Suite8 Budget: bütçe / gerçekleşen / geçen yıl
        'department_totals' => ['group' => 'finance', 'filters' => ['range'], 'method' => 'departmentTotals'],
        'daily_revenue' => ['group' => 'finance', 'filters' => ['range'], 'method' => 'dailyRevenue', 'landscape' => true],
        'journal' => ['group' => 'finance', 'filters' => ['date', 'user'], 'method' => 'journal', 'landscape' => true],
        'cashier' => ['group' => 'finance', 'filters' => ['range', 'user'], 'method' => 'cashier'],
        'open_balances' => ['group' => 'finance', 'filters' => [], 'method' => 'openBalances'],
        'credit_limit' => ['group' => 'finance', 'filters' => [], 'method' => 'creditLimit'],   // A4
        'ar_aging' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'arAging', 'landscape' => true],
        'commission' => ['group' => 'finance', 'filters' => ['range'], 'method' => 'commission', 'landscape' => true],   // Suite8 4589 Simple Commission
        'ar_aging_by_type' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'arAgingByType', 'landscape' => true],   // Suite8 4609
        'trial_balance' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'trialBalance'],   // Suite8 Trial Balance
        'adjustments' => ['group' => 'finance', 'filters' => ['range', 'user'], 'method' => 'adjustments', 'landscape' => true],   // Suite8 Adjustment Report
        'deposit_ledger' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'depositLedger', 'landscape' => true],   // Suite8 Deposit Ledger
        'invoice_journal' => ['group' => 'finance', 'filters' => ['range', 'user'], 'method' => 'invoiceJournal', 'landscape' => true],   // Suite8 Invoice Journal
        'tax' => ['group' => 'finance', 'filters' => ['range'], 'method' => 'tax'],
        'department_totals_tax' => ['group' => 'finance', 'filters' => ['date'], 'modes' => ['unbilled', 'all'], 'method' => 'departmentTotalsByTax'],   // P4556
        'deposits_due' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'depositsDue', 'landscape' => true],   // vadesi gelen depozito istekleri
        'history_forecast' => ['group' => 'occupancy', 'filters' => ['range'], 'method' => 'historyForecast', 'landscape' => true],
        'revenue_by_room' => ['group' => 'finance', 'filters' => ['range', 'room_type'], 'method' => 'revenueByRoom'],
        'forecast_segment' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'forecastSegment', 'landscape' => true],
        'acg_summary' => ['group' => 'rates', 'filters' => ['range'], 'modes' => ['arrival', 'departure'], 'method' => 'acgSummary'],
        'rate_distribution' => ['group' => 'rates', 'filters' => ['range'], 'default_days' => 0, 'method' => 'rateDistribution'],
        'discounts' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'discounts'],
        'blocks_by_type' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'blocksByType'],
        'rate_changes' => ['group' => 'rates', 'filters' => ['range', 'user'], 'method' => 'rateChanges', 'landscape' => true],
        'migration_reconciliation' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'migrationReconciliation'],
        'by_rate_code' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'byRateCode'],
        'segment_statistics' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'segmentStatistics', 'landscape' => true],   // Suite8 Statistics by Market / Source
        'rate_discrepancy' => ['group' => 'rates', 'filters' => ['range'], 'modes' => ['period', 'in_house', 'created'], 'method' => 'rateDiscrepancy', 'landscape' => true],
        'rate_discrepancy_detailed' => ['group' => 'rates', 'filters' => ['range'], 'modes' => ['period', 'in_house', 'arrival', 'departure'], 'method' => 'rateDiscrepancyDetailed', 'landscape' => true],   // P4329
    ];

    /**
     * Fidelio Suite8'teki rapor numarası (Suite8'de numara rapor adının başındadır, docs/10 §10.6). Yalnız otelin Fidelio ekranından alınmış
     * numaralar: zamanlanmış görevler listesi (docs/10 §10.x) ve fiyat raporları (26.11.2026, docs/10 §10.1); harfsiz numara Suite8 resmî
     * kılavuzundaki standart rapor dosyasından (FCR_PMS_<no>_…), yalnız içeriği bizdeki raporla örtüşüyorsa. Numara uydurulmaz; bilinmeyen
     * raporun numarası yoktur. Birden çok numara: otelde aynı raporun iki sürümü (ör. yönetici raporu C8900 / P4706).
     *
     * @var array<string, list<string>>
     */
    public const FIDELIO = [
        'arrivals' => ['P4002'], 'in_house' => ['P4001'], 'cancellations' => ['C4506'], 'nationality' => ['P4707'], 'free_rooms' => ['C4401'],
        'manager' => ['C8900', 'P4706'], 'department_totals' => ['C4700'], 'daily_revenue' => ['P4520'], 'cashier' => ['C4504'],
        'by_rate_code' => ['C4330'], 'forecast_segment' => ['P4473', 'C4473'], 'acg_summary' => ['P4333'], 'rate_discrepancy' => ['P4324'], 'rate_discrepancy_detailed' => ['P4329'], 'department_totals_tax' => ['P4556'],
        'rate_changes' => ['P4341'], 'rate_distribution' => ['P4039'], 'discounts' => ['P4326'], 'blocks_by_type' => ['P4375'],
        'ar_aging' => ['4610'], 'ar_aging_by_type' => ['4609'], 'commission' => ['4589'],
        'housekeeping_search' => ['4415'],   // rapor ağacında değil: kat hizmetleri ekranından yazdırılır (SCREEN_PRINTS)
    ];

    /**
     * Rapor ağacında olmayan, ekrandan yazdırılan numaralı raporlar: anahtar → [yazdırma route'u, ekranın route'u, ağaçta görüneceği grup].
     * Ağaçta numarasıyla bir satır ekrana götürür (yazdırma yetkisi varsa).
     */
    public const SCREEN_PRINTS = ['housekeeping_search' => ['housekeeping.print', 'housekeeping.index', 'housekeeping']];

    /** Raporun Fidelio numarası ("C8900 / P4706"); yoksa null. */
    public static function number(string $key): ?string
    {
        return isset(self::FIDELIO[$key]) ? implode(' / ', self::FIDELIO[$key]) : null;
    }

    /** Ekrandaki ad: Suite8 gibi numara önde ("P4001 İçerideki misafirler"). */
    public static function label(string $key): string
    {
        return trim(self::number($key).' '.__('pms.reports.r.'.$key));
    }

    /** Rapor ağacı aramasının baktığı metin: numara ve rapor adı bütün dillerde ("in house" Türkçe ekranda da bulur). */
    public static function searchText(string $key): string
    {
        $names = array_map(fn ($l) => __('pms.reports.r.'.$key, [], $l), array_keys(config('app.locales')));

        return trim(self::number($key).' '.implode(' ', array_unique($names)));
    }

    /** Gece kapanışında kapanan günün haliyle saklanan raporlar (rapor ekranında "Gece kapanışı arşivi"). */
    public const NIGHT_AUDIT_PACK = ['manager', 'department_totals', 'daily_revenue', 'journal', 'cashier', 'in_house', 'open_balances', 'ar_aging', 'trial_balance', 'adjustments', 'deposit_ledger', 'invoice_journal', 'tax', 'no_shows', 'pending_movements', 'room_rate_check',
        'arrivals', 'departures', 'cancellations', 'discrepant_rooms', 'room_status', 'credit_limit'];

    /** A5: pakette ertesi günün tarihiyle saklanan raporlar (Suite8: kapanışta yarının geliş listesi basılır). */
    public const NIGHT_AUDIT_NEXT_DAY = ['arrivals'];

    /** A5: kontroller geçtiği anda (oda durumları kapanış adımlarıyla değişmeden önce) alınıp sabitlenen raporlar. */
    public const NIGHT_AUDIT_SNAPSHOT = ['pending_movements', 'discrepant_rooms', 'room_status'];

    /** Rapor grubunun yetkisi; fiyat raporları ön büro yetkisiyle görülür. */
    /** Raporun seçim kipi (modes): bilinmeyen ya da boş değer varsayılan (ilk) kip; kipsiz raporda null. */
    public static function mode(array $report, mixed $value): ?string
    {
        $modes = $report['modes'] ?? [];

        return in_array($value, $modes, true) ? $value : ($modes[0] ?? null);
    }

    public static function permission(string $group): string
    {
        return 'reports.'.($group === 'rates' ? 'front_office' : $group);
    }
}
