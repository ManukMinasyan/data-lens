<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Filters\TableRepeater\DataTransformer;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class ReportDefinition extends Data
{
    /**
     * @param  array<int, ColumnData>  $columns
     * @param  array<int, FilterGroupData>  $filterGroups
     * @param  array<int, SummaryDefinition>  $summaries
     */
    public function __construct(
        public string $dataModel,
        #[DataCollectionOf(ColumnData::class)]
        public array $columns,
        #[DataCollectionOf(FilterGroupData::class)]
        public array $filterGroups = [],
        #[DataCollectionOf(SummaryDefinition::class)]
        public array $summaries = [],
    ) {}

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public static function prepareForPipeline(array $properties): array
    {
        foreach (['columns', 'filter_groups', 'summaries'] as $key) {
            if (array_key_exists($key, $properties)) {
                $properties[$key] ??= [];
            }
        }

        foreach ($properties['columns'] ?? [] as $index => $column) {
            if (is_array($column) && is_array($column['settings'] ?? null) && ! array_key_exists('classification', $column['settings'])) {
                $classification = $column['classification'] ?? null;
                $properties['columns'][$index]['settings']['classification'] = $classification instanceof ColumnClassification
                    ? $classification
                    : ColumnClassification::tryFrom((string) $classification);
            }
        }

        return $properties;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return json_decode($this->toJson(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public function toComparableArray(): array
    {
        $stored = $this->toArray();

        return [
            ...$stored,
            'columns' => array_map($this->comparableColumn(...), $stored['columns']),
            'filter_groups' => $this->comparableFilterGroups(),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    public function comparableFilterGroups(): array
    {
        // The edit form stores filters through transformForDatabase, folding a legacy value_array into value.
        return self::canonical(DataTransformer::transformForDatabase($this->toArray()['filter_groups']));
    }

    /**
     * @return array<int, mixed>
     */
    public function canonicalFilterGroups(): array
    {
        // A group or condition stored without an id gets a fresh one on every read.
        return self::canonical($this->toArray()['filter_groups']);
    }

    /**
     * @param  array<string, mixed>  $column
     * @return array<string, mixed>
     */
    private function comparableColumn(array $column): array
    {
        // The edit form fills a missing classification in on save, so compare the column as it will be stored.
        $column['classification'] ??= filled($column['aggregate_function'] ?? null)
            ? ColumnClassification::AGGREGATE->value
            : ColumnClassification::SIMPLE->value;

        // Queries read a column's settings only for its aggregate filters; the edit form fills empty settings in on save.
        $aggregateFilters = $column['settings']['aggregate_filters'] ?? null;

        $column['settings'] = in_array($aggregateFilters, [null, []], true) ? null : [
            'aggregate_filters' => $aggregateFilters,
            'aggregate_filters_logic_operator' => $column['settings']['aggregate_filters_logic_operator'] ?? LogicOperator::AND->value,
        ];

        return $column;
    }

    /**
     * @param  array<int|string, mixed>  $node
     * @return array<int|string, mixed>
     */
    private static function canonical(array $node): array
    {
        if (array_key_exists('type', $node) && array_key_exists('data', $node)) {
            unset($node['id']);
        }

        // MySQL returns JSON object keys sorted, so key order is not a difference.
        if (! array_is_list($node)) {
            ksort($node);
        }

        return array_map(fn (mixed $value): mixed => is_array($value) ? self::canonical($value) : $value, $node);
    }
}
