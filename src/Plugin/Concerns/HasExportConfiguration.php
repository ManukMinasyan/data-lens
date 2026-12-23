<?php

namespace Padmission\DataLens\Plugin\Concerns;

trait HasExportConfiguration
{
    protected ?bool $exportsEnabled = null;

    protected array $exportFormats = ['csv', 'xlsx'];

    protected string $defaultExportFormat = 'csv';

    protected ?bool $useTimestampsInFilename = null;

    public function exportsEnabled(bool $enabled = true): static
    {
        $this->exportsEnabled = $enabled;

        return $this;
    }

    public function exportFormats(array $formats): static
    {
        $this->exportFormats = $formats;

        return $this;
    }

    public function defaultExportFormat(string $format): static
    {
        $this->defaultExportFormat = $format;

        return $this;
    }

    public function useTimestampsInFilename(bool $useTimestamps = true): static
    {
        $this->useTimestampsInFilename = $useTimestamps;

        return $this;
    }

    public function getExportsEnabled(): bool
    {
        return $this->exportsEnabled ?? config('data-lens.exports.enabled', true);
    }

    public function getExportFormats(): array
    {
        return $this->exportFormats ?? config('data-lens.exports.formats', ['csv', 'xlsx']);
    }

    public function getDefaultExportFormat(): string
    {
        return $this->defaultExportFormat ?? config('data-lens.exports.default_format', 'csv');
    }

    public function getUseTimestampsInFilename(): bool
    {
        return $this->useTimestampsInFilename ?? config('data-lens.exports.use_timestamps_in_filename', true);
    }
}
