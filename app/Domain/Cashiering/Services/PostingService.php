<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Reservations\Support\ReservationLock;
use Carbon\CarbonInterface;
use Carbon\CarbonImmutable;
use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\TaxCalculator;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Rates\Services\AllowanceService;
use App\Domain\Receivables\ArService;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Folyo kaydı (posting) — sistemin mali çekirdeği.
 *  - Her kayıt tesisin açık iş gününe yazılır; folyo satır kilidiyle bakiye aynı işlemde güncellenir.
 *  - Harcama +, ödeme − tutarla tutulur; vergi kırılımı işlem kodunun vergilerinden hesaplanır.
 *  - Düzeltme yalnız ters kayıtla yapılır (silme/değiştirme veritabanında da engellidir).
 *  - Transfer: kaynakta ters kayıt + hedefte yeni kayıt; ilk sahip (origin_*) bilgisi korunur.
 *  - idempotency_key aynı dış isteğin iki kez işlenmesini engeller (Simphony, RS ONE).
 */
class PostingService
{
    /** Kilitlenme (deadlock) kurbanı işlem baştan yinelenir: yalnız en dış işlemde etkilidir, geri alınan denemeden kayıt kalmaz. */
    public const ATTEMPTS = 3;

    /** Vergi hesaplanmayan kod türleri. */
    private const UNTAXED_TYPES = ['payment', 'deposit', 'paid_out', 'ar_transfer', 'internal'];

    public function __construct(private readonly TaxCalculator $taxes) {}

    /**
     * Harcama kaydı. $amount birim fiyat, pozitif (iade/indirim için negatif verilebilir). Vergiye dahil kodda brüttür; vergi hariç kodda
     * (is_tax_inclusive kapalı) vergi üstüne eklenir ve folyoya net + vergi yazılır (FD-9). Tutar zaten vergili toplamsa (Simphony çeki,
     * indirim, hak, mahsup …) `amount_is_gross` verilir: vergi içinden ayrılır, tutar değişmez.
     *
     * @param  array<string,mixed>  $attributes  reference, note, stay_date, reservation_night_id, outlet_id, source, cashier_shift_id, posted_by, idempotency_key …
     */
    public function charge(Folio $folio, TransactionCode $code, float $amount, float $quantity = 1, ?string $description = null, array $attributes = []): Posting
    {
        if (in_array($code->type, ['payment', 'deposit'], true)) {
            throw new PostingException(__('pms.err.payment_as_charge', ['code' => $code->code]));
        }
        if (empty($attributes['no_routing']) && ($routed = $this->routedFolio($folio, $code))) {
            // Routing: fatura talimatı / departman kodu kuralı kaydı hedef pencereye, rezervasyona ya da hesaba götürür; kaynağı kayıtta kalır (HATA-160)
            $attributes += self::originFor($routed, (int) $folio->reservation_id, $folio);
            $folio = $routed;
        }
        unset($attributes['no_routing']);
        if ($folio->no_post) {
            throw new PostingException(__('pms.fa.err_no_post', ['number' => $folio->folio_number]));
        }

        $noRebate = ! empty($attributes['no_rebate']);
        unset($attributes['no_rebate']);

        return DB::transaction(function () use ($folio, $code, $amount, $quantity, $description, $attributes, $noRebate) {
            $posting = $this->write($folio, $code, round($amount * $quantity, 2), $quantity, $description, array_merge(['kind' => 'charge'], $attributes));
            if (! $noRebate && $posting->wasRecentlyCreated && $posting->kind === 'charge' && (float) $posting->amount > 0) {
                app(RebateService::class)->apply($posting, $attributes['posted_by'] ?? null);   // Suite8 Rebate: bağlı indirim kodu kendi kaydını yazar
            }

            return $posting;
        }, self::ATTEMPTS);
    }

    /**
     * HATA-160: başka rezervasyona / ana folyoya yazılan kaydın kaynak alanları (rezervasyon, folyo, profil). Kaynağın kendi penceresinde boş.
     *
     * @return array<string, int|null>
     */
    public static function originFor(Folio $target, int $reservationId, ?Folio $source = null): array
    {
        if (! $reservationId || (int) $target->reservation_id === $reservationId) {
            return [];
        }

        return ['origin_reservation_id' => $reservationId, 'origin_folio_id' => $source?->id,
            'origin_profile_id' => $source?->payee_profile_id ?? DB::table('pms_reservations')->where('id', $reservationId)->value('profile_id')];
    }

    /**
     * Kaydın karşı kaydına (ters, aktarım çıkışı, bölme, düzeltme, indirim, hak) taşınan kaynak alanları: kaynağın toplamı (komisyon esası) net
     * kalsın diye. Kaynağı yazılmamış eski kayıtta boş — tahmin edilmez.
     *
     * @return array<string, int|null>
     */
    public static function originOf(Posting $posting): array
    {
        return $posting->origin_reservation_id ? ['origin_reservation_id' => $posting->origin_reservation_id, 'origin_folio_id' => $posting->origin_folio_id,
            'origin_profile_id' => $posting->origin_profile_id] : [];
    }

