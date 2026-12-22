<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Elle no-show (Fidelio No Show): misafiri gelmeyen kesin / opsiyon rezervasyonu resepsiyon no-show yapar. Ücreti her seferinde personel
 * belirler: ilk gecenin ya da konaklamanın yüzdesi, düz tutar ya da ücretsiz. Politika varsa tutarı öneridir; sapınca neden zorunludur ve
 * iptaldeki yetki (reservations.cancel_penalty) aranır. Bütün tutarlar otel para biriminde ve vergi dahildir (folyo toplamı).
 * Karar no_show_fee_method sütununda durur: gece kapanışı bu rezervasyona ceza yazmaz. Geri alma (reinstate) kararı siler.
 */
class ManualNoShow
{
    /** Kullanıcının seçebildiği yöntemler. Ayrıca: policy = yetkisiz kullanıcıda politika tutarı, kept = folyoda önceden ceza var. */
    public const METHODS = ['percent', 'amount', 'free'];

    public const BASES = ['first', 'total'];

    public function __construct(private readonly CancellationPenaltyService $penalties, private readonly ReservationService $reservations) {}

    /** No-show yapılamıyorsa kullanıcıya gösterilecek sebep. */
    public function blocker(Reservation $reservation): ?string
    {
        if (! in_array($reservation->status, ['confirmed', 'tentative'], true)) {
            return __('pms.nsh.err_status', ['status' => __('pms.res.statuses.'.$reservation->status)]);
        }
        $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();

        return $reservation->arrival_date->toDateString() > $bd ? __('pms.nsh.err_future', ['date' => $reservation->arrival_date->format('d.m.Y')]) : null;
    }

    /**
     * Ücret hesabının girdileri. policy yalnız uygulanacak politika varsa doludur (garantisize gece kapanışındaki kuralla uygulanmaz);
     * bases: yüzdenin esası (yazılmamış gecelerin vergi dahil ücreti), kuru olmayan gecede amount null.
     *
     * @return array{currency: string, guaranteed: bool, policy: ?array, not_applied: ?string, existing: ?float, bases: array<string, array{amount: ?float, currency: ?string}>}
     */
    public function quote(Reservation $reservation): array
    {
        $propertyId = (int) $reservation->property_id;
        $policy = $this->penalties->penalty($reservation, true);
        $guaranteed = (bool) DB::table('pms_reservation_types')->where('id', $reservation->reservation_type_id)->value('is_guaranteed');
        $applies = $guaranteed || GlobalSettings::value($propertyId, 'billing', 'no_show_penalty_non_guaranteed');
        $live = $this->penalties->livePostings($reservation);

        $nights = app(ProformaService::class)->nightTotals($reservation);
        $first = substr((string) $reservation->nightRows()->where('status', '<>', 'cancelled')->min('stay_date'), 0, 10);
        $base = function (array $rows): array {
            $missing = array_filter($rows, fn ($n) => $n['amount'] === null);

            return ['amount' => $missing ? null : round(array_sum(array_column($rows, 'amount')), 2), 'currency' => $missing ? reset($missing)['currency'] : null];
        };

        return [
            'currency' => (string) Property::query()->findOrFail($propertyId)->base_currency, 'guaranteed' => $guaranteed,
            'policy' => $applies ? $policy : null, 'not_applied' => match (true) {
                ! $policy => 'no_policy', ! $applies => 'not_guaranteed', default => null,
            },
            'existing' => $live->isEmpty() ? null : round((float) $live->sum('amount'), 2),
            'bases' => ['first' => $base(isset($nights[$first]) ? [$nights[$first]] : []), 'total' => $base($nights)],
        ];
    }

