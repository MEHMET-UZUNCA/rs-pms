<?php

namespace App\Domain\Cashiering\Services;

use App\Domain\Reservations\Support\ReservationLock;
use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Models\Reservation;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acenta komisyonu (Suite8 Travel Agent Commission).
 *  - Acenta profilindeki komisyon kodunun kuralı (fiyat koduna özel kural genel kuraldan önce; çıkış tarihinde geçerli) ya da kod yoksa
 *    profildeki komisyon yüzdesi (oda net geliri üzerinden) uygulanır.
 *  - Esas, rezervasyonun gerçekleşen kayıtlarıdır (yönlendirilen / aktarılan kayıtlar aslının rezervasyonunda sayılır; düzeltmeler düşer):
 *    room_net = oda geliri net, room_gross = oda geliri brüt, total_net = bütün gelirler net. Gece başı tutar çıkıştaki gece sayısıyla.
 *  - Çıkışta kendiliğinden hesaplanır; Komisyonlar ekranında dönem için yeniden hesaplanır. Yalnız "hesaplandı" durumundaki satır
 *    yeniden hesaplanır; elle değiştirilmiş tutar korunur (hesap tutarı ayrıca güncellenir). Onaylanan / ödenen satır değişmez.
 *  - Tutar otelin ana para birimindedir.
 */
class CommissionService
{
    public const BASES = ['room_net', 'room_gross', 'total_net'];

    public const STATUSES = ['calculated', 'approved', 'paid', 'cancelled'];

    /** Son hesapların sayacı (calculatePeriod iletisi): değişen ve silinen satır. */
    private array $tally = ['changed' => 0, 'deleted' => 0];

    /**
     * Koşul kalmadığında (kod pasif, kural silinmiş, acenta değişmiş — HATA-82): elle değiştirilmiş satır silinmez, hesap tutarı 0 ve
     * "koşul yok" işaretiyle kalır; elle değiştirilmemiş satır silinir ve denetim kaydına "deleted" yazılır.
     *
     * @return object|null hesaplanan satır (komisyonsuz rezervasyonda null; koşulsuz kalan elle satırda o satır)
     */
    public function calculate(Reservation $reservation, ?int $userId = null): ?object
    {
        if ($reservation->status !== 'checked_out' || ! $reservation->agent_profile_id) {
            return null;
        }

        return DB::transaction(function () use ($reservation, $userId) {
            ReservationLock::rows([$reservation->id]);   // çıkışla aynı sıra: rezervasyon → komisyon
            // Acenta değiştiyse eski acentanın hesaplanmış (onaysız) satırı koşulsuz kalır
            DB::table('pms_commissions')->where('reservation_id', $reservation->id)->where('agent_profile_id', '!=', $reservation->agent_profile_id)
                ->where('status', 'calculated')->lockForUpdate()->get()->each(fn ($row) => $this->withoutTerms($row));
            $existing = DB::table('pms_commissions')->where('reservation_id', $reservation->id)->where('agent_profile_id', $reservation->agent_profile_id)
                ->lockForUpdate()->first();
            if ($existing && $existing->status !== 'calculated') {
                return $existing;
            }
            $terms = $this->terms($reservation);
            if (! $terms) {
                return $existing ? $this->withoutTerms($existing) : null;
            }
            $nights = (int) $reservation->nights;
            $base = $terms['basis'] ? $this->base($reservation->id, $terms['basis']) : 0.0;
            $amount = round($base * (float) ($terms['percent'] ?? 0) / 100 + $nights * (float) ($terms['amount_per_night'] ?? 0), 2);
            $values = [
                'commission_code_id' => $terms['code_id'], 'basis' => $terms['basis'], 'percent' => $terms['percent'],
                'amount_per_night' => $terms['amount_per_night'], 'nights' => $nights, 'base_amount' => $base, 'calculated_amount' => $amount,
                'terms_missing' => false,
                'currency_code' => Property::query()->whereKey($reservation->property_id)->value('base_currency'), 'updated_at' => now(),
            ];
            // Çıkıştaki hesap ile dönem hesabı aynı anda çalışırsa kilit henüz olmayan satırı tutmaz: tekil indeks (reservation_id,
            // agent_profile_id) ikinci eklemeyi yok sayar, o zaman diğer sürecin yazdığı satır okunup güncellenir.
            if (! $existing) {
                $inserted = DB::table('pms_commissions')->insertOrIgnore($values + [
                    'property_id' => $reservation->property_id, 'reservation_id' => $reservation->id, 'agent_profile_id' => $reservation->agent_profile_id,
                    'commission_amount' => $amount, 'status' => 'calculated', 'created_by' => $userId, 'created_at' => now(),
                ]);
                if ($inserted > 0) {
                    $this->tally['changed']++;
                } else {
                    $existing = DB::table('pms_commissions')->where('reservation_id', $reservation->id)->where('agent_profile_id', $reservation->agent_profile_id)
                        ->lockForUpdate()->first();
                    if ($existing && $existing->status !== 'calculated') {
                        return $existing;
                    }
                }
            }
            if ($existing) {
                $update = $values + ($existing->is_manual ? [] : ['commission_amount' => $amount]);
                $changed = round((float) $existing->calculated_amount, 2) !== $amount || (bool) $existing->terms_missing
                    || (! $existing->is_manual && round((float) $existing->commission_amount, 2) !== $amount);
                DB::table('pms_commissions')->where('id', $existing->id)->update($update);
                if ($changed) {
                    $this->tally['changed']++;
                }
            }

            return DB::table('pms_commissions')->where('reservation_id', $reservation->id)->where('agent_profile_id', $reservation->agent_profile_id)->first();
        });
    }

