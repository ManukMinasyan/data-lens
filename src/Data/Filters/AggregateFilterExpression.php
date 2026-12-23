<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

class AggregateFilterExpression extends FilterExpression
{
    /**
     * Create a new aggregate filter expression
     */
    public function __construct(
        public string $type,
        public AggregateFilterExpressionContent $data,
        ?string $id = null,
    ) {
        parent::__construct($type, $id);
    }

    /**
     * Get the full relationship path
     */
    public function getFullRelationshipPath(): ?string
    {
        return $this->data->relationship;
    }
}
