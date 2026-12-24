<?php

/**
 * Sahte IFC8 (docs/28 §28.9): aktarıcıyı Fidelio'ya hiç dokunmadan denemek için MF_ENH konuşan küçük sunucu. Varsayılan bütün
 * kayıtları REDDEDER ("TEST - KAYIT YOK"): kasada hiçbir çek kapanmaz. Gerçek IFC8 gibi tek istemci tutar; yeni bağlanan eskisini düşürür.
 *   php scripts/simphony-sahte-ifc8.php [--port=5099] [--host=127.0.0.1] [--answer=decline|accept] [--delay-ms=0] [--log=dosya]
 * accept yalnız geliştirme testleri içindir (oda 2999 reddedilir, çek 9999 cevapsız kalır). --log: gelen / giden baytlar {dosya}.in / .out
 */

use App\Domain\Pos\Simphony\Frame;
use App\Domain\Pos\Simphony\FrameBuffer;

foreach (['Frame', 'FrameBuffer'] as $class) {
    require_once dirname(__DIR__).'/app/Domain/Pos/Simphony/'.$class.'.php';
}
$o = getopt('', ['port:', 'host:', 'answer:', 'delay-ms:', 'log:']) + ['port' => 5099, 'host' => '127.0.0.1', 'answer' => 'decline', 'delay-ms' => 0];
$server = stream_socket_server("tcp://{$o['host']}:{$o['port']}", $code, $error) ?: exit("Açılamadı: {$error}\n");
echo "Sahte IFC8 {$o['host']}:{$o['port']} ({$o['answer']})\n";
$log = fn (string $suffix, string $bytes) => isset($o['log']) && file_put_contents($o['log'].$suffix, $bytes, FILE_APPEND);

$answer = function (Frame $f) use ($o): ?Frame {
    if ($f->type === 'FO_FI_FINAL_TENDER') {
        return $f->reply('FO_87_DONE', ['Check detail received']);
    }
    if ($f->type !== 'IFC_CHG_PST') {
        return $f->reply('FO_87_IFC_ERROR', ['TEST - KAYIT YOK']);
    }
    if ($o['answer'] !== 'accept') {
        return $f->reply('IFC_CHG_PST', ['N', 'D', str_pad('TEST - KAYIT YOK', 30)]);
    }
    if (trim($f->field(0)) === '2999') {
        return $f->reply('IFC_CHG_PST', ['N', 'D', str_pad('Guest not found', 30)]);
    }
    if (count($f->fields) === 2) {
        return $f->reply('IFC_GST_SEL', [$f->field(0), 'IFC_CHG_PST', '2', str_pad($f->field(0).'/YILMAZ', 40), str_pad($f->field(0).'/KAYA', 40)]);
    }
    if (in_array('9999', $f->fields, true)) {
        return null;
    }
    $room = trim($f->field(0)) !== '';

    return $f->reply('IFC_CHG_PST', ['N', 'P', str_pad($room ? rtrim($f->field(1)) : '9902/POS', 30), $f->field($room ? 4 : 3), '400001']);
};

[$client, $buffer, $last] = [null, new FrameBuffer, []];
while (true) {
    $read = array_filter([$server, $client]);
    $write = $except = null;
    if (! stream_select($read, $write, $except, null)) {
        continue;
    }
    if (in_array($server, $read, true)) {
        if ($client) {
            fclose($client);
        }
        [$client, $buffer] = [stream_socket_accept($server), new FrameBuffer];

        continue;
    }
    $chunk = fread($client, 65536);
    if ($chunk === '' || $chunk === false) {
        if (feof($client)) {
            fclose($client);
            $client = null;
        }

        continue;
    }
    $log('.in', $chunk);
    foreach ($buffer->push($chunk) as $raw) {
        if (FrameBuffer::isPing($raw)) {
            $reply = $raw;
        } else {
            $f = Frame::decode($raw);
            $previous = $last[$f->workstation()] ?? null;
            $reply = $f->retransmit && ($previous[0] ?? null) === $f->sequence ? $previous[1] : $answer($f)?->encode();
            $last[$f->workstation()] = [$f->sequence, $reply];
        }
        if ($reply !== null) {
            usleep((int) $o['delay-ms'] * 1000);
            $log('.out', $reply);
            fwrite($client, $reply);
        }
    }
}
