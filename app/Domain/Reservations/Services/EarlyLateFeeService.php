<?php

namespace App\Domain\Reservations\Services;

use App\Domain\Cashiering\Models\Posting;
use App\Domain\Cashiering\Services\FolioService;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Migration\Center\SyncContext;
use App\Domain\Rates\Models\TransactionCode;
use App\Domain\Reservations\Exceptions\EarlyLateFeeException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Support\EarlyLateDecision;
use App\Domain\Reservations\Support\ReservationLock;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Support\Audit\Audit;
use App\Support\GlobalSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Suite8 Early Arrival / Late Departure ücretleri (How To Manual s. 167–174, sürüm notu 8.9.4.0 TT 18695 / 19345); docs/22.
 *
 *  - Politika: rezervasyonunki > fiyat kodununki > varsayılan (blok / grup rezervasyonunda Group Default, değilse Default).
 *  - Süre: gerçek giriş ↔ Default Check In Time, gerçek çıkış ↔ Default Check Out Time (günübirlikte günübirlik saatleri). Tampon (dakika)
 *    içinde ücret yok; aşılınca tampondan sonra başlayan her saat tam sayılır (15 dk tampon: 12:16–13:15 = 1 saat, 15:00 = 3 saat).
 *  - Tutar: o saatin kuralı ("h"); yoksa saat × varsayılan saatlik ücret ("dh"); o da yoksa altındaki en yüksek saat kuralı; saatli kural
 *    hiç yoksa düz ücret. Düz ücretler ayrıca pencerede eklenebilir (+ Available flat fees). Tutarlar otel para biriminde, vergi dahildir.
 *  - Eylem (Rezervasyon seçenekleri → Politikalar): none / ask / automatic. Fidelio eşitlemesinde sorulmaz ve yazılmaz.
 *  - Aynı türden geçerli (çevrilmemiş) ücret varsa kendiliğinden ikinci ücret yazılmaz; paylaşılan odada ücret oda başına birdir.
 */
class EarlyLateFeeService
{
    public const TYPES = ['early_arrival', 'late_departure'];

    public const SHORT = ['early_arrival' => 'EA', 'late_departure' => 'LD'];

    public const SOURCES = ['early_arrival' => 'early_arrival_fee', 'late_departure' => 'late_departure_fee'];

    /** Suite8 "Hourly Fee" sütunu: h = o saat sayısının ücreti, dh = varsayılan saatlik ücret, boş = düz ücret. */
    public const BASES = ['hours', 'default_hourly', 'flat'];

    public const AMOUNT_TYPES = ['amount', 'percent', 'nights'];

    public function __construct(private readonly CancellationPenaltyService $penalties) {}

    public static function action(int $propertyId, string $type): string
    {
        return (string) GlobalSettings::value($propertyId, 'early_late', $type.'_action');
    }

    /** Departman kodu: yalnız ayardan (otelin kodu bilinmiyor, varsayılan yok); listeyle aynı kural (GlobalSettings::codeRule). */
    public static function code(int $propertyId, string $type): ?TransactionCode
    {
        $code = GlobalSettings::value($propertyId, 'early_late', $type.'_code');

        return $code ? GlobalSettings::codeRule(TransactionCode::query()->where('property_id', $propertyId), $type.'_code')->where('code', $code)->first() : null;
    }

