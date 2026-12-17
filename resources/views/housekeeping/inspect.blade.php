@extends('layouts.app')
@section('title', __('pms.insp.title', ['room' => $room->number]))
@section('content')
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.insp.title', ['room' => $room->number]) }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ $room->room_type }} · {{ __('pms.hk.fo_status.'.$room->fo_status) }} · {{ __('pms.hk.hk_status.'.$room->hk_status) }}</span></div>
    <div class="flex-1 min-h-0 overflow-auto p-3 grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] items-start">
        <form method="POST" action="{{ route('housekeeping.inspect.store', ['room' => $room->number]) }}" class="win !min-h-fit p-3 flex flex-col gap-2" data-inspection-form>
            @csrf <input type="hidden" name="back" value="{{ $backKey }}">
            @if ($template)
                <b>{{ $template->code }} · {{ $template->name }}</b>
                <ul class="flex flex-col gap-1.5" data-checklist-steps>
                    @foreach ($template->steps as $s)
                        <li><label class="flex items-center gap-2 text-[15px] min-h-9">
                            <input type="checkbox" name="steps[]" value="{{ $s->id }}" class="w-5 h-5" @checked(in_array((string) $s->id, (array) old('steps', []), true)) data-step-required="{{ $s->is_blocking ? 1 : 0 }}">
                            <span>{{ $s->title }}</span>@if ($s->is_blocking)<span class="text-danger" title="{{ __('pms.insp.required_step') }}">*</span>@endif
                        </label></li>
                    @endforeach
                </ul>
                <p class="text-[12px] text-muted">{{ __('pms.insp.form_hint') }}</p>
            @else
                <p class="text-muted" data-no-checklist>{{ __('pms.insp.no_template') }}</p>
            @endif
            <label class="flex flex-col"><span class="field-label">{{ __('pms.insp.note') }}</span><input name="note" maxlength="500" class="input" value="{{ old('note') }}"></label>
            <button class="btn btn-primary justify-center h-11" data-hotkey="f10">{{ __('pms.insp.submit') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
        </form>
        <section class="win !min-h-fit p-3" data-inspection-history>
            <b>{{ __('pms.insp.history') }}</b>
            <table class="grid-table mt-1 text-[12.5px]"><tbody>
                @forelse ($history as $h)
                    @php $results = (array) json_decode((string) $h->results, true); $failed = array_filter($results, fn ($r) => ! ($r['ok'] ?? false)); @endphp
                    <tr data-inspection="{{ $h->id }}"><td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($h->created_at)->format('d.m H:i') }}</td>
                        <td @class(['font-semibold', 'text-ok' => $h->passed, 'text-danger' => ! $h->passed])>{{ $h->passed ? __('pms.insp.ok') : __('pms.insp.not_ok') }}</td>
                        <td>{{ $h->username }}</td>
                        <td class="text-muted">@if ($failed){{ __('pms.insp.unchecked') }}: {{ implode(', ', array_map(fn ($r) => $r['text'], $failed)) }}@endif @if ($h->note) · {{ $h->note }}@endif</td></tr>
                @empty
                    <tr><td class="text-muted">{{ __('pms.common.no_records') }}</td></tr>
                @endforelse
            </tbody></table>
        </section>
    </div>
    <div class="flex px-3 py-2 border-t border-line"><a href="{{ $back }}" class="btn ml-auto" data-hotkey="escape">{{ __('pms.common.close') }} <span class="kbd">Esc</span></a></div>
</div>
@endsection
