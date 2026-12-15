<?php

namespace Tests\Feature\Simphony;

use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Domain\DomainTestCase;

/**
 * pms:simphony-replay (docs/18-gecis-merkezi.md §7): IFC8 logu RS PMS kurallarıyla tekrar oynatılır, Fidelio cevaplarıyla karşılaştırılır,
 * hiçbir şey yazılmaz. Örnek veri: oda 1102 Yılmaz içeride, Rocks Patisserie RVC 15, Cafe Rocks RVC 3.
 */
class SimphonyReplayTest extends DomainTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->dir = storage_path('framework/testing/replay-'.getmypid());
        File::deleteDirectory($this->dir);
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private static function pair(string $time, string $post, string $req, string $answer): string
    {
        return "\\par [12.01/{$time}]#0/1 <= <PostRequest xmlns=\"x-schema:PostRequestSchema_I\" {$req} PostNum=\"{$post}\" WSNum=\"000000006\" Date=\"261201\" Time=\"113646\"/>\\cf1 \r\n"
            ."\\par [12.01/{$time}]#1/0 => <PostAnswer xmlns=\"x-schema:PostAnswerSchema_O\" {$answer} PostNum=\"{$post}\" PathId=\"1\" WSNum=\"000000006\"/>\\cf2 \r\n";
    }

    private function log(): string
    {
        $room = fn (string $roomNo, string $check, int $amount) => "RoomNum=\"{$roomNo}\" GuestName=\"YILMAZ\" PostInformation=\"{$roomNo}\" PostListItemNum=\"1\" RequestType=\"15\" TotalAmount=\"{$amount}\" PaymentMethod=\"601\" Covers=\"2\" SalesOutlet=\"15\" ServingTime=\"1\" CheckNum=\"{$check}\" Subtotal1=\"{$amount}\" UserID=\"1010\"";
        $ok = fn (string $roomNo, string $name) => "RoomNum=\"{$roomNo}\" GuestNum=\"400001\" GuestName=\"{$name}\" AnswerStat=\"OK\" ClearText=\"Command or request successful\"";
        $ng = 'AnswerStat="NG" ClearText="Guest not found"';

        return "{\\rtf1\\ansi\\deff0\r\n"
            .self::pair('11:00:01', '01 ', $room('1102', '5001', 60000), $ok('1102', 'YILMAZ'))      // aynı: ikisi de kabul
            .self::pair('11:00:02', '02 ', $room('1102', '5002', -60000), $ok('1102', 'YILMAZ'))     // iptal (eksi): ikisi de kabul
            .self::pair('11:00:03', '03 ', $room('2999', '5003', 10000), $ng)                         // ikisi de ret
            .self::pair('11:00:04', '04 ', $room('2998', '5004', 10000), $ok('2998', 'KAYIP'))        // Fidelio kabul, RS PMS'te oda yok
            .self::pair('11:00:05', '05 ', $room('1102', '5005', 10000), $ng)                         // Fidelio'da çıkmış, RS PMS'te içeride
            .self::pair('11:00:06', '06 ', $room('1102', '5006', 10000), $ok('1102', 'BASKA'))        // farklı misafir
            ."\\par }\r\n";
    }

    public function test_replays_log_without_writing_and_classifies_differences(): void
    {
        file_put_contents($this->dir.'/M87POS_SPH_IFC1_12.01.RTF', $this->log());
        $json = $this->dir.'/out.json';
        $before = [DB::table('pms_pos_postings')->count(), DB::table('pms_postings')->count(), DB::table('pms_pos_messages')->count()];

        $this->artisan('pms:simphony-replay', ['path' => $this->dir, '--json' => $json, '--diff' => true])->assertSuccessful();

        $out = json_decode((string) file_get_contents($json), true);
        $this->assertSame(['5001' => 'same', '5002' => 'same', '5003' => 'same', '5004' => 'fidelio_only', '5005' => 'rs_only', '5006' => 'name_diff'],
            array_column($out['rows'], 'kind', 'check'));
        $this->assertSame(['same' => 3, 'fidelio_only' => 1, 'rs_only' => 1, 'name_diff' => 1, 'account_diff' => 0], $out['counts']);
        $this->assertStringStartsWith('OK 1102/', $out['rows'][0]['rs']);
        $this->assertSame('NG Guest not found', $out['rows'][3]['rs']);
        // Hiçbir şey yazılmadı
        $this->assertSame($before, [DB::table('pms_pos_postings')->count(), DB::table('pms_postings')->count(), DB::table('pms_pos_messages')->count()]);
    }

    public function test_date_filter_and_missing_file(): void
    {
        file_put_contents($this->dir.'/M87POS_SPH_IFC1_12.01.RTF', $this->log());
        $json = $this->dir.'/out.json';
        $this->artisan('pms:simphony-replay', ['path' => $this->dir, '--date' => '2026-12-02', '--json' => $json])->assertSuccessful();
        $this->assertSame([], json_decode((string) file_get_contents($json), true)['rows']);

        $this->artisan('pms:simphony-replay', ['path' => $this->dir.'/yok.RTF'])->assertFailed();
    }
}
