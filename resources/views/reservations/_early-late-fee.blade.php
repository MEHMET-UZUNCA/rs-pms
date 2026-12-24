{{-- Suite8 "Confirm calculated early arrival / late departure amount" (EarlyLateFeeService::dialog): girişte, çıkışta ve C/O Options'ta aynı pencere --}}
@php
    $q = $fee['quote'];
    $money = fn ($v) => number_format((float) $v, 2, ',', '.');
    $plain = fn ($v) => number_format((float) $v, 2, ',', '');
    $input = fn (string $f) => $fee['input'][$f] ?? null;
    $manual = $fee['mode'] === 'manual';
    $overwrite = $fee['can_overwrite'] && ! $fee['blocker'];
    $second = $manual && $fee['count'] > 0;   // geçerli ücret varken ikincisi: yetki ve neden
    $canPost = ! $fee['blocker'] && ($overwrite || ($q['amount'] > 0 && ! $second));
@endphp
<div id="early-late-fee-dialog" data-modal class="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4">
    <form method="POST" action="{{ $fee['url'] }}" class="win w-[36rem] max-w-full max-h-full overflow-auto" role="dialog" aria-modal="true" aria-labelledby="elf-title" data-early-late-fee="{{ $q['type'] }}" data-mode="{{ $fee['mode'] }}">
        @csrf
        @foreach ($fee['fields'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
        <input type="hidden" name="fee_shown" value="{{ $q['amount'] }}"><input type="hidden" name="fee_count" value="{{ $fee['count'] }}">
        <div class="win-title"><span id="elf-title">{{ __('pms.elf.title_'.$q['type']) }}</span></div>
        <div class="p-3 grid gap-2.5">
            <p class="font-semibold">{{ $fee['guest'] }}</p>
            @if ($fee['blocker'])<p class="flash flash-warn !m-0" role="status" data-fee-blocker>{{ $fee['blocker'] }}</p>@endif
            @if ($fee['error'])<p class="flash flash-error !m-0" role="alert" data-fee-error>{{ $fee['error'] }}</p>@endif
            @if (! $manual)<p data-fee-question>{{ __('pms.elf.ask_'.$q['type'], ['amount' => $money($q['amount']).' '.$q['currency']]) }}</p>@endif
            @if ($second && ! $fee['blocker'])<p class="flash flash-warn !m-0" role="alert">{{ __('pms.elf.already_posted') }}</p>@endif
            @if ($q['missing'] !== '')<p class="flash flash-warn !m-0" role="alert">{{ __('pms.pol.no_rate', ['currency' => $q['missing']]) }}</p>@endif
            {{-- çıkmış misafirde yalnız geçmiş gösterilir; süre artık hesaplanmaz --}}
            @if (! $fee['closed'])
            <dl class="grid grid-cols-[11rem_1fr] gap-x-2 gap-y-1">
                <dt class="text-muted">{{ __('pms.elf.calculated') }}</dt><dd class="font-semibold tabular-nums" data-fee-calculated>{{ $money($q['amount']) }} {{ $q['currency'] }}</dd>
                <dt class="text-muted">{{ __('pms.elf.based_on') }}</dt><dd data-fee-hours>{{ __('pms.elf.hrs', ['n' => $q['hours']]) }}</dd>
                <dt class="text-muted">{{ __('pms.elf.due_'.$q['type']) }}</dt><dd>{{ $q['due'] }}</dd>
                <dt class="text-muted">{{ __('pms.elf.actual_'.$q['type']) }}</dt><dd>{{ $q['actual'] }}</dd>
                <dt class="text-muted">{{ __('pms.elf.policy') }}</dt><dd>{{ $q['policy'] ?? __('pms.elf.no_policy') }}</dd>
            </dl>
            @endif
            @if ($overwrite)
                <fieldset class="border border-line rounded p-2 grid grid-cols-[11rem_1fr] gap-x-2 gap-y-1.5 items-center" data-fee-override data-base="{{ $q['amount'] }}">
                    <legend class="px-1 font-semibold">{{ __('pms.elf.override') }}</legend>
                    @if ($q['options'])
                        <label for="elf-hours">{{ __('pms.elf.other_hours') }}</label>
                        <select id="elf-hours" name="fee_hours" class="input"><option value=""></option>
                            @foreach ($q['options'] as $h => $amount)<option value="{{ $h }}" data-amount="{{ $amount }}" @selected((string) $input('fee_hours') === (string) $h)>{{ __('pms.elf.hrs', ['n' => $h]) }} — {{ $money($amount) }} {{ $q['currency'] }}</option>@endforeach</select>
                    @endif
                    @if ($q['hourly'] !== null)
                        <label for="elf-hourly">{{ __('pms.elf.default_hourly') }}</label>
                        <div class="flex items-center gap-1.5"><input id="elf-hourly" name="fee_hourly_count" value="{{ $input('fee_hourly_count') }}" inputmode="numeric" maxlength="3" class="input !w-16 text-right" data-amount="{{ $q['hourly'] }}"> × {{ $money($q['hourly']) }} {{ $q['currency'] }}</div>
                    @endif
                    @if ($q['flat'])
                        <label for="elf-flat">{{ __('pms.elf.flat') }}</label>
                        <select id="elf-flat" name="fee_flat" class="input"><option value=""></option>
                            @foreach ($q['flat'] as $id => $amount)<option value="{{ $id }}" data-amount="{{ $amount }}" @selected((string) $input('fee_flat') === (string) $id)>+ {{ $money($amount) }} {{ $q['currency'] }}</option>@endforeach</select>
                    @endif
                    <label for="elf-amount">{{ __('pms.elf.new_amount') }}</label>
                    <div class="flex items-center gap-1.5"><input id="elf-amount" name="fee_amount" value="{{ $input('fee_amount') }}" placeholder="{{ $plain($q['amount']) }}" inputmode="decimal" maxlength="15" class="input !w-32 text-right"> {{ $q['currency'] }}</div>
                </fieldset>
            @endif
            @if ($overwrite || ($fee['can_cancel'] && ! $manual))
                <label><span class="field-label">{{ __('pms.elf.reason') }}</span><input name="fee_reason" value="{{ $input('fee_reason') }}" maxlength="200" class="input" aria-describedby="elf-reason-hint">
                    @if ($overwrite)<span class="text-[12px] text-muted" id="elf-reason-hint">{{ __('pms.elf.reason_hint') }}</span>@endif</label>
            @endif
            @if (! $manual && ! $fee['can_cancel'])<p class="text-[12.5px] text-muted" data-fee-must-post>{{ __('pms.elf.must_post') }}</p>@endif
            <div>
                <p class="font-semibold">{{ __('pms.elf.history') }}</p>
                <table class="grid-table" data-fee-history>
                    <thead><tr><th>{{ __('pms.elf.post_time') }}</th><th class="text-right">{{ __('pms.elf.for_hours') }}</th><th class="text-right">{{ __('pms.elf.post_amount') }}</th><th>{{ __('pms.elf.type') }}</th></tr></thead>
                    <tbody>
                    @forelse ($fee['history'] as $h)
                        <tr @class(['text-muted line-through' => $h['reversed']]) @if ($h['reversed']) title="{{ __('pms.elf.reversed') }}" @endif><td>{{ $h['time'] }}</td><td class="text-right">{{ $h['hours'] }}</td><td class="text-right tabular-nums">{{ $money($h['amount']) }}</td><td>{{ $h['type'] }}@if ($h['reversed']) <span class="sr-only">{{ __('pms.elf.reversed') }}</span>@endif</td></tr>
                    @empty
                        <tr><td colspan="4" class="text-muted">{{ __('pms.elf.history_none') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="flex flex-wrap justify-end gap-2 px-3 py-2 border-t border-line">
            @if ($canPost)<button class="btn btn-primary" name="fee_decision" value="post" data-autofocus>{{ __($manual ? 'pms.elf.post' : 'pms.elf.post_'.$fee['mode']) }}</button>@endif
            @if (! $manual && $fee['can_cancel'])<button class="btn" name="fee_decision" value="skip">{{ __('pms.elf.skip_'.$fee['mode']) }}</button>@endif
            <button type="button" class="btn" data-modal-close data-hotkey="escape">{{ __($canPost ? 'pms.common.cancel' : 'pms.common.close') }}</button>
        </div>
    </form>
</div>
