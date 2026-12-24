<?php

namespace App\Domain\Pos\Simphony;

use App\Domain\Pos\Simphony\Relay\RelayFiles;
use App\Support\GlobalSettings;
use App\Support\Heartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Aktarıcının kopyasını (journal-*.jsonl) pms_pos_postings'e işler (kaynak "relay"; docs/04 §4.8). Aktarımdan bağımsızdır: hata verir ya da
 * hiç çalışmazsa kasa etkilenmez, dosya bekler, sonraki çalışmada kaldığı yerden sürer.
 *
 *  - İstek (IFC_CHG_PST) aynı kasa ve sıra numaralı cevapla eşleşir; kabul / ret Fidelio'nun cevabıdır. Misafir arama istekleri yazılmaz.
 *  - R bayraklı tekrar: ilk istek cevaplanmışsa yazılmaz; cevaplanmamışsa (bağlantı koptu) gelen cevap ilk isteğe aittir.
 *  - 10 dakika cevap gelmeyen istek "ret, no_answer" olarak görünür (Fidelio'da elle bakılır).
 *  - Kayıt, folyo ve paralel dönem kuralları IFC8 log okumayla ortaktır (Ifc8LogImporter::record).
 */
class RelayImporter
{
    use DetectsConcurrencyErrors;

    public const STATE = 'simphony.relay.state';

    public const NO_ANSWER = 'no_answer';

    private const ANSWER_SECONDS = 600;

    /** Veritabanı ayaktayken aynı satır bu kadar denemede işlenemezse atlanır ve sayılır: tek bozuk satır kuyruğu durdurmaz. */
    private const TRIES = 3;

    public function __construct(private readonly Ifc8LogImporter $postings) {}

    public static function files(): RelayFiles
    {
        return new RelayFiles((string) config('services.simphony_relay.dir'));
    }

    /** @return array{accepted: int, rejected: int, receipts: int, posted: int, failed: int} */
    public function run(object $interface): array
    {
        $stats = ['accepted' => 0, 'rejected' => 0, 'duplicate' => 0, 'receipts' => 0, 'posted' => 0, 'failed' => 0];
        $this->postings->posted = 0;
        $this->postings->retryUnposted($interface);
        $state = self::state((int) $interface->property_id);
        $files = self::files()->journals();
        $state['offsets'] = array_intersect_key($state['offsets'], array_flip(array_map('basename', $files)));
        foreach ($files as $file) {
            $name = basename($file);
            $h = fopen($file, 'rb');
            $offset = (int) ($state['offsets'][$name] ?? 0);
            if ($offset > filesize($file)) {
                $offset = 0;
            }
            fseek($h, $offset);
            while (($line = fgets($h)) !== false && str_ends_with($line, "\n")) {   // yarım satır sonraki tura
                try {
                    $this->line($interface, $line, $state, $stats);
                    unset($state['stuck']);
                } catch (InvalidArgumentException) {
                    $stats['failed']++;
                    $state['failed']++;
                } catch (Throwable $e) {
                    $this->stuck($interface, $e, $state, $name.':'.$offset);
                    $stats['failed']++;
                    $state['failed']++;
                }
                $offset += strlen($line);
                $state['offsets'][$name] = $offset;
            }
            fclose($h);
            $this->save($interface, $state);
        }
        $this->expire($interface, $state, $stats);
        $this->save($interface, $state);
        $this->prune((int) $interface->property_id, $files, $state);
        DB::table('pms_pos_interfaces')->where('id', $interface->id)->update(['log_last_read_at' => now(), 'log_error' => null]
            + ($state['last'] ? ['last_heartbeat_at' => CarbonImmutable::createFromTimestamp($state['last'], config('app.timezone'))] : []));
        Heartbeat::beat('simphony', 0);
        $stats['posted'] = $this->postings->posted;
        unset($stats['duplicate']);

        return $stats;
    }

    /** @return array{offsets: array<string, int>, pending: array<string, array<string, mixed>>, done: array<string, array<string, string>>, recent: array<string, int>, failed: int, last: float} */
    public static function state(int $propertyId): array
    {
        return (json_decode((string) DB::table('pms_settings')->where('property_id', $propertyId)->where('key', self::STATE)->value('value'), true) ?: [])
            + ['offsets' => [], 'pending' => [], 'done' => [], 'recent' => [], 'failed' => 0, 'last' => 0.0];
    }

    /** İşlenmemiş kopya (bayt) */
    public static function backlog(int $propertyId): int
    {
        $files = self::files()->journals();
        $offsets = $files ? self::state($propertyId)['offsets'] : [];

        return array_sum(array_map(fn ($f) => max(0, (int) @filesize($f) - (int) ($offsets[basename($f)] ?? 0)), $files));
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, int>  $stats
     */
    private function line(object $interface, string $line, array &$state, array &$stats): void
    {
        $r = json_decode($line, true);
        $raw = is_array($r) ? base64_decode((string) ($r['f'] ?? ''), true) : false;
        if (! $raw || ! isset($r['t'], $r['d'])) {
            throw new InvalidArgumentException('Bozuk kopya satırı.');
        }
        $state['last'] = (float) $r['t'];
        if (FrameBuffer::isPing($raw)) {
            return;
        }
        $f = Frame::decode(mb_check_encoding($raw, 'UTF-8') ? $raw : mb_convert_encoding($raw, 'UTF-8', 'Windows-1254'));
        $ws = $f->workstation();
        $slot = $ws.'|'.trim($f->sequence);
        if ($r['d'] === 'in') {
            $this->request($interface, $f, $ws, $slot, (float) $r['t'], $state, $stats);

            return;
        }
        $pending = $state['pending'][$slot] ?? null;
        if (! $pending || ! in_array($f->type, ['IFC_CHG_PST', 'FO_87_IFC_ERROR'], true)) {
            return;
        }
        $ok = $f->type === 'IFC_CHG_PST' && $f->field(1) === 'P';
        $label = explode('/', trim($f->field(2)), 2);
        $this->record($interface, $pending, $ok ? ['AnswerStat' => 'OK', 'RoomNum' => $label[0], 'GuestName' => $label[1] ?? '', 'GuestNum' => trim($f->field(4))]
            : ['AnswerStat' => 'NG', 'ClearText' => trim($f->field($f->type === 'IFC_CHG_PST' ? 2 : 0))], $state, $stats);
        unset($state['pending'][$slot]);
        $state['done'][$ws] = ['seq' => $f->sequence, 'hash' => $pending['hash']];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, int>  $stats
     */
    private function request(object $interface, Frame $f, string $ws, string $slot, float $t, array &$state, array &$stats): void
    {
        $hash = md5($f->type.implode(Frame::FS, $f->fields));
        if ($f->retransmit && (($state['pending'][$slot]['hash'] ?? null) === $hash || ($state['done'][$ws] ?? null) === ['seq' => $f->sequence, 'hash' => $hash])) {
            return;
        }
        if (isset($state['pending'][$slot])) {   // sıra numarası yeniden kullanıldı: eskisinin cevabı artık gelmez
            $this->record($interface, $state['pending'][$slot], ['AnswerStat' => 'NG', 'ClearText' => self::NO_ANSWER], $state, $stats);
            unset($state['pending'][$slot]);
        }
        if ($f->type === 'IFC_CHG_PST') {
            $c = ChargeRequest::fromFrame($f);
            if ($c->kind !== 'lookup') {
                $state['pending'][$slot] = ['t' => $t, 'hash' => $hash, 'req' => self::attributes($c, $f)];
            }
        } elseif ($f->type === 'FO_FI_FINAL_TENDER') {
            $check = (int) $f->field(2).'|'.trim($f->field(3));
            if (isset($state['recent'][$check])) {
                $stats['receipts'] += DB::table('pms_pos_postings')->where('id', $state['recent'][$check])->whereNull('receipt_text')
                    ->update(['receipt_text' => str_replace("\n", PHP_EOL, rtrim($f->field(4)))]);
                unset($state['recent'][$check]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $pending
     * @param  array<string, string>  $answer
     * @param  array<string, mixed>  $state
     * @param  array<string, int>  $stats
     */
    private function record(object $interface, array $pending, array $answer, array &$state, array &$stats): void
    {
        $req = $pending['req'];
        $key = 'relay:'.sprintf('%.6f', $pending['t']).':'.$req['WSNum'].':'.$req['PostNum'].':'.substr($pending['hash'], 0, 16);
        [$result, $id] = $this->postings->record($interface, $req, $answer, 'relay', $key,
            CarbonImmutable::createFromTimestamp($pending['t'], config('app.timezone'))->toDateTimeString());
        $stats[$result]++;
        if ($id) {
            $check = $req['SalesOutlet'].'|'.$req['CheckNum'];
            unset($state['recent'][$check]);
            $state['recent'][$check] = $id;
        }
    }

    /** IFC8 logundaki PostRequest alanları (tutarlar kuruş): kayıt ve folyo kuralları iki kaynakta aynı. @return array<string, string> */
    private static function attributes(ChargeRequest $c, Frame $f): array
    {
        [$room, $guest] = array_pad(explode('/', trim($c->selectionText), 2), 2, '');
        $req = ['WSNum' => $f->workstation(), 'PostNum' => trim($f->sequence), 'CheckNum' => $c->check, 'PaymentMethod' => (string) $c->tender,
            'SalesOutlet' => (string) $c->rvc, 'Covers' => (string) $c->guests, 'UserID' => $c->employee, 'ServingTime' => $c->period,
            'TotalAmount' => (string) (int) round($c->amount * 100), 'Date' => substr($c->date, 2), 'Time' => str_replace(':', '', $c->time)];
        if ($c->kind === 'selected') {
            $req += ['RoomNum' => $guest !== '' ? trim($room) : $c->guestInput, 'GuestName' => trim($guest)];
        }
        foreach (['Subtotal' => $c->sales, 'Discount' => $c->discounts, 'ServiceCharge' => $c->services, 'Tax' => $c->taxes] as $name => $values) {
            foreach ($values as $i => $amount) {
                if (abs($amount) >= 0.005) {
                    $req[$name.$i] = (string) (int) round($amount * 100);
                }
            }
        }

        return $req;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, int>  $stats
     */
    private function expire(object $interface, array &$state, array &$stats): void
    {
        foreach ($state['pending'] as $slot => $pending) {
            if (microtime(true) - $pending['t'] > self::ANSWER_SECONDS) {
                $this->record($interface, $pending, ['AnswerStat' => 'NG', 'ClearText' => self::NO_ANSWER], $state, $stats);
                unset($state['pending'][$slot]);
            }
        }
        $state['recent'] = array_slice($state['recent'], -200, null, true);
    }

    /**
     * Veritabanı kapalı / kilitli: bırak, sonraki çalışma aynı satırdan sürer. Veritabanı ayakta ama satır işlenemiyorsa TRIES kez denenir.
     *
     * @param  array<string, mixed>  $state
     */
    private function stuck(object $interface, Throwable $e, array &$state, string $at): void
    {
        if ($this->causedByConcurrencyError($e)) {
            throw $e;
        }
        $tries = ($state['stuck'][0] ?? null) === $at ? $state['stuck'][1] + 1 : 1;
        $state['stuck'] = [$at, $tries];
        $this->save($interface, $state);   // veritabanı yoksa burada da hata: deneme sayılmaz, çalışma biter
        if ($tries < self::TRIES) {
            throw $e;
        }
        report($e);
        unset($state['stuck']);
    }

    /** @param array<string, mixed> $state */
    private function save(object $interface, array $state): void
    {
        DB::table('pms_settings')->updateOrInsert(['property_id' => $interface->property_id, 'key' => self::STATE],
            ['value' => json_encode($state), 'updated_at' => now(), 'created_at' => now()]);
    }

    /**
     * Tamamı işlenmiş kopya dosyaları öteki loglarla aynı süre saklanır (Gece kapanışı → delete_logs_after_days; 0 = hiç silinmez).
     * Kayıtlar veritabanındadır.
     *
     * @param  list<string>  $files
     * @param  array<string, mixed>  $state
     */
    private function prune(int $propertyId, array $files, array $state): void
    {
        $days = (int) GlobalSettings::value($propertyId, 'night_audit', 'delete_logs_after_days');
        if ($days <= 0) {
            return;
        }
        foreach ($files as $file) {
            clearstatcache(true, $file);
            if (filemtime($file) < time() - $days * 86400 && ($state['offsets'][basename($file)] ?? 0) === filesize($file)) {
                @unlink($file);
            }
        }
    }
}
