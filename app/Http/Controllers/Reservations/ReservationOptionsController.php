<?php

namespace App\Http\Controllers\Reservations;

use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Domain\Reservations\Models\Reservation;
use App\Domain\Reservations\Services\ReservationOptionsService as Options;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Rezervasyon kartı → Seçenekler (Alt+O): uyarı, not, özel istek, ikram, transfer, ödeme provizyonu, güvence depozitosu. */
class ReservationOptionsController extends Controller
{
    public function __construct(private readonly Options $options) {}

    public function store(Request $request, Reservation $reservation, string $kind): RedirectResponse
    {
        $p = $this->own($reservation);
        $uid = $request->user()->id;
        $exists = function (string $table, array $where = []) use ($p) {
            $rule = Rule::exists($table, 'id')->where('property_id', $p->id);
            foreach ($where as $column => $value) {
                $value === null ? $rule->whereNull($column) : $rule->where($column, $value);
            }

            return $rule;
        };
        $date = fn (string $f) => $request->merge([$f => BusinessDateInput::parse((string) $request->input($f), $p->current_business_date->toImmutable())?->toDateString() ?? ($request->filled($f) ? 'x' : null)]);
        $amount = fn () => $request->merge(['amount' => str_replace(',', '.', (string) $request->input('amount'))]);
        try {
            match ($kind) {
                'alert' => (function () use ($request, $reservation, $uid) {
                    $d = $request->validate(['area' => ['required', Rule::in(Options::ALERT_AREAS)], 'message' => ['required', 'string', 'max:1000']]);
                    $this->options->addAlert($reservation, $d['area'], $d['message'], $uid);
                })(),
                'note' => (function () use ($request, $reservation, $uid, $exists) {
                    $d = $request->validate(['note_category_id' => ['nullable', 'integer', $exists('pms_note_categories', ['is_active' => true])], 'note' => ['required', 'string', 'max:4000']]);
                    $this->options->addNote($reservation, $d['note_category_id'] ?? null, $d['note'], ! $request->boolean('for_guest'), $request->boolean('show_on_check_in'), $uid);
                })(),
                'special' => (function () use ($request, $reservation, $uid, $exists) {
                    if ($request->boolean('from_profile')) {
                        $this->options->copyProfilePreferences($reservation, $uid);

                        return;
                    }
                    $d = $request->validate(['special_request_id' => ['required', 'integer', $exists('pms_special_requests', ['is_active' => true, 'deleted_at' => null])], 'note' => ['nullable', 'string', 'max:500']]);
                    $this->options->addSpecial($reservation, (int) $d['special_request_id'], $d['note'] ?? null, $uid);
                })(),
                'amenity' => (function () use ($request, $reservation, $uid, $exists, $date) {
                    $date('deliver_date');
                    $d = $request->validate(['amenity_id' => ['required', 'integer', $exists('pms_amenities', ['is_active' => true])], 'deliver_date' => ['required', 'date'],
                        'cycle' => ['required', Rule::in(Options::AMENITY_CYCLES)], 'quantity' => ['required', 'integer', 'between:1,99'], 'note' => ['nullable', 'string', 'max:500']],
                        [], ['deliver_date' => __('pms.opt.deliver_date')]);
                    $this->options->addAmenity($reservation, (int) $d['amenity_id'], $d['deliver_date'], $d['cycle'], (int) $d['quantity'], $d['note'] ?? null, $uid);
                })(),
                'transport' => (function () use ($request, $reservation, $uid, $exists, $date) {
                    $date('pickup_date');
                    $d = $request->validate(['direction' => ['required', Rule::in(Options::TRANSPORT_DIRECTIONS)], 'transport_type_id' => ['required', 'integer', $exists('pms_transport_types', ['is_active' => true])],
                        'pickup_date' => ['nullable', 'date'], 'pickup_time' => ['nullable', 'date_format:H:i'], 'location' => ['nullable', 'string', 'max:100'],
                        'flight_no' => ['nullable', 'string', 'max:20'], 'persons' => ['required', 'integer', 'between:1,99'], 'note' => ['nullable', 'string', 'max:500']],
                        [], ['pickup_date' => __('pms.opt.pickup')]);
                    $this->options->addTransport($reservation, ['direction' => $d['direction'], 'transport_type_id' => (int) $d['transport_type_id'],
                        'pickup_at' => $d['pickup_date'] ? $d['pickup_date'].' '.($d['pickup_time'] ?? '00:00').':00' : null, 'location' => $d['location'] ?? null,
                        'flight_no' => isset($d['flight_no']) ? mb_strtoupper($d['flight_no']) : null, 'persons' => (int) $d['persons'], 'note' => $d['note'] ?? null], $uid);
                })(),
                'authorization' => (function () use ($request, $reservation, $uid, $amount) {
                    abort_unless(Gate::allows('permission', 'reservations.authorization'), 403);
                    $amount();
                    $d = $request->validate(['amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'], 'currency_code' => ['required', 'string', 'size:3', 'exists:pms_currencies,code'],
                        'note' => ['nullable', 'string', 'max:500']], [], ['amount' => __('pms.fixed.amount')]);
                    $this->options->requestAuthorization($reservation, (float) $d['amount'], strtoupper($d['currency_code']), $d['note'] ?? null, $uid);
                })(),
                'deposit' => (function () use ($request, $reservation, $uid, $amount) {
                    abort_unless(Gate::allows('permission', 'reservations.security_deposit'), 403);
                    $amount();
                    $d = $request->validate(['method' => ['required', Rule::in(Options::DEPOSIT_METHODS)], 'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
                        'currency_code' => ['required', 'string', 'size:3', 'exists:pms_currencies,code']], [], ['amount' => __('pms.fixed.amount')]);
                    $this->options->requireDeposit($reservation, $d['method'], (float) $d['amount'], strtoupper($d['currency_code']), $uid);
                })(),
                default => abort(404),
            };
        } catch (ReservationException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('status', __('pms.opt.saved.'.$kind));
    }

