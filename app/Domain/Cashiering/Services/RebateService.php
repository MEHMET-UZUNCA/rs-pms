<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Illuminate\Support\Facades\DB;

/**
 * İndirim kuralı (Suite8 Rebate, Fidelio ZRDF): rezervasyona bağlanan kod, harcama kaydı atılırken kendiliğinden indirim kaydı yazar.
 *  - Kural: gelir kodu ya da kod grubu; yüzde, kayıt başı tutar ya da ücretsiz adet (rezervasyon + indirim kodu başına en çok N kayıt).
 *  - Önce koda özel kural, yoksa grup kuralı uygulanır; bir kayda tek indirim (rezervasyona ilk bağlanan kod) yazılır.
 *  - İndirim kaydı aynı folyoya, kuralın indirim kodu → harcama kodunun düzeltme (adjustment) kodu → harcama kodunun kendisi sırasıyla,
 *    eksi tutarla yazılır: kind = discount, discount_of_id = harcama, rebate_code_id = kod.
 *  - Harcama ters kayıtla çevrilince indirimi de çevrilir; ücretsiz adetten düşülen hak geri verilir.
 *  - "Hemen" bağlanan kod, rezervasyonun faturasız, çevrilmemiş, indirimsiz harcamalarına da uygulanır; "yalnız sonrakiler" uygulanmaz.
 */
class RebateService
{
    public const TYPES = ['percent', 'amount', 'free_count'];

    public const APPLY_FROM = ['now', 'future_only'];

    private const FREE_NOTE = 'rebate:free';

    /** Son attach() çağrısında zaten indirimli olduğu için atlanan harcamaların indirimini yazan kodlar (rebate_code_id). */
    public array $skipped = [];

    public function __construct(private readonly PostingService $postings) {}

    /** Harcama kaydı yazıldıktan sonra (PostingService::charge) çağrılır. */
    public function apply(Posting $charge, ?int $userId = null, ?int $ownerId = null): ?Posting
    {
        // İndirim kuralı folyonun rezervasyonuna bakar (yönlendirilen kaydın kaynağı yalnız bilgidir, HATA-160); $ownerId: attach()'ta aktarılmış kaydın ilk sahibi
        $reservationId = $charge->reservation_id ?? $ownerId;
        if (! $reservationId || $charge->kind !== 'charge' || (float) $charge->amount <= 0) {
            return null;
        }
        $links = DB::table('pms_reservation_rebates as rr')->join('pms_rebate_codes as c', 'c.id', '=', 'rr.rebate_code_id')
            ->where('rr.reservation_id', $reservationId)->where('c.is_active', true)->whereNull('c.deleted_at')
            ->orderBy('rr.id')->get(['rr.id', 'rr.rebate_code_id', 'rr.used_count', 'c.code']);
        if ($links->isEmpty() || $this->discountOf($charge)) {
            return null;   // aynı harcamaya (aktarılmış kopyası dahil, HATA-86) ikinci indirim yazılmaz
        }
        $code = TransactionCode::query()->findOrFail($charge->transaction_code_id);
        if ($code->type !== 'revenue' || $code->is_discount) {   // indirim kodunun kendisine indirim yazılmaz
            return null;
        }
        foreach ($links as $link) {
            $rule = DB::table('pms_rebate_code_rules')->where('rebate_code_id', $link->rebate_code_id)
                ->where(fn ($q) => $q->where('transaction_code_id', $code->id)->orWhere(fn ($w) => $w->whereNull('transaction_code_id')->where('transaction_code_group_id', $code->group_id)))
                ->orderByRaw('CASE WHEN transaction_code_id IS NULL THEN 1 ELSE 0 END')->orderBy('id')->first();
            if (! $rule) {
                continue;
            }
            $gross = (float) $charge->amount;
            $discount = match ($rule->type) {
                'percent' => round($gross * min(100, (float) $rule->value) / 100, 2),
                'amount' => round(min($gross, (float) $rule->value), 2),
                'free_count' => $this->takeFree($link, (int) ($rule->max_count ?: $rule->value)) ? $gross : 0.0,
                default => 0.0,
            };
            if ($discount < 0.005) {
                return null;
            }
            $target = $rule->discount_transaction_code_id ?: ($code->adjustment_transaction_code_id ?: $code->id);

            return $this->postings->charge($charge->folio, TransactionCode::query()->findOrFail($target), -$discount, 1, 'Rebate '.$link->code.': '.$charge->description, [
                'kind' => 'discount', 'amount_is_gross' => true, 'discount_of_id' => $charge->id, 'rebate_code_id' => $link->rebate_code_id, 'no_routing' => true, 'posted_by' => $userId,
                'stay_date' => $charge->stay_date, 'outlet_id' => $charge->outlet_id, 'note' => $rule->type === 'free_count' ? self::FREE_NOTE : null,
                'reservation_night_id' => $charge->reservation_night_id,
            ] + PostingService::originOf($charge));
        }

        return null;
    }

