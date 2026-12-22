<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Reservations\Support\ReservationLock;
use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Core\Services\NumberSequenceService;
use Illuminate\Support\Facades\DB;

/**
 * Fatura (Fidelio Print Invoice): folyonun henüz faturalanmamış harcamaları faturaya girer (ters çevrilenler ve ters kayıtlar hariç),
 * kayıtlar faturaya bağlanır (tekrar faturalanmaz). Numara "invoice" serisinden boşluksuz alınır. Alıcı: folyonun ödeyeni ya da misafir,
 * vergi dairesi / no ve adres profilden; ekranda değiştirilebilir.
 * Otel kuralı: anlık (bireysel) müşterilerin faturası PMS'ten, cari hesapların (şirket / acenta / kaynak ödeyen ya da City Ledger ile
 * kapanan folyolar) faturası Logo'dan kesilir; böyle bir folyoda PMS faturası ancak bilerek ("yine de PMS'te kes") kesilir.
 */
class InvoiceService
{
    public function __construct(private readonly NumberSequenceService $numbers) {}

    /** @return array{name: string, tax_office: ?string, tax_number: ?string, address: ?string, profile_id: ?int} */
    public function defaultBillTo(Folio $folio): array
    {
        $profileId = $folio->payee_profile_id ?? $folio->reservation?->profile_id;
        $profile = $profileId ? DB::table('pms_profiles')->where('id', $profileId)->first() : null;
        $address = $profileId ? DB::table('pms_profile_addresses')->where('profile_id', $profileId)->orderByDesc('is_primary')->first() : null;

        return [
            'profile_id' => $profile?->id, 'name' => $profile?->display_name ?? (string) $folio->name,
            'tax_office' => $profile?->tax_office, 'tax_number' => $profile?->tax_number,
            'address' => $address ? trim(implode(', ', array_filter([$address->line1, $address->line2, trim(($address->postal_code ?? '').' '.($address->city ?? '')), $address->country_code]))) : null,
        ];
    }

    /**
     * Folyo cari hesaba mı gidiyor? (Faturası Logo'dan kesilir.) Ödeyen şirket / acenta / kaynak profili ya da folyoda City Ledger ödemesi.
     *
     * @return string|null neden (null: anlık müşteri, PMS'te kesilir)
     */
    public function accountReason(Folio $folio): ?string
    {
        $payee = $folio->payee_profile_id ? DB::table('pms_profiles')->where('id', $folio->payee_profile_id)->first(['type', 'display_name']) : null;
        if ($payee && in_array($payee->type, ['company', 'travel_agent', 'source'], true)) {
            return __('pms.invoice.reason_payee', ['name' => $payee->display_name]);
        }
        $cityLedger = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.folio_id', $folio->id)->whereNull('p.reversed_by_id')->whereNull('p.reversal_of_id')->where('t.payment_kind', 'city_ledger')->value('t.code');

        return $cityLedger ? __('pms.invoice.reason_city_ledger', ['code' => $cityLedger]) : null;
    }

    /** Faturalanacak kayıtlar. Kur farkı (550) satış değildir: faturaya girmez, yalnız folyoda kalır (HATA-121, Varsayılan (Suite8)). */
    public function pending(Folio $folio)
    {
        return DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            ->where('p.folio_id', $folio->id)->whereNull('p.invoice_id')->whereNull('p.reversed_by_id')->whereNull('p.reversal_of_id')
            ->whereNotIn('t.type', ['payment', 'deposit', 'paid_out'])->where('p.kind', '<>', 'exchange_difference')->orderBy('p.id')
            ->get(['p.id', 'p.transaction_code_id', 'p.description', 'p.stay_date', 'p.business_date', 'p.quantity', 'p.unit_price', 'p.amount', 'p.net_amount', 'p.tax_amount']);
    }

