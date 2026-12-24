{{-- Misafir: var olan profil aranır ya da yeni misafir girilir (app.js data-profile-search). $profileId: ön seçili profil, $countries --}}
@php $preGuest = ($pre = old('profile_id', $profileId)) ? \App\Domain\Profiles\Models\Profile::query()->where('property_id', app(\App\Domain\Core\Models\Property::class)->id)->find($pre) : null; @endphp
<input type="hidden" name="profile_id" value="{{ $preGuest?->id }}" data-profile-id>
<div class="relative">
    <label class="field-label" for="profile_search">{{ __('pms.card.search_profile') }}</label>
    <input id="profile_search" class="input" autocomplete="off" data-profile-search="{{ route('reservations.profiles') }}" data-blacklisted="{{ __('pms.prof.statuses.blacklisted') }}" value="{{ $preGuest?->display_name }}" autofocus>
    <div class="absolute z-20 left-0 right-0 bg-panel border border-line rounded shadow-lg hidden max-h-60 overflow-auto" data-profile-results></div>
</div>
<div @class(['text-[12px] font-semibold text-brand-700', 'hidden' => ! $preGuest, '!text-danger' => $preGuest?->status === 'blacklisted']) data-profile-chosen>{{ $preGuest?->display_name }}</div>
<div @class(['text-[12px] text-muted', 'hidden' => $preGuest]) data-new-guest-label>{{ __('pms.card.new_guest') }}</div>
<div @class(['grid grid-cols-2 gap-2', 'hidden' => $preGuest]) data-new-guest>
    <div><label class="field-label" for="last_name">{{ __('pms.card.last_name') }} *</label><input id="last_name" name="last_name" value="{{ old('last_name') }}" class="input @error('last_name') input-error @enderror"></div>
    <div><label class="field-label" for="first_name">{{ __('pms.card.first_name') }}</label><input id="first_name" name="first_name" value="{{ old('first_name') }}" class="input"></div>
    <div><label class="field-label" for="nationality_code">{{ __('pms.card.nationality') }}</label>
        <select id="nationality_code" name="nationality_code" class="input"><option value="">—</option>
            @foreach ($countries as $c)<option value="{{ $c->code }}" @selected(old('nationality_code') === $c->code)>{{ $c->code }} {{ app()->getLocale() === 'tr' ? $c->name_tr : $c->name_en }}</option>@endforeach
        </select></div>
    <div><label class="field-label" for="phone">{{ __('pms.card.phone') }}</label><input id="phone" name="phone" value="{{ old('phone') }}" class="input"></div>
    <div class="col-span-2"><label class="field-label" for="email">{{ __('pms.card.email') }}</label><input id="email" name="email" type="email" value="{{ old('email') }}" class="input"></div>
</div>
