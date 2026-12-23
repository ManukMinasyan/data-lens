<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\Schemas;

use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;
use Log;
use Padmission\DataLens\Columns\Form\FormatConfigAction;
use Padmission\DataLens\Data\Summaries\ProcessingHintsData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\WidgetType;
use Padmission\DataLens\Enums\XAxisDateFormat;
use Padmission\DataLens\Enums\XAxisType;
use Padmission\DataLens\Enums\YAxisFormat;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\ColumnTypeResolver;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Services\WidgetService;

class SummaryForm
{
    public static function configure(Schema $schema, bool $isEditing = false, ?CustomReport $customReport = null, array $availableColumns = [], ?object $context = null): Schema
    {
        $generalSchema = static::getGeneralSchema($availableColumns, $customReport, $isEditing, $context);

        // For creation, show simplified single-tab form
        if (! $isEditing) {
            return $schema->components($generalSchema);
        }

        // For editing, show full tabbed interface
        return $schema->components([
            Tabs::make('summary_configuration')
                ->tabs([
                    Tab::make(__('data-lens::data-lens.tabs.general'))
                        ->icon('heroicon-o-cog-6-tooth')
                        ->schema($generalSchema),

                    Tab::make(__('data-lens::data-lens.tabs.widgets'))
                        ->icon('heroicon-o-chart-bar')
                        ->schema([
                            static::getWidgetsManagementSection($context),
                        ]),

                    Tab::make(__('data-lens::data-lens.tabs.advanced'))
                        ->icon('heroicon-o-adjustments-horizontal')
                        ->schema([
                            static::buildCacheConfigurationSection($customReport, $isEditing),
                        ]),
                ])
                ->columnSpanFull(),
        ]);
    }

    public static function getGeneralSchema(array $availableColumns, ?CustomReport $customReport, bool $isEditing, ?object $context = null): array
    {
        return [
            static::getNameField($isEditing),
            static::getGroupByColumnsField($availableColumns, $customReport),
            static::getAggregationsField($availableColumns, $isEditing, $customReport),
            static::getCacheEnabledField($isEditing),
        ];
    }

    public static function getNameField(bool $isEditing = false): TextInput
    {
        return TextInput::make('name')
            ->label(__('data-lens::data-lens.summaries.fields.name'))
            ->required()
            ->placeholder($isEditing ? null : __('data-lens::data-lens.summaries.fields.name_placeholder'))
            ->columnSpanFull();
    }

    public static function getGroupByColumnsField(array $availableColumns, ?CustomReport $customReport): Repeater
    {
        return Repeater::make('group_by_columns')
            ->label('Group By Columns')
            ->schema([
                Grid::make(3)->schema([
                    static::getGroupByFieldNameSelect($availableColumns, $customReport),
                    static::getGroupBySelect($customReport),
                    static::getGroupByTypeField($customReport),
                ]),
                static::getGroupByFormatField(),
            ])
            ->minItems(1)
            ->columnSpanFull()
            ->collapsible()
            ->reorderable()
            // Resolve through the options map: a fallback or calculated column's
            // field name is a generated id (`fallback_fb_9c2f…`), which is not
            // something to show a report author.
            ->itemLabel(fn (array $state): string => $availableColumns[$state['field_name'] ?? null]
                ?? $state['field_name']
                ?? 'Group By Column')
            ->helperText('Select columns to group your data by. For date fields, choose how to group the dates.');
    }

    public static function getGroupByFieldNameSelect(array $availableColumns, ?CustomReport $customReport): Select
    {
        return Select::make('field_name')
            ->label('Field Name')
            ->options($availableColumns)
            ->default(function () use ($availableColumns): ?string {
                if ($availableColumns === []) {
                    return null;
                }

                // Prefer common grouping fields in order of preference
                $preferredFields = ['created_at', 'updated_at', 'category', 'status', 'type'];

                foreach ($preferredFields as $field) {
                    if (array_key_exists($field, $availableColumns)) {
                        return $field;
                    }
                }

                // Fall back to first available column
                return array_key_first($availableColumns);
            })
            ->required()
            ->live()
            ->afterStateUpdated(function (?string $state, callable $set) use ($customReport): void {
                $isDateField = static::isDateField($state, $customReport);
                $set('group_by', $isDateField ? 'day' : null);
                $set('type', $isDateField ? ColumnType::DATE_TIME->value : ColumnType::TEXT->value);
            });
    }

    public static function getGroupBySelect(?CustomReport $customReport): Select
    {
        return Select::make('group_by')
            ->label('Group By')
            ->options([
                'day' => 'Day',
                'week' => 'Week',
                'month' => 'Month',
                'year' => 'Year',
            ])
            ->default(function ($get) use ($customReport): ?string {
                $fieldName = $get('field_name');

                return static::isDateField($fieldName, $customReport) ? 'day' : null;
            })
            ->live()
            ->disabled(function ($get) use ($customReport): bool {
                $fieldName = $get('field_name');

                return ! static::isDateField($fieldName, $customReport);
            })
            ->required(function ($get) use ($customReport): bool {
                $fieldName = $get('field_name');

                return static::isDateField($fieldName, $customReport);
            });
    }

    public static function getGroupByTypeField(?CustomReport $customReport): Select
    {
        return Select::make('type')
            ->label(__('data-lens::data-lens.fields.type'))
            ->options([
                ColumnType::TEXT->value => __('data-lens::data-lens.enums.column_type.text'),
                ColumnType::DATE->value => __('data-lens::data-lens.enums.column_type.date'),
                ColumnType::DATE_TIME->value => __('data-lens::data-lens.enums.column_type.datetime'),
                ColumnType::NUMBER->value => __('data-lens::data-lens.enums.column_type.number'),
            ])
            ->default(ColumnType::TEXT->value)
            ->live()
            ->suffixActions([
                static::getGroupByFormatConfigAction(),
            ]);
    }

    public static function getGroupByFormatConfigAction(): Action
    {
        $formatConfigAction = new FormatConfigAction;

        return $formatConfigAction->build();
    }

    public static function getGroupByFormatField(): Hidden
    {
        return Hidden::make('format')
            ->default([])
            ->dehydrated();
    }

    public static function getAggregationsField(array $availableColumns, bool $isEditing, ?CustomReport $customReport = null): Repeater
    {
        return Repeater::make('aggregations')
            ->label('Aggregations')
            ->schema([
                Hidden::make('id')
                    ->afterStateHydrated(function (callable $set, $state, callable $get): void {
                        // Only generate ID if one doesn't exist (new aggregation)
                        if (empty($state)) {
                            // Generate ID based on source column and function for consistency
                            $sourceColumn = $get('source_column') ?: 'unknown';
                            $function = $get('function') ?: 'unknown';
                            $set('id', $function . '_of_' . $sourceColumn);
                        }
                    })
                    ->dehydrated(),

                Grid::make(2)->schema([
                    static::getAggregationSourceColumnSelect($availableColumns, $customReport),
                    static::getAggregationFunctionSelect($availableColumns, $customReport),
                ]),

                Grid::make(2)->schema([
                    static::getAggregationLabelField($availableColumns, $isEditing),
                    static::getAggregationTypeField(),
                ]),

                static::getAggregationFormatField(),
            ])
            ->defaultItems($isEditing ? 0 : 1)
            ->minItems(1)
            ->columnSpanFull()
            ->collapsible()
            ->reorderable()
            ->cloneable()
            ->itemLabel(fn (array $state): string => $state['label'] ?? 'Aggregation');
    }