    /**
     * Suite8 "folio currency": basım dövizi ve kuru (1 döviz = kur × otel para birimi). Otel para birimi ya da boş → null. Kur, verilen
     * günün (yoksa öncesindeki son) folyo kuru (posting rate); kur yoksa hata.
     *
     * @return array{0: string, 1: float}|null
     */
    public static function printRate(int $propertyId, ?string $currency, ?string $date = null): ?array
    {
        $currency = strtoupper(trim((string) $currency));
        if ($currency === '' || $currency === Property::query()->whereKey($propertyId)->value('base_currency')) {
            return null;
        }
        $rate = (float) (app(ExchangeRateService::class)->current($propertyId, $currency, $date)?->posting_rate ?? 0);
        if ($rate <= 0) {
            throw new PostingException(__('pms.invoice.err_no_rate', ['currency' => $currency]));
        }

        return [$currency, $rate];
    }

    /** @param array{name: string, tax_office?: ?string, tax_number?: ?string, address?: ?string, profile_id?: ?int} $billTo */
    public function issue(Folio $folio, array $billTo, ?int $userId, bool $force = false, ?string $printCurrency = null): int
    {
        if (! $force && ($reason = $this->accountReason($folio))) {
            throw new PostingException(__('pms.invoice.logo_only', ['reason' => $reason]));
        }
        // Tutarlar otel para biriminde kalır; fatura basım dövizini ve kesildiği günün kurunu saklar (Suite8 folio currency)
        $print = self::printRate((int) $folio->property_id, $printCurrency);

        return DB::transaction(function () use ($folio, $billTo, $userId, $print) {
            ReservationLock::rows([$folio->reservation_id]);   // rezervasyon folyodan önce
            // HATA-64: aynı folyoya eşzamanlı iki fatura isteği sırayla işlenir; ikincisi kilit altında bekleyen kayıtları yeniden okur
            DB::table('pms_folios')->where('id', $folio->id)->lockForUpdate()->first();
            $lines = $this->pending($folio);
            if ($lines->isEmpty()) {
                throw new PostingException(__('pms.invoice.nothing'));
            }
            $property = Property::query()->findOrFail($folio->property_id);
            $paid = -(float) DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
                ->where('p.folio_id', $folio->id)->whereIn('t.type', ['payment', 'deposit'])->sum('p.amount');
            // Kur farkı faturada yok: ödemeden düşülür ki ödenen / kalan, fatura satırlarıyla tutarlı kalsın (HATA-121)
            $paid -= (float) DB::table('pms_postings')->where('folio_id', $folio->id)->where('kind', 'exchange_difference')
                ->whereNull('reversed_by_id')->whereNull('reversal_of_id')->sum('amount');
            // FD-12: folyonun ödemeleri önce daha önce kesilmiş (iade edilmemiş) faturaları kapatır; bu faturada yalnız kalanı görünür
            $paid -= (float) DB::table('pms_invoices')->where('folio_id', $folio->id)->where('type', 'invoice')->where('status', 'issued')->sum('total_gross');
            $id = DB::table('pms_invoices')->insertGetId([
                'property_id' => $property->id, 'invoice_number' => $this->numbers->next($property->id, 'invoice'), 'type' => 'invoice', 'status' => 'issued',
                'folio_id' => $folio->id, 'reservation_id' => $folio->reservation_id, 'bill_to_profile_id' => $billTo['profile_id'] ?? null,
                'bill_to_name' => mb_substr($billTo['name'], 0, 250), 'bill_to_tax_office' => $billTo['tax_office'] ?? null, 'bill_to_tax_number' => $billTo['tax_number'] ?? null,
                'bill_to_address' => isset($billTo['address']) ? mb_substr((string) $billTo['address'], 0, 500) : null,
                'business_date' => $property->current_business_date->toDateString(), 'issued_at' => now(), 'issued_by' => $userId, 'currency_code' => $property->base_currency,
                'total_net' => round($lines->sum('net_amount'), 2), 'total_tax' => round($lines->sum('tax_amount'), 2), 'total_gross' => round($lines->sum('amount'), 2),
                'total_paid' => round(max(0, $paid), 2), 'created_at' => now(), 'updated_at' => now(),
                'print_currency_code' => $print[0] ?? null, 'print_exchange_rate' => $print[1] ?? null,
            ] + self::exemptionSnapshot($lines->pluck('id')->all(), $billTo['profile_id'] ?? null));
            $taxes = DB::table('pms_posting_taxes as pt')->join('pms_taxes as x', 'x.id', '=', 'pt.tax_id')->whereIn('pt.posting_id', $lines->pluck('id'))
                ->get(['pt.posting_id', 'x.code', 'pt.rate', 'pt.base_amount', 'pt.tax_amount'])->groupBy('posting_id');
            foreach ($lines as $l) {
                DB::table('pms_invoice_lines')->insert([
                    'invoice_id' => $id, 'posting_id' => $l->id, 'transaction_code_id' => $l->transaction_code_id, 'description' => $l->description,
                    'stay_date' => $l->stay_date ?? $l->business_date, 'quantity' => $l->quantity, 'unit_price' => $l->unit_price,
                    'net_amount' => $l->net_amount, 'tax_amount' => $l->tax_amount, 'gross_amount' => $l->amount,
                    'tax_breakdown' => json_encode(($taxes[$l->id] ?? collect())->map(fn ($t) => ['code' => $t->code, 'rate' => (float) $t->rate, 'base' => (float) $t->base_amount, 'tax' => (float) $t->tax_amount])->values()),
                ]);
            }
            // Kayıtlar yalnız hâlâ faturasızsa sahiplenilir; sayı tutmazsa başka bir fatura araya girmiştir → işlem geri alınır
            $claimed = DB::table('pms_postings')->whereIn('id', $lines->pluck('id'))->whereNull('invoice_id')->update(['invoice_id' => $id]);
            if ($claimed !== $lines->count()) {
                throw new PostingException(__('pms.invoice.nothing'));
            }

            return $id;
        });
    }

