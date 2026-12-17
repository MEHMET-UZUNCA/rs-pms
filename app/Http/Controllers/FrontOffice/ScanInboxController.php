<?php

namespace App\Http\Controllers\FrontOffice;

use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\AttachmentService;
use App\Domain\Core\Services\Scan\ScanInboxService;
use App\Domain\Core\Services\Scan\ScanInboxSettings;
use App\Http\Controllers\Controller;
use App\Support\Audit\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Ön büro → Eşleşmeyen taramalar (docs/23): kimlik / pasaport taramaları, MRZ verisi, öneriler; Bağla / Yoksay / OCR'ı yeniden dene.
 * Yetki: attachments.manage + attachments.sensitive (kimlik belgesi). Görüntüleme denetime yazılır.
 */
class ScanInboxController extends Controller
{
    public const STATUSES = ['pending', 'linked', 'ignored'];

    private function row(int $id): object
    {
        $row = DB::table('pms_scan_inbox')->where('id', $id)->where('property_id', app(Property::class)->id)->first();
        abort_unless($row, 404);

        return $row;
    }

    public function index(Request $request): View
    {
        $p = app(Property::class)->id;
        $status = in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : 'pending';
        $rows = DB::table('pms_scan_inbox as s')->leftJoin('pms_profiles as pr', 'pr.id', '=', 's.profile_id')
            ->leftJoin('pms_reservations as r', 'r.id', '=', 's.reservation_id')->leftJoin('pms_users as u', 'u.id', '=', 's.linked_by')
            ->where('s.property_id', $p)->where('s.status', $status)->orderByDesc('s.received_at')->limit(200)
            ->get(['s.*', 'pr.display_name as profile_name', 'r.confirmation_number', 'u.username']);
        $ids = $rows->flatMap(fn ($r) => array_column((array) json_decode((string) $r->suggestions, true), 'reservation_id'))->filter()->unique()->all();

        return view('front-office.scan-inbox', [
            'rows' => $rows, 'status' => $status, 'pathError' => ScanInboxSettings::pathError($p), 'settings' => ScanInboxSettings::get($p),
            'confirmations' => DB::table('pms_reservations')->whereIn('id', $ids ?: [0])->pluck('confirmation_number', 'id'),
            'counts' => DB::table('pms_scan_inbox')->where('property_id', $p)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function preview(int $id): BinaryFileResponse
    {
        $row = $this->row($id);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($row->file_path), 404);
        Audit::record('scan_inbox', (int) $row->id, 'scan_viewed', null, ['file_name' => $row->original_name], null, (int) $row->property_id);

        return response()->file($disk->path($row->file_path), ['Content-Type' => $row->mime, 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store', 'Content-Disposition' => 'inline; filename="scan-'.$row->id.'.'.(AttachmentService::kindOf($row) ?? 'pdf').'"']);
    }

    /** Bağla: öneriden profil / rezervasyon ya da elle onay no (rezervasyon) veya profil no. */
    public function link(Request $request, int $id, ScanInboxService $service): RedirectResponse
    {
        $row = $this->row($id);
        if ($row->status !== 'pending') {
            return back()->with('error', __('pms.scan.not_pending'));
        }
        $p = app(Property::class)->id;
        $data = $request->validate(['target' => ['required', 'string', 'max:30'], 'fill_identity' => ['boolean']], [], ['target' => __('pms.scan.target')]);
        // "r:<id>" öneriden rezervasyon, "p:<id>" öneriden profil; elle: onay no, o yoksa profil no
        $target = trim($data['target']);
        $reservations = DB::table('pms_reservations')->where('property_id', $p);
        $reservation = str_starts_with($target, 'r:') ? (clone $reservations)->where('id', (int) substr($target, 2))->first(['id', 'profile_id'])
            : (str_starts_with($target, 'p:') ? null : (clone $reservations)->where('confirmation_number', $target)->first(['id', 'profile_id']));
        $profileNo = str_starts_with($target, 'p:') ? substr($target, 2) : $target;
        $profileId = $reservation?->profile_id ?? (! str_starts_with($target, 'r:') && ctype_digit($profileNo)
            ? DB::table('pms_profiles')->where('id', (int) $profileNo)->where(fn ($q) => $q->where('property_id', $p)->orWhereNull('property_id'))
                ->whereNull('deleted_at')->value('id') : null);
        if (! $profileId) {
            return back()->withInput()->with('error', __('pms.scan.target_not_found', ['target' => $target]));
        }
        $service->link($row, (int) $profileId, $reservation ? (int) $reservation->id : null, $request->user()->id, $request->boolean('fill_identity'));
        // Kontrol hanesi tutmayan MRZ kimlik bilgisine eklenmez; istendiyse söylenir
        $skipped = $request->boolean('fill_identity') && ! (json_decode((string) $row->mrz, true)['valid'] ?? false);

        return back()->with('status', __('pms.scan.linked').($skipped ? ' '.__('pms.scan.fill_identity_invalid') : ''));
    }

    public function ignore(Request $request, int $id, ScanInboxService $service): RedirectResponse
    {
        $service->ignore($this->row($id), $request->user()->id);

        return back()->with('status', __('pms.scan.ignored'));
    }

    public function retry(int $id, ScanInboxService $service): RedirectResponse
    {
        $row = $this->row($id);
        if ($row->status === 'pending') {
            $service->recognize((int) $row->id);
        }

        return back()->with('status', __('pms.scan.retried'));
    }
}
