<?php

namespace Tests\Feature\Http;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Cashiering\Services\InvoiceService;
use App\Domain\Cashiering\Services\PostingService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** Kasa — QA: faturalanmış kayıt başka folyoya aktarılamaz ve düzeltilemez (fatura ile folyo tutarlı kalmalı; Suite8: faturalanmış kayıt kilitli). */
class CashieringScenarioTest extends DomainTestCase
{
    private Folio $a;

    private Folio $b;

    private Posting $charge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $folios = Folio::query()->where('property_id', $this->property)->where('status', 'open')->whereNotNull('reservation_id')->orderBy('id')->limit(2)->get();
        [$this->a, $this->b] = [$folios[0], $folios[1]];
        $code = TransactionCode::query()->where('property_id', $this->property)->where('code', '356')->firstOrFail();
        $this->charge = app(PostingService::class)->charge($this->a, $code, 120);
        app(InvoiceService::class)->issue($this->a->fresh(), ['name' => 'QA'], null, true);
        $this->charge->refresh();
        $this->assertNotNull($this->charge->invoice_id);
    }

    public function test_invoiced_posting_cannot_be_transferred(): void
    {
        $this->expectException(PostingException::class);
        app(PostingService::class)->transfer($this->charge, $this->b);
    }

    public function test_invoiced_posting_cannot_be_reversed_without_credit_note(): void
    {
        $gross = (float) DB::table('pms_invoices')->where('id', $this->charge->invoice_id)->value('total_gross');
        try {
            app(PostingService::class)->reverse($this->charge);
        } catch (PostingException) {
            $this->assertTrue(true);

            return;
        }
        $credit = DB::table('pms_invoices')->where('folio_id', $this->a->id)->where('type', '!=', 'invoice')->count();
        $this->assertGreaterThan(0, $credit, "faturalı ({$gross}) kayıt düzeltildi ama iade faturası / credit note yok");
    }
}
