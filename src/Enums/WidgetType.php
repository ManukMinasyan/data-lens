<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum WidgetType: string
{
    case STATS_OVERVIEW = 'stats_overview';
    case CHART = 'chart';

    public function getLabel(): string
    {
        return match ($this) {
            self::STATS_OVERVIEW => __('data-lens::data-lens.enums.widget_type.stats_overview'),
            self::CHART => __('data-lens::data-lens.enums.widget_type.chart'),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::STATS_OVERVIEW => __('data-lens::data-lens.enums.widget_type.stats_overview_description'),
            self::CHART => __('data-lens::data-lens.enums.widget_type.chart_description'),
        };
    }

    public function getIcon(): string
    {
        return match ($this) {
            self::STATS_OVERVIEW => 'heroicon-o-adjustments-horizontal',
            self::CHART => 'heroicon-o-chart-bar',
        };
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $type): array => [
            $type->value => $type->getLabel(),
        ])->toArray();
    }
}
