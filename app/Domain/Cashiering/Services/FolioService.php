<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Reservations\Support\ReservationLock;
use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\NumberSequenceService;
use App\Domain\Reservations\Models\Reservation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Folyo pencereleri (Fidelio 1–8): ihtiyaç olunca açılır; pencere 1 girişte açılır. */
class FolioService
{
    public function __construct(private readonly NumberSequenceService $numbers) {}

    public function window(Reservation $reservation, int $window): Folio
    {
        if ($window < 1 || $window > 8) {
            throw new PostingException(__('pms.err.window_range'));
        }

        return DB::transaction(function () use ($reservation, $window) {
            ReservationLock::rows([$reservation->id]);   // rezervasyon folyodan önce
            $existing = Folio::query()->where('reservation_id', $reservation->id)->where('window', $window)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            $property = Property::query()->findOrFail($reservation->property_id);
            $type = self::windowType((int) $reservation->property_id, $window);

            return Folio::create([
                'property_id' => $reservation->property_id, 'folio_number' => $this->numbers->next($reservation->property_id, 'folio'),
                'type' => 'guest', 'reservation_id' => $reservation->id, 'window' => $window, 'payee_profile_id' => self::payeeFor($reservation, $type),
                'window_type_id' => $type?->id, 'opened_business_date' => $property->current_business_date->toDateString(),
            ]);
        });
    }

    /** SORU-19 / 6: sistemin kurduğu pencere tipleri (kod => kurulumdaki Türkçe ad). Düşük m: ad değiştirilmediyse ekranda dil dosyasındaki ad. */
    public const DEFAULT_WINDOW_TYPES = ['GST' => 'Misafir', 'CMP' => 'Şirket', 'EXT' => 'Ekstra', 'AGT' => 'Acente'];

    /**
     * Pencere numarası => ekranda gösterilen tip adı. Sistemin kurduğu tip adı değiştirilmemişse kullanıcının dilinde (pms.billing.window_types),
     * otelin girdiği / değiştirdiği ad olduğu gibi.
     *
     * @return Collection<int, string>
     */
    public static function windowTypeNames(int $propertyId): Collection
    {
        return DB::table('pms_window_types')->where('property_id', $propertyId)->whereNotNull('window')->orderBy('id')->get(['window', 'code', 'name'])
            ->unique('window')->mapWithKeys(fn ($t) => [(int) $t->window => (self::DEFAULT_WINDOW_TYPES[$t->code] ?? null) === $t->name
                ? __('pms.billing.window_types.'.$t->code) : $t->name]);
    }

    /** SORU-19 / 6: pencere numarasının tipi (Suite8 Billing Window Types; varsayılan 1 misafir, 2 şirket, 3 ekstra, 4 acente). */
    public static function windowType(int $propertyId, int $window): ?object
    {
        return DB::table('pms_window_types')->where('property_id', $propertyId)->where('window', $window)->orderBy('id')->first(['id', 'code', 'name', 'payee']);
    }

    /** Pencerenin ödeyeni tipten: şirket / acente tipinde rezervasyonun şirketi / acentesi (yoksa misafir). */
    public static function payeeFor(Reservation $reservation, ?object $type): ?int
    {
        return match ($type?->payee) {
            'company' => $reservation->company_profile_id ?: $reservation->profile_id,
            'travel_agent' => $reservation->agent_profile_id ?: $reservation->profile_id,
            default => $reservation->profile_id,
        };
    }

    /**
     * Rezervasyonsuz hesap (Fidelio "New Financial Account", PM hesabı) açma / düzenleme.
     * Numara verilmezse sıradaki folyo numarası alınır. Başlangıç tarihi iş gününden sonraysa hesap "beklenen" olur
     * (actual_from boş); gece kapanışı o gün açar ya da durdurur (NightAuditAnswers: expected_accounts).
     *
     * @param  array<string, mixed>  $data
     */
    public function saveAccount(int $propertyId, array $data, ?Folio $folio, ?int $userId): Folio
    {
        return DB::transaction(function () use ($propertyId, $data, $folio, $userId) {
            $bd = Property::query()->findOrFail($propertyId)->current_business_date->toDateString();
            $number = trim((string) ($data['folio_number'] ?? ''));
            unset($data['folio_number']);

            if ($folio) {
                if ($number !== '' && $number !== $folio->folio_number) {
                    $data['folio_number'] = $number;
                }
                if (! $folio->actual_from && (! $data['valid_from'] || $data['valid_from'] <= $bd)) {
                    $data['actual_from'] = $bd;
                }
                $folio->update($data);

                return $folio->fresh();
            }

            $from = $data['valid_from'] ?: $bd;
            $data['valid_from'] = $from;

            return Folio::create($data + [
                'property_id' => $propertyId, 'folio_number' => $number !== '' ? $number : $this->numbers->next($propertyId, 'folio'),
                'type' => 'house_account', 'window' => 1, 'status' => 'open',
                'actual_from' => $from <= $bd ? $bd : null, 'opened_business_date' => $bd, 'opened_by' => $userId,
            ]);
        });
    }
}