    /** Koşulu kalmayan hesaplanmış satır: elle değiştirilmişse işaretlenir (döner), değilse silinir (null). */
    private function withoutTerms(object $row): ?object
    {
        if ($row->is_manual) {
            if (! $row->terms_missing || (float) $row->calculated_amount != 0.0) {
                DB::table('pms_commissions')->where('id', $row->id)->update(['calculated_amount' => 0, 'terms_missing' => true, 'updated_at' => now()]);
                Audit::record('commission', (int) $row->id, 'updated', ['calculated_amount' => (float) $row->calculated_amount, 'terms_missing' => (bool) $row->terms_missing],
                    ['calculated_amount' => 0, 'terms_missing' => true], null, (int) $row->property_id);
                $this->tally['changed']++;
            }

            return DB::table('pms_commissions')->where('id', $row->id)->first();
        }
        DB::table('pms_commissions')->where('id', $row->id)->delete();
        Audit::record('commission', (int) $row->id, 'deleted', (array) $row, null, null, (int) $row->property_id);
        $this->tally['deleted']++;

        return null;
    }

    /**
     * Uygulanacak koşul: kod + kural, yoksa profil yüzdesi. Kodun kuralı yoksa ya da kod pasifse profil yüzdesine düşer.
     *
     * @return array{code_id: int, basis: ?string, percent: ?float, amount_per_night: ?float}|null
     */
    public function terms(Reservation $reservation): ?array
    {
        $agent = DB::table('pms_profiles')->where('id', $reservation->agent_profile_id)->first(['commission_code_id', 'commission_pct']);
        if (! $agent) {
            return null;
        }
        $day = CarbonImmutable::parse($reservation->departure_date)->toDateString();
        $code = $agent->commission_code_id ? DB::table('pms_commission_codes')->where('id', $agent->commission_code_id)->where('is_active', true)->first(['id']) : null;
        if ($code) {
            $rule = DB::table('pms_commission_rules')->where('commission_code_id', $code->id)
                ->where(fn ($q) => $q->whereNull('rate_code_id')->orWhere('rate_code_id', (int) $reservation->rate_code_id))
                ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $day))
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $day))
                ->orderByRaw('CASE WHEN rate_code_id IS NULL THEN 1 ELSE 0 END')->orderBy('id')->first();
            if ($rule) {
                return ['code_id' => (int) $code->id, 'basis' => (float) $rule->percent > 0 ? $rule->basis : null,
                    'percent' => $rule->percent !== null ? (float) $rule->percent : null,
                    'amount_per_night' => $rule->amount_per_night !== null ? (float) $rule->amount_per_night : null];
            }
        }
        if ((float) $agent->commission_pct > 0) {
            return ['code_id' => $code ? (int) $code->id : $this->defaultCode((int) $reservation->property_id), 'basis' => 'room_net',
                'percent' => (float) $agent->commission_pct, 'amount_per_night' => null];
        }

        return null;
    }

    /** Rezervasyonun gerçekleşen geliri (düzeltmeler dahil, böylece ters kayıtlar düşer). */
    public function base(int $reservationId, string $basis): float
    {
        $q = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')
            // Aktarılan / yönlendirilen kayıt ilk sahibinin (konaklayanın) sayılır, hedefinkinde sayılmaz. Kaynağı yazılmamış eski yönlendirme
            // folyonun rezervasyonunda kalır: önceden hesaplanmış komisyon yeniden hesaplanınca değişmez
            ->whereRaw('COALESCE(p.origin_reservation_id, p.reservation_id) = ?', [$reservationId])->where('t.type', 'revenue');
        if ($basis !== 'total_net') {
            $q->where('t.revenue_bucket', 'room');
        }

        return round((float) $q->sum($basis === 'room_gross' ? 'p.amount' : 'p.net_amount'), 2);
    }

    /** Profil yüzdesiyle hesaplanan satırın kodu: tesisin "PCT" kodu (yoksa açılır). */
    private function defaultCode(int $propertyId): int
    {
        $id = DB::table('pms_commission_codes')->where('property_id', $propertyId)->where('code', 'PCT')->value('id');
        if ($id) {
            return (int) $id;
        }
        $currency = Property::query()->whereKey($propertyId)->value('base_currency');

        return (int) DB::table('pms_commission_codes')->insertGetId(['property_id' => $propertyId, 'code' => 'PCT', 'name' => 'Profil yüzdesi / Profile percent',
            'currency_code' => $currency, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Dönemde çıkış yapmış acentalı rezervasyonlar için hesap.
     *
     * @return array{calculated: int, changed: int, deleted: int} hesaplanan (satırı olan), değişen ve silinen satır sayısı
     */
    public function calculatePeriod(int $propertyId, string $from, string $to, ?int $agentId, ?int $userId): array
    {
        $count = 0;
        $this->tally = ['changed' => 0, 'deleted' => 0];
        Reservation::query()->where('property_id', $propertyId)->where('status', 'checked_out')->whereNotNull('agent_profile_id')
            ->when($agentId, fn ($q) => $q->where('agent_profile_id', $agentId))
            ->whereBetween('departure_date', [$from, $to])->orderBy('id')
            ->each(function (Reservation $r) use (&$count, $userId) {
                if ($this->calculate($r, $userId)) {
                    $count++;
                }
            });

        return ['calculated' => $count] + $this->tally;
    }

    /** Elle tutar: yalnız hesaplanmış satırda; not zorunlu. */
    public function adjust(int $id, float $amount, string $note, ?int $userId): void
    {
        $row = DB::table('pms_commissions')->where('id', $id)->first();
        if (! $row || $row->status !== 'calculated') {
            throw ValidationException::withMessages(['amount' => __('pms.comm.err_not_open')]);
        }
        DB::table('pms_commissions')->where('id', $id)->update(['commission_amount' => round($amount, 2), 'is_manual' => true, 'note' => $note, 'updated_at' => now()]);
        Audit::record('commission', $id, 'updated', ['commission_amount' => (float) $row->commission_amount],
            ['commission_amount' => round($amount, 2), 'note' => $note], null, (int) $row->property_id);
    }

    /**
     * Durum geçişi: approve (hesaplandı → onaylandı), pay (onaylandı → ödendi, referansla), cancel (hesaplandı / onaylandı → iptal),
     * reopen (onaylandı / iptal → hesaplandı). @param list<int> $ids @return int değişen satır
     */
    public function transition(int $propertyId, array $ids, string $action, ?int $userId, ?string $reference = null): int
    {
        [$from, $values] = match ($action) {
            'approve' => [['calculated'], ['status' => 'approved', 'approved_by' => $userId, 'approved_at' => now()]],
            'pay' => [['approved'], ['status' => 'paid', 'paid_by' => $userId, 'paid_at' => now(), 'paid_reference' => $reference]],
            'cancel' => [['calculated', 'approved'], ['status' => 'cancelled']],
            'reopen' => [['approved', 'cancelled'], ['status' => 'calculated', 'approved_by' => null, 'approved_at' => null]],
        };

        return DB::transaction(function () use ($propertyId, $ids, $from, $values) {
            $rows = DB::table('pms_commissions')->where('property_id', $propertyId)->whereIn('id', $ids)->whereIn('status', $from)->lockForUpdate()->get(['id', 'status']);
            foreach ($rows as $row) {
                DB::table('pms_commissions')->where('id', $row->id)->update($values + ['updated_at' => now()]);
                Audit::record('commission', (int) $row->id, 'status_changed', ['status' => $row->status], ['status' => $values['status']], null, $propertyId);
            }

            return $rows->count();
        });
    }
}
