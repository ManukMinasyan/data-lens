<?php

declare(strict_types=1);

namespace Padmission\DataLens\Contracts;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Filters\Allowlist\FilterLimits;

/**
 * What people may filter one model by when the filter builder is exposed
 * outside the report designer, for example as a table filter.
 *
 * The query engine applies whatever conditions it's given, so a host that
 * lets people write conditions configures one of these and checks every
 * condition against it with FilterConditionValidator before querying.
 * Anything not listed is refused.
 *
 * Extend ModelFilterAllowlist rather than implementing this directly: it
 * derives everything below from a list of field names and relationships.
 */
interface FilterAllowlist
{
    /**
     * @return class-string<Model>
     */
    public function model(): string;

    /**
     * Fields people may filter on, for the root model or a related model.
     *
     * @param  class-string<Model>  $model
     * @return array<string, string> Field key => label
     */
    public function fields(string $model): array;

    /**
     * Relationships people may filter through, keyed by their dot path from
     * the root model, e.g. `units` and `county.regions`. A nested path is
     * only reachable when its parent path is listed too.
     *
     * @return array<string, array{model: class-string<Model>, label: string}>
     */
    public function relationships(): array;

    /**
     * @param  class-string<Model>  $model
     * @return array<string, string> Operator => label
     */
    public function operators(string $model, ?string $field): array;

    /**
     * How a condition's value may be given: `literal`, `field` (another
     * field) or `dynamic` (a registered dynamic value).
     *
     * @param  class-string<Model>  $model
     * @return array<string, string> Source => label
     */
    public function sources(string $model, ?string $field, ?string $operator): array;

    /**
     * @param  class-string<Model>  $model
     * @return array<string, string> Field key => label
     */
    public function comparisonFields(string $model, ?string $field): array;

    /**
     * @param  class-string<Model>  $model
     * @return array<string, string> Dynamic value name => label
     */
    public function dynamicValues(string $model, ?string $field): array;

    /**
     * Options a select condition may pick from.
     *
     * @param  class-string<Model>  $model
     * @return array<int|string, string> Stored value => label
     */
    public function choices(string $model, ?string $field): array;

    public function limits(): FilterLimits;
}
