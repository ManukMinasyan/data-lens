<?php

declare(strict_types=1);

namespace Padmission\DataLens\Contracts;

use Illuminate\Database\Eloquent\Builder;

interface ConditionContract
{
    /**
     * Get the type of condition.
     */
    public function getType(): string;

    /**
     * Apply the condition to the query.
     */
    public function apply(Builder $query, array $conditions): Builder;

    /**
     * Add a new filter condition.
     *
     * @return $this
     */
    public function addFilter(string $filterId, mixed $value, ?string $operator = null);

    /**
     * Add a nested condition.
     *
     * @return $this
     */
    public function addNestedCondition(callable $callback, string $boolean = 'and');

    /**
     * Get the conditions.
     */
    public function getConditions(): array;
}
