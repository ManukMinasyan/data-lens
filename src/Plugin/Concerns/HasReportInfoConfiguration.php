<?php

declare(strict_types=1);

namespace Padmission\DataLens\Plugin\Concerns;

trait HasReportInfoConfiguration
{
    protected ?bool $showReportInfoSection = null;

    public function showReportInfoSection(bool $show = true): static
    {
        $this->showReportInfoSection = $show;

        return $this;
    }

    public function hideReportInfoSection(): static
    {
        return $this->showReportInfoSection(false);
    }

    public function getShowReportInfoSection(): bool
    {
        return $this->showReportInfoSection ?? config('data-lens.features.report_info_section_visible', true);
    }
}
