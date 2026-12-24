<?php

namespace Tests\Feature\Migration;

use App\Domain\Migration\Center\MigrationCenter;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\Migration\Center\ReconciliationService;
use App\Domain\Migration\LegacyCodeBackfill;
use App\Domain\Migration\LegacyFolio;
use App\Domain\Migration\LegacyMissingCodes;
use App\Domain\Migration\LegacyRawRecords;
use App\Domain\Migration\Sync\FidelioBalancesGate;
use App\Domain\Migration\Sync\FidelioCompletion;
use App\Domain\Migration\Sync\FidelioFolioArchive;
use App\Domain\Migration\Sync\FidelioSource;
use App\Domain\Migration\Sync\FidelioSyncService;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Domain\DomainTestCase;

/**
 * 2. yayın geçiş provası, docs/28 §28.7–28.8 sırasıyla, ekrandaki düğmeler ve zamanlayıcının dakikalık komutlarıyla (pms:fidelio-sync,
 * -complete, -folio, -code-backfill, pms:migration-live): profiller → tamamlama → eksik kodlar → rezervasyonlar → folyo arşivi → canlı
 * eşitleme → paralel dönem → geçiş gecesi. Sahte kaynak (FakeFidelioSource) gerçekçi karışım verir: çok odalı, paylaşımlı, bloklu,
 * dövizli (EUR / EUP / USD), iptal / no-show / çıkmış, içeride, geç konaklama, eksik oda tipi / fiyat / kaynak / kanal / VIP kodu. Yol
 * üstünde: Oracle kopması, parti sürerken Fidelio'da yeni kayıt ve RS PMS'te elle değişiklik, güncelleme (bakım modu, parti yarıda
 * öldü). Her aşamada toplamlar kaynakla karşılaştırılır; ekran metinleri (kart durumu, düğme, sıra) denetlenir.
 *
 * Ölçek: varsayılan küçük (CI). Otel ölçeği: PMS_PROVA_PROFILES=20000 PMS_PROVA_RESERVATIONS=3000 (yerel, tek koşu).
 * PMS_PROVA_DUMP=klasör: her denetim noktasında ekran metni oraya yazılır (elle okumak için). PMS_PROVA_TRACE=dosya: komut süreleri ve pahalı sorgular.
 */
class MigrationRehearsalScaleTest extends DomainTestCase
{
    private FakeFidelioSource $source;

    private User $user;

    private string $bd;

    private int $profiles;

    private int $reservations;

    /** Bakım modu (güncelleme): zamanlayıcı komut çalıştırmaz */
    private bool $down = false;

    /** @var list<string> */
    private array $log = [];

