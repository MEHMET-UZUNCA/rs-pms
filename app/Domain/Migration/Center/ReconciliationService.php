<?php

namespace App\Domain\Migration\Center;

use App\Domain\Migration\DoubleOccupancy;
use App\Domain\Pos\Simphony\Ifc8LogImporter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Paralel dönem mutabakatı (Miscellaneous → Mutabakat): eski PMS ile RS PMS'i bir gün için karşılaştırır. Her fark kısa açıklamalı bir satır.
 *
 *  in_house   içerideki misafirler: yalnız eski PMS'te / yalnız RS PMS'te / farklı oda
 *  movements  günün gelişleri ve çıkışları: farklı durum
 *  balances   içerideki rezervasyon başına folyo bakiyesi
 *  pos        POS kayıtları: IFC8'de kabul edilen çek ↔ RS PMS folyo kaydı ↔ eski PMS kaydı (oda başına)
 *  revenue    oda geliri: RS PMS ↔ eski PMS (Fidelio DC 100)
 *  manual     personelin RS PMS'te elle yaptığı giriş / çıkış / iptal (deneme): eski PMS'le tutarlıysa başarılı
 *  sync       canlı eşitlemenin o gün işleyemediği (ör. "oda dolu") ya da işaretlediği (açık bakiyeyle çıkış) kayıtlar
 *  double     aynı oda / aynı gece iki konaklayan (paylaşım numarası yok; DoubleOccupancy): o günden itibaren gelecek ve içerideki geceler
 *
 * Eski PMS'in canlı penceresi dün–bugündür (içerideki misafir, gelişler / çıkışlar, bakiye): daha eski bir gün için bu bölümler
 * karşılaştırılmaz, uyarı verilir (HATA-33). POS, oda geliri ve eşitleme sorunları tarihe göre okunduğundan her gün çalışır.
 */
class ReconciliationService
{
    public const SECTIONS = ['in_house', 'movements', 'balances', 'pos', 'revenue', 'manual', 'sync', 'double'];

    /** @var list<array{section: string, kind: string, ref: string, detail: string}> */
    private array $lines = [];

