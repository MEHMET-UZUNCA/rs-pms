@extends('layouts.app')
@section('title', __('pms.scan.settings_title'))
@section('content')
{{-- Ayarlar → Tarama klasörü (docs/23): sunucuda bağlı (mount) klasör; SMB kimlik bilgisi uygulamada tutulmaz --}}
@php $error = $health['ok'] === false && $settings['enabled'] ? ($health['error'] ?? 'missing') : null; @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.scan.settings_title') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-4 max-w-4xl">
            @if ($errors->any())<div class="flash flash-error" role="alert">@foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
            @if ($error)
                <div class="flash flash-error font-semibold" role="alert" data-scan-path-error="{{ $error }}">{{ __('pms.scan.path_error') }} — {{ __('pms.scan.errors.'.$error) }}</div>
            @elseif ($health['ok'] === true && $settings['enabled'])
                <div class="text-[13px] text-ok" data-scan-path-ok>{{ __('pms.scan.path_ok') }}</div>
            @endif
            <form method="POST" action="{{ route('setup.scan-inbox.update') }}" class="win !min-h-fit p-3 flex flex-col gap-3" data-scan-settings>
                @csrf
                <div><label class="field-label" for="inbox_path">{{ __('pms.scan.inbox_path') }}</label>
                    <div class="flex gap-2"><input id="inbox_path" name="inbox_path" value="{{ old('inbox_path', $settings['inbox_path']) }}" maxlength="500" class="input font-mono flex-1" placeholder="/mnt/scan-inbox">
                        <button class="btn" formaction="{{ route('setup.scan-inbox.test') }}" data-scan-test>{{ __('pms.scan.test') }}</button></div>
                    <p class="text-[12px] text-muted mt-1">{{ __('pms.scan.inbox_path_hint') }}</p></div>
                <label class="flex items-center gap-2"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings['enabled']))> {{ __('pms.scan.enabled') }}</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="auto_link" value="1" @checked(old('auto_link', $settings['auto_link'])) data-scan-auto-link> {{ __('pms.scan.auto_link', ['score' => \App\Domain\Core\Services\Scan\ScanInboxSettings::AUTO_LINK_SCORE]) }}</label>
                <div><button class="btn btn-primary">{{ __('pms.common.save') }}</button></div>
            </form>
            <section class="win !min-h-fit p-3 text-[13px]" data-scan-tools>
                <b>{{ __('pms.scan.tools') }}</b>
                <ul class="mt-1">
                    @foreach ($tools as $tool => $ok)
                        <li><span @class(['font-semibold', 'text-ok' => $ok, 'text-danger' => ! $ok])>{{ $ok ? '✓' : '✗' }}</span> <code>{{ $tool }}</code></li>
                    @endforeach
                </ul>
                @if ($ocrLang !== null)
                    <p @class(['mt-1', 'text-ok' => $ocrLang !== 'eng', 'text-danger font-semibold' => $ocrLang === 'eng']) data-scan-ocr-lang="{{ $ocrLang }}">
                        {{ $ocrLang === 'eng' ? __('pms.scan.mrz_lang_missing') : __('pms.scan.mrz_lang_ok', ['lang' => $ocrLang]) }}</p>
                @endif
                <p class="text-muted mt-1">{{ __('pms.scan.tools_hint') }}</p>
                @if ($health['checked_at'])<p class="text-muted">{{ __('pms.scan.last_check', ['at' => \Illuminate\Support\Carbon::parse($health['checked_at'])->format('d.m.Y H:i:s')]) }}</p>@endif
            </section>
        </div>
    </div>
</div>
@endsection
