<?php

namespace App\Domain\Reports;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\ReportController;
use App\Mail\ScheduledReportMail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Zamanlanmış görevler (Fidelio Scheduled tasks): rapor belli zamanlarda e-postayla ya da dosya olarak gider.
 * Ritim: her gün / haftanın günleri / ayın günü (otelin saatiyle) ya da gece kapanışından hemen sonra. Her çalışma kaydedilir.
 * Zamanlayıcı her dakika pms:scheduled-tasks çalıştırır; ekrandan "Şimdi çalıştır" ile elle de çalışır.
 */
class ScheduledTaskService
{
    public const RHYTHMS = ['daily', 'weekly', 'monthly', 'after_audit'];

    public const DATE_MODES = ['business_date', 'today', 'tomorrow', 'yesterday', 'month_start', 'closed_day'];

    public const FORMATS = ['excel', 'html', 'both'];

    public const DESTINATIONS = ['email', 'file'];

    public const DISK = 'local';

    public function __construct(private readonly ReportBuilder $builder) {}

    /** Zamanı gelen görevleri çalıştırır; çalışan görev sayısı. */
    public function runDue(): int
    {
        $count = 0;
        $due = DB::table('pms_scheduled_tasks')->where('is_active', true)->where('rhythm', '!=', 'after_audit')
            ->whereNotNull('next_run_at')->where('next_run_at', '<=', now())->orderBy('next_run_at')->get();
        foreach ($due as $task) {
            $this->run($task);
            $count++;
        }

        return $count;
    }

    /** Gece kapanışı bittiğinde: "kapanıştan sonra" görevleri kapanan günle çalışır. */
    public function runAfterAudit(int $propertyId, string $closedDay): int
    {
        $tasks = DB::table('pms_scheduled_tasks')->where('property_id', $propertyId)->where('is_active', true)->where('rhythm', 'after_audit')->get();
        foreach ($tasks as $task) {
            $this->run($task, null, CarbonImmutable::parse($closedDay));
        }

        return $tasks->count();
    }

    /** Görevi çalıştırır, sonucu kaydeder, bir sonraki zamanı hesaplar. */
    public function run(object $task, ?int $userId = null, ?CarbonImmutable $closedDay = null): object
    {
        $started = now();
        $property = Property::query()->findOrFail($task->property_id);
        $files = [];
        $rows = 0;
        try {
            $report = ReportCatalog::REPORTS[$task->report] ?? throw new \RuntimeException("Rapor yok: {$task->report}");
            $filters = $this->filters($task, $property, $report, $closedDay);
            $result = $this->builder->run($task->report, $property, $filters);
            $rows = count($result['rows']);
            $title = ReportCatalog::label($task->report);
            $stamp = CarbonImmutable::now($property->timezone ?: config('app.timezone'));
            $base = trim(strtr((string) ($task->file_name ?: Str::slug($task->name)), ['{date}' => $stamp->format('Ymd'), '{time}' => $stamp->format('Hi')]));
            $base = preg_replace('/\.(csv|xls|xlsx|html?)$/i', '', $base) ?: 'rapor';
            $attachments = [];
            if (in_array($task->format, ['excel', 'both'], true)) {
                $attachments[$base.'.csv'] = ReportController::csvText($result);
            }
            if (in_array($task->format, ['html', 'both'], true)) {
                $attachments[$base.'.html'] = view('reports.print', ['key' => $task->report, 'report' => $report, 'filters' => $filters, 'result' => $result,
                    'base' => $property->base_currency, 'archive' => null, 'standalone' => true])->render();   // e-posta eki: logo gömülü, iç adres ve araç çubuğu yok
            }
            $dir = 'scheduled/'.$stamp->format('Y-m-d');
            foreach ($attachments as $name => $content) {
                Storage::disk(self::DISK)->put($dir.'/'.$name, $content);
                $files[] = $dir.'/'.$name;
            }
            if ($task->destination === 'email') {
                $to = $this->recipients($task->recipients);
                if (! $to) {
                    throw new \RuntimeException(__('pms.tasks.err_no_recipient'));
                }
                $subject = strtr((string) ($task->subject ?: $task->name.' — '.$title), ['{date}' => $filters['from']->format('d.m.Y')]);
                Mail::to($to)->send(new ScheduledReportMail($subject, (string) ($task->body ?? ''), $title, $filters, $rows, $attachments));
            }
            $status = 'ok';
            $message = $task->destination === 'email' ? __('pms.tasks.sent', ['to' => implode(', ', $this->recipients($task->recipients))]) : __('pms.tasks.saved_file');
        } catch (\Throwable $e) {
            $status = 'error';
            $message = Str::limit($e->getMessage(), 990, '');
            report($e);
        }

        DB::table('pms_scheduled_task_runs')->insert(['scheduled_task_id' => $task->id, 'started_at' => $started, 'status' => $status, 'rows' => $rows,
            'message' => $message, 'files' => $files ? json_encode($files) : null, 'user_id' => $userId]);
        DB::table('pms_scheduled_tasks')->where('id', $task->id)->update(['last_run_at' => $started, 'last_status' => $status,
            'next_run_at' => $this->nextRun($task, $property, $userId ? null : CarbonImmutable::now()), 'updated_at' => now()]);

        return (object) ['status' => $status, 'message' => $message, 'rows' => $rows, 'files' => $files];
    }

