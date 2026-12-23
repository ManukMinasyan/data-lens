<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder;

use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\Builder\Components\ChoicePills;
use Padmission\DataLens\Filters\TableRepeater\AggregateFilterBuilder;
use Padmission\DataLens\Filters\TableRepeater\FilterInputRegistry;
use Padmission\DataLens\Filters\TableRepeater\Inputs\BooleanInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\Inputs\DateInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\Inputs\NumberInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\Inputs\SelectInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\Inputs\TextInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\RelationshipFilterBuilder;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Filters\ValueSourceOperators;
use Throwable;

/**
 * The editor pane's components for one selected condition.
 *
 * Value inputs, relationship selects and the aggregate form are the same
 * components the classic modal uses, so values are read and written in
 * exactly the same keys. Only the field select is gone (the picker chooses
 * the field) and the operator and value-source selects are shown as pills.
 */
final class ConditionEditor
{
    /**
     * Form-only keys the value inputs use to proxy the stored `value*` keys.
     * They are never stored.
     */
    public const array PROXY_KEYS = [
        'text_value',
        'number_value',
        'number_value_start',
        'number_value_end',
        'relative_date_value',
        'select_value',
    ];

    /**
     * Legacy keys the date strategy reads before `value*`.
     */
    public const array LEGACY_DATE_KEYS = [
        'date_value' => 'value',
        'date_value_start' => 'value_start',
        'date_value_end' => 'value_end',
    ];

    private const array OPERATOR_GROUPS = [
        'text' => [
            'match' => ['equals', 'not_equals', 'contains', 'not_contains', 'starts_with', 'ends_with'],
            'blank' => ['is_empty', 'is_not_empty'],
        ],
        'number' => [
            'compare' => ['equals', 'not_equals', 'greater_than', 'greater_than_or_equal', 'less_than', 'less_than_or_equal'],
            'range' => ['between', 'not_between'],
            'blank' => ['is_null', 'is_not_null'],
        ],
        'date' => [
            'specific_date' => ['equals', 'not_equals', 'before', 'on_or_before', 'after', 'on_or_after'],
            'range' => ['between', 'not_between'],
            'relative' => ['in_the_last', 'in_the_next'],
            'period' => ['today', 'yesterday', 'this_week', 'last_week', 'this_month', 'last_month', 'this_year', 'last_year'],
            'blank' => ['is_null', 'is_not_null'],
        ],
        'boolean' => [
            'value' => ['is_true', 'is_false'],
            'blank' => ['is_null', 'is_not_null'],
        ],
        'select' => [
            'match' => ['in', 'not_in'],
            'blank' => ['is_null', 'is_not_null'],
        ],
    ];

    private const array DEFAULT_OPERATORS = [
        'text' => 'contains',
        'number' => 'equals',
        'date' => 'on_or_after',
        'boolean' => 'is_true',
        'select' => 'in',
    ];

    /**
     * @return array<Component>
     */
    public static function field(?string $model, ?FilterAllowlist $allowlist = null): array
    {
        $components = [
            ChoicePills::make('operator')
                ->label(__('data-lens::data-lens.filter_builder.editor.condition'))
                ->groups(fn (Get $get): array => self::operatorGroups($get('field'), $model, $get('operator'), $allowlist))
                ->live()
                ->afterStateUpdated(function (?string $state, ?string $old, Set $set, Get $get): void {
                    self::handleOperatorChange($state, $old, $set, $get);
                }),

            ChoicePills::make('value_source')
                ->label(__('data-lens::data-lens.filter_builder.editor.compare_to'))
                ->options(fn (Get $get): array => self::valueSourceOptions($get, $model, $allowlist))
                ->visible(fn (Get $get): bool => count(self::availableValueSources($get, $model, $allowlist)) > 1)
                ->live()
                ->afterStateHydrated(function (ChoicePills $component, ?string $state): void {
                    if (blank($state)) {
                        $component->state('literal');
                    }
                })
                ->afterStateUpdated(function (Set $set): void {
                    self::clearValues($set);
                    $set('value_field', null);
                    $set('value_dynamic', null);
                }),

            Select::make('value_field')
                ->label(__('data-lens::data-lens.filters.compare_to_field'))
                ->options(fn (Get $get): array => self::sameTypeFieldOptions($get, $model, $allowlist))
                ->searchable()
                ->live()
                ->visible(fn (Get $get): bool => $get('value_source') === 'field' && in_array('field', self::availableValueSources($get, $model, $allowlist), true))
                ->required(fn (Get $get): bool => $get('value_source') === 'field' && in_array('field', self::availableValueSources($get, $model, $allowlist), true)),

            Select::make('value_dynamic')
                ->label(__('data-lens::data-lens.filters.dynamic_value'))
                ->options(fn (Get $get): array => self::dynamicValueOptions($get, $model, $allowlist))
                ->searchable()
                ->live()
                ->visible(fn (Get $get): bool => $get('value_source') === 'dynamic' && in_array('dynamic', self::availableValueSources($get, $model, $allowlist), true))
                ->required(fn (Get $get): bool => $get('value_source') === 'dynamic' && in_array('dynamic', self::availableValueSources($get, $model, $allowlist), true)),

            Grid::make(['default' => 1, 'md' => 2])
                ->schema(self::valueInputs($model)),

            Hidden::make('value'),
            Hidden::make('value_array'),
            Hidden::make('value_start'),
            Hidden::make('value_end'),
        ];

        if (! $allowlist instanceof FilterAllowlist || blank($model)) {
            return $components;
        }

        return self::restrictInputs($components, function (Component $component) use ($model, $allowlist): void {
            if ($component instanceof Select && $component->getName() === 'select_value') {
                $component->options(fn (Get $get): array => $allowlist->choices($model, $get('field')));
            }

            // Suggestions are read from the column's stored values, which an
            // allowlisted filter has no reason to show.
            if ($component instanceof TextInput) {
                $component->datalist([]);
            }
        });
    }

