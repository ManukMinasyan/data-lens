<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Summaries;

use Spatie\LaravelData\Data;

class SearchConfigurationData extends Data
{
    public function __construct(
        public array $searchableColumns = [],
        public bool $globalSearch = true,
        public int $minSearchLength = 2,
    ) {}

    public static function defaults(): self
    {
        return new self;
    }

    public function isSearchable(string $column): bool
    {
        return $this->searchableColumns === [] || in_array($column, $this->searchableColumns, true);
    }
}
