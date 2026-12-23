<?php

namespace App\Domain\Rates\Services;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Rates\Models\TransactionCode;
use App\Support\Audit\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Paket harcama hakkı (Suite8 allowance).
 *  - Gece kapanışı hak elemanını yazınca (paket satırı, gelir elemanın koduna) rezervasyona bir hak açılır (`grant`).
 *  - Hak, gecenin ertesi iş gününde (gece tarihi ≤ iş günü) Simphony'den gelen eşleşen harcamada kullanılır (`consume`): eleman bir
 *    outlet'e bağlıysa o outlet'in her kodu, değilse yalnız elemanın kodu. Hak kadarı aynı kodla eksi `allowance` kaydıyla karşılanır,
 *    aşan kısım misafire normal kalır. Simphony iptali (eksi tutar) önce o çekte misafirin ödediği kısmı azaltır, kalanı
 *    kullanılmış hakkı geri verir (HATA-129).
 *  - Kullanılmayan kısım bir sonraki gece kapanışında ya da çıkışta kapatılır (`settle`): `forfeit` (Varsayılan (Suite8)) otelde kalır
 *    (gelir zaten yazılı), `credit` misafire aynı kodla alacak yazılır.
 *  - Hakkı veren paket satırı geri alınırsa (düzeltme, erken çıkışta ön faturanın çözülmesi) hak da kalkar (`revoke`, FD-7).
 */
class AllowanceService
{
    public function __construct(private readonly PostingService $postings) {}

