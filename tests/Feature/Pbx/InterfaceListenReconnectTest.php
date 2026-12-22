<?php

namespace Tests\Feature\Pbx;

use App\Domain\Pbx\FiasRecord;
use App\Domain\Pbx\PbxService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/** HATA-3: santral yeniden bağlanırken (eski bağlantı veri gönderirken) dinleyici çökmemeli. */
class InterfaceListenReconnectTest extends DomainTestCase
{
    public function test_listener_survives_reconnect_while_old_connection_sends(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix yok');
        }
        $port = 20000 + random_int(0, 9999);
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')
            ->update(['is_active' => true, 'mode' => 'server', 'host' => '127.0.0.1', 'port' => $port, 'allowed_ips' => null]);
        $parent = getmypid();
        $pid = pcntl_fork();
        if ($pid === 0) {
            usleep(400000);
            $old = null;
            for ($i = 0; $i < 30; $i++) {
                if ($old) {
                    @fwrite($old, "\x02LA|DA261201|TI030000|\x03");
                }
                $new = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 1);
                $old = $new ?: $old;
                usleep(30000);
            }
            usleep(300000);
            posix_kill($parent, SIGTERM);
            posix_kill(getmypid(), SIGKILL);
        }
        $code = Artisan::call('pms:interface-listen', ['--kind' => 'pbx']);
        pcntl_waitpid($pid, $status);
        $this->assertSame(0, $code);
    }

    /**
     * Denetim 8: santral bir süre okumazsa (soket arabelleği dolu) yazılamayan mesaj "gönderildi" sayılmaz. Dinleyici bütün baytlar gidene
     * dek yazar; gönderildi işaretli her mesaj santrale eksiksiz ulaşmıştır.
     */
    public function test_messages_are_marked_sent_only_when_all_bytes_are_written(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill') || ! function_exists('socket_create')) {
            $this->markTestSkipped('pcntl/posix/sockets yok');
        }
        $port = 20000 + random_int(0, 9999);
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')
            ->update(['is_active' => true, 'mode' => 'server', 'host' => '127.0.0.1', 'port' => $port, 'allowed_ips' => null, 'link_status' => 'down']);
        $interface = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->first();
        $rows = [];
        $count = 3500;   // ~3,4 MB: yerel soket arabelleklerinden (~3 MB) büyük; mesaj sütunu 1000 karakter
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['pbx_interface_id' => $interface->id, 'direction' => 'out', 'record_type' => 'GC', 'status' => 'pending', 'room_number' => (string) $i,
                'payload' => 'GC|RN'.$i.'|GN'.str_repeat('X', 950).'|', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('pms_pbx_messages')->insert($chunk);
        }
        $result = storage_path('framework/testing/pbx-recv-'.getmypid());
        @unlink($result);
        $parent = getmypid();
        $pid = pcntl_fork();
        if ($pid === 0) {
            usleep(400000);
            $s = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
            socket_set_option($s, SOL_SOCKET, SO_RCVBUF, 4096);   // küçük alma arabelleği: santral yavaş / okumuyor
            if (@socket_connect($s, '127.0.0.1', $port)) {
                // okumaz: dinleyicinin yazdıkları arabellekte birikir, fazlası yazılamaz. Arada LA gönderir: dinleyicinin döngüsü her
                // kayıtta döner ve her turda 50 mesaj yazar (yoksa tur başına 1 sn bekler)
                for ($k = 0; $k < 250; $k++) {
                    @socket_write($s, "\x02LA|DA261201|TI030000|\x03");
                    usleep(20000);
                }
                $got = '';
                $frames = 0;
                $until = microtime(true) + 60;   // hepsi gelince erken biter
                socket_set_option($s, SOL_SOCKET, SO_RCVBUF, 1 << 20);
                socket_set_nonblock($s);
                while (microtime(true) < $until && $frames < $count) {
                    $r = [$s];
                    $w = $e = null;
                    if (@socket_select($r, $w, $e, 0, 200000)) {
                        $chunk = (string) @socket_read($s, 1 << 20);
                        $frames += substr_count(substr($got, -2).$chunk, "X|\x03");
                        $got .= $chunk;
                    }
                }
                preg_match_all('/\x02GC\|RN(\d+)\|GNX{950}\|/', $got, $m);   // yalnız eksiksiz çerçeveler
                file_put_contents($result, json_encode($m[1]));
            }
            posix_kill($parent, SIGTERM);
            posix_kill(getmypid(), SIGKILL);
        }
        $code = Artisan::call('pms:interface-listen', ['--kind' => 'pbx']);
        pcntl_waitpid($pid, $status);
        $this->assertSame(0, $code);
        $received = json_decode((string) @file_get_contents($result), true) ?? [];
        @unlink($result);
        $sent = DB::table('pms_pbx_messages')->where('pbx_interface_id', $interface->id)->where('record_type', 'GC')->where('status', 'sent')
            ->orderBy('id')->pluck('room_number')->all();
        $this->assertNotEmpty($sent);
        $this->assertSame([], array_values(array_diff($sent, $received)), 'gönderildi sayılan ama santrale ulaşmayan mesaj');
    }

    /** Denetim 8: kopan bağlantıdan sonra hat yeniden açılınca odalar bir kez yeniden eşitlenir (DS / GI / DE); ilk bağlantıda eşitlenmez. */
    public function test_rooms_are_resynced_once_after_a_dropped_link_comes_back(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix yok');
        }
        $port = 20000 + random_int(0, 9999);
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')
            ->update(['is_active' => true, 'mode' => 'server', 'host' => '127.0.0.1', 'port' => $port, 'allowed_ips' => null, 'link_status' => 'down']);
        $parent = getmypid();
        $pid = pcntl_fork();
        if ($pid === 0) {
            usleep(400000);
            foreach ([1, 2] as $round) {
                $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 2);
                if ($s) {
                    fwrite($s, "\x02LA|DA261201|TI030000|\x03");
                    usleep(1500000);
                    fclose($s);   // santral bağlantıyı kopardı
                    usleep(1500000);
                }
            }
            posix_kill($parent, SIGTERM);
            posix_kill(getmypid(), SIGKILL);
        }
        $code = Artisan::call('pms:interface-listen', ['--kind' => 'pbx']);
        pcntl_waitpid($pid, $status);
        $this->assertSame(0, $code);
        $interface = DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')->value('id');
        $this->assertSame(1, DB::table('pms_pbx_messages')->where('pbx_interface_id', $interface)->where('record_type', 'DS')->count());
        $this->assertSame(1, DB::table('pms_pbx_messages')->where('pbx_interface_id', $interface)->where('record_type', 'DE')->count());
    }

    /** Denetim 12: işlenirken hata veren bir kayıt dinleyiciyi durdurmaz; hata raporlanır, sonraki kayıt işlenir. */
    public function test_one_failing_record_does_not_stop_the_listener(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix yok');
        }
        $port = 20000 + random_int(0, 9999);
        DB::table('pms_pbx_interfaces')->where('property_id', $this->property)->where('kind', 'pbx')
            ->update(['is_active' => true, 'mode' => 'server', 'host' => '127.0.0.1', 'port' => $port, 'allowed_ips' => null, 'link_status' => 'down']);
        $seen = [];
        $this->partialMock(PbxService::class, function ($m) use (&$seen) {
            $m->shouldReceive('handle')->andReturnUsing(function ($interface, FiasRecord $r) use (&$seen) {
                $seen[] = $r->type;
                if ($r->type === 'PS') {
                    throw new \RuntimeException('veritabanı reddetti');
                }

                return [];
            });
        });
        $parent = getmypid();
        $pid = pcntl_fork();
        if ($pid === 0) {
            usleep(400000);
            $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 2);
            if ($s) {
                fwrite($s, "\x02PS|RN1102|TA100|\x03");
                usleep(300000);
                fwrite($s, "\x02RE|RN1102|RS1|\x03");
                usleep(800000);
            }
            posix_kill($parent, SIGTERM);
            posix_kill(getmypid(), SIGKILL);
        }
        $code = Artisan::call('pms:interface-listen', ['--kind' => 'pbx']);
        pcntl_waitpid($pid, $status);
        $this->assertSame(0, $code);
        $this->assertSame(['PS', 'RE'], $seen);
    }
}
