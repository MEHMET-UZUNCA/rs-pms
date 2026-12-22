<?php

namespace App\Http\Controllers\Miscellaneous;

use App\Domain\Cashiering\Exceptions\PostingException;
use App\Domain\Core\Models\Property;
use App\Domain\NightAudit\Exceptions\NightAuditException;
use App\Domain\NightAudit\Services\NightAuditService;
use App\Domain\NightAudit\Support\NightAuditAnswers;
use App\Domain\NightAudit\Support\NightAuditGate;
use App\Domain\Reservations\Exceptions\ReservationException;
use App\Http\Controllers\Controller;
use App\Support\BusinessDateInput;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Gece Kapanışı (Fidelio "Night Audit"): kontrol listesi, amir onayıyla geçiş, adım adım çalıştırma, son kapanışın istatistik ve gelir özeti.
 */
class NightAuditController extends Controller
{
    public function __construct(private readonly NightAuditService $audit) {}

    public function index(Request $request): View
    {
        $property = app(Property::class);
        $columns = ['r.id', 'r.business_date', 'r.status', 'r.started_at', 'r.finished_at', 'r.exceptions_count', 'r.current_step', 'u.username'];
        $runQuery = fn () => DB::table('pms_night_audit_runs as r')->leftJoin('pms_users as u', 'u.id', '=', 'r.run_by')->where('r.property_id', $property->id);
        $runs = $runQuery()->orderByDesc('r.business_date')->limit(10)->get($columns);
        $last = $runs->firstWhere('status', 'completed');
        // A6: önceki bir kapanışın adımları, uyarıları ve özeti tarih seçilerek görülür (?date=gg.aa.yyyy)
        $picked = null;
        if ($request->filled('date')) {
            $day = BusinessDateInput::parse((string) $request->query('date'), $property->current_business_date);
            $picked = $day ? ($runQuery()->where('r.business_date', $day->toDateString())->first($columns) ?? false) : false;
            if ($picked) {
                $last = $picked;
            }
        }
        // HATA-128: iş günü ilerledikten sonra kesilen kapanış ekranın konusudur (takılı uyarısı, devralma ve sürdürme o günü kapatır)
        $interrupted = NightAuditService::interrupted($property->id);
        $current = $interrupted ? $runQuery()->where('r.id', $interrupted->id)->first($columns)
            : $runs->first(fn ($r) => $r->business_date === $property->current_business_date->toDateString() || str_starts_with((string) $r->business_date, $property->current_business_date->toDateString()));

        return view('miscellaneous.night-audit', [
            'businessDate' => $property->current_business_date,
            'canClose' => $interrupted || NightAuditService::canCloseToday($property), 'today' => NightAuditService::today($property),
            'blocked' => NightAuditService::blockedReason($property),   // paralel dönem: kapanış kapalı, nedeni ekranda
            'auditDate' => $interrupted ? CarbonImmutable::parse($interrupted->business_date) : $property->current_business_date,
            'interrupted' => $interrupted,
            'checks' => $interrupted ? [] : $this->audit->preview($property->id),
            'answers' => NightAuditAnswers::get($property->id),
            'runs' => $runs,
            'steps' => $current ? DB::table('pms_night_audit_steps')->where('run_id', $current->id)->orderBy('sequence')->get()->keyBy('code') : collect(),
            'current' => $current,
            // HATA-112: takılı kalan kapanış (süreci yok / sinyal kesik): yetkili kullanıcıya devral ve sürdür formu
            'stale' => $current && $current->status === 'running' ? NightAuditGate::staleReason(DB::table('pms_night_audit_runs')->find($current->id)) : null,
            'last' => $last,
            // HATA-79: son tamamlanan kapanışın adımları ve uyarıları (atlanan hizmet ücretleri) iş günü ilerledikten sonra da görünür
            'lastSteps' => $last ? DB::table('pms_night_audit_steps')->where('run_id', $last->id)->orderBy('sequence')->get() : collect(),
            'lastChecks' => $last ? DB::table('pms_night_audit_checks')->where('run_id', $last->id)
                ->where(fn ($q) => $q->where('items_count', '>', 0)->orWhereNotNull('acknowledged_reason'))->orderBy('id')->get() : collect(),
            'picked' => $picked, 'pickedInput' => (string) $request->query('date', ''),
            'runDates' => $runQuery()->orderByDesc('r.business_date')->limit(60)->pluck('r.business_date'),
            'stats' => $last ? DB::table('pms_daily_statistics')->where('property_id', $property->id)->where('business_date', $last->business_date)->where('dimension', 'total')->first() : null,
            'revenue' => $last ? DB::table('pms_daily_revenue as r')->join('pms_transaction_codes as t', 't.id', '=', 'r.transaction_code_id')
                ->where('r.property_id', $property->id)->where('r.business_date', $last->business_date)
                ->groupBy('t.code', 't.name')->orderByDesc(DB::raw('SUM(r.gross_amount)'))
                ->selectRaw('t.code, t.name, SUM(r.postings_count) AS postings, SUM(r.net_amount) AS net, SUM(r.tax_amount) AS tax, SUM(r.gross_amount) AS gross')->get() : collect(),
        ]);
    }

