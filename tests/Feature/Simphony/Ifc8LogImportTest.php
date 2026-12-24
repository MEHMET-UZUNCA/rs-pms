<?php

namespace Tests\Feature\Simphony;

use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Pos\Simphony\Ifc8LogImporter;
use App\Domain\Pos\Simphony\Ifc8LogReader;
use App\Domain\Pos\Simphony\MessageHandler;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\Health\SystemHealth;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Domain\DomainTestCase;

/**
 * IFC8 log klasörü kaynağı (docs/04-simphony.md §4.7). Satırlar gerçek M87POS_SPH_IFC1_*.RTF biçimindedir; adlar ve numaralar değiştirilmiştir.
 * Örnek veri: oda 1102 Yılmaz (içeride), Rocks Patisserie RVC 15, Cafe Rocks RVC 3.
 */
class Ifc8LogImportTest extends DomainTestCase
{
    private string $dir;

    private object $interface;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->dir = storage_path('framework/testing/ifc8-'.getmypid());
        File::deleteDirectory($this->dir);
        File::ensureDirectoryExists($this->dir);
        DB::table('pms_pos_interfaces')->where('system', 'simphony')->update(['source' => 'ifc8_log', 'log_path' => $this->dir, 'is_active' => true]);
        $this->interface = DB::table('pms_pos_interfaces')->where('system', 'simphony')->first();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private const HEAD = "{\\rtf1\\ansi\\ansicpg1252\\deff0\\deflang1033{\\fonttbl{\\f0\\fnil Arial Unicode MS;}{\\f1\\fnil\\fcharset0 Arial;}}\r\n\\viewkind4\\uc1\\pard\\cf1\\f0\\fs16 \r\n";

    private const FOOT = "\\cf0\\f1\\fs17 \r\n\\par }\r\n\0";

    /** 1102 Yılmaz: Rocks Patisserie, 670 satış − 70 indirim = 600 (kuruş). */
    private static function roomCharge(string $check = '3013', string $ws = '000000006', string $post = '02 '): string
    {
        return "\\par [12.01/11:36:46]#0/1 <= <PostRequest xmlns=\"x-schema:PostRequestSchema_I\" RoomNum=\"1102\" GuestName=\"YILMAZ\" PostInformation=\"1102\" PostListItemNum=\"1\" RequestType=\"15\" CreditlimitOverride=\"N\" TotalAmount=\"60000\" PaymentMethod=\"601\" Covers=\"2\" SalesOutlet=\"15\" ServingTime=\"1\" CheckNum=\"{$check}\" PostNum=\"{$post}\" Subtotal1=\"67000\" Tax1=\"60000\" Discount1=\"-7000\" PostRoute=\"601\" PostType=\"C\" UserID=\"1010\" WSNum=\"{$ws}\" Date=\"261201\" Time=\"113646\"/>\\cf1 \r\n"
            ."\\par [12.01/11:36:47]#1/0 => <PostAnswer xmlns=\"x-schema:PostAnswerSchema_O\" RoomNum=\"1102\" GuestNum=\"400001\" GuestName=\"YILMAZ\" AnswerStat=\"OK\" ClearText=\"Command or request successful\" PostNum=\"{$post}\" PathId=\"1\" UserID=\"1010\" WSNum=\"{$ws}\"/>\\cf2 \r\n"
            ."\\par [12.01/11:36:48]#0/1 <= <GuestCheckdetail xmlns=\"x-schema:GuestCheckdetailSchema_I\" CheckNum=\"{$check}\" ClearText=\" \\u9689?                @START@                  \\u9689?            ROCKS PATISSERIE             \\u9689?1010 TEST GARSON                         \\u9689?  1 PASTA                        670.00 \\u9689?\"/>\\cf1 \r\n";
    }

