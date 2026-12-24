<?php

namespace Tests\Feature\Simphony;

use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Pos\Simphony\Frame;
use App\Domain\Pos\Simphony\FrameBuffer;
use App\Domain\Pos\Simphony\Ifc8LogImporter;
use App\Domain\Pos\Simphony\Relay\RelayFiles;
use App\Domain\Pos\Simphony\RelayImporter;
use App\Domain\Pos\Simphony\RelayStatus;
use App\Domain\Reservations\Models\Reservation;
use App\Models\User;
use App\Support\GlobalSettings;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Domain\DomainTestCase;

/**
 * Simphony aktarıcısı uçtan uca (docs/04 §4.8): sahte Simphony (bu test) → gerçek aktarıcı süreci → sahte IFC8 süreci. Aktarıcı süreçleri
 * veritabanına hiç bağlanmaz; kopya ayrıca RelayImporter ile işlenir.
 */
class SimphonyRelayTest extends DomainTestCase
{
    private string $dir;

    private object $interface;

    /** @var array<string, resource> */
    private array $processes = [];

    private int $port;

    private int $ifc8Port;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoDataSeeder::class);
        $this->dir = storage_path('framework/testing/relay-'.getmypid());
        File::deleteDirectory($this->dir);
        File::ensureDirectoryExists($this->dir);
        config(['services.simphony_relay.dir' => $this->dir]);
        [$this->port, $this->ifc8Port] = [self::freePort(), self::freePort()];
        DB::table('pms_pos_interfaces')->where('system', 'simphony')->update(['source' => 'relay', 'is_active' => true, 'listen_host' => '127.0.0.1', 'listen_port' => $this->port,
            'relay_host' => '127.0.0.1', 'relay_port' => $this->ifc8Port, 'allowed_ips' => json_encode(['127.0.0.1'])]);
        $this->interface = $this->row();
    }

    protected function tearDown(): void
    {
        foreach (array_keys($this->processes) as $name) {
            $this->stop($name);
        }
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- yardımcılar

    private function row(): object
    {
        return DB::table('pms_pos_interfaces')->where('system', 'simphony')->first();
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);

        return $port;
    }

    /** @param list<string> $args */
    private function start(string $name, array $args): void
    {
        // Veritabanı ortamı bilerek geçersiz: aktarıcı veritabanına bağlanmayı denese düşerdi
        $env = ['PATH' => getenv('PATH'), 'DB_HOST' => '192.0.2.1', 'DB_CONNECTION' => 'yok'];
        $this->processes[$name] = proc_open([PHP_BINARY, ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->dir.'/'.$name.'.log', 'a'], 2 => ['file', $this->dir.'/'.$name.'.log', 'a']], $pipes, base_path(), $env);
    }

    private function stop(string $name, int $signal = SIGTERM): void
    {
        $p = $this->processes[$name] ?? null;
        unset($this->processes[$name]);
        if ($p) {
            proc_terminate($p, $signal);
            proc_close($p);
        }
    }

    private function startIfc8(string ...$options): void
    {
        $this->start('ifc8', [base_path('scripts/simphony-sahte-ifc8.php'), '--port='.$this->ifc8Port, '--log='.$this->dir.'/ifc8', ...($options ?: ['--answer=accept'])]);
        $this->until(fn () => str_contains((string) @file_get_contents($this->dir.'/ifc8.log'), 'Sahte IFC8'), 'sahte IFC8 açılmadı');
    }

    private function startRelay(): void
    {
        $this->assertTrue(RelayStatus::configure($this->row()));
        $before = substr_count((string) @file_get_contents($this->dir.'/relay.log'), 'Dinleniyor');
        $this->start('relay', [base_path('scripts/simphony-aktarici.php'), '--dir='.$this->dir]);
        $this->until(fn () => substr_count((string) @file_get_contents($this->dir.'/relay.log'), 'Dinleniyor') > $before, 'aktarıcı açılmadı');
    }

    private function until(\Closure $ok, string $message, float $seconds = 15): void
    {
        $until = microtime(true) + $seconds;
        while (! $ok()) {
            if (microtime(true) > $until) {
                $this->fail($message.' — '.@file_get_contents($this->dir.'/relay.log'));
            }
            usleep(20_000);
            clearstatcache();
        }
    }

    /** @return resource */
    private function simphony(?int $port = null)
    {
        $s = stream_socket_client('tcp://127.0.0.1:'.($port ?? $this->port), $code, $error, 5);
        $this->assertNotFalse($s, (string) $error);
        stream_set_timeout($s, 5);

        return $s;
    }

    private static function frame(string $ws, string $seq, string $type, array $fields, bool $retransmit = false): string
    {
        return (new Frame(str_pad($ws, 9, '0', STR_PAD_LEFT).str_pad('MF_ENH', 16), $seq, $retransmit, $type, $fields))->encode();
    }

    /** Oda hesabı ($room) ya da oda dışı ödeme; Rocks Patisserie RVC 15. */
    private static function charge(string $ws, string $seq, string $check, float $amount, ?string $room = null, bool $retransmit = false, string $guest = 'YILMAZ', int $tender = 601): string
    {
        $m = fn (float $v) => number_format($v, 2, '.', '');
        $head = $room !== null ? [$room, str_pad($room.'/'.$guest, 40), 'S1', (string) $tender] : [' ', ' ', '231'];

        return self::frame($ws, $seq, 'IFC_CHG_PST', [...$head, $m($amount), '16', $m($amount), ...array_fill(0, 15, '0.00'), '16', ...array_fill(0, 16, '0.00'),
            '14', ...array_fill(0, 14, '0.00'), '63', $m($amount), ...array_fill(0, 62, '0.00'), $check, '1010', '1', '15', '2', '20261201', '11:36:46', '0.00'], $retransmit);
    }

    /** @param resource $s */
    private function answer($s): string
    {
        $buffer = new FrameBuffer;
        while (($chunk = fread($s, 65536)) !== '' && $chunk !== false) {
            if ($frames = $buffer->push($chunk)) {
                return $frames[0];
            }
        }
        $this->fail('cevap gelmedi — '.@file_get_contents($this->dir.'/relay.log'));
    }

    /** @param resource $s */
    private function ask($s, string $frame): Frame
    {
        fwrite($s, $frame);

        return Frame::decode($this->answer($s));
    }

    /** Kopyadaki çerçeve sayısı (yön başına) */
    private function copied(string $direction): int
    {
        return array_sum(array_map(fn ($f) => substr_count((string) file_get_contents($f), '"d":"'.$direction.'"'), (new RelayFiles($this->dir))->journals()));
    }

    private function waitCopy(int $in, int $out): void
    {
        $this->until(fn () => $this->copied('in') >= $in && $this->copied('out') >= $out, 'kopya yazılmadı');
    }

    /** @return array<string, int> */
    private function import(): array
    {
        return app(RelayImporter::class)->run($this->row());
    }

    /** @return list<array<int, mixed>> */
    private function rows(): array
    {
        return DB::table('pms_pos_postings')->orderBy('id')->get()->map(fn ($r) => [$r->check_number, $r->workstation, $r->room_number, (float) $r->total_amount, $r->status, $r->reject_reason])->all();
    }

    // ---------------------------------------------------------------- uçtan uca

    public function test_bytes_pass_unchanged_and_fidelio_answers_become_rs_records(): void
    {
        MigrationSettings::for($this->property)->update(['mode' => 'parallel'], null);
        MigrationSettings::forget($this->property);
        DB::table('pms_pos_interfaces')->where('id', $this->interface->id)->update(['log_post_to_folio' => true]);
        $balance = (float) Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail()->folios()->sum('balance');
        $this->startIfc8();
        $this->startRelay();
        $s = $this->simphony();

        // Misafir seçimi, kabul, fiş; oda dışı ödeme; ret; ping
        $sent = [self::frame('6', '01', 'IFC_CHG_PST', ['1102', '601'])];
        $list = $this->ask($s, $sent[0]);
        $this->assertSame(['IFC_GST_SEL', '2'], [$list->type, $list->field(2)]);
        $sent[] = self::charge('6', '02', '3013', 600, '1102');
        $ok = $this->ask($s, $sent[1]);
        $this->assertSame(['P', '1102/YILMAZ', '02'], [$ok->field(1), trim($ok->field(2)), $ok->sequence]);
        $sent[] = self::frame('6', '03', 'FO_FI_FINAL_TENDER', ['20261201', '11:36:46', '15', '3013', "ROCKS PATISSERIE\n1 PASTA 600.00"]);
        $this->assertSame('FO_87_DONE', $this->ask($s, $sent[2])->type);
        $sent[] = self::charge('8', '01', '3014', -25.5);
        $this->assertSame('9902/POS', trim($this->ask($s, $sent[3])->field(2)));
        $sent[] = self::charge('7', '01', '3015', 100, '2999');
        $this->assertSame(['D', 'Guest not found'], [($no = $this->ask($s, $sent[4]))->field(1), trim($no->field(2))]);
        $sent[] = $ping = "\x01        0                \x02\x03\x04";
        fwrite($s, $ping);
        $this->assertSame($ping, $this->answer($s));

        $this->waitCopy(6, 6);
        $this->assertSame(implode('', $sent), file_get_contents($this->dir.'/ifc8.in'));   // IFC8'e giden baytlar aynen
        $this->assertSame(0600, fileperms((new RelayFiles($this->dir))->journals()[0]) & 0777);

        $this->assertSame(['accepted' => 2, 'rejected' => 1, 'receipts' => 1, 'posted' => 0, 'failed' => 0], $this->import());
        $this->assertSame([['3013', '6', '1102', 600.0, 'accepted', Ifc8LogImporter::PARALLEL], ['3014', '8', '9902', -25.5, 'accepted', Ifc8LogImporter::PARALLEL],
            ['3015', '7', '2999', 100.0, 'rejected', 'Guest not found']], $this->rows());
        $row = DB::table('pms_pos_postings')->where('check_number', '3013')->first();
        $sub = json_decode($row->subtotals, true);
        $this->assertSame(['relay', 601, [1 => 600], 'YILMAZ', '400001', '2026-12-01'], [$sub['source'], $sub['tender'], $sub['sales'], $sub['guest_name'], $sub['fidelio_guest'], $row->pos_business_date]);
        $this->assertStringContainsString('1 PASTA', $row->receipt_text);
        $this->assertSame([0, $balance], [DB::table('pms_postings')->where('source', 'simphony')->count(),
            (float) Reservation::whereHas('room', fn ($q) => $q->where('number', '1102'))->firstOrFail()->folios()->sum('balance')]);   // paralel: folyoya yazılmaz

        // Durum silinse (kopya baştan okunsa) bile çift kayıt olmaz
        DB::table('pms_settings')->where('key', RelayImporter::STATE)->delete();
        $this->import();
        $this->assertCount(3, $this->rows());
    }

    public function test_split_packets_retransmission_and_dropped_link_make_one_record(): void
    {
        $this->startIfc8();
        $this->startRelay();
        $s = $this->simphony();
        foreach (str_split(self::charge('6', '02', '3013', 600, '1102'), 97) as $part) {
            fwrite($s, $part);
            usleep(3000);
        }
        $first = $this->answer($s);
        fclose($s);   // Simphony cevabı alamadan koptu: yeni bağlantıda R bayrağıyla aynı istek

        $s = $this->simphony();
        fwrite($s, self::charge('6', '02', '3013', 600, '1102', true));
        $this->assertSame($first, $this->answer($s));   // IFC8 son cevabını yineler, aktarıcı aynen geçirir
        // Aynı çekte iptal ve yeniden yazma ayrı isteklerdir
        $this->ask($s, self::charge('6', '03', '3013', -600, '1102'));
        $this->ask($s, self::charge('6', '04', '3013', 600, '1102'));

        // Cevap gelmeden kopan istek (IFC8 susuyor): tekrarının cevabı ilk isteğe aittir
        fwrite($s, self::charge('6', '05', '9999', 50, '1102'));
        $this->waitCopy(5, 4);
        $this->assertSame(3, $this->import()['accepted']);
        $this->assertSame([600.0, -600.0, 600.0], array_column($this->rows(), 3));
        $state = RelayImporter::state($this->property);
        $slot = array_key_first($state['pending']);
        $state['pending'][$slot]['t'] -= 700;   // 10 dakika cevap yok
        DB::table('pms_settings')->where('key', RelayImporter::STATE)->update(['value' => json_encode($state)]);
        $this->assertSame(1, $this->import()['rejected']);
        $this->assertSame(['9999', 'rejected', RelayImporter::NO_ANSWER], [$this->rows()[3][0], $this->rows()[3][4], $this->rows()[3][5]]);
    }

    public function test_many_workstations_share_the_link_and_relay_adds_little_delay(): void
    {
        $this->startIfc8();
        $measure = function (int $port): array {
            $s = $this->simphony($port);
            $times = [];
            for ($i = 1; $i <= 60; $i++) {
                $start = hrtime(true);
                $this->ask($s, self::charge((string) ($i % 5 + 1), sprintf('%02d', $i), (string) (4000 + $i), 10));
                $times[] = (hrtime(true) - $start) / 1e6;
            }
            fclose($s);
            sort($times);

            return $times;
        };
        $direct = $measure($this->ifc8Port);
        $this->startRelay();
        $relayed = $measure($this->port);
        $added = $relayed[30] - $direct[30];
        fwrite(STDERR, sprintf("\n[aktarıcı] orta değer: doğrudan %.2f ms, aktarıcıyla %.2f ms (+%.2f ms); en yavaş %.2f ms\n", $direct[30], $relayed[30], $added, end($relayed)));
        $this->assertLessThan(50, $added);

        // Bir kerede gelen beş kasanın isteği: her cevap kendi kasasına
        $s = $this->simphony();
        fwrite($s, implode('', array_map(fn ($ws) => self::charge((string) $ws, '88', '50'.$ws, $ws * 10), range(11, 15))));
        $buffer = new FrameBuffer;
        $answers = [];
        while (count($answers) < 5) {
            $chunk = fread($s, 65536);
            $this->assertNotSame('', $chunk);
            foreach ($buffer->push($chunk) as $f) {
                $answers[Frame::decode($f)->workstation()] = Frame::decode($f)->field(3);
            }
        }
        $this->assertSame(['11' => '110.00', '12' => '120.00', '13' => '130.00', '14' => '140.00', '15' => '150.00'], $answers);
        $this->waitCopy(65, 65);
        $this->assertSame(65, $this->import()['accepted']);
    }

    public function test_relay_keeps_working_while_the_copy_side_is_broken(): void
    {
        $this->startIfc8();
        $this->startRelay();
        $s = $this->simphony();

        // Yazıcı süreç (disk) donmuş: kasa beklemez
        $relay = proc_get_status($this->processes['relay'])['pid'];
        $writer = fn () => (int) trim((string) shell_exec('pgrep -P '.$relay));
        $this->until(fn () => $writer() > 0, 'yazıcı yok');
        $frozen = $writer();
        posix_kill($frozen, SIGSTOP);
        $start = microtime(true);
        for ($i = 1; $i <= 80; $i++) {   // borunun (64 KB) taşıyacağından çok
            $this->assertSame('P', $this->ask($s, self::charge('6', sprintf('%02d', $i), (string) (6000 + $i), 10))->field(1));
        }
        $this->assertLessThan(3, microtime(true) - $start);
        posix_kill($frozen, SIGCONT);
        $this->waitCopy(80, 80);

        // Yazıcı ölürse yenisi başlar
        posix_kill($writer(), SIGKILL);
        $this->until(fn () => ! in_array($writer(), [0, $frozen], true), 'yazıcı yeniden başlamadı');
        $this->assertSame('P', $this->ask($s, self::charge('6', '81', '6081', 10))->field(1));
        $this->waitCopy(81, 81);

        // RS veritabanı kapalı: aktarım sürer, kopya birikir, veritabanı gelince işlenir
        $good = config('database.default');
        config(['database.connections.kapali' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => ''], 'database.default' => 'kapali']);
        try {
            app(RelayImporter::class)->run($this->interface);
            $this->fail('veritabanı kapalıyken işlenmemeliydi');
        } catch (\PDOException) {
        } finally {
            config(['database.default' => $good]);
        }
        $this->assertSame('P', $this->ask($s, self::charge('6', '82', '6082', 10))->field(1));
        $this->waitCopy(82, 82);
        $this->assertSame(82, $this->import()['accepted']);
    }

    public function test_ifc8_down_closes_the_link_without_an_answer_and_relay_recovers(): void
    {
        $this->startRelay();
        $s = $this->simphony();
        fwrite($s, self::charge('6', '01', '3013', 600, '1102'));
        $this->assertSame('', (string) fread($s, 100));   // cevap üretilmez, bağlantı kapanır
        $this->assertTrue(feof($s));
        $this->until(fn () => ($h = RelayStatus::health($this->interface, 'tr')) && $h[0] === 'fail' && str_contains($h[1], 'IFC8'), 'sağlık IFC8 hatasını göstermedi');

        $this->startIfc8();
        $s = $this->simphony();
        $this->assertSame('P', $this->ask($s, self::charge('6', '01', '3013', 600, '1102'))->field(1));
        $this->until(fn () => RelayStatus::live(), 'canlı görünmedi');
        $this->assertSame('ok', RelayStatus::health($this->interface, 'tr')[0]);

        // IFC8 kapanınca Simphony'nin bağlantısı da kapanır
        $this->stop('ifc8');
        $this->assertSame('', (string) fread($s, 100));
        $this->assertTrue(feof($s));

        // Aktarıcı ölünce (kill -9) hemen yeniden açılabilir: yazıcı portu tutmaz. Durunca sağlık HATA verir
        $this->stop('relay', SIGKILL);
        $this->startRelay();
        $this->stop('relay');
        $this->assertStringContainsString('durmuş', RelayStatus::health($this->interface, 'tr')[1]);
    }

    /** IFC8 tek istemci tutar: yetkisiz adres IFC8'e hiç bağlanmadan kapatılır, canlı bağlantı düşmez. */
    public function test_unlisted_address_never_reaches_ifc8(): void
    {
        $this->startIfc8();
        DB::table('pms_pos_interfaces')->update(['allowed_ips' => json_encode(['192.0.2.9'])]);
        $this->startRelay();
        $live = $this->simphony($this->ifc8Port);
        $this->assertSame('P', $this->ask($live, self::charge('6', '01', '3013', 5))->field(1));
        $s = $this->simphony();
        $this->assertSame('', (string) fread($s, 100));
        $this->assertSame('P', $this->ask($live, self::charge('6', '02', '3014', 5))->field(1));
        $this->assertSame(0, $this->copied('in'));
    }

    // ---------------------------------------------------------------- kopyanın işlenmesi (süreç açmadan)

    /** @param list<array{0: string, 1: string, 2: string}> $lines saat, yön, çerçeve */
    private function journal(array $lines, string $name = 'journal-20261201.jsonl'): void
    {
        foreach ($lines as [$at, $d, $frame]) {
            file_put_contents($this->dir.'/'.$name, json_encode(['t' => (float) strtotime($at), 'c' => 'x-1', 'd' => $d, 'f' => base64_encode($frame)])."\n", FILE_APPEND);
        }
    }

    private static function reply(string $request, string $status = 'P', string $text = '1102/YILMAZ'): string
    {
        return Frame::decode($request)->reply('IFC_CHG_PST', ['N', $status, str_pad($text, 30), '600.00', '400001'])->encode();
    }

    private static function logged(string $time, string $post, int $kurus, string $check = '3013'): string
    {
        return "\\par [12.01/{$time}]#0/1 <= <PostRequest RoomNum=\"1102\" GuestName=\"YILMAZ\" TotalAmount=\"{$kurus}\" PaymentMethod=\"601\" Covers=\"2\" SalesOutlet=\"15\" CheckNum=\"{$check}\" PostNum=\"{$post}\" Subtotal1=\"{$kurus}\" UserID=\"1010\" WSNum=\"000000006\" Date=\"261201\" Time=\"113646\"/>\\cf1 \r\n"
            ."\\par [12.01/{$time}]#1/0 => <PostAnswer RoomNum=\"1102\" GuestNum=\"400001\" GuestName=\"YILMAZ\" AnswerStat=\"OK\" PostNum=\"{$post}\" WSNum=\"000000006\"/>\\cf2 \r\n";
    }

    /** Kaynak değişince aynı çek iki yoldan da okunur: bir kez kaydedilir; yalnız birinde olan (kaçan kopya) eklenir. */
    public function test_checks_seen_in_both_the_relay_copy_and_the_ifc8_log_are_recorded_once(): void
    {
        $this->travelTo('2026-12-01 12:00:00');
        $r = [self::charge('6', '02', '3013', 600, '1102'), self::charge('6', '03', '3013', -600, '1102'), self::charge('6', '04', '3013', 600, '1102')];
        $lines = [];
        foreach ($r as $i => $frame) {
            array_push($lines, ["2026-12-01 11:3{$i}:00", 'in', $frame], ["2026-12-01 11:3{$i}:01", 'out', self::reply($frame)]);
        }
        $this->journal($lines);
        $this->assertSame(3, $this->import()['accepted']);

        // Aktarıcıdan log klasörüne dönüldü: IFC8 saati 40 sn geri; aynı üç istek + aktarıcının görmediği bir çek
        $log = $this->dir.'/M87POS_SPH_IFC1_12.01.RTF';
        file_put_contents($log, "{\\rtf1\r\n".self::logged('11:29:20', '02 ', 60000).self::logged('11:30:20', '03 ', -60000).self::logged('11:31:20', '04 ', 60000)
            .self::logged('11:40:00', '05 ', 12500, '3020')."\\par [12.01/11:59:59]#0/0 son\r\n\\par }\r\n");
        DB::table('pms_pos_interfaces')->update(['source' => 'ifc8_log', 'log_path' => $this->dir]);
        $this->assertSame(1, app(Ifc8LogImporter::class)->run($this->row())['accepted']);
        $this->assertSame([600.0, -600.0, 600.0, 125.0], array_column($this->rows(), 3));

        // İki kaynak baştan okunsa da
        DB::table('pms_settings')->whereIn('key', [RelayImporter::STATE, Ifc8LogImporter::STATE])->delete();
        app(Ifc8LogImporter::class)->run($this->row());
        $this->import();
        $this->assertCount(4, $this->rows());

        // Tersi: önce log, sonra aktarıcının kopyası
        $late = self::charge('6', '05', '3020', 125, '1102');
        $this->journal([['2026-12-01 11:40:30', 'in', $late], ['2026-12-01 11:40:31', 'out', self::reply($late)]]);
        $this->assertSame(0, $this->import()['accepted']);
        $this->assertCount(4, $this->rows());
    }

    public function test_bad_lines_are_skipped_and_half_written_line_waits(): void
    {
        $a = self::charge('6', '02', '3013', 600, '1102');
        file_put_contents($this->dir.'/journal-20261201.jsonl', "bozuk\n");
        $this->journal([['2026-12-01 11:00:00', 'in', "\x01x\x02\x1cBOZUK\x03\x04"], ['2026-12-01 11:00:01', 'in', self::frame('6', '01', 'IFC_CHG_PST', ['1102', 'x', 'S1', '601', '5'])],
            ['2026-12-01 11:00:02', 'in', $a], ['2026-12-01 11:00:03', 'out', self::reply($a)]]);
        $half = json_encode(['t' => 1.0, 'c' => 'x', 'd' => 'in', 'f' => base64_encode($a)]);
        file_put_contents($this->dir.'/journal-20261201.jsonl', substr($half, 0, 50), FILE_APPEND);
        $this->assertSame([1, 3], [($s = $this->import())['accepted'], $s['failed']]);
        $this->assertSame(50, RelayImporter::backlog($this->property));
        file_put_contents($this->dir.'/journal-20261201.jsonl', substr($half, 50)."\n", FILE_APPEND);
        $this->import();
        $this->assertSame(0, RelayImporter::backlog($this->property));
    }

    public function test_processed_copies_are_kept_as_long_as_the_hotel_keeps_logs(): void
    {
        $a = self::charge('6', '02', '3013', 600, '1102');
        $this->journal([['2026-12-01 11:00:02', 'in', $a], ['2026-12-01 11:00:03', 'out', self::reply($a)]]);
        $file = $this->dir.'/journal-20261201.jsonl';
        $age = function (int $days) use ($file): bool {
            touch($file, time() - $days * 86400);
            $this->import();
            clearstatcache();

            return is_file($file);
        };
        $this->assertTrue($age(900));
        GlobalSettings::save($this->property, 'night_audit', ['delete_logs_after_days' => 0], null);
        $this->assertTrue($age(5000));
        GlobalSettings::save($this->property, 'night_audit', ['delete_logs_after_days' => 999], null);
        $this->assertFalse($age(1001));
        $this->assertSame(1, DB::table('pms_pos_postings')->count());
    }

    // ---------------------------------------------------------------- ayar ekranı

    public function test_settings_screen_writes_the_relay_config_and_guards_a_live_link(): void
    {
        DB::table('pms_pos_interfaces')->update(['source' => 'ifc8_log', 'relay_host' => null, 'relay_port' => null, 'allowed_ips' => null, 'log_path' => $this->dir]);
        $user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        $this->actingAs($user);
        $files = new RelayFiles($this->dir);
        $form = ['name' => 'Simphony', 'source' => 'relay', 'listen_host' => '0.0.0.0', 'listen_port' => 5010, 'log_pattern' => '*.RTF', 'is_active' => '1'];

        $this->post(route('setup.simphony.update'), $form)->assertSessionHasErrors(['relay_host', 'relay_port', 'allowed_ips']);
        $form += ['relay_host' => '192.168.200.11', 'relay_port' => 5010];
        $this->post(route('setup.simphony.update'), $form + ['allowed_ips' => '192.168.200.0/24'])->assertSessionHasErrors('allowed_ips');
        $this->post(route('setup.simphony.update'), ['relay_host' => '127.0.0.1', 'allowed_ips' => '192.168.200.9'] + $form)->assertSessionHasErrors('relay_host');
        $this->assertNull($files->read(RelayFiles::CONFIG));
        $this->post(route('setup.simphony.update'), $form + ['allowed_ips' => '192.168.200.9'])->assertSessionHasNoErrors();
        $c = $files->read(RelayFiles::CONFIG);
        $this->assertSame([true, 5010, '192.168.200.11', 5010, ['192.168.200.9']], [$c['active'], $c['listen_port'], $c['relay_host'], $c['relay_port'], $c['allowed']]);
        $this->get(route('setup.simphony'))->assertOk()->assertSee('data-relay-health="fail"', false)->assertSee('simphony-aktarici.php');
        $this->get(route('setup.services'))->assertOk()->assertSee('scripts/simphony-aktarici.php')->assertDontSee('pms:simphony-listen');

        // Kasa bağlıyken kapatmak onay ister; Geçiş Merkezi'nden değiştirilemez
        $files->write(RelayFiles::STATUS, ['written_at' => microtime(true), 'connections' => 1, 'listening' => 'x', 'upstream' => 'y', 'dropped' => 0, 'last_in' => 1.0]);
        $off = ['source' => 'ifc8_log', 'log_path' => $this->dir] + $form + ['allowed_ips' => '192.168.200.9'];
        $this->post(route('setup.simphony.update'), $off)->assertSessionHasErrors('relay_cut');
        $this->assertSame('relay', $this->row()->source);
        $this->post(route('setup.migration.mode'), ['mode' => 'parallel', 'pms_source' => 'fidelio_suite8', 'pos_source' => 'simphony_direct'])->assertSessionHas('error');
        $this->assertSame('relay', $this->row()->source);
        $this->get(route('setup.simphony'))->assertSee('data-relay-cut', false);
        $this->post(route('setup.simphony.update'), $off + ['relay_cut' => '1'])->assertSessionHasNoErrors();
        $this->assertFalse($files->read(RelayFiles::CONFIG)['active']);
    }
}