    /** charge() bu tutarla folyoya ne kadar yazar (vergi hariç kodda vergi dahil toplam; muaf folyoda verginsiz): kredi limiti, proforma. */
    public function chargeTotal(Folio $folio, TransactionCode $code, float $amount, ?CarbonInterface $date = null): float
    {
        if ($code->is_tax_inclusive || in_array($code->type, self::UNTAXED_TYPES, true) || app(TaxExemptionService::class)->applicable($folio, $code)) {
            return round($amount, 2);
        }
        $date ??= CarbonImmutable::parse(Property::query()->whereKey($code->property_id)->value('current_business_date'));

        return ($amount < 0 ? -1 : 1) * $this->taxes->split($code, abs($amount), $date)['gross'];
    }

    /**
     * Rezervasyonun 1. penceresine gelen harcamanın yönlendirileceği folyo (Fidelio Routing + Billing Instruction Codes): etkin, tarihi uyan,
     * departman kodunu, grubunu ya da fatura talimatının kodlarını (HB = 130, 110, 100; A = *) kapsayan en son kural. Kapsamı boş kurallar
     * (kod, grup ve fatura talimatı yok: grup ana hesabı) yalnız gecenin oda / pansiyon satırlarında uygulanır ($nightLine; FD-2: gece
     * kapanışı, ön fatura ve günübirlik çıkış aynı kuralı buradan kullanır). $date: kuralın tarihi (yoksa iş günü) — gecenin tarihi.
     *
     * $open = false: hedef pencere henüz açılmamışsa açılmaz, kaydedilmemiş (bakiyesi 0) bir pencere döner. Yalnız denetim içindir
     * (kredi limiti, Simphony dryRun); reddedilen işlem boş pencere bırakmaz. Pencereyi gerçek kayıt (charge) açar.
     */
    public function routedFolio(Folio $folio, TransactionCode $code, bool $open = true, ?string $date = null, bool $nightLine = false): ?Folio
    {
        if (! $folio->reservation_id || (int) $folio->window !== 1) {
            return null;
        }
        $bd = $date ?? Property::query()->whereKey($folio->property_id)->value('current_business_date');
        $rules = DB::table('pms_routing_rules as r')->leftJoin('pms_billing_instruction_codes as b', 'b.id', '=', 'r.billing_instruction_code_id')
            ->where('r.source_reservation_id', $folio->reservation_id)->where('r.is_active', true)
            ->when(! $nightLine, fn ($w) => $w->where(fn ($q) => $q->whereNotNull('r.transaction_code_id')->orWhereNotNull('r.transaction_code_group_id')->orWhereNotNull('r.billing_instruction_code_id')->orWhere('r.is_share', true)))
            // Master / slave talimatı bütün harcamaları kapsar, elle girilen talimattan sonra gelir; yalnız paylaşım ve roller sürerken geçerlidir
            ->where(fn ($q) => $q->where('r.is_share', false)->orWhereExists(fn ($e) => $e->selectRaw('1')->from('pms_reservations as sl')->join('pms_reservations as ms', 'ms.share_group_id', '=', 'sl.share_group_id')
                ->whereColumn('sl.id', 'r.source_reservation_id')->whereColumn('ms.id', 'r.target_reservation_id')->where('sl.share_role', 'slave')->where('ms.share_role', 'master')))
            ->where(fn ($q) => $q->whereNull('r.date_from')->orWhere('r.date_from', '<=', $bd))->where(fn ($q) => $q->whereNull('r.date_to')->orWhere('r.date_to', '>=', $bd))
            ->orderBy('r.is_share')->orderByDesc('r.id')->get(['r.*', 'b.department_codes']);
        foreach ($rules as $rule) {
            $codes = array_filter(array_map('trim', explode(',', (string) $rule->department_codes)));
            $match = (! $rule->transaction_code_id && ! $rule->transaction_code_group_id && ! $rule->billing_instruction_code_id)   // kapsamı boş ($nightLine)
                || ((int) $rule->transaction_code_id === (int) $code->id) || ($rule->transaction_code_group_id && (int) $rule->transaction_code_group_id === (int) $code->group_id)
                || ($rule->billing_instruction_code_id && (in_array('*', $codes, true) || in_array((string) $code->code, $codes, true)));
            if (! $match) {
                continue;
            }
            if (! $open && $rule->target_type === 'window' && $rule->target_window && (int) $rule->target_window !== 1
                && ! Folio::query()->where('reservation_id', $folio->reservation_id)->where('window', (int) $rule->target_window)->exists()) {
                return new Folio(['property_id' => $folio->property_id, 'reservation_id' => $folio->reservation_id,
                    'window' => (int) $rule->target_window, 'status' => 'open', 'balance' => 0]);
            }
            $target = match ($rule->target_type) {
                'window' => $rule->target_window && (int) $rule->target_window !== 1
                    ? app(FolioService::class)->window(Reservation::query()->findOrFail($folio->reservation_id), (int) $rule->target_window) : null,
                'reservation' => ($r = Reservation::query()->whereKey($rule->target_reservation_id)->whereIn('status', ['in_house', 'confirmed'])->first())
                    ? app(FolioService::class)->window($r, 1) : null,
                'folio' => Folio::query()->whereKey($rule->target_folio_id)->where('status', 'open')->first(),
                default => null,
            };
            $target = $target?->fresh();   // yeni açılan pencerede varsayılan değerler (status) veritabanından
            if ($target && (int) $target->id !== (int) $folio->id && $target->status === 'open') {
                return $target;
            }
        }

        return null;
    }

