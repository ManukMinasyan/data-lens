<?php

declare(strict_types=1);

/*
 * The Custom Dashboards plugin is a licensed package that is not installed in CI. These stubs mirror
 * the 1.7 API surface the Data Lens widgets depend on (notably the protected getPollingInterval()),
 * and are skipped when the real plugin is installed.
 */

namespace Filament\CustomDashboardsPlugin\Enums {
    if (! enum_exists(WidgetThumbnailImage::class)) {
        enum WidgetThumbnailImage: string
        {
            case LineChart = 'line_chart';
            case StatsOverview = 'stats_overview';
            case Table = 'table';
        }
    }
}

namespace Filament\CustomDashboardsPlugin\Widgets\Concerns {
    use Illuminate\Database\Eloquent\Model;

    if (! trait_exists(InteractsWithCustomDashboards::class)) {
        trait InteractsWithCustomDashboards
        {
            public ?Model $dashboardWidget = null;

            protected function getPollingInterval(): ?string
            {
                return null;
            }
        }
    }
}
