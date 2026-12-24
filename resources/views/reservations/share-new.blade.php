@extends('layouts.app')
@section('title', __('pms.share.new'))
@section('content')
{{-- Suite8 Options → Share with new reservation: misafir, kişi sayısı ve paylaşım türü; kalanı asıl kayıttan kopyalanır --}}
<form method="POST" action="{{ route('reservations.share-new.store', $r) }}" class="win flex-1" data-share-new-form>
    @csrf
    <input type="hidden" name="members" value="{{ old('members', $members) }}">
    <div class="win-title"><span>{{ __('pms.share.new') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ $r->confirmation_number }} · {{ $r->profile?->display_name }}</span></div>
    @if ($dups = session('duplicates'))
        @include('reservations._profile-duplicates')
    @endif
    @if ($errors->any())
        <div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
    @endif
    <div class="flex-1 min-h-0 overflow-auto grid gap-x-6 gap-y-3 p-3 lg:grid-cols-2 content-start">
        <fieldset class="border border-line rounded px-3 pb-3 flex flex-col gap-2">
            <legend class="px-1 text-[12px] text-muted">{{ __('pms.card.guest') }}</legend>
            @include('reservations._guest-picker', ['profileId' => null])
        </fieldset>
        <div class="flex flex-col gap-3">
            <fieldset class="border border-line rounded px-3 pb-3" data-share-new-copied>
                <legend class="px-1 text-[12px] text-muted">{{ __('pms.share.new_copied') }}</legend>
                <dl class="grid grid-cols-2 md:grid-cols-4 gap-2 text-[13px]">
                    <div><dt class="text-muted">{{ __('pms.res.stay') }}</dt><dd class="font-semibold">{{ $from->format('d.m.Y') }} – {{ $to->format('d.m.Y') }}</dd></div>
                    <div><dt class="text-muted">{{ __('pms.res.room') }}</dt><dd class="font-semibold">{{ $r->room?->number ?? __('pms.res.not_assigned') }}</dd></div>
                    <div><dt class="text-muted">{{ __('pms.res.room_type') }}</dt><dd class="font-semibold">{{ $r->roomType?->code }}</dd></div>
                    <div><dt class="text-muted">{{ __('pms.res.rate_code') }}</dt><dd class="font-semibold">{{ $r->rateCode?->code }}</dd></div>
                </dl>
                @if ($copies)
                    {{-- Kılavuz: kaydın kopyası; asıl kayıtta olanlar işaretli gelir, kişiler (çocuk, ek yatak) iki kez sayılmasın diye işaretsiz --}}
                    <div class="flex flex-wrap gap-x-4 gap-y-1 mt-2 text-[13px]" role="group" aria-label="{{ __('pms.share.new_copy') }}">
                        @php($picked = session()->hasOldInput('adults') ? (array) old('copy', []) : \App\Domain\Reservations\Services\ReservationService::SHARE_COPY_DEFAULT)
                        @foreach ($copies as $c)<label class="flex items-center gap-2"><input type="checkbox" name="copy[]" value="{{ $c }}" @checked(in_array($c, $picked, true))> {{ __('pms.share.copy.'.$c) }}</label>@endforeach
                    </div>
                    <p class="text-[12px] text-amber-700 mt-1">{{ __('pms.share.new_copy_hint') }}</p>
                @endif
                @if ($priceBlocked)<p class="text-[12px] text-amber-700 mt-1">{{ __('pms.share.new_price_blocked') }}</p>@endif
                <p class="text-[12px] text-muted mt-2">{{ __('pms.share.new_not_copied') }}</p>
            </fieldset>
            <fieldset class="border border-line rounded px-3 pb-3 flex flex-col gap-2 text-[13px]">
                <legend class="px-1 text-[12px] text-muted">{{ __('pms.share.type') }}</legend>
                <div><label class="field-label" for="adults">{{ __('pms.card.adults') }} *</label>
                    <input id="adults" name="adults" type="number" min="0" max="20" value="{{ old('adults', $adults) }}" class="input !w-20 @error('adults') input-error @enderror" required>
                    <p class="text-[12px] text-muted mt-1">{{ __('pms.share.new_adults_hint', ['n' => $r->adults]) }}</p></div>
                @if ($hasRoles)
                    <p class="text-muted" data-share-new-roles>{{ __('pms.share.new_joins_roles') }}</p>
                @else
                    <div role="radiogroup" aria-label="{{ __('pms.share.new_master_q') }}" title="{{ __('pms.share.role_hint') }}" class="flex flex-col gap-1">
                        <b>{{ __('pms.share.new_master_q') }}</b>
                        <label class="flex items-center gap-2"><input type="radio" name="share_master" value="0" @checked(! old('share_master'))> {{ __('pms.share.new_master_no') }}</label>
                        <label class="flex items-center gap-2"><input type="radio" name="share_master" value="1" @checked(old('share_master'))> {{ __('pms.share.new_master_yes') }}</label>
                    </div>
                @endif
            </fieldset>
        </div>
    </div>
    <div class="flex items-center gap-2 px-3 py-2 border-t border-line">
        <button class="btn btn-primary ml-auto" data-hotkey="f10 ctrl+enter">{{ __('pms.share.new_create') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
        <a href="{{ route('reservations.edit', $r) }}" class="btn" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a>
    </div>
</form>
@endsection
