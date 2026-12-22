<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Housekeeping\Services\InspectionService;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use App\Support\Audit\DeletedRows;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * B5 — Ayarlar → Kontrol listeleri: Inspected için oda kontrol şablonları. Şablon oda tipine özel ya da genel (boş tip); adımlar
 * satır satır yazılır, "*" ile başlayan adım zorunludur. Yapılmış kontroller adımların metnini sakladığından şablon değişse de geçmiş bozulmaz.
 */
class InspectionChecklistController extends Controller
{
    public function index(Request $request): View
    {
        $p = app(Property::class)->id;
        $rows = DB::table('pms_checklist_templates as t')->leftJoin('pms_room_types as rt', 'rt.id', '=', 't.room_type_id')->where('t.property_id', $p)
            ->where('t.key', InspectionService::KEY)->orderBy('t.sort')->orderBy('t.code')->get(['t.*', 'rt.code as room_type']);
        $id = $request->query('id');
        $current = $id === 'new' ? null : ($id ? $rows->firstWhere('id', (int) $id) : $rows->first());

        return view('setup.inspection-checklists', [
            'rows' => $rows, 'current' => $current, 'new' => $id === 'new' || $rows->isEmpty(),
            'steps' => $current ? DB::table('pms_checklist_steps')->where('checklist_template_id', $current->id)->orderBy('sequence')->get() : collect(),
            'roomTypes' => DB::table('pms_room_types')->where('property_id', $p)->orderBy('code')->get(['id', 'code', 'name']),
            'inspections' => $current ? DB::table('pms_room_inspections')->where('template_id', $current->id)->count() : 0,
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = app(Property::class)->id;
        $row = $id ? DB::table('pms_checklist_templates')->where('property_id', $p)->where('key', InspectionService::KEY)->where('id', $id)->first() ?? abort(404) : null;
        $request->merge(['code' => mb_strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', Rule::unique('pms_checklist_templates', 'code')->where('property_id', $p)->where('key', InspectionService::KEY)->ignore($row?->id)],
            'name' => ['required', 'string', 'max:100'],
            'room_type_id' => ['nullable', 'integer', Rule::exists('pms_room_types', 'id')->where('property_id', $p)],
            'sort' => ['nullable', 'integer', 'between:0,999'],
            'steps' => ['required', 'string', 'max:10000'],
        ], [], ['steps' => __('pms.insp.steps')]);
        $steps = collect(preg_split('/\R/', $data['steps']))->map(fn ($l) => trim($l))->filter()->values()
            ->map(fn ($l) => ['required' => str_starts_with($l, '*'), 'text' => mb_substr(trim(ltrim($l, '*')), 0, 200)])->filter(fn ($s) => $s['text'] !== '')->values();
        if ($steps->isEmpty()) {
            return back()->withInput()->withErrors(['steps' => __('pms.insp.err_steps')]);
        }
        $values = ['code' => $data['code'], 'name' => $data['name'], 'room_type_id' => $data['room_type_id'] ?? null, 'sort' => (int) ($data['sort'] ?? 0),
            'is_active' => $request->boolean('is_active'), 'updated_at' => now()];

        $id = DB::transaction(function () use ($p, $row, $values, $steps) {
            if ($row) {
                DB::table('pms_checklist_templates')->where('id', $row->id)->update($values);
                $id = (int) $row->id;
                $old = DB::table('pms_checklist_steps')->where('checklist_template_id', $id)->orderBy('sequence');
                $before = DeletedRows::snapshot($old)['pms_checklist_steps'] ?? [];
                $old->delete();
            } else {
                $id = (int) DB::table('pms_checklist_templates')->insertGetId($values + ['property_id' => $p, 'key' => InspectionService::KEY, 'department' => 'housekeeping', 'created_at' => now()]);
            }
            foreach ($steps as $i => $s) {
                DB::table('pms_checklist_steps')->insert(['checklist_template_id' => $id, 'sequence' => $i + 1, 'title' => $s['text'], 'is_blocking' => $s['required']]);
            }
            Audit::recordOrFail('checklist_template', $id, $row ? 'updated' : 'created', $row ? (array) $row + ['pms_checklist_steps' => $before] : null, $values + ['steps' => $steps->all()], null, $p);

            return $id;
        });

        return redirect()->route('setup.inspection-checklists.index', ['id' => $id])->with('status', __('pms.insp.saved'));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = app(Property::class)->id;
        DB::table('pms_checklist_templates')->where('property_id', $p)->where('key', InspectionService::KEY)->where('id', $id)->exists() || abort(404);
        // Yapılmış kontroller adımlarıyla kalır; boşalan template_id bağı izde
        DeletedRows::record('checklist_template', $id, $p, DB::table('pms_checklist_steps')->where('checklist_template_id', $id),
            ['room_inspection_ids' => DB::table('pms_room_inspections')->where('template_id', $id)->orderBy('id')->pluck('id')->all()], DB::table('pms_checklist_templates')->where('id', $id));

        return redirect()->route('setup.inspection-checklists.index')->with('status', __('pms.insp.deleted'));
    }
}
