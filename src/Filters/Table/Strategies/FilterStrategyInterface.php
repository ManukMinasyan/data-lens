<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Filters\FilterExpression;

interface FilterStrategyInterface
{
    /**
     * Apply filter to the query builder
     *
     * @param  Builder  $query  The query being built
     * @param  FilterExpression  $filter  The filter expression to apply
     * @param  string  $baseModel  The model class name
     * @return Builder The modified query builder
     */
    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder;
}
