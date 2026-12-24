<?php

namespace App\Domain\Pos\Simphony;

use App\Domain\Cashiering\Exceptions\NightAuditRunningException;
use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\MigrationSettings;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Support\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Simphony çeklerini IFC8 log klasöründen alır (kaynak "ifc8_log"; Fidelio canlıyken Simphony'ye dokunmadan). docs/04-simphony.md §4.7.
 *
 *  - Klasördeki kalıba uyan dosyalar (M87POS_SPH_IFC1_12.01.RTF …) her çalışmada kaldığı bayttan okunur (yarım satır bir sonraki tura kalır).
 *  - PostRequest, aynı kasa (WSNum) ve sıra (PostNum) için gelen PostAnswer ile eşleşir: OK → kabul, NG → ret (Fidelio'nun nedeni).
 *    Cevabı henüz gelmemiş istek bir sonraki tura saklanır. GuestCheckdetail (fiş) çeke eklenir.
 *  - Her istek bir kez kaydedilir (idempotency: çek tarihi/saati + kasa + sıra + çek no + ödeme tipi + tutar + log zamanı) — pms_pos_postings, kaynak "ifc8".
 *  - "Folyoya da yaz" açıksa kabul edilen oda hesabı (601) kayıtları misafirin folyosuna Simphony doğrudan bağlantısındaki kurallarla yazılır.
 *    Paralel dönemde yazılmaz (not_posted:parallel; asıl folyo eski PMS'te); geçiş tamamlanınca yeni çekler kendiliğinden yazılır.
 *  - Folyoya yazılacak çek satırı "bekliyor" (not_posted:pending) ve isteğiyle birlikte yazılır; folyo kaydıyla aynı işlemde temizlenir
 *    (denetim 7). Yazma yarıda kalırsa (veritabanı hatası, süreç düştü) satır bekleyen kalır ve sonraki okumada yeniden yazılır; aynı log
 *    yeniden okunduğunda "çift" sayılıp sessizce atlanmaz. Folyo satırlarının idempotency anahtarı iki kez yazmayı engeller.
 *  - Gece kapanışı sırasında folyoya yazılamayan çek (not_posted:night_audit_running, HATA-106) de saklanır; kapanış bitince
 *    sonraki okumada kendiliğinden yeniden yazılır (Suite8 IFC: NE'den sonra bekleyen kayıtlar gönderilir).
 */
class Ifc8LogImporter
{
    public const STATE = 'simphony.ifc8.state';

    /** Gece kapanışı sürerken folyoya yazılamadı (MessageHandler::postFromLog notu; 30 karaktere sığar). */
    public const AUDIT_HELD = 'not_posted:'.NightAuditRunningException::CODE;

    /** Folyoya yazılacak, henüz yazılmadı (denetim 7): yazma folyo kaydıyla aynı işlemde temizler; kalırsa yeniden denenir. */
    public const PENDING = 'not_posted:pending';

    /**
     * Paralel dönem (Geçiş Merkezi aktarım / paralel kipi): "Folyoya yaz" açık olsa da RS PMS folyosuna yazılmaz; asıl folyo eski PMS'te,
     * bakiye oradan aktarılır (docs/04 §4.7). Neden yeniden denenmez: geçişten sonra da bu çekler toplu yazılmaz.
     */
    public const PARALLEL = 'not_posted:parallel';

    /** Bu çalışmada folyoya yazılan çek */
    public int $posted = 0;

    public function __construct(private readonly Ifc8LogReader $reader, private readonly MessageHandler $handler) {}

    /** @return array{files: int, accepted: int, rejected: int, receipts: int, posted: int} */
    public function run(object $interface): array
    {
        $stats = ['files' => 0, 'accepted' => 0, 'rejected' => 0, 'receipts' => 0, 'posted' => 0];
        $this->posted = 0;
        $dir = rtrim((string) $interface->log_path, '/\\');
        if ($dir === '' || ! is_dir($dir)) {
            throw new \RuntimeException(__('pms.simphony.err_folder', ['path' => $interface->log_path]));
        }
        $state = json_decode((string) DB::table('pms_settings')->where('property_id', $interface->property_id)->where('key', self::STATE)->value('value'), true) ?: [];
        $offsets = $state['offsets'] ?? [];
        $pending = $state['pending'] ?? [];
        $recent = $state['recent'] ?? [];   // çek no → bu okumalarda yeni kaydedilen istek (fiş ona eklenir)
        $this->retryUnposted($interface);
        $files = glob($dir.'/'.($interface->log_pattern ?: 'M87POS_SPH_IFC*.RTF')) ?: [];
        usort($files, fn ($a, $b) => filemtime($a) <=> filemtime($b));
        $offsets = array_intersect_key($offsets, array_flip(array_map('basename', $files)));   // silinen dosyalar unutulur
        foreach ($files as $file) {
            $name = basename($file);
            $size = filesize($file);
            $h = fopen($file, 'rb');
            $head = md5((string) fread($h, 4096));
            [$from, $prevHead] = [(int) ($offsets[$name][0] ?? 0), $offsets[$name][1] ?? $head];
            if ($size < $from || $prevHead !== $head) {
                $from = 0;   // dosya yeniden başlamış (çift kayıt idempotency ile engellenir)
            }
            if ($size <= $from) {
                fclose($h);

                continue;
            }
            fseek($h, $from);
            $chunk = (string) fread($h, $size - $from);
            fclose($h);
            // IFC8 her yazışta son satırın biçim kodlarını ve kapanış "\par }" satırını yeniden yazar: son log satırı bir sonraki tura kalır.
            // Günü bitmiş dosyaya (yenisi açılmış, 10 dakikadır yazılmıyor) artık satır gelmez: sonuna kadar okunur, günün son çeki kaybolmaz.
            if ($file === end($files) || time() - filemtime($file) < 600) {
                $end = strrpos($chunk, "\n\\par [");
                if ($end === false) {
                    continue;
                }
                $chunk = substr($chunk, 0, $end + 1);
            }
            $offsets[$name] = [$from + strlen($chunk), $head];
            $stats['files']++;
            foreach ($this->reader->parse($chunk) as $e) {
                $a = $e['attrs'];
                $key = ltrim($a['WSNum'] ?? '', '0').'|'.trim($a['PostNum'] ?? '');
                if ($e['type'] === 'PostRequest') {
                    $pending[$key] = $a + ['_stamp' => $e['stamp']];
                } elseif ($e['type'] === 'PostAnswer' && isset($pending[$key])) {
                    $check = (string) ($pending[$key]['CheckNum'] ?? '');
                    [$r, $id] = $this->record($interface, $pending[$key], $a);
                    unset($pending[$key]);
                    $stats[$r] = ($stats[$r] ?? 0) + 1;
                    if ($id && $r !== 'duplicate') {
                        unset($recent[$check]);
                        $recent[$check] = $id;
                    }
                } elseif ($e['type'] === 'GuestCheckdetail' && isset($recent[$a['CheckNum'] ?? ''])) {
                    $stats['receipts'] += DB::table('pms_pos_postings')->where('id', $recent[$a['CheckNum']])
                        ->update(['receipt_text' => Ifc8LogReader::receipt((string) ($a['ClearText'] ?? ''))]);
                    unset($recent[$a['CheckNum']]);
                }
            }
        }
        $pending = array_slice($pending, -200, null, true);   // cevapsız kalan eski istekler birikmesin
        $recent = array_slice($recent, -200, null, true);
        DB::table('pms_settings')->updateOrInsert(['property_id' => $interface->property_id, 'key' => self::STATE],
            ['value' => json_encode(['offsets' => $offsets, 'pending' => $pending, 'recent' => $recent]), 'updated_at' => now(), 'created_at' => now()]);
        // Bağlantısı düşmüş paylaşımın yerinde boş klasör kalır: "okundu, çek yok" değil, uyarı görünsün
        DB::table('pms_pos_interfaces')->where('id', $interface->id)->update(['log_last_read_at' => now(), 'last_heartbeat_at' => now(),
            'log_error' => $files === [] ? Str::limit(__('pms.simphony.err_no_files', ['path' => $dir]), 250, '') : null]);
        Heartbeat::beat('simphony', 0);
        $stats['posted'] = $this->posted;
        unset($stats['duplicate']);

        return $stats;
    }

    /**
     * Fidelio'nun cevapladığı tek istek → pms_pos_postings. IFC8 logu ve aktarıcı (RelayImporter, kendi $key'i ile) aynı yolu kullanır.
     *
     * @param  array<string, mixed>  $req
     * @param  array<string, string>  $answer
     * @param  string  $at  isteğin saati (Y-m-d H:i:s; log satırının ya da aktarıcının saati)
     * @return array{0: string, 1: ?int} durum (accepted / rejected / duplicate) ve yeni kaydın ya da öteki kaynaktan gelmiş eşinin id'si
     */
    public function record(object $interface, array $req, array $answer, string $source = 'ifc8', ?string $key = null, ?string $at = null): array
    {
        $date = (string) ($req['Date'] ?? '');   // yymmdd
        // Aynı çekte iptal / düzeltme / bölünmüş ödeme ayrı isteklerdir (çek saati aynı kalır): ödeme tipi, tutar ve log zamanı da anahtarda
        $key ??= 'ifc8:'.implode(':', [$date.($req['Time'] ?? ''), ltrim($req['WSNum'] ?? '', '0'), trim($req['PostNum'] ?? ''), $req['CheckNum'] ?? '',
            $req['PaymentMethod'] ?? '', $req['TotalAmount'] ?? '', str_replace(['.', '/', ':'], '', $req['_stamp'] ?? '')]);
        if (DB::table('pms_pos_postings')->where('idempotency_key', $key)->exists()) {
            return ['duplicate', null];
        }
        $ok = ($answer['AnswerStat'] ?? '') === 'OK';
        $at ??= self::stampTime((string) ($req['_stamp'] ?? ''));
        if ($twin = $this->twin($interface, $req, $ok, $source, $key, $at)) {
            return ['duplicate', $twin];
        }
        $amount = fn (string $k) => round(((int) ($req[$k] ?? 0)) / 100, 2);
        $series = function (string $prefix) use ($req, $amount) {
            $out = [];
            foreach ($req as $k => $v) {
                if (preg_match('/^'.$prefix.'(\d+)$/', $k, $m)) {
                    $out[(int) $m[1]] = $amount($k);
                }
            }
            ksort($out);

            return $out;
        };
        $p = Property::query()->findOrFail($interface->property_id);
        $rvc = (int) ($req['SalesOutlet'] ?? 0);
        $outletId = DB::table('pms_outlets')->where('property_id', $p->id)->where('simphony_rvc_number', $rvc)->value('id');
        $room = trim((string) ($req['RoomNum'] ?? ''));
        $answerRoom = trim((string) ($answer['RoomNum'] ?? ''));   // oda dışı ödemede Fidelio'nun sanal hesabı (ör. 9902/POS)
        $row = [
            'property_id' => $p->id, 'interface_id' => $interface->id, 'outlet_id' => $outletId, 'rvc_number' => $rvc, 'check_number' => (string) ($req['CheckNum'] ?? ''),
            'workstation' => ltrim((string) ($req['WSNum'] ?? ''), '0') ?: null, 'employee_number' => $req['UserID'] ?? null, 'covers' => (int) ($req['Covers'] ?? 0),
            'pos_business_date' => strlen($date) === 6 ? (MessageHandler::posDate('20'.$date) ?: null) : null,
            'business_date' => $p->current_business_date->toDateString(), 'room_number' => mb_substr($room !== '' ? $room : ($answerRoom !== '' ? $answerRoom : 'POS'), 0, 10), 'total_amount' => $amount('TotalAmount'),
            'subtotals' => json_encode(['source' => $source, 'at' => $at, 'tender' => (int) ($req['PaymentMethod'] ?? 0), 'sales' => $series('Subtotal'), 'discounts' => $series('Discount'),
                'services' => $series('ServiceCharge') ?: $series('Service'), 'taxes' => $series('Tax'), 'serving_period' => $req['ServingTime'] ?? null,
                'time' => $req['Time'] ?? null, 'guest_name' => $answer['GuestName'] ?? ($req['GuestName'] ?? null), 'fidelio_guest' => $answer['GuestNum'] ?? null]),
            'status' => $ok ? 'accepted' : 'rejected', 'reject_reason' => $ok ? null : Str::limit((string) ($answer['ClearText'] ?? ''), 30, ''),
            'idempotency_key' => $key, 'created_at' => now(),
        ];
        $held = $ok && $interface->log_post_to_folio && MigrationSettings::for((int) $p->id)->holdsInterfaceCharges();
        $toFolio = $ok && $interface->log_post_to_folio && ! $held;
        if ($held) {
            $row['reject_reason'] = self::PARALLEL;
        }
        if ($toFolio) {   // istek satırla birlikte saklanır: yazma yarıda kalırsa retryUnposted yeniden yazar
            $row['reject_reason'] = self::PENDING;
            $row['subtotals'] = json_encode(json_decode($row['subtotals'], true) + ['ifc8_retry' => ['req' => $req, 'answer' => $answer]]);
        }
        try {
            $id = DB::table('pms_pos_postings')->insertGetId($row);
        } catch (UniqueConstraintViolationException) {
            return ['duplicate', null];   // aynı anda iki okuma (HATA-10): ilk kayıt geçerli
        }
        if ($toFolio) {
            $this->post((int) $p->id, $id, $req, $answer, $key);
        }

        return [$ok ? 'accepted' : 'rejected', $id];
    }

    /** Log saatindeki yıl yok ("AA.GG/SS:DD:SS"): bugüne göre en yakın geçmiş yıl. */
    public static function stampTime(string $stamp): ?string
    {
        if (! preg_match('#^(\d\d)\.?(\d\d)/?(\d\d):?(\d\d):?(\d\d)$#', $stamp, $m) || ! checkdate((int) $m[1], (int) $m[2], 2024)) {
            return null;
        }
        $year = (int) now()->year;
        $at = CarbonImmutable::parse("{$year}-{$m[1]}-{$m[2]} {$m[3]}:{$m[4]}:{$m[5]}");

        return ($at->gt(now()->addDays(2)) ? $at->subYearNoOverflow() : $at)->toDateTimeString();
    }

    /** Aynı istek öteki kaynaktan (IFC8 logu ↔ aktarıcı) gelmişse saatleri en çok bu kadar ayrılır (iki bilgisayarın saati). */
    private const TWIN_SECONDS = 600;

    /**
     * Kaynak değişince (aktarıcı ↔ log klasörü) aynı istek iki yoldan da okunur ve iki kaynağın anahtarı farklıdır. Öteki kaynaktan gelmiş,
     * aynı çek + kasa + ödeme tipi + tutar + sonuç ve yakın saatli kayıt bu isteğin eşidir: işaretlenir, ikinci kez yazılmaz. Eşleme bire
     * birdir: aynı çekte +180, −180, yine +180 iki kaynakta da üç istektir.
     *
     * @param  array<string, mixed>  $req
     */
    private function twin(object $interface, array $req, bool $ok, string $source, string $key, ?string $at): ?int
    {
        if ($at === null) {
            return null;
        }
        $rows = DB::table('pms_pos_postings')->where('interface_id', $interface->id)->where('rvc_number', (int) ($req['SalesOutlet'] ?? 0))
            ->where('check_number', (string) ($req['CheckNum'] ?? ''))->where('total_amount', round(((int) ($req['TotalAmount'] ?? 0)) / 100, 2))
            ->where('status', $ok ? 'accepted' : 'rejected')->where(fn ($q) => $q->where('idempotency_key', 'like', 'ifc8:%')->orWhere('idempotency_key', 'like', 'relay:%'))
            ->where('idempotency_key', 'not like', $source.':%')->orderBy('id')->get(['id', 'workstation', 'subtotals', 'idempotency_key', 'reject_reason']);
        $best = null;
        foreach ($rows as $row) {
            $sub = json_decode((string) $row->subtotals, true) ?: [];
            if (($sub['twin'] ?? null) === $key) {
                return (int) $row->id;   // aynı dosya yeniden okunuyor
            }
            $seen = $sub['at'] ?? self::stampTime(preg_replace('/^.*:(\d{4})(\d{6})$/', '$1$2', (string) $row->idempotency_key));   // eski kayıt: saat anahtarda
            if (isset($sub['twin']) || ! $seen || (string) $row->workstation !== ltrim((string) ($req['WSNum'] ?? ''), '0')
                || (int) ($sub['tender'] ?? 0) !== (int) ($req['PaymentMethod'] ?? 0) || $row->reject_reason === RelayImporter::NO_ANSWER) {
                continue;
            }
            $gap = abs(CarbonImmutable::parse($seen)->diffInSeconds(CarbonImmutable::parse($at)));
            if ($gap <= self::TWIN_SECONDS && ($best === null || $gap < $best[0])) {
                $best = [$gap, (int) $row->id];
            }
        }
        if ($best) {
            DB::table('pms_pos_postings')->where('id', $best[1])->update(['subtotals->twin' => $key]);
        }

        return $best[1] ?? null;
    }

    /**
     * Folyoya yazılamamış çekler: bekleyen (PENDING: yazma yarıda kaldı) ve gece kapanışında tutulan (AUDIT_HELD). Saklanan istekle yeniden
     * yazılır; idempotency anahtarı aynı olduğundan iki kez yazılmaz, kapanış hâlâ sürüyorsa beklenir. Neden yazma başarılı olana dek silinmez.
     */
    public function retryUnposted(object $interface): void
    {
        if (! $interface->log_post_to_folio) {
            return;
        }
        if (MigrationSettings::for((int) $interface->property_id)->holdsInterfaceCharges()) {
            // Paralel dönemde bekleyen kalmış çek (eski sürüm ya da kip sonradan değişti) paralelin çekidir: geçişte toplu yazılmasın
            DB::table('pms_pos_postings')->where('interface_id', $interface->id)->where('status', 'accepted')->whereIn('reject_reason', [self::AUDIT_HELD, self::PENDING])
                ->update(['reject_reason' => self::PARALLEL]);

            return;
        }
        $rows = DB::table('pms_pos_postings')->where('interface_id', $interface->id)->where('status', 'accepted')->whereIn('reject_reason', [self::AUDIT_HELD, self::PENDING])
            ->orderBy('id')->limit(200)->get(['id', 'property_id', 'subtotals', 'idempotency_key']);
        // HATA-128: yalnız otelin şimdiki iş gününü kapatan kapanış bekletir (folyo kapısıyla aynı kural); iş günü ilerledikten sonra kesilen
        // ya da takılı (stale_allows_postings açık) kapanış bekleyen çekleri sonsuza dek tutmaz
        $bd = DB::table('pms_properties')->where('id', $interface->property_id)->value('current_business_date');
        if ($rows->isEmpty() || ($bd && NightAuditGate::blocksPostings((int) $interface->property_id, CarbonImmutable::parse($bd)->toDateString()))) {
            return;
        }
        foreach ($rows as $row) {
            $retry = json_decode((string) $row->subtotals, true)['ifc8_retry'] ?? null;
            if (! is_array($retry)) {
                continue;   // bu sürümden önceki kayıt: istek saklanmamış
            }
            $this->post((int) $row->property_id, (int) $row->id, $retry['req'] ?? [], $retry['answer'] ?? [], (string) $row->idempotency_key);
        }
    }

    /**
     * Folyoya yazar. Başarıda neden folyo kaydıyla aynı işlemde silinir (MessageHandler::postFromLog), kural gereği yazılamazsa nedeni
     * yazılır. Beklenmeyen hata okumayı durdurmaz: raporlanır, satır bekleyen kalır ve sonraki okumada yeniden denenir.
     *
     * @param  array<string, mixed>  $req
     * @param  array<string, string>  $answer
     */
    private function post(int $propertyId, int $id, array $req, array $answer, string $key): void
    {
        try {
            if ($this->handler->postFromLog($propertyId, $id, self::chargeRequest($req, $answer), $key)) {
                $this->posted++;
            }
        } catch (\Throwable $e) {
            report($e);   // neden (PENDING / AUDIT_HELD) yerinde kalır: sonraki okumada yeniden denenir
        }
    }

    /**
     * Logdaki PostRequest'i (ve Fidelio'nun cevabını) doğrudan bağlantıdaki istek biçimine çevirir — folyoya yazma ve tekrar oynatma (pms:simphony-replay) için.
     *
     * @param  array<string, mixed>  $req
     * @param  array<string, string>  $answer
     */
    public static function chargeRequest(array $req, array $answer = []): ChargeRequest
    {
        $amount = fn (string $k) => round(((int) ($req[$k] ?? 0)) / 100, 2);
        $series = function (string $prefix) use ($req, $amount) {
            $out = [];
            foreach ($req as $k => $v) {
                if (preg_match('/^'.$prefix.'(\\d+)$/', $k, $m)) {
                    $out[(int) $m[1]] = $amount($k);
                }
            }
            ksort($out);

            return $out;
        };
        $date = (string) ($req['Date'] ?? '');
        $room = trim((string) ($req['RoomNum'] ?? ''));
        $r = new ChargeRequest;
        $r->kind = $room !== '' ? 'selected' : 'non_front_office';
        $r->guestInput = $room;
        $r->selectionText = (string) ($answer['GuestName'] ?? ($req['GuestName'] ?? ''));
        $r->tender = (int) ($req['PaymentMethod'] ?? 0);
        $r->amount = $amount('TotalAmount');
        [$r->sales, $r->discounts, $r->services, $r->taxes] = [$series('Subtotal'), $series('Discount'), $series('ServiceCharge') ?: $series('Service'), $series('Tax')];
        [$r->check, $r->employee, $r->period, $r->rvc, $r->guests] = [(string) ($req['CheckNum'] ?? ''), (string) ($req['UserID'] ?? ''), (string) ($req['ServingTime'] ?? ''), (int) ($req['SalesOutlet'] ?? 0), (int) ($req['Covers'] ?? 0)];
        [$r->date, $r->time] = [strlen($date) === 6 ? '20'.$date : '', (string) ($req['Time'] ?? '')];

        return $r;
    }
}