    /** Cafe Rocks nakit (131) — odasız; Fidelio 9901/POS CASH diye cevaplar. Ardından bulunamayan oda (NG). */
    private const CASH_AND_NG = "\\par [12.01/11:40:01]#0/1 <= <PostRequest xmlns=\"x-schema:PostRequestSchema_I\" RequestType=\"1\" CreditlimitOverride=\"N\" TotalAmount=\"25900\" PaymentMethod=\"131\" Covers=\"1\" SalesOutlet=\"3\" ServingTime=\"1\" CheckNum=\"331456\" PostNum=\"01 \" Subtotal2=\"37000\" Tax1=\"25900\" Discount2=\"-11100\" PostRoute=\"131\" PostType=\"C\" UserID=\"1034\" WSNum=\"000000008\" Date=\"261201\" Time=\"113950\"/>\\cf1 \r\n"
        ."\\par [12.01/11:40:02]#1/0 => <PostAnswer xmlns=\"x-schema:PostAnswerSchema_O\" RoomNum=\"9901\" GuestNum=\"586119\" GuestName=\"POS CASH\" AnswerStat=\"OK\" ClearText=\"Command or request successful\" PostNum=\"01 \" PathId=\"1\" UserID=\"1034\" WSNum=\"000000008\"/>\\cf2 \r\n"
        ."\\par [12.01/11:41:10]#0/1 <= <PostInquiry xmlns=\"x-schema:PostInquirySchema_I\" PostInformation=\"999\" MaximumGuestsNum=\"20\" WSNum=\"000000007\" PostNum=\"01 \" RequestType=\"14\" Date=\"261201\" Time=\"114110\"/>\\cf1 \r\n"
        ."\\par [12.01/11:41:10]#1/0 => <PostAnswer xmlns=\"x-schema:PostAnswerSchema_O\" AnswerStat=\"NG\" ClearText=\"Guest not found\" PostNum=\"01 \" PathId=\"1\" WSNum=\"000000007\"/>\\cf2 \r\n"
        ."\\par [12.01/11:42:00]#0/1 <= <PostRequest xmlns=\"x-schema:PostRequestSchema_I\" RoomNum=\"2999\" GuestName=\"DENEME\" PostInformation=\"2999\" PostListItemNum=\"1\" RequestType=\"15\" CreditlimitOverride=\"N\" TotalAmount=\"10000\" PaymentMethod=\"601\" Covers=\"1\" SalesOutlet=\"3\" ServingTime=\"1\" CheckNum=\"331457\" PostNum=\"02 \" Subtotal1=\"10000\" Tax1=\"10000\" PostRoute=\"601\" PostType=\"C\" UserID=\"1010\" WSNum=\"000000007\" Date=\"261201\" Time=\"114200\"/>\\cf1 \r\n"
        ."\\par [12.01/11:42:01]#1/0 => <PostAnswer xmlns=\"x-schema:PostAnswerSchema_O\" AnswerStat=\"NG\" ClearText=\"Guest not found\" PostNum=\"02 \" PathId=\"1\" WSNum=\"000000007\"/>\\cf2 \r\n";

    /** IFC8 gibi yazar: başlık + satırlar + kapanış (her yazışta kapanış yeniden yazılır). */
    private function write(string $body, string $name = 'M87POS_SPH_IFC1_12.01.RTF'): void
    {
        file_put_contents($this->dir.'/'.$name, self::HEAD.$body.self::FOOT);
    }

    private function import(): array
    {
        return app(Ifc8LogImporter::class)->run(DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->first());
    }

    /** Son satır bir sonraki tura kalır: ardından bir satır gelince işlenir. */
    private const TICK = "\\par [12.01/11:59:59]#0/0 -> \\'01000000006MF_ENH          \\'02\\'1c01 FO_FI_VERSION\\'03ABCD\\'04\\cf4 \r\n";

    public function test_reader_decodes_rtf_lines_and_receipt(): void
    {
        $events = (new Ifc8LogReader)->parse(self::roomCharge());
        $this->assertSame(['PostRequest', 'PostAnswer', 'GuestCheckdetail'], array_column($events, 'type'));
        $this->assertSame(['60000', '601', '15', '-7000'], [$events[0]['attrs']['TotalAmount'], $events[0]['attrs']['PaymentMethod'], $events[0]['attrs']['SalesOutlet'], $events[0]['attrs']['Discount1']]);
        $this->assertSame('OK', $events[1]['attrs']['AnswerStat']);
        $receipt = Ifc8LogReader::receipt($events[2]['attrs']['ClearText']);
        $this->assertStringContainsString("ROCKS PATISSERIE\n1010 TEST GARSON", str_replace("\r\n", "\n", $receipt));
        $this->assertSame('ŞÖ', (new Ifc8LogReader)->decode("\\'de\\'d6"));   // Windows-1254
    }

