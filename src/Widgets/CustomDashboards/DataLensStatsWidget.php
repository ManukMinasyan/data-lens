<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets\CustomDashboards;

use Filament\CustomDashboardsPlugin\Enums\WidgetThumbnailImage;
use Filament\CustomDashboardsPlugin\Widgets\Concerns\InteractsWithCustomDashboards;
use Filament\Schemas\Schema;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Widgets\CustomDashboards\Concerns\LoadsDataLensConfiguration;
use Padmission\DataLens\Widgets\StatsOverviewWidget;

class DataLensStatsWidget extends StatsOverviewWidget
{
    use InteractsWithCustomDashboards;
    use LoadsDataLensConfiguration;

    public function mount(): void
    {
        $this->loadDataLensConfiguration(WidgetType::STATS_OVERVIEW);
    }

    public function getPollingInterval(): ?string
    {
        return $this->getCustomDashboardPollingInterval() ?? parent::getPollingInterval();
    }

    public static function getCustomDashboardLabel(): string
    {
        return 'Data Lens Stats';
    }

    public static function getCustomDashboardDescription(): ?string
    {
        return 'Display statistics from a Data Lens report summary';
    }

    public static function getCustomDashboardThumbnailImage(): WidgetThumbnailImage | string
    {
        return WidgetThumbnailImage::StatsOverview;
    }

    public static function getCustomDashboardConfigurationModel(): ?string
    {
        return DataLensDashboardWidgetConfiguration::class;
    }

    public static function configureCustomDashboardConfigurationForm(Schema $schema): Schema
    {
        return $schema->schema([
            static::getReportSelectField(),
            static::getSummarySelectField(WidgetType::STATS_OVERVIEW),
            static::getWidgetSelectField(WidgetType::STATS_OVERVIEW),
        ]);
    }

    public function getColumnSpan(): int | string | array
    {
        if ($this->dashboardWidget?->column_span) {
            return $this->dashboardWidget->column_span;
        }

        return parent::getColumnSpan();
    }
}
