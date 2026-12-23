<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies\Aggregate;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class BooleanConditionHandler
{
    public function apply(Builder | QueryBuilder $query, array $condition, string $method): void
    {
        $field = $condition['field'];
        $operator = strtolower((string) $condition['operator']);

        switch ($operator) {
            case 'is_true':
                $query->{$method}($field, '=', true);

                break;

            case 'is_false':
                $query->{$method}($field, '=', false);

                break;
        }
    }
}
