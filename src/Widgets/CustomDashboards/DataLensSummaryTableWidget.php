<?php

declare(strict_types=1);

namespace Padmission\DataLens\Widgets\CustomDashboards;

use Filament\CustomDashboardsPlugin\Enums\WidgetThumbnailImage;
use Filament\CustomDashboardsPlugin\Widgets\Concerns\InteractsWithCustomDashboards;
use Filament\Schemas\Schema;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Padmission\DataLens\Data\Summaries\SummaryData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\WidgetAuthorization;
use Padmission\DataLens\Widgets\CustomDashboards\Concerns\LoadsDataLensConfiguration;

class DataLensSummaryTableWidget extends Widget
{
    use InteractsWithCustomDashboards;
    use LoadsDataLensConfiguration;

    protected string $view = 'data-lens::widgets.custom-dashboards.summary-table';

    protected int | string | array $columnSpan = 'full';

    #[Locked]
    public ?int $summaryId = null;

    protected ?Collection $tableData = null;

    protected ?SummaryData $summaryData = null;

    public function mount(): void
    {
        $config = $this->dashboardWidget?->configuration;

        if (! $config instanceof DataLensDashboardWidgetConfiguration) {
            return;
        }

        $this->summaryId = $config->summary_id;
    }

    public static function getCustomDashboardLabel(): string
    {
        return 'Data Lens Summary Table';
    }

    public static function getCustomDashboardDescription(): ?string
    {
        return 'Display summary data from a Data Lens report as a table';
    }

    public static function getCustomDashboardThumbnailImage(): WidgetThumbnailImage | string
    {
        return WidgetThumbnailImage::Table;
    }

    public static function getCustomDashboardConfigurationModel(): ?string
    {
        return DataLensDashboardWidgetConfiguration::class;
    }

    public static function configureCustomDashboardConfigurationForm(Schema $schema): Schema
    {
        return $schema->schema([
            static::getReportSelectField(),
            static::getSummarySelectField(),
        ]);
    }

    public function getColumnSpan(): int | string | array
    {
        if ($this->dashboardWidget?->column_span) {
            return $this->dashboardWidget->column_span;
        }

        return $this->columnSpan;
    }

    protected function getSummary(): ?Model
    {
        if ($this->summaryId === null) {
            return null;
        }

        $summaryModel = DataLens::customReportSummaryModel();
        $summary = $summaryModel::query()
            ->whereDoesntHave('customReport', fn (Builder $reports): Builder => $reports->where('is_draft', true))
            ->find($this->summaryId);

        return ($summary instanceof CustomReportSummary && WidgetAuthorization::canViewSummary($summary))
            ? $summary
            : null;
    }

    protected function getSummaryData(): ?SummaryData
    {
        return $this->summaryData ??= $this->getSummary()?->getSummaryData();
    }

    public function getTableData(): Collection
    {
        if ($this->tableData instanceof Collection) {
            return $this->tableData;
        }

        $summary = $this->getSummary();

        if (! $summary instanceof Model) {
            return $this->tableData = collect();
        }

        return $this->tableData = app(SummaryDataService::class)->getSummaryData($summary);
    }

    /** @return array<array{key: string, label: string}> */
    public function getTableColumns(): array
    {
        $summaryData = $this->getSummaryData();

        if (! $summaryData instanceof SummaryData) {
            return [];
        }

        $columns = [];

        foreach ($summaryData->configuration->groupingColumns as $column) {
            $columns[] = [
                'key' => $column->fieldName,
                'label' => $column->getDisplayName(),
            ];
        }

        foreach ($summaryData->configuration->aggregations as $aggregation) {
            $columns[] = [
                'key' => $aggregation->id,
                'label' => $aggregation->label,
            ];
        }

        return $columns;
    }

    public function getHeading(): ?string
    {
        return $this->getSummary()?->name;
    }

    public function formatCellValue(string $key, mixed $value): string
    {
        if ($value === null) {
            return '-';
        }

        $summaryData = $this->getSummaryData();

        if (! $summaryData instanceof SummaryData) {
            return (string) $value;
        }

        foreach ($summaryData->configuration->aggregations as $aggregation) {
            if ($aggregation->id === $key) {
                return $aggregation->getDisplayValue($value);
            }
        }

        return (string) $value;
    }
}