    /**
     * Ayar ekranı: Ask / Automatic departman kodu olmadan seçilemez.
     *
     * @param  array<string, mixed>  $data
     */
    public static function assertSettings(array $data): void
    {
        $errors = [];
        foreach (self::TYPES as $type) {
            if (in_array($data[$type.'_action'] ?? 'none', ['ask', 'automatic'], true) && blank($data[$type.'_code'] ?? null)) {
                $errors[$type.'_code'] = __('pms.elf.err_code_required', ['type' => __('pms.elf.types.'.$type)]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function policyId(Reservation $reservation): ?int
    {
        $id = $reservation->early_late_policy_id
            ?: DB::table('pms_rate_codes')->where('id', $reservation->rate_code_id)->value('early_late_policy_id')
            ?: DB::table('pms_early_late_policies')->where('property_id', $reservation->property_id)->whereNull('deleted_at')
                ->where($reservation->block_id || $reservation->group_profile_id ? 'is_group_default' : 'is_default', true)->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Hesap ve pencerenin içeriği (yalnız düz değerler; oturumda taşınır).
     *
     * @return array{type: string, minutes: int, hours: int, amount: float, currency: string, policy: ?string, policy_id: ?int, due: string, actual: string,
     *     options: array<int, float>, hourly: ?float, flat: array<int, float>, missing: string}
     */
    public function quote(Reservation $reservation, string $type): array
    {
        $property = Property::query()->findOrFail($reservation->property_id);
        $bd = $property->current_business_date->toDateString();
        [$due, $actual] = $this->times($reservation, $type, $bd);
        // Dolan dakikalar misafirin lehine aşağı yuvarlanır (12:15:40 = 15 dakika)
        $minutes = max(0, intdiv(($type === 'early_arrival' ? $due->getTimestamp() - $actual->getTimestamp() : $actual->getTimestamp() - $due->getTimestamp()), 60));
        $buffer = max(0, (int) GlobalSettings::value((int) $reservation->property_id, 'early_late', $type.'_buffer'));
        $hours = $minutes > $buffer ? (int) ceil(($minutes - $buffer) / 60) : 0;

        $policyId = $this->policyId($reservation);
        $policy = $policyId ? DB::table('pms_early_late_policies')->where('id', $policyId)->first(['code', 'name']) : null;
        $rules = $policyId ? DB::table('pms_early_late_policy_rules')->where('policy_id', $policyId)->where('rule_type', $type)->orderBy('hours')->orderBy('id')->get() : collect();
        $nights = $rules->contains(fn ($r) => $r->amount_type !== 'amount') ? $this->penalties->nightAmounts($reservation, $bd) : ['amounts' => collect(), 'missing' => ''];
        $value = fn (object $r): float => match ($r->amount_type) {
            'nights' => (float) $nights['amounts']->take(max(0, (int) round((float) $r->amount_value)))->sum(),
            'percent' => (float) ($r->max_nights ? $nights['amounts']->take((int) $r->max_nights) : $nights['amounts'])->sum() * (float) $r->amount_value / 100,
            default => (float) $r->amount_value,
        };
        $tiers = $rules->where('fee_basis', 'hours')->mapWithKeys(fn ($r) => [(int) $r->hours => round($value($r), 2)])->all();
        $hourly = ($r = $rules->firstWhere('fee_basis', 'default_hourly')) ? round($value($r), 2) : null;
        $flat = $rules->where('fee_basis', 'flat')->mapWithKeys(fn ($r) => [(int) $r->id => round($value($r), 2)])->all();
        $options = [];
        if ($tiers || $hourly !== null || $flat) {
            foreach (range(1, max(24, $hours)) as $h) {
                $options[$h] = self::amountFor($h, $tiers, $hourly, $flat);
            }
        }

        return [
            'type' => $type, 'minutes' => $minutes, 'hours' => $hours, 'amount' => $options[$hours] ?? 0.0, 'currency' => (string) $property->base_currency,
            'policy' => $policy ? trim($policy->code.' '.$policy->name) : null, 'policy_id' => $policyId,
            'due' => $due->format('d.m.Y H:i'), 'actual' => $actual->format('d.m.Y H:i'), 'options' => $options, 'hourly' => $hourly, 'flat' => $flat, 'missing' => $nights['missing'],
        ];
    }

    /**
     * @param  array<int, float>  $tiers
     * @param  array<int, float>  $flat
     */
    private static function amountFor(int $hours, array $tiers, ?float $hourly, array $flat): float
    {
        if (isset($tiers[$hours])) {
            return $tiers[$hours];
        }
        if ($hourly !== null) {
            return round($hours * $hourly, 2);
        }
        if ($tiers) {
            $below = array_filter(array_keys($tiers), fn ($h) => $h < $hours);

            return $below ? $tiers[max($below)] : 0.0;
        }

        return $flat ? (float) reset($flat) : 0.0;
    }

    /**
     * Beklenen ve gerçek an. Gerçek an saattir (takvim günüyle): gece yarısından sonra, gün kapanmadan gelen misafir erken gelmiş sayılmaz;
     * gün kapanmadan gece 01:00'de çıkan 13 saat geç kalmıştır. İş günü takvimden bir günden fazla ayrıysa (kapanış yapılmamış, deneme verisi)
     * iş günü ve saat kullanılır, günler ücrete dönmez.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function times(Reservation $reservation, string $type, string $businessDate): array
    {
        $options = ReservationOptions::get((int) $reservation->property_id);
        $prefix = $reservation->is_day_use ? 'day_use_' : '';
        $early = $type === 'early_arrival';
        $day = ($early ? $reservation->arrival_date : $reservation->departure_date)->toDateString();
        $due = CarbonImmutable::parse($day.' '.$options[$prefix.($early ? 'check_in_time' : 'check_out_time')]);
        $actual = CarbonImmutable::parse($early && $reservation->checked_in_at ? $reservation->checked_in_at : now());
        if (abs(CarbonImmutable::parse($businessDate)->diffInDays(CarbonImmutable::parse($actual->toDateString()))) > 1) {
            $actual = CarbonImmutable::parse($businessDate.' '.$actual->format('H:i:s'));
        }

        return [$due, $actual];
    }

    /**
     * Girişte / çıkışta kendiliğinden işlenecek ücret; yoksa null.
     *
     * @param  list<string>  $notices  ücret yazılmama nedeni (paylaşılan oda, kur yok) çağırana uyarı olarak döner
     * @return array<string, mixed>|null
     */
    public function pending(Reservation $reservation, string $type, array &$notices = []): ?array
    {
        if (SyncContext::syncing() || self::action((int) $reservation->property_id, $type) === 'none' || $this->live($reservation, $type)->isNotEmpty()) {
            return null;
        }
        $quote = $this->quote($reservation, $type);
        if ($quote['hours'] === 0) {
            return null;
        }
        if ($quote['missing'] !== '') {   // eksik kurla hesaplanan tutar kendiliğinden yazılmaz
            $this->notice($notices, __('pms.elf.not_posted_rate', ['type' => __('pms.elf.types.'.$type), 'currency' => $quote['missing']]));

            return null;
        }
        if ($quote['amount'] <= 0) {
            return null;
        }
        if ($other = $this->sharerFee($reservation, $type)) {
            $this->notice($notices, __('pms.elf.not_posted_share', ['type' => __('pms.elf.types.'.$type), 'no' => $other]));

            return null;
        }

        return $quote;
    }

    /** Çıkışta karar birkaç kez okunur; aynı uyarı bir kez gösterilir. @param list<string> $notices */
    private function notice(array &$notices, string $message): void
    {
        if (! in_array($message, $notices, true)) {
            $notices[] = $message;
        }
    }

    /** Yalnız Ask: sorulacak ücret (toplu işlemde liste için). @return array<string, mixed>|null */
    public function question(Reservation $reservation, string $type): ?array
    {
        return self::action((int) $reservation->property_id, $type) === 'ask' ? $this->pending($reservation, $type) : null;
    }

    /**
     * Girişte / çıkışta karar: null = ücret yok. Ask'ta karar verilmediyse ya da kabul edilmediyse EarlyLateFeeException (hiçbir şey yazılmaz).
     *
     * @param  list<string>  $notices
     * @return array<string, mixed>|null yazılacak (skip = false) ya da atlanacak ücret
     */
    public function decide(Reservation $reservation, string $type, ?EarlyLateDecision $decision, array &$notices = []): ?array
    {
        $quote = $this->pending($reservation, $type, $notices);
        if (! $quote) {
            return null;
        }
        $plan = ['type' => $type, 'quote' => $quote, 'hours' => $quote['hours'], 'amount' => $quote['amount'], 'changed' => false, 'reason' => null, 'skip' => false];
        if (self::action((int) $reservation->property_id, $type) === 'automatic') {
            return $plan;
        }
        if (! $decision) {
            throw new EarlyLateFeeException($type, $quote);
        }
        if (! $decision->post) {
            if (! $decision->canCancel) {   // Suite8: iki hak da yoksa ücret yazılmak zorunda
                throw new EarlyLateFeeException($type, $quote, __('pms.elf.err_cancel_right'));
            }

            return ['skip' => true, 'reason' => $decision->reason ?: null] + $plan;
        }

        return $this->resolve($quote, $decision) + $plan;
    }

    /**
     * Penceredeki seçimler → saat ve tutar. Yetkisizin değişikliği yok sayılır, hesaplanan tutar yazılır (iptal cezasındaki kural).
     *
     * @param  array<string, mixed>  $quote
     * @return array{hours: int, amount: float, changed: bool, reason: ?string}
     */
    private function resolve(array $quote, EarlyLateDecision $d): array
    {
        $fail = fn (string $key) => throw new EarlyLateFeeException($quote['type'], $quote, __('pms.elf.'.$key));
        [$hours, $amount] = [$quote['hours'], $quote['amount']];
        if ($d->canOverwrite) {
            if ($d->invalid) {
                $fail('err_invalid');
            }
            $count = $quote['hourly'] !== null ? $d->hourlyCount : 0;
            $hours = $d->hours ?: ($count ?: $hours);
            $base = $d->hours ? ($quote['options'][$d->hours] ?? 0.0) : ($count ? round($count * (float) $quote['hourly'], 2) : $amount);
            $amount = $d->amount ?? round($base + ($quote['flat'][$d->flatRule] ?? 0.0), 2);
        }
        $changed = $hours !== $quote['hours'] || abs($amount - $quote['amount']) >= 0.005;
        if (! $changed && ($d->shown === null || abs($d->shown - $quote['amount']) >= 0.005)) {
            $fail('err_changed');   // pencere açıkken saat ilerledi: ekranda görülmeyen tutar yazılmaz
        }
        if ($amount <= 0) {
            $fail($changed ? 'err_zero' : 'err_nothing');
        }
        if ($changed && $d->reason === '') {
            $fail('err_reason');
        }

        return ['hours' => $hours, 'amount' => $amount, 'changed' => $changed, 'reason' => $changed ? $d->reason : null];
    }

    /**
     * Kararı uygular: ücreti 1. pencereye yazar ya da atlamayı denetim kaydına geçirir. İşlem içinde, rezervasyon kilitliyken çağrılır.
     *
     * @param  array<string, mixed>  $plan
     */
    public function apply(Reservation $reservation, array $plan, ?int $userId, ?int $shiftId = null): ?Posting
    {
        $type = $plan['type'];
        $quote = $plan['quote'];
        $computed = ['computed' => $quote['amount'], 'hours' => $quote['hours']];
        if ($plan['skip']) {
            Audit::record('reservation', $reservation->id, $type === 'early_arrival' ? 'early_arrival_fee_skipped' : 'late_departure_fee_skipped', $computed,
                ['amount' => 0], $plan['reason'], $reservation->property_id);

            return null;
        }
        $property = (int) $reservation->property_id;
        $code = self::code($property, $type);
        if (! $code) {
            throw new ReservationException(__('pms.elf.err_no_code', ['type' => __('pms.elf.types.'.$type)]));
        }
        $text = trim((string) GlobalSettings::value($property, 'early_late', $type.'_text')) ?: __('pms.elf.posting_'.$type, ['n' => $plan['hours']]);
        $sequence = DB::table('pms_early_late_fees')->where('reservation_id', $reservation->id)->where('type', $type)->count() + 1;
        $posting = app(PostingService::class)->charge(app(FolioService::class)->window($reservation, 1), $code, $plan['amount'], 1, $text, [
            'source' => self::SOURCES[$type], 'posted_by' => $userId, 'note' => $plan['reason'], 'cashier_shift_id' => $shiftId,
            'no_rebate' => true, 'no_routing' => true,   // Suite8: ücret misafirin folyosunda görünür
            'amount_is_gross' => true, 'idempotency_key' => "elf:{$reservation->id}:{$type}:{$sequence}",
        ]);
        DB::table('pms_early_late_fees')->insert(['property_id' => $property, 'reservation_id' => $reservation->id, 'type' => $type, 'posting_id' => $posting->id,
            'hours' => $plan['hours'], 'amount' => $plan['amount'], 'computed_hours' => $quote['hours'], 'computed_amount' => $quote['amount'],
            'policy_id' => $quote['policy_id'], 'reason' => $plan['reason'], 'posted_by' => $userId, 'created_at' => now()]);
        Audit::record('reservation', $reservation->id, $type === 'early_arrival' ? 'early_arrival_fee' : 'late_departure_fee', $plan['changed'] ? $computed : null,
            ['amount' => $plan['amount'], 'hours' => $plan['hours'], 'posting' => $posting->id], $plan['reason'], $property);

        return $posting;
    }

    /** Elle kayıt neden olmaz (yoksa null). Erken geliş ücreti geliş gününün tamamında, geç ayrılış misafir içerideyken yazılır. */
    public function manualBlocker(Reservation $reservation, string $type): ?string
    {
        if ($reservation->status !== 'in_house') {
            return __('pms.elf.err_in_house');
        }
        $bd = Property::query()->findOrFail($reservation->property_id)->current_business_date->toDateString();
        if ($type === 'early_arrival' && substr((string) $reservation->check_in_business_date, 0, 10) !== $bd) {
            return __('pms.elf.err_arrival_day');
        }

        return self::code((int) $reservation->property_id, $type) ? null : __('pms.elf.err_no_code', ['type' => __('pms.elf.types.'.$type)]);
    }

    /**
     * Folyo → C/O Options → Early Arrival / Late Departure: eylem Do nothing iken de çalışır. Pencere açıldıktan sonra ücret yazıldıysa (çift
     * tıklama, başka kullanıcı) reddedilir; geçerli ücret varken ikinci ücret tutar değiştirme yetkisi ve neden ister.
     */
    public function postManual(Reservation $reservation, string $type, EarlyLateDecision $decision, ?int $userId, ?int $shiftId = null): Posting
    {
        return DB::transaction(function () use ($reservation, $type, $decision, $userId, $shiftId) {
            ReservationLock::rows([$reservation->id]);
            $reservation = Reservation::query()->findOrFail($reservation->id);
            if ($blocker = $this->manualBlocker($reservation, $type)) {
                throw new ReservationException($blocker);
            }
            $quote = $this->quote($reservation, $type);
            $live = $this->live($reservation, $type)->count();
            if ($decision->count !== $live) {
                throw new EarlyLateFeeException($type, $quote, __('pms.elf.err_posted'));
            }
            if ($live && (! $decision->canOverwrite || $decision->reason === '')) {
                throw new EarlyLateFeeException($type, $quote, __($decision->canOverwrite ? 'pms.elf.err_second_reason' : 'pms.elf.err_second_right'));
            }
            $plan = $this->resolve($quote, $decision) + ['type' => $type, 'quote' => $quote, 'skip' => false];
            $plan['reason'] ??= $decision->reason ?: null;

            return $this->apply($reservation, $plan, $userId, $shiftId) ?? throw new ReservationException(__('pms.elf.err_nothing'));
        }, PostingService::ATTEMPTS);
    }

    /** Geçerli ücretlerin kayıtları (aktarılan ve bölünen kopyalar izlenir; düzeltmeyle çevrilen sayılmaz). @return Collection<int, Posting> */
    public function live(Reservation $reservation, string $type): Collection
    {
        return $this->postings($reservation->id, $type)->filter(fn (Posting $p) => $p->lineage()->contains(fn ($x) => ! $x->reversed_by_id))->values();
    }

    /** @return Collection<int, Posting> */
    private function postings(int $reservationId, string $type): Collection
    {
        return Posting::query()->whereIn('id', DB::table('pms_early_late_fees')->where('reservation_id', $reservationId)->where('type', $type)->select('posting_id'))->orderBy('id')->get();
    }

    /** Paylaşılan oda: aynı geliş / ayrılış gününde ücreti yazılmış paylaşanın onay numarası (oda başına bir ücret). */
    private function sharerFee(Reservation $reservation, string $type): ?string
    {
        if (! $reservation->share_group_id) {
            return null;
        }
        $day = $type === 'early_arrival' ? 'arrival_date' : 'departure_date';

        return Reservation::query()->where('share_group_id', $reservation->share_group_id)->where('id', '<>', $reservation->id)
            ->where($day, $reservation->{$day}->toDateString())->where('room_id', $reservation->room_id)->orderBy('id')->get()
            ->first(fn (Reservation $r) => $this->live($r, $type)->isNotEmpty())?->confirmation_number;
    }

    /**
     * Fee history for this reservation: Post Time, For Hours, Post Amount, Type (EA / LD).
     *
     * @return list<array{time: string, hours: int, amount: float, type: string, reversed: bool}>
     */
    public function history(Reservation $reservation): array
    {
        $live = collect(self::TYPES)->flatMap(fn ($t) => $this->live($reservation, $t)->pluck('id'))->all();

        return DB::table('pms_early_late_fees')->where('reservation_id', $reservation->id)->orderBy('id')->get()
            ->map(fn ($f) => ['time' => CarbonImmutable::parse($f->created_at)->format('d.m.Y H:i'), 'hours' => (int) $f->hours, 'amount' => (float) $f->amount,
                'type' => self::SHORT[$f->type], 'reversed' => ! in_array((int) $f->posting_id, $live, true)])->all();
    }

    /**
     * Girişi geri alma: erken geliş ücreti girişin kaydıdır, tek başına geri almayı engellemez ve girişle birlikte çevrilir. Aktarılmış,
     * bölünmüş, düzeltilmiş ya da faturalı ücret bu listede yoktur (geri alma önceki gibi reddedilir). Eşitlemede uygulanmaz.
     *
     * @return Collection<int, Posting>
     */
    public function undoable(Reservation $reservation): Collection
    {
        if (SyncContext::syncing()) {
            return collect();
        }

        return $this->postings($reservation->id, 'early_arrival')
            ->filter(fn (Posting $p) => ! $p->invoice_id && $p->lineage()->every(fn ($x) => $x->id === $p->id || $x->reversed_by_id))->values();
    }

    public function reverseOnUndoCheckIn(Reservation $reservation, ?int $userId): void
    {
        foreach ($this->undoable($reservation)->whereNull('reversed_by_id') as $posting) {
            app(PostingService::class)->reverse($posting, null, __('pms.elf.reversed_note'), $userId);
            Audit::record('reservation', $reservation->id, 'early_arrival_fee_reversed', ['amount' => (float) $posting->amount], ['posting' => $posting->id], null, $reservation->property_id);
        }
    }

    /**
     * Pencerenin verisi (oturumda taşınır; reservations/_early-late-fee).
     *
     * @param  'check_in'|'check_out'|'manual'  $mode
     * @param  array<string, mixed>  $fields  işlemin ilk isteğindeki alanlar (aynen yeniden gönderilir)
     * @return array<string, mixed>
     */
    public function dialog(Reservation $reservation, string $mode, string $url, array $quote, array $fields = [], ?string $error = null, ?string $blocker = null): array
    {
        return ['mode' => $mode, 'url' => $url, 'quote' => $quote, 'error' => $error, 'blocker' => $blocker, 'closed' => $reservation->status === 'checked_out', 'history' => $this->history($reservation),
            'fields' => array_filter(array_diff_key($fields, array_flip(['_token', ...EarlyLateDecision::FIELDS])), 'is_scalar'),
            'input' => $error ? array_filter(request()->only(EarlyLateDecision::FIELDS), 'is_scalar') : [],
            'count' => $this->live($reservation, $quote['type'])->count(), 'guest' => trim($reservation->confirmation_number.' '.$reservation->profile?->display_name),
            'can_overwrite' => EarlyLateDecision::canOverwrite(), 'can_cancel' => EarlyLateDecision::canCancel()];
    }
}
