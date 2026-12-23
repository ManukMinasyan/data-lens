<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

class FieldExpression extends FilterExpression
{
    public function __construct(
        public string $type,
        public FieldExpressionContent $data,
        ?string $id = null,
    ) {
        parent::__construct($type, $id);
    }
}
