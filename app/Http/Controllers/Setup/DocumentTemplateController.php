<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Cashiering\Services\ProformaService;
use App\Domain\Core\Models\Property;
use App\Domain\Reservations\Services\RegistrationCardService;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Ayarlar → Belge şablonları (EKSIK-68): kayıt kartı ve bilgi faturası (SORU-19/9) alt metni. Dil başına bir varsayılan; düz metin + {alan} yer tutucuları.
 */
class DocumentTemplateController extends Controller
{
    public const TYPES = [RegistrationCardService::TYPE, ProformaService::TYPE];

    public function index(Request $request): View
    {
        $p = $this->p();
        $rows = DB::table('pms_document_templates')->where('property_id', $p)->whereIn('type', self::TYPES)->orderBy('type')->orderBy('language_code')->orderBy('name')->get();
        $current = $request->query('id') === 'new' ? null : ($rows->firstWhere('id', (int) $request->query('id')) ?? $rows->first());

        return view('setup.document-templates', [
            'rows' => $rows, 'current' => $current, 'new' => $request->query('id') === 'new' || ! $current,
            'languages' => array_keys(config('app.locales')), 'fields' => RegistrationCardService::FIELDS,
        ]);
    }

    public function save(Request $request, ?int $id = null): RedirectResponse
    {
        $p = $this->p();
        $old = $id ? DB::table('pms_document_templates')->where('id', $id)->where('property_id', $p)->whereIn('type', self::TYPES)->first() : null;
        $id && abort_unless($old, 404);
        $data = $request->validate([
            'type' => ['required', Rule::in(self::TYPES)],
            'language_code' => ['required', Rule::in(array_keys(config('app.locales')))],
            'name' => ['required', 'string', 'max:100'],
            'body' => ['required', 'string', 'max:20000'],
        ], [], ['name' => __('pms.common.name'), 'body' => __('pms.regc.body'), 'language_code' => __('pms.regc.language')]);
        $data['is_default'] = $request->boolean('is_default');
        $id = DB::transaction(function () use ($id, $data, $p, $old) {
            if ($data['is_default']) {   // dil başına tek varsayılan
                DB::table('pms_document_templates')->where('property_id', $p)->where('type', $data['type'])->where('language_code', $data['language_code'])
                    ->when($id, fn ($q) => $q->where('id', '!=', $id))->update(['is_default' => false, 'updated_at' => now()]);
            }
            if ($id) {
                DB::table('pms_document_templates')->where('id', $id)->update($data + ['updated_at' => now()]);
                Audit::record('document_template', $id, 'updated', array_intersect_key((array) $old, $data), $data, null, $p);

                return $id;
            }
            $id = DB::table('pms_document_templates')->insertGetId($data + ['property_id' => $p, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('document_template', $id, 'created', null, $data, null, $p);

            return $id;
        });

        return redirect()->route('setup.document-templates.index', ['id' => $id])->with('status', __('pms.common.saved', ['name' => $data['name']]));
    }

    public function destroy(int $id): RedirectResponse
    {
        $p = $this->p();
        $row = DB::table('pms_document_templates')->where('id', $id)->where('property_id', $p)->whereIn('type', self::TYPES)->first();
        abort_unless($row, 404);
        DB::transaction(function () use ($id) {
            DB::table('pms_documents')->where('template_id', $id)->update(['template_id' => null]);
            DB::table('pms_document_templates')->where('id', $id)->delete();
        });
        Audit::record('document_template', $id, 'deleted', (array) $row, null, null, $p);

        return redirect()->route('setup.document-templates.index')->with('status', __('pms.catalog.deleted', ['code' => $row->name]));
    }

    private function p(): int
    {
        return app(Property::class)->id;
    }
}
