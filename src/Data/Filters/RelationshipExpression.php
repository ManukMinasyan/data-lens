<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

class RelationshipExpression extends FilterExpression
{
    public function __construct(
        public string $type,
        public RelationshipExpressionContent $data,
        ?string $id = null,
    ) {
        parent::__construct($type, $id);
    }

    /**
     * Get the full relationship path
     */
    public function getFullRelationshipPath(): ?string
    {
        if (! in_array($this->data->relationship, [null, '', '0'], true)) {
            return $this->data->relationship;
        }

        $path = $this->data->parent_relationship ?? null;
        if (in_array($path, [null, '', '0'], true)) {
            return null;
        }

        if (! in_array($this->data->child_relationship, [null, '', '0'], true)) {
            $path .= '.' . $this->data->child_relationship;

            if (! in_array($this->data->third_level_relationship, [null, '', '0'], true)) {
                $path .= '.' . $this->data->third_level_relationship;
            }
        }

        return $path;
    }
}
