<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Migration\Center\SyncContext;
use App\Domain\Rates\Models\RateCode;
use App\Domain\Rates\Services\RateRestrictionService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Rezervasyon kuralları — her yol (kart, Room Rack, geri alma, web API) aynı kuralları kullanır (HATA-26/27, EKSIK-29):
 *  - Kapasite: oda tipinde müsaitlik + overbooking sınırı aşılamaz; "yine de kaydet" yalnız reservations.overbooking yetkisiyle (istekte overbook=1).
 *  - Fiyat kodu satış kuralları (Fidelio): satış dönemi, en az / en çok gece, erken rezervasyon günleri; "yine de kaydet"
 *    reservations.rate_override yetkisiyle (istekte rate_override=1). Web API'de geçersiz kod reddedilir.
 *  - Parti 6: günlük fiyat kısıtlamaları (kapalı, CTA, CTD, gece ve erken rezervasyon sınırları; RateRestrictionService) aynı yoldan denetlenir.
 * Fidelio eşitlemesi (Geçiş Merkezi) ve aktarım muaftır: eski PMS'te kaydedilmiş olan kayıt aynen gelir.
 */
class BookingRules
{
    public const OVERBOOK_MARK = '⚠';

    public const RATE_MARK = '⚑';

    private static int $exempt = 0;

    /** @var array<string, true> bu istekte yazılan yetkili geçişler (HATA-141) */
    private static array $overridden = [];

    /** Kuralları uygulamadan çalıştırır (aktarım, demo verisi). */
    public static function exempt(\Closure $callback): mixed
    {
        self::$exempt++;
        try {
            return $callback();
        } finally {
            self::$exempt--;
        }
    }

    private static int $heldByBlock = 0;

    /** Oda müsaitlikten düşen kesin bloğun kotasından ya da paylaşılan odadan alınıyor (shareWithNew): müsaitliği değiştirmez, kapasite yeniden denetlenmez (diğer kurallar geçerli). */
    public static function heldByBlock(\Closure $callback): mixed
    {
        self::$heldByBlock++;
        try {
            return $callback();
        } finally {
            self::$heldByBlock--;
        }
    }

    public static function exempted(): bool
    {
        return self::$exempt > 0 || SyncContext::syncing();
    }

    /**
     * Fiyat kodunun satılamama nedenleri (boşsa satılabilir).
     *
     * @return list<string>
     */
    public function rateIssues(RateCode $rate, CarbonImmutable $today, CarbonImmutable $arrival, int $nights, ?int $roomTypeId = null): array
    {
        $lead = (int) $today->diffInDays($arrival, false);
        $d = fn ($x) => Carbon::parse($x)->format('d.m.Y');
        $issues = [];
        if (! $rate->is_active) {
            $issues[] = __('pms.rules.inactive');
        }
        if (($rate->valid_from && $rate->valid_from->gt($today)) || ($rate->valid_to && $rate->valid_to->lt($today))) {
            $issues[] = __('pms.rules.sell_period', ['from' => $rate->valid_from ? $d($rate->valid_from) : '…', 'to' => $rate->valid_to ? $d($rate->valid_to) : '…']);
        }
        if ($rate->min_los && $nights < $rate->min_los) {
            $issues[] = __('pms.rules.min_los', ['n' => $rate->min_los]);
        }
        if ($rate->max_los && $nights > $rate->max_los) {
            $issues[] = __('pms.rules.max_los', ['n' => $rate->max_los]);
        }
        if ($rate->min_advance_days && $lead < $rate->min_advance_days) {
            $issues[] = __('pms.rules.min_advance', ['n' => $rate->min_advance_days]);
        }
        if ($rate->max_advance_days && $lead > $rate->max_advance_days) {
            $issues[] = __('pms.rules.max_advance', ['n' => $rate->max_advance_days]);
        }
        // Parti 6: günlük kısıtlamalar (oda tipi verilmezse yalnız bütün tiplere konan kısıtlamalar)
        array_push($issues, ...app(RateRestrictionService::class)->issues((int) $rate->property_id, (int) $rate->id, $roomTypeId, $today, $arrival, $arrival->addDays($nights)));

        return $issues;
    }

    /** Misafir, firma, acenta ya da kaynak profilinde geliş günü geçerli anlaşmalı fiyat var mı. */
    public function hasAgreement(Reservation $reservation, int $rateCodeId): bool
    {
        $found = app(\App\Domain\Profiles\Services\ProfileExtrasService::class)->negotiatedFor((int) $reservation->property_id,
            [$reservation->profile_id, $reservation->company_profile_id, $reservation->agent_profile_id, $reservation->source_profile_id], $reservation->arrival_date->toDateString());

        return collect($found)->flatten()->contains($rateCodeId);
    }

