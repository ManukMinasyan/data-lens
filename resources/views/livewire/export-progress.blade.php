<div @if ($polling) wire:poll.5s @endif>
    @if ($exports->isNotEmpty())
        <div
            role="region"
            aria-label="{{ __('data-lens::data-lens.results.recent_exports') }}"
            class="mb-4 space-y-2 text-sm"
        >
            <span class="block font-medium">{{ __('data-lens::data-lens.results.recent_exports') }}</span>
            @foreach ($exports as $export)
                <span wire:key="export-progress-{{ $export->id }}" class="block">
                    {{ strtoupper($export->format) }}
                    <x-filament::badge :color="match ($export->status->value) { 'completed' => 'success', 'failed' => 'danger', default => 'info' }">
                        {{ __('data-lens::data-lens.results.export_status.' . $export->status->value) }}
                    </x-filament::badge>
                    {{ $export->progressPercent() }}%
                    @if ($export->status->value === 'completed' && filled($export->file_path) && $export->user !== null)
                        <a href="{{ \Padmission\DataLens\Support\ExportPaths::signedDownloadUrl($export->file_path, $export->user, now()->addDays(7)) }}" class="underline">
                            {{ __('data-lens::data-lens.results.download') }}
                        </a>
                    @elseif ($export->status->value === 'failed')
                        <span class="block">{{ __('data-lens::data-lens.results.export_failed_message') }}</span>
                    @endif
                </span>
            @endforeach
        </div>
    @endif
</div>