    /** Ödeme kaydı. $amount pozitif verilir, folyoya eksi olarak yazılır. */
    public function payment(Folio $folio, TransactionCode $code, float $amount, ?string $description = null, array $attributes = []): Posting
    {
        if (! in_array($code->type, ['payment', 'deposit'], true)) {
            throw new PostingException(__('pms.err.not_payment', ['code' => $code->code]));
        }
        $kind = $code->type === 'deposit' ? 'deposit' : 'payment';
        // HATA-120: depozito iadesi (eksi depozito) folyonun depozito defterindeki tutarı aşamaz (eşitlemede eski PMS ana kaynak)
        // Düşük (b): sınır döviz bazında — TRY iadesi EUR depozitosundan yiyemez (döviz iadesi döviz tutarıyla o dövizin depozitosuna bakar)
        if ($kind === 'deposit' && $amount < 0 && ! \App\Domain\Migration\Center\SyncContext::syncing()) {
            $base = (string) \App\Domain\Core\Models\Property::query()->whereKey($folio->property_id)->value('base_currency');
            $currency = (string) (($attributes['foreign_currency'] ?? null) ?: $base);
            // çevrilmiş kayıt ve tersi net sıfırdır, sayılmaz (eski ters kayıtlar döviz taşımaz)
            $held = DB::table('pms_postings')->where('folio_id', $folio->id)->where('ledger', 'deposit')->whereNull('reversed_by_id')->whereNull('reversal_of_id');
            if ($currency !== $base) {
                $held = round(-(float) $held->where('foreign_currency', $currency)->sum('foreign_amount'), 2);
                $refund = round(abs((float) ($attributes['foreign_amount'] ?? $amount)), 2);
            } else {
                $held = round(-(float) $held->where(fn ($q) => $q->whereNull('foreign_currency')->orWhere('foreign_currency', $base))->sum('amount'), 2);
                $refund = -round($amount, 2);
            }
            if ($refund > $held + 0.005) {
                throw new PostingException(__('pms.deposit.err_refund_over', ['amount' => number_format($refund, 2, ',', '.'), 'held' => number_format(max(0, $held), 2, ',', '.'),
                    'currency' => $currency]));
            }
        }

        return $this->write($folio, $code, -round($amount, 2), 1, $description, array_merge(['kind' => $kind, 'ledger' => $kind === 'deposit' ? 'deposit' : 'guest'], $attributes));
    }

    /**
     * Defterler arası aktarım satırı (depozito → misafir defteri, girişte). Vergisiz; routing ve "no post" uygulanmaz; kasaya girmez.
     * $amount işaretiyle yazılır.
     */
    public function ledgerMove(Folio $folio, TransactionCode $code, float $amount, string $ledger, ?string $description = null, array $attributes = []): Posting
    {
        return $this->write($folio, $code, round($amount, 2), 1, $description, array_merge(['kind' => 'deposit_transfer', 'ledger' => $ledger], $attributes));
    }

    /** Ters kayıt: aynı tutarın eksisi, orijinale bağlı. Bir kayıt yalnız bir kez ters çevrilebilir. */
    public function reverse(Posting $posting, ?int $reasonCodeId = null, ?string $note = null, ?int $userId = null): Posting
    {
        return DB::transaction(function () use ($posting, $reasonCodeId, $note, $userId) {
            self::lockOwners($posting);
            $original = Posting::query()->whereKey($posting->id)->lockForUpdate()->firstOrFail();
            if ($original->reversed_by_id) {
                throw new PostingException(__('pms.err.already_reversed'));
            }
            if ($original->reversal_of_id) {
                throw new PostingException(__('pms.err.reverse_reversal'));
            }
            if ($original->invoice_id) {
                throw new PostingException(__('pms.err.invoiced'));
            }
            $this->assertNotAdjusted($original);

            $reversal = $this->write($original->folio, $original->transactionCode, -(float) $original->amount, (float) $original->quantity,
                'İptal: '.$original->description, [
                    'kind' => 'adjustment', 'ledger' => $original->ledger, 'reversal_of_id' => $original->id, 'reason_code_id' => $reasonCodeId,
                    'note' => $note, 'posted_by' => $userId, 'stay_date' => $original->stay_date, 'outlet_id' => $original->outlet_id,
                    'market_segment_id' => $original->market_segment_id, 'skip_tax' => true, 'tax_from' => $original,
                    'cashier_shift_id' => $this->counterShift($original, $userId),
                ] + self::originOf($original) + self::foreignOf($original, -1));
            $original->update(['reversed_by_id' => $reversal->id]);
            // HATA-55: güvence depozitosu kesintisinin gelir / mahsup çifti birlikte çevrilir, kesinti geri alınır
            app(ReservationOptionsService::class)->onPostingReversed((int) $original->id, $userId);
            app(ArService::class)->reverseCityLedger($original, $userId);   // FD-4: şehir hesabı ödemesinin cari faturası
            app(VoucherService::class)->onPostingReversed((int) $original->id, $userId);   // çekle alınan ödeme çevrilince çek yeniden etkin
            app(RebateService::class)->onPostingReversed($original, $userId);   // harcama çevrilince indirimi de çevrilir
            app(AllowanceService::class)->revoke(self::chain($original), $original->folio, $userId);   // FD-7: paket satırının açtığı harcama hakkı da kalkar
            if ($original->kind === 'deposit' && $original->folio->reservation_id) {   // HATA-87: depozito ödemesi çevrilince istekler yeniden hesaplanır
                app(\App\Domain\Reservations\Services\DepositService::class)->recompute(\App\Domain\Reservations\Models\Reservation::query()->findOrFail($original->folio->reservation_id));
            }

            return $reversal;
        }, self::ATTEMPTS);
    }

