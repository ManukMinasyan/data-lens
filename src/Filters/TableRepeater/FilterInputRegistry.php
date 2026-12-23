<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Filament\Schemas\Components\Component;
use Padmission\DataLens\Filters\TableRepeater\Contracts\FilterInputBuilderInterface;

class FilterInputRegistry
{
    /**
     * @var array<FilterInputBuilderInterface>
     */
    protected array $inputBuilders = [];

    /**
     * Register a filter input builder
     */
    public function register(FilterInputBuilderInterface $inputBuilder): self
    {
        $this->inputBuilders[] = $inputBuilder;

        return $this;
    }

    /**
     * Get all registered input builders
     *
     * @return array<FilterInputBuilderInterface>
     */
    public function getBuilders(): array
    {
        return $this->inputBuilders;
    }

    /**
     * Get all filter input builders' components
     *
     * @return array<Component>
     */
    public function buildAllFor(?string $model = null): array
    {
        return array_map(
            fn (FilterInputBuilderInterface $builder): Component | array => $builder->build($model),
            $this->inputBuilders
        );
    }
}
