<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Allowlist;

/**
 * Caps on the size of a filter, so a request can't build an arbitrarily
 * large query. Conditions inside a related-records condition count toward
 * `conditions`.
 */
final readonly class FilterLimits
{
    public function __construct(
        public int $groups = 10,
        public int $conditions = 30,
        public int $valueLength = 2000,
        public int $choices = 100,
    ) {}
}
