<?php

declare(strict_types=1);

namespace Padmission\DataLens\Exceptions;

use RuntimeException;

/**
 * Signals a relation shape the custom field compiler cannot correlate
 * (pivot- or through-based). Caught by the compiler so the source is skipped
 * rather than silently correlated on the wrong columns.
 */
final class UnsupportedRelationException extends RuntimeException
{
    public function __construct(string $relationClass)
    {
        parent::__construct("Unsupported relation for custom field correlation: {$relationClass}");
    }
}
