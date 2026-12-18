<?php

namespace App\Domain\NightAudit\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Housekeeping\Services\RoomServiceFlagService;
use App\Domain\Logo\LogoExportService;
use App\Domain\Logo\LogoMappings;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Exceptions\NightAuditStaleException;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Pbx\PbxService;
use App\Domain\Rates\Models\Package;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\AllowanceService;
use App\Domain\Rates\Services\AvailabilityService;
use App\Domain\Rates\Services\PackagePosting;
use App\Domain\Reports\ReportBuilder;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reports\ScheduledTaskService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Models\ReservationNight;
use App\Domain\Reservations\Services\BlockService;
use App\Domain\Reservations\Services\FixedChargeService;
use App\Domain\Reservations\Services\NoShowPenalty;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Gece kapanışı (Fidelio Night Audit sırası):
 *  1. Kontroller   — çıkışı geçmiş içerideki misafir, gelmeyen misafir (bakiyeli / bakiyesiz), süresi dolan ve açılması beklenen
 *                    hesaplar (FA), açık kasa. Her kontrolün cevabı (Stop / Continue) NightAuditAnswers'ta; Stop olan kontrolde kayıt
 *                    varsa kapanış durur, amir onayıyla geçilir.
 *  2. No-show      — bugün gelmesi gerekip gelmeyen kesin rezervasyonlar no-show olur.
 *  2b. Hesaplar    — süresi dolan FA bir gün uzatılır, açılması beklenen FA açılır.
 *  3. Oda ücretleri — içerideki her rezervasyonun bu geceki fiyatı folyoya yazılır; fiyata dahil paket elemanları
 *                    (kahvaltı, akşam yemeği) kendi kodlarına ayrılır, kalan oda koduna yazılır. Ücretsiz/ev kullanımında kayıt yok.
 *  4. İstatistik   — günlük istatistik (toplam ve oda tipi), işlem kodu bazında gelir, defter dengesi.
 *  5. İş günü      — bugün kapanır, ertesi gün açılır.
 * Her adım kaydedilir; yarıda kalan kapanış tekrar çalıştırıldığında çift kayıt üretmez (idempotency_key).
 */
class NightAuditService
{
    /** HATA-123: gelişi geçen bekleme listesi rezervasyonunun iptal sebebi kodu. */
    public const WAITLIST_REASON = 'WLX';

    /**
     * HATA-128: advance_date iş gününü tek işlemde ilerletir (kapanan gün "closed", yeni gün "open", otelin tarihi); ilerledikten sonraki işler
     * (biten OOO / OOS, hizmet durumu, MUR / DND, müsaitlik penceresi, blok bırakma) ayrı ve tekrar çalıştırılabilir "new_day" adımıdır.
     */
    public const STEPS = ['checks', 'no_shows', 'accounts', 'room_charges', 'statistics', 'advance_date', 'new_day'];

    /** Bu çalıştırmada arayüzlere NS (gece kapanışı başladı) gönderildi mi: çıkışta NE gönderilir. */
    private bool $interfacesSignalled = false;

    public function __construct(private readonly PostingService $postings, private readonly AvailabilityService $availability,
        private readonly NoShowPenalty $noShowPenalty) {}

    /**
     * Kapanış öncesi kontrol listesi (çalıştırmadan): ekranda gösterilir. Her kontrol: önem (block/warn) ve ilgili rezervasyonlar.
     *
     * @return array<string, array{severity:string, items:Collection}>
     */
    public function preview(int $propertyId): array
    {
        $bd = Property::query()->findOrFail($propertyId)->current_business_date->toDateString();
        $answers = NightAuditAnswers::get($propertyId);
        $checks = [];
        foreach ($this->checkQueries($propertyId, $bd) as $code => $query) {
            $items = $query instanceof Builder && $query->getModel() instanceof Reservation
                ? $query->with(['profile:id,display_name', 'room:id,number'])->get() : $query->get();
            $checks[$code] = ['severity' => NightAuditAnswers::severity($answers[$code]), 'answer' => $answers[$code], 'items' => $items];
        }

        return $checks;
    }

    /**
     * Kontrollerin sorguları (Fidelio "Answers for Automatic Night Audit" sırası).
     *
     * @return array<string, Builder|\Illuminate\Database\Query\Builder>
     */
    private function checkQueries(int $propertyId, string $bd): array
    {
        $res = fn () => Reservation::query()->where('property_id', $propertyId);
        $arrivals = fn () => $res()->whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', $bd);
        $withBalance = fn ($q) => $q->where('balance', '!=', 0);
        $accounts = fn () => Folio::query()->where('property_id', $propertyId)->whereNull('reservation_id')->where('status', 'open');

        return [
            // Suite8 "Departures not checked out": günübirlik (day use) misafir de çıkış yapılmadan gün kapanmaz
            'departures_pending' => $res()->where('status', 'in_house')->where('departure_date', '<=', $bd),
            'arrivals_pending' => $arrivals()->whereDoesntHave('folios', $withBalance),
            'no_show_balance' => $arrivals()->whereHas('folios', $withBalance),
            'due_out_accounts' => $accounts()->whereNotNull('valid_until')->where('valid_until', '<=', $bd),
            'expected_accounts' => $accounts()->whereNull('actual_from')->whereNotNull('valid_from')->where('valid_from', '<=', $bd),
            'open_cashier_shifts' => DB::table('pms_cashier_shifts')->where('property_id', $propertyId)->where('status', 'open')->where('business_date', '<=', $bd),
        ] + (GlobalSettings::value($propertyId, 'night_audit', 'country_mandatory') || GlobalSettings::value($propertyId, 'night_audit', 'nationality_mandatory')
            // Fidelio "Country code mandatory for in house guests": uyruğu boş içerideki misafir kapanışı durdurur
            ? ['missing_country' => $res()->where('status', 'in_house')->whereHas('profile', fn ($q) => $q->whereNull('nationality_code')->orWhere('nationality_code', ''))] : []);
    }

    /**
     * Gece kapanışı yalnız iş günü bugünden (otelin saat dilimi) önceyse çalışır: kapanış iş gününü en fazla bugüne getirir,
     * ileri tarihe götürmez. Örn. 01.12 sabahı 03:00'te 30.11 kapanır, iş günü 01.12 olur; aynı gün ikinci kez çalışmaz.
     */
    public static function canCloseToday(Property $property): bool
    {
        return $property->current_business_date->toDateString() < self::today($property);
    }

    public static function today(Property $property): string
    {
        return now($property->timezone ?: config('app.timezone'))->toDateString();
    }

