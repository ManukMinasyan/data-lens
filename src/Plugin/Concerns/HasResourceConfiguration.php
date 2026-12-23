<?php

namespace Padmission\DataLens\Plugin\Concerns;

trait HasResourceConfiguration
{
    protected bool $shouldRegisterNavigation = true;

    protected string $slug = 'custom-reports';

    protected ?int $navigationSort = 1;

    protected ?string $navigationGroup = null;

    protected ?string $navigationLabel = null;

    protected ?string $navigationIcon = null;

    protected ?string $cluster = null;

    protected ?string $resourceLabel = null;

    protected ?string $resourcePluralLabel = null;

    public function shouldRegisterNavigation(bool $condition = true): static
    {
        $this->shouldRegisterNavigation = $condition;

        return $this;
    }

    public function slug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    public function navigationGroup(mixed $group): static
    {
        // Convert false to null for consistency
        $this->navigationGroup = ($group === false) ? null : $group;

        return $this;
    }

    public function navigationLabel(?string $label): static
    {
        $this->navigationLabel = $label;

        return $this;
    }

    public function navigationIcon(?string $icon): static
    {
        $this->navigationIcon = $icon;

        return $this;
    }

    public function cluster(?string $cluster): static
    {
        $this->cluster = $cluster;

        return $this;
    }

    public function resourceLabel(?string $label): static
    {
        $this->resourceLabel = $label;

        return $this;
    }

    public function resourcePluralLabel(?string $label): static
    {
        $this->resourcePluralLabel = $label;

        return $this;
    }

    public function getShouldRegisterNavigation(): bool
    {
        return $this->shouldRegisterNavigation ?? config('data-lens.resource.should_register_navigation', true);
    }

    public function getSlug(): string
    {
        return $this->slug ?? config('data-lens.resource.slug', 'custom-reports');
    }

    public function getNavigationSort(): ?int
    {
        return $this->navigationSort ?? config('data-lens.resource.navigation_sort', 1);
    }

    public function getNavigationGroup(): ?string
    {
        return $this->navigationGroup ?? config('data-lens.resource.navigation_group');
    }

    public function getNavigationLabel(): ?string
    {
        return $this->navigationLabel ?? config('data-lens.resource.navigation_label');
    }

    public function getNavigationIcon(): ?string
    {
        return $this->navigationIcon ?? config('data-lens.resource.navigation_icon');
    }

    public function getCluster(): ?string
    {
        return $this->cluster ?? config('data-lens.resource.cluster');
    }

    public function getResourceLabel(): ?string
    {
        return $this->resourceLabel ?? config('data-lens.resource.label');
    }

    public function getResourcePluralLabel(): ?string
    {
        return $this->resourcePluralLabel ?? config('data-lens.resource.plural_label');
    }
}
