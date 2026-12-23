<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater\Contracts;

use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Padmission\DataLens\Enums\FilterType;

interface FilterInputBuilderInterface
{
    /**
     * Build the input component for this filter type
     *
     * @return Component|array<Component>
     */
    public function build(?string $model = null): Component | array;

    /**
     * Check if this input builder should handle the given field and model
     */
    public function shouldHandle(Get $get, string $model): bool;

    /**
     * Get the filter type that this input builder handles
     */
    public function getFilterType(): FilterType;
}
