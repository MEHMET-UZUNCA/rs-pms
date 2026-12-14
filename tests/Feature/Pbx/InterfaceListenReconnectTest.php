<?php

namespace Tests\Feature\Pbx;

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
}