    /**
     * @param  array{method?: ?string, percent?: ?float, basis?: ?string, amount?: ?float, reason?: ?string, shown?: ?int}  $fee  shown: ekranda görünen tutar (kuruş)
     * @return array{method: string, amount: float, currency: string, posting: ?Posting}
     */
    public function mark(Reservation $reservation, array $fee, bool $canOverride, ?int $userId = null): array
    {
        return DB::transaction(function () use ($reservation, $fee, $canOverride, $userId) {
            $this->reservations->lockForWrite($reservation);
            if ($blocker = $this->blocker($reservation)) {
                throw new ReservationException($blocker);
            }
            NightAuditGate::assertNightChangeAllowed((int) $reservation->property_id);
            // geceler iptal edilmeden, kilit altında yeniden hesaplanır; istemciden gelen tutara güvenilmez
            $quote = $this->quote($reservation);
            $decision = $this->resolve($quote, $fee, $canOverride);
            $amount = $decision['amount'];
            if (($fee['shown'] ?? null) !== null && $decision['method'] !== 'kept' && (int) $fee['shown'] !== (int) round($amount * 100)) {
                throw new ReservationException(__('pms.nsh.err_changed', ['amount' => self::money($amount).' '.$quote['currency']]));
            }
            $reason = trim((string) ($fee['reason'] ?? '')) ?: null;
            $policy = $quote['policy']['amount'] ?? null;
            if ($policy !== null && $decision['method'] !== 'kept' && round((float) $policy, 2) !== $amount && $reason === null) {
                throw ValidationException::withMessages(['fee_reason' => __('pms.pol.err_reason')]);
            }

            $roomId = $reservation->room_id;
            $marked = $this->reservations->noShow($reservation, $userId);
            $this->reservations->roomAfterNoShow((int) $marked->property_id, $roomId);
            $marked->update(['no_show_fee_method' => $decision['method']]);
            $text = $this->describe($decision, $quote['currency']);
            $posting = $decision['method'] !== 'kept' && $amount > 0
                ? $this->penalties->post($marked, 'no_show', $amount, $policy !== null ? (float) $policy : $amount, $userId, $reason, note: $text.($reason ? ' · '.$reason : '')) : null;
            Audit::record('reservation', $marked->id, 'manual_no_show', $policy !== null ? ['policy' => (float) $policy] : null,
                $decision + ['currency' => $quote['currency'], 'posting' => $posting?->id], $reason, $marked->property_id);

            return $decision + ['currency' => $quote['currency'], 'posting' => $posting];
        }, PostingService::ATTEMPTS);
    }

    /** @return array{method: string, amount: float, percent?: float, basis?: string, basis_amount?: float} */
    private function resolve(array $quote, array $fee, bool $canOverride): array
    {
        if ($quote['existing'] !== null) {
            return ['method' => 'kept', 'amount' => $quote['existing']];   // HATA-118: aynı rezervasyona ikinci ceza yazılmaz
        }
        if ($quote['policy'] && ! $canOverride) {
            return ['method' => 'policy', 'amount' => round((float) $quote['policy']['amount'], 2)];
        }
        switch ($fee['method'] ?? null) {
            case 'free':
                return ['method' => 'free', 'amount' => 0.0];
            case 'amount':
                return ['method' => 'amount', 'amount' => round((float) $fee['amount'], 2)];
            case 'percent':
                $basis = $quote['bases'][$fee['basis']];
                if ($basis['amount'] === null) {
                    throw new ReservationException(__('pms.nsh.err_no_rate', ['currency' => $basis['currency']]));
                }

                return ['method' => 'percent', 'percent' => (float) $fee['percent'], 'basis' => $fee['basis'], 'basis_amount' => $basis['amount'],
                    'amount' => self::percentOf($basis['amount'], (float) $fee['percent'])];
        }
        throw ValidationException::withMessages(['fee_method' => __('pms.nsh.err_choose')]);
    }

    /** Kuruş ve yüzdebir tamsayılarıyla: ekrandaki hesapla (app.js) aynı yuvarlama. */
    public static function percentOf(float $amount, float $percent): float
    {
        return intdiv((int) round($amount * 100) * (int) round($percent * 100) + 5000, 10000) / 100;
    }

    private function describe(array $d, string $currency): string
    {
        return match ($d['method']) {
            'percent' => __('pms.nsh.note_percent', ['percent' => rtrim(rtrim(number_format($d['percent'], 2, ',', ''), '0'), ','), 'basis' => __('pms.nsh.bases.'.$d['basis']),
                'base' => self::money($d['basis_amount']).' '.$currency, 'amount' => self::money($d['amount']).' '.$currency]),
            'policy' => __('pms.nsh.note_policy', ['amount' => self::money($d['amount']).' '.$currency]),
            default => __('pms.nsh.note_amount', ['amount' => self::money($d['amount']).' '.$currency]),
        };
    }

    private static function money(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }
}
