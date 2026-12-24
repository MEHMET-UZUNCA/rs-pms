<?php

namespace Tests\Feature\Http;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\Domain\ReservationFixtureTestCase;

/** QA bh: oturum süresi dolunca kullanıcı nedenini görür, aynı sayfaya döner; yerinde yeniden giriş (tarayıcı kısmı tests/e2e/flows/11). */
class SessionExpiryTest extends ReservationFixtureTestCase
{
    public function test_state_and_in_place_login(): void
    {
        $user = $this->user();
        $this->getJson('/session')->assertOk()->assertJson(['user' => null])->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/login', ['login' => $user->username, 'password' => 'yanlis'])->assertStatus(422)->assertJsonValidationErrors('login');
        $this->postJson('/login', ['login' => $user->username, 'password' => 'Gizli-sifre1'])->assertOk()->assertExactJson(['user' => $user->id]);
        $this->assertSame($user->id, $this->getJson('/session')->assertOk()->json('user'));
        $this->get('/')->assertOk()->assertSee('data-session-guard', false)->assertSee('data-minutes="'.config('session.lifetime').'"', false);
    }

    public function test_expired_session_says_so_and_returns_to_the_card(): void
    {
        $r = $this->book('2026-12-10', '2026-12-12');
        $user = $this->user();
        $card = url("/reservations/{$r->id}");
        $this->get('/login')->assertOk()->assertDontSee('data-session-notice', false);
        $this->get('/')->assertRedirect('/login')->assertSessionMissing('session_notice');   // dışarıdan ilk açılış: ileti yok

        $this->put($card, ['guest_comments' => 'gizli not'], ['referer' => $card])->assertRedirect('/login')
            ->assertSessionHas('session_notice', __('pms.session.ended_unsaved'))->assertSessionMissing('_old_input');
        $this->get('/login')->assertSee('data-session-notice', false);
        $this->post('/login', ['login' => $user->username, 'password' => 'Gizli-sifre1'])->assertRedirect($card);
        Auth::logout();
        $this->flushSession();
        $this->get('/reservations', ['referer' => $card])->assertRedirect('/login')->assertSessionHas('session_notice', __('pms.session.ended'));
    }

    public function test_stale_form_token_is_explained(): void
    {
        $r = $this->book('2026-12-10', '2026-12-12');
        $card = url("/reservations/{$r->id}");
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->put($card, ['_token' => 'eski'], ['referer' => $card])->assertRedirect('/login')->assertSessionHas('session_notice', __('pms.session.ended_unsaved'));
        $this->post('/login', ['_token' => 'eski'])->assertRedirect('/login')->assertSessionHas('session_notice', __('pms.session.ended'));
        $this->actingAs($this->user())->put($card, ['_token' => 'eski'], ['referer' => $card])->assertRedirect($card)->assertSessionHas('error', __('pms.session.stale_form'));
    }
}
