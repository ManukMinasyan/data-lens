<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Closure;
use Padmission\DataLens\Enums\ColumnType;

class VirtualColumnDefinition
{
    private string $label = '';

    private ColumnType $type = ColumnType::TEXT;

    private ?Closure $expression = null;

    private bool $sortable = true;

    public function __construct(
        private readonly string $field
    ) {}

    public static function make(string $field): static
    {
        return new static($field);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function type(ColumnType $type): static
    {
        $this->type = $type;

        return $this;
    }

    public function expression(Closure $expression): static
    {
        $this->expression = $expression;

        return $this;
    }

    public function sortable(bool $sortable = true): static
    {
        $this->sortable = $sortable;

        return $this;
    }

    public function getField(): string
    {
        return $this->field;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getType(): ColumnType
    {
        return $this->type;
    }

    public function getExpression(): ?Closure
    {
        return $this->expression;
    }

    public function isSortable(): bool
    {
        return $this->sortable;
    }

    public function toSql(string $tableName): ?string
    {
        if (! $this->expression instanceof Closure) {
            return null;
        }

        return ($this->expression)($tableName);
    }
}
