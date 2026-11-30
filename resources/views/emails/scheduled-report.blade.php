<!DOCTYPE html>
<html><body style="font-family: Arial, sans-serif; font-size: 14px; color: #1f2937">
@if (trim($bodyText) !== '')<p style="white-space: pre-line">{{ $bodyText }}</p>@endif
<p><b>{{ $title }}</b><br>
{{ $filters['from']->format('d.m.Y') }}@if (! $filters['to']->isSameDay($filters['from'])) – {{ $filters['to']->format('d.m.Y') }}@endif · {{ __('pms.tasks.rows', ['count' => $rows]) }}</p>
<p style="color: #6b7280; font-size: 12px">{{ __('pms.tasks.mail_footer') }}</p>
</body></html>