    public static function getAggregationSourceColumnSelect(array $availableColumns, ?CustomReport $customReport = null): Select
    {
        return Select::make('source_column')
            ->label('Column')
            ->options($availableColumns)
            ->default(function () use ($availableColumns): ?string {
                if ($availableColumns === []) {
                    return null;
                }

                // Prefer numeric/aggregatable fields in order of preference
                $preferredFields = ['amount', 'price', 'total', 'cost', 'value', 'quantity', 'count', 'id'];

                foreach ($preferredFields as $field) {
                    // Check if field exists exactly or as part of column name
                    foreach (array_keys($availableColumns) as $columnKey) {
                        if ($columnKey === $field || str_contains(strtolower($columnKey), $field)) {
                            return $columnKey;
                        }
                    }
                }

                // Fall back to first available column
                return array_key_first($availableColumns);
            })
            ->required()
            ->live()
            ->afterStateUpdated(function (?string $state, callable $set, callable $get) use ($availableColumns, $customReport): void {
                static::generateDisplayName($state, $get('function'), $set, $availableColumns);
                // Update type based on new source column
                $newType = static::getDefaultAggregationType($get('function'), $state);
                $set('type', $newType);

                // Auto-switch from SUM/AVG to COUNT if selecting non-numeric column
                $currentFunction = $get('function');
                $isNumericColumn = static::isNumericColumn($state, $customReport);

                if (! $isNumericColumn && in_array($currentFunction, [AggregateFunction::SUM->value, AggregateFunction::AVG->value], true)) {
                    $set('function', AggregateFunction::COUNT->value);
                    static::generateDisplayName($state, AggregateFunction::COUNT->value, $set, $availableColumns);
                }
            });
    }

    public static function getAggregationFunctionSelect(array $availableColumns, ?CustomReport $customReport = null): Select
    {
        return Select::make('function')
            ->label('Function')
            ->options(function (callable $get) use ($customReport): array {
                $sourceColumn = $get('source_column');

                // Always available functions
                $allOptions = [
                    AggregateFunction::COUNT->value => 'Count',
                    AggregateFunction::COUNT_DISTINCT->value => 'Count Distinct',
                    AggregateFunction::MIN->value => 'Minimum',
                    AggregateFunction::MAX->value => 'Maximum',
                ];

                // Show all functions if no column selected yet
                if (empty($sourceColumn)) {
                    return [
                        AggregateFunction::SUM->value => 'Sum',
                        AggregateFunction::AVG->value => 'Average',
                        ...$allOptions,
                    ];
                }

                // Check if column is numeric
                $isNumericColumn = static::isNumericColumn($sourceColumn, $customReport);

                // Only add SUM/AVG for numeric columns
                if ($isNumericColumn) {
                    return [
                        AggregateFunction::SUM->value => 'Sum',
                        AggregateFunction::AVG->value => 'Average',
                        ...$allOptions,
                    ];
                }

                return $allOptions;
            })
            ->default(AggregateFunction::COUNT->value)
            ->required()
            ->live()
            ->afterStateUpdated(function (?string $state, callable $set, callable $get) use ($availableColumns): void {
                static::generateDisplayName($get('source_column'), $state, $set, $availableColumns);
                // Update type based on new function
                $newType = static::getDefaultAggregationType($state, $get('source_column'));
                $set('type', $newType);
            });
    }

    public static function getAggregationLabelField(array $availableColumns, bool $isEditing): TextInput
    {
        return TextInput::make('label')
            ->label('Display Name')
            ->required()
            ->placeholder('Auto-generated when column and function are selected')
            ->default(function ($get) use ($availableColumns, $isEditing): string {
                // For creation, provide smart defaults
                if (! $isEditing) {
                    $column = $get('source_column');
                    $function = $get('function');
                    if ($column && $function) {
                        $columnLabel = $availableColumns[$column] ?? $column;

                        return ucfirst($function) . ' of ' . $columnLabel;
                    }
                }

                return '';
            })
            ->live();
    }

    public static function getCacheEnabledField(bool $isEditing): Toggle
    {
        return Toggle::make('cache_enabled')
            ->label('Enable Caching')
            ->helperText('Cache summary data to improve performance. Recommended for summaries with large datasets.')
            ->default(true)
            ->visible(! $isEditing); // Show caching toggle in creation form for simplicity
    }

    public static function getWidgetsManagementSection(?object $context): Repeater
    {
        return Repeater::make('widgets')
            ->label(__('data-lens::data-lens.widgets.dashboard_widgets'))
            ->schema([
                Grid::make(5)->schema([
                    static::getWidgetTitleField($context)->columnSpan(2),
                    static::getWidgetTypeField($context),
                    static::getWidgetColumnSpanField(),
                    static::getWidgetHeightField(),
                ]),

                Grid::make(4)->schema([
                    static::getWidgetPlacementField()->columnSpan(2),
                    static::getChartTypeField($context)->columnSpan(2),
                ]),

                ...static::getAxisConfigurationFields(),
            ])
            ->minItems(0)
            ->defaultItems(0)
            ->addActionLabel(__('data-lens::data-lens.widgets.create_new_widget'))
            ->collapsible()
            ->cloneable()
            ->itemLabel(fn (array $state): ?string => $state['title'] ?? __('data-lens::data-lens.widgets.create_new_widget'))
            ->deleteAction(
                fn ($action) => $action
                    ->requiresConfirmation()
                    ->modalHeading(__('data-lens::data-lens.widgets.delete_widget'))
                    ->modalDescription(__('data-lens::data-lens.widgets.delete_widget_confirmation'))
            )
            ->columnSpanFull()
            ->helperText(__('data-lens::data-lens.widgets.widgets_management_help'))
            ->reorderable();
    }

    public static function getWidgetTitleField(?object $context): TextInput
    {
        return TextInput::make('title')
            ->label(__('data-lens::data-lens.widgets.widget_title'))
            ->placeholder(__('data-lens::data-lens.widgets.widget_title_placeholder'))
            ->default(fn (): string => ($context && method_exists($context, 'getSummaryRecord') ? $context->getSummaryRecord()?->name : 'Summary') . ' Widget')
            ->suffixActions([
                static::getWidgetConfigurationAction($context),
            ]);
    }

