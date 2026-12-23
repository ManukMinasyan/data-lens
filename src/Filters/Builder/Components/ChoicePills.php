<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder\Components;

use Closure;
use Filament\Forms\Components\Field;

/**
 * A radio group rendered as pills, optionally split into titled groups.
 * Used for operators, "compare to" and has / has none.
 */
class ChoicePills extends Field
{
    protected string $view = 'data-lens::filters.builder.choice-pills';

    /**
     * @var array<int, array{label: ?string, options: array<string, string>}> | Closure
     */
    protected array | Closure $groups = [];

    protected bool | Closure $isCards = false;

    /**
     * @param  array<string, string> | Closure  $options
     */
    public function options(array | Closure $options): static
    {
        $this->groups = $options instanceof Closure
            ? fn (): array => [['label' => null, 'options' => $this->evaluate($options)]]
            : [['label' => null, 'options' => $options]];

        return $this;
    }

    /**
     * @param  array<int, array{label: ?string, options: array<string, string>}> | Closure  $groups
     */
    public function groups(array | Closure $groups): static
    {
        $this->groups = $groups;

        return $this;
    }

    public function cards(bool | Closure $condition = true): static
    {
        $this->isCards = $condition;

        return $this;
    }

    /**
     * @return array<int, array{label: ?string, options: array<string, string>}>
     */
    public function getGroups(): array
    {
        $groups = $this->evaluate($this->groups) ?? [];

        return array_values(array_filter(
            array_map(fn (array $group): array => [
                'label' => $group['label'] ?? null,
                'options' => array_map(strval(...), $group['options'] ?? []),
            ], $groups),
            fn (array $group): bool => $group['options'] !== [],
        ));
    }

    public function isCards(): bool
    {
        return (bool) $this->evaluate($this->isCards);
    }
}
