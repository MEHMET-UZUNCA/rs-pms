<?php

use App\Jobs\QueueHeartbeat;
use App\Support\Heartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Günlük döviz kurları (TCMB kurları 15:30'da yayınlanır; sabah da bir kez çekilir). Sunucuda cron: * * * * * php artisan schedule:run
Schedule::command('pms:fetch-exchange-rates')->dailyAt('09:05')->timezone('Europe/Istanbul')->withoutOverlapping();
Schedule::command('pms:fetch-exchange-rates')->dailyAt('15:40')->timezone('Europe/Istanbul')->withoutOverlapping();

// KVKK: saklama süresi dolan misafir profilleri (Rezervasyon seçeneklerinde süre girilmişse) her ayın 1'inde gece anonimleştirilir
Schedule::command('pms:anonymize-profiles')->monthlyOn(1, '03:30')->timezone('Asia/Nicosia')->withoutOverlapping();
// KVKK (SORU-19/5): saklama süresi dolan kimlik / pasaport ekleri her gece diskten silinir (Rezervasyon seçeneklerinde gün girilmişse; varsayılan kapalı)
Schedule::command('pms:purge-attachments')->dailyAt('04:40')->timezone('Asia/Nicosia')->withoutOverlapping();

// Veritabanı yedeği: her gece 04:15 (gece kapanışından sonra) ve gün içinde 4 saatte bir (docs/15-sunucu-kurulum.md)
Schedule::command('pms:backup')->dailyAt('04:15')->timezone('Asia/Nicosia')->withoutOverlapping();
Schedule::command('pms:backup --keep=30')->cron('0 8,12,16,20 * * *')->timezone('Asia/Nicosia')->withoutOverlapping();

// Doğum günü istekleri (Fidelio BIR): konaklaması sırasında doğum günü olan misafir için resepsiyona istek
Schedule::command('pms:birthday-traces')->dailyAt('06:10')->timezone('Asia/Nicosia')->withoutOverlapping();

// Zamanlanmış görevler (Fidelio Scheduled tasks): zamanı gelen raporlar e-posta / dosya olarak
Schedule::command('pms:scheduled-tasks')->everyMinute()->withoutOverlapping();

// Arka plan servisleri ekranı için "çalışıyorum" kayıtları: zamanlayıcı her dakika, kuyruk işçisi 5 dakikada bir (sunucudaki queue:work database'i dinler)
Schedule::call(fn () => Heartbeat::beat('scheduler', 0))->everyMinute()->name('heartbeat-scheduler');
Schedule::job(new QueueHeartbeat, 'default', 'database')->everyFiveMinutes()->name('heartbeat-queue');

// Genel ayarlar: eski günlükleri sil, uzun süredir gelmeyen misafiri pasif yap (Fidelio)
Schedule::command('pms:daily-housekeeping')->dailyAt('05:20')->timezone('Asia/Nicosia')->withoutOverlapping();

// Simphony IFC8 log klasörü (Ayarlar → Simphony, kaynak "IFC8 log"): her dakika başlar, dakika boyunca 10 saniyede bir okur. Kaynak doğrudansa hemen çıkar.
Schedule::command('pms:simphony-ifc8-import')->everyMinute()->withoutOverlapping(5)->runInBackground();

// Fidelio aktarımı (Ayarlar → Fidelio aktarımı): otomatik açıksa ayarlanan aralıkla bir dilim (yarım ay) profil aktarır
Schedule::command('pms:fidelio-sync')->everyMinute()->withoutOverlapping(60)->runInBackground();

// Geçiş Merkezi canlı eşitleme (paralel dönem): modül açıksa ayarlanan aralıkla (varsayılan 10 dk) eski PMS'teki hareketleri işler
Schedule::command('pms:migration-live')->everyMinute()->withoutOverlapping(30)->runInBackground();
