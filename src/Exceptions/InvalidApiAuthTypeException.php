<?php

declare(strict_types=1);

namespace Padmission\DataLens\Exceptions;

use RuntimeException;

class InvalidApiAuthTypeException extends RuntimeException
{
    public function __construct(string $authType)
    {
        parent::__construct(
            sprintf(
                'Invalid API authentication type configured: "%s". Valid types are: none, api_key, sanctum.',
                $authType
            )
        );
    }
}
