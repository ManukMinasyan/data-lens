<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets;

use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Padmission\DataLens\Data\Widgets\WidgetConfigurationData;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\WidgetAuthorization;

abstract class SummaryWidget extends Widget
{
    #[Locked]
    public ?int $summaryId = null;

    #[Locked]
    public ?string $widgetId = null;

    #[Locked]
    public array $widgetConfig = [];

    public function mount(
        ?CustomReportSummary $summary = null,
        ?int $summaryId = null,
        ?string $widgetId = null,
        ?array $widgetConfig = null
    ): void {
        // Handle summary
        if ($summary instanceof CustomReportSummary) {
            $this->summaryId = $summary->id;
        } elseif ($summaryId !== null && $summaryId !== 0) {
            $this->summaryId = $summaryId;
        }

        // Handle widget config
        if ($widgetConfig !== null && $widgetConfig !== []) {
            $this->widgetId = $widgetId ?? $widgetConfig['id'] ?? null;
            $this->widgetConfig = $widgetConfig;
            $this->applyConfiguration(WidgetData::from($widgetConfig));
        } elseif (! in_array($widgetId, [null, '', '0'], true)) {
            $this->widgetId = $widgetId;
        }
    }

    protected function getSummary(): ?CustomReportSummary
    {
        if ($this->summaryId === null || $this->summaryId === 0) {
            return null;
        }

        $summaryModel = DataLens::customReportSummaryModel();
        $summary = $summaryModel::find($this->summaryId);

        if (! $summary instanceof CustomReportSummary) {
            return null;
        }

        return WidgetAuthorization::canViewSummary($summary, allowOwnDraft: true) ? $summary : null;
    }

    protected function getWidgetData(): ?WidgetData
    {
        if ($this->widgetConfig === []) {
            return null;
        }

        return WidgetData::from($this->widgetConfig);
    }

    protected function applyConfiguration(?WidgetData $widgetData = null): void
    {
        $widgetData ??= $this->getWidgetData();

        if ($widgetData instanceof WidgetData) {
            $this->setColumnSpan($widgetData->configuration->getColumnSpanValue());
        }
    }

    protected function setColumnSpan(int | string | array $columnSpan): void
    {
        $this->columnSpan = $columnSpan;
    }

    protected function getSummaryData(): Collection
    {
        $summary = $this->getSummary();

        if (! $summary instanceof CustomReportSummary) {
            return collect();
        }

        // Check if parent report is accessible (tenant scoping)
        if (! $summary->customReport) {
            return collect();
        }

        return app(SummaryDataService::class)->getSummaryData($summary);
    }

    public function getHeading(): string | Htmlable | null
    {
        $widgetData = $this->getWidgetData();

        // Check if showTitle is explicitly set to false in configuration
        if ($widgetData?->configuration instanceof WidgetConfigurationData) {
            $showTitle = $widgetData->configuration->customOptions['showTitle'] ?? true;
            if ($showTitle === false) {
                return null;
            }
        }

        $summary = $this->getSummary();

        return $widgetData?->title ?? $summary?->name ?? 'Widget';
    }

    protected function getConfiguration(): array
    {
        return $this->getSummary()?->configuration ?? [];
    }

    protected function getGroupingColumns(): array
    {
        return $this->getConfiguration()['grouping']['columns'] ?? [];
    }

    protected function getAggregations(): array
    {
        return $this->getConfiguration()['aggregations'] ?? [];
    }

    public static function createFromWidgetData(CustomReportSummary $summary, WidgetData $widgetData): static
    {
        $widget = app(static::class);
        $widget->summaryId = $summary->id;
        $widget->widgetId = $widgetData->id;
        $widget->widgetConfig = $widgetData->toArray();
        $widget->applyConfiguration($widgetData);

        return $widget;
    }
}
