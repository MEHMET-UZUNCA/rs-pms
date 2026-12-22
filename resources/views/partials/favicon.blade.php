{{-- Sekme simgesi: yüklenmiş logo, yoksa Rocks simgesi (svg; eski tarayıcıya ico) --}}
@if (\App\Support\Branding::stored('logo'))
    <link rel="icon" type="image/png" href="{{ \App\Support\Branding::icon() }}">
@else
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="48x48">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
@endif