    /**
     * Harcamanın yürürlükteki indirimi (HATA-86): aktarım zinciri geriye (transfer_from_id) aslına kadar izlenir; aslın ya da ara
     * kopyaların indirimi, kendisi aktarıldıysa aktarılan kopyasıyla ileriye izlenir. Ters kayıtla (aktarım değil) çevrilmiş indirim sayılmaz.
     */
    public function discountOf(Posting $charge): ?Posting
    {
        $ids = [(int) $charge->id];
        $p = $charge;
        while ($p && $p->transfer_from_id && count($ids) < 50) {
            $p = Posting::query()->find($p->transfer_from_id);
            if ($p) {
                $ids[] = (int) $p->id;
            }
        }
        foreach (Posting::query()->whereIn('discount_of_id', $ids)->where('kind', 'discount')->orderBy('id')->get() as $root) {
            $d = $root;
            for ($n = 0; $d && $d->reversed_by_id && $n < 50; $n++) {
                $d = Posting::query()->where('transfer_from_id', $d->id)->first();   // aktarıldıysa kopyası; gerçek ters kayıtsa null
            }
            if ($d && ! $d->reversed_by_id) {
                $d->rebate_code_id ??= $root->rebate_code_id;   // aktarılan kopyada kod yok: indirimi yazan kod aslından (kaydedilmez)

                return $d;
            }
        }

        return null;
    }

    /** Ters kayıt kancası: çevrilen harcamanın indirimi de çevrilir; çevrilen ücretsiz-adet indirimi hakkı geri verir. */
    public function onPostingReversed(Posting $original, ?int $userId): void   // PostingService::reverse kilitli aslı verir
    {
        // aktarılan indirim kopyasında not / kod yok: ücretsiz adet hakkı aktarım zincirinin aslından bulunur
        $root = $original;
        for ($n = 0; $original->kind === 'discount' && $root->transfer_from_id && $n < 50; $n++) {
            $root = Posting::query()->find($root->transfer_from_id) ?? $root;
        }
        if ($original->kind === 'discount' && $root->note === self::FREE_NOTE && $root->rebate_code_id) {
            DB::table('pms_reservation_rebates')->where('reservation_id', $root->reservation_id ?? $root->origin_reservation_id)
                ->where('rebate_code_id', $root->rebate_code_id)->where('used_count', '>', 0)->decrement('used_count');
        }
        foreach (Posting::query()->where('discount_of_id', $original->id)->whereNull('reversed_by_id')->whereNull('reversal_of_id')->get() as $discount) {
            if (! $discount->invoice_id) {
                $this->postings->reverse($discount, null, 'Rebate: '.$original->id, $userId);
            }
        }
    }

    /** Rezervasyona kod bağlar; "hemen" ise var olan harcamalara da uygular. Uygulanan indirim sayısını döner. */
    public function attach(Reservation $reservation, int $rebateCodeId, string $applyFrom, ?int $userId): int
    {
        $code = DB::table('pms_rebate_codes')->where('property_id', $reservation->property_id)->where('id', $rebateCodeId)->where('is_active', true)->whereNull('deleted_at')->first()
            ?? throw new PostingException(__('pms.rbt.err_code'));
        if (DB::table('pms_reservation_rebates')->where('reservation_id', $reservation->id)->where('rebate_code_id', $rebateCodeId)->exists()) {
            throw new PostingException(__('pms.rbt.err_attached', ['code' => $code->code]));
        }

        $this->skipped = [];

        return DB::transaction(function () use ($reservation, $code, $applyFrom, $userId) {
            $id = DB::table('pms_reservation_rebates')->insertGetId(['reservation_id' => $reservation->id, 'rebate_code_id' => $code->id, 'apply_from' => $applyFrom,
                'used_count' => 0, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('reservation', $reservation->id, 'updated', null, ['rebate' => $code->code, 'apply_from' => $applyFrom], null, (int) $reservation->property_id);
            if ($applyFrom !== 'now') {
                return 0;
            }
            $count = 0;
            $charges = Posting::query()->where(fn ($q) => $q->where('reservation_id', $reservation->id)->orWhere(fn ($o) => $o->where('origin_reservation_id', $reservation->id)->whereNotNull('transfer_from_id')))
                ->where('kind', 'charge')->where('amount', '>', 0)->whereNull('reversed_by_id')->whereNull('invoice_id')
                ->whereHas('folio', fn ($q) => $q->where('status', 'open'))->orderBy('id')->get();
            foreach ($charges as $charge) {
                if ($done = $this->discountOf($charge)) {   // HATA-86: zaten indirimli (aktarılmış kopya dahil); iletide indirimi yazan kod
                    $this->skipped[] = (int) $done->rebate_code_id;

                    continue;
                }
                $count += $this->apply($charge, $userId, (int) $reservation->id) ? 1 : 0;
            }

            return $count;
        });
    }

    /** Bağı kaldırır (yazılmış indirimler kalır; geri almak için kayıt düzeltilir). */
    public function detach(Reservation $reservation, int $linkId, ?int $userId): void
    {
        $link = DB::table('pms_reservation_rebates as rr')->join('pms_rebate_codes as c', 'c.id', '=', 'rr.rebate_code_id')
            ->where('rr.reservation_id', $reservation->id)->where('rr.id', $linkId)->first(['rr.*', 'c.code']) ?? abort(404);
        DB::transaction(function () use ($reservation, $linkId, $link) {
            $q = DB::table('pms_reservation_rebates')->where('id', $linkId);
            Audit::recordOrFail('reservation', $reservation->id, 'updated', ['rebate' => $link->code] + DeletedRows::snapshot($q), null, null, (int) $reservation->property_id);
            $q->delete();
        });
    }

    /** Ücretsiz adet hakkı: kilitli okunur, sınır dolmadıysa bir artırılır. */
    private function takeFree(object $link, int $max): bool
    {
        $row = DB::table('pms_reservation_rebates')->where('id', $link->id)->lockForUpdate()->first();
        if ($max < 1 || (int) $row->used_count >= $max) {
            return false;
        }
        DB::table('pms_reservation_rebates')->where('id', $link->id)->increment('used_count');

        return true;
    }
}
