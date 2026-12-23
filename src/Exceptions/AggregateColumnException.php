<?php

declare(strict_types=1);

namespace Padmission\DataLens\Exceptions;

use RuntimeException;

class AggregateColumnException extends RuntimeException
{
    public static function missingRelationship(string $column): self
    {
        return new self(__('data-lens::data-lens.exceptions.aggregate_missing_relationship', ['column' => $column]));
    }

    public static function missingAggregateFunction(string $column): self
    {
        return new self(__('data-lens::data-lens.exceptions.aggregate_missing_function', ['column' => $column]));
    }
}
