@extends('layouts.app')
@section('title', __('pms.fidelio_gaps.title'))
@section('content')
{{-- Ayarlar → Fidelio aktarımı → Veri farkı (docs/06 §6.8): yazılmayan kolonlar ve değer kayıpları, alan açma kararı --}}
@php
    $fmt = fn ($n) => number_format((int) $n, 0, ',', '.');
    $at = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t)->format('d.m.Y H:i') : '—';
    $q = fn (array $add) => route('setup.fidelio-sync.gaps', array_filter(array_merge(['kind' => $kind, 'show' => $show], $add)));
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.common.setup_title') }} — {{ __('pms.fidelio_sync.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.fidelio_gaps.subtitle') }}</span></div>
    <div class="flex flex-1 min-h-0">
        <aside class="w-52 shrink-0 border-r border-line p-2 overflow-auto max-lg:hidden">@include('setup._tree')</aside>
        <div class="flex-1 min-w-0 overflow-auto p-4 flex flex-col gap-3">
            @include('setup._fidelio-tabs', ['active' => 'gaps'])
            <p class="text-[12px] text-muted max-w-6xl">{{ __('pms.fidelio_gaps.hint') }}</p>
            {{-- Üstte: Fidelio'da dolu, RS PMS'te kullanılmıyor (kolon başına kayıt sayısı; kişisel olabilecek kolonda örnek yok) --}}
            <section class="max-w-6xl border border-line rounded" data-gap-unused="{{ $unused->count() }}">
                <h2 class="px-3 py-1.5 font-semibold text-[13px] border-b border-line bg-surface">{{ __('pms.fidelio_gaps.unused_title') }}</h2>
                <p class="px-3 py-1 text-[12px] text-muted">{{ __('pms.fidelio_gaps.unused_hint') }}</p>
                @if ($unused->isEmpty())
                    <p class="px-3 pb-2 text-[12px] text-muted" data-gap-unused-none>{{ __('pms.fidelio_gaps.unused_none') }}</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="grid-table w-full text-[12px]">
                            <thead><tr><th>{{ __('pms.fidelio_gaps.column') }}</th><th class="text-right">{{ __('pms.fidelio_gaps.rows') }}</th>
                                <th class="text-right">{{ __('pms.fidelio_gaps.fill') }}</th><th>{{ __('pms.fidelio_gaps.examples') }}</th></tr></thead>
                            <tbody>
                            @foreach ($unused as $u)
                                <tr data-gap-unused-column="{{ $u->view_name }}.{{ $u->column_name }}">
                                    <td><span class="text-muted">{{ __('pms.fidelio_sync.entities.'.$u->entity) }} ·</span> <span class="font-mono">{{ $u->column_name }}</span></td>
                                    <td class="text-right">{{ $fmt($u->non_empty) }}</td>
                                    <td class="text-right">{{ $u->fill !== null ? number_format($u->fill, 1, ',', '.').' %' : '—' }}</td>
                                    <td class="max-w-[22rem]">@if ($u->private)<span class="text-muted italic" data-gap-private>{{ __('pms.fidelio_gaps.unused_private') }}</span>@else
                                        @foreach ($u->examples as $e)<div class="truncate font-mono" title="{{ $e }}">{{ $e }}</div>@endforeach @endif</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
            <div class="flex flex-wrap items-center gap-2 text-[13px] max-w-6xl" data-gap-filters>
                <a href="{{ $q(['kind' => null]) }}" @class(['btn !h-7', 'btn-primary' => ! $kind])>{{ __('pms.fidelio_gaps.all_kinds') }}</a>
                @foreach (\App\Domain\Migration\LegacyGapRecorder::KINDS as $k)
                    <a href="{{ $q(['kind' => $k]) }}" @class(['btn !h-7', 'btn-primary' => $kind === $k])>{{ __('pms.fidelio_gaps.kinds.'.$k) }}</a>
                @endforeach
                <span class="text-muted">·</span>
                <a href="{{ $q(['show' => null]) }}" @class(['underline' => $show === null])>{{ __('pms.fidelio_gaps.show_default') }}</a>
                <a href="{{ $q(['show' => 'open']) }}" @class(['underline' => $show === 'open'])>{{ __('pms.fidelio_gaps.show_open') }}</a>
                <a href="{{ $q(['show' => 'all']) }}" @class(['underline' => $show === 'all'])>{{ __('pms.fidelio_gaps.show_all') }}</a>
                <a class="btn !h-7 ml-auto" href="{{ route('setup.fidelio-sync.gaps.export') }}" data-gap-export>{{ __('pms.fidelio_gaps.export') }}</a>
            </div>
            @if ($gaps->isEmpty())
                <p class="text-muted" data-gap-empty>{{ __('pms.fidelio_gaps.empty') }}</p>
            @else
                <div class="overflow-x-auto max-w-6xl">
                    <table class="grid-table w-full text-[12px]" data-gap-table>
                        <thead><tr>
                            <th>{{ __('pms.fidelio_gaps.column') }}</th><th>{{ __('pms.fidelio_gaps.kind') }}</th><th class="text-right">{{ __('pms.fidelio_gaps.rows') }}</th>
                            <th class="text-right">{{ __('pms.fidelio_gaps.fill') }}</th><th class="text-right">{{ __('pms.fidelio_gaps.max_length') }}</th>
                            <th>{{ __('pms.fidelio_gaps.examples') }}</th><th>{{ __('pms.fidelio_gaps.seen') }}</th><th>{{ __('pms.fidelio_gaps.decision') }}</th>
                        </tr></thead>
                        <tbody>
                        @foreach ($gaps as $g)
                            <tr data-gap="{{ $g->view_name }}.{{ $g->column_name }}.{{ $g->kind }}">
                                <td><span class="text-muted">{{ __('pms.fidelio_sync.entities.'.$g->entity) }} ·</span> <span class="font-mono">{{ $g->column_name }}</span></td>
                                <td @class(['text-danger' => str_starts_with($g->kind, 'schema_')])>{{ __('pms.fidelio_gaps.kinds.'.$g->kind) }}</td>
                                <td class="text-right">{{ $fmt($g->non_empty) }}</td>
                                <td class="text-right">{{ $g->fill !== null ? number_format($g->fill, 1, ',', '.').' %' : '—' }}</td>
                                <td class="text-right">{{ $g->max_length ?: '—' }}</td>
                                <td class="max-w-[22rem]">@if ($g->private)<span class="text-muted italic" data-gap-private>{{ __('pms.fidelio_gaps.unused_private') }}</span>@else
                                    @foreach ($g->examples as $e)<div class="truncate font-mono" title="{{ $e }}">{{ $e }}</div>@endforeach @endif</td>
                                <td class="whitespace-nowrap text-muted">{{ $at($g->first_seen_at) }}<br>{{ $at($g->last_seen_at) }}</td>
                                <td>
                                    <form method="POST" action="{{ route('setup.fidelio-sync.gaps.decide', $g->id) }}" class="flex items-center gap-1" data-gap-decide>
                                        @csrf
                                        <select name="decision" class="input !h-7 !w-36" aria-label="{{ __('pms.fidelio_gaps.decision') }}" onchange="this.form.submit()">
                                            <option value="">{{ __('pms.fidelio_gaps.decisions.none') }}</option>
                                            @foreach (\App\Http\Controllers\Setup\LegacyGapController::DECISIONS as $dec)
                                                <option value="{{ $dec }}" @selected($g->decision === $dec)>{{ __('pms.fidelio_gaps.decisions.'.$dec) }}</option>
                                            @endforeach
                                        </select>
                                        <noscript><button class="btn !h-7">{{ __('pms.common.save') }}</button></noscript>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            {{-- Kimliği / günü boş satırlar ("bos:" anahtarı, ham kayıtta içeriğiyle): satırın bütün kolonları "Fidelio kaydı" ekranında --}}
            <section class="max-w-6xl border border-line rounded" id="gap-orphans" data-gap-orphans="{{ count($orphans) }}">
                <h2 class="px-3 py-1.5 font-semibold text-[13px] border-b border-line bg-surface">{{ __('pms.fidelio_gaps.orphans_title') }}</h2>
                <p class="px-3 py-1 text-[12px] text-muted">{{ __('pms.fidelio_gaps.orphans_hint') }}</p>
                @if (! $orphans)
                    <p class="px-3 pb-2 text-[12px] text-muted" data-gap-orphans-none>{{ __('pms.fidelio_gaps.orphans_none') }}</p>
                @else
                    <table class="grid-table w-full text-[12px]">
                        <thead><tr><th>{{ __('pms.fidelio_gaps.orphan_part') }}</th><th>{{ __('pms.fidelio_gaps.orphan_key') }}</th><th>{{ __('pms.fidelio_gaps.orphan_read') }}</th><th></th></tr></thead>
                        <tbody>
                        @foreach ($orphans as $o)
                            <tr data-gap-orphan="{{ $o->entity }}:{{ $o->legacy_id }}">
                                <td>{{ __('pms.legacy_record.entities.'.$o->entity) }}</td>
                                <td class="font-mono">{{ $o->legacy_id }}</td>
                                <td class="text-muted">{{ $at($o->read_at) }}</td>
                                <td><a class="text-brand-700 hover:underline" href="{{ route('setup.fidelio-sync.gaps.orphan', [$o->entity, $o->legacy_id]) }}" data-gap-orphan-open>{{ __('pms.fidelio_gaps.orphan_open') }}</a></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </section>
        </div>
    </div>
</div>
@endsection
