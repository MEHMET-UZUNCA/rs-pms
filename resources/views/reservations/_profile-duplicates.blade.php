{{-- HATA-122: yeni misafir için kopya profil adayları ($dups) --}}
<div class="flash flash-error m-2 mb-0 flex flex-col gap-1" role="alert" data-profile-duplicates>
    <b>{{ __('pms.prof.dup_title') }}</b>
    <table class="grid-table bg-panel">
        <tbody>@foreach ($dups as $dup)<tr><td class="font-semibold">{{ $dup['display_name'] }}</td><td>{{ $dup['birth_date'] ? \Carbon\Carbon::parse($dup['birth_date'])->format('d.m.Y') : '' }}</td>
            <td>{{ collect($dup['reasons'])->map(fn ($x) => __('pms.merge.reasons.'.$x))->implode(', ') }}</td>
            <td><button name="use_profile_id" value="{{ $dup['id'] }}" class="btn !h-6">{{ __('pms.prof.dup_use') }}</button></td></tr>@endforeach</tbody>
    </table>
    <div><button name="duplicates_confirmed" value="1" class="btn">{{ __('pms.prof.dup_save_anyway') }}</button></div>
</div>
