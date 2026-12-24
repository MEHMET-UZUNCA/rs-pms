<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Cashiering\Models\Folio;
use App\Domain\Cashiering\Services\PostingService;
use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Services\HousekeepingService;
use App\Domain\Housekeeping\Support\UndoRoomStatus;
use App\Domain\Inventory\Models\Room;
use App\Domain\Migration\LegacyFolio;
use App\Domain\Migration\LegacyRawRecordView;
use App\Domain\NightAudit\Support\BusinessDayWindow;
use App\Domain\Reservations\Exceptions\DirtyRoomException;
use App\Domain\Reservations\Exceptions\EarlyLateFeeException;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\AcceptableWaitlist;
use App\Domain\Reservations\Services\BookingRules;
use App\Domain\Reservations\Services\CancellationPenaltyService;
use App\Domain\Reservations\Services\EarlyLateFeeService;
use App\Domain\Reservations\Services\ManualNoShow;
use App\Domain\Reservations\Services\ReservationExtrasService;
use App\Domain\Reservations\Services\ReservationOptionsService;
use App\Domain\Reservations\Services\ReservationService;
use App\Domain\Reservations\Support\EarlyLateDecision;
use App\Domain\Reservations\Support\PolicyActions;
use App\Domain\Reservations\Support\ReservationOptions;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AmountInput;
use App\Support\Audit\Audit;
use App\Support\BusinessDateInput;
use App\Support\Like;
use App\Support\UserPreferences;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Rezervasyon Navigatörü (Fidelio "Reservation Navigator"): üstte sorgu, ortada sonuç, altta seçili kaydın ağacı ve bilgi paneli.
 * Hızlı filtreler Fidelio ile aynı: Alt+1 içeride … Alt+5 ileri tarihli, Alt+6 … Alt+0 rezervasyonsuz hesaplar (FA).
 */
class NavigatorController extends Controller
{
    public const FILTERS = [
        'in-house' => ['İçeridekiler', 'alt+1'], 'upcoming' => ['Bugün gelecekler', 'alt+2'], 'departing' => ['Bugün gidecekler', 'alt+3'],
        'departed' => ['Çıkış yapmış', 'alt+4'], 'future' => ['İleri tarihli', 'alt+5'],
        'tentative' => ['Opsiyon / bekleme', ''], 'cancelled' => ['İptal', ''], 'no-show' => ['No-show', ''], 'web' => ['Web', ''], 'deposit' => ['Depozito', ''],   // kısayolsuz (Alt+Shift Windows'ta dil değiştirir)
        'fa' => ['İçerideki FA', 'alt+6'], 'fa-opening' => ['Bugün açılacak FA', 'alt+7'], 'fa-closing' => ['Bugün kapanacak FA', 'alt+8'],
        'fa-closed' => ['Kapanmış FA', 'alt+9'], 'fa-future' => ['İleri tarihli FA', 'alt+0'],
    ];

    public const STATUSES = [
        'confirmed' => 'Kesin', 'tentative' => 'Opsiyon', 'waitlist' => 'Bekleme listesi', 'in_house' => 'İçeride',
        'checked_out' => 'Çıkış yaptı', 'cancelled' => 'İptal', 'no_show' => 'No-show',
    ];

    private const LIMIT = 500;

    /** Navigatör kolonları (Fidelio grid gibi kullanıcı seçer ve sıralar); varsayılanda gece ve fiyat kodu kapalı (alt panelde var). */
    public const COLUMNS = ['room', 'guest', 'arrival', 'departure', 'nights', 'room_type', 'rate_code', 'pax', 'company', 'status', 'balance', 'conf_no'];

    public const DEFAULT_COLUMNS = ['room', 'guest', 'arrival', 'departure', 'room_type', 'pax', 'company', 'status', 'balance', 'conf_no'];

    public const PANELS = ['none' => 0, 's' => 'h-32', 'm' => 'h-48', 'l' => 'h-72'];

    /** Gruplama (Elektraweb "tek tıkla gruplama"): grup başında rezervasyon, kişi ve bakiye ara toplamı. Kullanıcıya özel saklanır. */
    public const GROUPS = ['none', 'company', 'room_type', 'board', 'rate_code', 'status', 'nationality', 'arrival'];

    /** @return list<string> kullanıcının kolonları (sırayla) */
    public static function columns(?User $user): array
    {
        $saved = UserPreferences::get($user, 'navigator.columns');
        $cols = is_array($saved) ? array_values(array_intersect($saved, self::COLUMNS)) : [];

        return $cols ?: self::DEFAULT_COLUMNS;
    }