    /**
     * Kaydı başka folyoya aktarır; kaynakta ters kayıt, hedefte yeni kayıt (ilk sahip bilgisiyle). Kısmi düzeltmeleri (Adjust) hangi pencerede
     * olursa olsun kayıtla birlikte gider: hedefteki toplam net tutardır. Düzeltmelerden biri faturalıysa kayıt aktarılmaz.
     */
    public function transfer(Posting $posting, Folio $target, ?int $userId = null, ?int $discountOfId = null): Posting
    {
        return DB::transaction(function () use ($posting, $target, $userId, $discountOfId) {
            $adjusted = $this->adjustmentsOf($posting)->pluck('reservation_id');   // başka rezervasyona alınmış düzeltmenin sahibi de baştan kilitlenir
            ReservationLock::rows([DB::table('pms_folios')->where('id', $posting->folio_id)->value('reservation_id'), $posting->origin_reservation_id, $target->reservation_id, ...$adjusted]);
            $original = Posting::query()->whereKey($posting->id)->lockForUpdate()->firstOrFail();
            if ($original->reversed_by_id) {
                throw new PostingException(__('pms.err.transfer_reversed'));
            }
            if ((int) $original->folio_id === (int) $target->id) {
                throw new PostingException(__('pms.err.same_folio'));
            }
            if ($original->invoice_id) {
                throw new PostingException(__('pms.err.invoiced'));
            }
            $adjustments = Posting::query()->whereIn('adjustment_of_id', self::chain($original))->whereKeyNot($original->id)->whereNull('reversed_by_id')
                ->orderBy('id')->lockForUpdate()->get();
            if ($adjustments->contains(fn (Posting $a) => (bool) $a->invoice_id)) {
                throw new PostingException(__('pms.adjust.err_transfer_invoiced'));
            }

            // Bağlı indirim (Rebate) harcamayla birlikte taşınır: aynı folyoda kalan, çevrilmemiş ve faturalanmamış indirim
            $discount = $original->kind === 'discount' ? null : app(RebateService::class)->discountOf($original);
            $out = $this->write($original->folio, $original->transactionCode, -(float) $original->amount, (float) $original->quantity,
                'Aktarıldı: '.$original->description, [
                    'kind' => 'transfer', 'ledger' => $original->ledger, 'reversal_of_id' => $original->id, 'posted_by' => $userId,
                    'stay_date' => $original->stay_date, 'skip_tax' => true, 'tax_from' => $original,
                ] + self::originOf($original) + self::foreignOf($original, -1));
            $original->update(['reversed_by_id' => $out->id]);

            $moved = $this->write($target, $original->transactionCode, (float) $original->amount, (float) $original->quantity, $original->description, [
                'kind' => $original->kind, 'ledger' => $original->ledger, 'transfer_from_id' => $original->id, 'posted_by' => $userId,
                'stay_date' => $original->stay_date, 'outlet_id' => $original->outlet_id, 'market_segment_id' => $original->market_segment_id,
                'origin_reservation_id' => $original->origin_reservation_id ?? $original->reservation_id,
                'origin_folio_id' => $original->origin_folio_id ?? $original->folio_id,
                'origin_profile_id' => $original->origin_profile_id ?? $original->folio->payee_profile_id,
                'skip_tax' => true, 'tax_from' => $original,
            ] + self::foreignOf($original) + ($original->kind === 'discount' ? ['discount_of_id' => $discountOfId ?? $original->discount_of_id,   // L1: indirim kodu ve notu (ücretsiz adet) kopyada kalır
                'rebate_code_id' => $original->rebate_code_id, 'note' => $original->note] : [])
              + ($original->adjustment_of_id ? ['adjustment_of_id' => $original->adjustment_of_id, 'reason_code_id' => $original->reason_code_id, 'note' => $original->note] : []));
            if ($discount && (int) $discount->folio_id === (int) $original->folio_id && ! $discount->invoice_id) {
                $this->transfer($discount, $target, $userId, (int) $moved->id);   // aktarılan indirim yeni harcama kopyasına bağlanır
            }
            foreach ($adjustments as $adjustment) {
                if ((int) $adjustment->folio_id !== (int) $target->id) {
                    $this->transfer($adjustment, $target, $userId);   // düzeltme bağı (adjustment_of_id) kopyada kalır, zincirden bulunur
                }
            }

            return $moved;
        }, self::ATTEMPTS);
    }

