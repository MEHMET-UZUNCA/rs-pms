<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reservations\Models\Reservation;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Suite8 Deposit Ledger ve Invoice Journal raporları; gece kapanışı paketinde. */
class DepositLedgerInvoiceJournalTest extends DomainTestCase
{
    private Property $p;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->p = Property::findOrFail($this->property);
    }

    private function report(string $key): array
    {
        $day = $this->p->current_business_date;

        return app(ReportBuilder::class)->run($key, $this->p, ['from' => $day, 'to' => $day]);
    }

    public function test_deposit_ledger_lists_balances_and_matches_trial_balance(): void
    {
        $res = Reservation::query()->where('property_id', $this->property)->where('status', 'confirmed')->firstOrFail();
        $folio = app(FolioService::class)->window($res, 1);
        $deposit = TransactionCode::query()->where('property_id', $this->property)->where('type', 'deposit')->firstOrFail();
        app(PostingService::class)->payment($folio, $deposit, 250);

        $report = $this->report('deposit_ledger');
        $row = collect($report['rows'])->firstWhere('confirmation', $res->confirmation_number);
        $this->assertSame([250.0, 250.0, 250.0], [$row['received'], $row['balance'], $row['today']]);
        $closing = collect($this->report('trial_balance')['rows'])->first(fn ($r) => $r['ledger'] === __('pms.reports.tb.ledgers.deposit')
            && trim($r['line']) === __('pms.reports.tb.lines.closing'))['amount'];
        $this->assertEqualsWithDelta(-$closing, $report['totals']['balance'], 0.001);   // defter eksi tutarla (alacak) tutulur
        $this->assertContains('deposit_ledger', ReportCatalog::NIGHT_AUDIT_PACK);
    }

    public function test_invoice_journal_lists_invoices_and_credit_notes(): void
    {
        $res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();
        $folio = app(FolioService::class)->window($res, 1);
        app(PostingService::class)->charge($folio, TransactionCode::query()->where('property_id', $this->property)->where('code', '510')->firstOrFail(), 100, 1, null, ['no_routing' => true]);
        $invoices = app(InvoiceService::class);
        $id = $invoices->issue($folio->fresh(), ['name' => 'Yılmaz Ltd'], null, true);
        $invoices->credit($id, null);

        $report = $this->report('invoice_journal');
        $rows = collect($report['rows']);
        $number = DB::table('pms_invoices')->where('id', $id)->value('invoice_number');
        $original = $rows->firstWhere('invoice_no', $number);
        $this->assertSame([__('pms.reports.inv.types.invoice'), __('pms.reports.inv.statuses.cancelled'), 'Yılmaz Ltd'], [$original['type'], $original['status'], $original['bill_to']]);
        $credit = $rows->first(fn ($r) => str_ends_with($r['invoice_no'], '← '.$number));
        $this->assertSame(__('pms.reports.inv.types.credit_note'), $credit['type']);
        $this->assertEqualsWithDelta(-$original['gross'], $credit['gross'], 0.001);
        $this->assertEqualsWithDelta(0.0, $report['totals']['gross'] - $rows->sum('gross'), 0.001);
        $this->assertContains('invoice_journal', ReportCatalog::NIGHT_AUDIT_PACK);
    }
}