    /** Satır işlemi: kapat / sil / durum / tutar hareketi. */
    public function update(Request $request, Reservation $reservation, string $kind, int $id): RedirectResponse
    {
        $this->own($reservation);
        $uid = $request->user()->id;
        $receipt = null;
        try {
            match ($kind) {
                'alert' => $this->options->closeAlert($reservation, $id),
                'note' => $this->options->deleteNote($reservation, $id),
                'special' => $this->options->removeSpecial($reservation, $id),
                'amenity' => $this->options->setAmenityStatus($reservation, $id, $request->validate(['status' => ['required', Rule::in(['delivered', 'cancelled', 'pending'])]])['status'], $uid),
                'transport' => $this->options->setTransportStatus($reservation, $id, $request->validate(['status' => ['required', Rule::in(['confirmed', 'done', 'cancelled'])]])['status'], $uid),
                'authorization' => (function () use ($request, $reservation, $id, $uid) {
                    abort_unless(Gate::allows('permission', 'reservations.authorization'), 403);
                    $d = $request->validate(['status' => ['required', Rule::in(['approved', 'declined', 'released'])], 'approval_code' => ['nullable', 'string', 'max:60']]);
                    $this->options->setAuthorizationStatus($reservation, $id, $d['status'], $d['approval_code'] ?? null, null, $uid);
                })(),
                'deposit' => (function () use ($request, $reservation, $id, &$receipt) {
                    abort_unless(Gate::allows('permission', 'reservations.security_deposit'), 403);
                    $request->merge(['amount' => str_replace(',', '.', (string) $request->input('amount'))]);
                    $d = $request->validate(['action' => ['required', Rule::in(['collect', 'refund', 'withhold'])], 'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
                        'text' => ['nullable', 'string', 'max:500'], 'transaction_code_id' => ['nullable', 'integer']], [], ['amount' => __('pms.fixed.amount')]);
                    $movement = $this->options->moveDeposit($reservation, $id, $d['action'], (float) $d['amount'], $d['text'] ?? null, $request->user(),
                        isset($d['transaction_code_id']) ? (int) $d['transaction_code_id'] : null);
                    $receipt = $d['action'] === 'withhold' ? null : $movement;
                })(),
                default => abort(404),
            };
        } catch (ReservationException $e) {
            return back()->with('error', $e->getMessage());
        }

        // Depozito alma / iade: makbuz bağlantısı (döviz bozdurma makbuzu gibi)
        return back()->with('status', __('pms.opt.updated'))->with('deposit_receipt', $receipt);
    }

    private function own(Reservation $reservation): Property
    {
        $p = app(Property::class);
        abort_unless((int) $reservation->property_id === (int) $p->id, 404);

        return $p;
    }
}
