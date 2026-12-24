<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Cashiering\Services\TaxExemptionService;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\TaxCalculator;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\PolicyActions;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * İptal / no-show cezası (Suite8 Cancellation Policy, SORU-19/1). Politika: rezervasyonun kendi iptal politikası, yoksa fiyat kodununki.
 * Kural "gelişten N gün önce, saat SS:DD" ile bir son an tanımlar (saat boşsa günün başı); iptal o andan sonraysa kural geçerlidir.
 * Birden çok kural geçerliyse son anı en geç olan (gelişe en yakın) uygulanır. No-show yalnız "no-show'da da geçerli" kurallara bakar.
 * Ceza: ilk N gecenin tutarı, konaklama tutarının yüzdesi ya da sabit tutar (otel para biriminde).
 *
 * Folyoya yazma ayrıdır (post): 1. pencereye, ayarlardaki ceza departman koduyla (yoksa ilk no-show kodu, Fidelio 105 Room No-Show).
 */
class CancellationPenaltyService
{
    public const TYPES = ['nights', 'percent', 'amount'];

    public const SOURCES = ['cancellation' => 'cancellation_penalty', 'no_show' => 'no_show_penalty'];

    public function policyId(Reservation $reservation): ?int
    {
        $id = $reservation->cancellation_policy_id
            ?: DB::table('pms_rate_codes')->where('id', $reservation->rate_code_id)->value('cancellation_policy_id');

        return $id ? (int) $id : null;
    }

    /**
     * amount = folyoya yazılacak tutar. Gece tutarları vergi dahildir; ceza da vergi dahil tutardır ve ceza kodunun ayarı ne olursa olsun
     * aynen yazılır (vergi içinden ayrılır; HATA-145: vergi hariç kodda vergi ikinci kez eklenmez). Sabit tutar da vergi dahildir.
     *
     * @return array{amount: float, currency: string, policy: string, rule: string, rule_id: int}|null politika ya da geçerli kural yoksa null
     */
    public function penalty(Reservation $reservation, bool $noShow = false, ?CarbonImmutable $at = null): ?array
    {
        $policyId = $this->policyId($reservation);
        if (! $policyId) {
            return null;
        }
        $policy = DB::table('pms_cancellation_policies')->where('id', $policyId)->first(['code', 'name']);
        $property = Property::query()->findOrFail($reservation->property_id);
        $at ??= CarbonImmutable::parse($property->current_business_date->toDateString().' '.now()->format('H:i:s'));
        $arrival = CarbonImmutable::parse($reservation->arrival_date->toDateString());

        $rule = DB::table('pms_cancellation_policy_rules')->where('policy_id', $policyId)
            ->when($noShow, fn ($q) => $q->where('applies_to_no_show', true))->get()
            ->map(function ($r) use ($arrival) {
                $r->deadline = $arrival->subDays((int) $r->days_before_arrival)->setTimeFromTimeString($r->hour ? substr((string) $r->hour, 0, 8) : '00:00:00');

                return $r;
            })
            ->filter(fn ($r) => $noShow || $at->gte($r->deadline))
            ->sortByDesc(fn ($r) => $r->deadline->getTimestamp())->first();
        if (! $rule) {
            return null;
        }
        ['amounts' => $nights, 'missing' => $missing] = $this->nightAmounts($reservation, $at->toDateString());
        $missing = in_array($rule->penalty_type, ['nights', 'percent'], true) ? $missing : '';
        $amount = match ($rule->penalty_type) {
            'nights' => $nights->take(max(0, (int) round((float) $rule->penalty_value)))->sum(),
            'percent' => $nights->sum() * (float) $rule->penalty_value / 100,
            default => (float) $rule->penalty_value,
        };

        return [
            'amount' => round($amount, 2), 'currency' => $property->base_currency, 'policy' => trim($policy->code.' '.$policy->name), 'rule_id' => (int) $rule->id,
            'rule' => __('pms.pol.rule_text', ['days' => (int) $rule->days_before_arrival, 'hour' => $rule->hour ? substr((string) $rule->hour, 0, 5) : '00:00',
                'penalty' => $this->penaltyText($rule->penalty_type, (float) $rule->penalty_value, $property->base_currency)])
                .($missing !== '' ? ' — '.__('pms.pol.no_rate', ['currency' => $missing]) : ''),
        ];
    }