    public function test_imports_checks_once_without_touching_folios_while_fidelio_is_live(): void
    {
        $res = Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail();
        $before = (float) $res->folios()->sum('balance');

        $this->write(self::roomCharge().self::CASH_AND_NG.self::TICK);
        $stats = $this->import();
        $this->assertSame(['files' => 1, 'accepted' => 2, 'rejected' => 1, 'receipts' => 1, 'posted' => 0], $stats);

        $rows = DB::table('pms_pos_postings')->orderBy('id')->get();
        $this->assertSame([['1102', 600.0, 'accepted', null], ['9901', 259.0, 'accepted', null], ['2999', 100.0, 'rejected', 'Guest not found']],
            $rows->map(fn ($r) => [$r->room_number, (float) $r->total_amount, $r->status, $r->reject_reason])->all());
        $this->assertSame((int) DB::table('pms_outlets')->where('simphony_rvc_number', 15)->value('id'), (int) $rows[0]->outlet_id);
        $this->assertSame(['3013', '6', 2, '2026-12-01'], [$rows[0]->check_number, $rows[0]->workstation, (int) $rows[0]->covers, $rows[0]->pos_business_date]);
        $sub = json_decode($rows[0]->subtotals, true);
        $this->assertSame(['ifc8', 601, [1 => 670], [1 => -70], 'YILMAZ', '400001'], [$sub['source'], $sub['tender'], $sub['sales'], $sub['discounts'], $sub['guest_name'], $sub['fidelio_guest']]);
        $this->assertStringContainsString('1 PASTA', $rows[0]->receipt_text);
        $this->assertSame($before, (float) $res->folios()->sum('balance'));   // folyoya yazılmadı
        $this->assertSame(0, DB::table('pms_postings')->where('source', 'simphony')->count());

        // IFC8 dosyayı yeniden yazar (aynı içerik + yeni satır): yalnız yeni çek eklenir
        $this->write(self::roomCharge().self::CASH_AND_NG.self::TICK.self::roomCharge('3014', '000000009', '05 ').self::TICK);
        $this->assertSame(1, $this->import()['accepted']);
        $this->assertSame(4, DB::table('pms_pos_postings')->count());

        // Durum sıfırlansa (dosya baştan okunsa) bile çift kayıt olmaz
        DB::table('pms_settings')->where('key', Ifc8LogImporter::STATE)->delete();
        $this->import();
        $this->assertSame(4, DB::table('pms_pos_postings')->count());
        $this->assertNotNull(DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->value('log_last_read_at'));
    }

    public function test_last_line_and_unanswered_request_wait_for_next_read(): void
    {
        // Cevap henüz yazılmamış: istek bekler
        $lines = explode("\r\n", self::roomCharge());
        $this->write($lines[0]."\r\n".self::TICK);
        $this->assertSame(0, $this->import()['accepted']);
        // Cevap geldi ama dosyanın son satırı (IFC8 biçim kodlarını yeniden yazar): bir sonraki satıra kadar bekler
        $this->write($lines[0]."\r\n".self::TICK.$lines[1]."\r\n");
        $this->assertSame(0, $this->import()['accepted']);
        $this->write($lines[0]."\r\n".self::TICK.$lines[1]."\r\n".self::TICK);
        $this->assertSame(1, $this->import()['accepted']);
        $this->assertSame(1, DB::table('pms_pos_postings')->count());
    }

    /** Günü bitmiş dosyanın son satırı da okunur (yeni günün dosyası açılmış); içinde yazılan dosyada son satır yine bekler. */
    public function test_last_check_of_a_finished_day_is_not_lost(): void
    {
        $lines = explode("\r\n", self::roomCharge());
        $this->write($lines[0]."\r\n".$lines[1]."\r\n");
        touch($this->dir.'/M87POS_SPH_IFC1_12.01.RTF', time() - 3600);
        $this->assertSame(0, $this->import()['accepted']);   // yenisi yok: dosya sürüyor olabilir
        $this->write(self::TICK, 'M87POS_SPH_IFC1_12.02.RTF');
        $this->assertSame(1, $this->import()['accepted']);
        $this->import();
        $this->assertSame(1, DB::table('pms_pos_postings')->count());
    }

