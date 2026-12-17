<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\NumberSequenceService;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Hediye çeki / voucher (Suite8 Voucher Management).
 *  - Tür: kod, ad, numara öneki, ödeme kodu (payment_kind voucher), varsayılan tutar, geçerlilik günü.
 *  - Çek kesilir (numara: önek + sıra ya da elle), alıcı profil / ad, tutar, para birimi, son geçerlilik.
 *  - Folyoda türün ödeme koduyla ödeme alınırken çek numarası istenir: etkin, süresi geçmemiş, aynı tür ve para birimi, tutar çekten
 *    büyük değil. Çek tek kullanımlıktır ("kullanıldı"); ödeme kaydı çevrilince çek yeniden etkin olur.
 *  - Süresi geçen çek "süresi doldu" görünür (iş gününe göre), kullanılamaz. İptal nedenle, yalnız etkin çekte.
 */
class VoucherService
{
    public function __construct(private readonly NumberSequenceService $numbers) {}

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
                $number = $type->barcode_prefix.$this->numbers->next($propertyId, 'voucher');
            }
            if (DB::table('pms_vouchers')->where('property_id', $propertyId)->where('number', $number)->exists()) {
                throw new RuntimeException(__('pms.vch.err_number', ['number' => $number]));
            }
            $bd = CarbonImmutable::parse(Property::query()->whereKey($propertyId)->value('current_business_date'));
            $until = $data['valid_until'] ?? ($type->valid_days ? $bd->addDays((int) $type->valid_days)->toDateString() : null);
            $values = ['property_id' => $propertyId, 'voucher_type_id' => $type->id, 'number' => $number, 'amount' => round((float) $data['amount'], 2),
                'currency_code' => $data['currency_code'], 'issued_to_profile_id' => $data['issued_to_profile_id'] ?? null,
                'issued_to_name' => $data['issued_to_name'] ?? null, 'note' => $data['note'] ?? null, 'issued_at' => now(), 'valid_until' => $until,
                'status' => 'active', 'issued_by' => $userId, 'created_at' => now(), 'updated_at' => now()];
            $id = DB::table('pms_vouchers')->insertGetId($values);
            Audit::record('voucher', $id, 'created', null, $values, null, $propertyId);

            return $id;
        });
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
