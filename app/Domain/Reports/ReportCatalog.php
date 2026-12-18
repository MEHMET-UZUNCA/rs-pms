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

    /** @var array<string, array{group: string, filters: list<string>, method: string, landscape?: bool}> */
    public const REPORTS = [
        'arrivals' => ['group' => 'front_office', 'filters' => ['date', 'room_type', 'unassigned'], 'method' => 'arrivals', 'landscape' => true],
        'departures' => ['group' => 'front_office', 'filters' => ['date'], 'method' => 'departures'],
        'in_house' => ['group' => 'front_office', 'filters' => ['date', 'room_type'], 'method' => 'inHouse', 'landscape' => true],
        'cancellations' => ['group' => 'front_office', 'filters' => ['range'], 'method' => 'cancellations'],
        'room_rate_check' => ['group' => 'front_office', 'filters' => ['date', 'room_type'], 'method' => 'roomRateCheck', 'landscape' => true],   // A3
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
        'trial_balance' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'trialBalance'],   // Suite8 Trial Balance
        'adjustments' => ['group' => 'finance', 'filters' => ['range', 'user'], 'method' => 'adjustments', 'landscape' => true],   // Suite8 Adjustment Report
        'deposit_ledger' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'depositLedger', 'landscape' => true],   // Suite8 Deposit Ledger
        'invoice_journal' => ['group' => 'finance', 'filters' => ['range', 'user'], 'method' => 'invoiceJournal', 'landscape' => true],   // Suite8 Invoice Journal
        'tax' => ['group' => 'finance', 'filters' => ['range'], 'method' => 'tax'],
        'history_forecast' => ['group' => 'occupancy', 'filters' => ['range'], 'method' => 'historyForecast', 'landscape' => true],
        'revenue_by_room' => ['group' => 'finance', 'filters' => ['range', 'room_type'], 'method' => 'revenueByRoom'],
        'forecast_segment' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'forecastSegment', 'landscape' => true],
        'acg_summary' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'acgSummary'],
        'rate_distribution' => ['group' => 'rates', 'filters' => [], 'method' => 'rateDistribution'],
        'discounts' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'discounts'],
        'blocks_by_type' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'blocksByType'],
        'rate_changes' => ['group' => 'rates', 'filters' => ['range', 'user'], 'method' => 'rateChanges', 'landscape' => true],
        'migration_reconciliation' => ['group' => 'finance', 'filters' => ['date'], 'method' => 'migrationReconciliation'],
        'by_rate_code' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'byRateCode'],
        'segment_statistics' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'segmentStatistics', 'landscape' => true],   // Suite8 Statistics by Market / Source
        'rate_discrepancy' => ['group' => 'rates', 'filters' => ['range'], 'method' => 'rateDiscrepancy', 'landscape' => true],
    ];

    /** Gece kapanışında kapanan günün haliyle saklanan raporlar (rapor ekranında "Gece kapanışı arşivi"). */
    public const NIGHT_AUDIT_PACK = ['manager', 'department_totals', 'daily_revenue', 'journal', 'cashier', 'in_house', 'open_balances', 'ar_aging', 'trial_balance', 'adjustments', 'deposit_ledger', 'invoice_journal', 'tax', 'no_shows', 'pending_movements', 'room_rate_check',
        'arrivals', 'departures', 'cancellations', 'discrepant_rooms', 'room_status', 'credit_limit'];

    /** A5: pakette ertesi günün tarihiyle saklanan raporlar (Suite8: kapanışta yarının geliş listesi basılır). */
    public const NIGHT_AUDIT_NEXT_DAY = ['arrivals'];

    /** A5: kontroller geçtiği anda (oda durumları kapanış adımlarıyla değişmeden önce) alınıp sabitlenen raporlar. */
    public const NIGHT_AUDIT_SNAPSHOT = ['pending_movements', 'discrepant_rooms', 'room_status'];

    /** Rapor grubunun yetkisi; fiyat raporları ön büro yetkisiyle görülür. */
    public static function permission(string $group): string
    {
        return 'reports.'.($group === 'rates' ? 'front_office' : $group);
    }
}
