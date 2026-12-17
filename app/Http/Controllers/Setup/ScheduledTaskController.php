<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Reports\ReportCatalog;
use App\Domain\Reports\ScheduledTaskService;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Ayarlar → Zamanlanmış görevler (Fidelio Miscellaneous → Scheduled tasks): liste, yeni / düzenle / kopyala, şimdi çalıştır, çalışma kayıtları. */
class ScheduledTaskController extends Controller
{
    public function __construct(private readonly ScheduledTaskService $tasks) {}

    public function index(Request $request): View
    {
        $p = app(Property::class);
        $rows = DB::table('pms_scheduled_tasks')->where('property_id', $p->id)->orderBy('name')->get();
        $selected = $rows->firstWhere('id', (int) $request->query('selected')) ?? null;

        return view('setup.scheduled-tasks.index', [
            'rows' => $rows, 'selected' => $selected, 'tz' => $p->timezone ?: config('app.timezone'),
            'runs' => $selected ? DB::table('pms_scheduled_task_runs as r')->leftJoin('pms_users as u', 'u.id', '=', 'r.user_id')
                ->where('r.scheduled_task_id', $selected->id)->orderByDesc('r.id')->limit(30)->get(['r.*', 'u.username']) : collect(),
        ]);
    }

    public function create(Request $request): View
    {
        $copy = $request->query('copy') ? DB::table('pms_scheduled_tasks')->where('property_id', app(Property::class)->id)->where('id', (int) $request->query('copy'))->first() : null;
        $task = $copy ? (object) (['id' => null, 'name' => $copy->name.' (2)'] + (array) $copy) : (object) ['id' => null, 'name' => '', 'report' => 'free_rooms', 'date_mode' => 'business_date',
            'range_days' => null, 'format' => 'excel', 'destination' => 'email', 'recipients' => '', 'subject' => '', 'body' => '', 'file_name' => '{date}-{time}',
            'rhythm' => 'daily', 'run_time' => '08:00', 'weekdays' => null, 'month_day' => null, 'is_active' => true];

        return $this->form($task);
    }

    public function edit(int $id): View
    {
        return $this->form($this->find($id));
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        return $this->save($request, $this->find($id));
    }

    public function destroy(int $id): RedirectResponse
    {
        $task = $this->find($id);
        DB::table('pms_scheduled_tasks')->where('id', $id)->delete();
        Audit::record('scheduled_task', $id, 'deleted', (array) $task, null, null, $task->property_id);

        return redirect()->route('setup.tasks.index')->with('status', __('pms.tasks.deleted', ['name' => $task->name]));
    }

    /** Fidelio "Execute": görevi hemen çalıştırır (zamanlaması değişmez). */
    public function execute(Request $request, int $id): RedirectResponse
    {
        $result = $this->tasks->run($this->find($id), $request->user()->id);

        return redirect()->route('setup.tasks.index', ['selected' => $id])
            ->with($result->status === 'ok' ? 'status' : 'error', $result->status === 'ok' ? __('pms.tasks.ran', ['rows' => $result->rows]).' '.$result->message : $result->message);
    }

    /** Çalışmanın ürettiği dosyayı indirir. */
    public function download(int $id, int $run, int $file): StreamedResponse
    {
        $this->find($id);
        $files = json_decode((string) DB::table('pms_scheduled_task_runs')->where('scheduled_task_id', $id)->where('id', $run)->value('files'), true) ?: [];
        $path = $files[$file] ?? abort(404);
        abort_unless(Storage::disk(ScheduledTaskService::DISK)->exists($path), 404);

        return Storage::disk(ScheduledTaskService::DISK)->download($path, basename($path));
    }

    private function save(Request $request, ?object $task): RedirectResponse
    {
        $p = app(Property::class);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'report' => ['required', Rule::in(array_keys(ReportCatalog::REPORTS))],
            'date_mode' => ['required', Rule::in(ScheduledTaskService::DATE_MODES)], 'range_days' => ['nullable', 'integer', 'between:1,366'],
            'format' => ['required', Rule::in(ScheduledTaskService::FORMATS)], 'destination' => ['required', Rule::in(ScheduledTaskService::DESTINATIONS)],
            'recipients' => ['nullable', 'required_if:destination,email', 'string', 'max:1000'], 'subject' => ['nullable', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:5000'], 'file_name' => ['nullable', 'string', 'max:150', 'regex:/^[A-Za-z0-9 ._\-{}]+$/'],
            'rhythm' => ['required', Rule::in(ScheduledTaskService::RHYTHMS)], 'run_time' => ['nullable', 'required_unless:rhythm,after_audit', 'date_format:H:i'],
            'weekdays' => ['nullable', 'array', 'required_if:rhythm,weekly'], 'weekdays.*' => ['integer', 'between:1,7'],
            'month_day' => ['nullable', 'required_if:rhythm,monthly', 'integer', 'between:1,28'],
        ], [], ['name' => __('pms.tasks.name'), 'recipients' => __('pms.tasks.recipients'), 'run_time' => __('pms.tasks.time'),
            'weekdays' => __('pms.tasks.weekdays'), 'month_day' => __('pms.tasks.month_day'), 'file_name' => __('pms.tasks.file_name')]);
        $bad = array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($data['recipients'] ?? ''))), fn ($e) => $e !== '' && ! filter_var($e, FILTER_VALIDATE_EMAIL));
        if ($bad) {
            return back()->withInput()->withErrors(['recipients' => __('pms.tasks.err_email', ['email' => implode(', ', $bad)])]);
        }
        $values = array_merge($data, ['weekdays' => ! empty($data['weekdays']) ? json_encode(array_map('intval', $data['weekdays'])) : null,
            'is_active' => $request->boolean('is_active'), 'updated_at' => now()]);
        $values['next_run_at'] = $this->tasks->nextRun((object) ($values + ['next_run_at' => null]), $p, CarbonImmutable::now());
        if ($task) {
            DB::table('pms_scheduled_tasks')->where('id', $task->id)->update($values);
            $id = $task->id;
            Audit::record('scheduled_task', $id, 'updated', array_intersect_key((array) $task, $values), $values, null, $p->id);
        } else {
            $id = DB::table('pms_scheduled_tasks')->insertGetId($values + ['property_id' => $p->id, 'created_by' => $request->user()->id, 'created_at' => now()]);
            Audit::record('scheduled_task', $id, 'created', null, $values, null, $p->id);
        }

        return redirect()->route('setup.tasks.index', ['selected' => $id])->with('status', __('pms.common.saved', ['name' => $data['name']]));
    }

    private function form(object $task): View
    {
        return view('setup.scheduled-tasks.form', ['task' => $task, 'reports' => collect(ReportCatalog::REPORTS)->keys()->sortBy(fn ($k) => __('pms.reports.r.'.$k))->values()]);
    }

    private function find(int $id): object
    {
        return DB::table('pms_scheduled_tasks')->where('property_id', app(Property::class)->id)->where('id', $id)->first() ?? abort(404);
    }
}