    /**
     * The relationship path selects and has / has none. The conditions on
     * the related record are listed by the builder itself, one per row.
     *
     * @return array<Component>
     */
    public static function relationship(?string $model, ?FilterAllowlist $allowlist = null): array
    {
        $components = array_values(array_filter(
            RelationshipFilterBuilder::getSchema($model),
            fn (Component $component): bool => ! $component instanceof Section
                && (! $component instanceof Select || $component->getName() !== 'condition_type'),
        ));

        $components[] = ChoicePills::make('condition_type')
            ->label(__('data-lens::data-lens.filter_builder.editor.the_record_must'))
            ->cards()
            ->options(fn (Get $get): array => self::conditionTypeOptions($get, $model))
            ->afterStateHydrated(function (ChoicePills $component, ?string $state): void {
                // The query engine treats a missing value as "has".
                if (blank($state)) {
                    $component->state('has');
                }
            })
            ->live();

        if (! $allowlist instanceof FilterAllowlist) {
            return $components;
        }

        return self::restrictInputs($components, function (Component $component) use ($allowlist): void {
            if (! $component instanceof Select) {
                return;
            }

            match ($component->getName()) {
                'parent_relationship' => $component->options(fn (): array => self::allowedRelationships($allowlist, [])),
                'child_relationship' => $component->options(fn (Get $get): array => self::allowedRelationships($allowlist, [$get('parent_relationship')])),
                'third_level_relationship' => $component->options(fn (Get $get): array => self::allowedRelationships($allowlist, [$get('parent_relationship'), $get('child_relationship')])),
                default => null,
            };
        });
    }

    /**
     * The next segment of each allowlisted relationship below a parent path.
     *
     * @param  array<int, mixed>  $segments
     * @return array<string, string>
     */
    public static function allowedRelationships(FilterAllowlist $allowlist, array $segments): array
    {
        if (array_filter($segments, fn (mixed $segment): bool => ! is_string($segment) || $segment === '') !== []) {
            return [];
        }

        $prefix = $segments === [] ? '' : implode('.', $segments) . '.';
        $choices = [];

        foreach ($allowlist->relationships() as $path => $relationship) {
            $rest = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';

            if ($rest !== '' && ! str_contains($rest, '.')) {
                $choices[$rest] = $relationship['label'];
            }
        }

        return $choices;
    }

    /**
     * @param  array<Component>  $components
     * @param  Closure(Component): void  $restrict
     * @return array<Component>
     */
    private static function restrictInputs(array $components, Closure $restrict): array
    {
        foreach ($components as $component) {
            $restrict($component);

            $children = $component->getDefaultChildComponents();

            if (is_array($children) && $children !== []) {
                $component->schema(self::restrictInputs(array_values(array_filter($children, fn (mixed $child): bool => $child instanceof Component)), $restrict));
            }
        }

        return $components;
    }

    /**
     * @return array<Component>
     */
    public static function aggregate(?string $model): array
    {
        return AggregateFilterBuilder::getSchema($model);
    }