    public static function getWidgetTypeField(?object $context): Select
    {
        return Select::make('widget_type')
            ->label(__('data-lens::data-lens.widgets.widget_type'))
            ->options(WidgetType::options())
            ->required()
            ->default(function () use ($context): string {
                if ($context && method_exists($context, 'getSummaryRecord')) {
                    $summaryRecord = $context->getSummaryRecord();
                    if ($summaryRecord) {
                        $summaryData = $summaryRecord->getSummaryData();

                        return $summaryData->configuration->suggestWidgetType();
                    }
                }

                return WidgetType::STATS_OVERVIEW->value;
            })
            ->disabled(fn (callable $get): bool => ! empty($get('id')))
            ->afterStateHydrated(function (callable $set, callable $get, $state): void {
                // When loading existing data, ensure the field value is available
                if (! empty($get('id')) && $state) {
                    $set('widget_type_value', $state);
                }
            })
            ->live();
    }

    public static function getWidgetPlacementField(): Select
    {
        return Select::make('placement')
            ->label(__('data-lens::data-lens.widgets.placement'))
            ->options(WidgetService::getAvailablePlacements())
            ->default('report_header')
            ->required();
    }

    public static function getWidgetColumnSpanField(): Select
    {
        return Select::make('column_span_display')
            ->label(__('data-lens::data-lens.widgets.widget_width'))
            ->options([
                '1' => __('data-lens::data-lens.widgets.quarter_width'),
                '2' => __('data-lens::data-lens.widgets.half_width'),
                '3' => __('data-lens::data-lens.widgets.three_quarter_width'),
                'full' => __('data-lens::data-lens.widgets.full_width'),
            ])
            ->default('2');
    }

    public static function getWidgetHeightField(): Select
    {
        return Select::make('height_display')
            ->label(__('data-lens::data-lens.widgets.widget_height'))
            ->options([
                'auto' => __('data-lens::data-lens.widgets.height_auto'),
                'xs' => __('data-lens::data-lens.widgets.height_xs'),
                'small' => __('data-lens::data-lens.widgets.height_small'),
                'medium' => __('data-lens::data-lens.widgets.height_medium'),
                'large' => __('data-lens::data-lens.widgets.height_large'),
                'xl' => __('data-lens::data-lens.widgets.height_xl'),
            ])
            ->default('auto')
            ->visible(fn (callable $get): bool => $get('widget_type') === WidgetType::CHART->value);
    }

    public static function getChartTypeField(?object $context): Select
    {
        return Select::make('chart_type_display')
            ->label(__('data-lens::data-lens.widgets.chart_type'))
            ->options([
                'line' => __('data-lens::data-lens.widgets.line_chart'),
                'bar' => __('data-lens::data-lens.widgets.bar_chart'),
                'pie' => __('data-lens::data-lens.widgets.pie_chart'),
                'doughnut' => __('data-lens::data-lens.widgets.doughnut_chart'),
            ])
            ->default('bar')
            ->visible(fn (callable $get): bool => $get('widget_type') === WidgetType::CHART->value)
            ->live()
            ->suffixActions([
                static::getAxisConfigurationAction($context),
                static::getColorConfigurationAction($context),
            ]);
    }

