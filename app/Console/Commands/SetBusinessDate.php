<?php

namespace App\Console\Commands;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Reservations\Services\BlockService;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Canlıya geçiş gecesi (docs/28 §28.3): aktarımdan sonra RS PMS iş günü Fidelio'nun açık iş gününe (son kapanış + 1) eşitlenir. Boş gece
 * kapanışı çalıştırılmaz (kapanış raporu, istatistik, oda ücreti üretirdi). Varsayılan (Suite8): yeni otelde iş günü kurulumda bir kez verilir.
 *
 * Yalnız RS PMS hiç gece kapanışı yapmamışken (pms_night_audit_runs ve kapanmış pms_business_dates boş) ve RS PMS'te doğmuş mali kayıt
 * yokken çalışır. Aktarımla gelen kayıt engel değildir; ayrım var olan alanlardan: folyo kaydı source = import VE legacy_id dolu (Fidelio
 * bakiye aktarımı böyle yazar), fatura / cari fatura legacy_id dolu. Belirsiz olan reddedilir: legacy_id'siz import, eski kimlikli başka
 * kaynak (ör. paralel dönemde IFC8 "folyoya yaz" — source simphony), cari tahsilat ve kasa vardiyası (eski kimlik alanları yok).
 * Bir kez kapanış yapıldıysa kesin ret; zorlama seçeneği yoktur.
 *
 * Tarih otelin bugününden ileri olamaz (gece kapanışıyla aynı kural); geri alınırken yeni günden sonraki iş gününe yazılmış folyo kaydı /
 * fatura varsa ret. Bakım modu ister (--dry-run istemez); gece kapanışı kilidini
 * (pms:night-audit:{id}) ve otel satırını kilitler, engelleri kilit altında yeniden sayar. Eski → yeni tarih ve etkilenen rezervasyonlar
 * gösterilir, onay istenir; denetim kaydı (pms_audit_logs, action business_date_set) yazılır.
 *
 * Tarihe bağlı türetilenler (docs/28 §28.3 tablosu): müsaitlik eski / yeni günün küçüğünden pencere sonuna yeniden kurulur, yeni gün pms_business_dates'e
 * "open" yazılır, yeni güne kadar biten arızalar (OOO / OOS) kapanır ve odaların hizmet durumu eşitlenir, opsiyon tarihi geçen blok odaları
 * bırakılır (gece kapanışının "yeni gün" adımının aynısı). İstatistik, defter bakiyesi, sıra numarası ve kur yenilenmez (gerekçe belgede).
 */
class SetBusinessDate extends Command
{
    protected $signature = 'pms:set-business-date {date : Yeni iş günü (YYYY-AA-GG): Fidelio\'nun açık iş günü (son kapanış + 1)}
        {--property= : Tesis kodu (tek tesis varsa gerekmez)}
        {--dry-run : Hiçbir şey yazmadan eski / yeni tarih, engeller ve etkilenen rezervasyonlar}';

    protected $description = 'Canlıya geçişte RS PMS iş gününü eski PMS\'in açık iş gününe eşitle (yalnız hiç kapanış yapılmamışken; bakım modu)';

