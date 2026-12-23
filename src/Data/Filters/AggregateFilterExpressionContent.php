<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class AggregateFilterExpressionContent extends Data
{
    /**
     * Create a new aggregate filter expression content
     */
    public function __construct(
        public string $relationship,
        public string $aggregateFunction,
        public ?string $field = null,
        public ?string $operator = null,
        public mixed $value = null,
        public mixed $valueStart = null,
        public mixed $valueEnd = null,
        public array $settings = [],

        // For aggregate filter configuration
        public array $aggregateFilters = [],
        public string $aggregateFiltersLogicOperator = 'and',

        // For relationship filters within aggregate columns
        public ?string $type = null,
        public ?string $parent_relationship = null,
        public ?string $child_relationship = null,
        public ?string $third_level_relationship = null,
        public array $fields = [],
    ) {}
}
