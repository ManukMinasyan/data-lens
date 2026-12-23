<x-mail::message>
{{-- Greeting --}}
@if (! empty($recipient->display_name))
# {{ __('data-lens::data-lens.email.greeting') }} {!! ($isPlainText ?? false) ? e($recipient->display_name) : \Padmission\DataLens\Support\MarkdownEscaper::escapeInline($recipient->display_name) !!},
@else
# {{ __('data-lens::data-lens.email.greeting') }},
@endif

{{-- Body Content --}}
@if($body)
{!! ($isPlainText ?? false) ? e($body) : \Padmission\DataLens\Support\MarkdownEscaper::escapeBody($body) !!}
@else
{{ __('data-lens::data-lens.email.report_intro') }} **{!! ($isPlainText ?? false) ? e($schedule->customReport->name) : \Padmission\DataLens\Support\MarkdownEscaper::escapeInline($schedule->customReport->name) !!}**.

@php
    $scheduleTimezone = app(\Padmission\DataLens\Services\TimezoneResolver::class)->getEffectiveTimezone($schedule);
    $currentTime = now('UTC')->setTimezone($scheduleTimezone);
@endphp
{{ __('data-lens::data-lens.email.generated_on') }} {{ $currentTime->format('F j, Y \a\t g:i A') }} ({{ $scheduleTimezone }}).
@endif

{{-- Download Button or Attachment Notice --}}
@if($downloadLink)
{{ __('data-lens::data-lens.email.download_instruction') }}

<x-mail::button :url="$downloadLink" color="primary">
{{ __('data-lens::data-lens.email.download_button') }}
</x-mail::button>

@if($downloadLinkExpiryDate)
<x-mail::subcopy>
{{ __('data-lens::data-lens.email.link_expiry') }} {{ $downloadLinkExpiryDate }}.
</x-mail::subcopy>
@endif
@elseif($filePath)
{{ __('data-lens::data-lens.email.attachment_notice') }}
@endif

{{ __('data-lens::data-lens.email.closing') }}<br>
{{ config('app.name') }}
</x-mail::message>