    /** @var list<array<string, mixed>> */
    private array $profileRows = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->profiles = (int) (getenv('PMS_PROVA_PROFILES') ?: 600);
        $this->reservations = (int) (getenv('PMS_PROVA_RESERVATIONS') ?: 160);
        $this->bd = substr((string) DB::table('pms_properties')->where('id', $this->property)->value('current_business_date'), 0, 10);
        $this->user = User::create(['username' => 'ADMIN', 'name' => 'Admin', 'email' => 'admin@rocks.test', 'password' => 'gizli-sifre', 'is_active' => true]);
        DB::table('pms_user_properties')->insert(['user_id' => $this->user->id, 'property_id' => $this->property, 'role_id' => DB::table('pms_roles')->where('code', 'admin')->value('id')]);
        mt_srand(28);
        $this->profileRows = $this->makeProfiles();
        $this->source = new FakeFidelioSource($this->profileRows);
        [$this->source->reservations, $this->source->postings, $this->source->revenue, $this->source->statStays] = $this->makeReservations();
        $this->app->instance(FidelioSource::class, $this->source);
    }

    /** @var array<string, array{0: int, 1: float}> PMS_PROVA_TRACE: komutun sorguları (kalıp → adet, ms) */
    private array $sql = [];

    private bool $listening = false;

    private function d(int $days): string
    {
        return date('Y-m-d', strtotime($this->bd." {$days} day"));
    }

    /** @return list<array<string, mixed>> */
    private function makeProfiles(): array
    {
        $first = ['AYSE', 'ALI', 'JOHN', 'HANS', 'ÇAĞLA', 'EMRE', 'IVAN', 'LUCA', 'DENİZ', 'ŞULE', 'ÖMER', 'ANNA'];
        $last = ['KAYA', 'DEMIR', 'SMITH', 'MULLER', 'ÖZTÜRK', 'YILMAZ', 'PETROV', 'ROSSI', 'KARA', 'ŞAHİN', 'GÜNEŞ', 'BROWN'];
        $out = [];
        for ($i = 0; $i < $this->profiles; $i++) {
            $id = 100001 + $i;
            $company = $i % 50 === 49;
            $created = date('Y-m-d H:i:s', strtotime('2012-01-01') + (int) (($i / max(1, $this->profiles)) * (strtotime($this->bd) - strtotime('2012-01-01'))));
            $out[] = ['PROFILE_ID' => (string) $id, 'NAME1' => $company ? 'ACENTE '.$id : $last[$i % 12], 'NAME2' => $company ? null : $first[intdiv($i, 12) % 12],
                'PROFILE_INTERNALCATEGORY' => $company ? '2' : '4', 'NATION' => ['TR', 'DE', 'GB', 'RU'][$i % 4], 'COUNTRY' => ['TR', 'DE', 'GB', 'RU'][$i % 4],
                'ACTIVE_STATUS' => '1', 'CREATIONDATE' => $created, 'EMAIL' => 'p'.$id.'@example.test',
                'VIPCODE' => $i % 97 === 5 ? '16' : ($i % 37 === 3 ? '2' : null)];
        }

        return $out;
    }

    /** @var array<string, string> rezervasyon → türü (beklenen toplamlar ve denetimler için) */
    private array $kind = [];

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>, 3: list<array<string, mixed>>}
     */
    private function makeReservations(): array
    {
        $rooms = DB::table('pms_rooms as r')->join('pms_room_types as t', 't.id', '=', 'r.room_type_id')->where('r.property_id', $this->property)
            ->orderBy('r.id')->get(['r.number', 't.code'])->all();
        $types = ['EMF', 'EMT', 'YMF', 'YMT', 'ESF', 'YSF'];
        $individuals = array_values(array_filter($this->profileRows, fn ($p) => $p['PROFILE_INTERNALCATEGORY'] === '4'));
        $agents = array_values(array_filter($this->profileRows, fn ($p) => $p['PROFILE_INTERNALCATEGORY'] === '2'));
        $nights = $postings = $revenue = $stays = [];
        $roomAt = 0;
        $share = 7000;
        $posting = 1;
        for ($i = 0; $i < $this->reservations; $i++) {
            $id = (string) (500001 + $i);
            $guest = $individuals[mt_rand(0, count($individuals) - 1)]['PROFILE_ID'];
            $k = $i % 20;
            $base = ['ROOMTYPE' => $types[$i % 6], 'NOOFROOMS' => 1, 'RATECODE' => $i % 2 ? '27IND/A' : '27AGY/A', 'MARKETCODE' => $i % 2 ? 'IND' : 'AGI',
                'SOURCECODE' => 'DIR', 'CURRENCY' => 'TRL', 'EXCHANGERATE' => '1', 'RATECODEAMOUNT' => (string) (3000 + 100 * ($i % 15)), 'CALCULATEDSTATUS' => 0,
                'RESERVATIONSTATUS' => 1, 'AGENTNAME_ID' => $i % 2 || ! $agents ? null : $agents[$i % count($agents)]['PROFILE_ID']];
            $from = mt_rand(1, 300);
            $len = mt_rand(1, 8);
            $kind = 'future';
            $perNight = [];
            if ($k <= 1) {
                [$kind, $from, $base['CALCULATEDSTATUS']] = ['past', -mt_rand(10, 400), 6];
            } elseif ($k === 2) {
                [$kind, $base['CALCULATEDSTATUS'], $base['RESERVATIONSTATUS']] = ['cancelled', 12, 3];
            } elseif ($k === 3) {
                [$kind, $from, $len, $base['CALCULATEDSTATUS']] = ['no_show', -mt_rand(2, 60), 2, 13];
            } elseif (($k === 4 || $k === 15) && $roomAt < count($rooms) - 20) {   // 20 oda boş kalır (paralel dönemde giriş)
                $room = $rooms[$roomAt++];
                [$kind, $from, $len, $base['CALCULATEDSTATUS'], $base['ROOMTYPE'], $base['ROOMNUMBER']] = ['in_house', -mt_rand(1, 4), 0, 3, $room->code, (string) $room->number];
                $len = -$from + mt_rand(1, 5);
                if ($k === 15) {   // paylaşımlı oda: ikinci misafir aynı odada, SHARENUMBER gece başına
                    $perNight = array_map(fn ($n) => ['SHARENUMBER' => (string) ($share + $n)], range(0, $len - 1));
                    $share += 100;
                    $kind = 'shared';
                }
                if ($i % 3 === 0) {   // dövizli içeride (EUR)
                    $base = array_merge($base, ['CURRENCY' => 'EUR', 'EXCHANGERATE' => '38.5', 'RATECODE' => '27BOOKING', 'FOREIGNRATECODEAMOUNT' => '110']);
                }
            } elseif ($k === 5) {
                [$kind, $base['NOOFROOMS']] = ['multi', 2 + $i % 2];
            } elseif ($k === 6) {
                $base = array_merge($base, ['CURRENCY' => 'EUR', 'EXCHANGERATE' => '38.5', 'RATECODE' => '27BOOKING', 'MARKETCODE' => 'IND', 'FOREIGNRATECODEAMOUNT' => (string) (90 + $i % 40)]);
            } elseif ($k === 7) {
                $base = array_merge($base, ['CURRENCY' => 'EUP', 'EXCHANGERATE' => '38.75', 'FOREIGNRATECODEAMOUNT' => (string) (150 + $i % 30)]);
            } elseif ($k === 8) {
                $base = array_merge($base, ['CURRENCY' => 'USD', 'EXCHANGERATE' => '34.1', 'RATECODE' => '27BOOKING', 'FOREIGNRATECODEAMOUNT' => (string) (120 + $i % 25)]);
            } elseif ($k === 9) {
                [$kind, $base['RESERVATIONSTATUS']] = ['tentative', 0];
            } elseif ($k === 10) {
                [$kind, $base['GROUPNAME']] = ['block', 'GRUP'.($i % 3)];   // blok / grup üyesi (RESERVATIONINFO GROUPNAME)
            } elseif ($k === 11 && $i % 40 === 11) {
                [$kind, $base['RATECODE'], $base['SOURCECODE'], $base['CURRENCY'], $base['EXCHANGERATE'], $base['FOREIGNRATECODEAMOUNT']] = ['missing_rate', 'DAV CASINO', 'CAS', 'USP', '34.1', '180'];
            } elseif ($k === 12) {
                [$kind, $base['CHANNELCODE']] = ['missing_channel', 'BKG'];
            } elseif ($k === 13 && $i % 60 === 13) {
                [$kind, $base['ROOMTYPE']] = ['missing_type', 'XXX'];
            } elseif ($k === 14) {
                [$kind, $from] = ['arrival', 0];
            } elseif ($k === 16) {   // geç konaklama: profil özetinden sonra çıkmış (bugün)
                [$kind, $from, $len, $base['CALCULATEDSTATUS']] = ['late', -3, 3, 6];
                $stays[] = ['PROFILE_ID' => $guest, 'RESERVATION_ID' => $id, 'ARR' => $this->d(-3), 'DEP' => $this->d(0), 'ROOM' => 9000, 'OTHER' => 450];
            } elseif ($k === 17 && $i % 3 === 0) {
                $base['VIPCODE'] = '16';   // eksik VIP kodu (isteğe bağlı: rezervasyon gelir, VIP boş kalır)
            }
            $this->kind[$id] = $kind;
            $rows = [];
            for ($n = 0; $n < $len; $n++) {
                $rows[] = array_merge(['RESERVATION_ID' => $id, 'DETAIL_ID' => (int) $id * 100 + $n, 'DETAIL_DATE' => $this->d($from + $n), 'ARRIVALDATE' => $this->d($from),
                    'DEPARTUREDATE' => $this->d($from + $len), 'ROOMNUMBER' => '', 'RATEROOMTYPE' => $base['ROOMTYPE'], 'NOOFADULTS' => 2, 'CHILDREN' => 0,
                    'PROFILE_ID' => $guest, 'CHANNELCODE' => ' No Channel Code', 'GUARANTEECODE' => 'Not selected', 'BASECURRENCY' => 'TRL'], $base, $perNight[$n] ?? []);
            }
            array_push($nights, ...$rows);
            if ($kind === 'shared') {   // ikinci misafir: aynı oda ve geceler, ayrı rezervasyon
                $mate = (string) (600001 + $i);
                $this->kind[$mate] = 'shared';
                foreach ($rows as $n => $r) {
                    $nights[] = array_merge($r, ['RESERVATION_ID' => $mate, 'DETAIL_ID' => (int) $mate * 100 + $n, 'RATECODEAMOUNT' => '0', 'FOREIGNRATECODEAMOUNT' => '0',
                        'PROFILE_ID' => $individuals[($i * 7) % count($individuals)]['PROFILE_ID']]);
                }
            }
            if (in_array($kind, ['in_house', 'shared'], true)) {   // açık folyo: oda, bar, ödeme
                foreach ([['100', 1, '4500'], ['210', 1, '320.50'], ['955', 5, '1000']] as $w => [$code, $cdt, $amount]) {
                    $postings[] = ['POSTING_ID' => $posting++, 'POSTING_RES_ID' => $id, 'POSTING_WINDOW_ID' => (int) $id * 10 + ($w === 2 ? 1 : 0), 'POSTING_DC_NUMBER' => $code,
                        'CDT' => $cdt, 'POSTING_SUMUPAMOUNT' => $amount, 'POSTING_LEDGERSTATUS' => 0, 'POSTING_DATE' => $this->d(-1), 'BASECURRENCY' => 'TRL',
                        'POSTING_CURRENCY' => 'TRL', 'ROOMNUMBER' => $base['ROOMNUMBER'] ?? ''];
                }
            }
            if (in_array($kind, ['past', 'late'], true)) {   // folyo arşivi: geçmiş konaklamanın gelir satırı
                $revenue[] = array_merge(array_fill_keys(array_keys(LegacyFolio::REVENUE_COLUMNS), null), ['RESERVATION_ID' => $id, 'FA_ID' => null,
                    'DDATE' => $this->d($from).' 00:00:00', 'DETAIL_ID' => (string) ((int) $id * 100), 'PROFILE_ID' => $guest, 'CURRENCY' => 'TRL', 'GROSSROOM' => '3000']);
            }
        }
        for ($f = 0; $f < max(2, intdiv($this->reservations, 50)); $f++) {   // rezervasyonsuz hesap geliri ve sahipsiz satır
            $revenue[] = array_merge(array_fill_keys(array_keys(LegacyFolio::REVENUE_COLUMNS), null), ['RESERVATION_ID' => null, 'FA_ID' => (string) (800 + $f),
                'DDATE' => $this->d(-20 - $f).' 00:00:00', 'DETAIL_ID' => (string) (90000 + $f), 'CURRENCY' => 'TRL', 'GROSSMISC' => '75']);
        }

        return [$nights, $postings, $revenue, $stays];
    }

    /** Zamanlayıcının bir dakikası (routes/console.php sırasıyla); bakım modunda zamanlayıcı çalışmaz. */
    private function tick(int $minutes = 1): void
    {
        $this->travel($minutes)->minutes();
        if ($this->down) {
            return;
        }
        foreach (['pms:fidelio-sync', 'pms:fidelio-complete', 'pms:fidelio-folio', 'pms:fidelio-code-backfill', 'pms:migration-live'] as $cmd) {
            $t = hrtime(true);
            $this->sql = [];
            if (getenv('PMS_PROVA_TRACE') && ! $this->listening) {   // tek dinleyici (her turda eklenen dinleyici birikir, prova yavaşlar)
                $this->listening = true;
                DB::listen(function ($q) {
                    $k = substr((string) preg_replace(['/\?(, ?\?)+/', '/\d+/'], ['?…', 'N'], $q->sql), 0, 160);
                    $this->sql[$k] = [($this->sql[$k][0] ?? 0) + 1, ($this->sql[$k][1] ?? 0) + $q->time];
                });
            }
            Artisan::call($cmd);
            if ($trace = getenv('PMS_PROVA_TRACE')) {   // komut başına süre ve bellek, dosyaya (ölçek sorunu ararken)
                $sql = $this->sql;
                uasort($sql, fn ($a, $b) => $b[1] <=> $a[1]);
                $top = (hrtime(true) - $t) / 1e6 > 1000 ? implode('', array_map(fn ($k, $v) => '    '.$v[0].'× '.round($v[1]).' ms '.$k."\n", array_keys(array_slice($sql, 0, 6)), array_slice($sql, 0, 6))) : '';
                file_put_contents($trace, now()->format('H:i').' '.$cmd.' '.round((hrtime(true) - $t) / 1e6).' ms '.round(memory_get_usage() / 1048576).' MB'."\n".$top, FILE_APPEND);
            }
            $out = trim(Artisan::output());
            if ($out !== '') {
                $this->log[] = now()->format('H:i').' '.$cmd.': '.$out;
            }
        }
    }

    /** @param \Closure(): bool $done */
    private function until(\Closure $done, string $what, int $max = 3000): int
    {
        for ($i = 0; $i < $max; $i++) {
            if ($done()) {
                return $i;
            }
            $this->tick();
        }
        $this->fail($what.' bitmedi ('.$max." dk)\n".implode("\n", array_slice($this->log, -25))."\n".json_encode($this->cursors()));
    }

    /** @return array<string, array<string, mixed>> */
    private function cursors(): array
    {
        return DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->get()
            ->mapWithKeys(fn ($c) => [$c->entity => ['status' => $c->status, 'phase' => $c->phase, 'processed' => (int) $c->processed, 'created' => (int) $c->created,
                'failed' => (int) $c->failed, 'skipped' => (int) $c->skipped, 'failures' => (int) $c->failures_in_row, 'error' => $c->last_error]])->all();
    }

    private function cursor(string $entity): object
    {
        return DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', $entity)->first();
    }

    /** Aktarım ekranının görünen metni (etiketsiz, tek boşluk); PMS_PROVA_DUMP verilmişse dosyaya da. */
    private function screen(string $label, string $route = 'setup.fidelio-sync'): string
    {
        $html = $this->actingAs($this->user)->get(route($route))->assertOk()->getContent();
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)))));
        if ($dir = getenv('PMS_PROVA_DUMP')) {
            @mkdir($dir, 0777, true);
            file_put_contents($dir.'/'.sprintf('%02d', count(glob($dir.'/*.txt') ?: [])).'-'.$label.'.txt', $text."\n\n--- zamanlayıcı ---\n".implode("\n", array_slice($this->log, -40)));
        }

        return $text;
    }

    private function press(string $route, array $params = [], array $data = []): void
    {
        $r = $this->actingAs($this->user)->from(route('setup.fidelio-sync'))->post(route($route, $params), $data);
        $r->assertRedirect();
        $this->assertNull(session('errors')?->first(), $route.' '.json_encode($params).': '.session('errors')?->first());
    }

    /** Kaynağın aktarılabilir rezervasyonları ve beklenen toplamları (o anki RS PMS kod tablolarına göre). */
    private function expected(): array
    {
        $has = fn (string $table, ?string $code) => $code === null || DB::table($table)->where('property_id', $this->property)->where('code', $code)->exists();
        $out = ['reservations' => 0, 'nights' => 0, 'amount' => [], 'by_status' => []];
        foreach (collect($this->source->reservations)->groupBy('RESERVATION_ID') as $rows) {
            $h = $rows[0];
            $status = match ((int) $h['CALCULATEDSTATUS']) {
                0, 1, 7 => (int) $h['RESERVATIONSTATUS'] === 0 ? 'tentative' : 'confirmed', 2, 3, 4, 8 => 'in_house',
                // iptal yalnız önceden aktarılmışsa işlenir (canlı eşitleme / sonraki parti)
                12 => DB::table('pms_reservations')->where('legacy_system', 'fidelio')->where('legacy_id', (string) $h['RESERVATION_ID'])->exists() ? 'cancelled' : null,
                default => null,
            };
            if ($status === null || ! $has('pms_room_types', $h['ROOMTYPE']) || ! $has('pms_rate_codes', $h['RATECODE'])
                || ! $has('pms_source_codes', $h['SOURCECODE']) || ! $has('pms_market_segments', $h['MARKETCODE'])) {
                continue;
            }
            $rooms = (int) $h['NOOFROOMS'];
            $out['reservations'] += $rooms;
            $out['by_status'][$status] = ($out['by_status'][$status] ?? 0) + $rooms;
            $out['nights'] += $rooms * count($rows);
            $currency = ['TRL' => 'TRY'][$h['CURRENCY']] ?? $h['CURRENCY'];
            foreach ($rows as $r) {
                $amount = $currency === 'TRY' ? (float) $r['RATECODEAMOUNT'] : (float) $r['FOREIGNRATECODEAMOUNT'];
                $out['amount'][$currency] = round(($out['amount'][$currency] ?? 0) + $rooms * $amount, 2);
            }
        }
        ksort($out['amount']);
        ksort($out['by_status']);

        return $out;
    }

    private function actual(): array
    {
        $res = DB::table('pms_reservations')->where('property_id', $this->property)->where('legacy_system', 'fidelio');
        $nights = DB::table('pms_reservation_nights as n')->join('pms_reservations as r', 'r.id', '=', 'n.reservation_id')
            ->where('r.property_id', $this->property)->where('r.legacy_system', 'fidelio');
        $amount = (clone $nights)->selectRaw('n.currency_code AS c, SUM(n.amount) AS a')->groupBy('n.currency_code')->pluck('a', 'c')
            ->map(fn ($v) => round((float) $v, 2))->sortKeys()->all();
        $by = (clone $res)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->map(fn ($v) => (int) $v)->sortKeys()->all();

        return ['reservations' => (clone $res)->count(), 'nights' => (clone $nights)->count(), 'amount' => $amount, 'by_status' => $by];
    }

    public function test_release_two_rehearsal_in_document_order_at_scale(): void
    {
        // §28.7 adım 1–3: güncelleme yapıldı, bağlantı ve para birimleri (sahte kaynak) hazır; kip Veri aktarımı, otomatik açık
        MigrationSettings::for($this->property)->update(['mode' => 'sync'], $this->user->id);
        $this->press('setup.fidelio-sync.master', ['action' => 'auto_on']);
        // Kart ayarları (ekrandaki form, docs/28 yavaş view tablosu: profil aralığı 1 dk): provada ~10 parti olsun diye parti küçük
        $sync = app(FidelioSyncService::class);
        $sync->cursors($this->property);
        $sync->configure($this->property, 'profiles', ['start_batch' => max(50, intdiv($this->profiles, 10)), 'max_batch' => max(50, intdiv($this->profiles, 10)),
            'adaptive' => false, 'every_minutes' => 1], $this->user->id);
        $sync->configure($this->property, 'reservations', ['start_batch' => max(20, intdiv($this->reservations, 8)), 'max_batch' => max(20, intdiv($this->reservations, 8)),
            'adaptive' => false], $this->user->id);
        $this->screen('00-baslangic');

        // ── Adım 2: profiller. Parti ortasında Oracle kopar (bir kez), Fidelio'da yeni profil açılır, RS PMS'te bir profil elle değişir
        $this->press('setup.fidelio-sync.control', ['entity' => 'profiles', 'action' => 'start']);
        $this->tick();
        $this->source->failAfter = 3;   // ORA-03113 partinin ortasında
        $this->tick(5);
        $this->source->failAfter = null;
        $c = $this->cursor('profiles');
        $this->assertSame(1, (int) $c->failures_in_row, 'kopma bir hata sayıldı: '.json_encode($this->cursors()));
        $this->assertSame('active', $c->status, 'tek kopma kartı durdurmaz');
        $text = $this->screen('01-oracle-koptu');
        $this->assertStringContainsString('ORA-03113', $text, 'kartta son hata görünür');

        $this->until(fn () => (int) $this->cursor('profiles')->processed >= intdiv($this->profiles, 3), 'profillerin üçte biri');
        // Güncelleme (§28.8 adım 1) sırasında parti süreci öldü (sunucu yeniden başladı): kilit ve "çalışıyor" kaldı. Duraklat → bakım modu
        // → Sürdür; kilit en geç 30 dk'da düşer, parti "yarım kaldı" sayılır, aktarım kaldığı yerden sürer, kayıp yok
        $processed = (int) $this->cursor('profiles')->processed;
        $dead = Cache::lock(FidelioSyncService::lockKey($this->property), FidelioSyncService::STALE_MINUTES * 60);
        $this->assertTrue($dead->get());
        DB::table('pms_fidelio_sync_cursors')->where('property_id', $this->property)->where('entity', 'profiles')->update(['status' => 'running', 'running_since' => now()]);
        $this->press('setup.fidelio-sync.control', ['entity' => 'profiles', 'action' => 'pause']);
        $this->assertSame('stopped', $this->cursor('profiles')->status);
        $this->assertStringContainsString(__('pms.fidelio_sync.continue'), $this->screen('02-duraklatildi'), 'elle duraklatılan kart Sürdür der');
        $this->down = true;
        $this->tick(10);
        $this->down = false;
        $this->press('setup.fidelio-sync.control', ['entity' => 'profiles', 'action' => 'start']);   // kartta "Sürdür"
        foreach (range(1, 4) as $minute) {
            $this->tick();
        }
        $this->assertStringContainsString(__('pms.fidelio_sync.lock_busy', ['since' => now()->subMinutes(3)->format('H:i'), 'minutes' => intdiv(FidelioSyncService::LOCK_SECONDS, 60)]),
            $this->screen('02b-surdur-kilit-bekliyor'), 'kilit bekleyen kart nedenini söyler');
        $this->until(fn () => (int) $this->cursor('profiles')->processed > $processed, 'ölü partiden sonra aktarım', 40);

        $late = ['PROFILE_ID' => (string) (100001 + $this->profiles), 'NAME1' => 'YENI', 'NAME2' => 'MISAFIR', 'PROFILE_INTERNALCATEGORY' => '4', 'NATION' => 'TR',
            'COUNTRY' => 'TR', 'ACTIVE_STATUS' => '1', 'CREATIONDATE' => $this->d(0).' 01:00:00', 'EMAIL' => 'yeni@example.test', 'VIPCODE' => null];
        $this->profileRows[] = $late;
        $this->source = $this->rebuild($this->profileRows);
        $this->until(fn () => $this->cursor('profiles')->status === 'done', 'profiller');
        $profiles = DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count();
        $this->screen('03-profiller-bitti');

        // Yeni profil (aktarım sürerken açılan) Yenileri al ile gelir; toplam kaynakla aynı
        $this->press('setup.fidelio-sync.control', ['entity' => 'profiles', 'action' => 'catchup']);
        $this->until(fn () => $this->cursor('profiles')->status === 'done', 'profiller: yenileri al');
        $this->assertSame(count($this->profileRows), DB::table('pms_profiles')->where('legacy_system', 'fidelio')->count(), 'profil sayısı kaynakla aynı (önce '.$profiles.')');
        $this->assertSame(0, (int) $this->cursor('profiles')->failed, 'profil hatası yok');

        // ── Adım 3: tamamlama (profiller); profiller bitince rezervasyon aşamasında bekler
        $this->press('setup.fidelio-sync.completion', ['action' => 'start']);
        $this->until(fn () => app(FidelioCompletion::class)->state($this->property)['waiting'], 'tamamlama (profiller)');
        $text = $this->screen('04-tamamlama-bekliyor');
        $this->assertSame('running', app(FidelioCompletion::class)->state($this->property)['status']);
        $this->assertStringContainsString(__('pms.fidelio_completion.waiting_reservations'), $text);

        // ── §28.7 adım 4: eksik kodlar (profil aktarımının gördüğü VIP 16) → Hepsini aç
        $pending = LegacyMissingCodes::pending($this->property)->map(fn ($m) => $m->kind.':'.$m->code)->all();
        $this->assertContains('vip_levels:16', $pending);
        $this->actingAs($this->user)->post(route('setup.migration.missing.open-all'))->assertRedirect();
        $this->until(fn () => LegacyCodeBackfillState::done($this->property), 'eksik kod tamamlaması (profiller)');
        $vip = (int) DB::table('pms_vip_levels')->where('property_id', $this->property)->where('code', '16')->value('id');
        $vipSource = count(array_filter($this->profileRows, fn ($p) => $p['VIPCODE'] === '16'));
        $this->assertSame($vipSource, DB::table('pms_profiles')->where('legacy_system', 'fidelio')->where('vip_level_id', $vip)->count(), 'sonradan açılan VIP önceki profillere yazıldı');

        // ── Adım 4: rezervasyonlar. İlk parti içerideki misafirler; parti sürerken Fidelio'da yeni rezervasyon açılır
        $this->press('setup.fidelio-sync.control', ['entity' => 'reservations', 'action' => 'start']);
        $this->tick();
        $this->assertSame('in_house', $this->cursor('reservations')->phase === 'in_house' ? 'in_house' : $this->firstBatchPhase(), 'önce içerideki misafirler');
        $this->until(fn () => $this->cursor('reservations')->status === 'done', 'rezervasyonlar');
        $text = $this->screen('05-rezervasyonlar-bitti');
        $this->assertSame($this->expected(), $this->actual(), 'eksik kodlar açılmadan: aktarılabilen rezervasyon / gece / tutar kaynakla aynı');

        // §28.7 adım 7–8: hatalar yalnız eksik kod; Hepsini aç → Yeniden başlat; oda tipi elle tanımlanır
        $errors = DB::table('pms_legacy_import_errors')->distinct()->pluck('legacy_id')->map(fn ($v) => (string) $v)->sort()->values()->all();
        $wrong = array_filter($errors, fn ($id) => ! in_array($this->kind[$id] ?? '?', ['missing_rate', 'missing_type'], true));
        $this->assertSame([], array_values($wrong), 'eksik kod dışında hata');
        $failedBefore = (int) $this->cursor('reservations')->failed;
        $this->actingAs($this->user)->post(route('setup.migration.missing.open-all'))->assertRedirect();
        $this->assertTrue(LegacyMissingCodes::pending($this->property)->contains(fn ($m) => $m->kind === 'room_types' && $m->code === 'XXX') || ! in_array('missing_type', $this->kind, true),
            'oda tipi açılmaz: elle tanımlanana dek bekler');
        if (in_array('missing_type', $this->kind, true)) {
            DB::table('pms_room_types')->insert(['property_id' => $this->property, 'code' => 'XXX', 'name' => 'Eksik tip', 'beds' => 2]);
        }
        $createdBefore = (int) DB::table('pms_reservations')->where('legacy_system', 'fidelio')->count();
        $this->press('setup.fidelio-sync.control', ['entity' => 'reservations', 'action' => 'restart']);
        $this->until(fn () => $this->cursor('reservations')->status === 'done', 'rezervasyonlar (yeniden)');
        $this->assertSame($this->expected(), $this->actual(), 'kodlar açıldıktan sonra toplamlar kaynakla aynı');
        $new = DB::table('pms_reservations')->where('legacy_system', 'fidelio')->count() - $createdBefore;
        $this->assertLessThanOrEqual($failedBefore * 3, $new, 'yeniden başlatmada yeni = önceki hatalılar (çok odalı ×3 sınır)');
        $this->assertSame(0, (int) $this->cursor('reservations')->failed, 'hata kalmadı');
        $this->screen('06-rezervasyonlar-yeniden');
        // Kanal kodu elle tanımlanır (Geçiş Merkezi: "Elle tanımlanır"); önceden aktarılmış rezervasyonların boş kanalı ham kayıttan dolar
        $channelRes = collect($this->kind)->filter(fn ($k) => $k === 'missing_channel')->keys()->map(fn ($v) => (string) $v)->all();
        if ($channelRes) {
            $channel = DB::table('pms_channel_codes')->insertGetId(['property_id' => $this->property, 'code' => 'BKG', 'name' => 'Booking.com']);
            $this->actingAs($this->user)->post(route('setup.migration.missing.backfill'))->assertRedirect();
            $this->until(fn () => DB::table('pms_reservations')->whereIn('legacy_id', $channelRes)->whereNull('channel_code_id')->doesntExist(), 'kanal tamamlaması', 60);
            $this->assertSame(DB::table('pms_reservations')->whereIn('legacy_id', $channelRes)->count(),
                DB::table('pms_reservations')->whereIn('legacy_id', $channelRes)->where('channel_code_id', $channel)->count());
        }
        // §28.2 adım 4b: blok üyeleri bloğa bağlanmadan gelir; grup adı ham kayıtta kalır (elle bağlamak için)
        $member = (string) collect($this->kind)->filter(fn ($k) => $k === 'block')->keys()->first();
        $this->assertNull(DB::table('pms_reservations')->where('legacy_id', $member)->value('block_id'), 'Fidelio aktarımı blok açmaz');
        $this->assertNotNull(LegacyRawRecords::get($this->property, 'reservations', $member)['common']['GROUPNAME'] ?? null, 'grup adı ham kayıtta');

        // ── Adım 5: tamamlama kendiliğinden sürer ve biter
        $this->until(fn () => app(FidelioCompletion::class)->state($this->property)['status'] === 'done', 'tamamlama');
        // ── Adım 6: folyo arşivi
        $this->press('setup.fidelio-sync.folio', ['action' => 'start']);
        $this->until(fn () => app(FidelioFolioArchive::class)->state($this->property)['status'] === 'done', 'folyo arşivi');
        $this->assertSame(count($this->source->postings), DB::table(LegacyFolio::POSTINGS)->count(), 'arşivdeki hareket sayısı kaynakla aynı');
        $this->assertSame(count($this->source->revenue), DB::table(LegacyFolio::REVENUE)->count(), 'arşivdeki gelir satırı kaynakla aynı');
        $this->screen('07-arsiv-bitti');

        // ── Paralel dönem (§28.7 adım 11–12): canlı eşitleme Fidelio'daki uzatma, giriş, iptal ve yeni kaydı getirir
        $this->actingAs($this->user)->post(route('setup.migration.mode'), ['mode' => 'parallel', 'pms_source' => 'fidelio_suite8'])->assertRedirect();
        $this->assertSame('parallel', MigrationSettings::for($this->property)->mode());
        $changes = $this->liveChanges();
        $this->until(fn () => DB::table('pms_reservations')->where('legacy_id', $changes['new'])->exists(), 'canlı eşitleme', 30);
        $this->tick(5);
        $failed = DB::table('pms_migration_changes')->where('result', 'failed')->get(['legacy_id', 'field', 'note'])->all();
        $this->assertSame([], $failed, 'eşitleme hatası: '.json_encode($failed));
        $st = fn (string $id) => DB::table('pms_reservations')->where('legacy_id', $id)->first(['status', 'departure_date']);
        $this->assertSame($this->d($changes['extended_to']), substr((string) $st($changes['extended'])->departure_date, 0, 10), 'uzatma');
        $this->assertSame('in_house', $st($changes['checked_in'])->status, 'giriş');
        $this->assertSame('cancelled', $st($changes['cancelled'])->status, 'iptal');
        $this->assertSame($this->expected(), $this->actual(), 'eşitlemeden sonra toplamlar kaynakla aynı');
        $this->screen('08-paralel', 'setup.migration');

        // ── Geçiş gecesi (§28.8 adım 7): 7.1 yenileri al
        $this->press('setup.fidelio-sync.control', ['entity' => 'profiles', 'action' => 'catchup']);
        $this->press('setup.fidelio-sync.control', ['entity' => 'reservations', 'action' => 'catchup']);
        $this->until(fn () => $this->cursor('profiles')->status === 'done' && $this->cursor('reservations')->status === 'done', 'yenileri al');
        $this->assertSame($this->expected(), $this->actual(), 'yenileri aldıktan sonra toplamlar değişmedi');
        // 7.2 Mutabakat: içerideki ve günün hareketleri temiz (temiz değilse 7.3'e geçilmez)
        $rec = app(ReconciliationService::class)->run($this->property, $this->bd);
        $this->assertNull($rec['error'], (string) $rec['error']);
        $diffs = array_values(array_filter($rec['lines'], fn ($l) => $l['kind'] === 'diff' && in_array($l['section'], ['in_house', 'movements'], true)));
        $this->assertSame([], $diffs, json_encode(array_slice($diffs, 0, 5), JSON_UNESCAPED_UNICODE));
        // 7.3 önce kapalı: kontrol listesi işaretlenmeden düğme kapalı ve nedeni yazılı
        $this->assertStringContainsString((string) app(FidelioBalancesGate::class)->message($this->property), $this->screen('09-bakiye-kapali'));
        $center = app(MigrationCenter::class);
        $center->checklist($this->property);
        foreach (['last_audit', 'final_sync'] as $step) {
            $id = (int) DB::table('pms_migration_checklist')->where('property_id', $this->property)->where('step_key', $step)->value('id');
            $this->actingAs($this->user)->post(route('setup.migration.toggle', $id))->assertRedirect();
        }
        $this->press('setup.fidelio-sync.balances');
        $this->until(fn () => ! DB::table('pms_fidelio_sync_requests')->where('property_id', $this->property)->where('kind', 'balances')->whereIn('status', ['queued', 'running'])->exists(), 'açık bakiyeler', 10);
        $b = (array) app(FidelioSyncService::class)->settings($this->property)['balances_result'];
        $this->assertSame([], $b['errors'] ?? [], json_encode($b));
        $this->assertSame(round($this->sourceBalance(), 2), round((float) $b['fidelio_balance'], 2), 'Fidelio bakiyesi kaynakla aynı');
        $this->assertSame(round((float) $b['fidelio_balance'], 2), round((float) $b['imported_balance'], 2), 'aktarılan bakiye = Fidelio bakiyesi');
        $folioBalance = fn () => round((float) DB::table('pms_folios as f')->join('pms_reservations as r', 'r.id', '=', 'f.reservation_id')->where('r.legacy_system', 'fidelio')->sum('f.balance'), 2);
        $this->assertSame(round($this->sourceBalance(), 2), $folioBalance(), 'folyo bakiyeleri toplamı');
        $this->screen('10-bakiye-aktarildi');
        // 7.3 ikinci kez: yazılan 0
        $this->press('setup.fidelio-sync.balances');
        $this->until(fn () => ! DB::table('pms_fidelio_sync_requests')->where('property_id', $this->property)->where('kind', 'balances')->whereIn('status', ['queued', 'running'])->exists(), 'açık bakiyeler (2)', 10);
        $this->assertSame(0, (int) app(FidelioSyncService::class)->settings($this->property)['balances_result']['posted'], 'ikinci bakiye aktarımı yazmadı');
        $this->assertSame(round($this->sourceBalance(), 2), $folioBalance());

        // 7.4 folyo arşivi ve tamamlama son tur: çift kayıt yok
        $counts = fn () => [DB::table(LegacyFolio::POSTINGS)->count(), DB::table(LegacyFolio::REVENUE)->count(), DB::table('pms_legacy_raw_records')->count()];
        $before = $counts();
        $this->press('setup.fidelio-sync.folio', ['action' => 'start']);
        $this->press('setup.fidelio-sync.completion', ['action' => 'start']);
        $this->until(fn () => app(FidelioFolioArchive::class)->state($this->property)['status'] === 'done'
            && app(FidelioCompletion::class)->state($this->property)['status'] === 'done', 'son tur');
        $this->assertSame($before, $counts(), 'son tur çift kayıt yazmadı');
        $this->screen('11-son-tur');

        $this->assertSame([], $this->source->readsInTransaction, 'yazma işlemi içinde Fidelio okuması');
    }

    /** Kaynaktaki içerideki misafirlerin açık bakiyesi: harcama − ödeme, kapanmamış defter (aktarılan rezervasyonlar). */
    private function sourceBalance(): float
    {
        $inRs = array_flip(DB::table('pms_reservations')->where('legacy_system', 'fidelio')->where('status', 'in_house')->pluck('legacy_id')->map(fn ($v) => (string) $v)->all());
        $sum = 0.0;
        foreach ($this->source->postings as $p) {
            if ((int) $p['POSTING_LEDGERSTATUS'] === 0 && isset($inRs[(string) $p['POSTING_RES_ID']])) {
                $sum += ((int) $p['CDT'] === 1 ? 1 : -1) * (float) $p['POSTING_SUMUPAMOUNT'];
            }
        }

        return $sum;
    }

    /**
     * Paralel dönemde Fidelio'da yapılan değişiklikler: içerideki misafir uzatır, bugünkü geliş giriş yapar, gelecek rezervasyon iptal
     * edilir, yeni rezervasyon açılır. Kaynağın rezervasyon listesi ve canlı penceresi birlikte güncellenir.
     *
     * @return array{extended: string, extended_to: int, checked_in: string, cancelled: string, new: string}
     */
    private function liveChanges(): array
    {
        $by = collect($this->source->reservations)->groupBy('RESERVATION_ID');
        $pick = fn (string $kind) => (string) collect($this->kind)->filter(fn ($k, $id) => $k === $kind && $by->has($id)
            && DB::table('pms_reservations')->where('legacy_id', (string) $id)->exists())->keys()->first();
        $extended = $pick('in_house');
        $arrival = $pick('arrival');
        $cancelled = $pick('future');
        $rows = $by[$extended]->all();
        $last = end($rows);
        $to = (int) round((strtotime($last['DEPARTUREDATE']) - strtotime($this->bd)) / 86400) + 1;
        $rows = array_map(fn ($r) => ['DEPARTUREDATE' => $this->d($to)] + $r, $rows);
        $rows[] = array_merge(end($rows), ['DETAIL_ID' => (int) $extended * 100 + 99, 'DETAIL_DATE' => $this->d($to - 1)]);
        // Girişte boş bir oda (tipi farklıysa Fidelio'da oda tipi de değişir: canlı eşitlemenin oda tipi değişimi)
        $used = array_filter(array_column($this->source->reservations, 'ROOMNUMBER'));
        $free = DB::table('pms_rooms as r')->join('pms_room_types as t', 't.id', '=', 'r.room_type_id')->where('r.property_id', $this->property)
            ->whereNull('r.current_reservation_id')->whereNotIn('r.number', $used)->orderByRaw('t.code = ? DESC', [$by[$arrival][0]['ROOMTYPE']])->orderBy('r.id')
            ->first(['r.number', 't.code']);
        $this->assertNotNull($free, 'girişe boş oda');
        $in = array_map(fn ($r) => array_merge($r, ['CALCULATEDSTATUS' => 3, 'ROOMNUMBER' => (string) $free->number, 'ROOMTYPE' => $free->code, 'RATEROOMTYPE' => $free->code]),
            $by[$arrival]->all());
        $off = array_map(fn ($r) => array_merge($r, ['CALCULATEDSTATUS' => 12, 'RESERVATIONSTATUS' => 3]), $by[$cancelled]->all());
        $new = '700001';
        $fresh = array_map(fn ($r) => array_merge($r, ['RESERVATION_ID' => $new, 'DETAIL_ID' => 70000100 + $r['DETAIL_ID'] % 100]), $by[$cancelled]->all());
        $this->kind[$new] = 'future';
        $changed = [$extended => $rows, $arrival => $in, $cancelled => $off];
        $this->source->reservations = array_merge(array_values(array_filter($this->source->reservations, fn ($r) => ! isset($changed[(string) $r['RESERVATION_ID']]))),
            ...array_values($changed), ...[$fresh]);
        $this->source->live = $this->liveWindow(array_merge(...array_values($changed), ...[$fresh]));

        return ['extended' => $extended, 'extended_to' => $to, 'checked_in' => $arrival, 'cancelled' => $cancelled, 'new' => $new];
    }

    /**
     * Gerçek Fidelio'nun canlı penceresi (FidelioSource::live): içerideki misafirler + geliş ya da çıkışı dünden 7 gün sonrasına kadar olanlar
     * + son değişenler ($changed, pencere dışında kalsa da). Değişmemiş satırlar da gelir: canlı eşitleme onları değişiklik saymamalı.
     *
     * @param  list<array<string, mixed>>  $changed
     * @return list<array<string, mixed>>
     */
    private function liveWindow(array $changed = []): array
    {
        [$from, $to] = [$this->d(-1), $this->d(7)];
        $in = fn ($d) => $d !== null && substr((string) $d, 0, 10) >= $from && substr((string) $d, 0, 10) <= $to;
        $ids = collect($this->source->reservations)->filter(fn ($r) => (int) $r['CALCULATEDSTATUS'] === 3 || $in($r['ARRIVALDATE'] ?? null) || $in($r['DEPARTUREDATE'] ?? null))
            ->pluck('RESERVATION_ID')->map(fn ($v) => (string) $v)->flip();
        $changedIds = collect($changed)->pluck('RESERVATION_ID')->map(fn ($v) => (string) $v)->flip();

        return array_merge(array_values(array_filter($this->source->reservations, fn ($r) => isset($ids[(string) $r['RESERVATION_ID']]) && ! isset($changedIds[(string) $r['RESERVATION_ID']]))),
            $changed);
    }

    /** Kaynağı yeni profil listesiyle kurar; rezervasyon / hareket / gelir aynı kalır. */
    private function rebuild(array $profiles): FakeFidelioSource
    {
        $s = new FakeFidelioSource($profiles);
        foreach (['reservations', 'postings', 'revenue', 'statStays'] as $p) {
            $s->{$p} = $this->source->{$p};
        }
        $this->app->instance(FidelioSource::class, $s);

        return $s;
    }

    private function firstBatchPhase(): string
    {
        return (string) DB::table('pms_fidelio_sync_batches')->where('property_id', $this->property)->where('entity', 'reservations')->orderBy('id')->value('phase');
    }
}

/** Eksik kod tamamlaması bitti mi (LegacyCodeBackfill durumu): sırada iş yok. */
final class LegacyCodeBackfillState
{
    public static function done(int $propertyId): bool
    {
        $s = LegacyCodeBackfill::state($propertyId);

        return ($s['status'] ?? null) === 'done' || ($s['status'] ?? 'idle') === 'idle';
    }
}
