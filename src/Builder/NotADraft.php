<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use RuntimeException;

class NotADraft extends RuntimeException
{
    public static function create(): self
    {
        return new self(__('data-lens::data-lens.builder.errors.not_a_draft'));
    }
}
