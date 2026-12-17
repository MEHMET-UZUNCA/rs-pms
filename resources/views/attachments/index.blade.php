{{-- SORU-19/5: rezervasyon / profil ekleri (Suite8 Linked Documents). Dosya yalnız AttachmentController üzerinden verilir. --}}
@extends('layouts.app')
@section('title', __('pms.attach.title'))
@section('content')
@php $canManage = \Illuminate\Support\Facades\Gate::allows('permission', 'attachments.manage'); $kb = fn ($b) => number_format(max(1, (int) round($b / 1024)), 0, ',', '.').' KB'; @endphp
<div class="win flex-1">
    <div class="win-title"><span>{{ __('pms.attach.title') }}</span><span class="font-normal text-brand-100 text-[12px]">{{ $ownerLabel }}</span>
        <a class="ml-auto text-brand-100 hover:underline font-normal text-[12px]" href="{{ $back }}">{{ __('pms.attach.back') }}</a></div>
    @if ($canManage)
        <form method="POST" action="{{ route('attachments.store', [$type, $owner->id]) }}" enctype="multipart/form-data" class="flex flex-wrap gap-2 items-end px-3 py-2 border-b border-line" data-attachment-form>
            @csrf
            <label class="flex flex-col text-[12px]">{{ __('pms.attach.file') }} *
                <input type="file" name="file" required accept=".pdf,.jpg,.jpeg,.png,.heic,.heif,.docx,.xlsx" class="input !h-auto py-1"></label>
            <label class="flex flex-col text-[12px]">{{ __('pms.attach.category') }} *
                <select name="category" class="input" required>@foreach ($categories as $c)<option value="{{ $c }}" @selected(old('category') === $c)>{{ __('pms.attach.categories.'.$c) }}</option>@endforeach</select></label>
            <label class="flex flex-col text-[12px] flex-1 min-w-[12rem]">{{ __('pms.attach.description') }}
                <input name="description" value="{{ old('description') }}" maxlength="200" class="input"></label>
            <button class="btn btn-primary">{{ __('pms.attach.upload') }}</button>
        </form>
    @endif
    <p class="px-3 py-1.5 text-[12.5px] text-muted border-b border-line">{{ __('pms.attach.hint', ['mb' => \App\Domain\Core\Services\AttachmentService::MAX_KB / 1024]) }}
        @if ($hidden) <span class="text-danger" data-attachments-hidden>{{ __('pms.attach.hidden', ['count' => $hidden]) }}</span>@endif</p>
    <div class="flex-1 min-h-0 overflow-auto">
        <table class="grid-table" data-attachments>
            <thead><tr><th>{{ __('pms.attach.file') }}</th><th>{{ __('pms.attach.category') }}</th><th>{{ __('pms.attach.description') }}</th>
                <th class="text-right">{{ __('pms.attach.size') }}</th><th>{{ __('pms.attach.uploaded') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $a)
                <tr data-attachment="{{ $a->id }}">
                    <td><a class="text-brand-600 hover:underline font-semibold" href="{{ route('attachments.preview', $a->id) }}" target="_blank" rel="noopener noreferrer">{{ $a->file_name }}</a></td>
                    <td @class(['text-danger' => in_array($a->category, \App\Domain\Core\Services\AttachmentService::SENSITIVE, true)])>{{ __('pms.attach.categories.'.$a->category) }}</td>
                    <td>{{ $a->description }}</td><td class="text-right tabular-nums">{{ $kb($a->size) }}</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($a->created_at)->format('d.m.Y H:i') }} {{ $a->username }}</td>
                    <td class="whitespace-nowrap"><a class="btn !h-7" href="{{ route('attachments.download', $a->id) }}">{{ __('pms.attach.download') }}</a>
                        @if ($canManage)
                            <form method="POST" action="{{ route('attachments.destroy', $a->id) }}" class="inline" data-confirm="{{ __('pms.attach.delete_confirm', ['name' => $a->file_name]) }}">@csrf @method('DELETE')
                                <button class="btn !h-7">{{ __('pms.common.delete') }}</button></form>
                        @endif</td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-6">{{ __('pms.attach.none') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
