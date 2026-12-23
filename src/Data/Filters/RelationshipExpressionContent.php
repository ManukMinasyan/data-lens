<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

use Spatie\LaravelData\Data;

class RelationshipExpressionContent extends Data
{
    public function __construct(
        public array $fields = [],
        public ?string $relationship = null,
        public ?string $parent_relationship = null,
        public ?string $child_relationship = null,
        public ?string $third_level_relationship = null,
        public ?string $condition_type = 'has',
    ) {}
}
