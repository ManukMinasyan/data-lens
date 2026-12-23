<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\Schemas;

use Exception;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\Str;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\ReportDataService;

class StatWidgetConfigurationForm
{
    public static function getFullSchema(CustomReportSummary | CustomReport | null $summaryOrReport): array
    {
        $groupingColumns = static::getGroupingColumnsFromSummary($summaryOrReport);
        $aggregations = static::getAggregationsFromSummary($summaryOrReport);
        $hasGroupingColumns = $groupingColumns !== [];

        return [
            Toggle::make('show_grouped_rows_as_stats')
                ->label(__('data-lens::data-lens.widgets.show_grouped_rows_as_stats'))
                ->helperText(__('data-lens::data-lens.widgets.show_grouped_rows_as_stats_help'))
                ->live()
                ->disabled(! $hasGroupingColumns)
                ->visible($hasGroupingColumns),

            Grid::make(2)->schema([
                Select::make('grouping_label_column')
                    ->label(__('data-lens::data-lens.widgets.grouping_label_column'))
                    ->options($groupingColumns)
                    ->required()
                    ->placeholder(__('data-lens::data-lens.widgets.select_grouping_column_placeholder')),

                Select::make('value_aggregation_id')
                    ->label(__('data-lens::data-lens.widgets.value_aggregation'))
                    ->options($aggregations)
                    ->required()
                    ->placeholder(__('data-lens::data-lens.widgets.select_aggregation_placeholder')),
            ])
                ->visible(fn (callable $get): bool => $get('show_grouped_rows_as_stats') === true),

            static::getStatConfigurationRepeater($summaryOrReport)
                ->visible(fn (callable $get): bool => $get('show_grouped_rows_as_stats') !== true),
        ];
    }

    protected static function getGroupingColumnsFromSummary(CustomReportSummary | CustomReport | null $summaryOrReport): array
    {
        if (! $summaryOrReport instanceof CustomReportSummary) {
            return [];
        }

        $config = $summaryOrReport->configuration;
        $groupingColumns = $config['grouping']['columns'] ?? [];
        $columnLabels = static::getReportColumnLabels($summaryOrReport);

        $options = [];
        foreach ($groupingColumns as $column) {
            $fieldName = $column['field_name'] ?? '';
            if ($fieldName !== '') {
                $options[$fieldName] = $columnLabels[$fieldName] ?? $fieldName;
            }
        }

        return $options;
    }

    protected static function getReportColumnLabels(CustomReportSummary $summary): array
    {
        $report = $summary->customReport;
        if (! $report) {
            return [];
        }

        $reportColumns = $report->columns ?? [];
        $labels = [];

        foreach ($reportColumns as $column) {
            $field = is_array($column) ? ($column['field'] ?? '') : ($column->field ?? '');
            $label = is_array($column) ? ($column['label'] ?? $field) : ($column->label ?? $field);
            $relationship = is_array($column) ? ($column['relationship'] ?? null) : ($column->relationship ?? null);

            if ($field === '') {
                continue;
            }

            // For relationship columns, store with dot notation (e.g., "brand.name")
            if ($relationship !== null) {
                $labels[$relationship . '.' . $field] = $label;
            }

            $labels[$field] = $label;
        }

        return $labels;
    }

    public static function getStatConfigurationRepeater(CustomReportSummary | CustomReport | null $summaryOrReport): Repeater
    {
        $availableColumns = static::getAvailableColumns($summaryOrReport);

        return Repeater::make('stats')
            ->label(__('data-lens::data-lens.widgets.statistics_configuration'))
            ->required(fn (callable $get): bool => $get('show_grouped_rows_as_stats') !== true)
            ->schema([
                static::getStatIdField(),

                Grid::make(2)->schema([
                    static::getStatLabelField(),
                    static::getDisplayTypeField(),
                ]),

                Grid::make(2)->schema([
                    static::getSourceColumnField($availableColumns),
                    static::getAggregationFunctionField(),
                ]),

                Grid::make(3)->schema([
                    static::getStatIconField(),
                    static::getActiveToggleField(),
                    static::getSortOrderField(),
                ]),

                static::getDescriptionField(),
                static::getDescriptionIconField(),

                static::getFormatOptionsField(),
            ])
            ->defaultItems(1)
            ->minItems(1)
            ->maxItems(6)
            ->columnSpanFull()
            ->collapsible()
            ->cloneable()
            ->reorderable()
            ->itemLabel(fn (array $state): ?string => $state['label'] ?? __('data-lens::data-lens.widgets.new_statistic'))
            ->addActionLabel(__('data-lens::data-lens.widgets.add_statistic'))
            ->helperText(__('data-lens::data-lens.widgets.stats_configuration_help'));
    }

    protected static function getStatIdField(): Hidden
    {
        return Hidden::make('id')
            ->afterStateHydrated(function (callable $set, $state): void {
                if (empty($state)) {
                    $set('id', uniqid('stat_'));
                }
            })
            ->dehydrated();
    }

    protected static function getStatLabelField(): TextInput
    {
        return TextInput::make('label')
            ->label(__('data-lens::data-lens.widgets.display_label'))
            ->required()
            ->placeholder(__('data-lens::data-lens.widgets.display_label_placeholder'))
            ->live(onBlur: true)
            ->afterStateUpdated(function ($state, callable $set, callable $get): void {
                if (empty($get('id')) || str_starts_with((string) $get('id'), 'stat_')) {
                    $set('id', 'stat_' . Str::slug($state));
                }
            })
            ->columnSpanFull();
    }