    /**
     * Gecelerin otel para birimindeki tutarları (sırayla) ve kuru olmayan dövizler. Erken geliş / geç ayrılış ücreti de bunu kullanır.
     *
     * @return array{amounts: Collection<int, float>, missing: string}
     */
    public function nightAmounts(Reservation $reservation, string $date): array
    {
        // HATA-102: etkin rezervasyonda kısaltmada kalan ön faturalı (iptal) geceler sayılmaz; iptal / no-show rezervasyonun bütün geceleri iptaldir
        $nights = DB::table('pms_reservation_nights')->where('reservation_id', $reservation->id)
            ->when(! in_array($reservation->status, ['cancelled', 'no_show'], true), fn ($q) => $q->where('status', '<>', 'cancelled'))
            ->orderBy('stay_date')->get(['amount', 'currency_code', 'stay_date', 'status', 'exchange_rate']);
        // FD-11: ceza otel para birimindedir; dövizli gece rezervasyonun sözleşme kuruyla çevrilir (ContractExchangeRate; sözleşmesizde
        // cezanın günündeki kur). Kuru girilmemiş gece hesaba girmez ve kural metninde yazar
        $rates = $nights->map(fn ($n) => ContractExchangeRate::rate($reservation, $n->currency_code, $date, $n));

        return ['amounts' => $nights->map(fn ($n, $i) => round((float) $n->amount * (float) $rates[$i], 2)),
            'missing' => $nights->filter(fn ($n, $i) => $rates[$i] === null)->pluck('currency_code')->unique()->implode(', ')];
    }

    /** Ceza folyoda vergili mi (pencerede "vergi dahil" yazar): kodun vergisi var ve rezervasyon bu koddan muaf değil. */
    public function taxIncluded(Reservation $reservation): bool
    {
        $code = $this->code((int) $reservation->property_id);

        return $code && ! app(TaxExemptionService::class)->applicable($this->guestFolio($reservation), $code)
            && app(TaxCalculator::class)->split($code, 100, Property::query()->findOrFail($reservation->property_id)->current_business_date)['tax'] > 0;
    }

    /** Yalnız vergi / muafiyet hesabı için; pencere açmaz. */
    private function guestFolio(Reservation $reservation): Folio
    {
        return (new Folio)->forceFill(['property_id' => $reservation->property_id, 'reservation_id' => $reservation->id, 'window' => 1]);
    }

    public function penaltyText(string $type, float $value, string $currency): string
    {
        $num = rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');

        return match ($type) {
            'nights' => __('pms.pol.penalty_nights', ['n' => $num]),
            'percent' => '%'.$num,
            default => $num.' '.$currency,
        };
    }