    /**
     * @return array<int, array{label: ?string, options: array<string, string>}>
     */
    public static function operatorGroups(?string $field, ?string $model, ?string $current = null, ?FilterAllowlist $allowlist = null): array
    {
        if (blank($field) || blank($model)) {
            return [];
        }

        $type = FieldCatalog::type($field, $model);
        $available = self::availableOperators($field, $model, $type, $allowlist);

        $groups = [];
        $placed = [];

        foreach (self::OPERATOR_GROUPS[$type] ?? [] as $groupKey => $operators) {
            $options = [];

            foreach ($operators as $operator) {
                if (in_array($operator, $available, true)) {
                    $options[$operator] = FilterSentence::operatorLabel($type, $operator);
                    $placed[] = $operator;
                }
            }

            $groups[] = [
                'label' => __("data-lens::data-lens.filter_builder.operator_groups.{$groupKey}"),
                'options' => $options,
            ];
        }

        $other = [];

        foreach ($available as $operator) {
            if (! in_array($operator, $placed, true)) {
                $other[$operator] = FilterSentence::operatorLabel($type, $operator);
            }
        }

        // A saved condition may use an operator the field no longer offers
        // (legacy relative-date operators, a changed column type). Keep it
        // selectable so opening the condition never changes it.
        if (! $allowlist instanceof FilterAllowlist && filled($current) && ! in_array($current, $available, true)) {
            $other[$current] = FilterSentence::operatorLabel($type, $current);
        }

        if ($other !== []) {
            $groups[] = ['label' => __('data-lens::data-lens.filter_builder.operator_groups.other'), 'options' => $other];
        }

        return $groups;
    }

    /**
     * @return array<int, string>
     */
    private static function availableOperators(string $field, string $model, string $type, ?FilterAllowlist $allowlist): array
    {
        if ($allowlist instanceof FilterAllowlist) {
            return array_map(strval(...), array_keys($allowlist->operators($model, $field)));
        }

        try {
            return array_keys(FilterType::from($type)->getConditions());
        } catch (Throwable) {
            return [];
        }
    }