    /**
     * Bir sonraki çalışma zamanı (UTC). Kapanıştan sonra çalışanlarda null. Elle çalıştırmada zamanlama değişmez.
     */
    public function nextRun(object $task, Property $property, ?CarbonImmutable $after = null): ?string
    {
        if ($task->rhythm === 'after_audit' || ! $task->run_time || ! $task->is_active) {
            return null;
        }
        if ($after === null && $task->next_run_at && CarbonImmutable::parse($task->next_run_at)->isFuture()) {
            return (string) $task->next_run_at;
        }
        $tz = $property->timezone ?: config('app.timezone');
        $from = ($after ?? CarbonImmutable::now())->setTimezone($tz);
        [$h, $m] = array_map('intval', explode(':', $task->run_time));
        $days = array_map('intval', json_decode((string) $task->weekdays, true) ?: []);
        for ($i = 0; $i <= 62; $i++) {
            $candidate = $from->startOfDay()->addDays($i)->setTime($h, $m);
            if ($candidate->lte($from)) {
                continue;
            }
            $ok = match ($task->rhythm) {
                'weekly' => in_array($candidate->dayOfWeekIso, $days ?: [1], true),
                'monthly' => $candidate->day === max(1, min(28, (int) ($task->month_day ?: 1))),
                default => true,
            };
            if ($ok) {
                return $candidate->setTimezone(config('app.timezone'))->toDateTimeString();   // HATA-142: kayıtlar uygulama (otel) saatinde
            }
        }

        return null;
    }

    /**
     * Raporun tarih süzgeçleri: başlangıç görevin tarih seçeneğinden, aralıklı raporda bitiş gün sayısından.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function filters(object $task, Property $property, array $report, ?CarbonImmutable $closedDay = null): array
    {
        $bd = $property->current_business_date->toImmutable();
        $today = CarbonImmutable::now($property->timezone ?: config('app.timezone'))->startOfDay();
        $from = match ($task->date_mode) {
            'today' => $today, 'tomorrow' => $today->addDay(), 'yesterday' => $today->subDay(),
            'month_start' => $bd->startOfMonth(), 'closed_day' => $closedDay ?? $bd->subDay(),
            default => $closedDay ?? $bd,
        };
        $from = CarbonImmutable::parse($from->toDateString());
        $range = in_array('range', $report['filters'], true);
        $to = $range ? ($task->range_days ? $from->addDays(max(0, (int) $task->range_days - 1)) : ($report['group'] === 'finance' ? ($closedDay ?? $bd) : $from->addDays($report['default_days'] ?? 13))) : $from;
        if ($to->lt($from)) {
            $to = $from;
        }

        return ['from' => $from, 'to' => $to, 'room_type' => null, 'user' => null, 'unassigned' => false, 'clean' => false];
    }

    /** @return list<string> */
    public function recipients(?string $list): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) $list)), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }
}