    /** Paylaşımın bağlantısı düşünce yerinde boş klasör kalır: sessizce "okundu" görünmez. */
    public function test_empty_folder_is_reported(): void
    {
        $this->import();
        $this->assertStringContainsString($this->dir, (string) DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->value('log_error'));
        $row = collect(app(SystemHealth::class)->run())->first(fn ($r) => str_starts_with($r['check'], 'Servis: simphony'));
        $this->assertSame('warn', $row['status']);
        $this->write(self::TICK);
        $this->import();
        $this->assertNull(DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->value('log_error'));
    }

    public function test_post_to_folio_uses_outlet_mappings_like_direct_link(): void
    {
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['log_post_to_folio' => true]);
        $res = Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail();
        $before = (float) $res->folios()->sum('balance');

        $this->write(self::roomCharge().self::CASH_AND_NG.self::TICK);
        $this->assertSame(2, $this->import()['posted']);

        $this->assertSame($before + 600, (float) $res->folios()->sum('balance'));
        $codes = DB::table('pms_postings as p')->join('pms_transaction_codes as tc', 'tc.id', '=', 'p.transaction_code_id')
            ->where('p.source', 'simphony')->orderBy('p.id')->get(['tc.code', 'p.amount'])->map(fn ($p) => [$p->code, (float) $p->amount])->all();
        $this->assertSame([['820', 670.0], ['821', -70.0], ['321', 370.0], ['324', -111.0], ['900', -259.0]], $codes);
        $row = DB::table('pms_pos_postings')->where('check_number', '3013')->first();
        $this->assertSame([$res->id, null], [(int) $row->reservation_id, $row->reject_reason]);
        $this->assertNotNull($row->folio_id);

