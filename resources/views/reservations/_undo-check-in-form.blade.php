{{-- Girişi geri al penceresinin içeriği (NavigatorController::undoCheckInForm) --}}
<div class="flex flex-col gap-2">
    <p class="font-semibold">{{ $r->profile?->display_name }} · {{ $r->confirmation_number }}@if ($r->room) · {{ $r->room->number }}@endif</p>
    @if ($blocker)
        <p class="flash flash-error" role="alert" data-blocks-submit>{{ $blocker }}</p>
    @else
        <p>{{ __('pms.res.undo_question') }}</p>
        @if (($earlyFee ?? 0) > 0)<p class="flash flash-warn" role="alert" data-early-fee>{{ __('pms.elf.undo_check_in_warning', ['amount' => number_format($earlyFee, 2, ',', '.')]) }}</p>@endif
        @if ($choices)
            <fieldset class="border border-line rounded p-2 grid gap-1.5">
                <legend class="px-1 font-semibold">{{ __('pms.res.undo_room_status') }}</legend>
                @foreach (array_keys($choices['options']) as $status)
                    <label class="flex items-center gap-2"><input type="radio" name="room_status" value="{{ $status }}" required @checked($status === $choices['default']) @if ($status === $choices['default']) data-autofocus @endif> {{ __('pms.ooo.hk.'.$status) }}
                        @if ($status === $choices['current'])<span class="text-[12px] text-muted">({{ __('pms.res.undo_room_current') }})</span>@endif</label>
                @endforeach
            </fieldset>
            <p class="text-[12px] text-muted">{{ __('pms.res.undo_room_hint') }}</p>
        @elseif ($r->room_id)
            <p class="text-[12px] text-muted">{{ __('pms.res.undo_room_shared') }}</p>
        @endif
    @endif
</div>
