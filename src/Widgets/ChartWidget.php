<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets;

use Carbon\Carbon;
use Exception;
use Filament\Filament;
use Filament\Support\Colors\Color;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget as BaseChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Padmission\DataLens\Data\Summaries\AggregationData;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\Data\Widgets\WidgetStylingData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\XAxisType;
use Padmission\DataLens\Enums\YAxisFormat;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\AxisFormattingService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\WidgetAuthorization;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensChartWidget;
use Throwable;

class ChartWidget extends BaseChartWidget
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

    // Chart widget cache
    protected ?array $cachedData = null;

    protected string $view = 'data-lens::widgets.wrapper';

    // Default column span - will be overridden by getColumnSpan()
    protected int | string | array $columnSpan = 6;

    protected function getType(): string
    {
        $widgetData = $this->getWidgetData();

        return $widgetData?->configuration->chartType ?? 'bar';
    }

    public function getHeading(): string | Htmlable | null
    {
        $widgetData = $this->getWidgetData();
        $title = $widgetData?->title;

        // Only show heading if title has content
        if (in_array($title, [null, '', '0'], true)) {
            return null;
        }

        return $title;
    }

    public function getData(): array
    {
        $summary = $this->getSummary();

        if (! $summary instanceof CustomReportSummary) {
            return $this->getEmptyChartData();
        }

        $data = $this->getSummaryData();

        if ($data->count() === 0) {
            return $this->getEmptyChartData();
        }

        return $this->buildChartData($data);
    }

    protected function buildChartData(Collection $data): array
    {
        $summary = $this->getSummary();
        $summaryData = $summary->getSummaryData();
        $groupColumns = $summaryData->configuration->groupingColumns;
        $aggregations = $summaryData->configuration->aggregations;
        $widgetData = $this->getWidgetData();

        // Check if we have custom axis configuration
        if ($widgetData instanceof WidgetData && $widgetData->configuration->hasCustomAxisConfiguration()) {
            return $this->buildCustomAxisChartData($data, $groupColumns, $aggregations, $widgetData->configuration);
        }

        // Fall back to legacy behavior
        if ($groupColumns->count() === 0) {
            return $this->buildSimpleChartData($data, $aggregations);
        }

        // For multiple grouping columns without custom axis config, use smart defaults
        // This ensures charts work even when user hasn't configured axes yet
        if ($groupColumns->count() > 1) {
            return $this->buildGroupedChartDataWithSmartDefaults($data, $groupColumns, $aggregations);
        }

        return $this->buildGroupedChartData($data, $groupColumns, $aggregations);
    }

    protected function buildGroupedChartDataWithSmartDefaults(Collection $data, $groupColumns, $aggregations): array
    {
        // Try to find the best grouping column for X-axis
        // Priority: 1. Date fields, 2. First column
        $bestGroupColumn = $groupColumns->toCollection()
            ->first(fn ($col) => $col->isTimeBased())
            ?? $groupColumns->first();

        if (! $bestGroupColumn) {
            return $this->getEmptyChartData();
        }

        // Use the same logic as buildGroupedChartData but with our smart selection
        $rawValues = $data->pluck($bestGroupColumn->fieldName)
            ->unique()
            ->sort()
            ->values()
            ->toArray();

        $labels = collect($rawValues)
            ->map(fn ($value): string => $this->formatLabel($value, $bestGroupColumn->fieldName, $groupColumns))
            ->toArray();

        $chartType = $this->getType();
        $isPieOrDoughnut = in_array($chartType, ['pie', 'doughnut']);

        // Create datasets for each aggregation
        $datasets = [];

        foreach ($aggregations as $index => $aggregation) {
            $datasetData = [];
            foreach ($rawValues as $rawValue) {
                $row = $data->first(function (array $item) use ($bestGroupColumn, $rawValue): bool {
                    $itemValue = $item[$bestGroupColumn->fieldName] ?? null;

                    return $itemValue === $rawValue;
                });

                $datasetData[] = is_array($row) ? ($row[$aggregation->id] ?? 0) : 0;
            }

            // For pie/doughnut charts: each slice needs its own color (array of colors)
            // For line/bar charts: entire dataset uses single color (string)
            if ($isPieOrDoughnut) {
                // Generate array of colors, one for each slice
                // Use slice_N as the ID to match color configuration
                $backgroundColor = [];
                $borderColor = [];
                foreach ($rawValues as $sliceIndex => $rawValue) {
                    $sliceId = 'slice_' . $sliceIndex;
                    $backgroundColor[] = $this->getColorForSlice($sliceId, $sliceIndex);
                    $borderColor[] = $this->getColorForSlice($sliceId, $sliceIndex);
                }
            } else {
                // Single color for the entire dataset
                $backgroundColor = $this->getColorForAggregation($aggregation->id, $index);
                $borderColor = $backgroundColor;
            }

            $dataset = [
                'label' => $aggregation->label,
                'data' => $datasetData,
                'backgroundColor' => $backgroundColor,
                'borderColor' => $isPieOrDoughnut ? '#ffffff' : $borderColor,
                'borderWidth' => $isPieOrDoughnut ? 1 : 2,
                'tension' => 0.4,
            ];

            if ($isPieOrDoughnut) {
                $dataset['spacing'] = 1;
                $dataset['borderRadius'] = 2;
            }

            // Add point colors for line charts
            if ($chartType === 'line') {
                $dataset['pointBackgroundColor'] = $backgroundColor;
                $dataset['pointBorderColor'] = $backgroundColor;
                $dataset['pointHoverBackgroundColor'] = $backgroundColor;
                $dataset['pointHoverBorderColor'] = $backgroundColor;
            }

            $datasets[] = $dataset;
        }

        return [
            'datasets' => $datasets,
            'labels' => $labels,
        ];
    }

    protected function buildSimpleChartData(Collection $data, $aggregations): array
    {
        $labels = $aggregations->map(fn (AggregationData $agg): string => $agg->label)->toArray();
        $values = [];
        $colors = [];

        $firstRow = $data->first();
        if (is_array($firstRow)) {
            foreach ($aggregations as $index => $aggregation) {
                $values[] = $firstRow[$aggregation->id] ?? 0;
                $colors[] = $this->getColorForAggregation($aggregation->id, $index);
            }
        }

        return [
            'datasets' => [
                [
                    'label' => $this->getHeading(),
                    'data' => $values,
                    'backgroundColor' => $colors,
                    'borderColor' => $colors,
                    'borderWidth' => 2,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function buildGroupedChartData(Collection $data, $groupColumns, $aggregations): array
    {
        $primaryGroup = $groupColumns->first();

        if (! $primaryGroup) {
            return $this->getEmptyChartData();
        }

        // Get unique raw values and create corresponding formatted labels
        $rawValues = $data->pluck($primaryGroup->fieldName)
            ->unique()
            ->sort()
            ->values()
            ->toArray();

        $labels = collect($rawValues)
            ->map(fn ($value): string => $this->formatLabel($value, $primaryGroup->fieldName, $groupColumns))
            ->toArray();

        $chartType = $this->getType();
        $isPieOrDoughnut = in_array($chartType, ['pie', 'doughnut']);

        // Create datasets for each aggregation
        $datasets = [];

        foreach ($aggregations as $index => $aggregation) {
            $datasetData = [];
            foreach ($rawValues as $rawValue) {
                $row = $data->first(function (array $item) use ($primaryGroup, $rawValue): bool {
                    $itemValue = $item[$primaryGroup->fieldName] ?? null;

                    return $itemValue === $rawValue;
                });

                $datasetData[] = is_array($row) ? ($row[$aggregation->id] ?? 0) : 0;
            }

            // For pie/doughnut charts: each slice needs its own color (array of colors)
            // For line/bar charts: entire dataset uses single color (string)
            if ($isPieOrDoughnut) {
                // Generate array of colors, one for each slice
                // Use slice_N as the ID to match color configuration
                $backgroundColor = [];
                $borderColor = [];
                foreach ($rawValues as $sliceIndex => $rawValue) {
                    $sliceId = 'slice_' . $sliceIndex;
                    $backgroundColor[] = $this->getColorForSlice($sliceId, $sliceIndex);
                    $borderColor[] = $this->getColorForSlice($sliceId, $sliceIndex);
                }
            } else {
                // Single color for the entire dataset
                $backgroundColor = $this->getColorForAggregation($aggregation->id, $index);
                $borderColor = $backgroundColor;
            }

            $dataset = [
                'label' => $aggregation->label,
                'data' => $datasetData,
                'backgroundColor' => $backgroundColor,
                'borderColor' => $isPieOrDoughnut ? '#ffffff' : $borderColor,
                'borderWidth' => $isPieOrDoughnut ? 1 : 2,
                'tension' => 0.4,
            ];

            if ($isPieOrDoughnut) {
                $dataset['spacing'] = 1;
                $dataset['borderRadius'] = 2;
            }

            // Add point colors for line charts
            if ($chartType === 'line') {
                $dataset['pointBackgroundColor'] = $backgroundColor;
                $dataset['pointBorderColor'] = $backgroundColor;
                $dataset['pointHoverBackgroundColor'] = $backgroundColor;
                $dataset['pointHoverBorderColor'] = $backgroundColor;
            }

            $datasets[] = $dataset;
        }

        return [
            'datasets' => $datasets,
            'labels' => $labels,
        ];
    }

    protected function formatLabel($value, ?string $fieldName = null, $groupColumns = null): string
    {
        if ($value === null) {
            return 'N/A';
        }

        $widgetData = $this->getWidgetData();

        // Apply date formatting when X-axis type is 'time' or when explicit date format is set
        if ($widgetData instanceof WidgetData) {
            $config = $widgetData->configuration;
            $shouldApplyDateFormat = $config->xAxisDateFormat !== null
                || $config->getXAxisTypeEnum() === XAxisType::TIME;

            if ($shouldApplyDateFormat) {
                $formattingService = app(AxisFormattingService::class);

                return $formattingService->formatXAxisValue($value, $config);
            }
        }

        if (! in_array($fieldName, [null, '', '0'], true) && $groupColumns !== null) {
            $formatted = $this->applyGroupingColumnFormat($value, $fieldName, $groupColumns);
            if ($formatted !== null) {
                return $formatted;
            }
        }

        if ($value instanceof Carbon) {
            return $value->format('M j');
        }

        return (string) $value;
    }

    protected function applyGroupingColumnFormat($value, string $fieldName, $groupColumns): ?string
    {
        // Find the grouping column configuration for this field
        $columnConfig = null;
        foreach ($groupColumns as $column) {
            if ($column->fieldName === $fieldName) {
                $columnConfig = $column;

                break;
            }
        }

        if (! $columnConfig || empty($columnConfig->format)) {
            return null;
        }

        // For grouped dates (day/week/month/year), value is already a formatted string
        // Apply text-based formatting only (colors, prefixes) - NOT date parsing
        if (! empty($columnConfig->groupBy)) {
            return $this->applyTextFormatting((string) $value, $columnConfig->format);
        }

        // For non-grouped values, apply full date formatting if applicable
        if ($columnConfig->type === 'date' || $columnConfig->type === 'datetime') {
            return $this->applyDateFormatting($value, $columnConfig->format);
        }

        // For other types, apply text formatting
        return $this->applyTextFormatting((string) $value, $columnConfig->format);
    }

    protected function applyTextFormatting(string $value, array $format): string
    {
        // Apply prefix/suffix if configured
        if (! empty($format['prefix'])) {
            $value = $format['prefix'] . $value;
        }

        if (! empty($format['suffix'])) {
            return $value . $format['suffix'];
        }

        return $value;
    }

    protected function applyDateFormatting($value, array $format): ?string
    {
        try {
            // Convert to Carbon if not already
            if (! $value instanceof Carbon) {
                $value = Carbon::parse($value);
            }

            // Use custom format if specified
            if (! empty($format['date_format_custom'])) {
                return $value->format($format['date_format_custom']);
            }

            // Use predefined format
            if (! empty($format['date_format'])) {
                return match ($format['date_format']) {
                    'date' => $value->format('Y-m-d'),
                    'datetime' => $value->format('Y-m-d H:i:s'),
                    'time' => $value->format('H:i:s'),
                    'since' => $value->diffForHumans(),
                    default => $value->format('M j'),
                };
            }

            // Default date format
            return $value->format('M j');
        } catch (Exception $e) {
            // If date parsing fails, report and return original value
            report($e);

            return null;
        }
    }

    protected function getEmptyChartData(): array
    {
        return [
            'datasets' => [
                [
                    'label' => 'No Data',
                    'data' => [0],
                    'backgroundColor' => ['rgb(156, 163, 175)'],
                ],
            ],
            'labels' => ['No Data'],
        ];
    }

    public function getColorForAggregation(string $aggregationId, int $fallbackIndex = 0): string
    {
        $widgetData = $this->getWidgetData();

        // If widget has custom colors configured, use them
        if ($widgetData instanceof WidgetData && $widgetData->styling instanceof WidgetStylingData) {
            $customColor = $widgetData->styling->getColorForAggregation($aggregationId);
            if ($customColor !== null) {
                return $customColor;
            }
        }

        return $this->getDefaultColor($fallbackIndex);
    }

    public function getColorForSlice(string $sliceId, int $fallbackIndex = 0): string
    {
        $widgetData = $this->getWidgetData();

        // If widget has custom colors configured for this slice, use them
        if ($widgetData instanceof WidgetData && $widgetData->styling instanceof WidgetStylingData) {
            $customColor = $widgetData->styling->getColorForAggregation($sliceId);
            if ($customColor !== null) {
                return $customColor;
            }
        }

        return $this->getDefaultColor($fallbackIndex);
    }

    protected function getDefaultColor(int $index): string
    {
        return $this->getDefaultColorPalette()[$index % count($this->getDefaultColorPalette())];
    }

    protected function getDefaultColorPalette(): array
    {
        static $palette = null;

        if ($palette !== null) {
            return $palette;
        }

        // Get the primary color from the Filament panel
        $primaryColor = null;

        try {
            $panel = Filament::getCurrentOrDefaultPanel();
            $panelColors = $panel->getColors();
            $primaryColor = $panelColors['primary'] ?? null;
        } catch (Throwable) {
            // Panel not available (e.g., in tests)
        }

        // Fallback to blue if no primary color is set
        $primaryColor ??= Color::Blue;

        // If primary color is a string (hex/rgb), generate a palette
        if (is_string($primaryColor)) {
            $primaryColor = Color::generatePalette($primaryColor);
        }

        // Get the base color (shade 500) and extract its hue
        $baseColor = $primaryColor[500] ?? $primaryColor[400] ?? reset($primaryColor);
        $baseOklch = Color::convertToOklch(Color::convertToRgb($baseColor));

        // Parse the OKLCH values to get the hue
        [,, $baseHue] = sscanf($baseOklch, 'oklch(%f %f %f)');

        // Generate a harmonious color palette with hue rotations
        // Using analogous and complementary colors for visual variety
        $hueOffsets = [
            0,      // Primary
            30,     // Analogous +
            -30,    // Analogous -
            180,    // Complementary
            60,     // Triadic +
            -60,    // Triadic -
            120,    // Triadic opposite +
            150,    // Split complementary +
        ];

        $palette = [];
        foreach ($hueOffsets as $offset) {
            $newHue = fmod($baseHue + $offset + 360, 360);
            // Use consistent lightness (0.65) and chroma (0.18) for vibrant, visible colors
            $palette[] = Color::convertToRgb("oklch(0.65 0.18 {$newHue})");
        }

        return $palette;
    }

    public function getColor(): string
    {
        return 'primary'; // Use primary color as default
    }

    public function getDescription(): string | Htmlable | null
    {
        return null; // No description by default
    }

    protected function getFilters(): ?array
    {
        return null; // No filters by default
    }

    public function isCollapsible(): bool
    {
        return false; // Not collapsible by default
    }

    public function getPollingInterval(): ?string
    {
        $widgetData = $this->getWidgetData();
        $interval = $widgetData?->configuration->refreshInterval;

        return ($interval && $interval !== 0) ? "{$interval}s" : null;
    }

    #[On('report-data-updated')]
    public function refreshWidgetData(int $reportId): void
    {
        $summary = $this->getSummary();

        if ($summary?->custom_report_id === $reportId) {
            $this->cachedData = null;
        }
    }

    protected function getCachedData(): array
    {
        return $this->cachedData ??= $this->getData();
    }

    protected function getMaxHeight(): ?string
    {
        $widgetData = $this->getWidgetData();

        return $widgetData?->configuration->getHeightValue();
    }

    public static function canView(): bool
    {
        return true; // Always viewable
    }

    public function getDataLensWidgetId(): ?string
    {
        return $this->widgetId ? str_replace('_', '-', $this->widgetId) : null;
    }

    public function getFooter(): ?string
    {
        return null; // No footer by default
    }

    public function getHeaderActions(): array
    {
        return []; // No header actions by default
    }

    public function getFooterActions(): array
    {
        return []; // No footer actions by default
    }

    protected function buildCustomAxisChartData(Collection $data, $groupColumns, $aggregations, $configuration): array
    {
        $xAxisField = $configuration->xAxisField;
        $yAxisFields = $configuration->getYAxisFields(); // NEW: Get array of Y-axis fields (with backward compat)

        if (! $xAxisField || empty($yAxisFields)) {
            // Fall back to default behavior if axis fields are not properly configured
            return $this->buildGroupedChartData($data, $groupColumns, $aggregations);
        }

        // Check if all Y-axis fields are aggregations
        $allAreAggregations = collect($yAxisFields)->every(
            fn ($fieldId): bool => $aggregations->toCollection()->contains(fn ($agg): bool => $agg->id === $fieldId)
        );

        // If we have multiple aggregations, use the new multi-metric builder
        if (count($yAxisFields) > 1 && $allAreAggregations) {
            return $this->buildMultiMetricChart($data, $groupColumns, $aggregations, $xAxisField, $yAxisFields);
        }

        // Single metric: use legacy behavior for backward compatibility
        $yAxisField = $yAxisFields[0];

        // Get unique raw values and create corresponding formatted labels from X-axis field
        $rawValues = $data->pluck($xAxisField)
            ->unique()
            ->sort()
            ->values()
            ->toArray();

        $labels = collect($rawValues)
            ->map(fn ($value): string => $this->formatLabel($value, $xAxisField, $groupColumns))
            ->toArray();

        // Determine if Y-axis field is an aggregation or grouping column
        $isAggregationField = $aggregations->toCollection()->contains(fn ($agg): bool => $agg->id === $yAxisField);

        if ($isAggregationField) {
            return $this->buildAggregationAxisChart($data, $labels, $rawValues, $xAxisField, $yAxisField, $aggregations);
        }

        return $this->buildGroupingAxisChart($data, $labels, $rawValues, $xAxisField, $yAxisField);
    }

    protected function buildAggregationAxisChart(Collection $data, array $labels, array $rawValues, string $xAxisField, string $yAxisField, $aggregations): array
    {
        // Find the aggregation being used for Y-axis
        $aggregation = $aggregations->toCollection()->first(fn ($agg): bool => $agg->id === $yAxisField);

        $datasetData = [];
        foreach ($rawValues as $rawValue) {
            $row = $data->first(function (array $item) use ($xAxisField, $rawValue): bool {
                $itemValue = $item[$xAxisField] ?? null;

                return $itemValue === $rawValue;
            });

            $datasetData[] = is_array($row) ? ($row[$yAxisField] ?? 0) : 0;
        }

        $chartType = $this->getType();
        $isPieOrDoughnut = in_array($chartType, ['pie', 'doughnut']);

        // For pie/doughnut charts: each slice needs its own color (array)
        // For line/bar charts: single color for entire dataset (string)
        if ($isPieOrDoughnut) {
            $backgroundColor = array_map(fn (int $i): string => $this->getColorForSlice('slice_' . $i, $i), range(0, count($datasetData) - 1));
            $borderColor = $backgroundColor;
        } else {
            $backgroundColor = $this->getColorForAggregation($yAxisField, 0);
            $borderColor = $backgroundColor;
        }

        $dataset = [
            'label' => $aggregation?->label ?? 'Values',
            'data' => $datasetData,
            'backgroundColor' => $backgroundColor,
            'borderColor' => $isPieOrDoughnut ? '#ffffff' : $borderColor,
            'borderWidth' => $isPieOrDoughnut ? 1 : 2,
            'tension' => 0.4,
        ];

        if ($isPieOrDoughnut) {
            $dataset['spacing'] = 1;
            $dataset['borderRadius'] = 2;
        }

        // Add point colors for line charts
        if ($chartType === 'line') {
            $dataset['pointBackgroundColor'] = $backgroundColor;
            $dataset['pointBorderColor'] = $backgroundColor;
            $dataset['pointHoverBackgroundColor'] = $backgroundColor;
            $dataset['pointHoverBorderColor'] = $backgroundColor;
        }

        return [
            'datasets' => [$dataset],
            'labels' => $labels,
        ];
    }

    protected function buildGroupingAxisChart(Collection $data, array $labels, array $rawValues, string $xAxisField, string $yAxisField): array
    {
        // For grouping fields as Y-axis, we might need to count occurrences or use direct values
        $datasetData = [];

        foreach ($rawValues as $rawValue) {
            $row = $data->first(function (array $item) use ($xAxisField, $rawValue): bool {
                $itemValue = $item[$xAxisField] ?? null;

                return $itemValue === $rawValue;
            });

            $value = is_array($row) ? ($row[$yAxisField] ?? 0) : 0;
            $datasetData[] = is_numeric($value) ? $value : 1; // Count if not numeric
        }

        $chartType = $this->getType();
        $isPieOrDoughnut = in_array($chartType, ['pie', 'doughnut']);

        // For pie/doughnut charts: each slice needs its own color (array)
        // For line/bar charts: single color for entire dataset (string)
        if ($isPieOrDoughnut) {
            $backgroundColor = array_map(fn (int $i): string => $this->getColorForSlice('slice_' . $i, $i), range(0, count($datasetData) - 1));
            $borderColor = $backgroundColor;
        } else {
            $backgroundColor = $this->getColorForAggregation($yAxisField, 0);
            $borderColor = $backgroundColor;
        }

        $dataset = [
            'label' => $this->formatColumnName($yAxisField),
            'data' => $datasetData,
            'backgroundColor' => $backgroundColor,
            'borderColor' => $isPieOrDoughnut ? '#ffffff' : $borderColor,
            'borderWidth' => $isPieOrDoughnut ? 1 : 2,
            'tension' => 0.4,
        ];

        if ($isPieOrDoughnut) {
            $dataset['spacing'] = 1;
            $dataset['borderRadius'] = 2;
        }

        // Add point colors for line charts
        if ($chartType === 'line') {
            $dataset['pointBackgroundColor'] = $backgroundColor;
            $dataset['pointBorderColor'] = $backgroundColor;
            $dataset['pointHoverBackgroundColor'] = $backgroundColor;
            $dataset['pointHoverBorderColor'] = $backgroundColor;
        }

        return [
            'datasets' => [$dataset],
            'labels' => $labels,
        ];
    }

    protected function buildMultiMetricChart(Collection $data, $groupColumns, $aggregations, string $xAxisField, array $yAxisFields): array
    {
        // Get X-axis labels (formatted with custom date formats)
        $rawValues = $data->pluck($xAxisField)
            ->unique()
            ->sort()
            ->values()
            ->toArray();

        $labels = collect($rawValues)
            ->map(fn ($value): string => $this->formatLabel($value, $xAxisField, $groupColumns))
            ->toArray();

        $chartType = $this->getType();
        $isPieOrDoughnut = in_array($chartType, ['pie', 'doughnut']);

        // Create ONE dataset per selected aggregation
        $datasets = [];

        foreach ($yAxisFields as $index => $aggId) {
            // Find the aggregation configuration
            $aggregation = $aggregations->toCollection()
                ->first(fn ($agg): bool => $agg->id === $aggId);

            if (! $aggregation) {
                continue;
            }

            // Build data points for this metric
            $datasetData = [];
            foreach ($rawValues as $rawValue) {
                $row = $data->first(function (array $item) use ($xAxisField, $rawValue): bool {
                    $itemValue = $item[$xAxisField] ?? null;

                    return $itemValue === $rawValue;
                });

                $datasetData[] = is_array($row) ? ($row[$aggId] ?? 0) : 0;
            }

            // Apply colors and styling
            if ($isPieOrDoughnut) {
                // For pie/doughnut: each slice needs its own color
                $backgroundColor = array_map(
                    fn (int $i): string => $this->getColorForSlice('slice_' . $i, $i),
                    range(0, count($datasetData) - 1)
                );
                $borderColor = $backgroundColor;
            } else {
                // For line/bar: single color for entire dataset
                $backgroundColor = $this->getColorForAggregation($aggId, $index);
                $borderColor = $backgroundColor;
            }

            $dataset = [
                'label' => $aggregation->label,
                'data' => $datasetData,
                'backgroundColor' => $backgroundColor,
                'borderColor' => $isPieOrDoughnut ? '#ffffff' : $borderColor,
                'borderWidth' => $isPieOrDoughnut ? 3 : 2,
                'tension' => 0.4,
            ];

            if ($isPieOrDoughnut) {
                $dataset['spacing'] = 1;
                $dataset['borderRadius'] = 2;
            }

            // Add point colors for line charts
            if ($chartType === 'line') {
                $dataset['pointBackgroundColor'] = $backgroundColor;
                $dataset['pointBorderColor'] = $backgroundColor;
                $dataset['pointHoverBackgroundColor'] = $backgroundColor;
                $dataset['pointHoverBorderColor'] = $backgroundColor;
            }

            $datasets[] = $dataset;
        }

        return [
            'datasets' => $datasets,
            'labels' => $labels,
        ];
    }

    protected function formatColumnName(string $columnName): string
    {
        return ucfirst(str_replace(['_', '.'], ' ', $columnName));
    }

    public function getOptions(): array | RawJs | null
    {
        $widgetData = $this->getWidgetData();
        $chartType = $this->getType();
        $isPieOrDoughnut = in_array($chartType, ['pie', 'doughnut']);

        // For pie/doughnut charts, return RawJs to support callback functions
        if ($isPieOrDoughnut) {
            $showLegend = $widgetData?->configuration->showLegend ?? true;
            $animationDuration = ($widgetData?->configuration->enableAnimations ?? true) ? 1000 : 0;
            $showLegendJs = $showLegend ? 'true' : 'false';

            return RawJs::make(<<<JS
                {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            display: {$showLegendJs},
                            position: 'bottom',
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    const label = context.label || '';
                                    const value = context.parsed || 0;
                                    const dataset = context.dataset.data;
                                    const total = dataset.reduce((acc, val) => acc + val, 0);
                                    const percentage = total > 0 ? ((value / total) * 100).toFixed(1) : 0;
                                    return label + ': ' + value.toLocaleString() + ' (' + percentage + '%)';
                                }
                            }
                        }
                    },
                    animation: {
                        duration: {$animationDuration}
                    }
                }
            JS);
        }

        $baseOptions = [
            'responsive' => true,
            'maintainAspectRatio' => false,
            'plugins' => [
                'legend' => [
                    'display' => $widgetData?->configuration->showLegend ?? true,
                    'position' => 'bottom',
                ],
            ],
            'animation' => [
                'duration' => ($widgetData?->configuration->enableAnimations ?? true) ? 1000 : 0,
            ],
        ];

        if ($widgetData instanceof WidgetData && in_array($chartType, ['line', 'bar'])) {
            $config = $widgetData->configuration;

            $yAxisConfig = [
                'type' => $config->yAxisType === 'auto' ? 'linear' : $config->yAxisType,
                'display' => true,
                'beginAtZero' => true,
                'title' => [
                    'display' => ! in_array($config->yAxisLabel, [null, '', '0'], true),
                    'text' => $config->yAxisLabel ?? '',
                ],
            ];

            if ($config->yAxisFormat !== null) {
                $ticksConfig = $this->buildYAxisTicksConfig($config);
                $yAxisConfig['ticks'] = $ticksConfig;
            }

            // Always use 'category' for x-axis since we format labels in PHP
            // The XAxisType::TIME setting controls PHP date formatting, not Chart.js scale type
            $xAxisScaleType = $config->getXAxisTypeEnum() === XAxisType::LINEAR ? 'linear' : 'category';

            $baseOptions['scales'] = [
                'x' => [
                    'type' => $xAxisScaleType,
                    'display' => true,
                    'title' => [
                        'display' => ! in_array($config->xAxisLabel, [null, '', '0'], true),
                        'text' => $config->xAxisLabel ?? '',
                    ],
                ],
                'y' => $yAxisConfig,
            ];
        }

        return $baseOptions;
    }

    protected function buildYAxisTicksConfig($config): array
    {
        $format = $config->getYAxisFormatEnum();
        $currency = $config->getCurrencySymbol();
        $decimals = $config->getYAxisDecimalPlaces();

        $ticksConfig = [];

        $ticksConfig['callback'] = match ($format) {
            YAxisFormat::NUMBER => $this->buildNumberCallback($decimals),
            YAxisFormat::NUMBER_THOUSANDS => $this->buildNumberThousandsCallback($decimals),
            YAxisFormat::NUMBER_MILLIONS => $this->buildNumberMillionsCallback($decimals),
            YAxisFormat::MONEY_FULL => $this->buildMoneyFullCallback($currency, $decimals),
            YAxisFormat::MONEY_THOUSANDS => $this->buildMoneyThousandsCallback($currency),
            YAxisFormat::MONEY_MILLIONS => $this->buildMoneyMillionsCallback($currency, $decimals),
            YAxisFormat::PERCENTAGE => $this->buildPercentageCallback($decimals),
        };

        return $ticksConfig;
    }

    protected function buildNumberCallback(int $decimals): array
    {
        return [
            'type' => 'number',
            'decimals' => $decimals,
        ];
    }

    protected function buildNumberThousandsCallback(int $decimals): array
    {
        return [
            'type' => 'number_thousands',
            'decimals' => $decimals,
        ];
    }

    protected function buildNumberMillionsCallback(int $decimals): array
    {
        return [
            'type' => 'number_millions',
            'decimals' => $decimals,
        ];
    }

    protected function buildMoneyFullCallback(string $currency, int $decimals): array
    {
        return [
            'type' => 'money_full',
            'currency' => $currency,
            'decimals' => $decimals,
        ];
    }

    protected function buildMoneyThousandsCallback(string $currency): array
    {
        return [
            'type' => 'money_thousands',
            'currency' => $currency,
        ];
    }

    protected function buildMoneyMillionsCallback(string $currency, int $decimals): array
    {
        return [
            'type' => 'money_millions',
            'currency' => $currency,
            'decimals' => $decimals,
        ];
    }

    protected function buildPercentageCallback(int $decimals): array
    {
        return [
            'type' => 'percentage',
            'decimals' => $decimals,
        ];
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

        $allowOwnDraft = ! $this instanceof DataLensChartWidget;

        return WidgetAuthorization::canViewSummary($summary, $allowOwnDraft) ? $summary : null;
    }

    protected function getWidgetData(): ?WidgetData
    {
        if ($this->widgetConfig === []) {
            return null;
        }

        return WidgetData::fromArray($this->widgetConfig);
    }

    protected function getSummaryData(): Collection
    {
        $summary = $this->getSummary();

        if (! $summary instanceof CustomReportSummary) {
            return collect();
        }

        return app(SummaryDataService::class)->getSummaryData($summary);
    }

    public function getColumnSpan(): int | string | array
    {
        // First check if columnSpan was passed as a property (for ViewRecord pages)
        if ($this->widgetColumnSpan !== null) {
            return $this->widgetColumnSpan;
        }

        if ($this->widgetConfig !== []) {
            try {
                $widgetData = WidgetData::from($this->widgetConfig);

                return $widgetData->configuration->getColumnSpanValue();
            } catch (Exception $e) {
                // Report the error for debugging while falling back to default
                report($e);
            }
        }

        return $this->columnSpan;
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
