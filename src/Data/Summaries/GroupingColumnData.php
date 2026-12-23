<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Summaries;

use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;

class GroupingColumnData extends Data
{
    public function __construct(
        #[Required]
        public string $fieldName,
        public ?string $groupBy = null,
        public ?string $alias = null,
        public ?string $relationship = null,
        public ?string $type = null,
        public array $format = [],
    ) {}

    public function isTimeBased(): bool
    {
        // Check field name patterns
        if (str_contains(strtolower($this->fieldName), 'date') ||
            str_contains(strtolower($this->fieldName), 'time') ||
            in_array($this->fieldName, ['created_at', 'updated_at'])) {
            return true;
        }

        // Check groupBy configuration
        return in_array($this->groupBy, ['day', 'week', 'month', 'year']);
    }

    public function getDisplayName(): string
    {
        if (! in_array($this->alias, [null, '', '0'], true)) {
            return $this->alias;
        }

        return ucfirst(str_replace(['_', '.'], ' ', $this->fieldName));
    }
}
