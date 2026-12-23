{{-- Odasız gelişin giriş penceresi (NavigatorController::checkInRooms): boş odalardan biri seçilir, atama ve giriş birlikte yapılır. --}}
<p class="text-[13px] mb-2"><b>{{ $r->profile?->display_name }}</b> · {{ $r->roomType?->code }} · {{ $r->arrival_date?->format('d.m.Y') }} – {{ $r->departure_date?->format('d.m.Y') }}</p>
@if ($rooms->where('fo_status', '!=', 'occupied')->isEmpty())
    <p class="text-danger" data-blocks-submit>{{ __('pms.res.check_in_room_none') }}</p>
@else
    <div class="flex flex-wrap gap-1.5" role="radiogroup" aria-label="{{ __('pms.res.check_in_room_title') }}" data-check-in-rooms>
        @foreach ($rooms as $m)
            @if ($m->fo_status === 'occupied')
                {{-- HATA-158: bugün çıkacak misafir hâlâ içeride: seçilemez --}}
                <label class="btn !h-auto py-1 flex-col !items-start opacity-50 cursor-not-allowed" title="{{ __('pms.res.check_in_room_occupied') }}" data-occupied-room="{{ $m->id }}">
                    <span class="font-semibold"><input type="radio" name="room_id" value="{{ $m->id }}" disabled> {{ $m->number }}</span>
                    <span class="text-[11px] text-muted">{{ __('pms.res.check_in_room_occupied') }}</span>
                </label>
                @continue
            @endif
            <label class="btn !h-auto py-1 flex-col !items-start cursor-pointer has-[:checked]:bg-brand-100 has-[:checked]:border-brand-500" title="{{ $m->features }}">
                <span class="font-semibold"><input type="radio" name="room_id" value="{{ $m->id }}" required @if ($loop->first) data-autofocus @endif> {{ $m->number }}</span>
                <span @class(['text-[11px]', 'text-danger' => in_array($m->hk_status, ['dirty', 'pickup'], true), 'text-muted' => ! in_array($m->hk_status, ['dirty', 'pickup'], true)])>{{ __('pms.hk.hk_status.'.$m->hk_status) }}@if ($m->features) · {{ $m->features }}@endif</span>
            </label>
        @endforeach
    </div>
    <p class="text-[12px] text-muted mt-2">{{ __('pms.res.check_in_room_hint') }}</p>
@endif