    public static function getAxisConfigurationAction(?object $context): Action
    {
        return Action::make('configure_axis')
            ->visible(fn (callable $get): bool => $get('widget_type') === WidgetType::CHART->value && in_array($get('chart_type_display'), ['line', 'bar']))
            ->icon('heroicon-o-adjustments-horizontal')
            ->hiddenLabel()
            ->tooltip(__('data-lens::data-lens.widgets.configure_chart_axis'))
            ->color('gray')
            ->size('sm')
            ->modalHeading(__('data-lens::data-lens.widgets.configure_chart_axis'))
            ->modalDescription('Configure which data fields appear on each axis and customize their labels for better chart readability.')
            ->modalWidth('2xl')
            ->schema([
                // X-Axis Configuration Section
                Grid::make(1)->schema([
                    Grid::make(3)->schema([
                        Select::make('x_axis_field')
                            ->label(__('data-lens::data-lens.widgets.x_axis_field'))
                            ->options(fn (): array => static::getAvailableAxisFields($context))
                            ->helperText('Select the field to use for the horizontal (X) axis')
                            ->default(fn () => static::getSmartAxisDefaults($context)['xAxisField'] ?? null)
                            ->live()
                            ->afterStateUpdated(function (?string $state, callable $set, callable $get) use ($context): void {
                                $currentLabel = $get('x_axis_label');
                                $smartLabel = static::generateSmartAxisLabel($state, $context);

                                if (! $currentLabel || $currentLabel === static::getSmartAxisDefaults($context)['xAxisLabel'] ?? null) {
                                    $set('x_axis_label', $smartLabel);
                                }
                            })
                            ->columnSpan(2),

                        Select::make('x_axis_type')
                            ->label(__('data-lens::data-lens.widgets.x_axis_type'))
                            ->options(XAxisType::options())
                            ->default(fn () => static::getSmartAxisDefaults($context)['xAxisType'] ?? XAxisType::AUTO->value)
                            ->live()
                            ->columnSpan(1),
                    ]),

                    Grid::make(2)->schema([
                        Select::make('x_axis_date_format')
                            ->label(__('data-lens::data-lens.widgets.x_axis_date_format'))
                            ->options(XAxisDateFormat::options())
                            ->default(XAxisDateFormat::AUTO->value)
                            ->helperText(__('data-lens::data-lens.widgets.x_axis_date_format_help'))
                            ->visible(fn (callable $get): bool => $get('x_axis_type') === XAxisType::TIME->value)
                            ->live()
                            ->columnSpan(1),

                        TextInput::make('x_axis_custom_format')
                            ->label(__('data-lens::data-lens.widgets.x_axis_custom_format'))
                            ->placeholder('Y-m-d')
                            ->helperText(__('data-lens::data-lens.widgets.x_axis_custom_format_help'))
                            ->visible(fn (callable $get): bool => $get('x_axis_type') === XAxisType::TIME->value
                                && $get('x_axis_date_format') === XAxisDateFormat::CUSTOM->value)
                            ->columnSpan(1),
                    ]),

                    TextInput::make('x_axis_label')
                        ->label(function (callable $get) use ($context): string {
                            $selectedField = $get('x_axis_field');
                            if ($selectedField) {
                                $fieldDisplay = static::getAxisFieldDisplayName($selectedField, $context);

                                return __('data-lens::data-lens.widgets.x_axis_label') . " (for {$fieldDisplay})";
                            }

                            return __('data-lens::data-lens.widgets.x_axis_label');
                        })
                        ->placeholder(function (callable $get) use ($context): string {
                            $selectedField = $get('x_axis_field');
                            if ($selectedField) {
                                $smartLabel = static::generateSmartAxisLabel($selectedField, $context);

                                return in_array($smartLabel, [null, '', '0'], true) ? 'Enter custom X-axis label' : "Auto: \"{$smartLabel}\"";
                            }

                            return 'Select a field first';
                        })
                        ->default(fn () => static::getSmartAxisDefaults($context)['xAxisLabel'] ?? null)
                        ->helperText('Custom label for the X-axis. Leave empty to use auto-generated label.'),
                ]),

                // Visual separator
                TextEntry::make('axis_separator')
                    ->hiddenLabel()
                    ->state(new HtmlString('<div style="border-top: 1px solid #e5e7eb; margin: 1.5rem 0 1rem 0;"></div>')),

                // Y-Axis Configuration Section
                Grid::make(1)->schema([
                    CheckboxList::make('y_axis_fields')
                        ->label(__('data-lens::data-lens.widgets.y_axis_metrics'))
                        ->options(fn (): array => static::getAggregationFieldsOnly($context))
                        ->helperText('Select one or more metrics to display on the Y-axis')
                        ->columns(2)
                        ->required()
                        ->default(function () use ($context): array {
                            $defaults = static::getSmartAxisDefaults($context);
                            $yAxisField = $defaults['yAxisField'] ?? null;

                            return $yAxisField ? [$yAxisField] : [];
                        })
                        ->columnSpanFull(),

                    Grid::make(3)->schema([
                        Select::make('y_axis_format')
                            ->label(__('data-lens::data-lens.widgets.y_axis_format'))
                            ->options(YAxisFormat::options())
                            ->placeholder('None')
                            ->helperText(__('data-lens::data-lens.widgets.y_axis_format_help'))
                            ->live()
                            ->columnSpan(1),

                        Select::make('y_axis_currency')
                            ->label(__('data-lens::data-lens.widgets.y_axis_currency'))
                            ->options([
                                'USD' => 'USD ($)',
                                'EUR' => 'EUR (€)',
                                'GBP' => 'GBP (£)',
                                'JPY' => 'JPY (¥)',
                                'CNY' => 'CNY (¥)',
                                'KRW' => 'KRW (₩)',
                                'INR' => 'INR (₹)',
                                'RUB' => 'RUB (₽)',
                            ])
                            ->default('USD')
                            ->helperText(__('data-lens::data-lens.widgets.y_axis_currency_help'))
                            ->visible(fn (callable $get): bool => in_array($get('y_axis_format'), [
                                YAxisFormat::MONEY_FULL->value,
                                YAxisFormat::MONEY_THOUSANDS->value,
                                YAxisFormat::MONEY_MILLIONS->value,
                            ]))
                            ->columnSpan(1),

                        Select::make('y_axis_decimals')
                            ->label(__('data-lens::data-lens.widgets.y_axis_decimals'))
                            ->options([
                                0 => '0',
                                1 => '1',
                                2 => '2',
                                3 => '3',
                            ])
                            ->placeholder('Auto')
                            ->helperText(__('data-lens::data-lens.widgets.y_axis_decimals_help'))
                            ->visible(fn (callable $get): bool => $get('y_axis_format') !== null)
                            ->columnSpan(1),
                    ]),
                ]),
            ])
            ->fillForm(function (callable $get) use ($context): array {
                $validAggregationIds = array_keys(static::getAggregationFieldsOnly($context));
                $storedYAxisFields = $get('y_axis_fields') ?? [];
                $validYAxisFields = array_values(array_intersect($storedYAxisFields, $validAggregationIds));

                return [
                    'x_axis_field' => $get('x_axis_field'),
                    'x_axis_type' => $get('x_axis_type') ?? XAxisType::AUTO->value,
                    'x_axis_date_format' => $get('x_axis_date_format') ?? XAxisDateFormat::AUTO->value,
                    'x_axis_custom_format' => $get('x_axis_custom_format'),
                    'y_axis_fields' => $validYAxisFields,
                    'y_axis_format' => $get('y_axis_format'),
                    'y_axis_currency' => $get('y_axis_currency') ?? 'USD',
                    'y_axis_decimals' => $get('y_axis_decimals'),
                    'x_axis_label' => $get('x_axis_label'),
                ];
            })
            ->action(function (array $data, callable $set) use ($context): void {
                if (empty($data['x_axis_label']) && ! empty($data['x_axis_field'])) {
                    $data['x_axis_label'] = static::generateSmartAxisLabel($data['x_axis_field'], $context);
                }

                $set('x_axis_field', $data['x_axis_field'] ?? null);
                $set('x_axis_type', $data['x_axis_type'] ?? XAxisType::AUTO->value);
                $set('x_axis_date_format', $data['x_axis_date_format'] ?? null);
                $set('x_axis_custom_format', $data['x_axis_custom_format'] ?? null);
                $set('y_axis_fields', $data['y_axis_fields'] ?? []);
                $set('y_axis_format', $data['y_axis_format'] ?? null);
                $set('y_axis_currency', $data['y_axis_currency'] ?? null);
                $set('y_axis_decimals', $data['y_axis_decimals'] ?? null);
                $set('x_axis_label', $data['x_axis_label'] ?? null);
            });
    }