    /**
     * Suite8 Split: kaydı aynı folyoda ikiye böler — tutar (işaretiyle), yüzde ya da adet. Asıl ters kayıtla çevrilir (kind = split), iki parça
     * aynı departman koduyla yazılır; tutar, net, vergi ve döviz tutarı toplamı asla eşittir (ikinci parça kalan). Vergi oranları asıldan.
     * Faturalanmış, çevrilmiş ya da ödeme kaydı bölünmez. Bağlı indirim (Rebate) aynı oranla bölünür, parçalar yeni harcama parçalarına bağlanır.
     *
     * @return array{0: Posting, 1: Posting}
     */
    public function split(Posting $posting, string $mode, float $value, ?int $userId = null): array
    {
        return DB::transaction(function () use ($posting, $mode, $value, $userId) {
            self::lockOwners($posting);
            $original = Posting::query()->whereKey($posting->id)->lockForUpdate()->firstOrFail();
            if ($original->reversed_by_id || $original->reversal_of_id) {
                throw new PostingException(__('pms.split.err_reversed'));
            }
            if ($original->invoice_id) {
                throw new PostingException(__('pms.err.invoiced'));
            }
            if (! in_array($original->kind, ['charge', 'paid_out'], true) || abs((float) $original->amount) < 0.02) {
                throw new PostingException(__('pms.split.err_kind'));
            }
            $this->assertNotAdjusted($original);
            $total = (float) $original->amount;
            $qty = (float) $original->quantity;
            [$first, $q1, $q2] = match ($mode) {
                'amount' => [round(abs($value), 2) * ($total < 0 ? -1 : 1), $qty, $qty],
                'percent' => $value > 0 && $value < 100 ? [round($total * $value / 100, 2), $qty, $qty] : throw new PostingException(__('pms.split.err_value')),
                'quantity' => $qty > 1 && $value >= 1 && $value < $qty && floor($value) == $value
                    ? [round($total * $value / $qty, 2), $value, $qty - $value] : throw new PostingException(__('pms.split.err_quantity')),
                default => throw new PostingException(__('pms.split.err_value')),
            };
            if (abs($first) < 0.005 || abs($first) >= abs($total) - 0.005) {
                throw new PostingException(__('pms.split.err_value'));
            }
            $discount = $original->kind === 'charge' ? app(RebateService::class)->discountOf($original) : null;
            [$a, $b] = $this->splitRow($original, $first, $q1, $q2, $userId, [[], []]);
            if ($discount && (int) $discount->folio_id === (int) $original->folio_id && ! $discount->invoice_id) {
                $d = Posting::query()->whereKey($discount->id)->lockForUpdate()->firstOrFail();
                $this->splitRow($d, round((float) $d->amount * $first / $total, 2), (float) $d->quantity, (float) $d->quantity, $userId,
                    [['discount_of_id' => $a->id], ['discount_of_id' => $b->id]]);
            }

            return [$a, $b];
        }, self::ATTEMPTS);
    }

    /**
     * Suite8 Adjust (kısmi düzeltme): kaydın bir kısmı aynı kod ve aynı vergi oranıyla eksi kayıtla düzeltilir; neden kodu (category
     * correction) zorunlu, kodda "not zorunlu" işaretliyse not da. Düzeltmeler toplamı kaydın tutarını aşamaz (aktarılmış kopyada
     * aktarım zinciri boyunca sayılır). Faturalı, çevrilmiş ya da ters kayıt düzeltilmez.
     */
    public function adjust(Posting $posting, float $amount, int $reasonCodeId, ?string $note = null, ?int $userId = null): Posting
    {
        return DB::transaction(function () use ($posting, $amount, $reasonCodeId, $note, $userId) {
            self::lockOwners($posting);
            $original = Posting::query()->whereKey($posting->id)->lockForUpdate()->firstOrFail();
            if ($original->reversed_by_id || $original->reversal_of_id) {
                throw new PostingException(__('pms.adjust.err_reversed'));
            }
            if ($original->invoice_id) {
                throw new PostingException(__('pms.err.invoiced'));
            }
            if (! in_array($original->kind, ['charge', 'paid_out'], true)) {
                throw new PostingException(__('pms.adjust.err_kind'));
            }
            $reason = DB::table('pms_reason_codes')->where('id', $reasonCodeId)->where('property_id', $original->property_id)
                ->where('category', 'correction')->where('is_active', true)->first(['id', 'requires_note']);
            if (! $reason) {
                throw new PostingException(__('pms.adjust.err_reason'));
            }
            if ($reason->requires_note && trim((string) $note) === '') {
                throw new PostingException(__('pms.adjust.err_note'));
            }
            $total = (float) $original->amount;
            $left = round(abs($total) - abs($this->adjustedTotal($original)), 2);
            $amount = round(abs($amount), 2);
            if ($amount < 0.01 || $amount > $left + 0.001) {
                throw new PostingException(__('pms.adjust.err_amount', ['max' => number_format($left, 2, ',', '.')]));
            }
            $signed = $total < 0 ? $amount : -$amount;

            return $this->write($original->folio, $original->transactionCode, $signed, 1, 'Düzeltme: '.$original->description, [
                'kind' => 'adjustment', 'ledger' => $original->ledger, 'adjustment_of_id' => $original->id, 'reason_code_id' => $reasonCodeId,
                'note' => $note, 'posted_by' => $userId, 'stay_date' => $original->stay_date, 'reservation_night_id' => $original->reservation_night_id,
                'outlet_id' => $original->outlet_id, 'market_segment_id' => $original->market_segment_id, 'package_id' => $original->package_id,
                'origin_reservation_id' => $original->origin_reservation_id, 'origin_folio_id' => $original->origin_folio_id,
                'origin_profile_id' => $original->origin_profile_id, 'skip_tax' => true, 'tax_from' => $original,
                'cashier_shift_id' => $this->counterShift($original, $userId),   // paid-out düzeltmesi: geri alınan nakit kasaya girer
            ] + self::foreignOf($original, $signed / $total));
        }, self::ATTEMPTS);
    }

