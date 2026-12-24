<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Profiles\Services\ProfileDuplicateService;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationService;
use App\Http\Controllers\Controller;
use App\Rules\NotMergedProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Suite8 Options → Share with new reservation (Reservation Manual 8.9, s. 234): misafir aranır ya da yeni profil açılır, asıl kaydın kopyası
 * aynı odada paylaşımlı açılır, asıl kaydın master olup olmayacağı sorulur. Kurallar: ReservationService::shareWithNew.
 */
class ShareNewReservationController extends Controller
{
    public function create(Reservation $reservation, ReservationService $service): View|RedirectResponse
    {
        abort_unless((int) $reservation->property_id === (int) app(Property::class)->id, 404);
        try {
            [$from, $to] = $service->newSharerStay($reservation);
        } catch (ReservationException $e) {
            return redirect()->route('reservations.edit', $reservation)->with('error', $e->getMessage());
        }

        return view('reservations.share-new', ['r' => $reservation->load(['profile', 'room', 'roomType', 'rateCode']), 'from' => $from, 'to' => $to,
            'members' => implode(',', $this->members($reservation)),
            // Çift fiyatı bölmek için ikinci kayıt 0 yetişkinle açılır (s. 233): asıl kayıttaki kişi iki kez sayılmaz
            'adults' => (int) $reservation->adults > 1 ? 0 : 1,
            'copies' => array_values(array_intersect($service->shareCopyChoices($reservation), $this->copyable())),
            'priceBlocked' => array_diff($service->shareCopyChoices($reservation), $this->copyable()) !== [],
            'hasRoles' => $reservation->share_role !== null,
            'countries' => DB::table('pms_countries')->orderBy('code')->get(['code', 'name_en', 'name_tr'])]);
    }

    public function store(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $property = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $property->id, 404);
        if ($use = (int) $request->input('use_profile_id')) {   // kopya adaylardan "var olanı kullan"
            $request->merge(['profile_id' => $use]);
        }
        $data = $request->validate([
            'profile_id' => ['nullable', 'integer', Rule::exists('pms_profiles', 'id')->where('property_id', $property->id)->whereNull('deleted_at'), new NotMergedProfile],
            'last_name' => [Rule::requiredIf(! $request->input('profile_id')), 'nullable', 'string', 'max:100'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'nationality_code' => ['nullable', Rule::exists('pms_countries', 'code')],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:190'],
            'adults' => ['required', 'integer', 'min:0', 'max:20'],
            'share_master' => ['nullable', 'boolean'],
            'copy' => ['nullable', 'array'], 'copy.*' => ['string', Rule::in($this->copyable())],
            'members' => ['required', 'string', 'regex:/^\d+(,\d+)*$/', 'max:1000'],
        ], [], ['last_name' => __('pms.card.last_name'), 'adults' => __('pms.card.adults'), 'share_master' => __('pms.share.type'), 'members' => __('pms.share.title'),
            'copy' => __('pms.share.new_copy'), 'copy.*' => __('pms.share.new_copy')]);

        if ($done = $this->repeated($reservation, $data, (int) $request->user()->id)) {
            return $this->opened($reservation, $done);
        }
        if (empty($data['profile_id']) && ! $request->boolean('duplicates_confirmed') && ProfileDuplicateService::enabled($property->id, false)) {
            $duplicates = app(ProfileDuplicateService::class)->find($property->id, 'individual', $data, null, ProfileDuplicateService::nameOnly($property->id));   // HATA-122
            if ($duplicates->isNotEmpty()) {
                return back()->withInput()->with('duplicates', $duplicates->map(fn ($d) => (array) $d)->all());
            }
        }
        try {
            $new = DB::transaction(function () use ($request, $reservation, $service, $data, $property) {
                $service->lockForWrite($reservation);
                // Çift tıklama: ikinci istek kilidi bekler, birincinin açtığı kaydı görür ve yeniden açmaz
                if ($done = $this->repeated($reservation, $data, (int) $request->user()->id)) {
                    return $done;
                }
                if (array_diff($this->members($reservation), $this->known($data))) {
                    throw new ReservationException(__('pms.share.err_new_changed'));
                }
                $profileId = (int) (($data['profile_id'] ?? null) ?: ReservationCardController::newGuest((int) $property->id, $data, $request->user()->id));

                return $service->shareWithNew($reservation, $profileId, (int) $data['adults'], (bool) ($data['share_master'] ?? false), $request->user()->id,
                    array_values($data['copy'] ?? []));
            });
        } catch (ReservationException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return $this->opened($reservation, $new)->with('warning', $service->takeWarnings());
    }

    /** @return list<string> kullanıcının kopyalayabilecekleri: elle fiyat, kartta elle fiyat vermekle aynı yetkiyi ister */
    private function copyable(): array
    {
        return array_values(array_diff(ReservationService::SHARE_COPY, Gate::allows('permission', 'reservations.rate_override') ? [] : ['manual_price']));
    }

    private function opened(Reservation $original, Reservation $new): RedirectResponse
    {
        return redirect()->route('reservations.edit', $new)->with('status', __('pms.share.new_done', ['no' => $new->confirmation_number, 'original' => $original->confirmation_number]));
    }

    /** @return list<int> kaydın paylaşım grubu (kendisi dahil) */
    private function members(Reservation $reservation): array
    {
        $group = DB::table('pms_reservations')->where('id', $reservation->id)->value('share_group_id');

        return $group ? DB::table('pms_reservations')->where('share_group_id', $group)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all() : [(int) $reservation->id];
    }

    /** @return list<int> ekran açıldığındaki grup */
    private function known(array $data): array
    {
        return array_map('intval', explode(',', $data['members']));
    }

    /** Aynı ekranın yeniden gönderilmesi: ekran açıldıktan sonra bu kullanıcının aynı misafirle açtığı paylaşan kayıt. */
    private function repeated(Reservation $reservation, array $data, int $userId): ?Reservation
    {
        $added = array_diff($this->members($reservation), $this->known($data));
        if (! $added) {
            return null;
        }
        $first = trim((string) ($data['first_name'] ?? ''));
        $name = trim((string) ($data['last_name'] ?? '')).($first !== '' ? ', '.$first : '');

        return Reservation::query()->with('profile')->whereIn('id', $added)->where('created_by', $userId)->orderBy('id')->get()
            ->first(fn (Reservation $r) => empty($data['profile_id']) ? $r->profile?->display_name === $name : (int) $r->profile_id === (int) $data['profile_id']);
    }
}