    public static function getColorConfigurationAction(?object $context): Action
    {
        return Action::make('configure_colors')
            ->visible(fn (callable $get): bool => in_array($get('widget_type'), [WidgetType::CHART->value, WidgetType::STATS_OVERVIEW->value]))
            ->icon('heroicon-o-swatch')
            ->hiddenLabel()
            ->tooltip(__('data-lens::data-lens.widgets.configure_chart_colors'))
            ->color('gray')
            ->size('sm')
            ->modalHeading(__('data-lens::data-lens.widgets.configure_chart_colors'))
            ->modalDescription(__('data-lens::data-lens.widgets.configure_widget_colors_description'))
            ->modalWidth('3xl')
            ->schema([
                Grid::make(1)->schema([
                    Toggle::make('use_custom_colors')
                        ->label(__('data-lens::data-lens.widgets.use_custom_colors'))
                        ->helperText(__('data-lens::data-lens.widgets.use_custom_colors_help'))
                        ->live()
                        ->default(
                            fn (callable $get): bool => ! empty($get('custom_colors_list')) || ! empty($get('custom_colors'))
                        ),

                    Repeater::make('custom_colors_with_labels')
                        ->label(__('data-lens::data-lens.widgets.data_series_colors'))
                        ->visible(fn (callable $get): bool => $get('use_custom_colors') === true)
                        ->table([
                            TableColumn::make(__('data-lens::data-lens.widgets.data_series')),
                            TableColumn::make(__('data-lens::data-lens.widgets.color'))
                                ->width('150px'),
                        ])
                        ->schema([
                            Hidden::make('data_series_id'),
                            TextInput::make('data_series_label')
                                ->hiddenLabel()
                                ->disabled()
                                ->dehydrated(false),
                            ColorPicker::make('color')
                                ->hiddenLabel()
                                ->required(),
                        ])
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false),
                ]),
            ])
            ->fillForm(function (callable $get) use ($context): array {
                // Get existing colors from the stored data
                $existingColorsWithLabels = $get('custom_colors_with_labels') ?: [];

                // Get current data series with their identifiers
                $chartType = $get('chart_type_display');
                $dataSeriesInfo = static::getDataSeriesInfo($context, $chartType);

                // Build existing color mapping by aggregation ID
                $existingColorMap = [];
                foreach ($existingColorsWithLabels as $colorEntry) {
                    if (! empty($colorEntry['data_series_id']) && ! empty($colorEntry['color'])) {
                        $existingColorMap[$colorEntry['data_series_id']] = $colorEntry['color'];
                    }
                }

                // Determine if custom colors are being used (any aggregation has a color assigned)
                $useCustomColors = $existingColorMap !== [];

                // Create entries for all current data series, preserving colors by aggregation ID
                $colorsWithLabels = [];
                foreach ($dataSeriesInfo as $seriesInfo) {
                    $colorsWithLabels[] = [
                        'data_series_id' => $seriesInfo['id'],
                        'color' => $existingColorMap[$seriesInfo['id']] ?? null,
                        'data_series_label' => $seriesInfo['label'],
                    ];
                }

                return [
                    'use_custom_colors' => $useCustomColors,
                    'custom_colors_with_labels' => $colorsWithLabels,
                ];
            })
            ->action(function (array $data, callable $set): void {
                if ($data['use_custom_colors']) {
                    // Store colors with aggregation IDs for persistence across reorders
                    $colorsWithLabels = $data['custom_colors_with_labels'] ?? [];
                    $set('custom_colors_with_labels', $colorsWithLabels);
                } else {
                    $set('custom_colors_with_labels', []);
                }
            });
    }

    public static function getAxisConfigurationFields(): array
    {
        return [
            Hidden::make('widget_type_value')
                ->default(fn (callable $get): ?string => $get('widget_type')),

            // Hidden fields to store the axis configuration values
            Hidden::make('x_axis_field'),
            Hidden::make('x_axis_type')->default('auto'),
            Hidden::make('x_axis_date_format'),
            Hidden::make('x_axis_custom_format'),
            Hidden::make('y_axis_fields')->default([]),
            Hidden::make('y_axis_format'),
            Hidden::make('y_axis_currency'),
            Hidden::make('y_axis_decimals'),
            Hidden::make('x_axis_label'),

            // Hidden fields to store widget display configuration
            Hidden::make('show_legend')->default(true),
            Hidden::make('enable_animations')->default(true),
            Hidden::make('refresh_interval'),

            Hidden::make('options')
                ->default([]),

            // Hidden field to store color configuration with aggregation IDs
            Hidden::make('custom_colors_with_labels')
                ->default([]),

            // Hidden field to store custom widget options (like stat configuration)
            Hidden::make('custom_options')
                ->default([])
                ->dehydrated(),
        ];
    }

    // Helper methods
    protected static function isDateField(?string $fieldName, ?CustomReport $customReport): bool
    {
        if (in_array($fieldName, [null, '', '0'], true) || ! $customReport instanceof CustomReport) {
            return false;
        }

        $reportDataService = new ReportDataService;
        $reportColumns = $reportDataService->getColumns($customReport);

        // Convert field name to Filament format for comparison
        // Form values use '::' format, but column names use '__' format
        $filamentFieldName = str_replace('::', '__', $fieldName);

        foreach ($reportColumns as $column) {
            if ($column->getName() === $filamentFieldName) {
                $extraAttributes = $column->getExtraAttributes();
                $columnType = $extraAttributes['data-lens-type'] ?? null;

                if ($columnType !== null) {
                    return ColumnTypeResolver::isDateType($columnType);
                }

                // Fallback to name-based heuristics
                return ColumnTypeResolver::matchesDatePatterns($fieldName);
            }
        }

        return false;
    }

    protected static function generateDisplayName(?string $column, ?string $function, callable $set, array $availableColumns): void
    {
        if (in_array($column, [null, '', '0'], true) || (in_array($function, [null, '', '0'], true))) {
            return;
        }

        $columnLabel = $availableColumns[$column] ?? static::formatColumnName($column);

        $functionName = match ($function) {
            AggregateFunction::SUM->value => 'Sum',
            AggregateFunction::AVG->value => 'Average',
            AggregateFunction::COUNT->value => 'Count',
            AggregateFunction::COUNT_DISTINCT->value => 'Count Distinct',
            AggregateFunction::MIN->value => 'Minimum',
            AggregateFunction::MAX->value => 'Maximum',
            default => ucfirst($function),
        };

        $displayName = "{$functionName} of {$columnLabel}";
        $set('label', $displayName);
    }

    protected static function formatColumnName(string $columnName): string
    {
        if (str_contains($columnName, '.')) {
            $parts = explode('.', $columnName);

            return collect($parts)
                ->map(fn ($part): string => ucfirst(str_replace('_', ' ', $part)))
                ->join(' ');
        }

        return ucfirst(str_replace('_', ' ', $columnName));
    }

    protected static function getAvailableAxisFields(?object $context): array
    {
        try {
            if (! $context || ! method_exists($context, 'getSummaryRecord')) {
                return [];
            }

            $summaryRecord = $context->getSummaryRecord();
            if (! $summaryRecord) {
                return [];
            }

            $config = $summaryRecord->configuration;
            $fields = [];

            // Add grouping columns as potential axis fields
            foreach ($config['grouping']['columns'] ?? [] as $column) {
                $fieldName = is_array($column) ? $column['field_name'] : $column;
                $label = static::formatColumnName($fieldName);
                $fields[$fieldName] = $label . ' (Group)';
            }

            // Add aggregations as potential axis fields
            foreach ($config['aggregations'] ?? [] as $aggregation) {
                $fields[$aggregation['id']] = $aggregation['label'] . ' (Aggregation)';
            }

            return $fields;
        } catch (Exception $e) {
            // Log error and return empty fields to prevent form from breaking
            Log::error('Error getting available axis fields: ' . $e->getMessage());

            return [];
        }
    }

    protected static function getAggregationFieldsOnly(?object $context): array
    {
        try {
            if (! $context || ! method_exists($context, 'getSummaryRecord')) {
                return [];
            }

            $summaryRecord = $context->getSummaryRecord();
            if (! $summaryRecord) {
                return [];
            }

            $config = $summaryRecord->configuration;
            $fields = [];

            // Return ONLY aggregations (not grouping columns) for Y-axis multi-select
            foreach ($config['aggregations'] ?? [] as $aggregation) {
                $fields[$aggregation['id']] = $aggregation['label'];
            }

            return $fields;
        } catch (Exception $e) {
            // Log error and return empty fields to prevent form from breaking
            Log::error('Error getting aggregation fields: ' . $e->getMessage());

            return [];
        }
    }

    protected static function getSmartAxisDefaults(?object $context): array
    {
        try {
            if (! $context || ! method_exists($context, 'getSummaryRecord')) {
                return [];
            }

            $summaryRecord = $context->getSummaryRecord();
            if (! $summaryRecord) {
                return [];
            }

            $summaryData = $summaryRecord->getSummaryData();

            return $summaryData->configuration->suggestAxisConfiguration();
        } catch (Exception $e) {
            // Log error and return empty defaults to prevent form from breaking
            Log::error('Error getting smart axis defaults: ' . $e->getMessage());

            return [];
        }
    }

    protected static function generateSmartAxisLabel(?string $fieldId, ?object $context): ?string
    {
        if (in_array($fieldId, [null, '', '0'], true) || ! $context || ! method_exists($context, 'getSummaryRecord')) {
            return null;
        }

        try {
            $summaryRecord = $context->getSummaryRecord();
            if (! $summaryRecord) {
                return null;
            }

            $config = $summaryRecord->configuration;

            // Check if it's a grouping column
            foreach ($config['grouping']['columns'] ?? [] as $column) {
                $columnFieldName = is_array($column) ? $column['field_name'] : $column;
                if ($columnFieldName === $fieldId) {
                    return static::formatColumnName($fieldId);
                }
            }

            // Check if it's an aggregation
            foreach ($config['aggregations'] ?? [] as $aggregation) {
                if ($aggregation['id'] === $fieldId) {
                    return $aggregation['label'];
                }
            }

            // Fall back to formatted field name
            return static::formatColumnName($fieldId);
        } catch (Exception $e) {
            Log::error('Error generating smart axis label: ' . $e->getMessage());

            return static::formatColumnName($fieldId);
        }
    }

    protected static function getAxisFieldDisplayName(?string $fieldId, ?object $context): string
    {
        if (in_array($fieldId, [null, '', '0'], true)) {
            return '';
        }

        $availableFields = static::getAvailableAxisFields($context);

        return $availableFields[$fieldId] ?? static::formatColumnName($fieldId);
    }

    protected static function getDataSeriesInfo(?object $context, ?string $chartType = null): array
    {
        try {
            if (! $context || ! method_exists($context, 'getSummaryRecord')) {
                return [];
            }

            $summaryRecord = $context->getSummaryRecord();
            if (! $summaryRecord) {
                return [];
            }

            $config = $summaryRecord->configuration;
            $isPieOrDoughnut = in_array($chartType, ['pie', 'doughnut']);

            // For pie/doughnut charts, colors are per slice (grouped value), not per aggregation
            if ($isPieOrDoughnut) {
                return static::getSliceSeriesInfo($summaryRecord);
            }

            // For other chart types, colors are per aggregation (dataset)
            $seriesInfo = [];
            foreach ($config['aggregations'] ?? [] as $aggregation) {
                $aggregationId = $aggregation['id'] ?? ($aggregation['function'] . '_of_' . $aggregation['source_column']);

                $seriesInfo[] = [
                    'id' => $aggregationId,
                    'label' => $aggregation['label'] ?? __('data-lens::data-lens.widgets.untitled_series'),
                ];
            }

            // If no aggregations, fall back to generic data series
            if ($seriesInfo === []) {
                return [
                    [
                        'id' => 'default_series_1',
                        'label' => __('data-lens::data-lens.widgets.default_data_series', ['index' => 1]),
                    ],
                ];
            }

            return $seriesInfo;
        } catch (Exception $e) {
            Log::error('Error getting data series info: ' . $e->getMessage());

            return [
                [
                    'id' => 'default_series_1',
                    'label' => __('data-lens::data-lens.widgets.default_data_series', ['index' => 1]),
                ],
            ];
        }
    }

    /**
     * Get slice-based series info for pie/doughnut charts
     */
    protected static function getSliceSeriesInfo(CustomReportSummary $summaryRecord): array
    {
        $summaryDataService = app(SummaryDataService::class);
        $data = $summaryDataService->getSummaryData($summaryRecord);

        if ($data->isEmpty()) {
            return [];
        }

        $config = $summaryRecord->configuration;
        $groupColumns = $config['grouping']['columns'] ?? [];

        if (empty($groupColumns)) {
            return [];
        }

        // Get the primary group column (first one)
        $primaryGroup = is_array($groupColumns[0]) ? $groupColumns[0]['field_name'] : $groupColumns[0];
        $primaryGroupKey = str_replace('.', '_', $primaryGroup);

        // Extract unique values from the data for slice labels
        $seriesInfo = [];
        foreach ($data as $index => $row) {
            $rawValue = $row[$primaryGroupKey] ?? null;
            $label = static::formatSliceLabel($rawValue);
            $sliceId = 'slice_' . $index;

            $seriesInfo[] = [
                'id' => $sliceId,
                'label' => $label,
            ];
        }

        return $seriesInfo;
    }

    /**
     * Format a slice label for display
     */
    protected static function formatSliceLabel($value): string
    {
        if ($value === null || $value === '') {
            return __('data-lens::data-lens.widgets.empty_value');
        }

        if (is_bool($value)) {
            return $value ? __('data-lens::data-lens.widgets.yes') : __('data-lens::data-lens.widgets.no');
        }

        return (string) $value;
    }

    /**
     * Build comprehensive cache configuration section
     */
    protected static function buildCacheConfigurationSection(?CustomReport $customReport, bool $isEditing): Grid
    {
        $complexityScore = static::calculateComplexityScore($customReport);
        $suggestedTtl = ProcessingHintsData::suggestDuration($complexityScore);

        return Grid::make(1)->schema([
            // Cache Enable Toggle
            Toggle::make('cache_enabled')
                ->label('Enable Caching')
                ->helperText('Cache summary data to improve performance. Essential for complex queries with large datasets.')
                ->default(true)
                ->live(),

            // Cache Duration Selection
            Select::make('cache_duration_preset')
                ->label('Cache Duration')
                ->options(ProcessingHintsData::getCacheDurationOptions())
                ->default($suggestedTtl)
                ->visible(fn (callable $get): bool => $get('cache_enabled') === true)
                ->live()
                ->afterStateUpdated(function ($state, callable $set): void {
                    if ($state !== 'custom' && is_numeric($state)) {
                        $set('configuration.processing_hints.cache_ttl', (int) $state);
                        $set('cache_custom_minutes', null);
                    }
                })
                ->helperText('Select how long to cache this summary data')
                ->dehydrated(false),

            // Custom Duration Input
            TextInput::make('cache_custom_minutes')
                ->label('Custom Duration (minutes)')
                ->numeric()
                ->minValue(1)
                ->maxValue(10080) // 7 days in minutes
                ->placeholder('Enter duration in minutes (1-10080)')
                ->visible(
                    fn (callable $get): bool => $get('cache_enabled') === true && $get('cache_duration_preset') === 'custom'
                )
                ->live()
                ->afterStateUpdated(function ($state, callable $set): void {
                    if (is_numeric($state) && ProcessingHintsData::validateCustomMinutes((int) $state)) {
                        $set('configuration.processing_hints.cache_ttl', ProcessingHintsData::minutesToSeconds((int) $state));
                    }
                })
                ->helperText('Valid range: 1 minute to 7 days (10,080 minutes)')
                ->dehydrated(false),

            // Hidden field to store actual TTL value
            Hidden::make('configuration.processing_hints.cache_ttl')
                ->default($suggestedTtl)
                ->afterStateHydrated(function (callable $set, callable $get, $state): void {
                    // When the TTL is loaded from database, set the UI fields appropriately
                    if ($state !== null && is_numeric($state) && $state > 0) {
                        $ttl = (int) $state;
                        $presetOptions = [300, 900, 1800, 3600, 7200, 21600, 43200, 86400, 259200, 604800];

                        if (in_array($ttl, $presetOptions, true)) {
                            // It's a preset value - select it in the dropdown
                            $set('cache_duration_preset', $ttl);
                        } else {
                            // It's a custom value - show custom input with minutes
                            $set('cache_duration_preset', 'custom');
                            $set('cache_custom_minutes', ProcessingHintsData::secondsToMinutes($ttl));
                        }
                    }
                })
                ->dehydrated(),
        ]);
    }

    /**
     * Calculate query complexity score for smart recommendations
     */
    public static function calculateComplexityScore(?CustomReport $customReport): int
    {
        if (! $customReport instanceof CustomReport) {
            return 1;
        }

        $score = 0;

        // Add points for filters
        if (! empty($customReport->filters)) {
            $score += count($customReport->filters);
        }

        // Add points for relationships
        if (! empty($customReport->columns)) {
            foreach ($customReport->columns as $column) {
                $hasRelationship = is_array($column)
                    ? ! empty($column['relationship'])
                    : (! empty($column->relationship ?? false));

                if ($hasRelationship) {
                    $score += 2; // Relationships are more expensive
                }
            }
        }

        return max(1, $score); // Minimum score of 1
    }

    public static function getWidgetConfigurationAction(?object $context): Action
    {
        return Action::make('configure_widget')
            ->icon('heroicon-o-cog-6-tooth')
            ->hiddenLabel()
            ->tooltip(__('data-lens::data-lens.widgets.configure_tooltip'))
            ->color('gray')
            ->size('sm')
            ->modalHeading(__('data-lens::data-lens.widgets.configure_modal_title'))
            ->modalDescription(__('data-lens::data-lens.widgets.configure_modal_description'))
            ->modalWidth('4xl')
            ->schema([
                // Hidden field to store widget type in modal context
                Hidden::make('widget_type'),

                // Widget Type Selection Message
                TextEntry::make('widget_type_selection')
                    ->label('Widget Configuration')
                    ->state('Please select a widget type first to configure its options.')
                    ->visible(fn (callable $get): bool => empty($get('widget_type'))),

                // Stat Widget Configuration (only for stats_overview type)
                Grid::make(1)->schema(
                    StatWidgetConfigurationForm::getFullSchema(
                        $context && method_exists($context, 'getSummaryRecord') ? $context->getSummaryRecord() : null
                    )
                )
                    ->visible(fn (callable $get): bool => $get('widget_type') === 'stats_overview'),

                // Chart Widget Behavior Section
                Grid::make(2)->schema([
                    Toggle::make('show_legend_display')
                        ->label(__('data-lens::data-lens.widgets.show_legend'))
                        ->helperText(__('data-lens::data-lens.widgets.show_legend_help'))
                        ->default(true)
                        ->visible(fn (callable $get): bool => $get('widget_type') === 'chart'),

                    Toggle::make('enable_animations_display')
                        ->label(__('data-lens::data-lens.widgets.enable_animations'))
                        ->helperText(__('data-lens::data-lens.widgets.enable_animations_help'))
                        ->default(true),
                ])
                    ->visible(fn (callable $get): bool => $get('widget_type') === 'chart'),

                // Refresh Configuration
                Select::make('refresh_interval_display')
                    ->label(__('data-lens::data-lens.widgets.auto_refresh'))
                    ->options([
                        'never' => __('data-lens::data-lens.widgets.refresh_never'),
                        5 => __('data-lens::data-lens.widgets.refresh_5s'),
                        10 => __('data-lens::data-lens.widgets.refresh_10s'),
                        30 => __('data-lens::data-lens.widgets.refresh_30s'),
                        60 => __('data-lens::data-lens.widgets.refresh_1m'),
                        300 => __('data-lens::data-lens.widgets.refresh_5m'),
                        'custom' => __('data-lens::data-lens.widgets.refresh_custom'),
                    ])
                    ->default('never')
                    ->live()
                    ->afterStateUpdated(function ($state, callable $set): void {
                        // Clear custom value when switching to a preset option
                        if ($state !== 'custom') {
                            $set('refresh_interval_custom', null);
                        }
                    })
                    ->helperText(function (callable $get): string {
                        $baseHelp = __('data-lens::data-lens.widgets.auto_refresh_help');
                        $cacheTtl = static::getCacheTtlFromContext($get);

                        if ($cacheTtl === null || $cacheTtl === 0) {
                            return $baseHelp;
                        }

                        $processingHints = new ProcessingHintsData(cacheTtl: $cacheTtl);
                        $formattedTtl = $processingHints->getFormattedDuration();

                        return $baseHelp . "\n\n⚠️ Note: Data is cached for {$formattedTtl}. Polling faster than this won't show new data.";
                    }),

                // Custom Refresh Interval Input
                TextInput::make('refresh_interval_custom')
                    ->label(__('data-lens::data-lens.widgets.custom_refresh_interval'))
                    ->numeric()
                    ->suffix('seconds')
                    ->visible(fn (callable $get): bool => $get('refresh_interval_display') === 'custom')
                    ->minValue(function (callable $get): int {
                        $cacheTtl = static::getCacheTtlFromContext($get);

                        return $cacheTtl > 0 ? $cacheTtl : 1;
                    })
                    ->helperText(function (callable $get): string {
                        $cacheTtl = static::getCacheTtlFromContext($get);

                        if ($cacheTtl === null || $cacheTtl === 0) {
                            return 'Enter interval in seconds (minimum 1 second)';
                        }

                        $processingHints = new ProcessingHintsData(cacheTtl: $cacheTtl);
                        $formattedTtl = $processingHints->getFormattedDuration();

                        return "Minimum value: {$cacheTtl} seconds (cache TTL: {$formattedTtl})";
                    })
                    ->placeholder(function (callable $get): string {
                        $cacheTtl = static::getCacheTtlFromContext($get);

                        return $cacheTtl > 0 ? "Min: {$cacheTtl}s" : 'Enter seconds';
                    }),
            ])
            ->fillForm(function (callable $get): array {
                $statConfig = $get('custom_options')['stat_configuration'] ?? [];
                $existingStats = $statConfig['stats'] ?? [];
                $widgetType = $get('widget_type') ?? 'stats_overview';
                $refreshInterval = $get('refresh_interval');

                // Get cache TTL to use as default for new widgets
                $cacheTtl = static::getCacheTtlFromContext($get);

                // If no refresh interval is set (new widget), default to cache TTL
                if ($refreshInterval === null && $cacheTtl !== null && $cacheTtl > 0) {
                    $refreshInterval = $cacheTtl;
                }

                // Determine if the current refresh interval is a preset or custom value
                $presetValues = ['never', 5, 10, 30, 60, 300];
                $refreshDisplay = $refreshInterval;
                $refreshCustom = null;

                if ($refreshInterval !== null && $refreshInterval !== 'never' && ! in_array($refreshInterval, $presetValues)) {
                    $refreshDisplay = 'custom';
                    $refreshCustom = $refreshInterval;
                }

                return [
                    'widget_type' => $widgetType,
                    'stats' => $existingStats,
                    'show_grouped_rows_as_stats' => $statConfig['show_grouped_rows_as_stats'] ?? false,
                    'grouping_label_column' => $statConfig['grouping_label_column'] ?? null,
                    'value_aggregation_id' => $statConfig['value_aggregation_id'] ?? null,
                    'show_legend_display' => $get('show_legend') ?? true,
                    'enable_animations_display' => $get('enable_animations') ?? true,
                    'refresh_interval_display' => $refreshDisplay ?? 'never',
                    'refresh_interval_custom' => $refreshCustom,
                ];
            })
            ->action(function (array $data, callable $set, callable $get): void {
                // Handle stat configuration (including grouped rows mode)
                $existingOptions = $get('custom_options') ?? [];
                $statConfig = [
                    'stats' => $data['stats'] ?? [],
                    'show_grouped_rows_as_stats' => $data['show_grouped_rows_as_stats'] ?? false,
                    'grouping_label_column' => $data['grouping_label_column'] ?? null,
                    'value_aggregation_id' => $data['value_aggregation_id'] ?? null,
                ];
                $existingOptions['stat_configuration'] = $statConfig;
                $set('custom_options', $existingOptions);

                // Handle chart configuration
                $set('show_legend', $data['show_legend_display'] ?? true);
                $set('enable_animations', $data['enable_animations_display'] ?? true);

                // Handle refresh interval - use custom value if 'custom' selected, otherwise use preset
                $refreshInterval = $data['refresh_interval_display'];
                if ($refreshInterval === 'custom') {
                    $refreshInterval = empty($data['refresh_interval_custom']) ? null : (int) $data['refresh_interval_custom'];
                } elseif ($refreshInterval === 'never') {
                    $refreshInterval = null;
                }

                $set('refresh_interval', $refreshInterval);
            });
    }

    public static function getAggregationTypeField(): Select
    {
        return Select::make('type')
            ->label(__('data-lens::data-lens.fields.type'))
            ->options([
                ColumnType::TEXT->value => __('data-lens::data-lens.enums.column_type.text'),
                ColumnType::BADGE->value => __('data-lens::data-lens.enums.column_type.badge'),
                ColumnType::NUMBER->value => __('data-lens::data-lens.enums.column_type.number'),
                ColumnType::DATE->value => __('data-lens::data-lens.enums.column_type.date'),
                ColumnType::DATE_TIME->value => __('data-lens::data-lens.enums.column_type.datetime'),
                ColumnType::MONEY->value => __('data-lens::data-lens.enums.column_type.money'),
            ])
            ->default(fn (callable $get): string => static::getDefaultAggregationType($get('function'), $get('source_column')))
            ->required()
            ->live()
            ->suffixActions([
                static::getAggregationFormatConfigAction(),
            ]);
    }

    public static function getAggregationFormatConfigAction(): Action
    {
        $formatConfigAction = new FormatConfigAction;

        return $formatConfigAction->build();
    }

    public static function getAggregationFormatField(): Hidden
    {
        return Hidden::make('format')
            ->default([])
            ->dehydrated();
    }

    /**
     * Determine the default aggregation type based on function and source column
     */
    public static function getDefaultAggregationType(?string $function, ?string $sourceColumn): string
    {
        // If no function is selected, default to text
        if (in_array($function, [null, '', '0'], true)) {
            return ColumnType::TEXT->value;
        }

        // COUNT functions always return numbers
        if (in_array($function, [AggregateFunction::COUNT->value, AggregateFunction::COUNT_DISTINCT->value], true)) {
            return ColumnType::NUMBER->value;
        }

        // For mathematical aggregations (sum, avg, min, max)
        if (in_array($function, [AggregateFunction::SUM->value, AggregateFunction::AVG->value, AggregateFunction::MIN->value, AggregateFunction::MAX->value], true)) {
            // Check if source column suggests money formatting
            if ($sourceColumn && static::shouldUseMoneyType($sourceColumn)) {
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
    protected static function shouldUseMoneyType(string $column): bool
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

    /**
     * Get the current cache TTL from the form context
     */
    protected static function getCacheTtlFromContext(callable $get): ?int
    {
        $cacheEnabled = $get('../../cache_enabled');

        if (! $cacheEnabled) {
            return null;
        }

        $cacheTtl = $get('../../configuration.processing_hints.cache_ttl');

        return is_numeric($cacheTtl) ? (int) $cacheTtl : null;
    }

    /**
     * Determine if a column is numeric based on its type from the parent report
     *
     * Returns true for NUMBER and MONEY column types only.
     * This ensures SUM/AVG work correctly across all database drivers (MySQL, PostgreSQL, SQLite).
     */
    protected static function isNumericColumn(?string $columnName, ?CustomReport $customReport): bool
    {
        // If no column name provided, can't determine - assume numeric to be permissive
        if (in_array($columnName, [null, '', '0'], true)) {
            return true;
        }

        // If custom report available, try to get type from report columns
        if ($customReport instanceof CustomReport) {
            $reportDataService = new ReportDataService;
            $reportColumns = $reportDataService->getColumns($customReport);

            // Convert column name to Filament format for comparison
            // Form values use '::' format, but column names use '__' format
            $filamentColumnName = str_replace('::', '__', $columnName);

            foreach ($reportColumns as $column) {
                if ($column->getName() === $filamentColumnName) {
                    $extraAttributes = $column->getExtraAttributes();
                    $columnType = $extraAttributes['data-lens-type'] ?? null;

                    if ($columnType !== null) {
                        return ColumnTypeResolver::isNumericType($columnType);
                    }
                }
            }
        }

        // Fallback: Use name-based heuristics
        return ColumnTypeResolver::matchesNumericPatterns($columnName);
    }
}
