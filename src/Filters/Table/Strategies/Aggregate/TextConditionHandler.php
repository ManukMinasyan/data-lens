<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies\Aggregate;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Padmission\DataLens\Support\SqlLike;

class TextConditionHandler
{
    public function apply(Builder | QueryBuilder $query, array $condition, string $method): void
    {
        $field = $condition['field'];
        $operator = strtolower((string) $condition['operator']);
        $value = $condition['value'];

        switch ($operator) {
            case 'contains':
                $this->applyContains($query, $field, $value, $method);

                break;

            case 'not_contains':
                $this->applyNotContains($query, $field, $value, $method);

                break;

            case 'starts_with':
                $this->applyStartsWith($query, $field, $value, $method);

                break;

            case 'ends_with':
                $this->applyEndsWith($query, $field, $value, $method);

                break;

            case 'is_empty':
                $this->applyIsEmpty($query, $field, $method);

                break;

            case 'is_not_empty':
                $this->applyIsNotEmpty($query, $field, $method);

                break;
        }
    }

    private function applyContains(
        Builder | QueryBuilder $query,
        string $field,
        mixed $value,
        string $method
    ): void {
        if ($value !== null) {
            $boolean = str_starts_with(strtolower($method), 'or') ? 'or' : 'and';
            SqlLike::apply($query, $field, '%' . SqlLike::escape((string) $value) . '%', boolean: $boolean);
        }
    }

    private function applyNotContains(
        Builder | QueryBuilder $query,
        string $field,
        mixed $value,
        string $method
    ): void {
        if ($value !== null) {
            $boolean = str_starts_with(strtolower($method), 'or') ? 'or' : 'and';
            SqlLike::apply($query, $field, '%' . SqlLike::escape((string) $value) . '%', negate: true, boolean: $boolean);
        }
    }

    private function applyStartsWith(
        Builder | QueryBuilder $query,
        string $field,
        mixed $value,
        string $method
    ): void {
        if ($value !== null) {
            $boolean = str_starts_with(strtolower($method), 'or') ? 'or' : 'and';
            SqlLike::apply($query, $field, SqlLike::escape((string) $value) . '%', boolean: $boolean);
        }
    }

    private function applyEndsWith(
        Builder | QueryBuilder $query,
        string $field,
        mixed $value,
        string $method
    ): void {
        if ($value !== null) {
            $boolean = str_starts_with(strtolower($method), 'or') ? 'or' : 'and';
            SqlLike::apply($query, $field, '%' . SqlLike::escape((string) $value), boolean: $boolean);
        }
    }

    private function applyIsEmpty(
        Builder | QueryBuilder $query,
        string $field,
        string $method
    ): void {
        $query->{$method}(function ($subQuery) use ($field): void {
            $subQuery->whereNull($field)->orWhere($field, '=', '');
        });
    }

    private function applyIsNotEmpty(
        Builder | QueryBuilder $query,
        string $field,
        string $method
    ): void {
        $query->{$method . 'NotNull'}($field)
            ->{$method}($field, '!=', '');
    }
}