    public function sellable(RateCode $rate, CarbonImmutable $today, CarbonImmutable $arrival, int $nights, ?int $roomTypeId = null): bool
    {
        return $this->rateIssues($rate, $today, $arrival, $nights, $roomTypeId) === [];
    }

    /**
     * Kartta fiyat kodu kuralları: uyarı + yetkiliye "yine de kaydet".
     *
     * @param  bool  $agreementOnly  yalnız firma / acenta değişti: satış kuralları ve günlük kısıtlama değil, yalnız anlaşmalı fiyat denetlenir
     */
    public function assertRate(Reservation $reservation, CarbonImmutable $today, bool $agreementOnly = false): void
    {
        if (self::exempted()) {
            return;
        }
        $rate = RateCode::query()->find($reservation->rate_code_id);
        $issues = $rate && ! $agreementOnly ? $this->rateIssues($rate, $today, $reservation->arrival_date->toImmutable(), (int) $reservation->arrival_date->diffInDays($reservation->departure_date),
            (int) $reservation->room_type_id ?: null) : [];
        if ($rate?->is_negotiated && ! $this->hasAgreement($reservation, (int) $rate->id)) {
            $issues[] = __('pms.rules.negotiated');   // Suite8: anlaşmalı fiyat yalnız anlaşması olan misafir / firma / acentaya
        }
        if (! $issues) {
            return;
        }
        $may = Gate::allows('permission', 'reservations.rate_override');
        if ($may && request()->boolean('rate_override')) {   // Suite8 gibi yetkili geçiş denetim kaydına yazılır
            // HATA-141: aynı istekte servis (tarih değişikliği) ve kart ikisi de denetler; geçiş bir kez yazılır
            $key = $reservation->id.'|'.implode('|', $issues);
            if (! isset(self::$overridden[$key])) {
                self::$overridden[$key] = true;
                Audit::record('reservation', (int) $reservation->id, 'rate_rules_override', null, ['rate_code' => $rate->code, 'issues' => $issues], null, (int) $reservation->property_id);
            }

            return;
        }
        throw new ReservationException(self::RATE_MARK.' '.__($may ? 'pms.rules.not_sellable' : 'pms.rules.not_sellable_denied', ['code' => $rate->code, 'reasons' => implode('; ', $issues)]));
    }

    /**
     * Kapasite: [from, to) gecelerinde oda tipinde müsaitlik + overbooking sınırı eksiye düşmüşse reddedilir. Yalnız müsaitlikten düşen,
     * açık rezervasyonlar için.
     */
    public function assertCapacity(Reservation $reservation, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): void
    {
        // HATA-123: bekleme listesi envanter düşmez, kapasiteye takılmaz (kesinleştirmede denetlenir)
        if (self::exempted() || self::$heldByBlock > 0 || ! in_array($reservation->status, ['inquiry', 'tentative', 'confirmed', 'in_house'], true)) {
            return;
        }
        if ($reservation->reservation_type_id && ! DB::table('pms_reservation_types')->where('id', $reservation->reservation_type_id)->value('deducts_inventory')) {
            return;
        }
        $from ??= $reservation->arrival_date->toImmutable();
        $to ??= $reservation->departure_date->toImmutable();
        $from = $from->max($reservation->arrival_date->toImmutable());
        $to = $to->min($reservation->departure_date->toImmutable());
        if ($to->lte($from)) {
            return;
        }
        $short = DB::table('pms_inventory_daily')->where('property_id', $reservation->property_id)->where('room_type_id', $reservation->room_type_id)
            ->where('date', '>=', $from->toDateString())->where('date', '<', $to->toDateString())
            ->whereRaw('CAST(available AS SIGNED) + CAST(overbooking_limit AS SIGNED) < 0')->orderBy('date')->get(['date', 'available']);
        if ($short->isEmpty()) {
            return;
        }
        $may = Gate::allows('permission', 'reservations.overbooking');
        if ($may && request()->boolean('overbook')) {
            return;
        }
        $type = DB::table('pms_room_types')->where('id', $reservation->room_type_id)->value('code');
        throw new ReservationException(self::OVERBOOK_MARK.' '.__($may ? 'pms.card.overbooking' : 'pms.card.overbooking_denied', ['type' => $type,
            'dates' => $short->map(fn ($d) => Carbon::parse($d->date)->format('d.m').' ('.$d->available.')')->implode(', ')]));
    }
}
