<?php

namespace App\Domain\Pos\Simphony;

/**
 * Simphony tekrar oynatma (docs/18-gecis-merkezi.md §7, `pms:simphony-replay`): IFC8 logundaki her oda hesabı / ödeme isteği RS PMS'in
 * kurallarından geçirilir ve RS PMS'in cevabı Fidelio'nun logdaki cevabıyla karşılaştırılır. Hiçbir şey yazılmaz (MessageHandler::dryRun).
 *
 * Sonuç türleri:
 *  - same          — ikisi de kabul (aynı misafir / hesap) ya da ikisi de ret
 *  - fidelio_only  — Fidelio kabul etti, RS PMS reddederdi (geçişte gelir kaybı riski: oda / profil / eşleme eksik)
 *  - rs_only       — Fidelio reddetti, RS PMS kabul ederdi (ör. Fidelio'da çıkış yapmış, RS PMS'te içeride)
 *  - name_diff     — ikisi de kabul, farklı misafir soyadı
 *  - account_diff  — oda dışı ödemede farklı sanal hesap (Fidelio 9901/9902 ↔ RS PMS ödeme tipi eşlemesi)
 *
 * Not: RS PMS'in cevabı bugünkü içerideki misafirlere göredir; en anlamlı sonuç günün logu, gün içinde oynatıldığında alınır.
 */
class Ifc8Replay
{
    public const KINDS = ['same', 'fidelio_only', 'rs_only', 'name_diff', 'account_diff'];

    public function __construct(private readonly Ifc8LogReader $reader, private readonly MessageHandler $handler) {}

    /**
     * @param  list<string>  $files
     * @return list<array<string, mixed>>
     */
    public function run(int $propertyId, array $files, ?string $date = null): array
    {
        $rows = [];
        foreach ($files as $file) {
            $pending = [];
            foreach ($this->reader->parse((string) file_get_contents($file)) as $e) {
                $a = $e['attrs'];
                $key = ltrim($a['WSNum'] ?? '', '0').'|'.trim($a['PostNum'] ?? '');
                if ($e['type'] === 'PostRequest') {
                    $pending[$key] = $a + ['_stamp' => $e['stamp']];
                } elseif ($e['type'] === 'PostAnswer' && isset($pending[$key])) {
                    $req = $pending[$key];
                    unset($pending[$key]);
                    if ($date !== null && ('20'.($req['Date'] ?? '')) !== str_replace('-', '', $date)) {
                        continue;
                    }
                    $rows[] = $this->compare($propertyId, basename($file), $req, $a);
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $req
     * @param  array<string, string>  $answer
     * @return array<string, mixed>
     */
    private function compare(int $propertyId, string $file, array $req, array $answer): array
    {
        $charge = Ifc8LogImporter::chargeRequest($req, $answer);
        $rs = $this->handler->dryRun($propertyId, $charge);
        $fidelioOk = ($answer['AnswerStat'] ?? '') === 'OK';
        $fidelioName = mb_strtoupper(MessageHandler::ascii(trim((string) ($answer['GuestName'] ?? ''))));
        $fidelioRoom = trim((string) ($answer['RoomNum'] ?? ''));
        $kind = 'same';
        if ($fidelioOk && ! $rs['ok']) {
            $kind = 'fidelio_only';
        } elseif (! $fidelioOk && $rs['ok']) {
            $kind = 'rs_only';
        } elseif ($fidelioOk && $charge->kind === 'selected') {
            $ours = (string) str($rs['label'])->after('/');
            if ($fidelioName !== '' && ! str_starts_with($ours, $fidelioName) && ! str_starts_with($fidelioName, $ours)) {
                $kind = 'name_diff';
            }
        } elseif ($fidelioOk && $fidelioRoom !== '' && $fidelioRoom !== (string) $rs['account']) {
            $kind = 'account_diff';
        }

        return [
            'file' => $file, 'stamp' => $req['_stamp'] ?? '', 'check' => (string) ($req['CheckNum'] ?? ''), 'rvc' => (int) ($req['SalesOutlet'] ?? 0),
            'tender' => $charge->tender, 'room' => $charge->guestInput, 'amount' => $charge->amount, 'kind' => $kind,
            'fidelio' => $fidelioOk ? 'OK '.trim($fidelioRoom.' '.$fidelioName) : 'NG '.trim((string) ($answer['ClearText'] ?? '')),
            'rs' => $rs['ok'] ? 'OK '.$rs['label'] : 'NG '.$rs['reason'],
        ];
    }
}