    public function handle(): int
    {
        $date = (string) $this->argument('date');
        $parsed = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? CarbonImmutable::createFromFormat('!Y-m-d', $date) : false;
        if (! $parsed || $parsed->format('Y-m-d') !== $date) {
            $this->error("Geçersiz tarih: {$date} (YYYY-AA-GG).");

            return self::FAILURE;
        }
        $property = $this->property();
        if (! $property) {
            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $old = $property->current_business_date->toDateString();
        $today = NightAuditService::today($property);
        if ($date > $today) {
            $this->error("{$date} otelin bugününden ({$today}) ileri olamaz.");

            return self::FAILURE;
        }
        if ($date === $old) {
            $this->info("İş günü zaten {$old}; değişiklik yok.");

            return self::SUCCESS;
        }
        if (! $dry && ! app()->isDownForMaintenance()) {
            $this->error('Önce bakım modu: php artisan down (deneme için --dry-run).');

            return self::FAILURE;
        }

        $lock = Cache::lock('pms:night-audit:'.$property->id, 600);
        if (! $dry && ! $lock->get()) {
            $this->error('Gece kapanışı kilidi tutuluyor (kapanış çalışıyor olabilir); bitmesini bekleyin.');

            return self::FAILURE;
        }
        try {
            $this->info("{$property->code}: iş günü {$old} → {$date}".($date < $old ? ' (geri)' : ''));
            if (MigrationSettings::for($property->id)->shadow()) {
                $this->warn('Geçiş Merkezi kipi paralel / eşitleme: iş günü eski PMS\'inkine eşitlenir, eski PMS asıl sistem kalır. Geçiş gecesiyse sonra kipi "Geçiş tamamlandı" yapın (docs/28 §28.3).');
            }
            if (! $this->allowed($property->id, $date)) {
                return self::FAILURE;
            }
            $this->affected($property->id, $date);
            if ($dry) {
                $this->info('Deneme: hiçbir şey yazılmadı.');

                return self::SUCCESS;
            }
            if (! $this->confirm("İş günü {$date} olarak ayarlansın mı?")) {
                $this->line('Vazgeçildi.');

                return self::FAILURE;
            }
            $result = DB::transaction(function () use ($property, $old, $date) {
                $locked = Property::query()->whereKey($property->id)->lockForUpdate()->firstOrFail();
                if ($locked->current_business_date->toDateString() !== $old) {
                    throw new RuntimeException('İş günü bu arada değişti ('.$locked->current_business_date->toDateString().'); yeniden çalıştırın.');
                }
                if ($this->closedDays($property->id) !== [0, 0] || $this->blockers($property->id) !== [] || $this->later($property->id, $date) > 0) {
                    throw new RuntimeException('Bu arada gece kapanışı ya da RS PMS kaydı oluştu; yeniden çalıştırın.');
                }
                $locked->update(['current_business_date' => $date]);
                DB::table('pms_business_dates')->updateOrInsert(['property_id' => $property->id, 'business_date' => $date],
                    ['status' => 'open', 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

                return $this->refresh($locked, $old, $date);
            });
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            if (! $dry) {
                $lock->release();
            }
        }
        Audit::record('property', $property->id, 'business_date_set', ['current_business_date' => $old], ['current_business_date' => $date],
            'pms:set-business-date (canlıya geçiş)', $property->id, 'console');

        $this->info("İş günü {$date} olarak ayarlandı.");
        $this->line("Yenilenen: müsaitlik {$result['availability']}, biten arıza {$result['outages']}, bırakılan blok odası {$result['block_rooms']}.");
        $this->line('Kur: o günün kuru yoksa son kur kullanılır; bankadan almak için php artisan pms:fetch-exchange-rates.');

        return self::SUCCESS;
    }

    private function property(): ?Property
    {
        $code = $this->option('property');
        $query = Property::query()->where('is_active', true);
        if ($code) {
            $property = $query->where('code', $code)->first();
            $property ?? $this->error("Tesis bulunamadı: {$code}");

            return $property;
        }
        $all = $query->orderBy('id')->get();
        if ($all->count() !== 1) {
            $this->error('Birden çok (ya da hiç) etkin tesis var; --property=KOD verin.');

            return null;
        }

        return $all->first();
    }

    /** Engeller: kapanış yapılmış ya da RS PMS'te doğmuş kayıt varsa ret (sayılarıyla). */
    private function allowed(int $propertyId, string $date): bool
    {
        [$runs, $closed] = $this->closedDays($propertyId);
        if ($runs || $closed) {
            $this->error("RS PMS'te gece kapanışı yapılmış ({$runs} çalıştırma, {$closed} kapanmış gün): iş günü yalnız gece kapanışıyla ilerler.");

            return false;
        }
        if ($later = $this->later($propertyId, $date)) {
            $this->error("{$date} tarihinden sonraki iş gününe yazılmış {$later} aktarım kaydı (folyo kaydı / fatura) var; iş günü bunların gerisine alınamaz.");

            return false;
        }
        if ($blockers = $this->blockers($propertyId)) {
            foreach ($blockers as $name => $count) {
                $this->line(mb_str_pad($name, 40).' '.$count);
            }
            $this->error("RS PMS'te doğmuş kayıt var; iş günü değiştirilemez (aktarımla gelen kayıtlar engel değildir).");

            return false;
        }

        return true;
    }

    /** Yeni günden sonraki iş gününe yazılmış folyo kaydı / fatura (iş günü geri alınırken; aktarımla gelenler ileri tarihli kalmasın). */
    private function later(int $propertyId, string $date): int
    {
        return DB::table('pms_postings')->where('property_id', $propertyId)->where('business_date', '>', $date)->count()
            + DB::table('pms_invoices')->where('property_id', $propertyId)->where('business_date', '>', $date)->count();
    }

    /** @return array{0: int, 1: int} gece kapanışı çalıştırması (her durum) ve kapanmış gün sayısı */
    private function closedDays(int $propertyId): array
    {
        return [DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->count(),
            DB::table('pms_business_dates')->where('property_id', $propertyId)->where('status', 'closed')->count()];
    }

    /** @return array<string, int> RS PMS'te doğmuş (ya da aktarımla geldiği kesin olmayan) kayıtlar, yalnız sıfırdan büyükler */
    private function blockers(int $propertyId): array
    {
        $counts = [
            'Folyo kaydı (RS PMS)' => DB::table('pms_postings')->where('property_id', $propertyId)
                ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '<>', 'import')->orWhereNull('legacy_id'))->count(),
            'Fatura (RS PMS)' => DB::table('pms_invoices')->where('property_id', $propertyId)->whereNull('legacy_id')->count(),
            'Cari fatura (RS PMS)' => DB::table('pms_ar_invoices')->where('property_id', $propertyId)->whereNull('legacy_id')->count(),
            'Cari tahsilat' => DB::table('pms_ar_payments')->where('property_id', $propertyId)->count(),
            'Kasa vardiyası' => DB::table('pms_cashier_shifts')->where('property_id', $propertyId)->count(),
        ];

        return array_filter($counts);
    }

    private function affected(int $propertyId, string $date): void
    {
        $res = fn () => DB::table('pms_reservations')->where('property_id', $propertyId);
        $rows = [
            'Yeni günde gelen (kesin / opsiyon)' => $res()->whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', $date)->count(),
            'İçerideki misafir' => $res()->where('status', 'in_house')->count(),
            'Çıkışı yeni günden önce olan içerideki' => $res()->where('status', 'in_house')->where('departure_date', '<', $date)->count(),
            'Gelişi geçmiş kesin / opsiyon' => $res()->whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', '<', $date)->count(),
        ];
        foreach ($rows as $name => $count) {
            $this->line(mb_str_pad($name, 41).' '.$count);
        }
        $this->line('Yeni günde gelenler giriş yapmazsa ilk gece kapanışında no-show olur (Suite8).');
        if ($rows['Gelişi geçmiş kesin / opsiyon'] > 0) {
            $this->warn('Gelişi geçmiş kesin / opsiyon: ilk gece kapanışında no-show olur (cezasız: no-show cezası yalnız kapanan günün gelişlerine). '
                .'Fidelio\'da girmiş ya da iptal edilmişlerse önce durumlarını eşitleyin.');
        }
        if ($rows['Çıkışı yeni günden önce olan içerideki'] > 0) {
            $this->warn('Çıkışı geçmiş içerideki misafir ilk gece kapanışını durdurur ("çıkış yapılmamış"); çıkışlarını ya da tarihlerini düzeltin.');
        }
    }

    /** @return array{availability: string, outages: int, block_rooms: int} */
    private function refresh(Property $property, string $old, string $date): array
    {
        $new = CarbonImmutable::parse($date);
        $horizon = $new->addDays(max(1, (int) GlobalSettings::value($property->id, 'night_audit', 'availability_forecast_days')));
        $from = CarbonImmutable::parse(min($old, $date));
        app(AvailabilityService::class)->rebuild($property->id, $from, $horizon);

        $hk = app(HousekeepingService::class);
        $outages = $hk->expireOutages($property->id, $date, null, 'business_date_set');
        foreach (DB::table('pms_rooms')->where('property_id', $property->id)->where('is_pseudo', false)->whereNull('deleted_at')->pluck('id') as $roomId) {
            $hk->syncServiceStatus($property->id, (int) $roomId, null, 'business_date_set');
        }
        $blocks = app(BlockService::class)->releaseDue($property->id, $date);

        return ['availability' => $from->toDateString().' – '.$horizon->toDateString(), 'outages' => $outages, 'block_rooms' => (int) ($blocks['rooms_released'] ?? 0)];
    }
}
