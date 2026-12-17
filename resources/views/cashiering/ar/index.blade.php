@extends('layouts.app')
@section('title', __('pms.ar.title'))
@section('content')
@php $m = fn ($v) => number_format((float) $v, 2, ',', '.'); @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.ar.title') }}</span>
        <span class="font-normal text-brand-100 text-[12px]">{{ __('pms.ar.summary', ['count' => $accounts->count(), 'total' => $m($total), 'overdue' => $m($overdue)]) }}</span></div>
    <form method="GET" class="flex flex-wrap items-end gap-3 px-3 py-2 border-b border-line">
        <label class="flex flex-col"><span class="field-label">{{ __('pms.ar.search') }}</span><input name="q" value="{{ $q }}" class="input w-56" autofocus autocomplete="off"></label>
        <label class="flex flex-col"><span class="field-label">{{ __('pms.ar.type') }}</span>
            <select name="type" class="input w-40"><option value=""></option>@foreach ($types as $t)<option value="{{ $t->id }}" @selected(($filters['type'] ?? '') == $t->id)>{{ $t->code }} {{ $t->name }}</option>@endforeach</select></label>
        <label class="flex items-center gap-1.5 text-[13px]"><input type="checkbox" name="with_balance" value="1" @checked(! empty($filters['with_balance']))> {{ __('pms.ar.with_balance') }}</label>
        <label class="flex items-center gap-1.5 text-[13px]"><input type="checkbox" name="closed" value="1" @checked(! empty($filters['closed']))> {{ __('pms.ar.show_closed') }}</label>
        <button class="btn btn-primary" data-hotkey="f3">{{ __('pms.common.search') }}</button>
        <a href="{{ route('ar.create') }}" class="btn ml-auto" data-hotkey="f2">{{ __('pms.ar.new') }}</a>
    </form>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table min-w-[56rem]" data-ar-accounts>
            <thead><tr><th>{{ __('pms.ar.number') }}</th><th>{{ __('pms.common.name') }}</th><th>{{ __('pms.ar.type') }}</th><th class="text-right">{{ __('pms.ar.balance') }}</th>
                <th class="text-right">{{ __('pms.ar.overdue') }}</th><th class="text-right">{{ __('pms.ar.credit_limit') }}</th><th>{{ __('pms.res.status') }}</th></tr></thead>
            <tbody>
            @forelse ($accounts as $a)
                <tr class="cursor-pointer" onclick="location.href='{{ route('ar.show', $a->id) }}'">
                    <td class="font-semibold">{{ $a->account_number }}</td><td>{{ $a->name }}</td><td>{{ $a->type_code }}</td>
                    <td class="text-right tabular-nums font-semibold">{{ $m($a->balance) }} <span class="text-muted text-[11px]">{{ $a->currency_code }}</span></td>
                    <td @class(['text-right tabular-nums', 'text-danger' => $a->overdue > 0])>{{ $a->overdue > 0 ? $m($a->overdue) : '' }}</td>
                    <td @class(['text-right tabular-nums', 'text-danger font-semibold' => $a->credit_limit !== null && $a->balance > (float) $a->credit_limit])>{{ $a->credit_limit !== null ? $m($a->credit_limit) : '' }}</td>
                    <td>{{ __('pms.ar.statuses.'.$a->status) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-muted">{{ __('pms.common.no_records') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