    /** Kayda (ve aktarıldıysa aktarım zincirindeki aslına) yazılmış, çevrilmemiş kısmi düzeltmelerin toplamı (işaretli). */
    public function adjustedTotal(Posting $posting): float
    {
        return round((float) $this->adjustmentsOf($posting)->sum(fn (Posting $p) => (float) $p->amount), 2);
    }

    /** @return Collection<int, Posting> kaydın (aktarım zinciriyle) çevrilmemiş düzeltmeleri */
    public function adjustmentsOf(Posting $posting): Collection
    {
        return Posting::query()->whereIn('adjustment_of_id', self::chain($posting))->whereNull('reversed_by_id')->orderBy('id')->get();
    }

    /** @return list<int> kayıt ve aktarıldıysa zincirdeki asılları */
    public static function chain(Posting $posting): array
    {
        $ids = [(int) $posting->id];
        for ($p = $posting, $n = 0; $p?->transfer_from_id && $n < 50; $n++) {
            $ids[] = (int) $p->transfer_from_id;
            $p = Posting::query()->find($p->transfer_from_id);
        }

        return $ids;
    }

    /**
     * Faturalanmış (çevrilemeyen) kaydın karşılığı: aynı kod, aynı vergi oranı ve aynı dövizle $amount tutarında (işaretli) düzeltme satırı.
     * Kayda bağlanır (adjustment_of_id): sonraki işlem aynı tutarı ikinci kez geri vermez.
     */
    public function correct(Posting $posting, float $amount, string $description, array $attributes = []): Posting
    {
        return $this->write($posting->folio, $posting->transactionCode, round($amount, 2), 1, $description, $attributes + [
            'kind' => 'adjustment', 'ledger' => $posting->ledger, 'adjustment_of_id' => $posting->id, 'stay_date' => $posting->stay_date,
            'outlet_id' => $posting->outlet_id, 'market_segment_id' => $posting->market_segment_id, 'skip_tax' => true, 'tax_from' => $posting,
        ] + self::originOf($posting) + self::foreignOf($posting, (float) $posting->amount != 0.0 ? $amount / (float) $posting->amount : 0));
    }

    /**
     * Suite8 kur farkı (Exchange Difference): folyonun bütün açık kayıtları aynı dövizde yazılmışsa (döviz fiyatlı konaklama + dövizle ödeme)
     * ve döviz bakiyesi sıfırlandığı hâlde otel para birimi bakiyesi kalıyorsa, fark otelin kur farkı koduyla (Ayarlar → tesis, Rocks: 550)
     * otomatik yazılır (kind exchange_difference; döviz tutarı 0, vergisiz kod). Kod tanımlı değilse yazılmaz. Yazılan kayıt ya da null.
     */
    public function exchangeDifference(Folio $folio, string $currency, ?int $userId = null): ?Posting
    {
        $codeId = Property::query()->whereKey($folio->property_id)->value('exchange_diff_transaction_code_id');
        $code = $codeId ? TransactionCode::query()->find($codeId) : null;
        if (! $code || in_array($code->type, ['payment', 'deposit'], true)) {
            return null;
        }
        $rows = DB::table('pms_postings')->where('folio_id', $folio->id)->whereNull('reversed_by_id')->whereNull('reversal_of_id')->where('amount', '<>', 0)
            ->get(['amount', 'foreign_currency', 'foreign_amount']);
        if ($rows->isEmpty() || $rows->contains(fn ($r) => $r->foreign_currency !== $currency || $r->foreign_amount === null)
            || ! $rows->contains(fn ($r) => (float) $r->amount > 0) || ! $rows->contains(fn ($r) => (float) $r->amount < 0)) {
            return null;
        }
        $foreign = round($rows->sum(fn ($r) => (float) $r->foreign_amount), 2);
        $base = round($rows->sum(fn ($r) => (float) $r->amount), 2);
        if (abs($foreign) >= 0.005 || abs($base) < 0.005) {
            return null;
        }

        return $this->charge($folio, $code, -$base, 1, __('pms.fx_diff.description', ['currency' => $currency]), [
            'kind' => 'exchange_difference', 'posted_by' => $userId, 'no_routing' => true, 'no_rebate' => true,
            'foreign_currency' => $currency, 'foreign_amount' => 0, 'exchange_rate' => null, 'amount_is_gross' => true,
        ]);
    }

    /**
     * Kasaya girmiş (vardiyalı) bir kaydın tersi / düzeltmesi hangi vardiyaya yazılır: kaydı yapan kullanıcının açık vardiyası — para o
     * çekmeceden çıkar ya da girer; aslının vardiyası kapanmış olsa da kapanış belgesi değişmez. Aktarılmış kopyanın kendi vardiyası yoktur,
     * aktarım zincirindeki asla bakılır. Vardiyasız kayıt (gece kapanışı, Simphony, eski sistem) vardiyasız kalır. Kullanıcısı olmayan işlemde
     * aslının vardiyası kullanılır; o da kapalıysa kayıt reddedilir (lockOpen).
     */
    private function counterShift(Posting $original, ?int $userId): ?int
    {
        $shift = $original->cashier_shift_id;
        for ($p = $original, $n = 0; ! $shift && $p?->transfer_from_id && $n < 50; $n++) {
            $p = Posting::query()->find($p->transfer_from_id);
            $shift = $p?->cashier_shift_id;
        }
        if (! $shift) {
            return null;
        }
        $user = ($id = $userId ?? auth()->id()) ? User::query()->find($id) : null;

        return $user ? (int) app(CashierService::class)->shiftFor((int) $original->property_id, $user)->id : (int) $shift;
    }