    /**
     * Credit Bill (Suite8): kesilmiş faturayı iade faturasıyla kapatır. İade faturası kendi seri numarasını alır (credit_note), satırları
     * orijinalin eksisidir ve orijinale bağlıdır (credit_note_for_id); orijinal "iptal" olur, kayıtları serbest kalır — yeniden düzeltilebilir,
     * aktarılabilir ve yeniden faturalanabilir. Cari hesaba (A/R) aktarılmış fatura önce oradan geri alınmalıdır.
     */
    /**
     * HATA-81: faturanın muafiyet notu, kesildiği andaki hâliyle: kayıtların muafiyetleri (kod, ad, fatura notu) ve alıcının belge numarası.
     *
     * @param  list<int>  $postingIds
     * @return array{tax_exemptions: ?string, tax_exemption_number: ?string}
     */
    public static function exemptionSnapshot(array $postingIds, ?int $billToProfileId): array
    {
        $rows = $postingIds ? DB::table('pms_postings as p')->join('pms_tax_exemptions as e', 'e.id', '=', 'p.tax_exemption_id')->whereIn('p.id', $postingIds)
            ->distinct()->orderBy('e.code')->get(['e.code', 'e.name', 'e.invoice_note']) : collect();
        if ($rows->isEmpty()) {
            return ['tax_exemptions' => null, 'tax_exemption_number' => null];
        }

        return ['tax_exemptions' => json_encode($rows->map(fn ($r) => (array) $r)->values()->all(), JSON_UNESCAPED_UNICODE),
            'tax_exemption_number' => $billToProfileId ? DB::table('pms_profiles')->where('id', $billToProfileId)->value('tax_exemption_number') : null];
    }

