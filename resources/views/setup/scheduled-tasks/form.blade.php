@extends('layouts.app')
@section('title', __('pms.tasks.title'))
@section('content')
@php
    $v = fn (string $f, $d = null) => old($f, $task->{$f} ?? $d);
    $days = old('weekdays', json_decode((string) ($task->weekdays ?? ''), true) ?: []);
@endphp
<form method="POST" action="{{ $task->id ? route('setup.tasks.update', $task->id) : route('setup.tasks.store') }}" class="win flex-1" data-task-form>
    @csrf @if ($task->id) @method('PUT') @endif
    <div class="win-title"><span>{{ __('pms.tasks.title') }} — {{ $task->id ? $task->name : __('pms.common.new') }}</span></div>
    @if ($errors->any())<div class="flash flash-error m-3 mb-0" role="alert">@foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
    <div class="flex-1 min-h-0 overflow-auto p-3 grid gap-3 xl:grid-cols-2 content-start max-w-6xl">
        <section class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start">
            <b class="col-span-2 text-[13px]">{{ __('pms.tasks.section_report') }}</b>
            <div class="col-span-2"><label class="field-label" for="name">{{ __('pms.tasks.name') }} *</label><input id="name" name="name" value="{{ $v('name') }}" maxlength="100" class="input" required autofocus></div>
            <div class="col-span-2"><label class="field-label" for="report">{{ __('pms.tasks.report') }}</label>
                <select id="report" name="report" class="input">@foreach ($reports as $k)<option value="{{ $k }}" @selected($v('report') === $k)>{{ \App\Domain\Reports\ReportCatalog::label($k) }}</option>@endforeach</select></div>
            <div><label class="field-label" for="date_mode">{{ __('pms.tasks.date_mode') }}</label>
                <select id="date_mode" name="date_mode" class="input">@foreach (\App\Domain\Reports\ScheduledTaskService::DATE_MODES as $m)<option value="{{ $m }}" @selected($v('date_mode') === $m)>{{ __('pms.tasks.date_modes.'.$m) }}</option>@endforeach</select></div>
            <div><label class="field-label" for="range_days">{{ __('pms.tasks.range_days') }}</label><input id="range_days" name="range_days" value="{{ $v('range_days') }}" inputmode="numeric" class="input" placeholder="14"></div>
            <div><label class="field-label" for="format">{{ __('pms.tasks.format') }}</label>
                <select id="format" name="format" class="input">@foreach (\App\Domain\Reports\ScheduledTaskService::FORMATS as $f)<option value="{{ $f }}" @selected($v('format') === $f)>{{ __('pms.tasks.formats.'.$f) }}</option>@endforeach</select></div>
            <div><label class="field-label" for="file_name">{{ __('pms.tasks.file_name') }}</label><input id="file_name" name="file_name" value="{{ $v('file_name') }}" maxlength="150" class="input" placeholder="c4401-freerooms-{date}"></div>
            <p class="col-span-2 text-[12px] text-muted">{{ __('pms.tasks.report_hint') }}</p>
        </section>

        <section class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start">
            <b class="col-span-2 text-[13px]">{{ __('pms.tasks.section_destination') }}</b>
            <div class="col-span-2 flex gap-4">@foreach (\App\Domain\Reports\ScheduledTaskService::DESTINATIONS as $d)
                <label class="flex items-center gap-1.5"><input type="radio" name="destination" value="{{ $d }}" @checked($v('destination') === $d)> {{ __('pms.tasks.destinations.'.$d) }}</label>@endforeach</div>
            <div class="col-span-2"><label class="field-label" for="recipients">{{ __('pms.tasks.recipients') }}</label><input id="recipients" name="recipients" value="{{ $v('recipients') }}" maxlength="1000" class="input" placeholder="v8report@rockshotel.com, gm@rockshotel.com"></div>
            <div class="col-span-2"><label class="field-label" for="subject">{{ __('pms.tasks.subject') }}</label><input id="subject" name="subject" value="{{ $v('subject') }}" maxlength="200" class="input" placeholder="{{ __('pms.tasks.subject_hint') }}"></div>
            <div class="col-span-2"><label class="field-label" for="body">{{ __('pms.tasks.body') }}</label><textarea id="body" name="body" rows="3" class="input !h-auto py-1" maxlength="5000">{{ $v('body') }}</textarea></div>
        </section>

        <section class="win !min-h-fit p-3 grid grid-cols-2 gap-x-3 gap-y-2 content-start">
            <b class="col-span-2 text-[13px]">{{ __('pms.tasks.section_schedule') }}</b>
            <div><label class="field-label" for="rhythm">{{ __('pms.tasks.rhythm') }}</label>
                <select id="rhythm" name="rhythm" class="input">@foreach (\App\Domain\Reports\ScheduledTaskService::RHYTHMS as $r)<option value="{{ $r }}" @selected($v('rhythm') === $r)>{{ __('pms.tasks.rhythms.'.$r) }}</option>@endforeach</select></div>
            <div><label class="field-label" for="run_time">{{ __('pms.tasks.time') }}</label><input id="run_time" name="run_time" type="time" value="{{ $v('run_time') }}" class="input"></div>
            <div class="col-span-2"><span class="field-label">{{ __('pms.tasks.weekdays') }}</span>
                <div class="flex flex-wrap gap-3">@foreach (range(1, 7) as $d)<label class="flex items-center gap-1"><input type="checkbox" name="weekdays[]" value="{{ $d }}" @checked(in_array($d, array_map('intval', $days), true))> {{ __('pms.tasks.days.'.$d) }}</label>@endforeach</div></div>
            <div><label class="field-label" for="month_day">{{ __('pms.tasks.month_day') }}</label><input id="month_day" name="month_day" value="{{ $v('month_day') }}" inputmode="numeric" class="input" placeholder="1"></div>
            <label class="flex items-center gap-2 self-end"><input type="checkbox" name="is_active" value="1" @checked($v('is_active', true))> {{ __('pms.common.active') }}</label>
            <p class="col-span-2 text-[12px] text-muted">{{ __('pms.tasks.schedule_hint') }}</p>
        </section>
    </div>
    <div class="flex gap-2 px-3 py-2 border-t border-line">
        <button class="btn btn-primary" data-hotkey="f10">{{ __('pms.common.save') }} <span class="kbd !text-brand-100 !bg-transparent !border-brand-200">F10</span></button>
        <a href="{{ route('setup.tasks.index', $task->id ? ['selected' => $task->id] : []) }}" class="btn" data-hotkey="escape">{{ __('pms.common.cancel') }}</a>
    </div>
</form>
@endsection
