<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Summaries;

use Illuminate\Support\Str;
use Padmission\DataLens\Enums\XAxisType;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

class SummaryConfigurationData extends Data
{
    /** @param DataCollection<GroupingColumnData> $groupingColumns */
    /** @param DataCollection<AggregationData> $aggregations */
    public function __construct(
        public DataCollection $groupingColumns,
        public DataCollection $aggregations,
        public SearchConfigurationData $search,
        public ProcessingHintsData $processingHints,
    ) {}

    public static function fromArray(array $config): self
    {
        // Convert existing grouping columns format to new DTO format
        $groupingColumns = collect($config['grouping']['columns'] ?? [])
            ->map(function ($column): GroupingColumnData {
                if (is_array($column)) {
                    return new GroupingColumnData(
                        fieldName: $column['field_name'] ?? $column['fieldName'] ?? '',
                        groupBy: $column['group_by'] ?? $column['groupBy'] ?? null,
                        alias: $column['alias'] ?? null,
                        relationship: $column['relationship'] ?? null,
                        type: $column['type'] ?? null,
                        format: $column['format'] ?? [],
                    );
                }

                // Handle string format
                return new GroupingColumnData(
                    fieldName: (string) $column,
                    format: [],
                );
            });

        // Convert existing aggregations format to new DTO format
        $aggregations = collect($config['aggregations'] ?? [])
            ->map(fn ($agg): AggregationData => new AggregationData(
                id: $agg['id'] ?? Str::snake($agg['label'] ?? 'agg'),
                sourceColumn: $agg['source_column'] ?? $agg['sourceColumn'] ?? '',
                function: $agg['function'] ?? 'count',
                label: $agg['label'] ?? 'Aggregation',
                isReaggregation: $agg['is_reaggregation'] ?? false,
                specialHandling: $agg['special_handling'] ?? null,
                sourceColumnType: $agg['source_column_type'] ?? $agg['sourceColumnType'] ?? null,
            ));

        return new self(
            groupingColumns: GroupingColumnData::collect($groupingColumns->toArray(), DataCollection::class),
            aggregations: AggregationData::collect($aggregations->toArray(), DataCollection::class),
            search: SearchConfigurationData::from($config['search'] ?? []),
            processingHints: ProcessingHintsData::from($config['processing_hints'] ?? []),
        );
    }

    public function hasGrouping(): bool
    {
        return $this->groupingColumns->count() > 0;
    }

    public function hasAggregations(): bool
    {
        return $this->aggregations->count() > 0;
    }

    public function isTimeBased(): bool
    {
        return $this->groupingColumns
            ->toCollection()
            ->contains(fn (GroupingColumnData $column): bool => $column->isTimeBased());
    }

    public function getComplexityScore(): int
    {
        return $this->groupingColumns->count() + $this->aggregations->count();
    }

    public function suggestWidgetType(): string
    {
        // Time-based or multiple aggregations = Chart
        if ($this->isTimeBased() || $this->aggregations->count() > 1) {
            return 'chart';
        }

        // Single aggregation = Stats Overview
        return 'stats_overview';
    }

    public function suggestAxisConfiguration(): array
    {
        // Smart X-axis selection: prefer date fields, then first grouping column
        $xAxisSuggestion = $this->groupingColumns
            ->toCollection()
            ->first(fn (GroupingColumnData $col): bool => $col->isTimeBased())
            ?? $this->groupingColumns->first();

        // Smart Y-axis selection: prefer numeric aggregations
        $yAxisSuggestion = $this->aggregations
            ->toCollection()
            ->first(fn (AggregationData $agg): bool => in_array($agg->function, ['sum', 'avg', 'count']));

        return [
            'xAxisField' => $xAxisSuggestion?->fieldName,
            'xAxisType' => $xAxisSuggestion?->isTimeBased() ? XAxisType::TIME->value : XAxisType::CATEGORY->value,
            'yAxisField' => $yAxisSuggestion?->id,
            'yAxisType' => 'linear',
            'xAxisLabel' => $xAxisSuggestion?->getDisplayName(),
            'yAxisLabel' => $yAxisSuggestion?->label,
        ];
    }
}