    /**
     * @return array{date: string, summary: array<string, array{ok: int, diff: int}>, lines: list<array<string, string>>, error: ?string, notice: ?string}
     */
    public function run(int $propertyId, string $date): array
    {
        $this->lines = [];
        $summary = array_fill_keys(self::SECTIONS, ['ok' => 0, 'diff' => 0]);
        $settings = MigrationSettings::for($propertyId);
        $adapter = SourceRegistry::pms($settings->pmsSource());
        $error = null;
        $records = [];
        // Canlı pencere dün–bugün: daha eski günün içerideki / hareket / bakiye durumu kaynaktan okunamaz
        $live = $date >= now()->subDay()->toDateString();
        $notice = $live ? null : __('pms.recon.past_day');
        try {
            if (! $live) {
                throw new \LogicException('past');
            }
            $days = max(1, (int) CarbonImmutable::parse(now()->toDateString())->diffInDays(CarbonImmutable::parse($date), false) + 1);
            $records = collect($adapter->liveReservations($propertyId, $days))->keyBy('id')->all();
        } catch (\LogicException) {
            // geçmiş gün: canlı bölümler atlanır
        } catch (Throwable $e) {
            $error = Str::limit($e->getMessage(), 300, '');
        }
        $legacy = $adapter->legacySystem();
        $rs = DB::table('pms_reservations as r')->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->leftJoin('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->where('r.property_id', $propertyId)
            ->where(fn ($q) => $q->where('r.status', 'in_house')->orWhere('r.arrival_date', $date)->orWhere('r.departure_date', $date))
            ->get(['r.id', 'r.legacy_id', 'r.legacy_system', 'r.status', 'r.arrival_date', 'r.departure_date', 'rm.number as room', 'p.display_name']);
        $label = fn ($r) => trim(($r->room ? $r->room.' ' : '').($r->display_name ?? '').($r->legacy_id ? ' #'.$r->legacy_id : ''));

        if (! $error && $live) {
            // içerideki misafirler
            $rsInHouse = $rs->where('status', 'in_house')->keyBy(fn ($r) => $r->legacy_system === $legacy && $r->legacy_id ? preg_replace('/-\d+$/', '', $r->legacy_id) : 'rs:'.$r->id);
            $srcInHouse = collect($records)->where('status', 'in_house');
            foreach ($srcInHouse as $id => $rec) {
                $r = $rsInHouse[$id] ?? null;
                if (! $r) {
                    $this->line('in_house', 'diff', trim(($rec['room'] ?? '').' '.($rec['name'] ?? '').' #'.$id), __('pms.recon.only_source'));
                } elseif ((string) $r->room !== (string) $rec['room']) {
                    $this->line('in_house', 'diff', $label($r), __('pms.recon.room_differs', ['rs' => $r->room ?? '—', 'source' => $rec['room'] ?? '—']));
                } else {
                    $summary['in_house']['ok']++;
                }
            }
            foreach ($rsInHouse as $key => $r) {
                if (! $srcInHouse->has($key)) {
                    $this->line('in_house', 'diff', $label($r), __('pms.recon.only_rs'));
                }
            }

            // günün gelişleri ve çıkışları
            foreach ($records as $id => $rec) {
                if ($rec['arrival'] !== $date && $rec['departure'] !== $date) {
                    continue;
                }
                $r = $rs->first(fn ($x) => $x->legacy_system === $legacy && preg_replace('/-\d+$/', '', (string) $x->legacy_id) === (string) $id);
                if (! $r) {
                    $r = DB::table('pms_reservations')->where('property_id', $propertyId)->where('legacy_system', $legacy)->where('legacy_id', $id)->first(['id', 'status']);
                }
                if (! $r) {
                    // Aktarımdan önce çıkmış konaklama bilerek aktarılmaz (FidelioImporter: yalnız ham kayıt, konaklama folyo arşivinde): fark
                    // değil, hiçbir işlemle kapanmayacağı için 7.2'yi kilitlemesin (geçiş provası)
                    if ($rec['status'] === 'checked_out') {
                        $this->line('movements', 'info', trim(($rec['name'] ?? '').' #'.$id), __('pms.recon.checked_out_not_imported'));
                    } elseif (! in_array($rec['status'], ['cancelled', 'no_show'], true)) {
                        $this->line('movements', 'diff', trim(($rec['name'] ?? '').' #'.$id), __('pms.recon.missing_in_rs', ['status' => __('pms.res.statuses.'.$rec['status'])]));
                    }

                    continue;
                }
                if ($r->status !== $rec['status']) {   // opsiyon ↔ kesin de farktır (denetim bulgu 4)
                    $this->line('movements', 'diff', isset($r->room) ? $label($r) : '#'.$id, __('pms.recon.status_differs',
                        ['rs' => __('pms.res.statuses.'.$r->status), 'source' => __('pms.res.statuses.'.$rec['status'])]));
                } else {
                    $summary['movements']['ok']++;
                }
            }

            // bakiye
            $legacyInHouse = $rs->where('status', 'in_house')->where('legacy_system', $legacy)->filter(fn ($r) => $r->legacy_id);
            try {
                $balances = $legacyInHouse->isNotEmpty() ? $adapter->balances($propertyId, $legacyInHouse->pluck('legacy_id')->all()) : [];
                // Yerel birimi tutmayan rezervasyon: devri aktarılmamıştır (FidelioImporter), karşılaştırılmaz; tutarı kendi biriminde gösterilir
                $skipped = method_exists($adapter, 'skippedBalances') ? $adapter->skippedBalances() : [];
                foreach ($legacyInHouse as $r) {
                    $rsBalance = round((float) DB::table('pms_folios')->where('reservation_id', $r->id)->sum('balance'), 2);
                    // Devri aktarılmamış (birim farklı): birimler ayrı olduğu için eşit denmez, satır kendiliğinden kapanmaz. RS PMS bakiyesi sıfırsa
                    // "aktarılmadı", değilse "elle (ya da önceki aktarımla) girilmiş, tutarı kontrol edin"
                    if (isset($skipped[$base = preg_replace('/-\d+$/', '', $r->legacy_id)])) {
                        $this->line('balances', 'diff', $label($r), __(abs($rsBalance) < 0.01 ? 'pms.recon.balance_skipped' : 'pms.recon.balance_skipped_entered',
                            ['amounts' => self::amounts($skipped[$base]), 'rs' => self::money($rsBalance)]));

                        continue;
                    }
                    $src = round((float) ($balances[preg_replace('/-\d+$/', '', $r->legacy_id)] ?? 0), 2);
                    abs($rsBalance - $src) >= 0.01
                        ? $this->line('balances', 'diff', $label($r), __('pms.recon.balance_differs', ['rs' => self::money($rsBalance), 'source' => self::money($src), 'diff' => self::money($rsBalance - $src)]))
                        : $summary['balances']['ok']++;
                }
            } catch (Throwable $e) {
                $this->line('balances', 'diff', '—', Str::limit($e->getMessage(), 200));
            }
        }

        // POS: IFC8 kabul ↔ RS folyo ↔ eski PMS (oda başına toplam)
        $pos = DB::table('pms_pos_postings')->where('property_id', $propertyId)->where('status', 'accepted')
            ->where(fn ($q) => $q->where('pos_business_date', $date)->orWhere(fn ($w) => $w->whereNull('pos_business_date')->where('business_date', $date)))
            ->where('room_number', '<>', 'POS')->where('room_number', 'not like', '99__')   // oda dışı ödeme: Fidelio sanal hesapları 99xx
            ->get(['id', 'room_number', 'check_number', 'total_amount', 'folio_id', 'reject_reason']);
        $rsPosted = DB::table('pms_postings')->whereIn('pos_posting_id', $pos->pluck('id'))->selectRaw('pos_posting_id, SUM(amount) AS amount')->groupBy('pos_posting_id')->pluck('amount', 'pos_posting_id');
        $codes = DB::table('pms_postings as p')->join('pms_transaction_codes as t', 't.id', '=', 'p.transaction_code_id')->whereIn('p.pos_posting_id', $pos->pluck('id'))
            ->distinct()->pluck('t.code')->all();
        $sourcePostings = null;
        if (! $error) {
            try {
                $sourcePostings = collect($adapter->postings($propertyId, $date));
                // Yerel birimi tutmayan satır: karşılaştırmaya girmez, birimiyle ayrı fark satırı (oda geliri kodu → oda geliri, öteki → POS)
                foreach (property_exists($adapter, 'skippedPostings') ? $adapter->skippedPostings : [] as $p) {
                    $this->line(in_array($p['dc'], $adapter->roomRevenueCodes(), true) ? 'revenue' : 'pos', 'diff', $p['room'] ?? ($p['reservation'] ? '#'.$p['reservation'] : '—'),
                        __('pms.recon.posting_skipped', ['dc' => $p['dc'], 'amount' => $p['currency'].' '.self::money($p['amount'])]));
                }
            } catch (Throwable $e) {
                $error = Str::limit($e->getMessage(), 300, '');
            }
        }
        foreach ($pos->groupBy('room_number') as $room => $checks) {
            $ifc8 = round((float) $checks->sum('total_amount'), 2);
            // Paralel dönemde RS PMS folyosuna bilerek yazılmayan çek (Ifc8LogImporter::PARALLEL) folyo karşılaştırmasına girmez
            $toRs = $checks->reject(fn ($c) => $c->reject_reason === Ifc8LogImporter::PARALLEL);
            $rsAmount = round((float) $toRs->sum(fn ($c) => (float) ($rsPosted[$c->id] ?? 0)), 2);
            $notPosted = $toRs->filter(fn ($c) => ! isset($rsPosted[$c->id]));
            $problems = [];
            if ($notPosted->isNotEmpty()) {
                $problems[] = __('pms.recon.pos_not_posted', ['checks' => $notPosted->pluck('check_number')->implode(', ')]);
            } elseif (abs(round((float) $toRs->sum('total_amount'), 2) - $rsAmount) >= 0.01) {
                $problems[] = __('pms.recon.pos_amount', ['ifc8' => self::money(round((float) $toRs->sum('total_amount'), 2)), 'rs' => self::money($rsAmount)]);
            }
            if ($sourcePostings !== null) {
                $src = round((float) $sourcePostings->where('room', (string) $room)->filter(fn ($p) => $codes ? in_array($p['dc'], $codes, true) : (int) $p['dc'] < 900 && ! in_array($p['dc'], $adapter->roomRevenueCodes(), true))->sum('amount'), 2);
                if (abs($src - $ifc8) >= 0.01) {
                    $problems[] = __('pms.recon.pos_source', ['source' => self::money($src), 'ifc8' => self::money($ifc8)]);
                }
            }
            $problems ? $this->line('pos', 'diff', (string) $room, implode(' · ', $problems)) : $summary['pos']['ok']++;
        }

        // oda geliri
        $roomCodes = DB::table('pms_transaction_codes')->where('property_id', $propertyId)->whereIn('code', $adapter->roomRevenueCodes())->pluck('id');
        $rsRevenue = round((float) DB::table('pms_postings')->where('property_id', $propertyId)->where('business_date', $date)->whereIn('transaction_code_id', $roomCodes)->sum('amount'), 2);
        $audited = DB::table('pms_night_audit_runs')->where('property_id', $propertyId)->where('business_date', $date)->where('status', 'completed')->exists();
        if ($sourcePostings !== null) {
            $srcRevenue = round((float) $sourcePostings->filter(fn ($p) => in_array($p['dc'], $adapter->roomRevenueCodes(), true))->sum('amount'), 2);
            if (! $audited) {
                $this->line('revenue', 'info', __('pms.recon.revenue'), __('pms.recon.not_audited', ['source' => self::money($srcRevenue)]));
            } elseif (abs($rsRevenue - $srcRevenue) >= 0.01) {
                $this->line('revenue', 'diff', __('pms.recon.revenue'), __('pms.recon.revenue_differs', ['rs' => self::money($rsRevenue), 'source' => self::money($srcRevenue), 'diff' => self::money($rsRevenue - $srcRevenue)]));
            } else {
                $summary['revenue']['ok']++;
            }
        }

        // elle yapılan işlemler (deneme)
        $manual = DB::table('pms_reservation_status_logs as l')->join('pms_reservations as r', 'r.id', '=', 'l.reservation_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->leftJoin('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->where('r.property_id', $propertyId)->where('l.source', 'manual')->whereNotNull('l.from_status')->where('l.business_date', $date)
            ->where('r.legacy_system', $legacy)->orderBy('l.id')
            ->get(['r.id', 'r.legacy_id', 'r.legacy_system', 'r.status', 'l.to_status', 'rm.number as room', 'p.display_name']);
        foreach ($manual as $m) {
            $rec = $records[preg_replace('/-\d+$/', '', (string) $m->legacy_id)] ?? null;
            if (! $live) {
                continue;
            }
            if ($error || ! $rec) {
                $this->line('manual', 'info', $label($m), __('pms.recon.manual_unknown', ['status' => __('pms.res.statuses.'.$m->to_status)]));
            } elseif ($rec['status'] === $m->to_status && ($m->to_status !== 'in_house' || (string) $rec['room'] === (string) $m->room)) {
                $this->line('manual', 'ok', $label($m), __('pms.recon.manual_ok', ['status' => __('pms.res.statuses.'.$m->to_status)]));
            } else {
                $this->line('manual', 'diff', $label($m), __('pms.recon.manual_differs', ['rs' => __('pms.res.statuses.'.$m->to_status).($m->room ? ' '.$m->room : ''),
                    'source' => __('pms.res.statuses.'.$rec['status']).($rec['room'] ? ' '.$rec['room'] : '')]));
            }
        }

        // HATA-142: kayıtlar uygulama saat diliminde (otel yerel saati); tesisin yerel günü o dilimdeki aralığa çevrilir
        $tz = (string) (DB::table('pms_properties')->where('id', $propertyId)->value('timezone') ?: config('app.timezone'));
        $utc = [CarbonImmutable::parse($date.' 00:00:00', $tz)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
            CarbonImmutable::parse($date.' 23:59:59', $tz)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')];
        // Eşitleme sorunları: o gün işlenemeyen (ör. dolu oda) ya da işaretlenen (açık bakiyeyle çıkış) kayıtlar — tekrarlar bir kez
        $issues = DB::table('pms_migration_changes as c')->leftJoin('pms_reservations as r', 'r.id', '=', 'c.reservation_id')
            ->leftJoin('pms_rooms as rm', 'rm.id', '=', 'r.room_id')->leftJoin('pms_profiles as p', 'p.id', '=', 'r.profile_id')
            ->where('c.property_id', $propertyId)->whereIn('c.result', ['failed', 'waiting', 'flagged'])
            ->where(fn ($q) => $q->whereBetween('c.created_at', $utc)->orWhereBetween('c.last_seen_at', $utc))->orderBy('c.id')
            ->get(['c.legacy_id', 'c.field', 'c.result', 'c.new_value', 'c.note', 'c.repeat_count', 'rm.number as room', 'p.display_name']);
        $times = $issues->groupBy(fn ($c) => $c->legacy_id.'|'.$c->field.'|'.$c->result.'|'.$c->note)->map(fn ($g) => $g->sum(fn ($c) => (int) ($c->repeat_count ?? 1)));
        foreach ($issues->unique(fn ($c) => $c->legacy_id.'|'.$c->field.'|'.$c->result.'|'.$c->note) as $c) {
            $n = $times[$c->legacy_id.'|'.$c->field.'|'.$c->result.'|'.$c->note] ?? 1;
            $ref = trim(($c->room ? $c->room.' ' : '').($c->display_name ?? '').($c->legacy_id ? ' #'.$c->legacy_id : ''));
            $field = __('pms.migration.fields.'.$c->field);
            $this->line('sync', 'diff', $ref ?: '—', (is_string($field) && ! str_starts_with($field, 'pms.') ? $field : $c->field).': '
                .trim((MigrationNote::render($c->note) ?? '').($c->result === 'flagged' && $c->new_value ? ' ('.$c->new_value.')' : '')).($n > 1 ? ' ×'.$n : ''));
        }

        // Aynı odada iki konaklayan: parti aktarımı yazdı ama uyardı; o günden ileriye bütün çiftler (oda, geceler, iki onay numarası)
        foreach (DoubleOccupancy::find($propertyId, $date) as $d) {
            $this->line('double', 'diff', $d['room'], __('pms.recon.double_booked', ['a' => $d['a'], 'b' => $d['b'], 'nights' => $d['nights'],
                'from' => CarbonImmutable::parse($d['from'])->format('d.m.Y'), 'to' => CarbonImmutable::parse($d['to'])->format('d.m.Y')]));
        }

        foreach ($this->lines as $l) {
            if ($l['kind'] === 'diff') {
                $summary[$l['section']]['diff']++;
            } elseif ($l['kind'] === 'ok') {
                $summary[$l['section']]['ok']++;
            }
        }

        return ['date' => $date, 'summary' => $summary, 'lines' => $this->lines, 'error' => $error, 'notice' => $notice];
    }

    private function line(string $section, string $kind, string $ref, string $detail): void
    {
        $this->lines[] = ['section' => $section, 'kind' => $kind, 'ref' => $ref, 'detail' => $detail];
    }

    /** @param array<string, float> $byCode para birimi → tutar */
    public static function amounts(array $byCode): string
    {
        return implode(', ', array_map(fn ($code, $v) => $code.' '.self::money((float) $v), array_keys($byCode), $byCode));
    }

    private static function money(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }
}