    /** Gece kaydı hak elemanıysa hak açar (aynı kayda bir kez). Hak gecenin rezervasyonunundur: ücret grup hesabına / başka odaya yönlense de (FD-15). */
    public function grant(Posting $posting, object $element, ?int $packageId, int $reservationId): void
    {
        if (! $element->is_allowance || (float) $posting->amount <= 0) {
            return;
        }
        DB::table('pms_reservation_allowances')->insertOrIgnore([
            'property_id' => $posting->property_id, 'reservation_id' => $reservationId, 'folio_id' => $posting->folio_id,
            'package_id' => $packageId, 'package_element_id' => $element->id, 'transaction_code_id' => $element->transaction_code_id,
            'outlet_id' => $element->outlet_id ?? null, 'posting_id' => $posting->id, 'stay_date' => ($posting->stay_date ?? $posting->business_date)->toDateString(),
            'amount' => (float) $posting->amount, 'unused_action' => $element->allowance_unused ?? 'forfeit', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Simphony çeki: eşleşen satırların (outlet ya da kod) net toplamı açık haklardan düşer; eksi net (iptal) kullanılmış hakkı geri
     * verir. İndirim satırı çekin netini azaltır, hakkı geri vermez. Karşılayan kayıt harcamanın folyosuna, çekin eşleşen ilk satırının
     * koduyla (iptalde ilk eksi satırın), `allowance` türünde yazılır. Karşılanan tutar döner (iptalde eksi).
     *
     * @param  iterable<Posting>  $charges  aynı çekin yeni yazılan satırları
     */
    public function consume(iterable $charges, int $reservationId, ?int $userId = null): float
    {
        $charges = collect($charges)->filter(fn (Posting $p) => $p->wasRecentlyCreated && $p->kind === 'charge' && abs((float) $p->amount) >= 0.005)->values();
        if ($charges->isEmpty()) {
            return 0.0;
        }
        $first = $charges->first();
        $bd = Property::query()->findOrFail($first->property_id)->current_business_date->toDateString();
        $open = DB::table('pms_reservation_allowances')->where('reservation_id', $reservationId)->where('status', 'open')->where('stay_date', '<=', $bd)
            ->orderBy('stay_date')->orderBy('id')->lockForUpdate()->get();
        $matches = fn (object $row, Posting $p) => $row->outlet_id ? (int) $row->outlet_id === (int) $p->outlet_id : (int) $row->transaction_code_id === (int) $p->transaction_code_id;
        $left = $charges->mapWithKeys(fn (Posting $p) => [$p->id => round((float) $p->amount, 2)])->all();   // satırın hakla karşılanmamış kısmı
        $total = 0.0;
        foreach ($open as $row) {
            $lines = $charges->filter(fn (Posting $p) => $matches($row, $p));
            $net = round($lines->sum(fn (Posting $p) => $left[$p->id]), 2);
            $guestPart = $net < 0 ? $this->guestPaidOnCheck($row, $first, $charges, $reservationId, $matches, -$net) : 0.0;
            $take = $net > 0 ? round(min($net, (float) $row->amount - (float) $row->used), 2) : round(min(-$net - $guestPart, (float) $row->used), 2);
            $sign = $net > 0 ? 1 : -1;
            // Karşılanan tutar (iptalde önce misafirin payı) aynı yöndeki satırlardan sırayla düşülür (taşan kısım sonraki uygun hakka kalır)
            $rest = round($take + $guestPart, 2);
            foreach ($lines as $p) {
                if ($rest < 0.005 || $left[$p->id] * $sign <= 0) {
                    continue;
                }
                $part = min($rest, abs($left[$p->id]));
                $left[$p->id] = round($left[$p->id] - $sign * $part, 2);
                $rest = round($rest - $part, 2);
            }
            if ($take < 0.005) {
                continue;
            }
            $line = $lines->first(fn (Posting $p) => (float) $p->amount * $sign > 0);
            $code = TransactionCode::query()->findOrFail($line->transaction_code_id);
            $this->postings->charge(Folio::query()->findOrFail($line->folio_id), $code, -$sign * $take, 1, __('pms.allowance.used', ['code' => $code->code]), [
                'kind' => 'allowance', 'no_routing' => true, 'no_rebate' => true, 'amount_is_gross' => true, 'source' => $line->source, 'outlet_id' => $line->outlet_id,
                'posted_by' => $userId, 'reference' => $line->reference, 'pos_check_number' => $line->pos_check_number,
                'idempotency_key' => 'allowance:'.$line->id.':'.$row->id,
            ] + PostingService::originOf($line));
            DB::table('pms_reservation_allowances')->where('id', $row->id)->update(['used' => round((float) $row->used + $sign * $take, 2), 'updated_at' => now()]);
            $total = round($total + $sign * $take, 2);
        }

        return $total;
    }

    /**
     * HATA-129 (Suite8 çek bazında netleştirme): iptal önce aynı çekte misafirin ödediği kısmı azaltır, ancak kalan hakkı geri verir.
     * Misafir payı = çekin daha önce yazılmış (bu iptal dışındaki) eşleşen satırları + o çekteki hak kayıtları (kullanım eksi, iade artı).
     * İptalin misafir payına düşen kısmı döner (en çok iptal tutarı).
     */
    private function guestPaidOnCheck(object $row, Posting $first, Collection $charges, int $reservationId, \Closure $matches, float $void): float
    {
        if (! $first->pos_check_number) {
            return 0.0;
        }
        $paid = Posting::query()->where('reservation_id', $reservationId)->where('pos_check_number', $first->pos_check_number)
            ->whereIn('kind', ['charge', 'allowance'])->whereNotIn('id', $charges->pluck('id'))->get()
            ->filter(fn (Posting $p) => $matches($row, $p))->sum(fn (Posting $p) => (float) $p->amount);

        return round(min($void, max(0.0, $paid)), 2);
    }

    /**
     * Süresi biten (gece tarihi < $before) ya da — $before boşsa — rezervasyonun bütün açık haklarını kapatır. Kullanılmayan kısım
     * `credit` ise misafire alacak yazılır (hakkın folyosu kapalıysa 1. pencere). Kapatılan hak sayısı.
     */
    public function settle(?string $before = null, ?int $reservationId = null, ?int $propertyId = null, ?int $userId = null): int
    {
        $rows = DB::table('pms_reservation_allowances')->where('status', 'open')
            ->when($before, fn ($q) => $q->where('stay_date', '<', $before))
            ->when($reservationId, fn ($q) => $q->where('reservation_id', $reservationId))
            ->when($propertyId, fn ($q) => $q->where('property_id', $propertyId))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $unused = round(max(0.0, (float) $row->amount - (float) $row->used), 2);
            $postingId = null;
            if ($row->unused_action === 'credit' && $unused >= 0.005) {
                $folio = Folio::query()->whereKey($row->folio_id)->where('status', 'open')->first()
                    ?? Folio::query()->where('reservation_id', $row->reservation_id)->where('window', 1)->where('status', 'open')->first();
                if ($folio) {
                    $code = TransactionCode::query()->findOrFail($row->transaction_code_id);
                    $postingId = $this->postings->charge($folio, $code, -$unused, 1, __('pms.allowance.unused_credit', ['code' => $code->code]), [
                        'kind' => 'allowance', 'no_routing' => true, 'no_rebate' => true, 'amount_is_gross' => true, 'source' => 'allowance', 'posted_by' => $userId,
                        'stay_date' => $row->stay_date, 'idempotency_key' => 'allowance-settle:'.$row->id,
                    ] + PostingService::originFor($folio, (int) $row->reservation_id))->id;
                }
            }
            DB::table('pms_reservation_allowances')->where('id', $row->id)->update(['status' => 'settled', 'settled_amount' => $unused,
                'settled_posting_id' => $postingId, 'settled_at' => now(), 'updated_at' => now()]);
            if ($unused >= 0.005) {
                Audit::record('reservation', (int) $row->reservation_id, $postingId ? 'allowance_credited' : 'allowance_forfeited', null,
                    ['allowance' => (int) $row->id, 'stay_date' => $row->stay_date, 'amount' => (float) $row->amount, 'used' => (float) $row->used, 'unused' => $unused],
                    null, (int) $row->property_id);
            }
        }

        return $rows->count();
    }

    /**
     * FD-7: hakkı veren gece kaydı geri alındı — hak kapatılır (status revoked), misafir o geceyi ödemediği için hakkın verdikleri de
     * geri alınır: kullanılmayan kısım için yazılmış alacak çevrilir (faturalanmışsa düzeltme satırıyla karşılanır), kullanılmış kısım
     * harcamanın koduyla misafire yazılır.
     *
     * @param  list<int>  $postingIds  gece kaydı ve aktarım zinciri
     * @param  Folio  $fallback  rezervasyonun açık penceresi yoksa kullanılacak folyo
     */
    public function revoke(array $postingIds, Folio $fallback, ?int $userId = null): void
    {
        foreach (DB::table('pms_reservation_allowances')->whereIn('posting_id', $postingIds)->where('status', '<>', 'revoked')->lockForUpdate()->get() as $row) {
            DB::table('pms_reservation_allowances')->where('id', $row->id)->update(['status' => 'revoked', 'updated_at' => now()]);
            if ($row->settled_posting_id && $credit = Posting::query()->findOrFail($row->settled_posting_id)->live()) {
                $credit->invoice_id
                    ? $this->postings->correct($credit, -(float) $credit->amount, __('pms.allowance.credit_revoked', ['code' => $credit->transactionCode->code]), ['posted_by' => $userId])
                    : $this->postings->reverse($credit, null, __('pms.allowance.revoked_note'), $userId);
            }
            if (abs((float) $row->used) >= 0.005) {
                $folio = Folio::query()->where('reservation_id', $row->reservation_id)->where('status', 'open')->orderBy('window')->first() ?? $fallback;
                // Kullanım kayıtlarının anahtarı: allowance:{harcama}:{hak}; iptallerle birlikte kod başına net tutar
                // (elle çevrilmiş kullanım sayılmaz: harcama zaten misafire dönmüştür)
                $used = Posting::query()->where('idempotency_key', 'like', 'allowance:%:'.$row->id)->get()->filter(fn (Posting $p) => $p->live() !== null);
                foreach ($used->groupBy('transaction_code_id') as $codeId => $covers) {
                    $amount = -round($covers->sum(fn (Posting $p) => (float) $p->amount), 2);
                    if (abs($amount) < 0.005) {
                        continue;
                    }
                    $code = TransactionCode::query()->findOrFail($codeId);
                    $this->postings->charge($folio, $code, $amount, 1, __('pms.allowance.used_revoked', ['code' => $code->code]), [
                        'kind' => 'allowance', 'no_routing' => true, 'no_rebate' => true, 'amount_is_gross' => true, 'source' => 'allowance', 'posted_by' => $userId,
                        'outlet_id' => $covers->first()->outlet_id, 'stay_date' => $row->stay_date, 'idempotency_key' => "allowance-revoke:{$row->id}:{$codeId}",
                    ]);
                }
            }
            Audit::record('reservation', (int) $row->reservation_id, 'allowance_revoked', ['status' => $row->status],
                ['allowance' => (int) $row->id, 'stay_date' => $row->stay_date, 'amount' => (float) $row->amount, 'used' => (float) $row->used], null, (int) $row->property_id);
        }
    }
}