    protected static function getSourceColumnField(array $availableColumns): Select
    {
        return Select::make('source_column')
            ->label(__('data-lens::data-lens.widgets.data_column'))
            ->options($availableColumns)
            ->required()
            ->placeholder(__('data-lens::data-lens.widgets.select_column_placeholder'))
            ->live()
            ->afterStateUpdated(function (?string $state, callable $set, callable $get): void {
                $displayType = static::suggestDisplayType($state, $get('aggregation_function'));
                $set('display_type', $displayType->value);
            });
    }

    protected static function getAggregationFunctionField(): Select
    {
        return Select::make('aggregation_function')
            ->label(__('data-lens::data-lens.widgets.calculation_method'))
            ->options([
                'count' => __('data-lens::data-lens.enums.aggregate_function.count'),
                'count_distinct' => __('data-lens::data-lens.enums.aggregate_function.count_distinct'),
                'sum' => __('data-lens::data-lens.enums.aggregate_function.sum'),
                'avg' => __('data-lens::data-lens.enums.aggregate_function.avg'),
                'min' => __('data-lens::data-lens.enums.aggregate_function.min'),
                'max' => __('data-lens::data-lens.enums.aggregate_function.max'),
            ])
            ->required()
            ->default('count')
            ->live()
            ->afterStateUpdated(function (?string $state, callable $set, callable $get): void {
                $displayType = static::suggestDisplayType($get('source_column'), $state);
                $set('display_type', $displayType->value);
            });
    }

    protected static function getDisplayTypeField(): Select
    {
        return Select::make('display_type')
            ->label(__('data-lens::data-lens.widgets.display_format'))
            ->options([
                ColumnType::NUMBER->value => __('data-lens::data-lens.widgets.format_number'),
                ColumnType::MONEY->value => __('data-lens::data-lens.widgets.format_money'),
                ColumnType::TEXT->value => __('data-lens::data-lens.widgets.format_text'),
            ])
            ->required()
            ->default(ColumnType::NUMBER->value);
    }

    protected static function getStatIconField(): TextInput
    {
        return TextInput::make('icon')
            ->label(__('data-lens::data-lens.widgets.icon_optional'))
            ->placeholder(__('data-lens::data-lens.widgets.icon_placeholder'));
    }

    protected static function getDescriptionField(): TextInput
    {
        return TextInput::make('description')
            ->label(__('data-lens::data-lens.widgets.description_optional'))
            ->placeholder(__('data-lens::data-lens.widgets.description_placeholder'))
            ->helperText(__('data-lens::data-lens.widgets.description_help'));
    }

    protected static function getDescriptionIconField(): TextInput
    {
        return TextInput::make('description_icon')
            ->label(__('data-lens::data-lens.widgets.description_icon_optional'))
            ->placeholder(__('data-lens::data-lens.widgets.description_icon_placeholder'))
            ->visible(fn (callable $get): bool => ! empty($get('description')))
            ->helperText(__('data-lens::data-lens.widgets.description_icon_help'));
    }

    protected static function getFormatOptionsField(): Hidden
    {
        return Hidden::make('format_options')
            ->default([])
            ->dehydrated();
    }

    protected static function getActiveToggleField(): Toggle
    {
        return Toggle::make('is_active')
            ->label(__('data-lens::data-lens.widgets.active'))
            ->default(true)
            ->helperText(__('data-lens::data-lens.widgets.active_help'));
    }

    protected static function getSortOrderField(): TextInput
    {
        return TextInput::make('sort_order')
            ->label(__('data-lens::data-lens.widgets.stat_display_order'))
            ->numeric()
            ->default(0)
            ->helperText(__('data-lens::data-lens.widgets.stat_display_order_help'));
    }

    protected static function getAvailableColumns(CustomReportSummary | CustomReport | null $summaryOrReport): array
    {
        if (! $summaryOrReport) {
            return [];
        }

        if ($summaryOrReport instanceof CustomReportSummary) {
            return static::getAggregationsFromSummary($summaryOrReport);
        }

        return static::getColumnsFromReport($summaryOrReport);
    }

    protected static function getAggregationsFromSummary(CustomReportSummary | CustomReport | null $summaryOrReport): array
    {
        if (! $summaryOrReport instanceof CustomReportSummary) {
            return [];
        }

        $config = $summaryOrReport->configuration;
        $aggregations = $config['aggregations'] ?? [];

        $availableColumns = [];
        foreach ($aggregations as $aggregation) {
            $id = $aggregation['id'] ?? '';
            $label = $aggregation['label'] ?? $id;
            if ($id !== '') {
                $availableColumns[$id] = $label;
            }
        }

        return $availableColumns;
    }

    protected static function getColumnsFromReport(CustomReport $customReport): array
    {
        try {
            $reportDataService = app(ReportDataService::class);
            $columns = $reportDataService->getColumns($customReport);

            $availableColumns = [];
            foreach ($columns as $column) {
                $availableColumns[$column->getName()] = $column->getLabel();
            }

            return $availableColumns;
        } catch (Exception) {
            return [];
        }
    }

    protected static function suggestDisplayType(?string $columnName, ?string $function): ColumnType
    {
        if (in_array($function, ['count', 'count_distinct'], true)) {
            return ColumnType::NUMBER;
        }

        if ($columnName && static::shouldUseMoneyType($columnName)) {
            return ColumnType::MONEY;
        }

        if (in_array($function, ['sum', 'avg', 'min', 'max'])) {
            return ColumnType::NUMBER;
        }

        return ColumnType::TEXT;
    }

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
}
