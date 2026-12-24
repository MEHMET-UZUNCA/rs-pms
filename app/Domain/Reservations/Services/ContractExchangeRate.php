<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\ExchangeRateService;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Rezervasyonun sözleşme kuru (Suite8 Reservation 2 → Exchange rates; Setup.txt 25230–25290, 17280–17345). Dövizli fiyat kodu, paket
 * elemanı ve sabit ücretin otel para birimine çevrildiği TEK kural: gece kapanışı, proforma, paket çevrimi, iptal / no-show cezası,
 * depozito, gelir raporları, tahmin, House Status ve oda yönetimi buradan okur (farklı yerde farklı kur olmaz).
 *
 * Bir gecenin kuru:
 *  1. Yazılmış gece: kaydedilmiş kuru (geçmiş asla değişmez).
 *  2. Sözleşme tarihi boş ve gecenin aktarılmış kuru var (Fidelio EXCHANGERATE): o kur, uydurulmaz. Kendi kuru yoksa (RS PMS'te
 *     uzatılan / yeniden kurulan gece) rezervasyonun aynı dövizdeki en yakın kurlu gecesinin kuru (inherited). Yöntem No contracted
 *     rate ise ikisi de kullanılmaz ("Posting routine does not look at contracted exchange rates on the reservation").
 *  3. Değilse fiyat kodu kuru (ExchangeRateService::rateCodeRate), tarih = sözleşme tarihi, boşsa gecenin tarihi (günün kuru).
 *     Varsayılan: sözleşme gününde ya da öncesinde hiç kur yoksa gecenin tarihinin kuru.
 *
 * Sözleşme tarihi (pms_reservations.fx_contract_date), sözleşme kuru o günün kurudur (geçmiş günün kuru kapanıştan sonra değişmez; günün
 * kuru kapanışa dek düzeltilirse sözleşmesi bugün olan rezervasyon da düzeltilmiş kuru kullanır: "refresh ... each time an exchange
 * rate is changed"):
 *  - Kayıtta iş günü (Varsayılan: girişten önce rezervasyonun kendi kuru; yenileme yöntemi No contracted rate ise boş).
 *  - Girişte: "Refresh at check in" açıksa giriş günü; kapalıysa kayıttaki kalır (boşsa ve aktarılmış kur yoksa giriş günü).
 *  - Gece kapanışında yöntem günü gelmişse kapanan gün (refreshDue).
 *  - Varsayılan: girişin geri alınması, döviz ya da fiyat kodu değişikliği tarihi değiştirmez (yeni dövizin o günkü kuru kullanılır).
 *
 * Ayar sırası (Suite8): rezervasyon > fiyat kodu > genel ayar (GlobalSettings "exchange", Suite8 "default values"). Yöntem, değer ve gün
 * birlikte okunur. "Girişte yenile" fiyat kodunda her zaman doludur (refresh_exchange_at_checkin; yeni fiyat kodunda genel ayardan gelir).
 */
class ContractExchangeRate
{
    public const METHODS = ['not_automatic', 'monthly', 'day_of_month', 'day_of_week', 'x_days_after_arrival', 'no_contracted_rate'];

    /** Kapanmamış rezervasyon: gecelerinin kuru henüz kullanılacak */
    private const OPEN = ['inquiry', 'tentative', 'confirmed', 'waitlist', 'in_house'];

    /** @return array{refresh_at_check_in: bool, refresh_method: string, refresh_value: int, refresh_day: int} */
    public static function settings(Reservation $reservation): array
    {
        $global = GlobalSettings::get((int) $reservation->property_id, 'exchange');
        $rate = $reservation->rate_code_id ? DB::table('pms_rate_codes')->where('id', $reservation->rate_code_id)
            ->first(['refresh_exchange_at_checkin as fx_refresh_at_check_in', 'fx_refresh_method', 'fx_refresh_value', 'fx_refresh_day']) : null;
        $out = ['refresh_at_check_in' => (bool) $global['refresh_at_check_in'], 'refresh_method' => (string) $global['refresh_method'],
            'refresh_value' => (int) $global['refresh_value'], 'refresh_day' => (int) $global['refresh_day']];
        foreach ([$rate, $reservation] as $level) {
            if ($level === null) {
                continue;
            }
            if ($level->fx_refresh_at_check_in !== null) {
                $out['refresh_at_check_in'] = (bool) $level->fx_refresh_at_check_in;
            }
            if ($level->fx_refresh_method !== null && $level->fx_refresh_method !== '') {
                $out = ['refresh_method' => (string) $level->fx_refresh_method, 'refresh_value' => (int) $level->fx_refresh_value,
                    'refresh_day' => (int) ($level->fx_refresh_day ?: 1)] + $out;
            }
        }

        return $out;
    }

    /**
     * Fiyat kodu ve rezervasyon formunun yenileme alanları (boş yöntem = üst düzeyden). Değer: ayın günü 1–31 (Day of month), gün sayısı
     * 1–365 (X days after arrival); gün: ISO 1–7 (Day of week).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'fx_refresh_method' => ['nullable', Rule::in(self::METHODS)],
            'fx_refresh_value' => ['nullable', 'integer', 'required_if:fx_refresh_method,day_of_month,x_days_after_arrival', 'min:1',
                'max:'.(request('fx_refresh_method') === 'day_of_month' ? 31 : 365)],
            'fx_refresh_day' => ['nullable', 'integer', 'required_if:fx_refresh_method,day_of_week', 'between:1,7'],
        ];
    }

    /** Genel ayarın (Rezervasyon seçenekleri → Kur) değer kuralı: Day of month 1–31, X days after arrival 1–365, diğerinde yok sayılır. */
    public static function valueRule(?string $method): array
    {
        return match ($method) {
            'day_of_month' => ['required', 'integer', 'between:1,31'],
            'x_days_after_arrival' => ['required', 'integer', 'between:1,365'],
            default => ['nullable', 'integer', 'between:0,99999'],
        };
    }

    /** Yönteme ait olmayan değer / gün boşaltılır (gizli alan yine gönderilir). */
    public static function normalize(array $data): array
    {
        $method = ($data['fx_refresh_method'] ?? null) ?: null;
        $data['fx_refresh_method'] = $method;
        $data['fx_refresh_value'] = in_array($method, ['day_of_month', 'x_days_after_arrival'], true) ? (int) ($data['fx_refresh_value'] ?? 0) : null;
        $data['fx_refresh_day'] = $method === 'day_of_week' ? (int) ($data['fx_refresh_day'] ?? 1) : null;

        return $data;
    }

    /** Kurun tarihi: sözleşme tarihi, yoksa verilen tarih (gecenin tarihi / bugün). */
    public static function date(object $reservation, ?string $fallback): ?string
    {
        $contract = $reservation->fx_contract_date ?? null;

        return $contract ? substr((string) ($contract instanceof \DateTimeInterface ? $contract->format('Y-m-d') : $contract), 0, 10) : $fallback;
    }

    /**
     * Otel para birimine çevirme kuru (otel parasında 1; kur girilmemişse null). $night: gecenin satırı (status, exchange_rate) ya da null.
     */
    public static function rate(object $reservation, ?string $currency, ?string $fallbackDate, ?object $night = null): ?float
    {
        $pid = (int) $reservation->property_id;
        if (! $currency || $currency === Property::query()->whereKey($pid)->value('base_currency')) {
            return 1.0;
        }
        $contract = self::date($reservation, null);
        if ($night !== null && ($night->currency_code ?? $currency) === $currency && (float) ($night->exchange_rate ?? 0) > 0
            && (($night->status ?? null) === 'posted' || ($contract === null && ! ($reservation instanceof Reservation && self::settings($reservation)['refresh_method'] === 'no_contracted_rate')))) {
            return (float) $night->exchange_rate;
        }

        $rates = app(ExchangeRateService::class);
        if ($contract === null && $night !== null && $reservation instanceof Reservation && ($inherited = self::inherited($reservation, $currency, $night)) !== null) {
            return $inherited;
        }

        // Varsayılan: sözleşme gününde ya da öncesinde kur hiç girilmemişse gecenin / verilen günün kuru
        return ($contract !== null ? $rates->rateCodeRate($pid, $currency, $contract) : null) ?? $rates->rateCodeRate($pid, $currency, $fallbackDate);
    }

    /**
     * Fidelio'dan aktarılmış rezervasyon (sözleşme günü yok): kendi kuru olmayan gece (RS PMS'te uzatılan, yeniden kurulan, fiyatı değişen)
     * aynı dövizde önceki son kurlu gecenin, o yoksa (geliş öne alınmış) sonraki ilk kurlu gecenin kurunu alır — Suite8'de kur
     * rezervasyonundur: girişten önce kayıttaki kur (sürüm notu 8.9.5.0, TT 18069), "Not automatic"te giriş kuru çıkışa dek; aynı konaklamada
     * iki kur olmaz. Yöntem No contracted rate ise uygulanmaz.
     */
    private static function inherited(Reservation $reservation, string $currency, object $night): ?float
    {
        $date = $night->stay_date ?? null;
        if ($date === null || ! in_array($reservation->status, self::OPEN, true) || self::settings($reservation)['refresh_method'] === 'no_contracted_rate') {
            return null;
        }
        $date = $date instanceof \DateTimeInterface ? $date->format('Y-m-d') : substr((string) $date, 0, 10);
        $rates = fn () => DB::table('pms_reservation_nights')->where('reservation_id', $reservation->id)->where('currency_code', $currency)
            ->where('status', '<>', 'cancelled')->where('exchange_rate', '>', 0);
        $rate = $rates()->where('stay_date', '<', $date)->orderByDesc('stay_date')->value('exchange_rate')
            ?? $rates()->where('stay_date', '>', $date)->orderBy('stay_date')->value('exchange_rate');

        return $rate === null ? null : (float) $rate;
    }

    /**
     * Gecenin dövizinden başka dövizdeki paket elemanının kuru (otel parasında 1; kur yoksa null): sözleşme gününün fiyat kodu kuru.
     * Aktarılmış içerideki misafirde (sözleşme günü yok) giriş gününün kuru — kılavuz: "the rate code exchange rate of check in date will be
     * used throughout the stay" (Setup.txt 25237–25241), kapsam "rates, packages and fixed charges" (17278). Diğerinde gecenin gününün kuru.
     */
    public static function elementRate(Reservation $reservation, string $currency, string $date): ?float
    {
        $fixed = self::date($reservation, null);
        if ($fixed === null && $reservation->status === 'in_house' && self::settings($reservation)['refresh_method'] !== 'no_contracted_rate') {
            $fixed = ($reservation->check_in_business_date ?? $reservation->arrival_date)?->toDateString();
        }
        $rates = app(ExchangeRateService::class);
        $pid = (int) $reservation->property_id;

        return ($fixed !== null ? $rates->rateCodeRate($pid, $currency, $fixed) : null) ?? $rates->rateCodeRate($pid, $currency, $date);
    }

    /**
     * Sabit ücretin kuru (Setup.txt 17278, Cashier.txt 6075): paket elemanıyla aynı kural. Aktarılmış rezervasyonda (sözleşme günü yok) ücretin
     * dövizi gecenin dövizindeyse gecenin aktarılmış / komşu geceden gelen kuru: aynı konaklamada iki kur olmaz.
     */
    public static function chargeRate(Reservation $reservation, string $currency, string $date): ?float
    {
        if (self::date($reservation, null) === null && self::settings($reservation)['refresh_method'] !== 'no_contracted_rate') {
            $own = (float) DB::table('pms_reservation_nights')->where('reservation_id', $reservation->id)->whereDate('stay_date', $date)->where('currency_code', $currency)
                ->where('status', '<>', 'cancelled')->value('exchange_rate') ?: self::inherited($reservation, $currency, (object) ['stay_date' => $date]);
            if ($own) {
                return $own;
            }
        }

        return self::elementRate($reservation, $currency, $date);
    }

    /**
     * Aynı kuralın SQL ifadesi: $n gece tablosunun takma adı (currency_code, stay_date, status, exchange_rate, reservation_id). Rezervasyon
     * tablosunun birleştirilmiş olması gerekmez.
     */
    public static function nightSql(int $propertyId, string $n = 'n'): string
    {
        $contract = "(SELECT rx.fx_contract_date FROM pms_reservations rx WHERE rx.id = {$n}.reservation_id)";
        $contracted = ExchangeRateService::rateCodeRateSql($propertyId, "{$n}.currency_code", $contract);
        // inherited(): yöntem rezervasyon > fiyat kodu > genel ayar
        $global = DB::getPdo()->quote((string) GlobalSettings::value($propertyId, 'exchange', 'refresh_method'));
        $method = "COALESCE((SELECT NULLIF(rx.fx_refresh_method, '') FROM pms_reservations rx WHERE rx.id = {$n}.reservation_id),
            (SELECT NULLIF(rc.fx_refresh_method, '') FROM pms_reservations rx JOIN pms_rate_codes rc ON rc.id = rx.rate_code_id WHERE rx.id = {$n}.reservation_id), {$global})";
        $kept = "CASE WHEN {$n}.status = 'posted' OR ({$contract} IS NULL AND {$method} <> 'no_contracted_rate') THEN NULLIF({$n}.exchange_rate, 0) END";
        $near = fn (string $side, string $order) => "(SELECT p.exchange_rate FROM pms_reservation_nights p WHERE p.reservation_id = {$n}.reservation_id
            AND p.currency_code = {$n}.currency_code AND p.stay_date {$side} {$n}.stay_date AND p.status <> 'cancelled' AND p.exchange_rate > 0 ORDER BY p.stay_date {$order} LIMIT 1)";
        $inherited = "CASE WHEN {$contract} IS NULL AND (SELECT rx.status FROM pms_reservations rx WHERE rx.id = {$n}.reservation_id) IN ('".implode("','", self::OPEN)."')
            AND {$method} <> 'no_contracted_rate' THEN COALESCE({$near('<', 'DESC')}, {$near('>', 'ASC')}) END";

        return ExchangeRateService::rateCodeRateSql($propertyId, "{$n}.currency_code", "{$n}.stay_date", "COALESCE({$kept}, {$inherited}, {$contracted})");
    }

    /** Rezervasyon toplamı için SQL ($r: rezervasyon takma adı): sözleşme tarihi, yoksa $date sütunu. */
    public static function stayRateSql(int $propertyId, string $r = 'r', string $date = 'arrival_date'): string
    {
        return ExchangeRateService::rateCodeRateSql($propertyId, "{$r}.currency_code", "{$r}.{$date}",
            ExchangeRateService::rateCodeRateSql($propertyId, "{$r}.currency_code", "{$r}.fx_contract_date"));
    }

    /** Kayıtta sözleşme tarihi (iş günü); yöntem No contracted rate ise boş. */
    public function onCreate(Reservation $reservation): void
    {
        if (self::settings($reservation)['refresh_method'] === 'no_contracted_rate') {
            return;
        }
        $reservation->forceFill(['fx_contract_date' => $this->businessDate($reservation)])->saveQuietly();
    }

    /** Girişte yenileme (eşitlemeyle gelen Fidelio girişinde çağrılmaz). */
    public function onCheckIn(Reservation $reservation, ?int $userId = null): void
    {
        $settings = self::settings($reservation);
        $today = $this->businessDate($reservation);
        $old = self::date($reservation, null);
        if ($settings['refresh_method'] === 'no_contracted_rate') {
            $new = null;
        } elseif ($settings['refresh_at_check_in'] || ($old === null && ! $this->hasImportedRates($reservation))) {
            $new = $today;
        } else {
            return;
        }
        $this->set($reservation, $new, 'check_in', $userId);
    }

    /**
     * Gece kapanışı (oda ücretleri yazılmadan önce): yöntemin günü gelmiş içerideki rezervasyonların sözleşme tarihi kapanan gün olur;
     * o gecenin ücreti yeni kurla yazılır (Varsayılan). Döndürür: yenilenen rezervasyon sayısı.
     */
    public function refreshForNightAudit(int $propertyId, string $bd, ?int $userId = null): int
    {
        $count = 0;
        $base = Property::query()->whereKey($propertyId)->value('base_currency');
        $reservations = Reservation::query()->where('property_id', $propertyId)->where('status', 'in_house')
            // Kılavuzun kapsamı "rates, packages and fixed charges": otel parasındaki fiyatın dövizli paketi de yenilenir
            ->where(fn ($any) => $any->whereHas('nightRows', fn ($q) => $q->where('stay_date', $bd)->where('status', 'expected')->where(fn ($w) => $w
                ->where(fn ($c) => $c->whereNotNull('currency_code')->where('currency_code', '<>', $base))
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('pms_package_elements as pe')->whereNotNull('pe.currency_code')->where('pe.currency_code', '<>', $base)
                    ->where(fn ($p) => $p->whereColumn('pe.package_id', 'pms_reservation_nights.package_id')
                        ->orWhereIn('pe.package_id', fn ($c) => $c->select('rc.package_id')->from('pms_rate_codes as rc')->whereColumn('rc.id', 'pms_reservation_nights.rate_code_id'))
                        ->orWhereIn('pe.package_id', fn ($a) => $a->select('rp.package_id')->from('pms_reservation_packages as rp')
                            ->whereColumn('rp.reservation_id', 'pms_reservation_nights.reservation_id')->where('rp.date_from', '<=', $bd)->where('rp.date_to', '>=', $bd))))))
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('pms_fixed_charges as fc')->whereColumn('fc.reservation_id', 'pms_reservations.id')
                    ->whereNotNull('fc.currency_code')->where('fc.date_from', '<=', $bd)->where('fc.date_to', '>=', $bd)))->get();
        foreach ($reservations as $reservation) {
            $settings = self::settings($reservation);
            $new = $settings['refresh_method'] === 'no_contracted_rate' ? null
                : ($this->refreshDue($settings, (string) ($reservation->check_in_business_date?->toDateString() ?? $reservation->arrival_date->toDateString()), $bd) ? $bd : self::date($reservation, null));
            if ($new !== self::date($reservation, null)) {
                $this->set($reservation, $new, 'night_audit', $userId);
                $count++;
            }
        }

        return $count;
    }

    /** Yöntemin günü mü (Setup.txt 25235–25265). $arrival: giriş günü. */
    public function refreshDue(array $settings, string $arrival, string $bd): bool
    {
        $day = CarbonImmutable::parse($bd);
        $in = CarbonImmutable::parse($arrival);
        if ($day->lte($in)) {
            return false;
        }
        $value = (int) $settings['refresh_value'];

        return match ($settings['refresh_method']) {
            // her ay girişin ayın günü, ay daha kısaysa ayın son günü
            'monthly' => $day->day === min($in->day, $day->daysInMonth),
            'day_of_month' => $value >= 1 && $day->day === min($value, $day->daysInMonth),
            'day_of_week' => $day->dayOfWeekIso === max(1, min(7, (int) $settings['refresh_day'])),
            // Varsayılan: girişten her VALUE günde bir (kılavuz yalnız "VALUE gün" diyor)
            'x_days_after_arrival' => $value >= 1 && (int) $in->diffInDays($day) % $value === 0,
            default => false,
        };
    }

    /** Rezervasyon düzeyinde yenileme ayarı (kart, yetki reservations.rate_override, denetim kaydı). Boş alan = fiyat kodundan / genel ayardan. */
    public function saveOverride(Reservation $reservation, array $values, ?int $userId): bool
    {
        $keys = ['fx_refresh_at_check_in', 'fx_refresh_method', 'fx_refresh_value', 'fx_refresh_day'];
        $old = $reservation->only($keys);
        $new = array_intersect_key($values, array_flip($keys)) + $old;
        if ($new == $old) {
            return false;
        }
        $reservation->forceFill($new)->saveQuietly();
        Audit::record('reservation', $reservation->id, 'fx_refresh_changed', $old, $new, null, $reservation->property_id);

        return true;
    }

    private function set(Reservation $reservation, ?string $date, string $via, ?int $userId): void
    {
        $old = self::date($reservation, null);
        if ($old === $date) {
            return;
        }
        $reservation->forceFill(['fx_contract_date' => $date])->saveQuietly();
        Audit::record('reservation', $reservation->id, 'fx_contract_refreshed', ['fx_contract_date' => $old], ['fx_contract_date' => $date, 'via' => $via],
            null, $reservation->property_id);
    }

    private function hasImportedRates(Reservation $reservation): bool
    {
        // İptal (proforma "cancelled") gecesinde kalmış kur aktarılmış kur sayılmaz: inherited() ile aynı kural
        return DB::table('pms_reservation_nights')->where('reservation_id', $reservation->id)->where('status', '<>', 'cancelled')
            ->where('exchange_rate', '>', 0)->exists();
    }

    private function businessDate(Reservation $reservation): string
    {
        return Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
    }
}
