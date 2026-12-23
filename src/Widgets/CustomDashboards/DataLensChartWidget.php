<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets\CustomDashboards;

use Filament\CustomDashboardsPlugin\Enums\WidgetThumbnailImage;
use Filament\CustomDashboardsPlugin\Widgets\Concerns\InteractsWithCustomDashboards;
use Filament\Schemas\Schema;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Widgets\ChartWidget;
use Padmission\DataLens\Widgets\CustomDashboards\Concerns\LoadsDataLensConfiguration;

class DataLensChartWidget extends ChartWidget
{
    use InteractsWithCustomDashboards;
    use LoadsDataLensConfiguration;

    protected string $view = 'filament-widgets::chart-widget';

    public function mount(): void
    {
        $this->loadDataLensConfiguration(WidgetType::CHART);

        parent::mount();
    }

    public function getPollingInterval(): ?string
    {
        return $this->getCustomDashboardPollingInterval() ?? parent::getPollingInterval();
    }

    public static function getCustomDashboardLabel(): string
    {
        return 'Data Lens Chart';
    }

    public static function getCustomDashboardDescription(): ?string
    {
        return 'Display a chart from a Data Lens report summary';
    }

    public static function getCustomDashboardThumbnailImage(): WidgetThumbnailImage | string
    {
        return WidgetThumbnailImage::LineChart;
    }

    public static function getCustomDashboardConfigurationModel(): ?string
    {
        return DataLensDashboardWidgetConfiguration::class;
    }

    public static function configureCustomDashboardConfigurationForm(Schema $schema): Schema
    {
        return $schema->schema([
            static::getReportSelectField(),
            static::getSummarySelectField(WidgetType::CHART),
            static::getWidgetSelectField(WidgetType::CHART),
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
