{{-- Oturum bekçisi (QA bh, resources/js/session.js): süre uyarısı, uzatma ve form kapanmadan yerinde yeniden giriş. Şifre hiçbir yerde saklanmaz. --}}
<dialog class="session-guard win" aria-labelledby="session-guard-title" data-session-guard data-user="{{ $user->id }}" data-login="{{ $user->username ?? $user->email }}"
    data-minutes="{{ (int) config('session.lifetime') }}" data-url="{{ route('session.state') }}" data-home="{{ route('home') }}" data-title="{{ __('pms.app') }}"
    data-connection="{{ __('pms.common.connection_error') }}" data-retry="{{ __('pms.session.retry') }}">
    <div class="win-title"><span id="session-guard-title">{{ __('pms.session.title') }}</span></div>
    <div class="p-4 flex flex-col gap-3 text-[13.5px]">
        <div data-session-pane="warn" class="flex flex-col gap-3" hidden>
            <p>{{ __('pms.session.warn') }} <b class="tabular-nums" data-session-left></b> {{ __('pms.session.seconds') }}</p>
            <button type="button" class="btn btn-primary self-end" data-session-extend>{{ __('pms.session.extend') }}</button>
        </div>
        <div data-session-pane="login" class="flex flex-col gap-3" hidden>
            <p>{{ __('pms.session.expired') }}</p>
            <form method="POST" action="{{ route('login') }}" class="flex flex-col gap-2">
                <div>{{ __('pms.login.username') }}: <b>{{ $user->username ?? $user->email }}</b></div>
                <label><span class="field-label">{{ __('pms.login.password') }}</span><input type="password" name="password" class="input w-full" autocomplete="current-password" required></label>
                <div class="flex items-center gap-2"><a href="{{ route('login') }}" class="text-brand-600 hover:underline">{{ __('pms.session.other_user') }}</a>
                    <button class="btn btn-primary ml-auto">{{ __('pms.session.resume') }}</button></div>
            </form>
        </div>
        <div data-session-pane="other" class="flex flex-col gap-3" hidden>
            <p>{{ __('pms.session.other') }}</p>
            <button type="button" class="btn btn-primary self-end" data-session-reload>{{ __('pms.session.home') }}</button>
        </div>
        <p class="text-danger" role="alert" data-session-message></p>
    </div>
</dialog>
