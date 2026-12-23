<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets;

use Filament\CustomDashboardsPlugin\CustomDashboardsPlugin;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensChartWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensStatsWidget;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensSummaryTableWidget;

class WidgetServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Livewire::component(
            'padmission.data-lens.widgets.stats-overview-widget',
            StatsOverviewWidget::class
        );

        Livewire::component(
            'padmission.data-lens.widgets.chart-widget',
            ChartWidget::class
        );

        if (class_exists(CustomDashboardsPlugin::class)) {
            Livewire::component(
                'padmission.data-lens.widgets.custom-dashboards.stats',
                DataLensStatsWidget::class
            );

            Livewire::component(
                'padmission.data-lens.widgets.custom-dashboards.chart',
                DataLensChartWidget::class
            );

            Livewire::component(
                'padmission.data-lens.widgets.custom-dashboards.summary-table',
                DataLensSummaryTableWidget::class
            );

            Livewire::component(
                'padmission.data-lens.widgets.custom-dashboards.report-table',
                DataLensReportTableWidget::class
            );
        }
    }
}
