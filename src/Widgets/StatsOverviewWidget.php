<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets;

use Exception;
use Filament\Widgets\StatsOverviewWidget as BaseStatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Padmission\DataLens\Data\Summaries\AggregationData;
use Padmission\DataLens\Data\Widgets\StatConfigurationData;
use Padmission\DataLens\Data\Widgets\StatWidgetConfigurationData;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\WidgetAuthorization;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensStatsWidget;

class StatsOverviewWidget extends BaseStatsOverviewWidget
{
    // Livewire properties for widget configuration
    #[Locked]
    public ?int $summaryId = null;

    #[Locked]
    public ?string $widgetId = null;

    #[Locked]
    public array $widgetConfig = [];

    #[Locked]
    public ?int $widgetColumnSpan = null;

    protected string $view = 'data-lens::widgets.stats-overview-wrapper';

    // Default column span - will be overridden by getColumnSpan()
    protected int | string | array $columnSpan = 6;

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

        $allowOwnDraft = ! $this instanceof DataLensStatsWidget;

        return WidgetAuthorization::canViewSummary($summary, $allowOwnDraft) ? $summary : null;
    }

    protected function getWidgetData(): ?WidgetData
    {
        if ($this->widgetConfig === []) {
            return null;
        }

        return WidgetData::fromArray($this->widgetConfig);
    }

    protected function getStatWidgetConfiguration(): ?StatWidgetConfigurationData
    {
        $widgetData = $this->getWidgetData();
        if (! $widgetData instanceof WidgetData) {
            return null;
        }

        // Extract stat configuration from widget configuration
        $statConfig = $widgetData->configuration->customOptions['stat_configuration'] ?? [];

        if (empty($statConfig)) {
            return null;
        }

        return StatWidgetConfigurationData::from($statConfig);
    }

    protected function getRawData(): Collection
    {
        $summary = $this->getSummary();
        if (! $summary instanceof CustomReportSummary) {
            return collect();
        }

        // Check if parent report is accessible (tenant scoping)
        if (! $summary->customReport) {
            return collect();
        }

        // Get the processed summary data with aggregations
        $summaryDataService = app(SummaryDataService::class);

        return $summaryDataService->getSummaryData($summary);
    }

    public function getPollingInterval(): ?string
    {
        $widgetData = $this->getWidgetData();

        // Try to get from widget configuration first (for direct config)
        $interval = $widgetData?->configuration->refreshInterval;

        // Fall back to stat configuration if not found
        if ($interval === null) {
            $statConfig = $this->getStatWidgetConfiguration();
            $interval = $statConfig?->refreshInterval;
        }

        return ($interval && $interval !== 0) ? "{$interval}s" : null;
    }

    #[On('report-data-updated')]
    public function refreshWidgetData(int $reportId): void
    {
        $summary = $this->getSummary();

        if ($summary?->custom_report_id === $reportId) {
            $this->cachedStats = null;
        }
    }

    public function getColumnSpan(): int | string | array
    {
        // First check if columnSpan was passed as a property (for ViewRecord pages)
        if ($this->widgetColumnSpan !== null) {
            return $this->widgetColumnSpan;
        }

        if ($this->widgetConfig !== []) {
            try {
                $statConfig = $this->getStatWidgetConfiguration();
                if ($statConfig instanceof StatWidgetConfigurationData) {
                    return $statConfig->getColumnSpanValue();
                }
            } catch (Exception $e) {
                // Report the error for debugging while falling back to default
                report($e);
            }
        }

        return $this->columnSpan;
    }

    protected function getColumns(): int | array | null
    {
        $stats = $this->getCachedStats();
        $statCount = count($stats);

        // Single stat gets full width for emphasis
        if ($statCount === 1) {
            return 1;
        }

        // Two stats: side by side
        if ($statCount === 2) {
            return [
                'sm' => 1,  // Stack on mobile
                'md' => 2,  // Side by side on tablet+
            ];
        }

        // Three stats: three columns on desktop
        if ($statCount === 3) {
            return [
                'sm' => 1,  // Stack on mobile
                'md' => 2,  // 2 columns on tablet
                'lg' => 3,  // 3 columns on desktop
            ];
        }

        // Four or more stats: cap at 3-4 columns, flow into multiple rows
        return [
            'sm' => 2,   // 2 columns on mobile (compact but readable)
            'md' => 3,   // 3 columns on tablet
            'lg' => 4,   // 4 columns on desktop (allows natural 2-row layout for 5-8 stats)
            'xl' => 4,   // Keep 4 columns on extra large screens
        ];
    }

    public function getHeading(): ?string
    {
        $widgetData = $this->getWidgetData();
        $title = $widgetData?->title;

        // Only show heading if title has content
        if (in_array($title, [null, '', '0'], true)) {
            return null;
        }

        return $title;
    }

    protected function getStats(): array
    {
        $statConfig = $this->getStatWidgetConfiguration();

        // Check for grouped rows mode first
        if ($statConfig instanceof StatWidgetConfigurationData && $statConfig->isGroupedRowsMode()) {
            $rawData = $this->getRawData();

            if ($rawData->isEmpty()) {
                return $this->getEmptyStats();
            }

            return $this->buildStatsFromGroupedRows($rawData, $statConfig);
        }

        // If we have custom stat configuration, use it
        if ($statConfig instanceof StatWidgetConfigurationData && $statConfig->hasStats()) {
            $rawData = $this->getRawData();

            if ($rawData->isEmpty()) {
                return $this->buildEmptyStatsFromConfig($statConfig);
            }

            return $this->buildStatsFromConfiguration($rawData, $statConfig);
        }

        // Fallback to summary-based aggregations for backward compatibility
        return $this->buildStatsFromSummaryAggregations();
    }

    protected function buildStatsFromConfiguration(Collection $rawData, StatWidgetConfigurationData $config): array
    {
        $stats = [];

        foreach ($config->stats as $statConfig) {
            if (! $statConfig->isActive) {
                continue;
            }

            $value = $this->calculateStatValue($rawData, $statConfig);
            $stat = $this->createCustomStat($statConfig, $value);

            $stats[] = $stat;
        }

        // Sort by sort order
        usort($stats, function ($a, $b) use ($config): int {
            $aOrder = $config->stats->toCollection()->first(fn ($s): bool => $s->label === $a->getLabel())?->sortOrder ?? 0;
            $bOrder = $config->stats->toCollection()->first(fn ($s): bool => $s->label === $b->getLabel())?->sortOrder ?? 0;

            return $aOrder <=> $bOrder;
        });

        return $stats;
    }

    protected function buildStatsFromGroupedRows(Collection $rawData, StatWidgetConfigurationData $config): array
    {
        $labelColumn = $config->groupingLabelColumn;
        $valueAggregationId = $config->valueAggregationId;

        if ($labelColumn === null || $valueAggregationId === null) {
            return $this->getEmptyStats();
        }

        // Convert dot notation to underscore (SummaryDataService converts dots to underscores in keys)
        $labelColumnKey = str_replace('.', '_', $labelColumn);

        $aggregation = $this->findAggregationById($valueAggregationId);

        $stats = [];

        foreach ($rawData as $row) {
            $label = $row[$labelColumnKey] ?? __('data-lens::data-lens.widgets.no_data_placeholder');
            $value = $row[$valueAggregationId] ?? 0;

            $formattedValue = $aggregation !== null
                ? $this->formatSummaryAggregationValue($value, $aggregation)
                : (string) $value;

            $stats[] = Stat::make((string) $label, $formattedValue);
        }

        return $stats;
    }

    protected function findAggregationById(string $aggregationId): ?array
    {
        $summary = $this->getSummary();
        if (! $summary instanceof CustomReportSummary) {
            return null;
        }

        $config = $summary->configuration;
        $aggregations = $config['aggregations'] ?? [];

        foreach ($aggregations as $aggregation) {
            if (($aggregation['id'] ?? '') === $aggregationId) {
                return $aggregation;
            }
        }

        return null;
    }

    protected function calculateStatValue(Collection $rawData, StatConfigurationData $statConfig): float | int
    {
        $sourceColumn = $statConfig->sourceColumn;
        $function = $statConfig->aggregationFunction;

        // Extract values from the source column
        $values = $rawData->pluck($sourceColumn)->filter(fn ($value): bool => $value !== null);

        return match ($function) {
            'count' => $values->count(),
            'count_distinct' => $values->unique()->count(),
            'sum' => $values->filter(fn ($value): bool => is_numeric($value))->sum(),
            'avg' => $values->filter(fn ($value): bool => is_numeric($value))->avg() ?: 0,
            'min' => $values->filter(fn ($value): bool => is_numeric($value))->min() ?: 0,
            'max' => $values->filter(fn ($value): bool => is_numeric($value))->max() ?: 0,
            default => $values->count(),
        };
    }

    protected function createCustomStat(StatConfigurationData $statConfig, float | int $value): Stat
    {
        $formattedValue = $statConfig->getDisplayValue($value);

        $stat = Stat::make($statConfig->label, $formattedValue);

        // Add icon if configured
        if (! in_array($statConfig->icon, [null, '', '0'], true)) {
            $stat->icon($statConfig->icon);
        }

        // Add description if configured
        if (! in_array($statConfig->description, [null, '', '0'], true)) {
            $stat->description($statConfig->description);

            if (! in_array($statConfig->descriptionIcon, [null, '', '0'], true)) {
                $stat->descriptionIcon($statConfig->descriptionIcon);
            }
        }

        return $stat;
    }

    protected function getEmptyStats(): array
    {
        return [
            Stat::make(__('data-lens::data-lens.widgets.no_configuration'), '0')
                ->description(__('data-lens::data-lens.widgets.configure_stats_message')),
        ];
    }

    protected function buildEmptyStatsFromConfig(StatWidgetConfigurationData $config): array
    {
        $stats = [];

        foreach ($config->stats as $statConfig) {
            if (! $statConfig->isActive) {
                continue;
            }

            $stats[] = $this->createCustomStat($statConfig, 0);
        }

        return $stats;
    }

    /**
     * Fallback method for backward compatibility - uses summary aggregations
     */
    protected function buildStatsFromSummaryAggregations(): array
    {
        $summary = $this->getSummary();

        if (! $summary instanceof CustomReportSummary) {
            return $this->getEmptyStats();
        }

        $data = app(SummaryDataService::class)->getSummaryData($summary);
        $config = $summary->configuration;
        $aggregations = $config['aggregations'] ?? [];

        if (empty($aggregations)) {
            return $this->getEmptyStats();
        }

        return $this->buildStatsFromSummaryData($data, $aggregations);
    }

    protected function buildStatsFromSummaryData(Collection $data, array $aggregations): array
    {
        if ($data->count() === 0) {
            return $this->buildEmptyStatsFromSummaryAggregations($aggregations);
        }

        $stats = [];

        foreach ($aggregations as $aggregation) {
            $value = $this->calculateSummaryAggregationValue($data, $aggregation);
            $stats[] = $this->createSummaryAggregationStat($aggregation, $value);
        }

        return $stats;
    }

    protected function calculateSummaryAggregationValue(Collection $data, array $aggregation): float | int
    {
        // For grouped data, we need to aggregate the aggregation values across all rows
        $values = $data->pluck($aggregation['id'])->filter(fn ($value): bool => is_numeric($value));

        if ($values->isEmpty()) {
            return 0;
        }

        return match ($aggregation['function']) {
            'sum' => $values->sum(),
            'avg' => (float) ($values->avg() ?? 0),
            'count' => $values->sum(),
            'min' => (float) ($values->min() ?? 0),
            'max' => (float) ($values->max() ?? 0),
            default => $values->sum(),
        };
    }

    protected function createSummaryAggregationStat(array $aggregation, float | int $value): Stat
    {
        $formattedValue = $this->formatSummaryAggregationValue($value, $aggregation);

        return Stat::make($aggregation['label'], $formattedValue);
    }

    protected function formatSummaryAggregationValue(float | int $value, array $aggregation): string
    {
        // Use the existing aggregation data formatting logic
        $aggregationData = $this->createAggregationDataWithType($aggregation);

        return $aggregationData->getDisplayValue($value);
    }

    /**
     * Create AggregationData instance with proper column type information
     */
    private function createAggregationDataWithType(array $aggregation): AggregationData
    {
        $sourceColumn = $aggregation['source_column'] ?? $aggregation['sourceColumn'] ?? '';
        $columnType = $this->getSourceColumnType($sourceColumn);

        return AggregationData::from([
            'id' => $aggregation['id'] ?? uniqid(),
            'sourceColumn' => $sourceColumn,
            'function' => $aggregation['function'] ?? 'sum',
            'label' => $aggregation['label'] ?? 'Aggregation',
            'isReaggregation' => $aggregation['is_reaggregation'] ?? false,
            'specialHandling' => $aggregation['special_handling'] ?? null,
            'sourceColumnType' => $columnType,
        ]);
    }

    /**
     * Get the actual column type from the original report configuration
     */
    private function getSourceColumnType(string $sourceColumn): ?string
    {
        $summary = $this->getSummary();
        if (! $summary instanceof CustomReportSummary) {
            return null;
        }

        $report = $summary->customReport;
        if (! $report) {
            return null;
        }

        $reportColumns = $report->columns ?? [];

        // Find the original column configuration
        $originalColumn = collect($reportColumns)->first(function ($col) use ($sourceColumn): bool {
            $colField = is_array($col) ? $col['field'] : $col->field;

            return $colField === $sourceColumn;
        });

        if (! $originalColumn) {
            return null;
        }

        return is_array($originalColumn) ? ($originalColumn['type'] ?? null) : ($originalColumn->type ?? null);
    }

    protected function buildEmptyStatsFromSummaryAggregations(array $aggregations): array
    {
        return collect($aggregations)
            ->map(
                fn (array $agg): Stat => $this->createSummaryAggregationStat($agg, 0)
            )
            ->toArray();
    }

    protected function getDescription(): ?string
    {
        return null;
    }

    public static function getDefaultProperties(): array
    {
        return [
            ...parent::getDefaultProperties(),
            'summaryId' => null,
            'widgetId' => null,
            'widgetConfig' => [],
        ];
    }
}
