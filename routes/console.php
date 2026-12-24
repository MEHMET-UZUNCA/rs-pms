<?php

use App\Jobs\QueueHeartbeat;
use App\Support\Heartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Denetim 14: withoutOverlapping() kilidi varsayılan 24 saattir; süreç öldürülür ya da sunucu yeniden başlarsa iş bir gün durur. Her işin
// kilidi en uzun çalışmasından biraz fazla sürer (dakika).

// Günlük döviz kurları (TCMB kurları 15:30'da yayınlanır; sabah da bir kez çekilir). Sunucuda cron: * * * * * php artisan schedule:run
Schedule::command('pms:fetch-exchange-rates')->dailyAt('09:05')->timezone('Europe/Istanbul')->withoutOverlapping(30);
Schedule::command('pms:fetch-exchange-rates')->dailyAt('15:40')->timezone('Europe/Istanbul')->withoutOverlapping(30);

// Veritabanı yedeği: her gece 04:15 (gece kapanışından sonra; ekler ve taramalar da, --files) ve gün içinde 4 saatte bir (docs/15-sunucu-kurulum.md)
Schedule::command('pms:backup --files')->dailyAt('04:15')->timezone('Asia/Nicosia')->withoutOverlapping(120);
Schedule::command('pms:backup')->cron('0 8,12,16,20 * * *')->timezone('Asia/Nicosia')->withoutOverlapping(60);

// Doğum günü istekleri (Fidelio BIR): konaklaması sırasında doğum günü olan misafir için resepsiyona istek
Schedule::command('pms:birthday-traces')->dailyAt('06:10')->timezone('Asia/Nicosia')->withoutOverlapping(30);

// Zamanlanmış görevler (Fidelio Scheduled tasks): zamanı gelen raporlar e-posta / dosya olarak
Schedule::command('pms:scheduled-tasks')->everyMinute()->withoutOverlapping(15);

// Arka plan servisleri ekranı için "çalışıyorum" kayıtları: zamanlayıcı her dakika, kuyruk işçisi 5 dakikada bir. Kalp atışı uygulamanın
// kuyruğuna (QUEUE_CONNECTION) konur, işçi onu dinler: CWP'de database (crontab queue:work database), Ubuntu'da redis (Supervisor queue:work)
Schedule::call(fn () => Heartbeat::beat('scheduler', 0))->everyMinute()->name('heartbeat-scheduler');
Schedule::job(new QueueHeartbeat)->everyFiveMinutes()->name('heartbeat-queue');

// Genel ayarlar: eski kayıt günlüklerini sil (Fidelio); misafir profiline dokunmaz
Schedule::command('pms:daily-housekeeping')->dailyAt('05:20')->timezone('Asia/Nicosia')->withoutOverlapping(60);

// Simphony IFC8 log klasörü (Ayarlar → Simphony, kaynak "IFC8 log"): her dakika başlar, dakika boyunca 10 saniyede bir okur. Kaynak doğrudansa hemen çıkar.
Schedule::command('pms:simphony-ifc8-import')->everyMinute()->withoutOverlapping(5)->runInBackground();

// Simphony aktarıcısının kopyası (kaynak "aktarıcı", docs/04 §4.8): dakika boyunca 2 saniyede bir. Aktarımın kendisi ayrı süreçtir, buna bağlı değildir.
Schedule::command('pms:simphony-relay-import')->everyMinute()->withoutOverlapping(5)->runInBackground();

// Fidelio aktarımı (Ayarlar → Fidelio aktarımı): otomatik açıksa ayarlanan aralıkla bir dilim (yarım ay) profil aktarır
Schedule::command('pms:fidelio-sync')->everyMinute()->withoutOverlapping(60)->runInBackground();

// Fidelio tamamlama imleci (Ayarlar → Fidelio aktarımı → Tamamlama): başlatılmışsa her dakika bir parti; aktarımla aynı kilit
Schedule::command('pms:fidelio-complete')->everyMinute()->withoutOverlapping(60)->runInBackground();

// Fidelio folyo arşivi imleci (Ayarlar → Fidelio aktarımı → Folyo arşivi; docs/06 §6.11): başlatılmışsa her dakika bir pencere; aktarımla aynı kilit
Schedule::command('pms:fidelio-folio')->everyMinute()->withoutOverlapping(60)->runInBackground();

// Eksik kod sonradan açılınca / tanımlanınca önceki kayıtların boş VIP / kanal alanı ham kayıttan (Fidelio'ya gitmez); aktarımla aynı kilit
Schedule::command('pms:fidelio-code-backfill')->everyMinute()->withoutOverlapping(10)->runInBackground();

// Fidelio günlük toplamları ve kurları: gece bir kez (Geçiş Merkezi → modül; docs/06 §6.9). Bir tur en çok 180 sn; bitmeyen okuma sonraki
// çağrıda sürer, biten gün yeniden okunmaz.
Schedule::command('pms:fidelio-daily --scheduled')->everyTenMinutes()->between('02:00', '05:59')->timezone('Asia/Nicosia')->withoutOverlapping(15)->runInBackground();

// Geçiş Merkezi canlı eşitleme (paralel dönem): modül açıksa ayarlanan aralıkla (varsayılan 10 dk) eski PMS'teki hareketleri işler
Schedule::command('pms:migration-live')->everyMinute()->withoutOverlapping(30)->runInBackground();

// Kimlik / pasaport tarama klasörü (docs/23): ayarı açık tesislerde dakikada bir; OCR uzun sürebilir
Schedule::command('pms:scan-inbox')->everyMinute()->withoutOverlapping(15)->runInBackground();