    /**
     * @param  string|null  $expectedDate  kapatılmak istenen iş günü (Y-m-d): ekranın gösterdiği / zamanlanmış görevin okuduğu tarih. Verilirse
     *                                     kilit altında otelin iş günüyle karşılaştırılır; farklıysa (o gün az önce kapandı) çalışmaz (HATA-67).
     */
    public function run(int $propertyId, ?int $userId = null, array $acknowledged = [], ?string $expectedDate = null, ?string $takeoverReason = null): int
    {
        // HATA-67: aynı otelde iki gece kapanışı aynı anda çalışmaz (iki sekme / zamanlanmış + elle). Kilit süre aşımıyla kendiliğinden düşer.
        $lock = Cache::lock('pms:night-audit:'.$propertyId, 3600);
        $locked = $lock->get();
        // HATA-112: kilit tutulu ya da kayıt "running" ise ve süreç ölmüş / sinyal kesilmişse yalnız gerekçeli devralmayla sürer
        try {
            $this->guardRunning($propertyId, $userId, $takeoverReason, $locked);
        } catch (\Throwable $e) {
            if ($locked) {
                $lock->release();
            }
            throw $e;
        }
        if (! $locked) {
            $lock->forceRelease();   // devralındı: ölü sürecin kilidi
            if (! $lock->get()) {
                throw new NightAuditException(__('pms.err.audit_running'));
            }
        }
        try {
            // performans: kapanış süresince Genel Ayarlar grupları bir kez okunur (oda / kayıt başına sorgu yok)
            return NightAuditGate::during($propertyId, fn () => GlobalSettings::remember(fn () => $this->runLocked($propertyId, $userId, $acknowledged, $expectedDate)));
        } catch (UniqueConstraintViolationException) {
            throw new NightAuditException(__('pms.err.audit_running'));   // kilit paylaşılmayan önbellekte (ayrı sunucu) yine de ikinci kayıt
        } catch (\Throwable $e) {
            // HATA-106: yarıda kalan kapanış "running" kalmaz (kayıtlar yeniden açılır); tekrar çalıştırılınca bitmemiş adımlardan sürer
            $ids = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('status', 'running')->pluck('id');
            DB::table('pms_night_audit_steps')->whereIn('run_id', $ids)->where('status', 'running')->update(['status' => 'failed', 'error' => Str::limit($e->getMessage(), 250)]);
            DB::table('pms_night_audit_runs')->whereIn('id', $ids)->update(['status' => 'failed', 'updated_at' => now()]);
            throw $e;
        } finally {
            // Arayüzlere NE: kapanış "running"den çıktı (tamamlandı, kontrolde durdu ya da hata) — NS gönderildiyse
            if ($this->interfacesSignalled) {
                $this->interfacesSignalled = false;
                try {
                    app(PbxService::class)->nightAudit($propertyId, false);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            $lock->release();
        }
    }

    /**
     * HATA-112: bu otelde "running" kapanış varsa: çalışıyorsa (ya da kilit başkasındaysa ve takılı değilse) reddedilir; takılıysa gerekçe
     * olmadan NightAuditStaleException (ekran devralma formunu gösterir), gerekçeyle devralınır ve denetim kaydına yazılır.
     */
    private function guardRunning(int $propertyId, ?int $userId, ?string $takeoverReason, bool $locked): void
    {
        self::supersedeStale($propertyId);   // HATA-130: eski günlerin kırık çalışmaları devralma istemez
        $run = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('status', 'running')->orderByDesc('id')->first();
        if (! $run) {
            if (! $locked) {
                throw new NightAuditException(__('pms.err.audit_running'));   // kilit tutulu, kayıt henüz yok: başka süreç başlıyor
            }

            return;
        }
        $why = NightAuditGate::staleReason($run);
        if ($why === null) {
            throw new NightAuditException(__('pms.err.audit_running'));
        }
        $minutes = (int) GlobalSettings::value($propertyId, 'night_audit', 'stale_minutes');
        if (trim((string) $takeoverReason) === '') {
            throw new NightAuditStaleException(__('pms.err.audit_stale', ['date' => CarbonImmutable::parse($run->business_date)->format('d.m.Y'),
                'why' => __('pms.err.audit_stale_why.'.$why, ['min' => $minutes]), 'step' => $run->current_step ?? '-',
                'at' => $run->heartbeat_at ? CarbonImmutable::parse($run->heartbeat_at)->format('d.m.Y H:i') : '-']), (int) $run->id, $why);
        }
        Audit::record('night_audit_run', (int) $run->id, 'night_audit_takeover',
            ['host' => $run->host, 'pid' => $run->pid, 'heartbeat_at' => $run->heartbeat_at, 'current_step' => $run->current_step, 'stale' => $why],
            NightAuditGate::process() + ['user_id' => $userId], mb_substr(trim((string) $takeoverReason), 0, 200), $propertyId);
        DB::table('pms_night_audit_steps')->where('run_id', $run->id)->where('status', 'running')->update(['status' => 'failed', 'error' => 'stale: '.$why]);
        DB::table('pms_night_audit_runs')->where('id', $run->id)->update(['status' => 'failed', 'updated_at' => now()]);   // runLocked bitmemiş adımdan sürdürür
    }

    private function runLocked(int $propertyId, ?int $userId, array $acknowledged, ?string $expectedDate): int
    {
        $property = Property::query()->findOrFail($propertyId);   // kilit alındıktan sonra okunur: önceki kapanışın ilerlettiği tarih görünür
        $bd = $property->current_business_date->toDateString();
        // HATA-128: iş günü ilerledikten sonra yarıda kalan kapanış (Suite8): yeni günü kapatmaz, kesilen günün kalan adımlarını sürdürür.
        // Ekran kesilen günü gönderir; eski sekmeden gelen yeni gün tarihi de sürdürmeye yol açar (yeni gün kapanmaz).
        if ($interrupted = self::interrupted($propertyId)) {
            $resumeDate = CarbonImmutable::parse($interrupted->business_date)->toDateString();
            if ($expectedDate !== null && ! in_array($expectedDate, [$resumeDate, $bd], true)) {
                throw new NightAuditException(__('pms.err.audit_date_changed', ['date' => CarbonImmutable::parse($expectedDate)->format('d.m.Y'),
                    'current' => CarbonImmutable::parse($resumeDate)->format('d.m.Y')]));
            }

            return $this->steps($property, $resumeDate, $interrupted, $userId, $acknowledged);
        }
        if ($expectedDate !== null && $expectedDate !== $bd) {
            // HATA-67: ikinci istek ilki bittikten hemen sonra gelirse iş günü iki kez ilerlemez (Suite8: ekrandaki tarih gönderilir)
            throw new NightAuditException(__('pms.err.audit_date_changed', ['date' => CarbonImmutable::parse($expectedDate)->format('d.m.Y'),
                'current' => $property->current_business_date->format('d.m.Y')]));
        }
        if (! MigrationSettings::for($propertyId)->nightAuditAllowed()) {
            throw new NightAuditException(__('pms.migration.err_audit_off'));
        }
        if (! self::canCloseToday($property)) {
            throw new NightAuditException(__('pms.err.audit_future', ['date' => $property->current_business_date->format('d.m.Y'),
                'today' => CarbonImmutable::parse(self::today($property))->format('d.m.Y')]));
        }

        $run = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('business_date', $bd)->first();
        if ($run && $run->status === 'completed') {
            throw new NightAuditException(__('pms.err.audit_closed', ['date' => $bd]));
        }

        return $this->steps($property, $bd, $run, $userId, $acknowledged);
    }

    /**
     * HATA-128: iş günü ilerlemiş ama adımları bitmemiş kapanış (çalışıyor / hata / devralındı): advance_date adımına girmiş, günü otelin
     * şimdiki iş gününden önce. Varsa gece kapanışı yeni günü değil bu çalışmayı sürdürür; ekran bunu gösterir.
     */
    public static function interrupted(int $propertyId): ?object
    {
        $current = Property::query()->whereKey($propertyId)->value('current_business_date');
        if (! $current) {
            return null;
        }

        // HATA-130: yalnız şimdiki iş gününden bir önceki günün kapanışı (iş gününü bu kapanış ilerletti). Daha eski kırık çalışmalar
        // (sonraki günler kapandıysa) sürdürülmez; yeni kapanış onları "yerine geçildi" diye kapatır (supersedeStale).
        $previous = CarbonImmutable::parse($current)->subDay()->toDateString();

        return DB::table('pms_night_audit_runs as r')->where('r.property_id', $propertyId)->whereIn('r.status', ['running', 'failed'])
            ->where('r.business_date', $previous)
            ->whereExists(fn ($q) => $q->from('pms_night_audit_steps as s')->whereColumn('s.run_id', 'r.id')->where('s.code', 'advance_date'))
            ->whereNotExists(fn ($q) => $q->from('pms_night_audit_runs as c')->whereColumn('c.property_id', 'r.property_id')
                ->where('c.status', 'completed')->whereColumn('c.business_date', '>=', 'r.business_date'))
            ->first(['r.*']);
    }

    /**
     * HATA-130: şimdiki iş gününden bir önceki günden daha eski "running" / "failed" çalışmalar (sonraki günler kapanmış) sürdürülemez ve
     * devralma istemez: yeni kapanış başlarken "superseded" olur, notuna ve denetim kaydına yazılır.
     */
    private static function supersedeStale(int $propertyId): void
    {
        $current = Property::query()->whereKey($propertyId)->value('current_business_date');
        if (! $current) {
            return;
        }
        $current = CarbonImmutable::parse($current);
        $stale = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->whereIn('status', ['running', 'failed'])
            ->where('business_date', '<', $current->subDay()->toDateString())->get(['id', 'business_date', 'status', 'current_step', 'notes']);
        foreach ($stale as $run) {
            $note = __('pms.audit.superseded_note', ['date' => $current->format('d.m.Y')]);
            DB::table('pms_night_audit_steps')->where('run_id', $run->id)->where('status', 'running')->update(['status' => 'failed', 'error' => 'superseded']);
            DB::table('pms_night_audit_runs')->where('id', $run->id)->whereIn('status', ['running', 'failed'])
                ->update(['status' => 'superseded', 'notes' => trim(($run->notes ? $run->notes."\n" : '').$note), 'updated_at' => now()]);
            Audit::record('night_audit_run', (int) $run->id, 'superseded', ['status' => $run->status, 'step' => $run->current_step],
                ['status' => 'superseded', 'business_date' => $current->toDateString()], $note, $propertyId);
        }
    }

    /** Kapanışın adımları ($run: sürdürülen çalışma; yoksa yeni). */
    private function steps(Property $property, string $bd, ?object $run, ?int $userId, array $acknowledged): int
    {
        $propertyId = (int) $property->id;
        // HATA-106: otel satırı yazma kilidiyle "running" yapılır; o an yazılmakta olan folyo kayıtları (paylaşımlı kilit) önce biter,
        // sonrakiler NightAuditGate'te reddedilir — gelir hesaplandıktan sonra kapanan güne kayıt düşmez
        $signalled = 0;
        $runId = DB::transaction(function () use ($run, $propertyId, $bd, $userId, &$signalled) {
            Property::query()->whereKey($propertyId)->lockForUpdate()->first();
            $runId = $run->id ?? DB::table('pms_night_audit_runs')->insertGetId([
                'property_id' => $propertyId, 'business_date' => $bd, 'status' => 'running', 'trigger' => 'manual', 'run_by' => $userId,
                'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('pms_night_audit_runs')->where('id', $runId)->update(['status' => 'running', 'heartbeat_at' => now(), 'updated_at' => now()] + NightAuditGate::process());
            // Suite8 / IFC8: arayüzlere FIAS NS (Night Audit Start), "running" ile aynı işlemde; çıkışta NE (run())
            $signalled = app(PbxService::class)->nightAudit($propertyId, true);

            return $runId;
        });
        $this->interfacesSignalled = $signalled > 0;

        foreach (self::STEPS as $i => $step) {
            $done = DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', $step)->where('status', 'done')->exists();
            // SORU-28: sürdürülen (devralınan / hata ya da kontrolden sonra yeniden çalışan) kapanışta gelir ve istatistik her zaman yeniden
            // hesaplanır (sil + yeniden yaz): arada kapanan güne düşen kayıt da istatistiğe girer
            if ($done && ! ($run && $step === 'statistics')) {
                continue;
            }
            DB::table('pms_night_audit_steps')->updateOrInsert(['run_id' => $runId, 'code' => $step], ['sequence' => $i + 1, 'status' => 'running', 'started_at' => now()]);
            DB::table('pms_night_audit_runs')->where('id', $runId)->update(['current_step' => $step, 'heartbeat_at' => now()]);   // HATA-112: adım başında sinyal

            $result = match ($step) {
                'checks' => $this->checks($runId, $property, $bd, $acknowledged, $userId),
                'no_shows' => $this->noShows($property, $bd, $userId),
                'accounts' => $this->accounts($property, $bd),
                'room_charges' => $this->roomCharges($property, $bd, $userId),
                'statistics' => $this->statistics($property, $bd),
                'advance_date' => $this->advance($property, $bd, $runId, $userId),
                'new_day' => $this->newDay($property, $bd, $userId),
            };

            DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', $step)
                ->update(['status' => 'done', 'finished_at' => now(), 'result' => json_encode($result)]);
        }

        DB::table('pms_night_audit_runs')->where('id', $runId)->update([
            'status' => 'completed', 'finished_at' => now(), 'current_step' => null, 'updated_at' => now(),
            'report_pack' => json_encode($this->reportPack($propertyId, $bd,
                json_decode((string) DB::table('pms_night_audit_runs')->where('id', $runId)->value('report_pack'), true)['snapshots'] ?? [])),
        ]);
        try {   // "kapanıştan sonra" zamanlanmış görevler (kapanan günle); e-posta hatası kapanışı bozmaz
            app(ScheduledTaskService::class)->runAfterAudit($propertyId, $bd);
        } catch (\Throwable $e) {
            report($e);
        }
        try {   // Logo günlük partileri (docs/05; Genel Ayarlar → Logo, Varsayılan açık); hata kapanışı bozmaz, parti ekranından yeniden üretilir
            app(LogoExportService::class)->afterAudit($propertyId, $bd, $userId);
        } catch (\Throwable $e) {
            report($e);
        }

        return $runId;
    }

    private function checks(int $runId, Property $property, string $bd, array $acknowledged, ?int $userId = null): array
    {
        DB::table('pms_night_audit_checks')->where('run_id', $runId)->delete();
        $answers = NightAuditAnswers::get($property->id);
        $checks = [];
        foreach ($this->checkQueries($property->id, $bd) as $code => $query) {
            $model = $query instanceof Builder ? $query->getModel() : null;
            $items = match (true) {
                $model instanceof Reservation => $query->pluck('confirmation_number')->all(),
                $model instanceof Folio => $query->pluck('folio_number')->all(),
                default => $query->pluck('id')->all(),
            };
            $checks[$code] = [NightAuditAnswers::severity($answers[$code]), $items];
        }

        $blocking = [];
        foreach ($checks as $code => [$severity, $items]) {
            $ack = $acknowledged[$code] ?? null;
            DB::table('pms_night_audit_checks')->insert([
                'run_id' => $runId, 'code' => $code, 'severity' => $severity, 'items_count' => count($items), 'items' => json_encode($items),
                'acknowledged_reason' => $ack, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($severity === 'block' && $items && ! $ack) {
                $blocking[] = $code;
            }
        }
        // Logo (docs/05): ayar açıksa (Varsayılan kapalı) son 90 günde kullanılan kalemin hesap eşlemesi eksikken kapanış durur
        $logoMissing = GlobalSettings::value($property->id, 'logo', 'block_audit_on_missing_mapping')
            ? LogoMappings::missing($property->id)->where('used', true)->count() : 0;
        if ($logoMissing && ! $blocking) {
            DB::table('pms_night_audit_runs')->where('id', $runId)->update(['status' => 'held', 'exceptions_count' => 1]);
            DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'checks')->update(['status' => 'failed', 'error' => 'logo_mapping']);
            throw new NightAuditException(__('pms.logo.err_audit_missing', ['count' => $logoMissing]));
        }
        DB::table('pms_night_audit_runs')->where('id', $runId)->update(['exceptions_count' => count($blocking)]);
        if ($blocking) {
            DB::table('pms_night_audit_runs')->where('id', $runId)->update(['status' => 'held']);
            DB::table('pms_night_audit_steps')->where('run_id', $runId)->where('code', 'checks')->update(['status' => 'failed', 'error' => implode(', ', $blocking)]);
            throw new NightAuditException(__('pms.err.audit_blocked', ['checks' => implode(', ', $blocking)]));
        }

        // A2/A5: kalan geliş-çıkış ve oda durumu raporları kontroller geçtiği andaki haliyle (uzatma, no-show ve oda ücreti adımlarından önce);
        // pakete girer, sonra değişmez
        $snapshots = [];
        foreach (ReportCatalog::NIGHT_AUDIT_SNAPSHOT as $key) {
            $snapshots[$key] = $this->report($property->id, $bd, $key);
        }
        DB::table('pms_night_audit_runs')->where('id', $runId)->update(['report_pack' => json_encode(['snapshots' => $snapshots])]);

        // SORU-31: çıkışı yapılmamış misafir (günübirlik dahil) amir onayıyla ya da auto_extend_due_outs açıkken bir gece uzatılır
        $extended = ($checks['departures_pending'][1] ?? []) ? $this->extendDueOuts($property, $bd, $userId, $acknowledged['departures_pending'] ?? null) : [];

        return array_map(fn ($c) => count($c[1]), $checks) + ($extended ? ['due_outs_extended' => $extended] : []);
    }

    /**
     * SORU-31 (Varsayılan (Suite8)): çıkış günü kapanan gün ya da daha önce olup çıkışı yapılmamış içerideki misafir bir gece uzatılır
     * (çıkış = kapanan gün + 1); günübirlik konaklamaya çevrilir. Kapanan günün gecesini room_charges adımı normal yoldan yazar; daha önceki
     * yazılmamış geceler (çıkışı geçmiş, günübirliğin giriş günü) burada aynı yoldan (postNight) yazılır. Oda ertesi gün başka rezervasyona
     * verilmişse ya da kapasite yoksa kapanış durur: misafir çıkarılır ya da diğer rezervasyon taşınır.
     *
     * @return list<string> uzatılan rezervasyon numaraları
     */
    private function extendDueOuts(Property $property, string $bd, ?int $userId, ?string $reason): array
    {
        $next = CarbonImmutable::parse($bd)->addDay()->toDateString();
        $extended = [];
        $reservations = Reservation::query()->where('property_id', $property->id)->where('status', 'in_house')->where('departure_date', '<=', $bd)->orderBy('id')->get();
        foreach ($reservations as $reservation) {
            try {
                DB::transaction(function () use ($property, $reservation, $bd, $next, $userId, $reason) {
                    $old = ['departure_date' => $reservation->departure_date->toDateString(), 'is_day_use' => (bool) $reservation->is_day_use];
                    if ($reservation->is_day_use) {
                        // günübirliğin gecesi artık gerçek gece: aynı gün o odaya gelecek misafir (HATA-117 ile uyarıyla verilmiş) varsa uzatılmaz
                        $clash = ReservationNight::query()->active()->where('room_id', $reservation->room_id)->where('reservation_id', '<>', $reservation->id)
                            ->whereBetween('stay_date', [$reservation->arrival_date->toDateString(), $bd])
                            ->whereHas('reservation', fn ($q) => $q->whereIn('status', ['confirmed', 'in_house', 'tentative']))
                            ->with('reservation:id,confirmation_number')->orderBy('stay_date')->first();
                        if ($clash) {
                            throw new ReservationException(__('pms.err.room_taken_extend', ['room' => $reservation->room?->number,
                                'date' => $clash->stay_date->format('d.m.Y'), 'res' => $clash->reservation?->confirmation_number ?: '#'.$clash->reservation_id]));
                        }
                        $reservation->update(['is_day_use' => false, 'updated_by' => $userId]);
                    }
                    $fresh = app(ReservationService::class)->changeDates($reservation->fresh(), $reservation->arrival_date->toDateString(), $next, $userId);
                    foreach ($fresh->nightRows()->where('status', 'expected')->where('stay_date', '<', $bd)->orderBy('stay_date')->get() as $night) {
                        $night->setRelation('reservation', $fresh);
                        if ($night->is_complimentary || $night->is_house_use) {
                            $night->update(['status' => 'posted']);

                            continue;
                        }
                        $this->postNight($property, $night, $userId);
                    }
                    Audit::record('reservation', (int) $reservation->id, 'night_audit_extended', $old, ['departure_date' => $next, 'is_day_use' => false],
                        $reason ?: __('pms.audit.due_out_auto_extended'), (int) $property->id);
                });
            } catch (ReservationException|PostingException $e) {
                DB::table('pms_night_audit_steps')->where('code', 'checks')->whereIn('run_id', DB::table('pms_night_audit_runs')->where('property_id', $property->id)
                    ->where('business_date', $bd)->select('id'))->update(['status' => 'failed', 'error' => 'departures_pending']);
                DB::table('pms_night_audit_runs')->where('property_id', $property->id)->where('business_date', $bd)->where('status', 'running')->update(['status' => 'held']);
                throw new NightAuditException(__('pms.audit.err_extend', ['confirmation' => $reservation->confirmation_number, 'error' => $e->getMessage()]));
            }
            $extended[] = (string) $reservation->confirmation_number;
        }

        return $extended;
    }

    private function noShows(Property $property, string $bd, ?int $userId): array
    {
        $waitlist = $this->expireWaitlist($property, $bd, $userId);
        $reservations = Reservation::query()->where('property_id', $property->id)->whereIn('status', ['confirmed', 'tentative'])->where('arrival_date', $bd)->get();
        foreach ($reservations as $reservation) {
            if ($reservation->room_id && ($status = ReservationOptions::roomStatus($property->id, 'status_after_no_show'))) {
                DB::table('pms_rooms')->where('id', $reservation->room_id)->where('fo_status', 'vacant')->update(['hk_status' => $status, 'hk_status_changed_at' => now()]);
            }
            $reservation->update(['status' => 'no_show', 'no_show_at' => now(), 'room_id' => null]);
            $reservation->nightRows()->where('status', 'expected')->update(['status' => 'cancelled', 'room_id' => null]);
            DB::table('pms_reservation_status_logs')->insert(['reservation_id' => $reservation->id, 'from_status' => 'confirmed', 'to_status' => 'no_show',
                'business_date' => $bd, 'user_id' => $userId, 'created_at' => now()]);
            $this->availability->rebuild($property->id, $reservation->arrival_date, $reservation->departure_date, (int) $reservation->room_type_id);
        }

        // No-show cezası (SORU-19/8; Varsayılan (Suite8): politika varsa yazılır, Genel ayarlar → Billing ile kapatılır). O günün bütün
        // no-show'ları için çağrılır: yarıda kalıp yeniden çalışan adımda önce çevrilenler de kapsanır; NoShowPenalty çift ceza yazmaz.
        $penalties = 0;
        $penaltyTotal = 0.0;
        $notGuaranteed = 0;
        if (GlobalSettings::value($property->id, 'billing', 'night_audit_no_show_penalty')) {
            $noShows = Reservation::query()->where('property_id', $property->id)->where('status', 'no_show')->where('arrival_date', $bd)->get();
            // SORU-22: ceza yalnız garantili rezervasyon tipine (Suite8 guaranteed); garantisizlere Billing → "garantisiz no-show'a da ceza" ile
            if (! GlobalSettings::value($property->id, 'billing', 'no_show_penalty_non_guaranteed')) {
                $guaranteed = DB::table('pms_reservation_types')->whereIn('id', $noShows->pluck('reservation_type_id')->unique())->where('is_guaranteed', true)->pluck('id')->all();
                $notGuaranteed = $noShows->count();
                $noShows = $noShows->filter(fn ($r) => in_array($r->reservation_type_id, $guaranteed));
                $notGuaranteed -= $noShows->count();
            }
            foreach ($noShows as $reservation) {
                if ($posting = $this->noShowPenalty->apply($reservation, $userId)) {
                    $penalties++;
                    $penaltyTotal += (float) $posting->amount;
                }
            }
        }

        return ['no_shows' => $reservations->count(), 'penalties' => $penalties, 'penalty_total' => round($penaltyTotal, 2), 'penalty_not_guaranteed' => $notGuaranteed,
            'waitlist_cancelled' => $waitlist];
    }

    /**
     * HATA-123: gelişi geçmiş (geliş ≤ kapanan gün) bekleme listesi rezervasyonu iptal edilir, sebep "Waitlist expired" (iptal sebebi WLX;
     * yoksa oluşturulur), ceza yazılmaz. Varsayılan (Suite8): açık — Genel Ayarlar → Night Audit → cancel_expired_waitlist.
     *
     * @return list<string> iptal edilen rezervasyon numaraları (adım sonucunda listelenir)
     */
    private function expireWaitlist(Property $property, string $bd, ?int $userId): array
    {
        if (! GlobalSettings::value($property->id, 'night_audit', 'cancel_expired_waitlist')) {
            return [];
        }
        $expired = Reservation::query()->where('property_id', $property->id)->where('status', 'waitlist')->where('arrival_date', '<=', $bd)->orderBy('id')->get();
        if ($expired->isEmpty()) {
            return [];
        }
        $reason = DB::table('pms_reason_codes')->where('property_id', $property->id)->where('category', 'cancellation')->where('code', self::WAITLIST_REASON)->value('id')
            ?? DB::table('pms_reason_codes')->insertGetId(['property_id' => $property->id, 'category' => 'cancellation', 'code' => self::WAITLIST_REASON,
                'name' => 'Waitlist expired', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $service = app(ReservationService::class);
        $numbers = [];
        foreach ($expired as $reservation) {
            $service->cancel($reservation, (int) $reason, $userId);
            $numbers[] = (string) ($reservation->confirmation_number ?: '#'.$reservation->id);
        }

        return $numbers;
    }

    /** Rezervasyonsuz hesaplar (FA): "continue" cevabında süresi dolan uzatılır, açılması beklenen açılır. */
    private function accounts(Property $property, string $bd): array
    {
        $queries = $this->checkQueries($property->id, $bd);
        $next = CarbonImmutable::parse($bd)->addDay()->toDateString();
        $extended = $queries['due_out_accounts']->update(['valid_until' => $next, 'updated_at' => now()]);
        $activated = $queries['expected_accounts']->update(['actual_from' => $bd, 'updated_at' => now()]);

        return ['extended' => $extended, 'activated' => $activated];
    }

    private function roomCharges(Property $property, string $bd, ?int $userId): array
    {
        $count = 0;
        $total = 0.0;
        $nights = ReservationNight::query()->where('property_id', $property->id)->where('stay_date', $bd)->where('status', 'expected')
            ->whereHas('reservation', fn ($q) => $q->where('status', 'in_house'))->with('reservation')->get();
        // Döviz fiyatlı geceler: kuru olmayan döviz varsa hiçbir oda ücreti yazılmadan durulur (kur girilip kapanış yeniden çalıştırılır)
        foreach ($nights->where('currency_code', '!=', $property->base_currency)->pluck('currency_code')->unique() as $currency) {
            try {
                $this->nightRate($property, new ReservationNight(['currency_code' => $currency]), $bd);
            } catch (PostingException $e) {
                throw new NightAuditException($e->getMessage());
            }
        }

        // Paket harcama hakkı: önceki gecelerin kullanılmayan hakkı kapatılır (forfeit / credit) — AllowanceService
        app(AllowanceService::class)->settle($bd, null, $property->id, $userId);

        foreach ($nights as $night) {
            if ($night->is_complimentary || $night->is_house_use) {
                $night->update(['status' => 'posted']);

                continue;
            }
            $posting = $this->postNight($property, $night, $userId);
            $count++;
            $fxRate = $posting ? ($posting->foreign_currency ? (float) $posting->exchange_rate : null)
                : ($night->currency_code && $night->currency_code !== $property->base_currency ? (float) $night->exchange_rate : null);   // 0 oda satırı yazılmadı
            $total += $fxRate ? round((float) $night->amount * $fxRate, 2) : (float) $night->amount;
        }

        // Fixed Charges: o geceye düşen sabit ücretler (otopark, ek yatak …)
        return ['room_charges_posted' => $count, 'amount_posted' => round($total, 2)] + app(FixedChargeService::class)->postForDate($property->id, $bd, $userId)
            // SORU-11b: ücretli ikram ve transferler (hizmet günü gelmiş, yazılmamış)
            + app(ReservationOptionsService::class)->postServicesForDate($property->id, $bd, $userId);
    }

    /**
     * Bir gecenin oda ve pansiyon ücretini yazar (gece kapanışı; SORU-19 / 4 ön faturada aynı hesap, kaynak `advance_bill`).
     * Yönlendirme ve HATA-93 oranlaması gecenin tarihine göre. Gece "posted" olur.
     */
    public function postNight(Property $property, ReservationNight $night, ?int $userId, string $source = 'night_audit', ?string $keyPrefix = null): ?Posting
    {
        $bd = $night->stay_date->toDateString();
        $reservation = $night->reservation;
        $folio = $this->routedFolio($reservation->id, $bd)
            ?? Folio::query()->where('reservation_id', $reservation->id)->where('window', 1)->where('status', 'open')->firstOrFail();
        $rateCode = RateCode::query()->with('package.elements', 'roomTransactionCode')->findOrFail($night->rate_code_id);
        $key = $keyPrefix ?? "audit:{$bd}:{$night->id}";
        $common = ['source' => $source, 'posted_by' => $userId, 'stay_date' => $bd, 'reservation_night_id' => $night->id, 'market_segment_id' => $night->market_segment_id];

        // Multiboard: pansiyon gecenin özelliğidir (Suite8) — gecenin pansiyonu yazılır; gecede yoksa fiyat kodunun pansiyonu
        $package = $night->package_id ? Package::query()->with('elements')->find($night->package_id) : $rateCode->package;
        // HATA-115: paket ritmi (her gece / geliş / çıkış / bir kez), dahil olmayan pansiyon ve ek paketler — PackagePosting
        $packageLines = PackagePosting::lines($night, $reservation, $package);
        $lines = $packageLines['included'];   // anahtar => [element, tutar, anahtar eki, paket id]
        $packagePart = round(array_sum(array_column($lines, 1)), 2);
        $nightAmount = round((float) $night->amount, 2);
        $roomAmount = round($nightAmount - $packagePart, 2);
        if ($roomAmount < 0) {
            // HATA-93: gece fiyatı pansiyon payının altındaysa misafirin borcu gece fiyatını geçmez: oda 0, pansiyon satırları
            // gece fiyatına sığacak oranda küçültülür (kuruş farkı son satıra), toplam = gece fiyatı. Uyarı ve denetim kaydı.
            $ratio = $packagePart > 0 ? $nightAmount / $packagePart : 0.0;
            $done = 0.0;
            $lastId = array_key_last($lines);
            foreach ($lines as $id => [$element, $amount]) {
                $lines[$id][1] = $id === $lastId ? round($nightAmount - $done, 2) : round($amount * $ratio, 2);
                $done = round($done + $lines[$id][1], 2);
            }
            Log::warning('Gece kapanışı: gece fiyatı pansiyon payından düşük, pansiyon oranlandı', ['reservation' => $reservation->id, 'night' => $night->id,
                'amount' => $nightAmount, 'package' => $packagePart, 'ratio' => round($ratio, 6)]);
            Audit::record('reservation', $reservation->id, 'room_charge_clamped', ['room_amount' => $roomAmount, 'package_amount' => $packagePart],
                ['stay_date' => $bd, 'night_amount' => $nightAmount, 'package_amount' => $packagePart, 'ratio' => round($ratio, 6), 'room_amount' => 0.0,
                    'package_lines' => array_map(fn ($l) => $l[1], $lines)],
                'Gece fiyatı pansiyon payından düşük; oda 0, pansiyon gece fiyatına oranlandı', $property->id);
            $roomAmount = 0.0;
        }
        // Döviz fiyatlı gece (Suite8): tutarlar gecenin dövizinde; günün fiyat kodu kuruyla otel para birimine çevrilir, döviz tutarı ve kur kayda yazılır
        $fx = $this->nightRate($property, $night, $bd);
        $convert = fn (float $amount) => $fx ? [round($amount * $fx[1], 2), ['foreign_currency' => $fx[0], 'foreign_amount' => $amount,
            'foreign_unit_price' => $amount, 'exchange_rate' => $fx[1]]] : [$amount, []];
        foreach (array_merge(array_values($lines), array_values($packageLines['extra'])) as [$element, $amount, $suffix, $packageId]) {
            if ($amount <= 0) {
                continue;
            }
            [$baseAmount, $fxAttributes] = $convert($amount);
            $line = $this->postings->charge($folio, TransactionCode::query()->findOrFail($element->transaction_code_id), $baseAmount, 1, null,
                array_merge($common, $fxAttributes, ['package_id' => $packageId, 'idempotency_key' => $key.':'.$suffix]));
            app(AllowanceService::class)->grant($line, $element, $packageId);   // harcama hakkı elemanı
        }
        [$baseAmount, $fxAttributes] = $convert($roomAmount);
        // Düşük 2: tutarı 0 olan oda satırı (0 fiyat, ya da gece fiyatının tamamı pansiyon payı) yazılmaz — Varsayılan (Suite8);
        // Genel Ayarlar → Night Audit → "0 tutarlı oda ücretleri de yazılsın" (post_zero_room_charges) açıksa yazılır. Ön fatura (advance_bill)
        // geri alma / yeniden faturalama turunu oda satırıyla saydığı için o yolda satır her zaman yazılır.
        if (abs($baseAmount) < 0.005 && $source === 'night_audit' && ! GlobalSettings::value($property->id, 'night_audit', 'post_zero_room_charges')) {
            $night->update(['status' => 'posted', 'posted_posting_id' => null] + ($fx ? ['exchange_rate' => $fx[1]] : []));

            return null;
        }
        $posting = $this->postings->charge($folio, $rateCode->roomTransactionCode, $baseAmount, 1, $rateCode->roomTransactionCode->name.' '.CarbonImmutable::parse($bd)->format('d.m.Y'),
            array_merge($common, $fxAttributes, ['idempotency_key' => $key.':room']));
        $night->update(['status' => 'posted', 'posted_posting_id' => $posting->id] + ($fx ? ['exchange_rate' => $fx[1]] : []));

        return $posting;
    }

    /**
     * Döviz fiyatlı gecenin kuru: gecenin dövizi otel para biriminden farklıysa günün (yoksa öncesindeki son) fiyat kodu kuru (Ratecode Rate),
     * o da yoksa folyo kuru. Kur hiç girilmemişse kayıt yazılmaz (Suite8: kur girilmeden döviz fiyatlı oda ücreti yazılmaz).
     *
     * @return array{0: string, 1: float}|null
     */
    private function nightRate(Property $property, ReservationNight $night, string $bd): ?array
    {
        $currency = (string) $night->currency_code;
        if ($currency === '' || $currency === $property->base_currency) {
            return null;
        }
        $rate = app(ExchangeRateService::class)->current((int) $property->id, $currency, $bd);
        $value = (float) ($rate?->ratecode_rate ?: $rate?->posting_rate ?: 0);
        if ($value <= 0) {
            throw new PostingException(__('pms.fx_diff.err_no_rate', ['currency' => $currency]));
        }

        return [$currency, $value];
    }

    /**
     * Oda ve pansiyon ücretinin yönlendirildiği hesap (Routing): rezervasyonun etkin, tarihi uyan, tüm kodları kapsayan
     * (kod / grup boş) "folio" kuralı — ör. grup üyelerinin ücretleri grup ana hesabına. Hesap kapalıysa yönlendirilmez.
     */
    private function routedFolio(int $reservationId, string $bd): ?Folio
    {
        $target = DB::table('pms_routing_rules')->where('source_reservation_id', $reservationId)->where('is_active', true)->where('target_type', 'folio')
            ->whereNull('transaction_code_id')->whereNull('transaction_code_group_id')
            ->where(fn ($q) => $q->whereNull('date_from')->orWhere('date_from', '<=', $bd))->where(fn ($q) => $q->whereNull('date_to')->orWhere('date_to', '>=', $bd))
            ->orderByDesc('id')->value('target_folio_id');

        return $target ? Folio::query()->whereKey($target)->where('status', 'open')->first() : null;
    }

    private function statistics(Property $property, string $bd): array
    {
        DB::table('pms_daily_statistics')->where('property_id', $property->id)->where('business_date', $bd)->delete();
        DB::table('pms_daily_revenue')->where('property_id', $property->id)->where('business_date', $bd)->delete();
        $this->availability->rebuild($property->id, CarbonImmutable::parse($bd), CarbonImmutable::parse($bd));

        $revenue = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.property_id', $property->id)->where('p.business_date', $bd)->where('t.type', 'revenue')
            ->groupBy('p.transaction_code_id', 'p.outlet_id')
            ->selectRaw('p.transaction_code_id, p.outlet_id, COUNT(*) AS c, SUM(p.net_amount) AS net, SUM(p.tax_amount) AS tax, SUM(p.amount) AS gross')->get();
        foreach ($revenue as $row) {
            DB::table('pms_daily_revenue')->insert(['property_id' => $property->id, 'business_date' => $bd, 'transaction_code_id' => $row->transaction_code_id,
                'outlet_id' => $row->outlet_id, 'postings_count' => $row->c, 'net_amount' => $row->net, 'tax_amount' => $row->tax, 'gross_amount' => $row->gross,
                'created_at' => now(), 'updated_at' => now()]);
        }

        $rows = DB::table('pms_inventory_daily as i')->join('pms_room_types as rt', 'rt.id', '=', 'i.room_type_id')
            ->where('i.property_id', $property->id)->where('i.date', $bd)->select('i.*', 'rt.code', 'rt.beds')->get();

        // HATA-131: oda tipi satırının geliri de toplam satırı gibi o günün gelir kayıtlarından — kaydın gecesinin (yoksa rezervasyonun) oda
        // tipine. Oda tipine bağlanamayan kayıtlar (rezervasyonsuz hesap / FA, envanterde olmayan tip) '' anahtarlı oda tipi satırına; böylece
        // oda tipi satırları toplanınca toplam satırını verir.
        $typeIds = $rows->pluck('room_type_id')->map(fn ($id) => (string) $id)->all();
        $byType = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->leftJoin('pms_reservation_nights as n', 'n.id', '=', 'p.reservation_night_id')->leftJoin('pms_reservations as r', 'r.id', '=', 'p.reservation_id')   // nights:all — kaydın bağlı olduğu gece (oda tipi için)
            ->where('p.property_id', $property->id)->where('p.business_date', $bd)->where('t.type', 'revenue')
            ->groupBy(DB::raw('COALESCE(n.room_type_id, r.room_type_id)'), 't.revenue_bucket')
            ->selectRaw('COALESCE(n.room_type_id, r.room_type_id) AS type_id, t.revenue_bucket AS bucket, SUM(p.net_amount) AS net_amount, SUM(p.amount) AS amount')->get()
            ->each(function ($row) use ($typeIds) {
                $row->type_key = in_array((string) $row->type_id, $typeIds, true) ? (string) $row->type_id : '';
            });
        // $type null: otelin bütün kayıtları (toplam satırı); dolu: o oda tipi anahtarının kayıtları
        $bucket = fn (array $buckets, string $col = 'net_amount', ?string $type = null) => $type === null
            ? (float) DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
                ->where('p.property_id', $property->id)->where('p.business_date', $bd)->where('t.type', 'revenue')->whereIn('t.revenue_bucket', $buckets)->sum("p.{$col}")
            : round((float) $byType->where('type_key', $type)->whereIn('bucket', $buckets)->sum($col), 2);
        $all = ['room', 'breakfast', 'lunch', 'dinner', 'allinc_food', 'allinc_beverage', 'food', 'beverage', 'minibar', 'telephone', 'spa', 'laundry', 'other'];
        // HATA-116: günübirlik oda satılan odaya (doluluk) sayılmaz, rooms_day_use'a sayılır; geliri oda gelirindedir (Suite8)
        $sold = fn (?int $typeId, bool $dayUse = false) => ReservationNight::query()->where('property_id', $property->id)->where('stay_date', $bd)->where('status', 'posted')
            ->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))
            ->whereHas('reservation', fn ($q) => $q->whereIn('status', ['in_house', 'checked_out'])->where('is_day_use', $dayUse));

        $insert = function (string $dimension, string $key, $inventory, ?int $typeId) use ($property, $bd, $sold, $bucket, $all) {
            $rev = $typeId === null ? null : ($typeId > 0 ? (string) $typeId : '');   // -1: oda tipine bağlanamayan gelir satırı
            $available = (int) $inventory->sum('physical_rooms');
            $roomsSold = (clone $sold($typeId))->count();
            $roomRevenue = $bucket(['room'], 'net_amount', $rev);
            $total = $bucket($all, 'net_amount', $rev);
            DB::table('pms_daily_statistics')->insert([
                'property_id' => $property->id, 'business_date' => $bd, 'dimension' => $dimension, 'dimension_key' => $key,
                'rooms_available' => $available, 'rooms_ooo' => (int) $inventory->sum('out_of_order'), 'rooms_oos' => (int) $inventory->sum('out_of_service'),
                'rooms_sold' => $roomsSold, 'rooms_comp' => (clone $sold($typeId))->where('is_complimentary', true)->count(),
                'rooms_house_use' => (clone $sold($typeId))->where('is_house_use', true)->count(),
                'rooms_day_use' => $sold($typeId, true)->count(),
                'beds_available' => (int) $inventory->sum(fn ($i) => $i->physical_rooms * $i->beds),
                'adults' => (int) (clone $sold($typeId))->sum('adults'), 'children' => (int) (clone $sold($typeId))->sum('children'),
                'arrivals' => Reservation::query()->where('property_id', $property->id)->where('check_in_business_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                'departures' => Reservation::query()->where('property_id', $property->id)->where('check_out_business_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                'no_shows' => Reservation::query()->where('property_id', $property->id)->where('status', 'no_show')->where('arrival_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                // L2: önceden hep 0 kalan sütunlar
                'walk_ins' => Reservation::query()->where('property_id', $property->id)->where('is_walk_in', true)->where('check_in_business_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                'rooms_day_use' => Reservation::query()->where('property_id', $property->id)->where('is_day_use', true)->where('check_in_business_date', $bd)->when($typeId, fn ($q) => $q->where('room_type_id', $typeId))->count(),
                'cancellations' => DB::table('pms_reservation_status_logs as l')->join('pms_reservations as r', 'r.id', '=', 'l.reservation_id')
                    ->where('r.property_id', $property->id)->where('l.to_status', 'cancelled')->where('l.business_date', $bd)
                    ->when($typeId, fn ($q) => $q->where('r.room_type_id', $typeId))->distinct()->count('l.reservation_id'),
                'rooms_sold_tentative' => (int) $inventory->sum('sold_tentative'),
                'blocks_definite' => (int) $inventory->sum('block_remaining_definite'), 'blocks_tentative' => (int) $inventory->sum('block_remaining_tentative'),
                'room_revenue_gross' => $bucket(['room'], 'amount', $rev), 'total_revenue_gross' => $bucket($all, 'amount', $rev),
                'telephone_revenue' => $bucket(['telephone'], 'net_amount', $rev),
                'allinc_food_revenue' => $bucket(['allinc_food'], 'net_amount', $rev), 'allinc_beverage_revenue' => $bucket(['allinc_beverage'], 'net_amount', $rev),
                'room_revenue' => $roomRevenue,
                'breakfast_revenue' => $bucket(['breakfast'], 'net_amount', $rev), 'lunch_revenue' => $bucket(['lunch'], 'net_amount', $rev),
                'dinner_revenue' => $bucket(['dinner'], 'net_amount', $rev),
                'fnb_revenue' => $bucket(['food', 'beverage'], 'net_amount', $rev), 'minibar_revenue' => $bucket(['minibar'], 'net_amount', $rev),
                'other_revenue' => $bucket(['spa', 'laundry', 'other'], 'net_amount', $rev), 'total_revenue' => $total,
                'occupancy_pct' => $available > 0 ? round($roomsSold / $available * 100, 2) : 0,
                'adr' => $roomsSold > 0 ? round($roomRevenue / $roomsSold, 2) : 0,
                'revpar' => $available > 0 ? round($roomRevenue / $available, 2) : 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };

        $insert('total', '', $rows, null);
        foreach ($rows as $row) {
            $insert('room_type', $row->code, collect([$row]), (int) $row->room_type_id);
        }
        if ($byType->where('type_key', '')->contains(fn ($r) => (float) $r->net_amount != 0.0 || (float) $r->amount != 0.0)) {
            $insert('room_type', '', collect(), -1);   // envanteri / gecesi yok; yalnız gelir
        }

        // Suite8 Statistics by Market / Source / Rate Code / Nationality / Agent / Company (docs/03)
        $dimensions = app(DimensionStatistics::class)->write((int) $property->id, $bd);

        // Defter bakiyeleri (Suite8 Trial Balance): misafir, depozito ve cari (A/R) — Geliştirici 1
        app(LedgerBalanceService::class)->record((int) $property->id, $bd);

        return ['room_types' => $rows->count(), 'dimensions' => $dimensions];
    }

    /**
     * HATA-128: iş gününü ilerletme tek işlemdedir (dolu odaların kat durumu, kapanan gün "closed", yeni gün "open", otelin tarihi): yarıda
     * kesilirse ya hiçbiri ya hepsi olur. Tekrar çalışırsa (tarih zaten ilerlemişse) ikinci kez ilerletmez.
     */
    private function advance(Property $property, string $bd, int $runId, ?int $userId): array
    {
        $next = CarbonImmutable::parse($bd)->addDay()->toDateString();

        return DB::transaction(function () use ($property, $bd, $next, $runId, $userId) {
            $current = Property::query()->whereKey($property->id)->lockForUpdate()->value('current_business_date');
            if (CarbonImmutable::parse($current)->toDateString() !== $bd) {
                $property->current_business_date = CarbonImmutable::parse($current);

                return ['new_business_date' => $next, 'already_advanced' => true];
            }
            // Fidelio "Room Status after N/A if occupied": dolu odalar (Rocks: Dirty)
            $occupied = 0;
            if ($status = ReservationOptions::roomStatus($property->id, 'status_after_audit_occupied')) {
                $occupied = DB::table('pms_rooms')->where('property_id', $property->id)->where('fo_status', 'occupied')
                    ->update(['hk_status' => $status, 'hk_status_changed_at' => now()]);
            }
            DB::table('pms_business_dates')->updateOrInsert(['property_id' => $property->id, 'business_date' => $bd],
                ['status' => 'closed', 'closed_at' => now(), 'closed_by' => $userId, 'night_audit_run_id' => $runId, 'updated_at' => now()]);
            DB::table('pms_business_dates')->updateOrInsert(['property_id' => $property->id, 'business_date' => $next],
                ['status' => 'open', 'opened_at' => now(), 'updated_at' => now()]);
            $property->update(['current_business_date' => $next]);

            return ['new_business_date' => $next, 'occupied_rooms_status' => $occupied];
        });
    }

    /**
     * HATA-128: iş günü ilerledikten sonraki işler; yarıda kesilirse devralma / yeniden çalıştırma yalnız bu adımı sürdürür (hepsi tekrar
     * çalıştırılabilir: biten arıza bir kez uygulanır, hizmet durumu ve müsaitlik yeniden hesaplanır).
     */
    private function newDay(Property $property, string $bd, ?int $userId): array
    {
        $next = CarbonImmutable::parse($bd)->addDay()->toDateString();
        // Yeni günde başlayan / biten OOO-OOS: odanın hizmet durumu güncellenir (Room Rack, kat hizmetleri — HATA-15)
        $hk = app(HousekeepingService::class);
        $expired = $hk->expireOutages($property->id, $next, $userId, 'night_audit');   // HATA-104: biten OOO / OOS dönüş durumunu uygular
        foreach (DB::table('pms_rooms')->where('property_id', $property->id)->where('is_pseudo', false)->whereNull('deleted_at')->pluck('id') as $roomId) {
            $hk->syncServiceStatus($property->id, (int) $roomId, $userId, 'night_audit');
        }
        // SORU-23: Genel Ayarlar → Housekeeping → "gece kapanışı MUR / DND işaretlerini kaldırır" (varsayılan kapalı, Suite8: işaretler kalır)
        $flagsReset = 0;
        if (GlobalSettings::value($property->id, 'housekeeping', 'night_audit_reset_dnd_mur')) {
            $flags = app(RoomServiceFlagService::class);
            foreach (DB::table('pms_rooms')->where('property_id', $property->id)->whereNotNull('service_flag')->pluck('id') as $roomId) {
                $flagsReset += $flags->clear($property->id, (int) $roomId, 'night_audit', $userId);
            }
        }
        // Fidelio "Availability forecast calculation (days)": müsaitlik penceresi her gün bir gün ileri kayar
        $horizon = CarbonImmutable::parse($next)->addDays(max(1, (int) GlobalSettings::value($property->id, 'night_audit', 'availability_forecast_days')));
        // EKSIK-47: müsaitlik ekranı GET'te hesaplamaz; tüm pencere her gece yeniden kurulur (toplu hesap, birkaç sorgu)
        $this->availability->rebuild($property->id, CarbonImmutable::parse($next), $horizon);

        // Opsiyon tarihi geçen / bırakma gününe gelen blok odaları genel müsaitliğe döner
        return ['outages_expired' => $expired, 'service_flags_reset' => $flagsReset] + app(BlockService::class)->releaseDue($property->id, $next);
    }

    /** @param  array<string, array<string, mixed>>  $snapshots  kapanış sırasında önceden alınmış raporlar (A2) */
    private function reportPack(int $propertyId, string $bd, array $snapshots = []): array
    {
        return [
            'business_date' => $bd,
            'statistics' => DB::table('pms_daily_statistics')->where('property_id', $propertyId)->where('business_date', $bd)->get()->toArray(),
            'revenue' => DB::table('pms_daily_revenue as r')->join('pms_transaction_codes as t', 't.id', '=', 'r.transaction_code_id')
                ->where('r.property_id', $propertyId)->where('r.business_date', $bd)->select('t.code', 't.name', 'r.net_amount', 'r.tax_amount', 'r.gross_amount')->get()->toArray(),
            'ledger' => DB::table('pms_ledger_balances')->where('property_id', $propertyId)->where('business_date', $bd)->get()->toArray(),
            'reports' => $this->savedReports($propertyId, $bd, $snapshots),
            'saved_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * Gece kapanışında saklanan raporlar (Fidelio "end of day reports"): kapanan günün haliyle; sonradan yapılan düzeltmeler bunları değiştirmez.
     * Rapor ekranında "Gece kapanışı arşivi" tarihiyle açılır.
     *
     * @return array<string, array<string, mixed>>
     */
    private function savedReports(int $propertyId, string $bd, array $snapshots = []): array
    {
        $reports = [];
        foreach (ReportCatalog::NIGHT_AUDIT_PACK as $key) {
            $reports[$key] = $snapshots[$key] ?? $this->report($propertyId, $bd, $key);
        }

        return $reports;
    }

    /** Kapanan günün haliyle tek rapor. */
    private function report(int $propertyId, string $bd, string $key): array
    {
        $property = Property::query()->findOrFail($propertyId);
        $property->current_business_date = CarbonImmutable::parse($bd);   // kaydedilmez: raporlar kapanan güne göre
        $day = CarbonImmutable::parse($bd);
        if (in_array($key, ReportCatalog::NIGHT_AUDIT_NEXT_DAY, true)) {
            $day = $day->addDay();   // A5: yarının gelişleri
        }
        $result = app(ReportBuilder::class)->run($key, $property, ['from' => $day, 'to' => $day]);

        return $day->toDateString() === $bd ? $result : $result + ['report_date' => $day->toDateString()];
    }
}
