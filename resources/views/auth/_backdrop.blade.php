{{-- Oturum açma ekranlarının zemini: tam ekran fotoğraf, okunurluk için koyu geçişli örtü. $overlay: karartma yüzdesi (Ayarlar → Logo ve giriş ekranı).
     Fotoğraf ekrandan küçükse büyütme bulanıklığı pürüzlü görünmesin diye geniş ekranda hafifçe yumuşatılır. --}}
@php $o = max(0, min(85, (int) $overlay)) / 100; @endphp
<style>
    .login-bg { background: #0b1424; }
    .login-photo { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
    .login-shade { position: absolute; inset: 0; background: radial-gradient(ellipse 60rem 40rem at 50% 50%, rgba(8, 14, 28, {{ min(.95, $o + .25) }}) 0%, rgba(8, 14, 28, {{ $o }}) 70%), linear-gradient(180deg, rgba(8, 14, 28, .45) 0%, transparent 30%, transparent 65%, rgba(8, 14, 28, .6) 100%); }
    @media (min-width: 1100px) { .login-photo[data-soft] { filter: blur(1.5px); transform: scale(1.01); } }
    .login-card { background: rgba(255, 255, 255, .97); }
</style>
<img src="{{ \App\Support\Branding::background() }}" alt="" class="login-photo" data-login-background @if (! \App\Support\Branding::stored('background')) data-soft @endif>
<div class="login-shade"></div>
