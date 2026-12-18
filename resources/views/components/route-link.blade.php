{{-- Düşük q: bağlantı yalnız hedef ekranın izni varsa (RouteAccess, pms:route-permissions); yoksa bağlantı görünümü olmadan düz metin.
     Kullanım: <x-route-link :href="route('reservations.edit', $id)" class="…">metin</x-route-link> --}}
@props(['href'])
@if (\App\Support\RouteAccess::allowsUrl($href))
<a href="{{ $href }}" {{ $attributes }}>{{ $slot }}</a>
@else
<span {{ $attributes->except(['data-hotkey', 'target', 'rel', 'class'])->merge(['class' => \App\Support\RouteAccess::plainClass((string) $attributes->get('class')), 'data-no-access' => true]) }}>{{ $slot }}</span>
@endif
