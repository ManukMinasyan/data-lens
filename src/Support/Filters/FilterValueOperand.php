<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support\Filters;

class FilterValueOperand
{
    public function __construct(
        public readonly string $mode,
        public readonly mixed $value = null,
        public readonly ?string $column = null,
    ) {}

    public static function literal(mixed $value): self
    {
        return new self('literal', value: $value);
    }

    public static function column(string $name): self
    {
        return new self('column', column: $name);
    }

    public static function unresolved(): self
    {
        return new self('unresolved');
    }

    public function isUnresolved(): bool
    {
        return $this->mode === 'unresolved';
    }

    public function isColumn(): bool
    {
        return $this->mode === 'column';
    }
}
