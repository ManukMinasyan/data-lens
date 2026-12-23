<?php

declare(strict_types=1);

namespace Padmission\DataLens\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Data\Filters\RelationshipExpressionContent;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Utils;
use Spatie\LaravelData\DataCollection;

class FilterDataCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): DataCollection
    {
        $data = json_decode((string) $value, true);

        $data = self::normalizeGroups($data);

        return FilterGroupData::collect($data, DataCollection::class)
            ->map($this->processFilterGroup(...));
    }

    /**
     * @param  array<int, mixed>|null  $data
     * @return array<int, array<string, mixed>>
     */
    public static function normalizeGroups(?array $data): array
    {
        if ($data === null || $data === []) {
            return [];
        }

        return array_values(array_filter(
            array_map(function ($item) {
                if (! is_array($item)) {
                    return $item;
                }

                $item['type'] ??= 'filter_group';

                $item['data'] ??= ['expressions' => [], 'logic_operator' => 'and'];

                return $item;
            }, $data),
            fn ($item): bool => is_array($item) && isset($item['data']),
        ));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        if ($value instanceof DataCollection) {
            $value = $value->toArray();
        }

        return json_encode($value);
    }

    protected function processFilterGroup(FilterGroupData $group): FilterGroupData
    {
        $group->data->expressions = $group->data->expressions
            ->toCollection()
            ->filter($this->shouldIncludeExpression(...));

        return $group;
    }

    protected function shouldIncludeExpression(FilterExpression $expression): bool
    {
        if ($this->isDisabledAggregateExpression($expression)) {
            return false;
        }

        return $this->shouldIncludeCustomFieldExpression($expression);
    }

    private function isDisabledAggregateExpression(FilterExpression $expression): bool
    {
        return $this->isAggregateExpression($expression) && ! Utils::isAggregateFiltersEnabled();
    }

    private function isAggregateExpression(FilterExpression $expression): bool
    {
        return $expression instanceof AggregateFilterExpression || $expression->type === 'aggregate_filter';
    }

    private function shouldIncludeCustomFieldExpression(FilterExpression $expression): bool
    {
        if (Utils::integrationCustomFieldsEnabled()) {
            return true;
        }

        return $this->processCustomFieldExpression($expression);
    }

    private function processCustomFieldExpression(FilterExpression $expression): bool
    {
        if ($this->isRelationshipExpression($expression)) {
            $this->filterCustomFieldsFromRelationship($expression);

            return true;
        }

        return ! $this->isFieldExpressionWithCustomField($expression);
    }

    private function isRelationshipExpression(FilterExpression $expression): bool
    {
        return $expression->data instanceof RelationshipExpressionContent;
    }

    private function filterCustomFieldsFromRelationship(FilterExpression $expression): void
    {
        $expression->data->fields = $this->filterRelationshipFields($expression->data->fields);
    }

    private function isFieldExpressionWithCustomField(FilterExpression $expression): bool
    {
        return property_exists($expression->data, 'field') && ModelService::isCustomField($expression->data->field);
    }

    protected function filterRelationshipFields($fields): DataCollection | array
    {
        // Handle empty arrays
        if ($fields === []) {
            return [];
        }

        if ($fields instanceof DataCollection) {
            $filtered = $fields->toCollection()
                ->filter(fn (FilterExpression $expression): bool => ! ModelService::isCustomField($expression->data->field));

            return new DataCollection($fields->getDataClass(), $filtered->all());
        }

        // Handle non-empty arrays
        if (is_array($fields)) {
            return collect($fields)
                ->filter(function ($expression): bool {
                    // Handle both FilterExpression objects and plain arrays
                    if ($expression instanceof FilterExpression) {
                        return ! ModelService::isCustomField($expression->data->field);
                    }
                    // For plain arrays, check the field property
                    if (is_array($expression) && isset($expression['data']['field'])) {
                        return ! ModelService::isCustomField($expression['data']['field']);
                    }

                    return true;
                })
                ->toArray();
        }

        return [];
    }
}
