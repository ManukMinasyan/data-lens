<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use RuntimeException;

class InvalidReportDefinition extends RuntimeException
{
    public static function because(string $message): self
    {
        return new self($message);
    }
}
