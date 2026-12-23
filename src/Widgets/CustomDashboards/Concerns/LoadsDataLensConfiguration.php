<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets\CustomDashboards\Concerns;

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Support\WidgetAuthorization;

trait LoadsDataLensConfiguration
{
    /**
     * Custom Dashboards 1.7 added a per-placement polling interval. Its trait method is protected,
     * which would clash with the public getPollingInterval() our Chart and Stats base widgets declare,
     * so those widgets override it and use this instead. It mirrors the plugin's own conversion
     * (nullable integer seconds, null meaning no polling). The attribute-presence check stands in for
     * the plugin's internal migration check, so this also works on 1.6 (no column) and before the
     * 1.7 migration has run.
     */
    protected function getCustomDashboardPollingInterval(): ?string
    {
        $dashboardWidget = $this->dashboardWidget;

        if ($dashboardWidget === null || ! array_key_exists('polling_interval', $dashboardWidget->getAttributes())) {
            return null;
        }

        $pollingInterval = $dashboardWidget->getAttributeValue('polling_interval');

        return ($pollingInterval === null) ? null : "{$pollingInterval}s";
    }

    protected function loadDataLensConfiguration(?WidgetType $filterType = null): void
    {
        $config = $this->dashboardWidget?->configuration;

        if (! $config instanceof DataLensDashboardWidgetConfiguration) {
            return;
        }

        /** @var CustomReportSummary|null $summary */
        $summary = $config->summary;

        if (! WidgetAuthorization::canViewSummary($summary)) {
            return;
        }

        $this->summaryId = $config->summary_id;

        if ($config->widget_id === null || $config->summary_id === null) {
            return;
        }

        $widgets = $summary->getWidgets();

        foreach ($widgets as $widget) {
            if (! $widget instanceof WidgetData) {
                continue;
            }

            if ($widget->id !== $config->widget_id) {
                continue;
            }

            if ($filterType instanceof WidgetType && $widget->type !== $filterType) {
                continue;
            }

            $this->widgetConfig = $widget->toArray();
            $this->widgetId = $config->widget_id;

            break;
        }
    }

    protected static function getReportSelectField(bool $requireSummaries = true): Select
    {
        $reportModel = DataLens::customReportModel();

        return Select::make('custom_report_id')
            ->label('Data Lens Report')
            ->options(fn (): array => WidgetAuthorization::scopeAccessibleReports($reportModel::query())
                ->when($requireSummaries, fn ($query) => $query->has('summaries'))
                ->get()
                ->filter(fn (CustomReport $report): bool => WidgetAuthorization::canViewReport($report))
                ->pluck('name', 'id')
                ->toArray())
            ->required()
            ->live()
            ->searchable();
    }

    /**
     * @param  Builder<CustomReportSummary>  $summaries
     * @return Builder<CustomReportSummary>
     */
    protected static function withoutDraftReports(Builder $summaries): Builder
    {
        return $summaries->whereDoesntHave('customReport', fn (Builder $reports): Builder => $reports->where('is_draft', true));
    }

    protected static function getSummarySelectField(?WidgetType $filterType = null): Select
    {
        $summaryModel = DataLens::customReportSummaryModel();

        return Select::make('summary_id')
            ->label('Summary')
            ->options(function (Get $get) use ($summaryModel, $filterType): array {
                $reportId = $get('custom_report_id');

                if (! $reportId) {
                    return [];
                }

                $reportModel = DataLens::customReportModel();
                $report = WidgetAuthorization::scopeAccessibleReports($reportModel::query())->find($reportId);

                if (! WidgetAuthorization::canViewReport($report)) {
                    return [];
                }

                $query = static::withoutDraftReports($summaryModel::query())->where('custom_report_id', $reportId);

                if (! $filterType instanceof WidgetType) {
                    return $query->pluck('name', 'id')->toArray();
                }

                return $query->get()
                    ->filter(function ($summary) use ($filterType): bool {
                        foreach ($summary->getWidgets() as $widget) {
                            if (! $widget instanceof WidgetData) {
                                continue;
                            }

                            if ($widget->type === $filterType && $widget->isActive) {
                                return true;
                            }
                        }

                        return false;
                    })
                    ->pluck('name', 'id')
                    ->toArray();
            })
            ->required()
            ->live()
            ->searchable()
            ->visible(fn (Get $get): bool => filled($get('custom_report_id')));
    }

    protected static function getWidgetSelectField(WidgetType $type): Select
    {
        $summaryModel = DataLens::customReportSummaryModel();

        return Select::make('widget_id')
            ->label('Widget')
            ->options(function (Get $get) use ($summaryModel, $type): array {
                $summaryId = $get('summary_id');

                if (! $summaryId) {
                    return [];
                }

                $reportId = $get('custom_report_id');

                $summary = static::withoutDraftReports($summaryModel::query())
                    ->whereKey($summaryId)
                    ->when($reportId, fn ($query) => $query->where('custom_report_id', $reportId))
                    ->first();

                if (! $summary || ! WidgetAuthorization::canViewSummary($summary)) {
                    return [];
                }

                $widgets = $summary->getWidgets();
                $options = [];

                foreach ($widgets as $widget) {
                    if (! $widget instanceof WidgetData) {
                        continue;
                    }

                    if ($widget->type !== $type) {
                        continue;
                    }
                    if (! $widget->isActive) {
                        continue;
                    }

                    $options[$widget->id] = $widget->title ?: $widget->id;
                }

                return $options;
            })
            ->required()
            ->searchable()
            ->visible(fn (Get $get): bool => filled($get('summary_id')));
    }
}