    public function run(Request $request): RedirectResponse
    {
        $property = app(Property::class);
        $reasons = array_filter((array) $request->input('override', []), fn ($v) => trim((string) $v) !== '');
        if ($reasons && ! Gate::allows('permission', 'night_audit.override')) {
            abort(403, __('pms.audit.no_override'));
        }
        $acknowledged = array_map(fn ($v) => mb_substr(trim((string) $v), 0, 200).' — '.$request->user()->username, $reasons);
        // HATA-67: ekranın gösterdiği iş günü gönderilir; eski sekmeden / çift tıklamayla gelen ikinci istek o günü tekrar kapatamaz
        $expected = (string) $request->input('business_date');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $expected)) {
            return back()->with('error', __('pms.audit.held').' '.__('pms.err.audit_refresh'));
        }

        // HATA-112: takılı kapanışı devralma yalnız night_audit.override yetkisiyle ve gerekçeyle (denetim kaydına yazılır)
        $takeover = null;
        if ($request->boolean('do_takeover')) {
            if (! Gate::allows('permission', 'night_audit.override')) {
                abort(403, __('pms.audit.no_override'));
            }
            $takeover = trim((string) $request->input('takeover'));
            if ($takeover === '') {
                return back()->with('error', __('pms.audit.takeover_reason_required'));
            }
            $takeover = mb_substr($takeover, 0, 200).' — '.$request->user()->username;
        }

        try {
            $runId = $this->audit->run($property->id, $request->user()->id, $acknowledged, $expected, $takeover);
        } catch (NightAuditException $e) {
            // HATA-130: ileti hiçbir zaman boş kalmaz
            return back()->with('error', __('pms.audit.held').' '.(trim($e->getMessage()) !== '' ? $e->getMessage() : __('pms.audit.failed_unknown')));
        } catch (ReservationException|PostingException $e) {   // adımda iş kuralı: kapanış "hata"da durdu, ileti gösterilir
            return back()->with('error', __('pms.audit.held').' '.(trim($e->getMessage()) !== '' ? $e->getMessage().' ' : '').__('pms.audit.failed_unknown'));
        } catch (\Throwable $e) {   // beklenmeyen hata: ayrıntı günlükte ve adım listesinde
            report($e);

            return back()->with('error', __('pms.audit.held').' '.__('pms.audit.failed_unknown'));
        }
        // HATA-79: yazılamayıp atlanan hizmet ücretleri tamamlanma iletisinde (sayı) ve ekranda (liste)
        $skipped = self::skipped(DB::table('pms_night_audit_steps')->where('run_id', $runId)->get());
        $closing = CarbonImmutable::parse(DB::table('pms_night_audit_runs')->where('id', $runId)->value('business_date'))->format('d.m.Y');   // HATA-128: sürdürülen gün
        $message = __('pms.audit.completed', ['closed' => $closing, 'next' => $property->fresh()->current_business_date->format('d.m.Y')])
            .($skipped ? ' '.__('pms.audit.completed_skipped', ['count' => count($skipped)]) : '')
            .(($extended = self::extended(DB::table('pms_night_audit_steps')->where('run_id', $runId)->get())) ? ' '.__('pms.audit.due_outs_extended', ['list' => implode(', ', $extended)]) : '');

        return redirect()->route('night-audit.index')->with('status', $message)->with('audit_skipped', $skipped);
    }

    /**
     * SORU-31: kontrol adımında bir gece uzatılan rezervasyon numaraları.
     *
     * @param  iterable<object>  $steps
     * @return list<string>
     */
    public static function extended(iterable $steps): array
    {
        foreach ($steps as $s) {
            if ($s->code === 'checks' && $s->result) {
                return array_map('strval', (array) (json_decode((string) $s->result, true)['due_outs_extended'] ?? []));
            }
        }

        return [];
    }

    /**
     * Adım sonuçlarındaki atlanan hizmet ücretleri (room_charges → services_skipped).
     *
     * @param  iterable<object>  $steps
     * @return list<string>
     */
    public static function skipped(iterable $steps): array
    {
        $lines = [];
        foreach ($steps as $s) {
            $result = $s->result ? (array) json_decode((string) $s->result, true) : [];
            array_push($lines, ...array_map('strval', (array) ($result['services_skipped'] ?? [])));
        }

        return $lines;
    }

    /** Fidelio "Answers for Automatic Night Audit": değiştirilebilen kontrollerin Stop / Continue cevabı. */
    public function answers(Request $request): RedirectResponse
    {
        $data = $request->validate(['answer' => ['required', 'array'], 'answer.*' => ['in:'.implode(',', NightAuditAnswers::ANSWERS)]]);
        NightAuditAnswers::save(app(Property::class)->id, $data['answer'], $request->user()->id);

        return redirect()->route('night-audit.index')->with('status', __('pms.audit.answers_saved'));
    }
}