    public function credit(int $invoiceId, ?int $userId, ?int $reasonCodeId = null): int
    {
        return DB::transaction(function () use ($invoiceId, $userId, $reasonCodeId) {
            $inv = DB::table('pms_invoices')->where('id', $invoiceId)->lockForUpdate()->first();
            if (! $inv || $inv->type !== 'invoice' || $inv->status !== 'issued') {
                throw new PostingException(__('pms.invoice.err_credit_status'));
            }
            if (DB::table('pms_ar_invoices')->where('invoice_id', $inv->id)->where('status', '<>', 'reversed')->exists()) {
                throw new PostingException(__('pms.invoice.err_credit_ar'));
            }
            $property = Property::query()->findOrFail($inv->property_id);
            // İade faturası kendi serisinden numara alır; fatura numaralarıyla karışmasın diye ön ekli (Ayarlar → Numara serileri'nden değiştirilebilir)
            if (! DB::table('pms_number_sequences')->where('property_id', $inv->property_id)->where('type', 'credit_note')->exists()) {
                DB::table('pms_number_sequences')->insert(['property_id' => $inv->property_id, 'type' => 'credit_note', 'prefix' => 'IF', 'next_number' => 1,
                    'padding' => 6, 'current_year' => (int) now()->format('Y'), 'created_at' => now(), 'updated_at' => now()]);
            }
            $id = DB::table('pms_invoices')->insertGetId([
                'property_id' => $inv->property_id, 'invoice_number' => $this->numbers->next($inv->property_id, 'credit_note'), 'type' => 'credit_note',
                'status' => 'issued', 'folio_id' => $inv->folio_id, 'reservation_id' => $inv->reservation_id, 'bill_to_profile_id' => $inv->bill_to_profile_id,
                'bill_to_name' => $inv->bill_to_name, 'bill_to_tax_office' => $inv->bill_to_tax_office, 'bill_to_tax_number' => $inv->bill_to_tax_number,
                'bill_to_address' => $inv->bill_to_address, 'business_date' => $property->current_business_date->toDateString(), 'issued_at' => now(),
                'issued_by' => $userId, 'currency_code' => $inv->currency_code, 'total_net' => -(float) $inv->total_net, 'total_tax' => -(float) $inv->total_tax,
                'total_gross' => -(float) $inv->total_gross, 'total_paid' => 0, 'credit_note_for_id' => $inv->id, 'created_at' => now(), 'updated_at' => now(),
                'tax_exemptions' => $inv->tax_exemptions, 'tax_exemption_number' => $inv->tax_exemption_number,   // HATA-81: aslının notu
                'print_currency_code' => $inv->print_currency_code, 'print_exchange_rate' => $inv->print_exchange_rate,   // aslının dövizi ve kuruyla
            ]);
            foreach (DB::table('pms_invoice_lines')->where('invoice_id', $inv->id)->orderBy('id')->get() as $l) {
                $breakdown = array_map(fn ($t) => ['code' => $t['code'] ?? null, 'rate' => (float) $t['rate'], 'base' => -(float) $t['base'], 'tax' => -(float) $t['tax']],
                    json_decode((string) $l->tax_breakdown, true) ?: []);
                DB::table('pms_invoice_lines')->insert([
                    'invoice_id' => $id, 'posting_id' => $l->posting_id, 'transaction_code_id' => $l->transaction_code_id, 'description' => $l->description,
                    'stay_date' => $l->stay_date, 'quantity' => $l->quantity, 'unit_price' => $l->unit_price, 'net_amount' => -(float) $l->net_amount,
                    'tax_amount' => -(float) $l->tax_amount, 'gross_amount' => -(float) $l->gross_amount, 'tax_breakdown' => json_encode($breakdown),
                ]);
            }
            DB::table('pms_invoices')->where('id', $inv->id)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $userId,
                'cancel_reason_code_id' => $reasonCodeId, 'updated_at' => now()]);
            DB::table('pms_postings')->where('invoice_id', $inv->id)->update(['invoice_id' => null]);

            return $id;
        });
    }

    /** KDV oranına göre toplam (fatura altı). @return list<array{rate: float, base: float, tax: float}> */
    public function taxSummary(int $invoiceId): array
    {
        $rows = [];
        foreach (DB::table('pms_invoice_lines')->where('invoice_id', $invoiceId)->get(['tax_breakdown', 'net_amount', 'tax_amount']) as $line) {
            $parts = json_decode((string) $line->tax_breakdown, true) ?: [['rate' => 0.0, 'base' => (float) $line->net_amount, 'tax' => (float) $line->tax_amount]];
            foreach ($parts as $part) {
                $key = number_format((float) $part['rate'], 2, '.', '');
                $rows[$key] ??= ['rate' => (float) $part['rate'], 'base' => 0.0, 'tax' => 0.0];
                $rows[$key]['base'] += (float) $part['base'];
                $rows[$key]['tax'] += (float) $part['tax'];
            }
        }
        ksort($rows, SORT_NUMERIC);

        return array_values(array_map(fn ($r) => ['rate' => $r['rate'], 'base' => round($r['base'], 2), 'tax' => round($r['tax'], 2)], $rows));
    }
}
