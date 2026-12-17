<?php

namespace App\Http\Controllers;

use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\AttachmentService;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Rezervasyon / profil ekleri (Suite8 Linked Documents, SORU-19/5). Görme attachments.view, ekleme / silme attachments.manage, kimlik ve
 * pasaport (identity) ayrıca attachments.sensitive. Başka tesisin eki ve silinmiş ek 404. Dosya yalnız bu denetleyiciden verilir.
 */
class AttachmentController extends Controller
{
    public function __construct(private readonly AttachmentService $attachments) {}

    /** @return array{0: object, 1: string} [sahip satır, denetim adı] */
    private function owner(string $type, int $id): array
    {
        [$table, $name] = AttachmentService::TYPES[$type];
        $p = app(Property::class)->id;
        // Profil tesisler arası ortak olabilir (property_id boş); ek her zaman çalışılan tesise yazılır ve orada görünür
        $row = DB::table($table)->where('id', $id)->where(fn ($q) => $name === 'profile' ? $q->where('property_id', $p)->orWhereNull('property_id') : $q->where('property_id', $p))
            ->when($name === 'profile', fn ($q) => $q->whereNull('deleted_at'))->first();
        abort_unless($row, 404);

        return [$row, $name];
    }

    private function row(int $attachment): object
    {
        $row = DB::table('pms_attachments')->where('id', $attachment)->where('property_id', app(Property::class)->id)->whereNull('deleted_at')->whereNull('purged_at')->first();
        abort_unless($row, 404);
        abort_unless(AttachmentService::canSee($row), 403);

        return $row;
    }

    public function index(string $type, int $id): View
    {
        [$owner, $name] = $this->owner($type, $id);
        $rows = DB::table('pms_attachments as a')->leftJoin('pms_users as u', 'u.id', '=', 'a.uploaded_by')
            ->where('a.property_id', app(Property::class)->id)->where('a.attachable_type', $name)->where('a.attachable_id', $id)->whereNull('a.deleted_at')
            ->orderByDesc('a.id')->get(['a.*', 'u.username']);

        return view('attachments.index', [
            'type' => $type, 'owner' => $owner, 'ownerLabel' => $name === 'reservation' ? $owner->confirmation_number.' — '.DB::table('pms_profiles')->where('id', $owner->profile_id)->value('display_name') : $owner->display_name,
            'back' => $name === 'reservation' ? route('reservations.edit', $id) : (Gate::allows('permission', 'profiles.edit') ? route('profiles.edit', $id) : route('profiles.index')),
            'rows' => $rows->filter(fn ($r) => AttachmentService::canSee($r))->values(), 'hidden' => $rows->reject(fn ($r) => AttachmentService::canSee($r))->count(),
            'categories' => Gate::allows('permission', 'attachments.sensitive') ? AttachmentService::CATEGORIES : array_values(array_diff(AttachmentService::CATEGORIES, AttachmentService::SENSITIVE)),
        ]);
    }

    public function store(Request $request, string $type, int $id): RedirectResponse
    {
        $this->owner($type, $id);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.AttachmentService::MAX_KB],
            'category' => ['required', Rule::in(AttachmentService::CATEGORIES)],
            'description' => ['nullable', 'string', 'max:200'],
        ], ['file.max' => __('pms.attach.err_size', ['mb' => AttachmentService::MAX_KB / 1024])], ['file' => __('pms.attach.file'), 'category' => __('pms.attach.category')]);
        abort_if(in_array($data['category'], AttachmentService::SENSITIVE, true) && ! Gate::allows('permission', 'attachments.sensitive'), 403);
        $result = $this->attachments->store(app(Property::class)->id, $type, $id, $request->file('file'), $data['category'], $data['description'] ?? null, $request->user()->id);
        if (isset($result['error'])) {
            return back()->withInput()->withErrors(['file' => $result['error']]);
        }

        return back()->with('status', __('pms.attach.added'));
    }

    /** İndirme: her zaman "attachment". */
    public function download(int $attachment): BinaryFileResponse
    {
        return $this->send($this->row($attachment), 'attachment');
    }

    /** Önizleme: yalnız PDF, JPG, PNG tarayıcıda açılır; diğerleri indirilir. */
    public function preview(int $attachment): BinaryFileResponse
    {
        $row = $this->row($attachment);

        return $this->send($row, in_array(AttachmentService::kindOf($row), AttachmentService::INLINE, true) ? 'inline' : 'attachment');
    }

    private function send(object $row, string $disposition): BinaryFileResponse
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($row->file_path), 404);
        if (in_array($row->category, AttachmentService::SENSITIVE, true)) {
            Audit::record('attachment', (int) $row->id, 'attachment_viewed', null, ['file_name' => $row->file_name, 'as' => $disposition], null, (int) $row->property_id);
        }
        $name = AttachmentService::cleanName($row->file_name, AttachmentService::kindOf($row) ?? 'pdf');
        $fallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', Str::ascii($name)) ?: 'belge';
        $headers = [
            'Content-Type' => $row->mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $name, $fallback),
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; object-src 'self'; plugin-types application/pdf; sandbox allow-same-origin",
        ];
        if ($row->mime === 'application/pdf') {
            unset($headers['Content-Security-Policy']);   // tarayıcının PDF görüntüleyicisi sandbox'ta açılmaz
        }

        return response()->file($disk->path($row->file_path), $headers);
    }

    public function destroy(Request $request, int $attachment): RedirectResponse
    {
        $row = $this->row($attachment);
        $this->attachments->delete($row, $request->user()->id);

        return back()->with('status', __('pms.attach.deleted'));
    }
}