    public function index(Request $request): View
    {
        $property = app(Property::class);
        $bd = CarbonImmutable::parse($property->current_business_date);
        $filter = $request->query('f');
        $hasQuery = collect(['name', 'room', 'no', 'company', 'arrival', 'departure', 'stay', 'status'])->contains(fn ($k) => filled($request->query($k)));
        $filter = array_key_exists((string) $filter, self::FILTERS) ? $filter : ($hasQuery ? null : 'in-house');
        $arrival = BusinessDateInput::parse($request->query('arrival'), $bd);
        $departure = BusinessDateInput::parse($request->query('departure'), $bd);

        $isFa = $filter && str_starts_with($filter, 'fa');
        $rows = $isFa ? $this->financialAccounts($property->id, $filter, $bd, $request) : $this->reservations($property->id, $filter, $bd, $request, $arrival, $departure);

        if ($request->filled('group') && in_array($request->query('group'), self::GROUPS, true)) {
            UserPreferences::set($request->user(), 'navigator.group', $request->query('group') === 'none' ? null : $request->query('group'));
        }
        $group = $isFa ? 'none' : (string) UserPreferences::get($request->user(), 'navigator.group', 'none');
        $groups = [];
        if ($group !== 'none') {
            $label = fn ($r) => match ($group) {
                'company' => $r->agent_name ?? $r->company_name ?? __('pms.res.group_none'),
                'room_type' => $r->roomType?->code ?? '—',
                'board' => $r->rateCode?->package?->code ?? __('pms.rates.no_board'),
                'rate_code' => $r->rateCode?->code ?? '—',
                'status' => __('pms.res.statuses.'.$r->status),
                'nationality' => $r->profile?->nationality_code ?? '—',
                'arrival' => $r->arrival_date?->format('d.m.Y') ?? '—',
            };
            $rows->each(fn ($r) => $r->setAttribute('group_label', (string) $label($r)));
            // Gruplar ada (geliş gününde tarihe) göre; grup içinde önceki sıra korunur
            $order = $rows->values()->keys()->combine($rows->values()->map->id)->flip();
            $rows = $rows->sortBy([fn ($a, $b) => $group === 'arrival' ? $a->arrival_date <=> $b->arrival_date : strcmp(mb_strtolower($a->group_label), mb_strtolower($b->group_label)),
                fn ($a, $b) => $order[$a->id] <=> $order[$b->id]])->values();
            $groups = $rows->groupBy('group_label')->map(fn ($g) => ['count' => $g->count(), 'pax' => $g->sum('adults') + $g->sum('children'),
                'balance' => round($g->sum(fn ($r) => (float) $r->balance), 2)])->all();
        }

        return view('reservations.navigator', [
            'rows' => $rows, 'isFa' => $isFa, 'filter' => $filter, 'group' => $group, 'groups' => $groups, 'businessDate' => $bd, 'limit' => self::LIMIT,
            'query' => [
                'name' => (string) $request->query('name'), 'room' => (string) $request->query('room'), 'no' => (string) $request->query('no'),
                'company' => (string) $request->query('company'), 'status' => (string) $request->query('status'),
                'arrival' => $arrival?->format('d.m.Y') ?? (string) $request->query('arrival'), 'departure' => $departure?->format('d.m.Y') ?? (string) $request->query('departure'),
                'stay' => BusinessDateInput::parse($request->query('stay'), $bd)?->format('d.m.Y') ?? '',
            ],
            'selected' => (int) $request->query('selected', session('selected', 0)),
            'columns' => self::columns($request->user()), 'panel' => UserPreferences::get($request->user(), 'navigator.panel', 'm'),
            'cancelReasons' => DB::table('pms_reason_codes')->where('property_id', $property->id)->where('category', 'cancellation')
                ->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    /** Seçili rezervasyonun alt paneli (ağaç + bilgi). Satır seçilince sayfa yenilenmeden yüklenir. */
    public function summary(Reservation $reservation): View
    {
        $this->authorizeProperty($reservation->property_id);
        $reservation->load(['profile.communications', 'profile.addresses', 'roomType', 'room', 'rateCode', 'reservationType', 'folios']);
        $profiles = DB::table('pms_profiles')->whereIn('id', array_filter([$reservation->company_profile_id, $reservation->agent_profile_id,
            $reservation->source_profile_id, $reservation->group_profile_id]))->pluck('display_name', 'id');
        $history = DB::table('pms_reservations')->where('profile_id', $reservation->profile_id)->where('id', '<>', $reservation->id)
            ->where('status', 'checked_out')->count();

        // Fidelio folyo arşivine bağlantı: görme + folyo yetkisi yeter; Fidelio kaydı ekranı düzenleme ister (QA aw)
        $fidelioFolio = auth()->user()?->can('permission', 'cashiering.billing')
            && $reservation->legacy_system === LegacyRawRecordView::SYSTEM && $reservation->legacy_id !== null && $reservation->profile?->anonymized_at === null
            && LegacyFolio::has((int) $reservation->property_id, LegacyRawRecordView::baseId($reservation));

        return view('reservations._summary', ['r' => $reservation, 'profiles' => $profiles, 'history' => $history,
            'statusLabel' => __('pms.res.statuses.'.$reservation->status), 'fidelioFolio' => $fidelioFolio]);
    }

    public function folioSummary(Folio $folio): View
    {
        $this->authorizeProperty($folio->property_id);
        $postings = DB::table('pms_postings as p')->join('pms_transaction_codes as tc', 'tc.id', '=', 'p.transaction_code_id')
            ->where('p.folio_id', $folio->id)->orderByDesc('p.id')->limit(8)
            ->get(['p.business_date', 'tc.code', 'tc.name', 'p.amount', 'p.description']);

        return view('reservations._folio_summary', ['folio' => $folio, 'postings' => $postings]);
    }

    /** Fidelio "Check In" — seçili rezervasyonun girişi (oda atanmış ve geliş günü bugün olmalı). */
    public function checkIn(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->authorizeProperty($reservation->property_id);
        $canDirty = Gate::allows('permission', 'reservations.dirty_check_in');
        // Suite8: odasız gelişte Giriş oda seçtirir; seçilen oda mevcut atama servisiyle (çakışma, arıza, Oda değiştirilmez denetimleri)
        // atanır ve aynı işlemde giriş yapılır — giriş reddedilirse atama da geri alınır
        $roomId = $reservation->room_id ? null : ($request->integer('room_id') ?: null);
        $room = $roomId ? Room::query()->where('property_id', $reservation->property_id)->whereKey($roomId)->firstOrFail() : null;
        try {
            DB::transaction(function () use ($service, $reservation, $room, $request, $canDirty) {
                if ($room) {
                    $service->assignRoom($reservation, $room, $request->user()->id);
                    $reservation->refresh();
                }
                $service->checkIn($reservation, $request->user()->id, $canDirty && $request->boolean('dirty_ok'), EarlyLateDecision::fromRequest($request));
            });
        } catch (DirtyRoomException $e) {
            // HATA-94: kirli oda — yetkiliye "yine de giriş" onayı, yetkisize engel
            if (! $canDirty) {
                return back()->with('error', __('pms.res.dirty_no_permission', ['room' => $e->room]))->with('selected', $reservation->id);
            }

            return back()->with('alerts', [$e->getMessage()])->with('alerts_confirm', route('reservations.check-in', $reservation))
                ->with('alerts_fields', array_filter(['dirty_ok' => '1', 'room_id' => $room?->id]))->with('alerts_button', __('pms.res.dirty_check_in_anyway'))->with('selected', $reservation->id);
        } catch (EarlyLateFeeException $e) {   // Suite8 Early Arrival Ask: giriş yapılmadı (oda ataması da geri alındı), ücret sorulur
            return back()->with('early_late_fee', app(EarlyLateFeeService::class)->dialog($reservation->fresh(), 'check_in', route('reservations.check-in', $reservation), $e->quote,
                $request->only(['dirty_ok', 'room_id']), $e->error))->with('selected', $reservation->id);
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage())->with('selected', $reservation->id);
        }

        $reservation->refresh();
        $sharers = $service->sharersToCheckIn($reservation);
        // Suite8 Show billing after check-in: tekli girişten sonra folyo açılır; girişi sorulacak paylaşan varsa önce o sorulur
        $billing = ! $sharers && ReservationOptions::get((int) $reservation->property_id)['show_billing_after_check_in'] && Gate::allows('permission', 'cashiering.billing');
        $back = ($billing ? redirect()->route('billing.reservation', $reservation) : back())->with('status', __('pms.res.checked_in', ['name' => $reservation->profile?->display_name, 'room' => $reservation->room?->number]))->with('selected', $reservation->id);
        if ($warnings = $service->takeWarnings()) {
            $back->with('warning', $warnings);
        }
        // Suite8: girişte gösterilecek uyarılar ve notlar
        if ($messages = app(ReservationOptionsService::class)->messagesFor($reservation, 'check_in')) {
            $back->with('alerts', $messages);
        }
        // Suite8 Master / Slave: girişler ayrıdır, girişte paylaşanların girişi sorulur
        if ($sharers) {
            $back->with('share_check_in', $sharers);
        }

        return $back;
    }

    /** Odasız gelişin giriş penceresi: oda tipinde, rezervasyonun oda özelliklerine uyan boş odalar (kartın Oda tercihleri listesi). */
    public function checkInRooms(Reservation $reservation, ReservationExtrasService $extras): View
    {
        $this->authorizeProperty($reservation->property_id);
        $rooms = $reservation->room_id ? collect() : $extras->matchingRooms((int) $reservation->property_id, (int) $reservation->room_type_id,
            $reservation->arrival_date->toDateString(), $reservation->departure_date->toDateString(), $extras->features($reservation), $reservation->id);
        // HATA-158: liste gece çakışmasına bakar; bugün çıkacak misafir hâlâ içerideyse oda şu an dolu. Girişte yalnız gerçekten boş oda
        // seçilir (checkIn de dolu odayı reddeder); dolu oda en sonda pasif. Kartın oda listesi (ileri tarih) değişmez.
        $rooms = $rooms->sortBy(fn ($m) => [$m->fo_status === 'occupied' ? 1 : 0, $m->number])->values();

        return view('reservations._check-in-rooms', ['r' => $reservation, 'rooms' => $rooms]);
    }

    /** Kolon ve alt panel tercihlerini kaydeder (boş liste = varsayılan). */
    public function preferences(Request $request): RedirectResponse
    {
        $data = $request->validate(['cols' => ['nullable', 'array'], 'cols.*' => [Rule::in(self::COLUMNS)],
            'panel' => ['nullable', Rule::in(array_keys(self::PANELS))], 'reset' => ['nullable']]);
        if ($request->boolean('reset')) {
            UserPreferences::set($request->user(), 'navigator', null);
        } else {
            UserPreferences::set($request->user(), 'navigator.columns', array_values(array_unique($data['cols'] ?? [])) ?: null);
            UserPreferences::set($request->user(), 'navigator.panel', $data['panel'] ?? 'm');
        }

        return back()->with('status', __('pms.res.columns_saved'));
    }

    /**
     * HATA-118 (Varsayılan (Suite8)): folyoda geçerli iptal / no-show cezası varsa önce sorulur: "ceza geri alınsın mı" (varsayılan evet,
     * neden zorunlu, yetki cashiering.reverse). Yetkisi olmayan kullanıcıda ceza folyoda kalır. Ceza aynı rezervasyona iki kez yazılmaz.
     */
    public function reinstate(Request $request, Reservation $reservation, ReservationService $service, CancellationPenaltyService $penalties): RedirectResponse
    {
        $this->authorizeProperty($reservation->property_id);
        $live = in_array($reservation->status, ['cancelled', 'no_show'], true) ? $penalties->livePostings($reservation) : collect();
        $canReverse = Gate::allows('permission', 'cashiering.reverse');
        if ($live->isNotEmpty() && ! $request->boolean('penalty_decision')) {
            return back()->with('reinstate_penalty', ['url' => route('reservations.reinstate', $reservation), 'no' => $reservation->confirmation_number,
                'amount' => number_format((float) $live->sum('amount'), 2, ',', '.'), 'can_reverse' => $canReverse])->with('selected', $reservation->id);
        }
        $reverse = $live->isNotEmpty() && $canReverse && $request->boolean('reverse_penalty');
        $data = $request->validate(['reason_code_id' => ['nullable', 'integer', Rule::exists('pms_reason_codes', 'id')->where('property_id', $reservation->property_id)
            ->where('category', 'correction')], 'penalty_note' => ['nullable', 'string', 'max:200']]);
        $note = trim((string) ($data['penalty_note'] ?? ''));
        if ($reverse && $note === '' && empty($data['reason_code_id'])) {
            return back()->with('error', __('pms.res.err_penalty_reason'))->with('reinstate_penalty', ['url' => route('reservations.reinstate', $reservation),
                'no' => $reservation->confirmation_number, 'amount' => number_format((float) $live->sum('amount'), 2, ',', '.'), 'can_reverse' => true])->with('selected', $reservation->id);
        }

        return $this->act($reservation, function () use ($service, $reservation, $request, $reverse, $live, $data, $note) {
            DB::transaction(function () use ($service, $reservation, $request, $reverse, $live, $data, $note) {
                $service->reinstate($reservation, $request->user()->id);
                foreach ($reverse ? $live : [] as $posting) {
                    try {
                        app(PostingService::class)->reverse($posting, isset($data['reason_code_id']) ? (int) $data['reason_code_id'] : null,
                            $note ?: __('pms.res.penalty_reversed_note'), $request->user()->id);
                    } catch (PostingException $e) {
                        throw new ReservationException($e->getMessage());
                    }
                }
                if ($reverse) {
                    Audit::record('reservation', $reservation->id, 'penalty_reversed_on_reinstate', null, ['amount' => round((float) $live->sum('amount'), 2)],
                        $note ?: null, $reservation->property_id);
                }
            });
        }, 'pms.res.reinstated', route('reservations.reinstate', [$reservation] + ($live->isNotEmpty()   // low c: "yine de" ceza kararını korur
            ? array_filter(['penalty_decision' => 1, 'reverse_penalty' => $reverse ? 1 : null, 'reason_code_id' => $data['reason_code_id'] ?? null, 'penalty_note' => $note ?: null])
            : [])), $service);
    }

    /** HATA-123: bekleme listesinden kesinleştir; yer yoksa overbooking yetkilisine "yine de" (kartla aynı kural). */
    public function confirmWaitlist(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->authorizeProperty($reservation->property_id);
        try {
            $service->confirmWaitlist($reservation, $request->user()->id);
        } catch (ReservationException $e) {
            $retry = str_starts_with($e->getMessage(), BookingRules::OVERBOOK_MARK) && Gate::allows('permission', 'reservations.overbooking')
                ? route('reservations.confirm-waitlist', $reservation) : null;

            return back()->with('error', $e->getMessage())->with('overbook_retry', $retry)->with('selected', $reservation->id);
        }

        return back()->with('status', __('pms.res.waitlist_confirmed', ['name' => $reservation->profile?->display_name, 'no' => $reservation->confirmation_number]))
            ->with('warning', $service->takeWarnings())->with('selected', $reservation->id);
    }

    public function undoCheckIn(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $data = $request->validate(['room_status' => ['nullable', Rule::in(HousekeepingService::RETURN_HK_STATUSES)]], [], ['room_status' => __('pms.res.undo_room_status')]);

        return $this->act($reservation, fn () => $service->undoCheckIn($reservation, $request->user()->id, $data['room_status'] ?? null), 'pms.res.check_in_undone');
    }

    /** Girişi geri al penceresinin içeriği (Suite8 Select room status). */
    public function undoCheckInForm(Reservation $reservation, ReservationService $service): View
    {
        $this->authorizeProperty($reservation->property_id);
        $blocker = $service->undoCheckInBlocker($reservation);

        return view('reservations._undo-check-in-form', ['r' => $reservation, 'blocker' => $blocker, 'choices' => $blocker ? null : UndoRoomStatus::choices($reservation),
            'earlyFee' => $blocker ? 0.0 : (float) app(EarlyLateFeeService::class)->undoable($reservation)->whereNull('reversed_by_id')->sum('amount')]);
    }

    /** Reinstate Departed Guest: aynı iş günü, izin front_office.undo_checkout (EKSIK-38). */
    public function undoCheckOut(Request $request, Reservation $reservation, ReservationService $service): RedirectResponse
    {
        $this->authorizeProperty($reservation->property_id);
        $departure = $reservation->departure_date->toDateString();
        try {
            $reservation = $service->undoCheckOut($reservation, $request->user()->id);
        } catch (ReservationException $e) {
            // SORU-11: geri gelen geceler overbooking'e düşerse yetkili "yine de" ile onaylar (kartla aynı kural)
            $retry = str_starts_with($e->getMessage(), BookingRules::OVERBOOK_MARK) && Gate::allows('permission', 'reservations.overbooking')
                ? route('reservations.undo-check-out', $reservation) : null;

            return back()->with('error', $e->getMessage())->with('overbook_retry', $retry)->with('selected', $reservation->id);
        }
        $name = ['name' => $reservation->profile?->display_name, 'no' => $reservation->confirmation_number];
        $message = $reservation->departure_date->toDateString() !== $departure
            ? __('pms.res.check_out_undone_restored', $name + ['date' => $reservation->departure_date->format('d.m')])
            : __('pms.res.check_out_undone', $name);

        return back()->with('status', $message)->with('warning', $service->takeWarnings())->with('selected', $reservation->id);   // 2.1: blok kotası
    }

    /** $overbookRetry: overbooking reddinde yetkiliye "yine de" düğmesi bu adrese overbook=1 ile gönderir (low c — ileti bunu vaat ediyordu). */
    private function act(Reservation $reservation, \Closure $action, string $message, ?string $overbookRetry = null, ?ReservationService $service = null): RedirectResponse
    {
        $this->authorizeProperty($reservation->property_id);
        try {
            $action();
        } catch (ReservationException $e) {
            $retry = $overbookRetry && str_starts_with($e->getMessage(), BookingRules::OVERBOOK_MARK)
                && Gate::allows('permission', 'reservations.overbooking') ? $overbookRetry : null;

            return back()->with('error', $e->getMessage())->with('overbook_retry', $retry)->with('selected', $reservation->id);
        }

        return back()->with('status', __($message, ['name' => $reservation->profile?->display_name, 'no' => $reservation->confirmation_number]))
            ->with('warning', $service?->takeWarnings() ?? [])->with('selected', $reservation->id);   // 2.1: blok kotası uyarısı (geri alma)
    }

    /** Rezervasyon iptali (Fidelio Cancel): neden zorunlu; iptal numarası verilir, oda ve geceler boşalır, durum geçmişine yazılır. */
    /**
     * İptal penceresine gelen ceza bölümü (SORU-19/1): politikadan hesaplanan ceza, "folyoya yaz" (varsayılan işaretli); yetkisi olan
     * tutarı değiştirebilir ya da sıfırlayabilir (neden zorunlu).
     */
    public function penalty(Reservation $reservation, CancellationPenaltyService $penalties): View
    {
        $this->authorizeProperty($reservation->property_id);

        $action = PolicyActions::cancellation((int) $reservation->property_id);

        return view('reservations._cancel-penalty', [
            'action' => $action, 'askText' => PolicyActions::text((int) $reservation->property_id, 'cancellation') ?? __('pms.pol.penalty'),
            'penalty' => $action === 'none' ? null : $penalties->penalty($reservation), 'canOverride' => $action !== 'none' && Gate::allows('permission', 'reservations.cancel_penalty'),
            'taxIncluded' => $penalties->taxIncluded($reservation), 'currency' => Property::query()->findOrFail($reservation->property_id)->base_currency,
        ]);
    }

    public function cancel(Request $request, Reservation $reservation, ReservationService $service, CancellationPenaltyService $penalties): RedirectResponse
    {
        $this->authorizeProperty($reservation->property_id);
        $request->merge(['penalty_amount' => AmountInput::normalize(trim((string) $request->input('penalty_amount')))]);
        $data = $request->validate(['reason_code_id' => ['required', 'integer', Rule::exists('pms_reason_codes', 'id')
            ->where('property_id', $reservation->property_id)->where('category', 'cancellation')],
            'penalty_amount' => ['nullable', 'numeric', 'gte:0', 'max:9999999'], 'penalty_reason' => ['nullable', 'string', 'max:200'],
        ], [], ['reason_code_id' => __('pms.res.cancel_reason'), 'penalty_amount' => __('pms.pol.penalty_amount'), 'penalty_reason' => __('pms.pol.penalty_reason')]);
        // Ceza iptal anında sunucuda yeniden hesaplanır; istemciden gelen tutara güvenilmez. Yetkisiz kullanıcıda "folyoya yaz" kilitlidir:
        // gelen tutar ve kutu yok sayılır, hesaplanan ceza yazılır. Yetkili kullanıcı tutarı değiştirir ya da kutuyu kaldırır (ikisinde de neden
        // zorunlu). Ceza bölümü pencerede yüklenmediyse (penalty_shown yok) hesaplanan ceza yazılır.
        $previous = (string) $reservation->status;
        // Suite8 Policies 6 (PolicyActions): Do nothing = ceza yok; Ask = pencerede sorulur, iptal eden kişi "folyoya yaz"ı kaldırırsa ceza
        // yazılmaz (neden istenmez, denetim kaydı); Automatic = yalnız yetkili kişi sıfırlar ya da değiştirir (neden zorunlu).
        $action = PolicyActions::cancellation((int) $reservation->property_id);
        $computed = $action === 'none' ? null : $penalties->penalty($reservation);
        $computedAmount = round((float) ($computed['amount'] ?? 0), 2);
        $shown = $request->boolean('penalty_shown');
        $override = $action !== 'none' && $shown && Gate::allows('permission', 'reservations.cancel_penalty');
        $reason = trim((string) ($data['penalty_reason'] ?? ''));
        $amount = $computedAmount;
        $post = $computedAmount > 0;
        $skipped = false;
        $declined = $action === 'ask' && $shown && $computedAmount > 0 && ! $request->boolean('post_penalty');
        if ($declined) {
            $post = false;
        } elseif ($override) {
            if (($data['penalty_amount'] ?? '') !== '' && ($computedAmount <= 0 || $request->boolean('post_penalty'))) {
                $amount = round((float) $data['penalty_amount'], 2);
            }
            $post = ($computedAmount > 0 ? $request->boolean('post_penalty') : true) && $amount > 0;   // kutu işaretli ama tutar 0 = sıfırlama
            $skipped = $computedAmount > 0 && ! $post;
            if (($skipped || ($post && $amount !== $computedAmount)) && $reason === '') {
                return back()->withErrors(['penalty_reason' => __('pms.pol.err_reason')])->withInput()->with('selected', $reservation->id);
            }
        }
        try {
            $reservation = DB::transaction(function () use ($service, $penalties, $reservation, $data, $request, $post, $amount, $computed, $computedAmount, $reason, $skipped, $declined) {
                $cancelled = $service->cancel($reservation, (int) $data['reason_code_id'], $request->user()->id);
                if ($declined) {   // Ask: iptal eden kişi cezayı yazmamayı seçti
                    Audit::record('reservation', $cancelled->id, 'cancellation_penalty_declined', ['computed' => $computedAmount],
                        ['amount' => 0, 'user' => $request->user()->username], $reason ?: null, $cancelled->property_id);
                } elseif ($post) {
                    $penalties->post($cancelled, 'cancellation', $amount, $computed ? $computedAmount : null, $request->user()->id, $reason ?: null);
                } elseif ($skipped) {   // yetkili kullanıcı "folyoya yaz"ı kaldırdı = cezayı sıfırladı: neden ve kullanıcı denetim kaydında
                    Audit::record('reservation', $cancelled->id, 'cancellation_penalty_skipped', ['computed' => $computedAmount],
                        ['amount' => 0, 'user' => $request->user()->username], $reason, $cancelled->property_id);
                }

                return $cancelled;
            });
        } catch (ReservationException|PostingException $e) {
            return back()->with('error', $e->getMessage())->with('selected', $reservation->id);
        }

        return back()->with('status', __('pms.res.cancelled_ok', ['name' => $reservation->profile?->display_name, 'no' => $reservation->cancellation_number]))
            ->with('warning', $service->takeWarnings())->with('selected', $reservation->id)->with('acceptable_waitlist', app(AcceptableWaitlist::class)->after($reservation, $previous));
    }

    /** No-show penceresinin içeriği (navigatör ve kart). */
    public function noShowForm(Reservation $reservation, ManualNoShow $noShow): View
    {
        $this->authorizeProperty($reservation->property_id);
        $blocker = $noShow->blocker($reservation);

        return view('reservations._no-show-form', ['r' => $reservation, 'blocker' => $blocker, 'quote' => $blocker ? null : $noShow->quote($reservation),
            'canOverride' => Gate::allows('permission', 'reservations.cancel_penalty')]);
    }

    /** Elle no-show (Fidelio No Show): ücreti personel belirler, sunucu yeniden hesaplar (ManualNoShow). */
    public function noShow(Request $request, Reservation $reservation, ManualNoShow $noShow): RedirectResponse
    {
        $this->authorizeProperty($reservation->property_id);
        foreach (['fee_percent', 'fee_amount'] as $field) {
            $request->merge([$field => AmountInput::normalize(trim((string) $request->input($field)))]);
        }
        $data = $request->validate([
            'fee_method' => ['nullable', Rule::in(ManualNoShow::METHODS)],
            'fee_percent' => ['nullable', 'required_if:fee_method,percent', 'numeric', 'between:0,100', 'decimal:0,2'],
            'fee_basis' => ['nullable', 'required_if:fee_method,percent', Rule::in(ManualNoShow::BASES)],
            'fee_amount' => ['nullable', 'required_if:fee_method,amount', 'numeric', 'gt:0', 'max:9999999', 'decimal:0,2'],
            'fee_reason' => ['nullable', 'string', 'max:200'], 'fee_shown' => ['nullable', 'integer'],
        ], ['fee_percent.required_if' => __('pms.nsh.err_percent'), 'fee_basis.required_if' => __('pms.nsh.err_basis'), 'fee_amount.required_if' => __('pms.nsh.err_amount')],
            collect(['method', 'percent', 'basis', 'amount', 'reason', 'shown'])->mapWithKeys(fn ($f) => ['fee_'.$f => __('pms.nsh.fields.'.$f)])->all());
        try {
            $fee = $noShow->mark($reservation, ['method' => $data['fee_method'] ?? null, 'percent' => $data['fee_percent'] ?? null, 'basis' => $data['fee_basis'] ?? null,
                'amount' => $data['fee_amount'] ?? null, 'reason' => $data['fee_reason'] ?? null, 'shown' => $data['fee_shown'] ?? null],
                Gate::allows('permission', 'reservations.cancel_penalty'), $request->user()->id);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->with('selected', $reservation->id);
        } catch (ReservationException|PostingException $e) {
            return back()->with('error', $e->getMessage())->with('selected', $reservation->id);
        }

        return back()->with('status', __($fee['posting'] ? 'pms.nsh.done_fee' : 'pms.nsh.done', ['name' => $reservation->profile?->display_name, 'no' => $reservation->confirmation_number,
            'amount' => number_format($fee['amount'], 2, ',', '.').' '.$fee['currency']]))->with('selected', $reservation->id);
    }

    private function reservations(int $propertyId, ?string $filter, CarbonImmutable $bd, Request $request, ?CarbonImmutable $arrival, ?CarbonImmutable $departure)
    {
        $day = $bd->toDateString();
        $active = ['confirmed', 'tentative', 'waitlist'];
        $like = fn (string $v) => '%'.str_replace(['%', '_'], ['\%', '\_'], trim($v)).'%';

        $query = Reservation::query()->where('pms_reservations.property_id', $propertyId)
            ->with(['profile:id,display_name,nationality_code', 'roomType:id,code', 'room:id,number', 'rateCode:id,code,package_id', 'rateCode.package:id,code'])
            ->select('pms_reservations.*')
            ->selectSub(DB::table('pms_folios')->selectRaw('COALESCE(SUM(balance), 0)')->whereColumn('reservation_id', 'pms_reservations.id'), 'balance')
            ->selectSub(DB::table('pms_profiles')->select('display_name')->whereColumn('id', 'pms_reservations.agent_profile_id'), 'agent_name')
            ->selectSub(DB::table('pms_profiles')->select('display_name')->whereColumn('id', 'pms_reservations.company_profile_id'), 'company_name')
            ->when($filter === 'in-house', fn (Builder $q) => $q->where('status', 'in_house'))
            ->when($filter === 'upcoming', fn (Builder $q) => $q->whereIn('status', $active)->where('arrival_date', $day))
            ->when($filter === 'departing', fn (Builder $q) => $q->where('status', 'in_house')->where('departure_date', '<=', $day))
            ->when($filter === 'departed', fn (Builder $q) => $q->where('status', 'checked_out')
                ->when(! $arrival && ! $departure, fn ($w) => $w->where('check_out_business_date', $day)))
            ->when($filter === 'future', fn (Builder $q) => $q->whereIn('status', $active)->where('arrival_date', '>', $day))
            // Operasyon görünümleri: opsiyon / bekleme listesi (bugün ve sonrası), iptaller (bugün iptal edilen ya da gelişi bugün ve sonrası), son 7 günün no-show'ları
            ->when($filter === 'tentative', fn (Builder $q) => $q->whereIn('status', ['tentative', 'waitlist', 'inquiry'])->where('arrival_date', '>=', $day))
            ->when($filter === 'cancelled', fn (Builder $q) => $q->where('status', 'cancelled')->where(fn ($w) => $w->where('arrival_date', '>=', $day)->orWhere('cancelled_at', '>=', BusinessDayWindow::start($propertyId, $day))))   // Düşük z: bugün = iş günü
            ->when($filter === 'deposit', fn (Builder $q) => $q->whereIn('status', ['confirmed', 'tentative', 'waitlist', 'in_house'])
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('pms_deposit_requests as d')->whereColumn('d.reservation_id', 'pms_reservations.id')
                    ->where('d.status', 'pending')->where('d.due_date', '<=', $day)))
            ->when($filter === 'web', fn (Builder $q) => $q->where('external_reference', 'like', 'WEB:%')->where('pms_reservations.created_at', '>=', now()->subDays(7)))
            ->when($filter === 'no-show', fn (Builder $q) => $q->where('status', 'no_show')->where('arrival_date', '>=', $bd->subDays(7)->toDateString()))
            ->when(filled($request->query('name')), fn (Builder $q) => $q->whereHas('profile', fn ($p) => $p->where(fn ($w) => $w
                ->where('display_name', 'like', $like($request->query('name')))->orWhere('last_name', 'like', $like($request->query('name')))
                ->orWhere('first_name', 'like', $like($request->query('name'))))))
            ->when(filled($request->query('room')), fn (Builder $q) => $q->whereHas('room', fn ($r) => $r->where('number', trim($request->query('room')))))
            ->when(filled($request->query('no')), fn (Builder $q) => Like::prefix($q, 'confirmation_number', trim((string) $request->query('no'))))
            ->when(filled($request->query('company')), fn (Builder $q) => $q->where(fn ($w) => $w
                ->whereIn('agent_profile_id', DB::table('pms_profiles')->select('id')->where('display_name', 'like', $like($request->query('company'))))
                ->orWhereIn('company_profile_id', DB::table('pms_profiles')->select('id')->where('display_name', 'like', $like($request->query('company'))))))
            ->when($arrival, fn (Builder $q) => $q->where('arrival_date', $arrival->toDateString()))
            // O gece konaklayanlar (Mutabakat → Günlük doluluk bağlantısı): doluluk istatistiğindeki geceler
            ->when(BusinessDateInput::parse($request->query('stay'), $bd), fn (Builder $q, $stay) => $q->whereIn('status', ['confirmed', 'in_house', 'checked_out', 'tentative'])->where('is_day_use', false)
                ->whereExists(fn ($e) => $e->selectRaw('1')->from('pms_reservation_nights as sn')->whereColumn('sn.reservation_id', 'pms_reservations.id')
                    ->where('sn.stay_date', $stay->toDateString())->where('sn.status', '<>', 'cancelled')))
            ->when($departure, fn (Builder $q) => $q->where('departure_date', $departure->toDateString()))
            ->when(array_key_exists((string) $request->query('status'), self::STATUSES), fn (Builder $q) => $q->where('status', $request->query('status')));

        return $query->orderByRaw("CASE status WHEN 'in_house' THEN 0 WHEN 'confirmed' THEN 1 WHEN 'tentative' THEN 1 ELSE 2 END")
            ->orderBy('arrival_date')->orderBy('id')->limit(self::LIMIT)->get();
    }

    private function financialAccounts(int $propertyId, string $filter, CarbonImmutable $bd, Request $request)
    {
        $day = $bd->toDateString();

        return Folio::query()->where('property_id', $propertyId)->whereNull('reservation_id')
            ->when($filter === 'fa', fn ($q) => $q->where('status', 'open')->where(fn ($w) => $w->whereNull('valid_from')->orWhere('valid_from', '<=', $day)))
            ->when($filter === 'fa-opening', fn ($q) => $q->where('status', 'open')->where('valid_from', $day))
            ->when($filter === 'fa-closing', fn ($q) => $q->where('status', 'open')->where('valid_until', $day))
            ->when($filter === 'fa-closed', fn ($q) => $q->where('status', 'closed'))
            ->when($filter === 'fa-future', fn ($q) => $q->where('status', 'open')->where('valid_from', '>', $day))
            ->when(filled($request->query('name')), fn ($q) => Like::contains($q, 'name', trim((string) $request->query('name'))))
            ->when(filled($request->query('no')), fn ($q) => $q->where('folio_number', 'like', trim($request->query('no')).'%'))
            ->orderBy('valid_from')->orderBy('id')->limit(self::LIMIT)->get();
    }

    private function authorizeProperty(int|string|null $propertyId): void
    {
        abort_unless((int) $propertyId === (int) app(Property::class)->id, 404);
    }
}
