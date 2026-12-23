<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\RelationManagers;

use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager as BaseRelationManager;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Padmission\DataLens\Data\Summaries\ProcessingHintsData;
use Padmission\DataLens\Data\Widgets\WidgetConfigurationData;
use Padmission\DataLens\Data\Widgets\WidgetData;
use Padmission\DataLens\Data\Widgets\WidgetStylingData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Exceptions\MissingTenantException;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Resources\CustomReportResource\Schemas\SummaryForm;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Services\WidgetService;
use Padmission\DataLens\Support\Utils;

class SummaryRelationManager extends BaseRelationManager
{
    protected static string $relationship = 'summaries';

    #[Locked]
    public ?CustomReportSummary $summaryRecord = null;

    #[Locked]
    public ?int $summaryId = null;

    protected static array $summaryRegistry = [];

    protected static int $registryIndex = 0;

    protected $listeners = [
        'refresh' => '$refresh',
    ];

    // Simple pagination state management
    public $currentPage = 1;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return parent::canViewForRecord($ownerRecord, $pageClass)
            && CustomReportResource::canView($ownerRecord);
    }

    public function mount(): void
    {
        parent::mount();

        // Initialize page from URL
        if (request()->has('page')) {
            $this->currentPage = (int) request()->get('page', 1);
        }
    }

    // Livewire pagination methods
    public function gotoPage($page, $pageName = 'page'): void
    {
        $this->currentPage = (int) $page;
        $this->resetTable();
    }

    public function nextPage($pageName = 'page'): void
    {
        $this->currentPage += 1;
        $this->resetTable();
    }

    public function previousPage($pageName = 'page'): void
    {
        $this->currentPage = max(1, $this->currentPage - 1);
        $this->resetTable();
    }

    public function getTableRecordsPerPageSelectOptions(): array
    {
        return [10, 25, 50];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('data-lens::data-lens.summaries.title');
    }

    public static function registerSummary(Model $ownerRecord, CustomReportSummary $summary): void
    {
        $key = $ownerRecord->getKey() . '_' . $summary->id;
        static::$summaryRegistry[$key] = $summary->name;
    }

    public static function getTabComponent(Model $ownerRecord, string $pageClass): Tab
    {
        $summaryName = static::getNextRegisteredSummaryName($ownerRecord);

        return Tab::make(in_array($summaryName, [null, '', '0'], true) ? __('data-lens::data-lens.summaries.title') : $summaryName)
            ->icon('heroicon-o-table-cells');
    }

    protected static function getNextRegisteredSummaryName(Model $ownerRecord): ?string
    {
        $ownerKey = $ownerRecord->getKey();
        $availableNames = [];

        foreach (static::$summaryRegistry as $key => $name) {
            if (str_starts_with((string) $key, $ownerKey . '_')) {
                $availableNames[] = $name;
            }
        }

        if ($availableNames !== []) {
            $index = static::$registryIndex % count($availableNames);
            static::$registryIndex++;

            return $availableNames[$index];
        }

        return null;
    }

    public static function clearRegistry(): void
    {
        static::$summaryRegistry = [];
        static::$registryIndex = 0;
    }

    public function getTableHeading(): ?string
    {
        return $this->summaryRecord?->name ?? __('data-lens::data-lens.summaries.title');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->required(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        $components = [
            $this->getTabsContentComponent(),
            RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_BEFORE),
        ];

        // Add header widgets for summary tabs
        $headerGrid = $this->createSummaryWidgetGrid('header');
        if ($headerGrid instanceof Grid) {
            $components[] = $headerGrid;
        }

        $components[] = EmbeddedTable::make();

        // Add footer widgets for summary tabs
        $footerGrid = $this->createSummaryWidgetGrid('footer');
        if ($footerGrid instanceof Grid) {
            $components[] = $footerGrid;
        }

        $components[] = RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_AFTER);

        return $schema->components($components);
    }

    public function table(Table $table): Table
    {
        return $this->summaryDataTable($table);
    }

    protected function summaryDataTable(Table $table): Table
    {
        $summaryDataService = app(SummaryDataService::class);

        return $table
            ->deferLoading()
            ->records(function (int $page, int $recordsPerPage, ?string $search = null, ?string $sortColumn = null, ?string $sortDirection = null) use ($summaryDataService): LengthAwarePaginator {
                try {
                    // Fix: Use simple page state
                    $actualPage = $this->currentPage;

                    // Apply default sort if no sort is specified
                    if ($sortColumn === null) {
                        $sortColumn = $this->getDefaultSortColumn();
                        $sortDirection = 'asc';
                    }

                    return $summaryDataService->getPaginatedSummaryData(
                        $this->summaryRecord,
                        $actualPage, // Use correct page parameter
                        $recordsPerPage,
                        $sortColumn,
                        $sortDirection,
                        $search
                    );
                } catch (Exception $e) {
                    if (! $e instanceof MissingTenantException) {
                        report($e);
                    }

                    Notification::make()
                        ->title(__('data-lens::data-lens.summaries.errors.generation_failed'))
                        ->body(__($e instanceof MissingTenantException
                            ? 'data-lens::data-lens.summaries.errors.no_tenant_message'
                            : 'data-lens::data-lens.summaries.errors.generation_failed_message'))
                        ->danger()
                        ->persistent()
                        ->send();

                    return new LengthAwarePaginator(
                        items: collect(),
                        total: 0,
                        perPage: $recordsPerPage,
                        currentPage: $actualPage,
                        options: ['path' => request()->url()]
                    );
                }
            })
            ->columns($this->buildSummaryColumns($this->summaryRecord))
            ->defaultSort($this->getDefaultSortColumn())
            ->headerActions($this->getTableHeaderActions())
            ->paginated([10, 25, 50])
            ->searchable()
            ->recordAction(null)
            ->recordUrl(null);
    }

    protected function getDefaultSortColumn(): ?string
    {
        $config = $this->summaryRecord?->configuration;
        $groupColumns = $config['grouping']['columns'] ?? [];

        if (empty($groupColumns)) {
            return null;
        }

        $firstColumn = is_array($groupColumns[0]) ? $groupColumns[0]['field_name'] : $groupColumns[0];
        // Normalize to canonical format for backward compatibility with configs using either '::' or '__'
        $firstColumn = ModelService::normalizeCustomFieldName((string) $firstColumn);

        // Replace '::' first to avoid conflict with Filament's sort delimiter
        $safeKey = str_replace('::', '__', $firstColumn);

        return str_replace('.', '_', $safeKey);
    }

    protected function buildSummaryColumns(CustomReportSummary $summary): array
    {
        $config = $summary->configuration;
        $groupColumns = $this->buildGroupByColumns($config['grouping']['columns'] ?? [], $summary);
        $aggregationColumns = $this->buildAggregationColumns($config['aggregations'] ?? []);

        return array_merge($groupColumns, $aggregationColumns);
    }

    protected function buildGroupByColumns(array $groupingColumns, CustomReportSummary $summary): array
    {
        // Get proper labels from the parent report
        // Note: availableColumns keys use '::' format (storage format)
        $availableColumns = $this->getAvailableColumnsForReport($summary->customReport);

        return collect($groupingColumns)->map(function ($column) use ($availableColumns): TextColumn {
            $fieldName = is_array($column) ? $column['field_name'] : $column;
            // Normalize to canonical format for backward compatibility with configs using either '::' or '__'
            $fieldName = ModelService::normalizeCustomFieldName((string) $fieldName);
            // Replace '::' first to avoid conflict with Filament's sort delimiter
            $safeKey = str_replace('::', '__', $fieldName);
            $safeKey = str_replace('.', '_', $safeKey);

            // Use the proper label from report columns
            // availableColumns keys use '::' format, so lookup by normalized fieldName (storage format)
            // Fall back to formatted field name without 'custom_fields::' prefix (handles both direct and relationship custom fields)
            $cleanFieldName = preg_replace('/\.?custom_fields::/', '', $fieldName);
            $label = $availableColumns[$fieldName]
                ?? $availableColumns[str_replace('\\', '__', $fieldName)]
                ?? ucfirst(str_replace(['_', '.'], ' ', $cleanFieldName));

            $textColumn = TextColumn::make($safeKey)
                ->label($label)
                ->sortable();

            // Apply custom formatting using the full formatting service
            if (is_array($column) && ! empty($column['type'])) {
                $this->applyGroupColumnFormattingWithService($textColumn, $column);
            }

            return $textColumn;
        })->toArray();
    }

    protected function applyGroupColumnFormattingWithService(TextColumn $column, array $columnConfig): void
    {
        $type = $columnConfig['type'] ?? ColumnType::TEXT->value;
        $format = $columnConfig['format'] ?? [];
        $groupBy = $columnConfig['group_by'] ?? null;

        // Convert string type to ColumnType if needed
        if (is_string($type)) {
            $type = ColumnType::from($type);
        }

        // Apply base type formatting ONLY if not grouped by date period
        // Grouped dates (Y-W, Y-m, Y) are already formatted strings, not parseable dates
        if (empty($groupBy)) {
            match ($type) {
                ColumnType::DATE => $column->date(),
                ColumnType::DATE_TIME => $column->dateTime(),
                ColumnType::NUMBER => $column->numeric(),
                default => null,
            };
        }

        // Apply full format configuration using the same service as aggregations
        if (! empty($format)) {
            $columnFormattingService = app(ColumnFormattingService::class);
            $columnFormattingService->applyFormatSettings($column, $format, $type);
        }
    }

    protected function buildAggregationColumns(array $aggregations): array
    {
        return collect($aggregations)->map(function (array $agg): TextColumn {
            $column = TextColumn::make($agg['id'])->label($agg['label']);

            $this->applyColumnFormatting($column, $agg);

            return $column->sortable();
        })->toArray();
    }

    protected function applyColumnFormatting(TextColumn $column, array $aggregation): void
    {
        $type = $aggregation['type'] ?? ColumnType::TEXT;
        $format = $aggregation['format'] ?? [];

        // Convert string type to ColumnType if needed
        if (is_string($type)) {
            $type = ColumnType::from($type);
        }

        // Ensure money columns have a default currency if not explicitly set
        if ($type === ColumnType::MONEY && empty($format['currency'])) {
            $format['currency'] = Utils::getCurrentCurrency();
        }

        // Apply base type formatting first
        match ($type) {
            ColumnType::MONEY => null, // Will be handled by format service
            ColumnType::NUMBER => $column->numeric(),
            ColumnType::DATE => $column->date(),
            ColumnType::DATE_TIME => $column->dateTime(),
            ColumnType::BADGE => $column->badge(),
            default => null, // TextColumn needs no special setup
        };

        // Apply format configuration using the same service as main reports
        if (! empty($format)) {
            $columnFormattingService = app(ColumnFormattingService::class);
            $columnFormattingService->applyFormatSettings($column, $format, $type);
        }
    }

    protected function getTableHeaderActions(): array
    {
        return [
            Action::make('refresh_cache')
                ->label(__('data-lens::data-lens.summaries.actions.refresh_data'))
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->tooltip(__('data-lens::data-lens.summaries.actions.refresh_data_tooltip'))
                ->authorize(fn (): bool => $this->ownsSummaryRecord())
                ->action(function (): void {
                    abort_unless($this->ownsSummaryRecord(), 403);

                    $summaryService = app(SummaryDataService::class);
                    $summaryService->clearSummaryCache($this->summaryRecord);

                    $this->dispatch('$refresh');
                    $this->dispatch('report-data-updated', reportId: $this->summaryRecord->custom_report_id);

                    Notification::make()
                        ->title(__('data-lens::data-lens.summaries.notifications.cache_cleared'))
                        ->body(__('data-lens::data-lens.summaries.notifications.data_refreshed'))
                        ->success()
                        ->send();
                }),
            Action::make('edit_summary')
                ->label(__('data-lens::data-lens.summaries.actions.edit'))
                ->slideOver()
                ->icon('heroicon-o-pencil-square')
                ->modalHeading(__('data-lens::data-lens.summaries.actions.edit') . ': ' . $this->summaryRecord?->name)
                ->modalWidth('6xl')
                ->form($this->getEditSummaryForm())
                ->fillForm($this->getSummaryFormData())
                ->authorize(fn (): bool => $this->canChangeSummary())
                ->action(function (array $data): void {
                    $this->updateSummary($data);
                }),
            Action::make('delete_summary')
                ->label(__('data-lens::data-lens.summaries.actions.delete'))
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->tooltip(__('data-lens::data-lens.summaries.actions.delete_tooltip'))
                ->requiresConfirmation()
                ->modalHeading(__('data-lens::data-lens.summaries.actions.delete_confirm_title'))
                ->modalDescription(__('data-lens::data-lens.summaries.actions.delete_confirm_message'))
                ->modalSubmitActionLabel(__('data-lens::data-lens.summaries.actions.delete'))
                ->authorize(fn (): bool => $this->canChangeSummary())
                ->action(function (): void {
                    $this->deleteSummary();
                }),
        ];
    }

    protected function canChangeSummary(): bool
    {
        if (! $this->ownsSummaryRecord()) {
            return false;
        }

        $report = $this->summaryRecord?->customReport;

        if ($report === null) {
            return false;
        }

        return Utils::checkPolicyOrAllow('update', $report);
    }

    protected function ownsSummaryRecord(): bool
    {
        if (! $this->summaryRecord instanceof CustomReportSummary) {
            return false;
        }

        $owner = $this->getOwnerRecord();

        return (string) $this->summaryRecord->custom_report_id === (string) $owner->getKey();
    }

    protected function getEditSummaryForm(): array
    {
        $customReport = $this->summaryRecord->customReport;
        $availableColumns = $this->getAvailableColumnsForReport($customReport);

        return SummaryForm::configure(
            new Schema,
            isEditing: true,
            customReport: $customReport,
            availableColumns: $availableColumns,
            context: $this
        )->getComponents();
    }

    public function getUnifiedSummaryFormForCreation(array $availableColumns, CustomReport $customReport): array
    {
        return SummaryForm::configure(
            new Schema,
            isEditing: false,
            customReport: $customReport,
            availableColumns: $availableColumns,
            context: $this
        )->getComponents();
    }

    public function getSummaryRecord(): ?CustomReportSummary
    {
        return $this->summaryRecord;
    }

    protected function getSummaryFormData(): array
    {
        $config = $this->summaryRecord->configuration;

        // Get current cache TTL or use default
        $cacheTtl = $config['processing_hints']['cache_ttl'] ?? 3600;

        // Determine preset value (if it matches a preset) or set to 'custom'
        $presetOptions = ProcessingHintsData::getCacheDurationOptions();
        unset($presetOptions['custom']); // Remove 'custom' key for checking

        $preset = array_search($cacheTtl, $presetOptions, true);
        $isCustom = $preset === false;

        return [
            'name' => $this->summaryRecord->name,
            'group_by_columns' => $this->convertGroupByColumnsToFormFormat($config['grouping']['columns'] ?? []),
            'aggregations' => $this->convertAggregationsToFormFormat($config['aggregations'] ?? []),
            'cache_enabled' => $this->summaryRecord->cache_enabled,
            'cache_duration_preset' => $isCustom ? 'custom' : $cacheTtl,
            'cache_custom_minutes' => $isCustom ? ProcessingHintsData::secondsToMinutes($cacheTtl) : null,
            'configuration' => [
                'processing_hints' => [
                    'cache_ttl' => $cacheTtl,
                ],
            ],
            'widgets' => $this->getWidgetsData(),
        ];
    }

    protected function getWidgetsData(): array
    {
        $widgets = $this->summaryRecord->getWidgets();

        return $widgets->widgets->toCollection()->map(fn (WidgetData $widget): array => [
            'id' => $widget->id,
            'title' => $widget->title,
            'widget_type' => $widget->type->value,
            'placement' => $widget->placement,
            'column_span_display' => $widget->configuration->columnSpan,
            'height_display' => $widget->configuration->height ?? 'auto',
            'chart_type_display' => $widget->configuration->chartType ?? 'bar',
            'x_axis_field' => $widget->configuration->xAxisField,
            'x_axis_type' => $widget->configuration->xAxisType ?? 'auto',
            'x_axis_date_format' => $widget->configuration->xAxisDateFormat,
            'x_axis_custom_format' => $widget->configuration->xAxisCustomFormat,
            'y_axis_fields' => $widget->configuration->yAxisFields ?? [],
            'y_axis_format' => $widget->configuration->yAxisFormat,
            'y_axis_currency' => $widget->configuration->yAxisCurrency,
            'y_axis_decimals' => $widget->configuration->yAxisDecimals,
            'x_axis_label' => $widget->configuration->xAxisLabel,
            'show_legend' => $widget->configuration->showLegend,
            'enable_animations' => $widget->configuration->enableAnimations,
            'refresh_interval' => $widget->configuration->refreshInterval ?? 'never',
            'is_active' => $widget->isActive,
            'sort_order' => $widget->sortOrder,
            'options' => $widget->configuration->toArray(),
            'custom_colors_with_labels' => $this->buildColorLabelsFromColorMap($widget->styling->colorMap),
            'custom_options' => $widget->configuration->customOptions,
        ])->toArray();
    }

    protected function updateSummary(array $data): void
    {
        abort_unless($this->canChangeSummary(), 403);

        $configuration = $this->buildSummaryConfiguration($data);

        // Clear cache before updating configuration
        $summaryService = app(SummaryDataService::class);
        $summaryService->clearSummaryCache($this->summaryRecord);

        $this->summaryRecord->update([
            'name' => $data['name'],
            'configuration' => $configuration,
            'cache_enabled' => $data['cache_enabled'],
        ]);

        // Save widgets data
        $this->saveWidgetsData($data['widgets'] ?? []);

        $this->redirectToReportView();
    }

    protected function deleteSummary(): void
    {
        abort_unless($this->canChangeSummary(), 403);

        $summaryName = $this->summaryRecord->name;

        // Clear cache before deleting
        $summaryService = app(SummaryDataService::class);
        $summaryService->clearSummaryCache($this->summaryRecord);

        // Delete the summary
        $this->summaryRecord->delete();

        // Show success notification
        Notification::make()
            ->title(__('data-lens::data-lens.summaries.notifications.deleted'))
            ->body(__('data-lens::data-lens.summaries.notifications.deleted_message', ['name' => $summaryName]))
            ->success()
            ->send();

        // Refresh the page to show updated summary list
        $this->redirectToReportView();
    }

    protected function redirectToReportView(): void
    {
        $owner = $this->getOwnerRecord();
        $this->redirect(CustomReportResource::getUrl('view', ['record' => $owner]));
    }

    protected function saveWidgetsData(array $widgetsData): void
    {
        $widgets = collect($widgetsData)->map(function (array $widgetData): WidgetData {
            // Handle backward compatibility for yAxisFields
            $yAxisFields = $widgetData['y_axis_fields'] ?? [];

            // Migrate old single y_axis_field to new y_axis_fields array
            if (empty($yAxisFields) && ! empty($widgetData['y_axis_field'])) {
                $yAxisFields = [$widgetData['y_axis_field']];
            }

            $configuration = WidgetConfigurationData::from([
                'columnSpan' => $widgetData['column_span_display'] ?? '2',
                'height' => $widgetData['height_display'] ?? 'auto',
                'chartType' => $widgetData['chart_type_display'] ?? null,
                'xAxisField' => $widgetData['x_axis_field'] ?? null,
                'xAxisType' => $widgetData['x_axis_type'] ?? 'auto',
                'xAxisDateFormat' => $widgetData['x_axis_date_format'] ?? null,
                'xAxisCustomFormat' => $widgetData['x_axis_custom_format'] ?? null,
                'yAxisFields' => $yAxisFields,
                'yAxisFormat' => $widgetData['y_axis_format'] ?? null,
                'yAxisCurrency' => $widgetData['y_axis_currency'] ?? null,
                'yAxisDecimals' => isset($widgetData['y_axis_decimals']) ? (int) $widgetData['y_axis_decimals'] : null,
                'xAxisLabel' => $widgetData['x_axis_label'] ?? null,
                'showLegend' => $widgetData['show_legend'] ?? true,
                'enableAnimations' => $widgetData['enable_animations'] ?? true,
                'refreshInterval' => ($widgetData['refresh_interval'] ?? 'never') === 'never' ? null : ($widgetData['refresh_interval'] ?? null),
                'customOptions' => $widgetData['custom_options'] ?? [],
            ]);

            // Handle custom colors with aggregation IDs from form
            $colorMap = [];
            if (! empty($widgetData['custom_colors_with_labels'])) {
                foreach ($widgetData['custom_colors_with_labels'] as $item) {
                    if (! empty($item['color']) && ! empty($item['data_series_id'])) {
                        $colorMap[$item['data_series_id']] = $item['color'];
                    }
                }
            }

            $styling = new WidgetStylingData(
                colorMap: $colorMap,
                theme: 'light',
                showBorder: true,
                showShadow: true,
            );

            return new WidgetData(
                id: $widgetData['id'] ?? uniqid('widget_'),
                title: $widgetData['title'] ?? '',
                type: WidgetType::from(
                    $widgetData['widget_type'] ??
                    $widgetData['widget_type_value'] ??
                    'stats_overview'
                ),
                placement: $widgetData['placement'] ?? 'report_header',
                configuration: $configuration,
                styling: $styling,
                sortOrder: (int) ($widgetData['sort_order'] ?? 0),
                isActive: (bool) ($widgetData['is_active'] ?? true),
            );
        });

        $this->summaryRecord->update([
            'widget_configurations' => $widgets->toArray(),
        ]);
    }

    protected function buildSummaryConfiguration(array $data): array
    {
        return [
            'grouping' => $this->buildGroupingConfiguration($data['group_by_columns']),
            'aggregations' => $this->buildAggregationsConfiguration($data['aggregations']),
            'processing_hints' => [
                'cache_ttl' => $data['configuration']['processing_hints']['cache_ttl'] ?? 3600,
                'eager_load_relationships' => true,
            ],
        ];
    }

    protected function buildGroupingConfiguration(array $groupByColumns): array
    {
        $columns = [];
        foreach ($groupByColumns as $groupColumn) {
            $columnConfig = ['field_name' => $groupColumn['field_name']];

            if (! empty($groupColumn['group_by'])) {
                $columnConfig['group_by'] = $groupColumn['group_by'];
            }

            if (! empty($groupColumn['type'])) {
                $columnConfig['type'] = $groupColumn['type'];
            }

            if (! empty($groupColumn['format'])) {
                $columnConfig['format'] = $groupColumn['format'];
            }

            $columns[] = $columnConfig;
        }

        return ['columns' => $columns];
    }

    protected function buildAggregationsConfiguration(array $aggregations): array
    {
        return collect($aggregations)->map(fn ($agg): array => [
            'id' => Str::snake($agg['label']),
            'source_column' => $agg['source_column'],
            'function' => $agg['function'],
            'label' => $agg['label'],
            'type' => $agg['type'] ?? $this->getDefaultAggregationType($agg['function'] ?? null, $agg['source_column'] ?? null),
            'format' => $agg['format'] ?? [],
        ])->toArray();
    }

    protected function convertGroupByColumnsToFormFormat(array $columns): array
    {
        return collect($columns)->map(function ($column): array {
            if (is_array($column)) {
                return [
                    'field_name' => $column['field_name'],
                    'group_by' => $column['group_by'] ?? null,
                    'type' => $column['type'] ?? null,
                    'format' => $column['format'] ?? [],
                ];
            }

            return [
                'field_name' => $column,
                'group_by' => null,
                'type' => null,
                'format' => [],
            ];
        })->toArray();
    }

    protected function convertAggregationsToFormFormat(array $aggregations): array
    {
        return collect($aggregations)->map(fn ($agg): array => [
            'source_column' => $agg['source_column'],
            'function' => $agg['function'],
            'label' => $agg['label'],
            'type' => $agg['type'] ?? $this->getDefaultAggregationType($agg['function'] ?? null, $agg['source_column'] ?? null),
            'format' => $agg['format'] ?? [],
        ])->toArray();
    }

    protected function getAvailableColumnsForReport(CustomReport $report): array
    {
        return (new ReportDataService)->summaryFieldOptions($report);
    }

    public function createSummaryWidgetGrid(string $position): ?Grid
    {
        if (! $this->summaryRecord instanceof CustomReportSummary) {
            return null;
        }

        $placements = match ($position) {
            'header' => ['summary_header'],
            'footer' => ['summary_footer'],
            default => [],
        };

        $components = WidgetService::filterWidgetsAsComponents($this->summaryRecord, $placements);

        return WidgetService::createWidgetGrid($components);
    }

    protected function buildColorLabelsFromColorMap(array $colorMap): array
    {
        $result = [];

        foreach ($colorMap as $aggregationId => $color) {
            // Find the aggregation label for this ID
            $config = $this->summaryRecord->configuration;
            $label = null;

            foreach ($config['aggregations'] ?? [] as $aggregation) {
                if ($aggregation['id'] === $aggregationId) {
                    $label = $aggregation['label'];

                    break;
                }
            }

            $result[] = [
                'data_series_id' => $aggregationId,
                'color' => $color,
                'data_series_label' => $label ?? $aggregationId,
            ];
        }

        return $result;
    }

    /**
     * Determine the default aggregation type based on function and source column
     */
    protected function getDefaultAggregationType(?string $function, ?string $sourceColumn): string
    {
        // If no function is selected, default to text
        if (in_array($function, [null, '', '0'], true)) {
            return ColumnType::TEXT->value;
        }

        // COUNT functions always return numbers
        if ($function === 'count') {
            return ColumnType::NUMBER->value;
        }

        // For mathematical aggregations (sum, avg, min, max)
        if (in_array($function, ['sum', 'avg', 'min', 'max'])) {
            // Check if source column suggests money formatting
            if ($sourceColumn && $this->shouldUseMoneyType($sourceColumn)) {
                return ColumnType::MONEY->value;
            }

            // Default to number for mathematical operations
            return ColumnType::NUMBER->value;
        }

        // Fall back to text for unknown functions
        return ColumnType::TEXT->value;
    }

    /**
     * Determine if a column should use money formatting based on field name patterns
     */
    protected function shouldUseMoneyType(string $column): bool
    {
        $moneyPatterns = config('data-lens.column_type_detection.money_field_patterns', [
            'price', 'cost', 'amount', 'total', 'subtotal', 'fee',
            'charge', 'payment', 'salary', 'wage', 'revenue',
            'profit', 'expense', 'balance', 'deposit', 'refund',
        ]);

        $columnLower = strtolower($column);

        foreach ($moneyPatterns as $pattern) {
            if (str_contains($columnLower, (string) $pattern)) {
                return true;
            }
        }

        return false;
    }
}
