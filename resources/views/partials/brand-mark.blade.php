{{-- Koyu zeminde logo: varsayılan açık tonda; yüklenen logo (rengi bilinmez) beyaz zeminde. $class: yükseklik --}}
<img src="{{ \App\Support\Branding::logoOnDark() }}" alt="" data-brand-mark @class([$class, 'w-auto object-contain', 'bg-white rounded p-px' => \App\Support\Branding::stored('logo')])>
