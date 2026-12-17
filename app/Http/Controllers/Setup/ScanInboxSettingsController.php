<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Domain\Core\Services\Scan\MrzReader;
use App\Domain\Core\Services\Scan\ScanInboxService;
use App\Domain\Core\Services\Scan\ScanInboxSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Ayarlar → Tarama klasörü: yol, açık / kapalı, otomatik eşleştirme (varsayılan kapalı) ve "Bağlantıyı test et" (docs/23). */
class ScanInboxSettingsController extends Controller
{
    public function edit(MrzReader $reader): View
    {
        $p = app(Property::class)->id;

        return view('setup.scan-inbox', ['settings' => ScanInboxSettings::get($p), 'health' => ScanInboxSettings::health($p),
            'tools' => $tools = collect(['tesseract', 'pdftoppm', 'convert'])->mapWithKeys(fn ($t) => [$t => $reader->available($t)])->all(),
            // HATA-98: MRZ eğitim verisi (mrz ya da ocrb) gerekli; yalnız "eng" ile ad satırı ve '<' dolgusu güvenilir okunmaz
            'ocrLang' => $tools['tesseract'] ? $reader->language() : null]);
    }

    public function update(Request $request, ScanInboxService $service): RedirectResponse
    {
        $p = app(Property::class)->id;
        $data = $request->validate(['inbox_path' => ['nullable', 'string', 'max:500', function ($attribute, $value, $fail) use ($service) {
            // göreli yol "/ ile başlamalı", ağ yolu UNC iletisini alır (test düğmesindeki gibi)
            if (in_array($error = $service->checkPath((string) $value), ['unc', 'not_absolute'], true)) {
                $fail(__('pms.scan.errors.'.$error));
            }
        }]], [], ['inbox_path' => __('pms.scan.inbox_path')]);
        $path = trim((string) ($data['inbox_path'] ?? '')) ?: null;
        ScanInboxSettings::save($p, ['inbox_path' => $path !== null ? rtrim($path, '/') ?: '/' : null, 'enabled' => $request->boolean('enabled') && $path !== null,
            'auto_link' => $request->boolean('auto_link')], $request->user()->id);
        if ($path !== null) {
            $service->updateHealth($p, $service->checkPath($path), $request->user()->id);
        }

        return redirect()->route('setup.scan-inbox')->with('status', __('pms.scan.saved'));
    }

    /** Bağlantıyı test et: klasör var mı, okunur mu, _rejected yazılır mı. Girilen (kaydedilmemiş) yol da denenebilir. */
    public function test(Request $request, ScanInboxService $service): RedirectResponse
    {
        $p = app(Property::class)->id;
        $path = trim((string) $request->input('inbox_path', ScanInboxSettings::get($p)['inbox_path']));
        $error = $service->checkPath($path);
        if ($path === (string) ScanInboxSettings::get($p)['inbox_path']) {
            $service->updateHealth($p, $error, $request->user()->id);
        }

        return redirect()->route('setup.scan-inbox')->withInput(['inbox_path' => $path])
            ->with($error ? 'error' : 'status', $error ? __('pms.scan.test_failed', ['error' => __('pms.scan.errors.'.$error)]) : __('pms.scan.test_ok'));
    }
}
