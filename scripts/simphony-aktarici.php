<?php

/**
 * Simphony aktarıcısı (docs/04 §4.8, docs/28 §28.9): Simphony → RS PMS → IFC8; RS PMS'e kopya.
 *   php scripts/simphony-aktarici.php [--dir=storage/app/simphony-relay]
 * Laravel'i, veritabanını ve vendor/'ı yüklemez: uygulama güncellenirken, bakım modundayken ya da veritabanı kapalıyken de aktarır.
 * Ayar: Ayarlar → Simphony (config.json'a yazılır). Kapalıyken hiçbir port açmaz, ayarı bekler. İkinci kopya sessizce çıkar (cron her dakika).
 */

use App\Domain\Pos\Simphony\Relay\JournalPipe;
use App\Domain\Pos\Simphony\Relay\JournalWriter;
use App\Domain\Pos\Simphony\Relay\RelayFiles;
use App\Domain\Pos\Simphony\Relay\RelayServer;

$base = dirname(__DIR__);
foreach (['Frame', 'FrameBuffer', 'Relay/RelayFiles', 'Relay/JournalPipe', 'Relay/JournalWriter', 'Relay/RelayServer'] as $class) {
    require_once $base.'/app/Domain/Pos/Simphony/'.$class.'.php';
}
set_time_limit(0);
umask(0077);
$options = getopt('', ['dir:', 'writer']);
$files = new RelayFiles(rtrim($options['dir'] ?? $base.'/storage/app/simphony-relay', '/'));
date_default_timezone_set(($files->read(RelayFiles::CONFIG)['timezone'] ?? null) ?: 'Asia/Nicosia');

if (isset($options['writer'])) {
    (new JournalWriter($files))->run(STDIN);
    exit(0);
}
$lock = @fopen($files->path('relay.lock'), 'c');
if (! $lock) {
    fwrite(STDERR, "{$files->dir} yazılamıyor.\n");
    exit(1);
}
if (! flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);   // çalışıyor
}
(new RelayServer($files, new JournalPipe([PHP_BINARY, __FILE__, '--writer', '--dir='.$files->dir])))->run();
