<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Exception;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Widgets\ChartWidget;
use Padmission\DataLens\Widgets\StatsOverviewWidget;

class WidgetService
{
    public static function getAvailablePlacements(): array
    {
        return [
            'report_header' => __('data-lens::data-lens.widgets.report_header'),
            'report_footer' => __('data-lens::data-lens.widgets.report_footer'),
            'summary_header' => __('data-lens::data-lens.widgets.summary_header'),
            'summary_footer' => __('data-lens::data-lens.widgets.summary_footer'),
        ];
    }

    public static function getWidgetClassFromType(string $type): string
    {
        return match ($type) {
            'stats_overview' => StatsOverviewWidget::class,
            'chart' => ChartWidget::class,
            default => StatsOverviewWidget::class,
        };
    }

    public static function createWidgetConfiguration(CustomReportSummary $summary, WidgetData $widgetData): array
    {
        self::getWidgetClassFromType($widgetData->type->value);

        return [
            'summaryId' => $summary->id,
            'widgetId' => $widgetData->id,
            'widgetConfig' => $widgetData->toArray(),
        ];
    }

    public static function createWidgetInstance(CustomReportSummary $summary, WidgetData $widgetData)
    {
        $widgetClass = self::getWidgetClassFromType($widgetData->type->value);
        $properties = self::createWidgetConfiguration($summary, $widgetData);
        $columnSpan = self::calculateColumnSpan($widgetData);

        // Add columnSpan to properties so it can be accessed in getColumnSpan()
        $properties['widgetColumnSpan'] = $columnSpan;

        return $widgetClass::make($properties);
    }

    public static function createLivewireComponent(CustomReportSummary $summary, WidgetData $widgetData): Livewire
    {
        $widgetClass = self::getWidgetClassFromType($widgetData->type->value);
        $properties = self::createWidgetConfiguration($summary, $widgetData);
        $columnSpan = self::calculateColumnSpan($widgetData);

        return Livewire::make($widgetClass, $properties)
            ->key('widget-' . $widgetData->id)
            ->columnSpan($columnSpan);
    }

    public static function calculateColumnSpan(WidgetData $widgetData): int
    {
        return match ($widgetData->configuration->columnSpan) {
            '1' => 3,     // Quarter width - 3/12 columns
            '2' => 6,     // Half width - 6/12 columns
            '3' => 9,     // Three quarter width - 9/12 columns
            'full' => 12, // Full width - 12/12 columns
            default => 6, // Default to half width
        };
    }

    public static function filterWidgetsByPlacements(CustomReportSummary $summary, array $placements): array
    {
        $widgets = [];
        $allWidgets = $summary->getWidgets();

        foreach ($allWidgets->widgets as $widgetData) {
            if (! $widgetData->isActive) {
                continue;
            }
            if (! in_array($widgetData->placement, $placements)) {
                continue;
            }

            try {
                $widgets[] = self::createWidgetInstance($summary, $widgetData);
            } catch (Exception $e) {
                // Skip invalid widgets but report the error
                report($e);

                continue;
            }
        }

        return $widgets;
    }

    public static function filterWidgetsAsComponents(CustomReportSummary $summary, array $placements): array
    {
        $components = [];
        $allWidgets = $summary->getWidgets();

        foreach ($allWidgets->widgets as $widgetData) {
            if (! $widgetData->isActive) {
                continue;
            }
            if (! in_array($widgetData->placement, $placements)) {
                continue;
            }

            try {
                $components[] = self::createLivewireComponent($summary, $widgetData);
            } catch (Exception $e) {
                // Skip invalid widgets but report the error
                report($e);

                continue;
            }
        }

        return $components;
    }

    public static function createWidgetGrid(array $components, int $columns = 12): ?Grid
    {
        if ($components === []) {
            return null;
        }

        return Grid::make($columns)
            ->columnSpanFull()
            ->schema($components);
    }

    public static function isMainPagePlacement(string $placement): bool
    {
        return in_array($placement, ['report_header', 'report_footer']);
    }

    public static function isSummaryPlacement(string $placement): bool
    {
        return in_array($placement, ['summary_header', 'summary_footer']);
    }

    public static function getMainPagePlacements(): array
    {
        return ['report_header', 'report_footer'];
    }

    public static function getSummaryPlacements(): array
    {
        return ['summary_header', 'summary_footer'];
    }

    public static function getAllSummaryContextPlacements(): array
    {
        return array_merge(
            self::getMainPagePlacements(),
            self::getSummaryPlacements()
        );
    }
}
