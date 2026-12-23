<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

/**
 * A SQL fragment together with the parameters it needs.
 *
 * Every expression compiler returns this rather than a bare string so that
 * values (custom field ids, user-supplied literals) are always bound instead
 * of interpolated. Consumers must use selectRaw()/orderByRaw() with the
 * bindings — DB::raw() cannot carry them.
 */
final readonly class CompiledExpression
{
    public function __construct(
        public string $sql,
        public array $bindings = [],
    ) {}

    public static function null(): self
    {
        return new self('NULL');
    }

    public function isNull(): bool
    {
        return $this->sql === 'NULL';
    }
}
