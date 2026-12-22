<?php

namespace App\Http\Controllers\Setup;

use App\Domain\Core\Models\Property;
use App\Http\Controllers\Controller;
use App\Support\Branding;
use App\Support\LoginAppearance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Ayarlar → Logo ve giriş ekranı: logo ve giriş fotoğrafı (yükle / varsayılana dön), karartma, karşılama başlığı ve metni. */
class LoginScreenController extends Controller
{
    public function edit(): View
    {
        return view('setup.login-screen', ['a' => LoginAppearance::get(app(Property::class)->id), 'files' => LoginAppearance::files()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $p = app(Property::class)->id;
        $data = $request->validate([
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192', 'dimensions:min_width=800,min_height=450'],
            'logo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=100,min_height=100'],
            'overlay' => ['required', 'integer', 'between:0,85'],
            'title' => ['nullable', 'string', 'max:80'], 'subtitle' => ['nullable', 'string', 'max:200'],
        ], [], ['image' => __('pms.loginscreen.image'), 'logo' => __('pms.loginscreen.logo'), 'overlay' => __('pms.loginscreen.overlay')]);
        $before = LoginAppearance::files();
        foreach (['logo' => 'logo', 'image' => 'background'] as $field => $kind) {
            if ($request->hasFile($field)) {
                if (! Branding::store($kind, $request->file($field))) {
                    throw ValidationException::withMessages([$field => __('pms.loginscreen.err_image')]);
                }
            } elseif ($request->boolean('remove_'.$field)) {
                Branding::reset($kind);
            }
        }
        LoginAppearance::save($p, ['overlay' => (int) $data['overlay'], 'title' => $data['title'] ?? null, 'subtitle' => $data['subtitle'] ?? null], $request->user()->id, $before);

        return back()->with('status', __('pms.loginscreen.saved'));
    }

    /** Giriş fotoğrafı ve logo oturum gerektirmez; tarayıcı bir gün önbellekte tutar, sürüm parametresi değişince yenilenir. */
    public function image(): Response
    {
        return Branding::response('background');
    }

    public function logo(): Response
    {
        return Branding::response('logo');
    }
}
