<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder\Components;

use Closure;
use Filament\Schemas\Schema;

/**
 * The editor pane's schema. While the open condition is exactly as it was
 * loaded, its inputs are not validated, so opening an older condition to look
 * at it can never stop the report from saving. Editing it turns validation
 * back on.
 */
class EditorSchema extends Schema
{
    protected ?Closure $shouldSkipValidation = null;

    public function skipValidationWhen(?Closure $callback): static
    {
        $this->shouldSkipValidation = $callback;

        return $this;
    }

    public function getValidationRules(): array
    {
        if ($this->shouldSkipValidation instanceof Closure && ($this->shouldSkipValidation)()) {
            return [];
        }

        return parent::getValidationRules();
    }
}
