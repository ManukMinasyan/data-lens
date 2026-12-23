<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\Table\Strategies\AggregateFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\BooleanFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\CustomFieldFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\DateFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\FilterStrategyInterface;
use Padmission\DataLens\Filters\Table\Strategies\NumberFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\RelationshipFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\SelectFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\TextFilterStrategy;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Utils;

class FilterContext
{
    /**
     * Cache of strategy instances for performance
     *
     * @var array<class-string<FilterStrategyInterface>, FilterStrategyInterface>
     */
    private array $strategyCache = [];

    /**
     * Get the appropriate filter strategy based on filter expression
     */
    protected function getStrategy(FilterExpression $filter, string $baseModel): FilterStrategyInterface
    {
        // For relationship expressions
        if ($filter instanceof RelationshipExpression) {
            return $this->getCachedStrategy(RelationshipFilterStrategy::class);
        }

        // For aggregate expressions
        if ($filter instanceof AggregateFilterExpression) {
            return $this->getCachedStrategy(AggregateFilterStrategy::class);
        }

        // For field expressions
        if ($filter instanceof FieldExpression) {
            // Check if it's a custom field
            if ($filter->data->field !== null &&
                Utils::integrationCustomFieldsEnabled() &&
                ModelService::isCustomField($filter->data->field)) {
                return $this->getCachedStrategy(CustomFieldFilterStrategy::class);
            }

            // Determine filter type based on the field and operator
            $filterType = $this->determineFilterType($filter, $baseModel);

            return match ($filterType) {
                FilterType::NUMBER => $this->getCachedStrategy(NumberFilterStrategy::class),
                FilterType::DATE => $this->getCachedStrategy(DateFilterStrategy::class),
                FilterType::BOOLEAN => $this->getCachedStrategy(BooleanFilterStrategy::class),
                FilterType::SELECT => $this->getCachedStrategy(SelectFilterStrategy::class),
                FilterType::AGGREGATE => $this->getCachedStrategy(AggregateFilterStrategy::class),
                default => $this->getCachedStrategy(TextFilterStrategy::class) // Default to text filter if type not recognized
            };
        }

        // Default strategy
        return $this->getCachedStrategy(TextFilterStrategy::class);
    }

    /**
     * Determine the filter type based on the field expression
     */
    protected function determineFilterType(FieldExpression $filter, string $baseModel): FilterType
    {
        // Examine the operator to determine the filter type
        $operator = $filter->data->operator;

        // There should be a more robust way to determine the filter type
        // This is a simplified approach
        if (str_starts_with((string) $operator, 'is_true') || str_starts_with((string) $operator, 'is_false')) {
            return FilterType::BOOLEAN;
        }

        // Check for date operators BEFORE checking for 'in' to avoid false positives with 'in_the_last' and 'in_the_next'
        if (in_array($operator, ['today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'last_year', 'in_the_last', 'in_the_next', 'last_x_days', 'last_x_weeks', 'last_x_months', 'next_x_days', 'next_x_weeks', 'next_x_months'])) {
            return FilterType::DATE;
        }

        if (str_starts_with((string) $operator, 'in') || str_starts_with((string) $operator, 'not_in')) {
            return FilterType::SELECT;
        }

        // Use field inspection to determine type
        return FilterTypeResolver::resolve($filter->data->field ?? '', $baseModel);
    }

    /**
     * Get or create a strategy instance from cache
     *
     * @param  class-string<FilterStrategyInterface>  $strategyClass
     */
    protected function getCachedStrategy(string $strategyClass): FilterStrategyInterface
    {
        $this->strategyCache[$strategyClass] ??= new $strategyClass;

        return $this->strategyCache[$strategyClass];
    }

    /**
     * Apply filter to the query builder
     *
     * @param  string|null  $tableName  Table name for qualifying fields in relationships
     */
    public function applyFilter(Builder $query, FilterExpression $filter, string $baseModel, ?string $tableName = null): Builder
    {
        if ($filter instanceof FieldExpression && ($refused = $this->refusedField($filter, $baseModel, $tableName)) !== null) {
            throw self::fieldNotAllowed($refused);
        }

        // Pick the strategy from the unqualified field name. FilterTypeResolver
        // cannot resolve table-qualified columns; resolving after qualification
        // silently mis-types non-text fields and drops their conditions.
        $strategy = $this->getStrategy($filter, $baseModel);

        // If filter is a field expression and table name is provided, qualify the field
        if ($filter instanceof FieldExpression && ! in_array($tableName, [null, '', '0'], true)) {
            // Make a copy of the filter to avoid modifying the original
            $filter = clone $filter;

            // Qualify the field with the table name only if it's not a custom field
            if ($filter->data->field !== null && ! str_contains($filter->data->field, '.') && ! ModelService::isCustomField($filter->data->field)) {
                $filter->data->field = $tableName . '.' . $filter->data->field;
            }

            if (
                $filter->data->valueSource === 'field'
                && $filter->data->valueField !== null
                && ! str_contains($filter->data->valueField, '.')
                && ! ModelService::isCustomField($filter->data->valueField)
            ) {
                $filter->data->valueField = $tableName . '.' . $filter->data->valueField;
            }
        }

        return $strategy->apply($query, $filter, $baseModel);
    }

    public static function fieldNotAllowed(string $field): InvalidReportDefinition
    {
        return InvalidReportDefinition::because(__('data-lens::data-lens.builder.errors.filter_field_not_allowed', [
            'field' => str($field)->afterLast('::')->afterLast('.')->before('->')->lower()->headline()->toString(),
        ]));
    }

    private function refusedField(FieldExpression $filter, string $baseModel, ?string $tableName): ?string
    {
        if ($filter->data->field !== null && $filter->data->field !== '' && ! $this->isFilterColumnAllowed($baseModel, $filter->data->field, $tableName)) {
            return $filter->data->field;
        }

        if (
            $filter->data->valueSource === 'field'
            && $filter->data->valueField !== null
            && $filter->data->valueField !== ''
            && ! $this->isFilterColumnAllowed($baseModel, $filter->data->valueField, $tableName)
        ) {
            return $filter->data->valueField;
        }

        return null;
    }

    private function isFilterColumnAllowed(string $baseModel, string $field, ?string $tableName): bool
    {
        if (ModelService::isCustomField($field)) {
            return ModelService::isFieldAllowed($baseModel, $field);
        }

        if (ModelService::isVirtualColumn($field)) {
            return true;
        }

        $bare = $field;

        if ($tableName !== null && str_starts_with($bare, $tableName . '.')) {
            $bare = substr($bare, strlen($tableName) + 1);
        } elseif (str_contains($bare, '.')) {
            // A qualifier must name this model's table or one of its allowed relationships.
            return ModelService::isFieldAllowed($baseModel, $bare);
        }

        // For JSON paths like `settings->secret`, check the root column name too.
        $rootColumn = str_contains($bare, '->') ? explode('->', $bare, 2)[0] : $bare;

        return ModelService::isFieldAllowed($baseModel, $rootColumn);
    }
}
