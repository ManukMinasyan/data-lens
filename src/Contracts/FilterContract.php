<?php

declare(strict_types=1);

namespace Padmission\DataLens\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

interface FilterContract
{
    /**
     * Get the unique identifier for the filter.
     */
    public function getId(): string;

    /**
     * Get the display name for the filter.
     */
    public function getName(): string;

    /**
     * Get the type of the filter.
     */
    public function getType(): string;

    /**
     * Get available operators for this filter.
     */
    public function getOperators(): array;

    /**
     * Get the validation rules for this filter.
     */
    public function getRules(): array;

    /**
     * Apply the filter to the query.
     */
    public function apply(Builder $query, mixed $value, string $operator): Builder;

    /**
     * Format the value for display.
     *
     * @return mixed
     */
    public function formatValue(mixed $value);

    /**
     * Get options for the filter (for selects, etc).
     *
     * @return Collection|array
     */
    public function getOptions();
}
