{{-- B4: oda oda minibar girişi — telefon ve masaüstü için tek, büyük dokunma alanlı sayfa. Kurallar MinibarService'te. --}}
@php
    $m = fn ($x) => number_format((float) $x, 2, ',', '.');
    $back = $mobile ? route('housekeeping.mobile') : route('housekeeping.index');
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#14284b">
    <title>{{ __('pms.minibar.title') }}@if ($room) {{ $room->number }}@endif — {{ $currentProperty->name }}</title>
    @include('partials.favicon')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full bg-surface text-[15px]">
<header class="sticky top-0 z-10 bg-brand-900 text-white">
    <div class="flex items-center gap-3 px-4 h-12">
        <a href="{{ $back }}" class="text-[13px] text-brand-100 underline" data-hotkey="escape">{{ __('pms.minibar.back') }}</a>
        <b class="text-[16px]">{{ __('pms.minibar.title') }}</b>
        <span class="text-brand-100 text-[13px]">{{ $businessDate->format('d.m.Y') }}</span>
    </div>
</header>
<main class="p-3 flex flex-col gap-3 max-w-xl mx-auto" data-minibar>
    @if (session('status'))<p class="rounded bg-ok/10 text-ok px-3 py-2" role="status">{{ session('status') }}</p>@endif
    @if (session('error'))<p class="rounded bg-danger/10 text-danger px-3 py-2" role="alert">{{ session('error') }}</p>@endif
    @if ($errors->any())<p class="rounded bg-danger/10 text-danger px-3 py-2" role="alert">{{ $errors->first() }}</p>@endif

    <form method="GET" class="flex gap-2 items-center">
        @if ($mobile)<input type="hidden" name="from" value="mobile">@endif
        <label for="mb-room" class="text-muted text-[13px]">{{ __('pms.minibar.room') }}</label>
        <input id="mb-room" name="room" value="{{ $room?->number ?? request('room') }}" inputmode="numeric" class="input h-11 w-28 text-[16px]" required autofocus>
        <button class="btn h-11">{{ __('pms.minibar.open') }}</button>
    </form>

    @if (request()->filled('room') && ! $room)
        <p class="rounded bg-danger/10 text-danger px-3 py-2" role="alert">{{ __('pms.minibar.err_room') }}</p>
    @elseif ($room)
        <section class="rounded-lg border border-line bg-white p-3 flex flex-col gap-1" data-minibar-target="{{ $target['mode'] }}">
            <b class="text-[17px]">{{ __('pms.minibar.room') }} {{ $room->number }}</b>
            @if ($target['mode'] === 'in_house')
                <span>{{ $target['reservation']->profile?->display_name }}</span>
            @elseif ($target['mode'] === 'late')
                <span>{{ $target['reservation']->profile?->display_name }}</span>
                <span class="rounded bg-amber-100 text-amber-800 px-2 py-1 text-[13px]" data-minibar-late>{{ __('pms.minibar.late_hint') }}</span>
            @else
                <span class="text-danger">{{ __('pms.minibar.err_vacant', ['room' => $room->number]) }}</span>
            @endif
        </section>

        @if ($target['mode'] !== 'none')
            @if ($articles->isEmpty())
                <p class="text-muted">{{ __('pms.minibar.no_articles') }}</p>
            @else
                <form method="POST" action="{{ route('housekeeping.minibar.store') }}" class="flex flex-col gap-2">
                    @csrf
                    <input type="hidden" name="room_id" value="{{ $room->id }}"><input type="hidden" name="token" value="{{ $token }}">
                    @if ($mobile)<input type="hidden" name="from" value="mobile">@endif
                    @if ($duplicates)
                        <div class="rounded border border-amber-400 bg-amber-50 px-3 py-2 flex flex-col gap-1" data-minibar-pbx>
                            <b>{{ __('pms.minibar.pbx_title') }}</b>
                            @foreach ($duplicates as $d)<span class="text-[14px]">{{ $d['code'] }} {{ $d['name'] }} · {{ __('pms.minibar.pbx_line', ['count' => $d['count'], 'amount' => $m($d['amount'])]) }}</span>@endforeach
                            <label class="flex items-center gap-2 mt-1"><input type="checkbox" name="confirm_pbx" value="1" class="w-5 h-5"> {{ __('pms.minibar.pbx_confirm') }}</label>
                        </div>
                    @endif
                    @foreach ($articles as $a)
                        <label class="flex items-center gap-3 rounded border border-line bg-white px-3 py-2" data-minibar-article="{{ $a->code }}">
                            <span class="flex-1">{{ $a->name }} <span class="text-muted text-[13px]">{{ $a->code }} · {{ $m($a->price) }}</span></span>
                            <input type="number" name="qty[{{ $a->id }}]" value="{{ old('qty.'.$a->id) }}" min="0" max="99" inputmode="numeric" class="input h-11 w-20 text-right text-[16px]" aria-label="{{ $a->name }}">
                        </label>
                    @endforeach
                    <button class="btn btn-primary h-12 justify-center text-[16px]" data-hotkey="f10">{{ __('pms.minibar.save') }}</button>
                </form>
            @endif
        @endif
    @endif
</main>
</body>
</html>