    /** Döviz alanları (para birimi, birim fiyat, tutar, kur) karşı kayda taşınır; tutar $factor ile (ters kayıtta −1). */
    private static function foreignOf(Posting $original, float $factor = 1): array
    {
        if (! $original->foreign_currency) {
            return [];
        }

        return ['foreign_currency' => $original->foreign_currency, 'foreign_unit_price' => $original->foreign_unit_price, 'exchange_rate' => $original->exchange_rate,
            'foreign_amount' => $original->foreign_amount === null ? null : round((float) $original->foreign_amount * $factor, 2)];
    }

    /** Kaydın folyosunun ve ilk sahibinin rezervasyonları kayıttan, vardiyadan ve folyodan önce kilitlenir. */
    private static function lockOwners(Posting $posting): void
    {
        ReservationLock::rows([DB::table('pms_folios')->where('id', $posting->folio_id)->value('reservation_id'), $posting->origin_reservation_id]);
    }

    private function assertNotAdjusted(Posting $original): void
    {
        if (in_array($original->kind, ['charge', 'paid_out'], true) && abs($this->adjustedTotal($original)) >= 0.005) {
            throw new PostingException(__('pms.adjust.err_has_adjustments'));
        }
    }

    /** @param  array{0: array<string, mixed>, 1: array<string, mixed>}  $extra  parçalara eklenecek alanlar */
    private function splitRow(Posting $original, float $first, float $q1, float $q2, ?int $userId, array $extra): array
    {
        $code = $original->transactionCode;
        $shift = ['cashier_shift_id' => $this->counterShift($original, $userId)];   // üç satır aynı vardiyada: net sıfır, parça sonradan çevrilebilir
        $out = $this->write($original->folio, $code, -(float) $original->amount, (float) $original->quantity, 'Bölündü: '.$original->description, [
            'kind' => 'split', 'ledger' => $original->ledger, 'reversal_of_id' => $original->id, 'posted_by' => $userId, 'stay_date' => $original->stay_date,
            'skip_tax' => true, 'tax_from' => $original,
        ] + $shift + self::originOf($original) + self::foreignOf($original, -1));
        $original->update(['reversed_by_id' => $out->id]);

        $total = (float) $original->amount;
        $amounts = [$first, round($total - $first, 2)];
        [$net1, $tax1, $lines1] = $this->taxParts($code, $first, $original, null);
        $lines2 = $original->taxes->map(function ($t) use ($lines1) {
            $l1 = collect($lines1)->firstWhere('tax_id', (int) $t->tax_id);

            return ['tax_id' => (int) $t->tax_id, 'rate' => (float) $t->rate, 'base' => round((float) $t->base_amount - ($l1['base'] ?? 0), 2),
                'amount' => round((float) $t->tax_amount - ($l1['amount'] ?? 0), 2)];
        })->all();
        $taxes = [[$net1, $tax1, $lines1], [round((float) $original->net_amount - $net1, 2), round((float) $original->tax_amount - $tax1, 2), $lines2]];
        $foreign = $original->foreign_amount !== null ? round((float) $original->foreign_amount * $first / $total, 2) : null;
        $parts = [];
        foreach ([0, 1] as $i) {
            $parts[] = $this->write($original->folio, $code, $amounts[$i], $i === 0 ? $q1 : $q2, $original->description, $extra[$i] + $shift + [
                'kind' => $original->kind, 'ledger' => $original->ledger, 'posted_by' => $userId, 'source' => $original->source, 'reference' => $original->reference,
                'stay_date' => $original->stay_date, 'reservation_night_id' => $original->reservation_night_id, 'outlet_id' => $original->outlet_id,
                'market_segment_id' => $original->market_segment_id, 'package_id' => $original->package_id, 'note' => $original->note,
                'rebate_code_id' => $original->rebate_code_id, 'discount_of_id' => $original->discount_of_id,
                'origin_reservation_id' => $original->origin_reservation_id, 'origin_folio_id' => $original->origin_folio_id, 'origin_profile_id' => $original->origin_profile_id,
                'tax_exemption_id' => $original->tax_exemption_id, 'tax_parts' => $taxes[$i],
                'foreign_currency' => $original->foreign_currency, 'foreign_unit_price' => $original->foreign_unit_price, 'exchange_rate' => $original->exchange_rate,
                'foreign_amount' => $foreign === null ? null : ($i === 0 ? $foreign : round((float) $original->foreign_amount - $foreign, 2)),
            ]);
        }

        return $parts;
    }