    /**
     * Cezayı rezervasyonun 1. penceresine yazar. $computed hesaplanan tutardır: kullanıcı değiştirdiyse (ya da sıfırladıysa) neden zorunludur
     * ve denetim kaydına ikisi birlikte yazılır. Tutar vergi dahildir, folyoya aynen geçer. Tutar 0 ise kayıt atılmaz, yalnız denetim kaydı kalır.
     *
     * @param  'cancellation'|'no_show'  $type
     * @param  ?string  $via  kayıt nereden geldi (ör. 'api': Web API iptali); denetim kaydına ve kaydın notuna yazılır
     * @param  ?string  $note  folyo kaydının notu (yoksa neden ya da via)
     */
    public function post(Reservation $reservation, string $type, float $amount, ?float $computed, ?int $userId = null, ?string $reason = null, ?string $via = null, ?string $note = null): ?Posting
    {
        $amount = round($amount, 2);
        $changed = $computed === null || round($computed, 2) !== $amount;
        if ($changed && trim((string) $reason) === '') {
            throw new ReservationException(__('pms.pol.err_reason'));
        }
        if ($amount < 0) {
            throw new ReservationException(__('pms.pol.err_negative'));
        }
        $posting = null;
        // HATA-118: aynı rezervasyona ceza iki kez yazılmaz (geri alınıp yeniden iptal edilen rezervasyon; geçerli iptal / no-show cezası varsa)
        if ($amount > 0 && $this->livePostings($reservation)->isNotEmpty()) {
            Audit::record('reservation', $reservation->id, $type.'_penalty_exists', null, ['amount' => $amount], null, $reservation->property_id);

            return null;
        }
        if ($amount > 0) {
            $code = $this->code((int) $reservation->property_id);
            if (! $code) {
                throw new ReservationException(__('pms.pol.err_no_code'));
            }
            $folio = app(FolioService::class)->window($reservation, 1);
            // Suite8 Policies 6 "Posting Text" (boş = varsayılan metin)
            $text = PolicyActions::text((int) $reservation->property_id, $type) ?? __('pms.pol.posting_'.$type, ['no' => $reservation->confirmation_number]);
            $posting = app(PostingService::class)->charge($folio, $code, $amount, 1, $text, [
                'source' => self::SOURCES[$type], 'posted_by' => $userId, 'note' => $note ? mb_substr($note, 0, 500) : ($changed ? $reason : ($via ? 'via '.$via : null)), 'no_rebate' => true, 'no_routing' => true,
                'amount_is_gross' => true,   // tutar ekrandaki gibi folyo toplamıdır (vergi dahil)
            ]);
        }
        Audit::record('reservation', $reservation->id, $type.'_penalty', $changed ? ['computed' => $computed] : null,
            ['amount' => $amount, 'posting' => $posting?->id] + ($via ? ['via' => $via] : []), $changed ? $reason : null, $reservation->property_id);

        return $posting;
    }

    /**
     * Rezervasyonda geçerli (çevrilmemiş) ceza kayıtları. Başka pencereye / hesaba aktarılan ya da bölünen ceza izlenir (aktarımda
     * kaynak kayıt ters kayıtla kapanır, kopyanın source alanı boştur); düzeltmeyle çevrilmiş ceza geçersizdir. Döner: geçerli kopyalar.
     *
     * @param  list<'cancellation'|'no_show'>  $types
     * @return Collection<int, Posting>
     */
    public function livePostings(Reservation $reservation, array $types = ['cancellation', 'no_show']): Collection
    {
        $ids = DB::table('pms_postings as p')->join('pms_folios as f', 'f.id', '=', 'p.folio_id')->where('f.reservation_id', $reservation->id)
            ->whereIn('p.source', array_map(fn ($t) => self::SOURCES[$t], $types))->where('p.amount', '>', 0)->whereNull('p.reversal_of_id')->pluck('p.id');
        $live = Posting::query()->whereIn('id', $ids)->get()->flatMap(fn (Posting $p) => $p->lineage())->whereNull('reversed_by_id')->pluck('id');

        return Posting::query()->whereIn('id', $live)->orderBy('id')->get();
    }

    /** Ceza departman kodu: Rezervasyon seçenekleri → Politikalar (Genel ayarlar → Billing'de de) → ceza kodu; yoksa ilk etkin no-show kodu. */
    public function code(int $propertyId): ?TransactionCode
    {
        $setting = GlobalSettings::value($propertyId, 'billing', 'penalty_transaction_code');
        // Seçilebilir kodlar ayar ekranındaki liste ve doğrulamayla aynı kural (GlobalSettings::codeRule): etkin, ödeme / depozito kodu değil
        $query = fn () => GlobalSettings::codeRule(TransactionCode::query()->where('property_id', $propertyId), 'penalty_transaction_code');

        return ($setting ? $query()->where('code', $setting)->first() : null)
            ?? $query()->where('is_no_show', true)->orderByRaw('CAST(code AS UNSIGNED)')->first();
    }
}
