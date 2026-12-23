<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

use Closure;
use Padmission\DataLens\Enums\FilterType;
use Throwable;

class DynamicValueDefinition
{
    private string $label = '';

    private FilterType $type = FilterType::DATE;

    /**
     * @var array<class-string>|null
     */
    private ?array $models = null;

    private ?Closure $resolver = null;

    public function __construct(
        private readonly string $name
    ) {}

    public static function make(string $name): static
    {
        return new static($name);
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function type(FilterType $type): static
    {
        $this->type = $type;

        return $this;
    }

    /**
     * @param  array<class-string>  $models
     */
    public function forModels(array $models): static
    {
        $this->models = $models;

        return $this;
    }

    public function resolveUsing(Closure $resolver): static
    {
        $this->resolver = $resolver;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLabel(): string
    {
        return $this->label !== '' ? $this->label : $this->name;
    }

    public function getType(): FilterType
    {
        return $this->type;
    }

    /**
     * @return array<class-string>|null
     */
    public function getModels(): ?array
    {
        return $this->models;
    }

    public function appliesToModel(?string $model): bool
    {
        if ($this->models === null) {
            return true;
        }

        return in_array($model, $this->models, true);
    }

    public function resolve(): mixed
    {
        if (! $this->resolver instanceof Closure) {
            return null;
        }

        try {
            return ($this->resolver)();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