    private function write(Folio $folio, TransactionCode $code, float $amount, float $quantity, ?string $description, array $attributes): Posting
    {
        return DB::transaction(function () use ($folio, $code, $amount, $quantity, $description, $attributes) {
            if (! empty($attributes['idempotency_key'])) {
                $existing = Posting::query()->where('idempotency_key', $attributes['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }

            // Tek kilit sırası: rezervasyon → vardiya → folyo (çıkış da rezervasyonu folyodan önce kilitler)
            ReservationLock::rows([$folio->reservation_id, $attributes['origin_reservation_id'] ?? null]);
            if (! empty($attributes['cashier_shift_id'])) {
                CashierService::lockOpen((int) $attributes['cashier_shift_id']);   // HATA-65: kapanmakta olan vardiyaya kayıt düşmez
            }
            $locked = Folio::query()->whereKey($folio->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'open') {
                throw new PostingException(__('pms.err.folio_closed', ['folio' => $locked->folio_number]));
            }
            // HATA-106: otel satırı paylaşımlı kilitle; gece kapanışı başlarken bu kaydın bitmesini bekler, başladıysa kayıt reddedilir
            $property = Property::query()->whereKey($locked->property_id)->sharedLock()->firstOrFail();
            $businessDate = $property->current_business_date;
            NightAuditGate::assertPostingAllowed($property->id, $businessDate->toDateString());
            $closed = DB::table('pms_business_dates')->where('property_id', $property->id)
                ->where('business_date', $businessDate->toDateString())->where('status', 'closed')->exists();
            if ($closed) {
                throw new PostingException(__('pms.err.day_closed'));
            }

            $mirror = $attributes['tax_from'] ?? null;
            // SORU-13: muafiyet kapsamındaki koda vergi atılmaz; ters kayıt / aktarım aslının vergisini ve muafiyetini aynen taşır
            $exemption = $mirror ? $mirror->tax_exemption_id : app(TaxExemptionService::class)->applicable($locked, $code);
            $parts = $attributes['tax_parts'] ?? null;   // bölmede hesaplanmış [net, vergi, satırlar]
            [$net, $tax, $lines] = $parts ?? ($exemption && ! $mirror ? [$amount, 0.0, []]
                : $this->taxParts($code, $amount, $mirror, $businessDate, ! empty($attributes['amount_is_gross'])));
            if (! $mirror && ! $parts && abs($total = round($net + $tax, 2)) >= 0.005 && $total !== round($amount, 2)) {
                // FD-9: vergi hariç kodda folyoya net + vergi yazılır (döviz tutarı da aynı oranda)
                foreach (array_intersect(['foreign_amount', 'foreign_unit_price'], array_keys(array_filter($attributes, fn ($v) => $v !== null))) as $field) {
                    $attributes[$field] = round((float) $attributes[$field] * $total / $amount, 2);
                }
                $amount = $total;
            }
            unset($attributes['skip_tax'], $attributes['tax_from'], $attributes['tax_parts'], $attributes['amount_is_gross']);

            $posting = Posting::create(array_merge([
                'property_id' => $property->id,
                'business_date' => $businessDate->toDateString(),
                'folio_id' => $locked->id,
                'reservation_id' => $locked->reservation_id,
                'room_id' => $locked->reservation?->room_id,
                'transaction_code_id' => $code->id,
                'ledger' => 'guest',
                'description' => $description ?? $code->name,
                'quantity' => $quantity,
                'unit_price' => $quantity != 0 ? round($net / $quantity, 2) : 0,
                'gross_unit_price' => $quantity != 0 ? round($amount / $quantity, 2) : 0,
                'amount' => $amount,
                'net_amount' => $net,
                'tax_amount' => $tax,
                'tax_exemption_id' => $exemption,
                'source' => 'manual',
            ], $attributes));

            foreach ($lines as $line) {
                $posting->taxes()->create(['tax_id' => $line['tax_id'], 'rate' => $line['rate'], 'base_amount' => $line['base'], 'tax_amount' => $line['amount']]);
            }

            $locked->update(['balance' => round((float) $locked->balance + $amount, 2)]);
            $folio->setRawAttributes($locked->fresh()->getAttributes(), true);

            return $posting;
        }, self::ATTEMPTS);
    }

    /** @return array{0: float, 1: float, 2: array<int, array{tax_id:int, rate:float, base:float, amount:float}>} */
    private function taxParts(TransactionCode $code, float $amount, ?Posting $mirror, $date, bool $gross = false): array
    {
        if ($mirror) {
            $factor = (float) $mirror->amount != 0.0 ? $amount / (float) $mirror->amount : 0;
            $lines = $mirror->taxes->map(fn ($t) => [
                'tax_id' => $t->tax_id, 'rate' => (float) $t->rate, 'base' => round((float) $t->base_amount * $factor, 2), 'amount' => round((float) $t->tax_amount * $factor, 2),
            ])->all();

            return [round((float) $mirror->net_amount * $factor, 2), round((float) $mirror->tax_amount * $factor, 2), $lines];
        }
        if (in_array($code->type, self::UNTAXED_TYPES, true)) {
            return [$amount, 0.0, []];
        }
        $split = $this->taxes->split($code, abs($amount), $date, $gross);
        $sign = $amount < 0 ? -1 : 1;
        $lines = array_map(fn ($l) => array_merge($l, ['base' => $sign * $l['base'], 'amount' => $sign * $l['amount']]), $split['lines']);

        return [$sign * $split['net'], $sign * $split['tax'], $lines];
    }
}
