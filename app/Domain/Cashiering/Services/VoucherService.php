<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\NumberSequenceService;
use App\Domain\Rates\Models\TransactionCode;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Hediye çeki / voucher (Suite8 Voucher Management).
 *  - Tür: kod, ad, numara öneki, ödeme kodu (payment_kind voucher), varsayılan tutar, geçerlilik günü.
 *  - Çek kesilir (numara: türün öneki + türün kendi sayacı ya da elle; Suite8'deki gibi her türün ayrı sırası vardır), alıcı profil / ad, tutar, para birimi, son geçerlilik.
 *  - Folyoda türün ödeme koduyla ödeme alınırken çek numarası istenir: etkin, süresi geçmemiş, aynı tür ve para birimi, tutar çekten
 *    büyük değil. Çek tek kullanımlıktır ("kullanıldı"); ödeme kaydı çevrilince çek yeniden etkin olur.
 *  - Süresi geçen çek "süresi doldu" görünür (iş gününe göre), kullanılamaz. İptal nedenle, yalnız etkin çekte.
 *  - Satış (muhasebe onayı bekleyen varsayılan): bedel passer-by folyosuna gelir olmayan yükümlülük koduyla (türün satış kodu, yoksa
 *    907 Voucher sold: internal, KDV'siz) ve ödemeyle kaydedilir, folyo kapanır. Gelir çek kullanılınca asıl hizmet kodunda oluşur.
 *    Ücretsiz (promosyon) çekte tahsilat yapılmaz.
 */
class VoucherService
{
    /** Varsayılan satış (yükümlülük) kodu. */
    public const SALE_CODE = '907';

    public function __construct(private readonly NumberSequenceService $numbers, private readonly PostingService $postings) {}

    /** @param array{voucher_type_id: int, number?: ?string, amount: float, currency_code: string, issued_to_profile_id?: ?int, issued_to_name?: ?string, valid_until?: ?string, note?: ?string} $data */
    public function issue(int $propertyId, array $data, ?int $userId): int
    {
        $type = DB::table('pms_voucher_types')->where('property_id', $propertyId)->where('id', $data['voucher_type_id'])->where('is_active', true)->first()
            ?? throw new RuntimeException(__('pms.vch.err_type'));
        if ((float) $data['amount'] <= 0) {
            throw new RuntimeException(__('pms.vch.err_amount'));
        }

        return DB::transaction(function () use ($propertyId, $data, $type, $userId) {
            $number = strtoupper(trim((string) ($data['number'] ?? '')));
            if ($number === '') {
                $number = $this->nextNumber($propertyId, $type);
            }
            if (DB::table('pms_vouchers')->where('property_id', $propertyId)->where('number', $number)->exists()) {
                throw new RuntimeException(__('pms.vch.err_number', ['number' => $number]));
            }
            $bd = CarbonImmutable::parse(Property::query()->whereKey($propertyId)->value('current_business_date'));
            $until = $data['valid_until'] ?? ($type->valid_days ? $bd->addDays((int) $type->valid_days)->toDateString() : null);
            $values = ['property_id' => $propertyId, 'voucher_type_id' => $type->id, 'number' => $number, 'amount' => round((float) $data['amount'], 2),
                'currency_code' => $data['currency_code'], 'issued_to_profile_id' => $data['issued_to_profile_id'] ?? null,
                'issued_to_name' => $data['issued_to_name'] ?? null, 'note' => $data['note'] ?? null, 'issued_at' => now(), 'valid_until' => $until,
                'status' => 'active', 'is_complimentary' => ! empty($data['is_complimentary']), 'issued_by' => $userId, 'created_at' => now(), 'updated_at' => now()];
            $id = DB::table('pms_vouchers')->insertGetId($values);
            Audit::record('voucher', $id, 'created', null, $values, null, $propertyId);

            return $id;
        });
    }

    /**
     * Çekin bedelini tahsil eder: passer-by folyosu açılır, satış kodu (yükümlülük) ve ödeme yazılır, folyo kapanır. Kasa vardiyası zorunlu.
     * Ücretsiz çekte ve otelin ana para birimi dışındaki çekte yapılmaz.
     */
    public function sell(int $voucherId, TransactionCode $paymentCode, int $userId, int $shiftId): Folio
    {
        return DB::transaction(function () use ($voucherId, $paymentCode, $userId, $shiftId) {
            $v = DB::table('pms_vouchers')->lockForUpdate()->find($voucherId);
            $property = Property::query()->findOrFail($v->property_id);
            if ($v->is_complimentary) {
                throw new RuntimeException(__('pms.vch.err_sell_free'));
            }
            if ($v->sale_posting_id) {
                throw new RuntimeException(__('pms.vch.err_sold'));
            }
            if ($v->currency_code !== $property->base_currency) {
                throw new RuntimeException(__('pms.vch.err_sell_currency', ['currency' => $property->base_currency]));
            }
            if ($paymentCode->type !== 'payment' || in_array($paymentCode->payment_kind, ['voucher', 'city_ledger'], true)) {
                throw new RuntimeException(__('pms.vch.err_sell_payment'));
            }
            $saleCodeId = DB::table('pms_voucher_types')->where('id', $v->voucher_type_id)->value('sale_transaction_code_id') ?: self::ensureSaleCode($property->id);
            $bd = $property->current_business_date->toDateString();
            $folio = Folio::create([
                'property_id' => $property->id, 'folio_number' => $this->numbers->next($property->id, 'folio'), 'type' => 'passer_by', 'window' => 1, 'status' => 'open',
                'name' => mb_substr(__('pms.vch.document').' '.$v->number.($v->issued_to_name ? ' — '.$v->issued_to_name : ''), 0, 100),
                'valid_from' => $bd, 'valid_until' => $bd, 'actual_from' => $bd, 'opened_business_date' => $bd, 'opened_by' => $userId,
            ]);
            $sale = $this->postings->charge($folio, TransactionCode::query()->findOrFail($saleCodeId), (float) $v->amount, 1, 'Voucher '.$v->number,
                ['posted_by' => $userId, 'no_routing' => true, 'reference' => $v->number, 'amount_is_gross' => true]);
            $this->postings->payment($folio, $paymentCode, (float) $v->amount, $paymentCode->name.' — Voucher '.$v->number,
                ['posted_by' => $userId, 'cashier_shift_id' => $shiftId, 'reference' => $v->number]);
            $folio->refresh()->update(['status' => 'closed', 'closed_business_date' => $bd, 'closed_by' => $userId, 'actual_until' => $bd]);
            DB::table('pms_vouchers')->where('id', $v->id)->update(['sale_folio_id' => $folio->id, 'sale_posting_id' => $sale->id, 'updated_at' => now()]);
            Audit::record('voucher', (int) $v->id, 'updated', null, ['sale_folio' => $folio->folio_number, 'payment_code' => $paymentCode->code], 'sold', (int) $v->property_id);

            return $folio;
        });
    }

    /** Türün sayaç anahtarı (pms_number_sequences.type). */
    public static function sequenceType(int $typeId): string
    {
        return 'voucher_type:'.$typeId;
    }

    /**
     * Türün sıradaki numarası (önek + sayaç). Sayaç ilk kullanımda eski ortak 'voucher' sayacının kaldığı yerden başlar, böylece
     * önceden kesilmiş numaralarla çakışmaz; elle kesilmiş ya da sayaç geri alınmış numara atlanır.
     */
    public function nextNumber(int $propertyId, object $type): string
    {
        self::ensureSequence($propertyId, (int) $type->id);
        for ($i = 0; $i < 1000; $i++) {
            $number = strtoupper((string) $type->barcode_prefix).$this->numbers->next($propertyId, self::sequenceType((int) $type->id));
            if (! DB::table('pms_vouchers')->where('property_id', $propertyId)->where('number', $number)->exists()) {
                return $number;
            }
        }
        throw new RuntimeException(__('pms.vch.err_number', ['number' => $number]));
    }

    /** Türün sıradaki sayaç değeri (ekranda gösterilir). */
    public static function nextCounter(int $propertyId, int $typeId): int
    {
        return (int) (DB::table('pms_number_sequences')->where('property_id', $propertyId)->where('type', self::sequenceType($typeId))->value('next_number')
            ?? DB::table('pms_number_sequences')->where('property_id', $propertyId)->where('type', 'voucher')->value('next_number') ?? 1);
    }

    /** Türün sayacını ayarlar (Ayarlar → Hediye Çeki Türleri). */
    public static function setCounter(int $propertyId, int $typeId, int $next): void
    {
        self::ensureSequence($propertyId, $typeId);
        DB::table('pms_number_sequences')->where('property_id', $propertyId)->where('type', self::sequenceType($typeId))
            ->update(['next_number' => max(1, $next), 'updated_at' => now()]);
    }

    private static function ensureSequence(int $propertyId, int $typeId): void
    {
        $global = DB::table('pms_number_sequences')->where('property_id', $propertyId)->where('type', 'voucher')->first(['next_number', 'padding']);
        DB::table('pms_number_sequences')->insertOrIgnore(['property_id' => $propertyId, 'type' => self::sequenceType($typeId),
            'next_number' => (int) ($global->next_number ?? 1), 'padding' => (int) ($global->padding ?? 6), 'reset_yearly' => false,
            'current_year' => (int) substr((string) (DB::table('pms_properties')->where('id', $propertyId)->value('current_business_date') ?? now()->toDateString()), 0, 4),
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** Satış (yükümlülük) kodu yoksa açılır: internal, gelir kovası yok, vergisiz, elle kayıt yok. */
    public static function ensureSaleCode(int $propertyId): int
    {
        $id = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->where('code', self::SALE_CODE)->value('id');
        if ($id) {
            return (int) $id;
        }
        $group = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->whereIn('code', ['993', '990', '980'])->orderByDesc('code')->value('group_id')
            ?? DB::table('pms_transaction_code_groups')->where('property_id', $propertyId)->orderByDesc('code')->value('id');

        return (int) DB::table('pms_transaction_codes')->insertGetId(['property_id' => $propertyId, 'group_id' => $group, 'code' => self::SALE_CODE,
            'name' => 'Voucher sold', 'type' => 'internal', 'revenue_bucket' => null, 'manual_post_allowed' => false,
            'is_tax_inclusive' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Ödemede kullanılacak çek: kilitli okunur ve doğrulanır (ödeme kaydıyla aynı işlemde çağrılır).
     *
     * @param  float  $amount  çekin para biriminde ödenen tutar
     */
    public function forPayment(int $propertyId, int $transactionCodeId, string $number, float $amount, string $currency): object
    {
        $voucher = DB::table('pms_vouchers as v')->join('pms_voucher_types as t', 't.id', '=', 'v.voucher_type_id')->where('v.property_id', $propertyId)
            ->where('v.number', strtoupper(trim($number)))->lockForUpdate()->first(['v.*', 't.transaction_code_id']);
        if (! $voucher) {
            throw new PostingException(__('pms.vch.err_not_found', ['number' => $number]));
        }
        if ((int) $voucher->transaction_code_id !== $transactionCodeId) {
            throw new PostingException(__('pms.vch.err_code'));
        }
        if ($this->status($voucher) !== 'active') {
            throw new PostingException(__('pms.vch.err_status', ['number' => $voucher->number, 'status' => __('pms.vch.statuses.'.$this->status($voucher))]));
        }
        if ($voucher->currency_code !== $currency) {
            throw new PostingException(__('pms.vch.err_currency', ['currency' => $voucher->currency_code]));
        }
        if ($amount <= 0 || $amount > (float) $voucher->amount + 0.005) {
            throw new PostingException(__('pms.vch.err_over', ['amount' => number_format((float) $voucher->amount, 2, ',', '.').' '.$voucher->currency_code]));
        }

        return $voucher;
    }

    public function markUsed(object $voucher, int $postingId, float $amount, ?int $userId): void
    {
        $values = ['status' => 'used', 'used_posting_id' => $postingId, 'used_amount' => round($amount, 2), 'used_at' => now(), 'used_by' => $userId, 'updated_at' => now()];
        DB::table('pms_vouchers')->where('id', $voucher->id)->update($values);
        Audit::record('voucher', (int) $voucher->id, 'status_changed', ['status' => $voucher->status], $values, null, (int) $voucher->property_id);
    }

    /** Ters kayıt kancası (PostingService::reverse): çekle alınan ödeme (ya da aktarılmış kopyası) çevrilince çek yeniden etkin olur. */
    public function onPostingReversed(int $postingId, ?int $userId): void
    {
        $id = $postingId;
        for ($i = 0; $i < 10 && $id; $i++) {   // aktarım zinciri: kopyadan asıl ödemeye
            $voucher = DB::table('pms_vouchers')->where('used_posting_id', $id)->where('status', 'used')->lockForUpdate()->first();
            if ($voucher) {
                $values = ['status' => 'active', 'used_posting_id' => null, 'used_amount' => null, 'used_at' => null, 'used_by' => null, 'updated_at' => now()];
                DB::table('pms_vouchers')->where('id', $voucher->id)->update($values);
                Audit::record('voucher', (int) $voucher->id, 'status_changed', ['status' => 'used', 'used_posting_id' => $voucher->used_posting_id],
                    $values, 'reversal', (int) $voucher->property_id);

                return;
            }
            $id = (int) Posting::query()->whereKey($id)->value('transfer_from_id');
        }
    }

    public function cancel(object $voucher, string $reason, ?int $userId): void
    {
        if ($voucher->status !== 'active') {
            throw new RuntimeException(__('pms.vch.err_status', ['number' => $voucher->number, 'status' => __('pms.vch.statuses.'.$this->status($voucher))]));
        }
        $values = ['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => mb_substr($reason, 0, 200), 'updated_at' => now()];
        DB::table('pms_vouchers')->where('id', $voucher->id)->where('status', 'active')->update($values);
        Audit::record('voucher', (int) $voucher->id, 'status_changed', ['status' => 'active'], $values, $reason, (int) $voucher->property_id);
    }

    /** Görünen durum: etkin çekin son günü iş gününden önceyse "süresi doldu". */
    public function status(object $voucher): string
    {
        if ($voucher->status === 'active' && $voucher->valid_until) {
            $bd = (string) Property::query()->whereKey($voucher->property_id)->value('current_business_date');
            if (CarbonImmutable::parse($voucher->valid_until)->lt(CarbonImmutable::parse($bd))) {
                return 'expired';
            }
        }

        return (string) $voucher->status;
    }
}
