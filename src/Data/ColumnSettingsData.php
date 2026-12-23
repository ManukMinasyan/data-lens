<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\LogicOperator;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class ColumnSettingsData extends Data
{
    public function __construct(
        public ?ColumnClassification $classification = ColumnClassification::SIMPLE,
        public ?LogicOperator $aggregateFiltersLogicOperator = LogicOperator::AND,
        public ?array $aggregateFilters = null,
    ) {}
}
