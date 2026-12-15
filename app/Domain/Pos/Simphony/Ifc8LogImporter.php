<?php

namespace App\Domain\Pos\Simphony;

use App\Domain\Core\Models\Property;
use App\Support\Heartbeat;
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
 */
class Ifc8LogImporter
{
    public const STATE = 'simphony.ifc8.state';

    private int $posted = 0;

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
            $end = strrpos($chunk, "\n\\par [");
            if ($end === false) {
                continue;
            }
            $chunk = substr($chunk, 0, $end + 1);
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
                    if ($id) {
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
        DB::table('pms_pos_interfaces')->where('id', $interface->id)->update(['log_last_read_at' => now(), 'last_heartbeat_at' => now(), 'log_error' => null]);
        Heartbeat::beat('simphony', 0);
        $stats['posted'] = $this->posted;
        unset($stats['duplicate']);

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $req
     * @param  array<string, string>  $answer
     * @return array{0: string, 1: ?int} durum ve yeni kaydın id'si
     */
    private function record(object $interface, array $req, array $answer): array
    {
        $date = (string) ($req['Date'] ?? '');   // yymmdd
        // Aynı çekte iptal / düzeltme / bölünmüş ödeme ayrı isteklerdir (çek saati aynı kalır): ödeme tipi, tutar ve log zamanı da anahtarda
        $key = 'ifc8:'.implode(':', [$date.($req['Time'] ?? ''), ltrim($req['WSNum'] ?? '', '0'), trim($req['PostNum'] ?? ''), $req['CheckNum'] ?? '',
            $req['PaymentMethod'] ?? '', $req['TotalAmount'] ?? '', str_replace(['.', '/', ':'], '', $req['_stamp'] ?? '')]);
        if (DB::table('pms_pos_postings')->where('idempotency_key', $key)->exists()) {
            return ['duplicate', null];
        }
        $ok = ($answer['AnswerStat'] ?? '') === 'OK';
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
            'pos_business_date' => strlen($date) === 6 ? '20'.substr($date, 0, 2).'-'.substr($date, 2, 2).'-'.substr($date, 4, 2) : null,
            'business_date' => $p->current_business_date->toDateString(), 'room_number' => $room !== '' ? $room : ($answerRoom !== '' ? $answerRoom : 'POS'), 'total_amount' => $amount('TotalAmount'),
            'subtotals' => json_encode(['source' => 'ifc8', 'tender' => (int) ($req['PaymentMethod'] ?? 0), 'sales' => $series('Subtotal'), 'discounts' => $series('Discount'),
                'services' => $series('ServiceCharge') ?: $series('Service'), 'taxes' => $series('Tax'), 'serving_period' => $req['ServingTime'] ?? null,
                'time' => $req['Time'] ?? null, 'guest_name' => $answer['GuestName'] ?? ($req['GuestName'] ?? null), 'fidelio_guest' => $answer['GuestNum'] ?? null]),
            'status' => $ok ? 'accepted' : 'rejected', 'reject_reason' => $ok ? null : Str::limit((string) ($answer['ClearText'] ?? ''), 30, ''),
            'idempotency_key' => $key, 'created_at' => now(),
        ];
        try {
            $id = DB::table('pms_pos_postings')->insertGetId($row);
        } catch (UniqueConstraintViolationException) {
            return ['duplicate', null];   // aynı anda iki okuma (HATA-10): ilk kayıt geçerli
        }
        if ($ok && $interface->log_post_to_folio) {
            $r = self::chargeRequest($req, $answer);
            $this->posted += $this->handler->postFromLog((int) $p->id, $id, $r, $key) ? 1 : 0;
        }

        return [$ok ? 'accepted' : 'rejected', $id];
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
