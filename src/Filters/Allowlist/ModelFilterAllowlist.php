<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Allowlist;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Services\CustomFieldOptionsService;
use Padmission\DataLens\Services\EnumService;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Filters\CustomFieldFilterTypes;
use Padmission\DataLens\Support\Filters\ValueSourceOperators;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Throwable;

/**
 * An allowlist built from field names and relationships. Operators, value
 * sources, comparison fields, dynamic values and choices are derived the way
 * the report builder derives them, narrowed to the listed fields.
 *
 * ```php
 * class PropertyFilters extends ModelFilterAllowlist
 * {
 *     public function model(): string
 *     {
 *         return Property::class;
 *     }
 *
 *     protected function fieldNames(string $model): array
 *     {
 *         return match ($model) {
 *             Property::class => ['name', 'city', 'created_at'],
 *             Unit::class => ['bedrooms'],
 *             default => [],
 *         };
 *     }
 *
 *     public function relationships(): array
 *     {
 *         return ['units' => ['model' => Unit::class, 'label' => 'Units']];
 *     }
 * }
 * ```
 */
abstract class ModelFilterAllowlist implements FilterAllowlist
{
    /**
     * Operators the custom field strategy applies correctly. It matches through
     * a stored value row, so "is empty" can't match records that have none.
     */
    private const array CUSTOM_FIELD_OPERATORS = [
        'text' => ['equals', 'not_equals', 'contains', 'not_contains', 'starts_with', 'ends_with'],
        'number' => ['equals', 'not_equals', 'greater_than', 'greater_than_or_equal', 'less_than', 'less_than_or_equal', 'between', 'not_between'],
        'date' => ['equals', 'not_equals', 'before', 'on_or_before', 'after', 'on_or_after', 'between', 'not_between', 'in_the_last', 'in_the_next', 'today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'last_year'],
        'boolean' => ['is_true', 'is_false'],
        'select' => ['in', 'not_in'],
    ];

    /**
     * @var array<string, array<string, string>>
     */
    private array $fieldCache = [];

    /**
     * Column (or virtual column) names people may filter on for a model.
     * Names the model doesn't have, or that Data Lens's column settings
     * exclude, are ignored.
     *
     * @param  class-string<Model>  $model
     * @return array<int, string>
     */
    abstract protected function fieldNames(string $model): array;

    /**
     * Whether the model's custom fields are offered too. Lookup, encrypted
     * and multi-choice custom fields never are.
     *
     * @param  class-string<Model>  $model
     */
    protected function includesCustomFields(string $model): bool
    {
        return false;
    }

    public function limits(): FilterLimits
    {
        return new FilterLimits;
    }

    public function fields(string $model): array
    {
        if (array_key_exists($model, $this->fieldCache)) {
            return $this->fieldCache[$model];
        }

        try {
            $available = ModelService::getModelFields($model);
        } catch (Throwable $e) {
            report($e);

            return $this->fieldCache[$model] = [];
        }

        $fields = array_intersect_key(
            array_filter($available, fn (int | string $key): bool => ! ModelService::isCustomField((string) $key), ARRAY_FILTER_USE_KEY),
            array_flip($this->fieldNames($model)),
        );

        if ($this->includesCustomFields($model)) {
            $fields += $this->customFields($model);
        }

        return $this->fieldCache[$model] = array_map(strval(...), $fields);
    }

    /**
     * @param  class-string<Model>  $model
     * @return array<string, string>
     */
    private function customFields(string $model): array
    {
        if (! Utils::integrationCustomFieldsEnabled() || ! is_subclass_of($model, HasCustomFields::class)) {
            return [];
        }

        $fields = [];

        foreach ((new $model)->customFields()->get() as $customField) {
            if (filled($customField->getAttribute('lookup_type'))
                || data_get($customField, 'settings.encrypted') === true
                || ! CustomFieldFilterTypes::isFilterable(CustomFieldFilterTypes::typeOf($customField))) {
                continue;
            }

            $fields['custom_fields::' . $customField->getAttribute('code')] = (string) $customField->getAttribute('name');
        }

        return $fields;
    }

    public function operators(string $model, ?string $field): array
    {
        if (! $this->allows($model, $field)) {
            return [];
        }

        $type = FilterTypeResolver::resolve($field, $model);
        $operators = $type->getConditions();

        if (! ModelService::isCustomField($field)) {
            return $operators;
        }

        return array_intersect_key($operators, array_flip(self::CUSTOM_FIELD_OPERATORS[$type->value] ?? []));
    }

    public function choices(string $model, ?string $field): array
    {
        if (! $this->allows($model, $field)) {
            return [];
        }

        $enum = FilterTypeResolver::getEnumClass($model, $field);

        if (filled($enum)) {
            return EnumService::getEnumValues($enum)->toArray();
        }

        return ModelService::isCustomField($field) ? CustomFieldOptionsService::getOptions($model, $field) : [];
    }

    public function comparisonFields(string $model, ?string $field): array
    {
        if (! $this->allows($model, $field) || ModelService::isCustomField($field)) {
            return [];
        }

        $type = FilterTypeResolver::resolve($field, $model);

        return array_filter(
            $this->fields($model),
            fn (string $candidate): bool => $candidate !== $field
                && ! ModelService::isCustomField($candidate)
                && FilterTypeResolver::resolve($candidate, $model) === $type,
            ARRAY_FILTER_USE_KEY,
        );
    }

    public function dynamicValues(string $model, ?string $field): array
    {
        if (! $this->allows($model, $field) || ModelService::isCustomField($field)) {
            return [];
        }

        $type = FilterTypeResolver::resolve($field, $model);
        $values = [];

        foreach (DataLens::getFilterValues() as $name => $definition) {
            if ($definition->getType() === $type && $definition->appliesToModel($model)) {
                $values[$name] = $definition->getLabel();
            }
        }

        return $values;
    }

    public function sources(string $model, ?string $field, ?string $operator): array
    {
        $sources = ['literal' => __('data-lens::data-lens.filter_builder.editor.source_literal')];

        if (! $this->allows($model, $field) || ModelService::isCustomField($field)) {
            return $sources;
        }

        if (ValueSourceOperators::appliesTo(FilterTypeResolver::resolve($field, $model), $operator)) {
            if ($this->comparisonFields($model, $field) !== []) {
                $sources['field'] = __('data-lens::data-lens.filter_builder.editor.source_field');
            }

            if ($this->dynamicValues($model, $field) !== []) {
                $sources['dynamic'] = __('data-lens::data-lens.filter_builder.editor.source_dynamic');
            }
        }

        return $sources;
    }

    /**
     * @phpstan-assert-if-true non-empty-string $field
     */
    private function allows(string $model, ?string $field): bool
    {
        return filled($field) && array_key_exists($field, $this->fields($model));
    }
}