    public static function defaultOperator(?string $field, ?string $model, ?FilterAllowlist $allowlist = null): ?string
    {
        if (blank($field) || blank($model)) {
            return null;
        }

        $type = FieldCatalog::type($field, $model);
        $default = self::DEFAULT_OPERATORS[$type] ?? null;

        $available = self::availableOperators($field, $model, $type, $allowlist);

        if ($available === [] && ! $allowlist instanceof FilterAllowlist) {
            return $default;
        }

        if ($default !== null && in_array($default, $available, true)) {
            return $default;
        }

        return $available[0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function newFieldExpression(string $field, ?string $model, ?FilterAllowlist $allowlist = null): array
    {
        $operator = self::defaultOperator($field, $model, $allowlist);

        return [
            'type' => 'field_expression',
            'data' => [
                'field' => $field,
                'operator' => $operator,
                'value' => null,
                'value_array' => [],
                'value_start' => null,
                'value_end' => null,
                'value_source' => 'literal',
                'value_field' => null,
                'value_dynamic' => null,
                'date_unit' => self::isRelative($operator) ? 'days' : null,
            ],
            'id' => (string) Str::uuid(),
        ];
    }

    /**
     * Builds a related-records condition for a relationship path of up to
     * three segments, the same keys the classic relationship form writes.
     *
     * @param  array<int, string>  $segments
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function newRelationshipExpression(array $segments, string $conditionType, array $fields = []): array
    {
        $segments = array_values($segments);

        return [
            'type' => 'relationship_expression',
            'data' => [
                'parent_relationship' => $segments[0] ?? null,
                'child_relationship' => $segments[1] ?? null,
                'third_level_relationship' => $segments[2] ?? null,
                'relationship' => implode('.', $segments),
                'condition_type' => $conditionType === 'doesnt_have' ? 'doesnt_have' : 'has',
                'fields' => array_values($fields),
            ],
            'id' => (string) Str::uuid(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function newAggregateExpression(?string $model): array
    {
        $relationships = blank($model) ? [] : ModelService::getRelationships($model, 'plural');
        $relationship = array_key_first($relationships);

        return [
            'type' => 'aggregate_expression',
            'data' => [
                'relationship' => is_string($relationship) && $relationship !== '' ? $relationship : null,
                'aggregate_function' => 'COUNT',
                'field' => '*',
                'operator' => null,
                'value' => null,
                'value_start' => null,
                'value_end' => null,
                'aggregate_filters' => [],
                'aggregate_filters_logic_operator' => 'and',
            ],
            'id' => (string) Str::uuid(),
        ];
    }

    public static function shape(?string $operator): string
    {
        return match (true) {
            blank($operator) => 'none',
            ! FilterTypeResolver::conditionRequiresValue($operator) => 'none',
            in_array($operator, ['between', 'not_between'], true) => 'range',
            self::isRelative($operator) => 'relative',
            in_array($operator, ['in', 'not_in'], true) => 'list',
            default => 'single',
        };
    }

    public static function isRelative(?string $operator): bool
    {
        return in_array($operator, [
            'in_the_last', 'in_the_next',
            'last_x_days', 'last_x_weeks', 'last_x_months',
            'next_x_days', 'next_x_weeks', 'next_x_months',
        ], true);
    }

    private static function handleOperatorChange(?string $state, ?string $old, Set $set, Get $get): void
    {
        if (self::shape($state) !== self::shape($old)) {
            self::clearValues($set);
        }

        if (! ValueSourceOperators::supports($state)) {
            $set('value_source', 'literal');
            $set('value_field', null);
            $set('value_dynamic', null);
        }

        if (self::isRelative($state) && blank($get('date_unit'))) {
            $set('date_unit', 'days');
        }
    }

    private static function clearValues(Set $set): void
    {
        $set('value', null);
        $set('value_array', []);
        $set('value_start', null);
        $set('value_end', null);

        foreach (self::PROXY_KEYS as $key) {
            $set($key, null);
        }

        foreach (array_keys(self::LEGACY_DATE_KEYS) as $key) {
            $set($key, null);
        }
    }

    /**
     * @return array<Component>
     */
    private static function valueInputs(?string $model): array
    {
        return (new FilterInputRegistry)
            ->register(new DateInputBuilder)
            ->register(new NumberInputBuilder)
            ->register(new TextInputBuilder)
            ->register(new BooleanInputBuilder)
            ->register(new SelectInputBuilder)
            ->buildAllFor($model);
    }

    /**
     * @return array<string, string>
     */
    private static function conditionTypeOptions(Get $get, ?string $model): array
    {
        $segments = array_values(array_filter([
            $get('parent_relationship'),
            $get('child_relationship'),
            $get('third_level_relationship'),
        ], filled(...)));

        $label = $segments === [] ? '' : FieldCatalog::relationshipPathLabel($model, array_map(strval(...), $segments));
        $noun = $label === '' ? __('data-lens::data-lens.filter_builder.editor.related_record') : FieldCatalog::noun($label);

        return [
            'has' => __('data-lens::data-lens.filter_builder.editor.has_matching', ['article' => FieldCatalog::article($noun), 'noun' => $noun]),
            'doesnt_have' => __('data-lens::data-lens.filter_builder.editor.has_no_matching', ['noun' => Str::plural($noun)]),
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function availableValueSources(Get $get, ?string $model, ?FilterAllowlist $allowlist = null): array
    {
        $field = $get('field');

        if (blank($model) || blank($field)) {
            return [];
        }

        if ($allowlist instanceof FilterAllowlist) {
            return array_map(strval(...), array_keys($allowlist->sources($model, $field, $get('operator'))));
        }

        try {
            return ValueSourceOperators::availableSources(
                FilterTypeResolver::resolve($field, $model),
                $get('operator'),
                self::sameTypeFieldOptions($get, $model) !== [],
                self::dynamicValueOptions($get, $model) !== [],
            );
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private static function valueSourceOptions(Get $get, ?string $model, ?FilterAllowlist $allowlist = null): array
    {
        $labels = [
            'literal' => __('data-lens::data-lens.filter_builder.editor.source_literal'),
            'field' => __('data-lens::data-lens.filter_builder.editor.source_field'),
            'dynamic' => __('data-lens::data-lens.filter_builder.editor.source_dynamic'),
        ];

        return array_intersect_key($labels, array_flip(self::availableValueSources($get, $model, $allowlist)));
    }

    /**
     * @return array<string, string>
     */
    private static function sameTypeFieldOptions(Get $get, ?string $model, ?FilterAllowlist $allowlist = null): array
    {
        $field = $get('field');

        if (blank($model) || blank($field)) {
            return [];
        }

        if ($allowlist instanceof FilterAllowlist) {
            return $allowlist->comparisonFields($model, $field);
        }

        try {
            $type = FilterTypeResolver::resolve($field, $model);
            $options = [];

            foreach (ModelService::getModelFields($model) as $name => $label) {
                if ($name !== $field && FilterTypeResolver::resolve($name, $model) === $type) {
                    $options[$name] = $label;
                }
            }

            return $options;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private static function dynamicValueOptions(Get $get, ?string $model, ?FilterAllowlist $allowlist = null): array
    {
        $field = $get('field');

        if (blank($model) || blank($field)) {
            return [];
        }

        if ($allowlist instanceof FilterAllowlist) {
            return $allowlist->dynamicValues($model, $field);
        }

        try {
            $type = FilterTypeResolver::resolve($field, $model);
            $options = [];

            foreach (DataLens::getFilterValues() as $name => $definition) {
                if ($definition->getType() === $type && $definition->appliesToModel($model)) {
                    $options[$name] = $definition->getLabel();
                }
            }

            return $options;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }
}