        // Tekrar okuma folyoya ikinci kez yazmaz
        DB::table('pms_settings')->where('key', Ifc8LogImporter::STATE)->delete();
        $this->import();
        $this->assertSame(5, DB::table('pms_postings')->where('source', 'simphony')->count());
    }

    /**
     * Paralel dönem: asıl folyo Fidelio'da (bakiye oradan aktarılır); "Folyoya yaz" açık olsa da RS PMS folyosuna yazılmaz, neden satırda
     * görünür. Geçişte kendiliğinden etkinleşir; paralelde kaydedilen çekler (eski sürümün "bekliyor" bıraktıkları dahil) toplu yazılmaz.
     */
    public function test_parallel_period_keeps_checks_off_rs_folios_and_cutover_does_not_post_them(): void
    {
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['log_post_to_folio' => true]);
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        MigrationSettings::forget($this->property);
        $res = Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail();
        $before = (float) $res->folios()->sum('balance');

        $this->write(self::roomCharge().self::CASH_AND_NG.self::TICK);
        $this->assertSame(0, $this->import()['posted']);
        $this->assertSame($before, (float) $res->folios()->sum('balance'));
        $this->assertSame(0, DB::table('pms_postings')->where('source', 'simphony')->count());
        $row = DB::table('pms_pos_postings')->where('check_number', '3013')->first();
        $this->assertSame(['accepted', Ifc8LogImporter::PARALLEL], [$row->status, $row->reject_reason]);

        // Eski sürümün paralelde "bekliyor" bıraktığı satır: paralelde yazılmaz, nedeni paralel olur
        DB::table('pms_pos_postings')->where('id', $row->id)->update(['reject_reason' => Ifc8LogImporter::PENDING,
            'subtotals' => json_encode(['ifc8_retry' => ['req' => ['RoomNum' => '1102', 'TotalAmount' => '60000', 'PaymentMethod' => '601', 'SalesOutlet' => '15', 'CheckNum' => '3013'], 'answer' => ['AnswerStat' => 'OK']]])]);
        $this->assertSame(0, $this->import()['posted']);
        $this->assertSame(Ifc8LogImporter::PARALLEL, DB::table('pms_pos_postings')->where('id', $row->id)->value('reject_reason'));

        // Ekran: ayar açık ama etkisiz, nedeni yazar
        $this->withoutVite();
        $this->actingAs($this->admin())->get(route('setup.simphony'))->assertOk()->assertSee(__('pms.simphony.post_to_folio_parallel'));
        $this->get(route('setup.migration'))->assertOk()->assertSee(__('pms.simphony.post_to_folio_parallel'));

        // Geçiş tamamlandı: paralelde kaydedilenler toplu yazılmaz, yeni çek yazılır
        MigrationSettings::for($this->property)->update(['mode' => 'done'], null);
        MigrationSettings::forget($this->property);
        $this->assertSame(0, $this->import()['posted']);
        $this->assertSame($before, (float) $res->folios()->sum('balance'));
        $this->write(self::roomCharge().self::CASH_AND_NG.self::roomCharge('3020', '000000006', '05 ').self::TICK);
        $this->assertSame(1, $this->import()['posted']);
        $this->assertSame($before + 600, (float) $res->folios()->sum('balance'));
        $this->assertSame(Ifc8LogImporter::PARALLEL, DB::table('pms_pos_postings')->where('id', $row->id)->value('reject_reason'));
    }

    private function admin(): User
    {
        $user = User::create(['username' => 'ADMIN', 'name' => 'ADMIN', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);

        return $user;
    }

    public function test_check_held_by_night_audit_is_posted_after_the_audit(): void
    {
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['log_post_to_folio' => true]);
        $res = Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail();
        $before = (float) $res->folios()->sum('balance');
        $runId = DB::table('pms_night_audit_runs')->insertGetId(['property_id' => $this->property, 'business_date' => '2026-12-01', 'status' => 'running',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->write(self::roomCharge().self::TICK);
        $this->assertSame(0, $this->import()['posted']);   // kapanış sürüyor: folyoya yazılmaz, istek saklanır
        $row = DB::table('pms_pos_postings')->where('check_number', '3013')->first();
        $this->assertSame(['accepted', Ifc8LogImporter::AUDIT_HELD], [$row->status, $row->reject_reason]);
        $this->assertArrayHasKey('ifc8_retry', json_decode($row->subtotals, true));
        $this->assertSame(0, $this->import()['posted']);   // hâlâ sürüyor: beklenir
        $this->assertSame($before, (float) $res->folios()->sum('balance'));

        DB::table('pms_night_audit_runs')->where('id', $runId)->update(['status' => 'completed']);
        $this->assertSame(1, $this->import()['posted']);   // kapanış bitti: sonraki okumada yazılır
        $this->assertSame($before + 600, (float) $res->folios()->sum('balance'));
        $this->assertNull(DB::table('pms_pos_postings')->where('check_number', '3013')->value('reject_reason'));
        $this->assertSame(0, $this->import()['posted']);   // bir kez
        $this->assertSame(2, DB::table('pms_postings')->where('source', 'simphony')->count());
    }

    /**
     * Denetim 7: çek satırı yazıldıktan sonra folyoya yazma yarıda kalırsa (veritabanı hatası, süreç düştü) sonraki okuma onu "çift" sayıp
     * atlamaz: satır "bekliyor" kalır ve yeniden yazılır; yeniden yazma da yarıda kalırsa bekleyen olarak kalır.
     */
    public function test_check_whose_folio_posting_did_not_happen_is_retried_not_treated_as_duplicate(): void
    {
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['log_post_to_folio' => true]);
        $res = Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail();
        $before = (float) $res->folios()->sum('balance');
        $this->write(self::roomCharge().self::TICK);
        $fail = function () {
            $this->partialMock(MessageHandler::class, fn ($m) => $m->shouldReceive('postFromLog')->andThrow(new \RuntimeException('bağlantı koptu')));
        };

        $fail();
        try {
            $this->import();
        } catch (\RuntimeException) {
            // eski davranış: hata dışarı çıkar, okuma durumu yazılmaz
        }
        $this->assertSame(Ifc8LogImporter::PENDING, DB::table('pms_pos_postings')->where('check_number', '3013')->value('reject_reason'));
        $this->assertSame($before, (float) $res->folios()->sum('balance'));

        // Yeniden yazma da düşerse: bekleyen kalır (nedeni silinip kaybolmaz)
        $fail();
        try {
            $this->import();
        } catch (\RuntimeException) {
        }
        $this->assertSame(Ifc8LogImporter::PENDING, DB::table('pms_pos_postings')->where('check_number', '3013')->value('reject_reason'));

        $this->app->forgetInstance(MessageHandler::class);
        DB::table('pms_settings')->where('key', Ifc8LogImporter::STATE)->delete();   // aynı log yeniden okunur: satır "çift", folyo yine yazılır
        $this->assertSame(1, $this->import()['posted']);
        $this->assertSame($before + 600, (float) $res->folios()->sum('balance'));
        $this->assertNull(DB::table('pms_pos_postings')->where('check_number', '3013')->value('reject_reason'));
        $this->assertSame(0, $this->import()['posted']);
        $this->assertSame(1, DB::table('pms_pos_postings')->where('check_number', '3013')->count());
        $this->assertSame(2, DB::table('pms_postings')->where('source', 'simphony')->count());
    }

    /** HATA-128: iş günü ilerledikten sonra kesilen kapanış ("running" kalan eski gün) bekleyen çeki sonsuza dek tutmaz. */
    public function test_held_check_is_posted_when_the_stuck_audit_belongs_to_the_previous_day(): void
    {
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['log_post_to_folio' => true]);
        DB::table('pms_night_audit_runs')->insert(['property_id' => $this->property, 'business_date' => '2026-12-01', 'status' => 'running',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->write(self::roomCharge().self::TICK);
        $this->assertSame(0, $this->import()['posted']);
        $this->assertSame(Ifc8LogImporter::AUDIT_HELD, DB::table('pms_pos_postings')->where('check_number', '3013')->value('reject_reason'));

        DB::table('pms_properties')->where('id', $this->property)->update(['current_business_date' => '2026-12-02']);   // advance_date bitti, new_day kesildi
        $this->assertSame(1, $this->import()['posted']);
        $this->assertSame('2026-12-02', substr((string) DB::table('pms_postings')->where('source', 'simphony')->orderByDesc('id')->value('business_date'), 0, 10));
    }

    public function test_settings_screen_switches_source_and_reads_folder(): void
    {
        $this->write(self::roomCharge().self::TICK);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);
        $this->get(route('setup.simphony'))->assertOk()->assertSee('M87POS_SPH_IFC1_12.01.RTF')->assertSee(__('pms.simphony.folder_ok', ['count' => 1]));

        $this->post(route('setup.simphony.read'))->assertRedirect(route('setup.simphony'));
        $this->assertSame(1, DB::table('pms_pos_postings')->count());

        $this->post(route('setup.simphony.update'), ['name' => 'Simphony', 'source' => 'ifc8_log', 'listen_host' => '0.0.0.0', 'listen_port' => 5010, 'log_path' => '', 'log_pattern' => '*.RTF'])
            ->assertSessionHasErrors('log_path');
        $this->post(route('setup.simphony.update'), ['name' => 'Simphony', 'source' => 'direct', 'listen_host' => '0.0.0.0', 'listen_port' => 5011, 'log_pattern' => 'M87POS_SPH_IFC*.RTF', 'is_active' => '1'])
            ->assertRedirect(route('setup.simphony'));
        $i = DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->first();
        $this->assertSame(['direct', 5011, 0], [$i->source, (int) $i->listen_port, (int) $i->log_post_to_folio]);

        $this->get(route('setup.services'))->assertOk()->assertSee('pms:simphony-listen');
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['source' => 'ifc8_log']);
        $this->get(route('setup.services'))->assertOk()->assertDontSee('pms:simphony-listen')->assertSee(__('pms.services.via_scheduler'));
    }

    public function test_command_exits_quietly_when_source_is_direct_and_reports_missing_folder(): void
    {
        $this->artisan('pms:simphony-ifc8-import --once')->assertSuccessful();
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['log_path' => $this->dir.'/yok']);
        $this->artisan('pms:simphony-ifc8-import --once')->assertFailed();
        $this->assertNotNull(DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->value('log_error'));
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['source' => 'direct']);
        $this->artisan('pms:simphony-ifc8-import --once')->assertSuccessful();
    }
}
