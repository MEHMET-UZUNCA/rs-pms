{{-- Elle no-show penceresi: navigatörde seçili satır, kartta $reservation. İçerik açılınca yüklenir (NavigatorController::noShowForm). --}}
<div id="no-show-dialog" data-modal hidden class="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4">
    <form method="POST" id="no-show-form" @isset($reservation) action="{{ route('reservations.no-show', $reservation) }}" @endisset class="win w-[36rem] max-w-full" role="dialog" aria-modal="true" aria-labelledby="no-show-title">
        @csrf
        <div class="win-title"><span id="no-show-title">{{ __('pms.nsh.title') }}</span></div>
        <div class="p-3" @isset($reservation) data-remote-url="{{ route('reservations.no-show-form', $reservation) }}" @endisset data-remote="noShowForm" data-remote-grid="res-grid" aria-live="polite"></div>
        <div class="flex gap-2 px-3 py-2 border-t border-line">
            <button class="btn btn-primary ml-auto" data-modal-submit>{{ __('pms.nsh.confirm') }}</button>
            <button type="button" class="btn" data-modal-close data-hotkey="escape">{{ __('pms.common.close') }}</button>
        </div>
    </form>
</div>
