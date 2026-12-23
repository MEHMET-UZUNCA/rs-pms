<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Reservation → Waitlist (Suite8): bekleme listesindeki rezervasyonlar geliş gününe, sonra önceliğe göre (1 en önce, boş en sonda), eşitse
 * kayıt sırasıyla; kalış boyunca en az boş oda sayısı, öncelik / neden değişikliği ve kesinleştirme (navigatördeki Alt+W ile aynı işlem).
 */
class WaitlistController extends Controller
{
    /** Öncelik 1 (en önce) – 9 */
    public const MAX_PRIORITY = 9;

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $bd = $p->current_business_date->toImmutable();
        $from = BusinessDateInput::parse((string) $request->query('from', ''), $bd);
        $to = BusinessDateInput::parse((string) $request->query('to', ''), $bd);
        $rows = Reservation::query()->where('property_id', $p->id)->where('status', 'waitlist')
            ->with(['profile:id,display_name', 'roomType:id,code', 'rateCode:id,code'])
            ->when($from, fn ($q) => $q->where('arrival_date', '>=', $from->toDateString()))
            ->when($to, fn ($q) => $q->where('arrival_date', '<=', $to->toDateString()))
            ->when($request->query('room_type'), fn ($q, $type) => $q->where('room_type_id', (int) $type))
            ->when($request->query('reason'), fn ($q, $reason) => $q->where('waitlist_reason_code_id', (int) $reason))
            ->orderBy('arrival_date')->orderByRaw('CASE WHEN waitlist_priority IS NULL THEN 1 ELSE 0 END')->orderBy('waitlist_priority')->orderBy('id')
            ->limit(500)->get();
        self::available($rows, $p->id, $bd->toDateString());

        return view('reservations.waitlist', [
            'rows' => $rows, 'businessDate' => $bd, 'from' => $from, 'to' => $to, 'filters' => $request->query(),
            'reasons' => self::reasons($p->id, $rows->pluck('waitlist_reason_code_id')->filter()->all()),
            'roomTypes' => DB::table('pms_room_types')->where('property_id', $p->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('sort')->orderBy('code')->get(['id', 'code']),
            'firms' => DB::table('pms_profiles')->whereIn('id', $rows->pluck('agent_profile_id')->merge($rows->pluck('company_profile_id'))->filter()->unique())->pluck('display_name', 'id'),
        ]);
    }

    public function update(Request $request, Reservation $reservation): RedirectResponse
    {
        $p = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $p->id, 404);
        $data = $request->validate(self::rules($p->id, $reservation), [], self::labels());
        // Satır kilitlenir: bu arada kesinleşen / iptal edilen rezervasyona yazılmaz
        $saved = DB::transaction(function () use ($reservation, $data, $request) {
            $row = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($row->status !== 'waitlist') {
                return false;
            }
            $row->update(['waitlist_priority' => $data['waitlist_priority'] ?? null, 'waitlist_reason_code_id' => $data['waitlist_reason_code_id'] ?? null,
                'updated_by' => $request->user()->id]);

            return true;
        });

        return $saved ? back()->with('status', __('pms.card.saved', ['no' => $reservation->confirmation_number])) : back()->with('error', __('pms.waitlist.err_status'));
    }

    /** Öncelik ve neden kuralları (liste ve rezervasyon kartı). Pasif neden yeni seçilemez, kayıttaki kalabilir. @return array<string, list<mixed>> */
    public static function rules(int $propertyId, ?Reservation $reservation): array
    {
        return ['waitlist_priority' => ['nullable', 'integer', 'between:1,'.self::MAX_PRIORITY],
            'waitlist_reason_code_id' => ['nullable', 'integer', Rule::exists('pms_reason_codes', 'id')->where('property_id', $propertyId)->where('category', 'waitlist')
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', (int) ($reservation?->waitlist_reason_code_id ?? 0)))]];
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return ['waitlist_priority' => __('pms.waitlist.priority'), 'waitlist_reason_code_id' => __('pms.waitlist.reason')];
    }

    /** Etkin nedenler ve kayıtlarda seçili olan pasifler. @param array<int, mixed> $keep */
    public static function reasons(int $propertyId, array $keep = []): Collection
    {
        return DB::table('pms_reason_codes')->where('property_id', $propertyId)->where('category', 'waitlist')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $keep))->orderBy('code')->get(['id', 'code', 'name', 'is_active']);
    }

    /** Her satıra kalıştaki en az boş oda (free); günlerden biri müsaitlik tablosunda yoksa ya da geliş geçmişse null. Bekleme listesi raporu da kullanır. */
    public static function available(Collection $rows, int $propertyId, string $bd): void
    {
        $open = $rows->filter(fn ($r) => $r->arrival_date->toDateString() >= $bd);
        $days = $open->isEmpty() ? collect() : DB::table('pms_inventory_daily')->where('property_id', $propertyId)->whereIn('room_type_id', $open->pluck('room_type_id')->unique())
            ->whereBetween('date', [$open->min('arrival_date')->toDateString(), $open->max('departure_date')->toDateString()])
            ->get(['room_type_id', 'date', 'available'])->groupBy('room_type_id')->map(fn ($g) => $g->mapWithKeys(fn ($d) => [substr((string) $d->date, 0, 10) => (int) $d->available]));
        foreach ($rows as $r) {
            $free = [];
            $day = $r->arrival_date->toImmutable();
            $last = $r->departure_date->toImmutable()->subDay()->max($day);   // günübirlik: geliş günü
            for (; $day->lte($last); $day = $day->addDay()) {
                $free[] = $days[$r->room_type_id][$day->toDateString()] ?? null;
            }
            $r->setAttribute('free', in_array(null, $free, true) || $r->arrival_date->toDateString() < $bd ? null : min($free));
        }
    }
}
