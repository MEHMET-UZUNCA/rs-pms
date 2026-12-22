<?php

namespace Tests\Feature\Domain;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Services\TaxRateService;
use App\Domain\Inventory\Models\Room;
use App\Domain\Logo\LogoException;
use App\Domain\Logo\LogoExportService;
use App\Domain\Logo\LogoMappings;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Receivables\ArService;
use App\Domain\Reservations\Services\ReservationService;
use App\Models\User;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Logo aktarımı, PMS tarafı (docs/05): gece kapanışından sonra günlük partiler (gelir, tahsilat, cari borç, cari tahsilat), eksik eşlemede
 * hatalı parti, yeniden üretim, XML dosyası, REST taslağı, gece kapanışıyla mutabakat, ekranlar ve yetkiler.
 */
class LogoExportTest extends DomainTestCase
{
    private const BD = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(TaxRateService::class)->importFidelioRates($this->property, ['100' => 10], CarbonImmutable::parse('2026-01-01'));
    }

    /** Odada misafir (gece 5000 TL), kartla 1000 TL ödeme, 500 TL cariye (City Ledger); carinin 200 TL elle borcu ve 300 TL havale tahsilatı. */
    private function day(): object
    {
        $type = $this->roomType('DBL', 1);
        $rate = $this->rateCode('BAR');
        DB::table('pms_rate_amounts')->insert(['rate_code_id' => $rate, 'room_type_id' => $type, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'price_2' => 5000]);
        $reservations = app(ReservationService::class);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'individual', 'display_name' => 'Örnek, Misafir', 'nationality_code' => 'TR']);
        $res = $reservations->create([
            'property_id' => $this->property, 'profile_id' => $profile, 'room_type_id' => $type, 'rate_code_id' => $rate, 'arrival_date' => self::BD,
            'departure_date' => '2026-12-03', 'adults' => 2,
            'reservation_type_id' => (int) DB::table('pms_reservation_types')->where('property_id', $this->property)->where('code', 'GTD')->value('id'),
            'market_segment_id' => DB::table('pms_market_segments')->insertGetId(['property_id' => $this->property, 'code' => 'TOA', 'name' => 'Tur operatörü']),
            'source_code_id' => DB::table('pms_source_codes')->insertGetId(['property_id' => $this->property, 'code' => 'AGT', 'name' => 'Acente']),
        ]);
        $reservations->assignRoom($res, Room::query()->where('number', 'DBL1')->firstOrFail());
        $res = $reservations->checkIn($res->fresh());
        $folio = Folio::query()->where('reservation_id', $res->id)->where('window', 1)->firstOrFail();
        $postings = app(PostingService::class);
        $postings->payment($folio->fresh(), TransactionCode::find($this->code('910')), 1000);
        $ar = app(ArService::class);
        $profile = DB::table('pms_profiles')->insertGetId(['property_id' => $this->property, 'type' => 'company', 'company_name' => 'Cari Ltd', 'display_name' => 'Cari Ltd',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $account = DB::table('pms_ar_accounts')->find($ar->saveAccount($this->property, ['profile_id' => $profile, 'name' => 'Cari Ltd', 'status' => 'active',
            'payment_terms_days' => 30, 'currency_code' => 'TRY'], null, null));
        $transfer = $postings->payment($folio->fresh(), TransactionCode::find($this->code('903')), 500);
        $ar->cityLedger($account, $transfer, 'CL', null);
        $ar->manualCharge($account, 200, self::BD, 'Elle', null);
        $bank = (int) TransactionCode::where('property_id', $this->property)->where('type', 'payment')->where('payment_kind', 'bank_transfer')->value('id');
        $ar->payment($account, $bank, 300, self::BD, 'EFT', null);

        return $account;
    }

    /** Eşleme ekranındaki bütün kalemlere hesap (eksiği kalmaz). */
    private function mapAll(): void
    {
        foreach (LogoMappings::rows($this->property) as $type => $rows) {
            foreach ($rows as $r) {
                LogoMappings::save($this->property, $type, $r->key, '600.'.$type.'.'.$r->key, $type === 'transaction_code' ? 'FO' : null);
            }
        }
    }

    private function batches(?string $status = null): Collection
    {
        return DB::table('pms_logo_export_batches')->where('business_date', self::BD)->when($status, fn ($q) => $q->where('status', $status))->orderBy('id')->get();
    }

    private function user(string $role): User
    {
        $user = User::create(['username' => $role.'1', 'name' => $role, 'email' => strtolower($role).'@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', $role)->value('id')]);

        return $user;
    }

    public function test_night_audit_batches_fail_without_mapping_then_regenerate_balanced_and_reconcile(): void
    {
        $this->day();
        app(NightAuditService::class)->run($this->property);

        // Kapanış partileri üretti; eşleme yok → hepsi hatalı, satırsız, neyin eksik olduğu yazılı
        $this->assertSame(LogoExportService::TYPES, $this->batches()->pluck('type')->all());
        $this->assertSame(['failed'], $this->batches()->pluck('status')->unique()->values()->all());
        $this->assertStringContainsString('100', $this->batches()->firstWhere('type', 'daily_revenue')->error);
        $this->assertSame(0, DB::table('pms_logo_export_lines')->count());

        $this->mapAll();
        $logo = app(LogoExportService::class);
        foreach ($this->batches('failed') as $b) {
            $new = $logo->generate($this->property, self::BD, $b->type, null, true);
            $this->assertSame('draft', $new->status, (string) $new->error);
            $this->assertSame((int) $b->id, (int) $new->replaces_batch_id);
            $this->assertSame((float) $new->total_debit, (float) $new->total_credit);
        }
        $this->assertCount(4, $this->batches('cancelled'));

        $revenue = $this->batches('draft')->firstWhere('type', 'daily_revenue');
        $this->assertSame(5000.0, (float) $revenue->total_debit);   // misafir defteri brüt; gelir net + KDV alacak
        $lines = DB::table('pms_logo_export_lines')->where('batch_id', $revenue->id)->get();
        $this->assertSame(['600.ledger.guest'], $lines->where('debit', '>', 0)->pluck('account_code')->all());
        $this->assertSame('FO', $lines->firstWhere('account_code', '600.transaction_code.'.$this->code('100'))->cost_center);

        $collections = DB::table('pms_logo_export_lines')->where('batch_id', $this->batches('draft')->firstWhere('type', 'collections')->id)->get();
        $this->assertSame(1000.0, (float) $collections->firstWhere('account_code', '600.transaction_code.'.$this->code('910'))->debit);   // City Ledger kasaya girmez
        $this->assertNull($collections->firstWhere('account_code', '600.transaction_code.'.$this->code('903')));

        // Mutabakat: gece kapanışının günlük geliri, ödemeleri ve defter hareketleri = partiler
        $recon = collect($logo->reconcile($this->property, self::BD))->keyBy('key');
        foreach ($recon as $key => $r) {
            $this->assertTrue($r['ok'], $key.': '.json_encode($r));
        }
        $this->assertSame(1000.0, $recon['collections']['actual']);
        $this->assertSame(500.0, $recon['city_ledger']['actual']);
        $this->assertSame(300.0, $recon['ar_payments']['actual']);
    }

    public function test_generation_is_idempotent_regenerate_is_audited_and_missing_mapping_can_hold_the_audit(): void
    {
        $this->day();
        GlobalSettings::save($this->property, 'logo', ['block_audit_on_missing_mapping' => true], null);
        try {
            app(NightAuditService::class)->run($this->property);
            $this->fail('Eksik Logo eşlemesiyle gece kapanışı yapıldı');
        } catch (NightAuditException $e) {
            $this->assertStringContainsString('Logo', $e->getMessage());
        }
        $this->assertSame(self::BD, DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'));

        $this->mapAll();
        app(NightAuditService::class)->run($this->property);
        $this->assertSame(['draft'], $this->batches()->pluck('status')->unique()->values()->all());
        $this->assertNotNull($this->batches()->first()->reconciliation);

        // Aynı gün tekrar üretim aynı partiyi döndürür; yeniden üretim eskisini iptal eder, denetim kaydı yazar
        $logo = app(LogoExportService::class);
        $first = $this->batches()->firstWhere('type', 'collections');
        $this->assertSame((int) $first->id, (int) $logo->generate($this->property, self::BD, 'collections')->id);
        $this->assertSame(4, $this->batches()->count());
        $new = $logo->generate($this->property, self::BD, 'collections', null, true);
        $this->assertSame('cancelled', DB::table('pms_logo_export_batches')->where('id', $first->id)->value('status'));
        $this->assertSame((int) $first->id, (int) $new->replaces_batch_id);
        $this->assertTrue(DB::table('pms_audit_logs')->where('auditable_type', 'logo_batch')->where('auditable_id', $new->id)->where('action', 'regenerated')->exists());

        // Gönderilen satır değiştirilemez (FinancialRecordGuard)
        $this->expectException(\Throwable::class);
        DB::table('pms_logo_export_lines')->where('batch_id', $new->id)->update(['debit' => 1]);
    }

    /** Logo düşük (b): "son 90 günde kullanılan" otelin iş gününe göre; saat başka bir günü gösterse de değişmez. */
    public function test_used_in_last_90_days_follows_business_date(): void
    {
        $this->day();
        $used = fn () => collect(LogoMappings::rows($this->property)['transaction_code'])->firstWhere('key', $this->code('910'))->used;
        $this->assertTrue($used());
        $this->travelTo(CarbonImmutable::parse('2027-06-01'));   // sunucu saati iş gününden çok ileride
        $this->assertTrue($used());
        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2027-06-01']);
        $this->assertFalse($used());
    }

    public function test_xml_file_and_not_configured_rest(): void
    {
        $this->day();
        $this->mapAll();
        GlobalSettings::save($this->property, 'logo', ['firm_no' => '125', 'division' => '1'], null);
        app(NightAuditService::class)->run($this->property);
        $batch = $this->batches()->firstWhere('type', 'daily_revenue');
        $logo = app(LogoExportService::class);

        try {
            $logo->export($batch, 'rest');
            $this->fail('REST yapılandırılmadan gönderildi');
        } catch (LogoException $e) {
            $this->assertStringContainsString('REST', $e->getMessage());
        }
        $this->assertSame('draft', DB::table('pms_logo_export_batches')->where('id', $batch->id)->value('status'));

        $file = $logo->export($batch, 'xml');
        $this->assertSame('logo_125_20261201_daily_revenue_'.$batch->id.'.xml', $file['file_name']);
        $xml = simplexml_load_string($file['content']);
        $this->assertSame('01.12.2026', (string) $xml->GL_VOUCHER->DATE);
        $this->assertSame('1', (string) $xml->GL_VOUCHER->DIVISION);
        $this->assertSame('5000.00', (string) $xml->GL_VOUCHER->TOTAL_DEBIT);
        $rows = $xml->GL_VOUCHER->TRANSACTIONS->TRANSACTION;
        $this->assertSame((int) $batch->line_count, count($rows));
        $this->assertSame(['600.ledger.guest', '0', '5000.00'], [(string) $rows[0]->GL_CODE, (string) $rows[0]->SIGN, (string) $rows[0]->DEBIT]);
        // Logo düşük (a): fiş açıklaması iç anahtar taşımaz; mutabakat anahtarı satır tablosunda
        $this->assertSame(__('pms.logo.ledgers.guest'), (string) $rows[0]->DESCRIPTION);
        $this->assertStringNotContainsString('[', $file['content']);
        $this->assertSame('guest', DB::table('pms_logo_export_lines')->where('batch_id', $batch->id)->where('line_no', 1)->value('source_key'));
        $this->assertSame('exported', DB::table('pms_logo_export_batches')->where('id', $batch->id)->value('status'));
    }

    public function test_screens_and_permissions(): void
    {
        $this->day();
        $acc = $this->user('ACC');
        $sup = $this->user('SUP');
        app(NightAuditService::class)->run($this->property);   // iş günü 02.12; 01.12 partileri hatalı (eşleme yok)

        $this->actingAs($acc)->get('/settings/logo')->assertOk()->assertSee('data-logo-missing', false)->assertSee(__('pms.logo.types.tax'));
        $code = $this->code('100');
        $this->actingAs($acc)->post('/settings/logo', ['map' => ['transaction_code' => [$code => ['account' => '600.01', 'cost_center' => 'ODA']],
            'ledger' => ['guest' => ['account' => '120.01', 'cost_center' => '']]]])->assertRedirect('/settings/logo');
        $this->assertSame('600.01', LogoMappings::rows($this->property)['transaction_code']->firstWhere('key', $code)->account);
        $this->assertSame('120.01', (new LogoMappings($this->property))->resolve('ledger', 'guest')->account);
        $this->mapAll();

        $this->actingAs($acc)->get('/logo?date=01.12.2026')->assertOk()->assertSee('data-logo-batches', false)->assertSee(__('pms.logo.recon.revenue_gross'));
        // Hatalı parti: aktarım yetkisi yeniden üretir; hazır parti için "yeniden üretme" yetkisi gerekir
        $failed = $this->batches()->firstWhere('type', 'daily_revenue');
        $this->actingAs($acc)->post('/logo/'.$failed->id.'/regenerate')->assertSessionHas('status', __('pms.logo.regenerated'));
        $draft = $this->batches('draft')->first();
        $this->actingAs($acc)->post('/logo/'.$draft->id.'/regenerate')->assertSessionHas('error', __('pms.logo.err_regenerate'));
        $this->actingAs($sup)->post('/logo/'.$draft->id.'/regenerate')->assertSessionHas('status');

        // Açık iş günü üretilmez; kapanmış günün eksik partileri üretilir
        $this->actingAs($acc)->post('/logo/generate', ['date' => '02.12.2026'])->assertSessionHas('error', __('pms.logo.err_open_day'));
        $this->actingAs($acc)->post('/logo/generate', ['date' => '01.12.2026'])->assertSessionHas('status');

        $ready = $this->batches('draft')->first();
        $this->actingAs($acc)->get('/logo/'.$ready->id.'/download')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        // Düşük u: indirme (GET) yan etkisiz; "aktarıldı" işareti ayrı POST (CSRF) ile
        $row = fn () => DB::table('pms_logo_export_batches')->where('id', $ready->id)->first(['status', 'attempts', 'exported_at']);
        $this->assertSame(['draft', 0, null], [$row()->status, (int) $row()->attempts, $row()->exported_at]);
        $this->actingAs($acc)->get('/logo/'.$ready->id.'/send')->assertStatus(405);
        $this->actingAs($acc)->get('/logo?date=01.12.2026')->assertOk()->assertSee('data-logo-mark', false);
        $this->actingAs($acc)->post('/logo/'.$ready->id.'/send')->assertSessionHas('status', __('pms.logo.marked_exported'));
        $this->assertSame(['exported', 1], [$row()->status, (int) $row()->attempts]);
        $this->actingAs($acc)->get('/logo/'.$ready->id.'/download')->assertOk();   // aktarılmış parti yeniden indirilebilir, sayaç artmaz
        $this->assertSame(1, (int) $row()->attempts);
        GlobalSettings::save($this->property, 'logo', ['transport' => 'lobjects'], null);
        $this->actingAs($acc)->post('/logo/'.$ready->id.'/send')->assertSessionHas('error');

        // Logo düşük (c): Logo'ya aktarılmış parti: uyarı, gerekçe zorunlu, gerekçe denetim kaydında
        $this->assertSame('exported', DB::table('pms_logo_export_batches')->where('id', $ready->id)->value('status'));
        $this->actingAs($sup)->get('/logo?date=01.12.2026')->assertOk()->assertSee('data-logo-regenerate-reason', false);
        $this->actingAs($sup)->post('/logo/'.$ready->id.'/regenerate')->assertSessionHas('error', __('pms.logo.err_regenerate_reason'));
        $this->assertSame('exported', DB::table('pms_logo_export_batches')->where('id', $ready->id)->value('status'));
        $this->actingAs($sup)->post('/logo/'.$ready->id.'/regenerate', ['reason' => 'Logo fişi 4711 ters kayıtla kapatıldı'])->assertSessionHas('status');
        $audit = DB::table('pms_audit_logs')->where('auditable_type', 'logo_batch')->where('action', 'regenerated')->orderByDesc('id')->first();
        $this->assertSame('Logo fişi 4711 ters kayıtla kapatıldı', json_decode((string) $audit->new_values, true)['reason']);
        $this->assertSame('cancelled', DB::table('pms_logo_export_batches')->where('id', $ready->id)->value('status'));
        // Servis de gerekçesiz yeniden üretmez
        $again = $this->batches('draft')->firstWhere('type', $ready->type);
        app(LogoExportService::class)->export($again, 'xml');
        try {
            app(LogoExportService::class)->generate($this->property, self::BD, $ready->type, null, true);
            $this->fail('Aktarılmış parti gerekçesiz yeniden üretildi');
        } catch (LogoException $e) {
            $this->assertSame(__('pms.logo.err_regenerate_reason'), $e->getMessage());
        }

        // Yetkisiz rol ekranı açamaz
        $this->actingAs($this->user('FOA'))->get('/logo')->assertForbidden();
        $this->actingAs(User::where('username', 'FOA1')->first())->get('/settings/logo')->assertForbidden();
    }
}
