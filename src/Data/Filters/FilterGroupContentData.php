<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

use Illuminate\Support\Collection;
use Padmission\DataLens\Casts\AbstractDataCollectionCast;
use Padmission\DataLens\Enums\LogicOperator;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithCastAndTransformer;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class FilterGroupContentData extends Data
{
    public function __construct(
        #[WithCastAndTransformer(AbstractDataCollectionCast::class, FilterExpression::class)]
        public DataCollection | Collection | null $expressions = null,
        #[WithCast(EnumCast::class)]
        public LogicOperator $logicOperator = LogicOperator::AND,
    ) {
        $this->expressions = $expressions ?? new DataCollection(FilterExpression::class, []);
    }
}
