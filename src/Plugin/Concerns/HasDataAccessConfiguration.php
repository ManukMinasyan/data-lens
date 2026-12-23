<?php

namespace Padmission\DataLens\Plugin\Concerns;

trait HasDataAccessConfiguration
{
    // A published config replaces the package's excluded_columns list, so these defaults are always added.
    private const array PACKAGE_EXCLUDED_COLUMNS = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'api_token',
        'api_key',
        'access_token',
        'refresh_token',
        'private_key',
    ];

    /** @var array<int, class-string> */
    protected array $includedModels = [];

    /** @var array<int, class-string> */
    protected array $excludedModels = [];

    /** @var array<int, string> */
    protected array $includedRelationships = [];

    /** @var array<int, string> */
    protected array $excludedRelationships = [];

    /**
     * @var array{global: array<int, string>, models: array<class-string, array<int, string>>}
     */
    protected array $includedColumns = [
        'global' => [],
        'models' => [],
    ];

    /**
     * @var array{global: array<int, string>, models: array<class-string, array<int, string>>}
     */
    protected array $excludedColumns = [
        'global' => [],
        'models' => [],
    ];

    public function includeModel(string $model): static
    {
        $this->includedModels[] = $model;

        return $this;
    }

    /**
     * @param  array<int, class-string>  $models
     */
    public function includeModels(array $models): static
    {
        foreach ($models as $model) {
            $this->includeModel($model);
        }

        return $this;
    }

    public function excludeModel(string $model): static
    {
        $this->excludedModels[] = $model;

        return $this;
    }

    /**
     * @param  array<int, class-string>  $models
     */
    public function excludeModels(array $models): static
    {
        foreach ($models as $model) {
            $this->excludeModel($model);
        }

        return $this;
    }

    public function includeRelationship(string $relationship): static
    {
        $this->includedRelationships[] = $relationship;

        return $this;
    }

    /**
     * @param  array<int, string>  $relationships
     */
    public function includeRelationships(array $relationships): static
    {
        foreach ($relationships as $relationship) {
            $this->includeRelationship($relationship);
        }

        return $this;
    }

    public function excludeRelationship(string $relationship): static
    {
        $this->excludedRelationships[] = $relationship;

        return $this;
    }

    /**
     * @param  array<int, string>  $relationships
     */
    public function excludeRelationships(array $relationships): static
    {
        foreach ($relationships as $relationship) {
            $this->excludeRelationship($relationship);
        }

        return $this;
    }

    public function includeColumn(string $column, ?string $model = null): static
    {
        if ($model === null) {
            $this->includedColumns['global'][] = $column;

            return $this;
        }

        $this->includedColumns['models'][$model] ??= [];
        $this->includedColumns['models'][$model][] = $column;

        return $this;
    }

    /**
     * @param  array<int, string>  $columns
     */
    public function includeColumns(array $columns, ?string $model = null): static
    {
        foreach ($columns as $column) {
            $this->includeColumn($column, $model);
        }

        return $this;
    }

    public function excludeColumn(string $column, ?string $model = null): static
    {
        if ($model === null) {
            $this->excludedColumns['global'][] = $column;

            return $this;
        }

        $this->excludedColumns['models'][$model] ??= [];
        $this->excludedColumns['models'][$model][] = $column;

        return $this;
    }

    /**
     * @param  array<int, string>  $columns
     */
    public function excludeColumns(array $columns, ?string $model = null): static
    {
        foreach ($columns as $column) {
            $this->excludeColumn($column, $model);
        }

        return $this;
    }

    public function hasModelsAllowlist(): bool
    {
        return (array) config('data-lens.included_models', []) !== [];
    }

    public function hasRelationshipsAllowlist(): bool
    {
        return (array) config('data-lens.included_relationships', []) !== [];
    }

    public function hasGlobalColumnsAllowlist(): bool
    {
        $base = $this->normalizeColumns((array) config('data-lens.included_columns', ['global' => [], 'models' => []]));

        return $base['global'] !== [];
    }

    public function hasModelColumnsAllowlist(string $model): bool
    {
        $base = $this->normalizeColumns((array) config('data-lens.included_columns', ['global' => [], 'models' => []]));

        return ($base['models'][$model] ?? []) !== [];
    }

    /**
     * @return array<int, class-string>
     */
    public function getIncludedModels(): array
    {
        return $this->mergeIncludedItems(
            (array) config('data-lens.included_models', []),
            $this->includedModels,
            $this->excludedModels,
        );
    }

    /**
     * @return array<int, class-string>
     */
    public function getExcludedModels(): array
    {
        return $this->mergeExcludedItems(
            (array) config('data-lens.excluded_models', []),
            $this->includedModels,
            $this->excludedModels,
        );
    }

    /**
     * @return array<int, string>
     */
    public function getIncludedRelationships(): array
    {
        return $this->mergeIncludedItems(
            (array) config('data-lens.included_relationships', []),
            $this->includedRelationships,
            $this->excludedRelationships,
        );
    }

    /**
     * @return array<int, string>
     */
    public function getExcludedRelationships(): array
    {
        return $this->mergeExcludedItems(
            (array) config('data-lens.excluded_relationships', []),
            $this->includedRelationships,
            $this->excludedRelationships,
        );
    }

    /**
     * @return array{global: array<int, string>, models: array<class-string, array<int, string>>}
     */
    public function getIncludedColumns(): array
    {
        return $this->mergeIncludedColumns(
            (array) config('data-lens.included_columns', ['global' => [], 'models' => []]),
            $this->includedColumns,
            $this->excludedColumns,
        );
    }

    /**
     * @return array{global: array<int, string>, models: array<class-string, array<int, string>>}
     */
    public function getExcludedColumns(): array
    {
        $configured = (array) config('data-lens.excluded_columns', ['global' => [], 'models' => []]);
        $configured['global'] = array_values(array_unique([...(array) ($configured['global'] ?? []), ...self::PACKAGE_EXCLUDED_COLUMNS]));

        return $this->mergeExcludedColumns(
            $configured,
            $this->includedColumns,
            $this->excludedColumns,
        );
    }

    /**
     * A model include lifts a package default for that model only. Any other
     * global exclusion, and an explicit global excludeColumn(), still applies.
     *
     * @return array<int, string>
     */
    public function getExcludedColumnsForModel(string $modelClass): array
    {
        $excluded = $this->getExcludedColumns();
        $included = $this->normalizeColumns($this->includedColumns);

        $liftable = array_diff(self::PACKAGE_EXCLUDED_COLUMNS, $this->normalizeColumns($this->excludedColumns)['global']);
        $lifted = array_intersect($liftable, array_map(strtolower(...), $included['models'][$modelClass] ?? []));

        return array_values(array_unique(array_merge(
            array_diff($excluded['global'], $lifted),
            $excluded['models'][$modelClass] ?? [],
        )));
    }

    /**
     * Merge an allowlist:
     *   - keep the base config values that aren't explicitly excluded by the plugin
     *   - add anything the plugin includes
     *
     * If the base config is empty (no allowlist), the result is empty too — the
     * caller treats an empty allowlist as "no restriction", so we don't want to
     * turn that into a single-element allowlist just because the plugin added
     * one entry.
     *
     * @param  array<int, string>  $base
     * @param  array<int, string>  $included
     * @param  array<int, string>  $excluded
     * @return array<int, string>
     */
    private function mergeIncludedItems(array $base, array $included, array $excluded): array
    {
        if ($base === []) {
            return [];
        }

        return array_values(array_unique(array_diff(array_merge($base, $included), $excluded)));
    }

    /**
     * Merge a denylist:
     *   - keep base config exclusions that the plugin doesn't explicitly include
     *   - add anything the plugin excludes
     *
     * @param  array<int, string>  $base
     * @param  array<int, string>  $included
     * @param  array<int, string>  $excluded
     * @return array<int, string>
     */
    private function mergeExcludedItems(array $base, array $included, array $excluded): array
    {
        return array_values(array_unique(array_merge(array_diff($base, $included), $excluded)));
    }

    /**
     * @param  array{global?: array<int, string>, models?: array<class-string, array<int, string>>}  $base
     * @param  array{global?: array<int, string>, models?: array<class-string, array<int, string>>}  $included
     * @param  array{global?: array<int, string>, models?: array<class-string, array<int, string>>}  $excluded
     * @return array{global: array<int, string>, models: array<class-string, array<int, string>>}
     */
    private function mergeIncludedColumns(array $base, array $included, array $excluded): array
    {
        $base = $this->normalizeColumns($base);
        $included = $this->normalizeColumns($included);
        $excluded = $this->normalizeColumns($excluded);

        if ($base['global'] !== []) {
            $base['global'] = array_merge($base['global'], $included['global']);
        }

        foreach ($base['models'] as $model => $columns) {
            if ($columns === []) {
                continue;
            }

            $base['models'][$model] = array_merge($columns, $included['global'], $included['models'][$model] ?? []);
        }

        foreach ($included['models'] as $model => $columns) {
            if (($base['models'][$model] ?? []) !== []) {
                $base['models'][$model] = array_merge($base['models'][$model], $columns);
            }
        }

        $base['global'] = array_values(array_unique(array_diff($base['global'], $excluded['global'])));

        foreach ($base['models'] as $model => $columns) {
            $base['models'][$model] = array_values(array_unique(array_diff($columns, $excluded['global'], $excluded['models'][$model] ?? [])));
        }

        return $base;
    }

    /**
     * @param  array{global?: array<int, string>, models?: array<class-string, array<int, string>>}  $base
     * @param  array{global?: array<int, string>, models?: array<class-string, array<int, string>>}  $included
     * @param  array{global?: array<int, string>, models?: array<class-string, array<int, string>>}  $excluded
     * @return array{global: array<int, string>, models: array<class-string, array<int, string>>}
     */
    private function mergeExcludedColumns(array $base, array $included, array $excluded): array
    {
        $base = $this->normalizeColumns($base);
        $included = $this->normalizeColumns($included);
        $excluded = $this->normalizeColumns($excluded);

        $base['global'] = array_values(array_unique(array_merge(array_diff($base['global'], $included['global']), $excluded['global'])));

        foreach ($base['models'] as $model => $columns) {
            $base['models'][$model] = array_values(array_unique(array_merge(
                array_diff($columns, $included['global'], $included['models'][$model] ?? []),
                $excluded['models'][$model] ?? [],
            )));
        }

        foreach ($excluded['models'] as $model => $columns) {
            $base['models'][$model] ??= [];

            $base['models'][$model] = array_values(array_unique(array_merge($base['models'][$model], $columns)));
        }

        return $base;
    }

    /**
     * @param  array{global?: array<int, string>, models?: array<class-string, array<int, string>>}  $columns
     * @return array{global: array<int, string>, models: array<class-string, array<int, string>>}
     */
    private function normalizeColumns(array $columns): array
    {
        $columns['global'] ??= [];
        $columns['models'] ??= [];

        $columns['global'] = array_values(array_unique($columns['global']));

        foreach ($columns['models'] as $model => $modelColumns) {
            $columns['models'][$model] = array_values(array_unique($modelColumns));
        }

        return $columns;
    }
}
