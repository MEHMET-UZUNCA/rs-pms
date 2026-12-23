@extends('layouts.app')
@section('title', __('pms.merge.title'))
@section('content')
@php
    $d = fn ($x) => $x ? \Illuminate\Support\Carbon::parse($x)->format('d.m.Y') : '';
    $rows = $candidates->keyBy('id');
    foreach ($found as $f) { $rows[$f->id] ??= (object) ['id' => $f->id, 'display_name' => $f->display_name, 'birth_date' => $f->birth_date, 'nationality_code' => $f->nationality_code, 'reasons' => ['search'], 'reservations' => null]; }
    // SORU-48: onay penceresi birleşecek profilden taşınacakları sayar
    $confirm = function (int $dropId, string $drop, string $keep) use ($preview) {
        $items = collect($preview[$dropId] ?? [])->map(fn ($n, $k) => '• '.__('pms.merge.moves.'.$k).': '.$n)->values();

        return __('pms.merge.confirm', ['drop' => $drop.' #'.$dropId, 'keep' => $keep])."\n\n".($items->isEmpty() ? __('pms.merge.moves_none') : __('pms.merge.moves_title')."\n".$items->implode("\n"));
    };
@endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.merge.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ $profile->display_name }} · {{ \App\Domain\Profiles\Services\ProfileService::typeName($profile->type) }}</span></div>
    <div class="flex-1 min-h-0 overflow-auto p-3 flex flex-col gap-3">
        <section class="win !min-h-fit p-3 text-[13px]">
            <b>{{ $profile->display_name }}</b> <span class="text-muted">#{{ $profile->id }} · {{ $d($profile->birth_date) }} · {{ $profile->nationality_code }} · {{ $profile->communications->pluck('value')->implode(' · ') }}</span>
            <p class="text-[12px] text-muted mt-1">{{ __('pms.merge.hint') }}</p>
        </section>
        <form method="GET" class="flex flex-wrap items-end gap-2">
            <label class="flex flex-col"><span class="field-label">{{ __('pms.merge.search') }}</span><input name="q" value="{{ $q }}" class="input w-64" autocomplete="off" autofocus></label>
            <button class="btn" data-hotkey="f3">{{ __('pms.common.search') }} <span class="kbd">F3</span></button>
        </form>
        <section class="win !min-h-fit p-3">
            <b>{{ __('pms.merge.candidates') }}</b>
            <div class="overflow-x-auto"><table class="grid-table mt-1 min-w-[40rem]" data-merge-candidates>
                <thead><tr><th>{{ __('pms.prof.name') }}</th><th>{{ __('pms.prof.birth_date') }}</th><th>{{ __('pms.prof.nationality') }}</th><th>{{ __('pms.merge.match') }}</th>
                    <th class="text-right">{{ __('pms.prof.stays') }}</th><th></th></tr></thead>
                <tbody>
                @forelse ($rows as $c)
                    <tr><td class="font-semibold">{{ $c->display_name }} <span class="text-muted font-normal text-[11px]">#{{ $c->id }}</span></td><td>{{ $d($c->birth_date) }}</td><td>{{ $c->nationality_code }}</td>
                        <td class="text-[12px]">{{ collect($c->reasons)->map(fn ($r) => __('pms.merge.reasons.'.$r))->implode(', ') }}</td><td class="text-right">{{ $c->reservations }}</td>
                        <td class="whitespace-nowrap">
                            @if (array_intersect([(int) $c->id, (int) $profile->id], $blocked))
                                <span class="text-muted" data-merge-ar-blocked>{{ __('pms.merge.err_ar') }}</span>
                            @else
                            <form method="POST" action="{{ route('profiles.merge', $profile) }}" class="inline" data-confirm="{{ $confirm((int) $c->id, $c->display_name, $profile->display_name.' #'.$profile->id) }}">@csrf
                                <input type="hidden" name="other_id" value="{{ $c->id }}"><input type="hidden" name="keep" value="this">
                                <button class="btn !h-7">{{ __('pms.merge.into_this') }}</button></form>
                            <form method="POST" action="{{ route('profiles.merge', $profile) }}" class="inline" data-confirm="{{ $confirm((int) $profile->id, $profile->display_name, $c->display_name.' #'.$c->id) }}">@csrf
                                <input type="hidden" name="other_id" value="{{ $c->id }}"><input type="hidden" name="keep" value="other">
                                <button class="btn !h-7">{{ __('pms.merge.into_other') }}</button></form>
                            @endif
                        </td></tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-4">{{ __('pms.merge.none') }}</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
    </div>
    <div class="flex px-3 py-2 border-t border-line"><a href="{{ route('profiles.index', ['type' => $profile->type, 'selected' => $profile->id]) }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a></div>
</div>
@endsection
