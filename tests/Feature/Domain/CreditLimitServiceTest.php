<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\CreditLimitService;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;

/** SORU-19 / 2: kredi limiti çözümü (folyo → rezervasyon → varsayılan), bakiye kapsamı ve aşım listesi. */
class CreditLimitServiceTest extends DomainTestCase
{
    private Reservation $res;

    private CreditLimitService $limits;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->res = Reservation::whereHas('profile', fn ($q) => $q->where('last_name', 'Yılmaz'))->firstOrFail();   // içeride
        $this->limits = app(CreditLimitService::class);
    }

    private function charge(Folio $folio, float $amount): void
    {
        app(PostingService::class)->charge($folio, TransactionCode::query()->findOrFail($this->code('350')), $amount, 1, null, ['no_routing' => true]);
    }

    public function test_limit_resolution_balance_scope_and_over_limit_list(): void
    {
        $w1 = app(FolioService::class)->window($this->res, 1);
        $w2 = app(FolioService::class)->window($this->res, 2);
        DB::table('pms_reservations')->update(['credit_limit' => null]);
        DB::table('pms_folios')->update(['credit_limit' => null]);
        $this->assertNull($this->limits->limit($w1->fresh()));
        $this->assertNull($this->limits->exceeds($w1->fresh(), 999999));

        // varsayılan: rezervasyonun açık pencerelerinin toplamına
        GlobalSettings::save($this->property, 'billing', ['default_credit_limit' => 100.0], null);
        $base = $this->limits->balance($w1->fresh(), 'reservation');
        $this->charge($w2, 60);
        $this->assertSame('default', $this->limits->limit($w1->fresh())['source']);
        $this->assertEqualsWithDelta($base + 60, $this->limits->balance($w1->fresh()), 0.001);

        // rezervasyon limiti varsayılanı geçer; folyo limiti yalnız kendi bakiyesine bakar
        DB::table('pms_reservations')->where('id', $this->res->id)->update(['credit_limit' => $base + 100]);
        $this->assertSame(['limit' => $base + 100, 'source' => 'reservation'], $this->limits->limit($w1->fresh()));
        $this->assertNull($this->limits->exceeds($w1->fresh(), 40));
        $over = $this->limits->exceeds($w1->fresh(), 50);
        $this->assertSame(['reservation', 10.0], [$over['source'], $over['over']]);
        DB::table('pms_folios')->where('id', $w2->id)->update(['credit_limit' => 50]);
        $this->assertSame(['limit' => 50.0, 'source' => 'folio'], $this->limits->limit($w2->fresh()));
        $this->assertEqualsWithDelta(60, $this->limits->balance($w2->fresh()), 0.001);

        // aşım listesi: pencere 2 (folyo limiti 50, bakiye 60) bir satır; rezervasyon kapsamı aşılmadı
        $rows = $this->limits->overLimit($this->property)->where('reservation_id', $this->res->id)->values();
        $this->assertCount(1, $rows);
        $this->assertSame([(int) $w2->id, 'folio', 10.0], [$rows[0]->folio_id, $rows[0]->source, $rows[0]->over]);
        $this->assertSame($this->res->confirmation_number, $rows[0]->confirmation_number);

        // rezervasyonsuz hesaba varsayılan uygulanmaz
        $pm = Folio::query()->whereNull('reservation_id')->first();
        if ($pm) {
            DB::table('pms_folios')->where('id', $pm->id)->update(['credit_limit' => null]);
            $this->assertNull($this->limits->limit($pm->fresh()));
        }
    }
}
