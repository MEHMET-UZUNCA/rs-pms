{{-- Fidelio aktarımı sekmeleri: aktarım · bağlantı · veri farkı --}}
<nav class="flex gap-1 border-b border-line max-w-6xl text-[13px]" data-fidelio-tabs>
    @foreach (['sync' => route('setup.fidelio-sync'), 'connection' => route('setup.fidelio-sync.connection'), 'gaps' => route('setup.fidelio-sync.gaps')] as $tab => $url)
        <a href="{{ $url }}" @class(['px-3 py-1.5 -mb-px border-b-2', 'border-brand-600 font-semibold' => $active === $tab, 'border-transparent text-muted' => $active !== $tab])
           @if ($active === $tab) aria-current="page" @endif>{{ __('pms.fidelio_gaps.tabs.'.$tab) }}</a>
    @endforeach
</nav>
